<?php

namespace App\Filament\Resources\Submissions\Pages;

use App\Filament\Resources\Submissions\SubmissionResource;
use App\Models\Submission;
use App\Services\GeminiReviewService;
use App\Services\PaymentGateways\PaymentGatewayManager;
use App\Services\SubmissionPricingService;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;

class ReplacePdfSubmission extends Page implements HasForms
{
    use InteractsWithRecord;
    use InteractsWithForms;

    protected static string $resource = SubmissionResource::class;

    protected string $view = 'filament.resources.submissions.pages.replace-pdf-submission';

    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $currentUser = Auth::user();
        if ($this->record->user_id !== $currentUser->id && !$currentUser->hasAnyRole(['super_admin', 'ryu_dev'])) {
            abort(403, 'Anda tidak memiliki akses ke halaman ini.');
        }

        if ($this->record->ojs_status !== 'submitted') {
            Notification::make()
                ->title('Fitur Tidak Tersedia')
                ->body('Penggantian PDF hanya tersedia jika status naskah di OJS adalah Submitted.')
                ->warning()
                ->send();
            $this->redirect(SubmissionResource::getUrl('view', ['record' => $this->record]));
            return;
        }

        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                FileUpload::make('new_manuscript_file')
                    ->label('Upload File PDF Naskah Baru')
                    ->acceptedFileTypes(['application/pdf'])
                    ->disk('public')
                    ->directory('temp_replace_pdf')
                    ->getUploadedFileNameForStorageUsing(
                        fn(\Livewire\Features\SupportFileUploads\TemporaryUploadedFile $file): string => \App\Support\FilenameSanitizer::fromUploadedFile($file)
                    )
                    ->required()
                    ->uploadingMessage('Uploading file...')
                    ->helperText('Format PDF saja. Pastikan naskah sesuai dengan template jurnal yang ditentukan dan jumlah penulis sama dengan naskah awal.'),
            ])
            ->statePath('data');
    }

    public function submit(): void
    {
        $state = $this->form->getState();
        $rawFile = $state['new_manuscript_file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = reset($rawFile);
        }

        if (!$rawFile) {
            $this->dispatch('submit-error');
            Notification::make()
                ->title('File Tidak Ditemukan')
                ->body('Mohon unggah file PDF naskah baru terlebih dahulu.')
                ->danger()
                ->send();
            return;
        }

        $relativePublicPath = null;
        $fullPath = null;

        $targetUniqueName = 'replace_sub_' . $this->record->id . '_' . time() . '_' . Str::random(6) . '.pdf';
        $targetRelativePath = 'temp_replace_pdf/' . $targetUniqueName;

        if (is_object($rawFile)) {
            $content = null;
            if (method_exists($rawFile, 'getRealPath') && file_exists($rawFile->getRealPath())) {
                $content = file_get_contents($rawFile->getRealPath());
            } elseif (method_exists($rawFile, 'get')) {
                $content = $rawFile->get();
            } elseif (method_exists($rawFile, 'readStream')) {
                $content = stream_get_contents($rawFile->readStream());
            }

            if ($content !== null) {
                Storage::disk('public')->put($targetRelativePath, $content);
                $relativePublicPath = $targetRelativePath;
                $fullPath = Storage::disk('public')->path($targetRelativePath);
            }
        } elseif (is_string($rawFile)) {
            $rawFileClean = trim($rawFile);
            $rawFileDecoded = urldecode($rawFileClean);
            $baseName = basename($rawFileDecoded);

            // Priority 1: Check Livewire temporary directories for newly uploaded file
            $livewireLocations = [
                storage_path('app/private/livewire-tmp/' . $rawFileClean),
                storage_path('app/private/livewire-tmp/' . $baseName),
                storage_path('app/livewire-tmp/' . $rawFileClean),
                storage_path('app/livewire-tmp/' . $baseName),
            ];

            foreach ($livewireLocations as $loc) {
                if (file_exists($loc) && !is_dir($loc)) {
                    Storage::disk('public')->put($targetRelativePath, file_get_contents($loc));
                    $relativePublicPath = $targetRelativePath;
                    $fullPath = Storage::disk('public')->path($targetRelativePath);
                    break;
                }
            }

            // Priority 2: Check stored path on public disk
            if (!$fullPath) {
                $publicLocations = [
                    $rawFileClean,
                    $rawFileDecoded,
                    'temp_replace_pdf/' . ltrim($rawFileClean, '/'),
                    'temp_replace_pdf/' . ltrim($rawFileDecoded, '/'),
                ];

                foreach ($publicLocations as $loc) {
                    if (Storage::disk('public')->exists($loc)) {
                        Storage::disk('public')->put($targetRelativePath, Storage::disk('public')->get($loc));
                        $relativePublicPath = $targetRelativePath;
                        $fullPath = Storage::disk('public')->path($targetRelativePath);
                        break;
                    }
                }
            }

            // Priority 3: Fallback check anywhere in storage_path
            if (!$fullPath) {
                $fallbackLocations = [
                    storage_path('app/public/' . $rawFileClean),
                    storage_path('app/public/' . $rawFileDecoded),
                    storage_path('app/public/temp_replace_pdf/' . $rawFileClean),
                    storage_path('app/public/temp_replace_pdf/' . $baseName),
                    storage_path('app/private/' . $rawFileClean),
                    storage_path('app/' . $rawFileClean),
                ];

                foreach ($fallbackLocations as $loc) {
                    if (file_exists($loc) && !is_dir($loc)) {
                        Storage::disk('public')->put($targetRelativePath, file_get_contents($loc));
                        $relativePublicPath = $targetRelativePath;
                        $fullPath = Storage::disk('public')->path($targetRelativePath);
                        break;
                    }
                }
            }
        }

        if (!$relativePublicPath || !$fullPath || !file_exists($fullPath)) {
            $this->dispatch('submit-error');
            Notification::make()
                ->title('File Tidak Ditemukan')
                ->body('Berkas PDF tidak dapat diakses pada server. Silakan coba pilih dan unggah ulang berkas PDF Anda.')
                ->danger()
                ->send();
            return;
        }

        // 1. Validasi Kesesuaian Template Jurnal
        $journal = $this->record->journal;
        if ($journal) {
            try {
                $parser = new Parser();
                $pdf = $parser->parseFile($fullPath);
                $pages = $pdf->getPages();
                if (empty($pages)) {
                    throw new \Exception('Berkas PDF kosong atau rusak.');
                }

                $firstPageText = $pages[0]->getText();
                if (empty(trim($firstPageText))) {
                    throw new \Exception('Teks naskah tidak dapat terbaca. Pastikan Anda mengunggah naskah digital (bukan hasil scan/foto) yang disalin ke template.');
                }

                $text = strtolower($firstPageText);
                $slug = strtolower($journal->slug ?? '');
                $name = strtolower($journal->name ?? '');
                $nameParts = explode(':', $journal->name ?? '');
                $firstWord = strtolower(trim($nameParts[0] ?? ''));

                if (!empty($journal->identifier)) {
                    $dbKeywords = array_map('trim', explode(',', $journal->identifier));
                    $missingKeywords = [];

                    foreach ($dbKeywords as $kw) {
                        if (!empty($kw) && !str_contains($text, strtolower($kw))) {
                            $missingKeywords[] = $kw;
                        }
                    }

                    if (!empty($missingKeywords)) {
                        throw new \Exception("Pastikan naskah artikel disesuaikan dengan template {$journal->name} yang sudah disediakan.");
                    }
                } else {
                    $found = false;
                    if (!empty($slug) && str_contains($text, $slug))
                        $found = true;
                    if (!empty($name) && str_contains($text, $name))
                        $found = true;
                    if (!empty($firstWord) && str_contains($text, $firstWord))
                        $found = true;

                    if (!$found) {
                        throw new \Exception("Pastikan naskah artikel disesuaikan dengan template {$journal->name} yang sudah disediakan.");
                    }
                }
            } catch (\Throwable $e) {
                if (Storage::disk('public')->exists($relativePublicPath)) {
                    Storage::disk('public')->delete($relativePublicPath);
                }
                $this->form->fill(['new_manuscript_file' => null]);
                $this->dispatch('submit-error');
                Notification::make()
                    ->title('Format Template Tidak Sesuai')
                    ->body($e->getMessage())
                    ->danger()
                    ->persistent()
                    ->send();
                return;
            }
        }

        // 2. Validasi Jumlah Penulis
        $pricingService = app(SubmissionPricingService::class);
        $currentAuthorCount = $pricingService->getAuthorCount($this->record);

        try {
            $reviewService = app(GeminiReviewService::class);
            $extracted = $reviewService->extractMetadataFromFile($relativePublicPath, $this->record->isExternal());
            $newAuthors = $extracted['detected_authors'] ?? [];
            $newAuthorCount = count(array_filter($newAuthors, fn($a) => !empty(trim($a['name'] ?? ''))));
            if ($newAuthorCount === 0) {
                $newAuthorCount = 1;
            }
        } catch (\Throwable $e) {
            $newAuthorCount = $currentAuthorCount;
        }

        if ($newAuthorCount !== $currentAuthorCount) {
            if (Storage::disk('public')->exists($relativePublicPath)) {
                Storage::disk('public')->delete($relativePublicPath);
            }
            $this->form->fill(['new_manuscript_file' => null]);
            $this->dispatch('submit-error');
            Notification::make()
                ->title('Perubahan Jumlah Penulis Ditolak')
                ->body("Jumlah penulis pada file PDF baru terdeteksi {$newAuthorCount} orang, sedangkan naskah awal memiliki {$currentAuthorCount} orang. Fitur Ganti PDF tidak mengizinkan penambahan atau pengurangan jumlah penulis.")
                ->danger()
                ->persistent()
                ->send();
            return;
        }

        // 3. Buat Tagihan Pembayaran & Arahkan ke Payment
        $qrisService = app(PaymentGatewayManager::class);
        try {
            $qrisService->getOrCreateReplacePdfPayment($this->record, $relativePublicPath);

            Notification::make()
                ->title('Verifikasi Berhasil')
                ->body('File naskah dan jumlah penulis telah sesuai. Mengarahkan ke halaman pembayaran...')
                ->success()
                ->send();

            $this->redirect(SubmissionResource::getUrl('payment.replace_pdf', ['record' => $this->record]));
        } catch (\Throwable $e) {
            $this->dispatch('submit-error');
            Notification::make()
                ->title('Gagal Membuat Tagihan Pembayaran')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function getTitle(): string
    {
        return 'Ganti File PDF Naskah ' . $this->record->id;
    }

    public function getBreadcrumbs(): array
    {
        return [
            SubmissionResource::getUrl('index') => 'Submissions',
            SubmissionResource::getUrl('view', ['record' => $this->record]) => (string) $this->record->id,
            '' => 'Ganti PDF Naskah',
        ];
    }
}
