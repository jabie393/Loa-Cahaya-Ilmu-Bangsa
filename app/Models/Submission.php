<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Support\Facades\Storage;

class Submission extends Model
{
    use HasFactory, HasRoles;

    protected static function booted()
    {
        static::creating(function ($submission) {
            if (empty($submission->date_of_loa)) {
                $submission->date_of_loa = now();
            }
            if (empty($submission->author_name)) {
                $userName = \Illuminate\Support\Facades\Auth::user()?->name ?? ($submission->user?->name ?? 'Author');
                if (preg_match('/\.[a-z0-9]{2,5}$/i', $userName) || in_array(strtolower($userName), ['admin', 'system', 'root', 'user'])) {
                    $submission->author_name = 'Penulis Naskah';
                } else {
                    $submission->author_name = $userName;
                }
            }
            if (empty($submission->email)) {
                $submission->email = \Illuminate\Support\Facades\Auth::user()?->email ?? ($submission->user?->email ?? '');
            }
        });

        static::saving(function ($submission) {
            if ($submission->isDirty('authors') && is_array($submission->authors)) {
                $names = [];
                foreach ($submission->authors as $author) {
                    if (!empty($author['name'])) {
                        $names[] = trim($author['name']);
                    }
                }
                $submission->author_name = implode(', ', $names);
            }
        });

        static::saved(function ($submission) {
            if ($submission->manuscript_file) {
                $oldPath = $submission->manuscript_file;
                $disk = 'public';

                // Get file extension
                $extension = pathinfo($oldPath, PATHINFO_EXTENSION);
                $newFilename = "file-{$submission->id}" . ($extension ? ".{$extension}" : "");
                $newPath = "manuscripts/{$newFilename}";

                if ($oldPath !== $newPath) {
                    if (Storage::disk($disk)->exists($oldPath)) {
                        if (Storage::disk($disk)->exists($newPath)) {
                            Storage::disk($disk)->delete($newPath);
                        }
                        Storage::disk($disk)->move($oldPath, $newPath);

                        $submission->manuscript_file = $newPath;
                        $submission->saveQuietly();
                    }
                }
            }
        });
    }

    protected $fillable = [
        'user_id',
        'author_name',
        'authors',
        'title',
        'email',
        'journal_id',
        'volume',
        'publication_link',
        'date_of_loa',
        'proof_of_payment',
        'status',
        'payment_status',
        'rejection_reason',
        'submission_date',
        'approved_date',
        'rejected_date',
        'abstract',
        'keywords',
        'references',
        'manuscript_file',
        'ojs_submission_id',
        'ojs_base_url',
        'ojs_journal_path',
        'ojs_username',
        'ojs_password',
        'ojs_status',
        'ojs_synced_at',
        'ojs_error_message',
        'review_status',
        'structure_review',
        'abstract_review',
        'introduction_review',
        'method_review',
        'results_review',
        'conclusion_review',
        'bibliography_review',
        'general_suggestions',
        'review_error_message',
        'review_email_sent_at',
        'want_doi',
        'has_doi',
        'repository_identifier',
        'repository_landing_page',
        'repository_redirect_url',
        'repository_identifier_status',
        'repository_identifier_generated_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'journal_id' => 'integer',
            'date_of_loa' => 'date',
            'submission_date' => 'date',
            'approved_date' => 'date',
            'rejected_date' => 'date',
            'ojs_synced_at' => 'datetime',
            'review_email_sent_at' => 'datetime',
            'authors' => 'array',
            'want_doi' => 'boolean',
            'has_doi' => 'boolean',
            'repository_identifier_generated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    public function financeTransactions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FinanceTransaction::class);
    }

    /**
     * Determine author count from array or string
     */
    public function getAuthorCountAttribute(): int
    {
        if (!empty($this->authors) && is_array($this->authors)) {
            return count($this->authors);
        }
        if (!empty($this->author_name)) {
            return count(array_filter(array_map('trim', explode(',', $this->author_name))));
        }
        return 1;
    }

    /**
     * Resolve the corresponding pricing for this submission
     */
    public function resolvePricing(): array
    {
        return app(\App\Services\SubmissionPricingService::class)->calculate($this);
    }

    public function getLoaNumberAttribute(): string
    {
        $year = $this->created_at ? $this->created_at->format('Y') : now()->format('Y');
        $journalId = $this->journal_id ?? 0;
        return $year . '/CIB' . sprintf('%03d', $journalId) . '/LOA' . sprintf('%03d', $this->id);
    }

    public function getFormattedAuthorsAttribute(): string
    {
        if (!empty($this->authors) && is_array($this->authors)) {
            if (count($this->authors) > 5) {
                return 'Terlampir';
            }
            $names = [];
            foreach ($this->authors as $author) {
                $name = trim($author['name'] ?? '');
                if (!empty($name)) {
                    $names[] = $name;
                }
            }
            return implode(', ', $names);
        }

        if (!empty($this->author_name)) {
            $cleaned = preg_replace('/\s*\([^)]*\)/', '', $this->author_name);
            return trim($cleaned);
        }

        return '';
    }

    public function getTemplateView(): string
    {
        $journal = $this->journal;
        if (!$journal) {
            return 'filament.loa_pdf.LOA_Argopuro.LOA_Argopuro';
        }

        $slug = $journal->slug;
        $mapping = [
            'medicnutricia' => 'Medic Nutricia',
        ];

        $folderName = $mapping[$slug] ?? \Illuminate\Support\Str::studly($slug);
        $view = "filament.loa_pdf.LOA_{$folderName}.LOA_{$folderName}";

        return view()->exists($view) ? $view : 'filament.loa_pdf.LOA_Argopuro.LOA_Argopuro';
    }

    public function getAcTemplateView(): string
    {
        $journal = $this->journal;
        if (!$journal) {
            return 'filament.ac.ac_pdf';
        }

        $folderName = \Illuminate\Support\Str::studly($journal->slug);
        $customView = "filament.ac.AC_{$folderName}";

        return view()->exists($customView) ? $customView : 'filament.ac.ac_pdf';
    }

    public function getPfcTemplateView(): string
    {
        $journal = $this->journal;
        if (!$journal) {
            return 'filament.pfc.pfc_pdf';
        }

        $folderName = \Illuminate\Support\Str::studly($journal->slug);
        $customView = "filament.pfc.PFC_{$folderName}";

        return view()->exists($customView) ? $customView : 'filament.pfc.pfc_pdf';
    }

    public function processReview(): void
    {
        $this->refresh();

        $journal = $this->journal;
        $defaultUrl = config('ojs.base_url');

        $this->update(['review_status' => 'processing', 'review_error_message' => null]);

        try {
            // Resolve AI service through manager
            $aiService = app('ai-review')->driver();

            // Perform Review
            $results = $aiService->review($this);

            $isExternal = $this->isExternal();
            $reviewStatus = $isExternal ? 'N/A' : 'reviewed';

            // Update Record
            $updates = [
                'structure_review' => $results['structure_review'] ?? null,
                'abstract_review' => $results['abstract_review'] ?? null,
                'introduction_review' => $results['introduction_review'] ?? null,
                'method_review' => $results['method_review'] ?? null,
                'results_review' => $results['results_review'] ?? null,
                'conclusion_review' => $results['conclusion_review'] ?? null,
                'bibliography_review' => $results['bibliography_review'] ?? null,
                'general_suggestions' => $results['general_suggestions'] ?? null,
                'review_status' => $reviewStatus,
                'status' => $this->status === 'Approved' ? 'Approved' : 'Pending',
            ];

            // Metadata updates from automated extraction
            if (!empty($results['detected_title'])) {
                $updates['title'] = $results['detected_title'];
            }
            if (!empty($results['detected_abstract'])) {
                $updates['abstract'] = $results['detected_abstract'];
            }
            if (!empty($results['detected_keywords'])) {
                $updates['keywords'] = is_array($results['detected_keywords']) ? implode(', ', $results['detected_keywords']) : $results['detected_keywords'];
            }
            if (!empty($results['detected_references'])) {
                $updates['references'] = $results['detected_references'];
            }

            if (!empty($results['detected_authors']) && is_array($results['detected_authors'])) {
                $updates['authors'] = $results['detected_authors'];
                $authorNames = [];
                foreach ($results['detected_authors'] as $authorItem) {
                    if (is_array($authorItem) && !empty($authorItem['name'])) {
                        $authorNames[] = trim($authorItem['name']);
                    }
                }
                if (!empty($authorNames)) {
                    $updates['author_name'] = implode(', ', $authorNames);
                }
            }

            // Fallback: If authors are still empty, try heuristic document extraction directly
            if (empty($this->authors) && empty($updates['authors'])) {
                $filePath = $this->file_path ?? $this->manuscript_file;
                if (!empty($filePath)) {
                    try {
                        $reviewService = app(\App\Services\GeminiReviewService::class);
                        $heuristicAuthors = $reviewService->extractAuthorsFromDocument($filePath, $updates['title'] ?? $this->title, $this);
                        if (!empty($heuristicAuthors)) {
                            $updates['authors'] = $heuristicAuthors;
                            $updates['author_name'] = implode(', ', array_column($heuristicAuthors, 'name'));
                        }
                    } catch (\Throwable $e) {
                        // ignore
                    }
                }
            }

            // Final fallback to user details if both automated and manual input are empty
            if (empty($this->authors) && empty($updates['authors'])) {
                $fallbackName = $this->user?->name ?? 'Author';
                if (preg_match('/\.[a-z0-9]{2,5}$/i', $fallbackName) || in_array(strtolower($fallbackName), ['admin', 'system', 'root', 'user'])) {
                    $fallbackName = 'Penulis Naskah';
                }
                $updates['authors'] = [
                    ['name' => $fallbackName, 'institution' => '']
                ];
                $updates['author_name'] = $fallbackName;
            }
            if (empty($this->email) && empty($updates['email'])) {
                $updates['email'] = $this->user?->email;
            }

            // Validasi batas maksimal 30 author
            $extractedAuthors = $updates['authors'] ?? $this->authors ?? [];
            $validAuthorCount = 0;
            if (is_array($extractedAuthors)) {
                foreach ($extractedAuthors as $authorItem) {
                    if (is_array($authorItem) && !empty(trim($authorItem['name'] ?? ''))) {
                        $validAuthorCount++;
                    }
                }
            }
            if ($validAuthorCount === 0 && !empty($updates['author_name'] ?? $this->author_name)) {
                $names = preg_split('/[,;]+/', $updates['author_name'] ?? $this->author_name);
                $validAuthorCount = count(array_filter(array_map('trim', $names)));
            }

            if ($validAuthorCount > 30) {
                $updates['review_status'] = 'rejected';
                $updates['review_error_message'] = "Jumlah penulis ({$validAuthorCount} author) melebihi batas maksimal yang diizinkan (maksimal 30 author). Silakan sesuaikan kembali naskah Anda.";
                $this->update($updates);

                if (!app()->runningInConsole()) {
                    \Filament\Notifications\Notification::make()
                        ->title('Pengajuan Ditolak (Maksimal 30 Author)')
                        ->body($updates['review_error_message'])
                        ->danger()
                        ->persistent()
                        ->send();
                }
                return;
            }

            $this->update($updates);
            $this->refresh();

            // Send Review Email (Only for internal journals)
            if (!$isExternal) {
                try {
                    \Illuminate\Support\Facades\Mail::to($this->email)->send(new \App\Mail\PreSubmissionReviewMail($this));
                    $this->update(['review_email_sent_at' => now()]);
                } catch (\Throwable $mailErr) {
                    \Illuminate\Support\Facades\Log::warning("Review email failed for Submission #{$this->id}: " . $mailErr->getMessage());
                }
            }

            // Alur baru: jika pembayaran sudah lunas, otomatis terbitkan LOA & kirim ke OJS setelah review + ekstraksi selesai
            if ($this->payment_status === 'paid' && $this->status !== 'Approved') {
                $this->approveAndProcess();
            }
        } catch (\Exception $e) {
            $this->update([
                'review_status' => 'failed',
                'review_error_message' => $e->getMessage(),
            ]);

            $errorMessage = ($e instanceof \DomainException || config('app.env') === 'local' || env('APP_ENV') === 'local')
                ? $e->getMessage()
                : 'Mohon maaf reviewer sedang sibuk, coba request ulang naskah ini dalam beberapa menit dengan menekan tombol "Request Again"';

            if (!app()->runningInConsole()) {
                \Filament\Notifications\Notification::make()
                    ->title('Gagal Memproses Review')
                    ->body($errorMessage)
                    ->danger()
                    ->send();
            }
        }
    }

    /**
     * Check whether full AI review / metadata extraction has already been completed.
     * Used for seamless backward compatibility with legacy submissions reviewed prior to payment.
     */
    public function hasCompletedReview(): bool
    {
        if ($this->review_status === 'reviewed') {
            return true;
        }

        if ($this->review_status === 'N/A' && (!empty($this->abstract) || !empty($this->references))) {
            return true;
        }

        return false;
    }

    /**
     * Lightweight pre-payment header extraction (Page 1 only: title & authors for QRIS pricing).
     * Saves ~97-98% AI tokens on unpaid drafts by deferring full review until payment succeeds.
     */
    public function extractPrePaymentHeader(): void
    {
        $this->refresh();

        // If already paid, run full review & publishing pipeline instead
        if ($this->payment_status === 'paid') {
            $this->processReview();
            return;
        }

        $this->update(['review_status' => 'processing', 'review_error_message' => null]);

        try {
            $filePath = $this->file_path ?? $this->manuscript_file;
            if (empty($filePath)) {
                throw new \Exception('File naskah tidak ditemukan.');
            }

            $reviewService = app(\App\Services\GeminiReviewService::class);
            $results = $reviewService->extractPrePaymentHeader($filePath, $this);

            $updates = [
                'review_status' => 'waiting_payment',
                'status' => $this->status === 'Approved' ? 'Approved' : 'Pending',
                'review_error_message' => null,
            ];

            if (!empty($results['detected_title'])) {
                $updates['title'] = $results['detected_title'];
            }

            if (!empty($results['detected_authors']) && is_array($results['detected_authors'])) {
                $updates['authors'] = $results['detected_authors'];
                $authorNames = [];
                foreach ($results['detected_authors'] as $authorItem) {
                    if (is_array($authorItem) && !empty($authorItem['name'])) {
                        $authorNames[] = trim($authorItem['name']);
                    }
                }
                if (!empty($authorNames)) {
                    $updates['author_name'] = implode(', ', $authorNames);
                }
            }

            // Fallback to user details if no author was detected
            if (empty($this->authors) && empty($updates['authors'])) {
                $fallbackName = $this->user?->name ?? 'Author';
                if (preg_match('/\.[a-z0-9]{2,5}$/i', $fallbackName) || in_array(strtolower($fallbackName), ['admin', 'system', 'root', 'user'])) {
                    $fallbackName = 'Penulis Naskah';
                }
                $updates['authors'] = [
                    ['name' => $fallbackName, 'institution' => ''],
                ];
                $updates['author_name'] = $fallbackName;
            }

            if (empty($this->email)) {
                $updates['email'] = $this->user?->email;
            }

            // Validate max 30 authors before payment
            $extractedAuthors = $updates['authors'] ?? $this->authors ?? [];
            $validAuthorCount = 0;
            if (is_array($extractedAuthors)) {
                foreach ($extractedAuthors as $authorItem) {
                    if (is_array($authorItem) && !empty(trim($authorItem['name'] ?? ''))) {
                        $validAuthorCount++;
                    }
                }
            }
            if ($validAuthorCount === 0 && !empty($updates['author_name'] ?? $this->author_name)) {
                $names = preg_split('/[,;]+/', $updates['author_name'] ?? $this->author_name);
                $validAuthorCount = count(array_filter(array_map('trim', $names)));
            }

            if ($validAuthorCount > 30) {
                $updates['review_status'] = 'rejected';
                $updates['review_error_message'] = "Jumlah penulis ({$validAuthorCount} author) melebihi batas maksimal yang diizinkan (maksimal 30 author). Silakan sesuaikan kembali naskah Anda.";
                $this->update($updates);
                return;
            }

            $this->update($updates);
        } catch (\Throwable $e) {
            $this->update([
                'review_status' => 'failed',
                'review_error_message' => $e->getMessage(),
            ]);
            \Illuminate\Support\Facades\Log::warning("Pre-payment header extraction failed for Submission #{$this->id}: " . $e->getMessage());
        }
    }

    /**
     * Dispatch lightweight pre-payment header extraction in the background.
     */
    public function extractHeaderInBackground(): void
    {
        $this->update([
            'review_status' => 'processing',
            'review_error_message' => null,
        ]);

        $id = (int) $this->id;
        $artisanPath = base_path('artisan');

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            pclose(popen("start /B php \"" . $artisanPath . "\" submission:extract-header " . $id . " > NUL", "r"));
        } else {
            exec("php \"" . $artisanPath . "\" submission:extract-header " . $id . " < /dev/null > /dev/null 2>&1 &");
        }
    }

    /**
     * Trigger submission review process in the background.
     *
     * @return void
     */
    public function processReviewInBackground(): void
    {
        $this->update([
            'review_status' => 'processing',
            'review_error_message' => null,
        ]);

        $id = (int) $this->id;
        $artisanPath = base_path('artisan');

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Windows background execution
            pclose(popen("start /B php \"" . $artisanPath . "\" submission:process-review " . $id . " > NUL", "r"));
        } else {
            // Linux/Unix background execution - redirect stdin (< /dev/null) to completely detach from PHP-FPM
            exec("php \"" . $artisanPath . "\" submission:process-review " . $id . " < /dev/null > /dev/null 2>&1 &");
        }
    }

    public function isExternal(): bool
    {
        $ojsUrl = $this->journal?->ojs_base_url;
        if (empty($ojsUrl)) {
            return false;
        }

        $host = parse_url($ojsUrl, PHP_URL_HOST);
        if (empty($host)) {
            $host = str_replace(['https://', 'http://', '/'], '', $ojsUrl);
        }

        return in_array($host, ['pjlsedu.com', 'ijefijournal.com']);
    }

    public function sendApprovalEmail(): void
    {
        if ($this->isExternal()) {
            \Illuminate\Support\Facades\Mail::to($this->email)->send(new \App\Mail\ExternalSubmissionApproved($this));
        } else {
            \Illuminate\Support\Facades\Mail::to($this->email)->send(new \App\Mail\SubmissionApproved($this));
        }
    }

    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function latestPayment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    public function isPaid(): bool
    {
        return $this->payment_status === 'paid';
    }

    /**
     * Get the associated paid bulk payment if this submission was paid via bulk QRIS.
     */
    public function getBulkPayment(): ?Payment
    {
        $direct = $this->payments()->where('type', 'bulk_submission')->where('payment_status', 'paid')->first();
        if ($direct) {
            return $direct;
        }

        $item = PaymentItem::where('submission_id', $this->id)
            ->whereHas('payment', fn($q) => $q->where('type', 'bulk_submission')->where('payment_status', 'paid'))
            ->with('payment')
            ->first();

        return $item?->payment;
    }

    /**
     * Approve submission and trigger automated tasks (DOI generation & OJS submission).
     */
    public function approveAndProcess(): void
    {
        $hasDoi = (bool) $this->want_doi;

        $updateData = [
            'status' => 'Approved',
            'approved_date' => now(),
            'has_doi' => $hasDoi,
        ];

        if ($this->review_status === 'failed') {
            $updateData['review_status'] = 'N/A';
        }

        $this->update($updateData);

        // If DOI is requested and not yet generated, generate immediately
        if ($hasDoi && empty($this->repository_identifier)) {
            try {
                $identifierService = new \App\Services\RepositoryIdentifierService();
                $identifier = $identifierService->generate($this);

                $repoUrl = rtrim(config('services.repo_url', 'http://127.0.0.1:8001'), '/');
                $redirectUrl = $repoUrl . '/' . $identifier;
                $landingPage = "/article/submission-{$this->id}";

                $this->update([
                    'repository_identifier' => $identifier,
                    'repository_landing_page' => $landingPage,
                    'repository_redirect_url' => $redirectUrl,
                    'repository_identifier_status' => 'active',
                    'repository_identifier_generated_at' => now(),
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Auto-approve: DOI generation failed for Submission #{$this->id}: " . $e->getMessage());
            }
        }

        // Send approval email
        try {
            $this->sendApprovalEmail();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Auto-approve: Approval email failed for Submission #{$this->id}: " . $e->getMessage());
        }

        // Run OJS Submission in background
        try {
            \App\Services\OjsSubmissionService::submitInBackground($this);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Auto-approve: OJS integration dispatch failed for Submission #{$this->id}: " . $e->getMessage());
        }
    }
}
