<?php

namespace App\Services;

use App\Models\Journal;
use App\Models\Submission;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OjsSubmissionService
{
    protected static ?bool $originColumnsExist = null;

    protected static function hasOriginColumns(): bool
    {
        if (self::$originColumnsExist === null) {
            try {
                self::$originColumnsExist = Schema::hasColumn('submissions', 'ojs_base_url')
                    && Schema::hasColumn('submissions', 'ojs_journal_path');
            } catch (\Throwable $e) {
                self::$originColumnsExist = false;
            }
        }

        return self::$originColumnsExist;
    }

    /**
     * Extract OJS base URL, journal path, and optional submission ID from an OJS URL
     * (e.g., https://a.com/index.php/argopuro/article/view/123 or https://a.com/argopuro/workflow/index/123/5).
     *
     * @return array{base_url: string, journal_path: ?string, submission_id: ?string}|null
     */
    public static function parseOjsOriginFromUrl(?string $url): ?array
    {
        if (empty($url)) {
            return null;
        }

        $parsed = parse_url(trim($url));
        if (empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }

        $origin = $parsed['scheme'] . '://' . $parsed['host']
            . (isset($parsed['port']) ? ':' . $parsed['port'] : '');

        $rawPath = trim($parsed['path'] ?? '', '/');
        $segments = $rawPath !== '' ? explode('/', $rawPath) : [];

        $baseUrl = $origin;
        $journalPath = null;
        $submissionId = null;

        $routeMarkers = ['article', 'workflow', 'loa-api', 'authordashboard', 'submission', 'submissions', 'issue'];

        $indexPos = null;
        foreach ($segments as $i => $seg) {
            if (strtolower($seg) === 'index.php') {
                $indexPos = $i;
                break;
            }
        }

        if ($indexPos !== null) {
            $prefixSegments = array_slice($segments, 0, $indexPos);
            if (!empty($prefixSegments)) {
                $baseUrl = $origin . '/' . implode('/', $prefixSegments);
            }

            $candidatePath = $segments[$indexPos + 1] ?? null;
            if (!empty($candidatePath) && !in_array(strtolower($candidatePath), $routeMarkers, true)) {
                $journalPath = $candidatePath;
            }

            $afterJournal = array_slice($segments, $indexPos + 2);
            $submissionId = self::extractSubmissionIdFromSegments($afterJournal);
        } else {
            $markerPos = null;
            foreach ($segments as $i => $seg) {
                if (in_array(strtolower($seg), $routeMarkers, true)) {
                    $markerPos = $i;
                    break;
                }
            }

            if ($markerPos !== null && $markerPos >= 1) {
                $journalPath = $segments[$markerPos - 1];
                $prefixSegments = array_slice($segments, 0, $markerPos - 1);
                if (!empty($prefixSegments)) {
                    $baseUrl = $origin . '/' . implode('/', $prefixSegments);
                }

                $afterJournal = array_slice($segments, $markerPos);
                $submissionId = self::extractSubmissionIdFromSegments($afterJournal);
            } elseif (!empty($segments)) {
                $last = end($segments);
                if (!empty($last) && !in_array(strtolower($last), $routeMarkers, true)) {
                    $journalPath = $last;
                    $prefixSegments = array_slice($segments, 0, -1);
                    if (!empty($prefixSegments)) {
                        $baseUrl = $origin . '/' . implode('/', $prefixSegments);
                    }
                }
            }
        }

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'journal_path' => $journalPath,
            'submission_id' => $submissionId,
        ];
    }

    protected static function extractSubmissionIdFromSegments(array $segments): ?string
    {
        $count = count($segments);
        for ($i = 0; $i < $count; $i++) {
            $seg = strtolower($segments[$i]);
            if (
                in_array($seg, ['article', 'workflow', 'authordashboard'], true)
                && isset($segments[$i + 2])
                && ctype_digit($segments[$i + 2])
            ) {
                return $segments[$i + 2];
            }
        }

        return null;
    }

    /**
     * Resolve the target OJS server, journal path, secret key, and submission ID for a submission.
     * Prioritizes the submission's pinned origin OJS (saved snapshot or parsed from publication_link)
     * so follow-up syncs (DOI add-on, Replace PDF, Edit) always update the original OJS instance
     * instead of creating duplicate submissions on a newly changed journal URL.
     *
     * @return array{base_url: string, journal_path: string, secret_key: string, ojs_submission_id: ?string, endpoint_url: string}
     * @throws \Exception
     */
    public function resolveOjsTarget(Submission $submission): array
    {
        $journal = $submission->journal;
        if (!$journal) {
            throw new \Exception('Journal association not found for this submission.');
        }

        $parsedLink = self::parseOjsOriginFromUrl($submission->publication_link);
        $isExistingOnOjs = $submission->ojs_status === 'submitted'
            || !empty($submission->ojs_submission_id)
            || !empty($submission->ojs_base_url)
            || !empty($parsedLink['base_url']);

        // 1. Resolve Base URL: pinned snapshot -> parsed from publication_link -> current journal config
        $baseUrl = null;
        if (!empty($submission->ojs_base_url)) {
            $baseUrl = rtrim($submission->ojs_base_url, '/');
        } elseif ($isExistingOnOjs && !empty($parsedLink['base_url'])) {
            $baseUrl = rtrim($parsedLink['base_url'], '/');
        } else {
            $baseUrl = rtrim((string) ($journal->ojs_base_url ?: config('ojs.base_url')), '/');
        }

        if (empty($baseUrl)) {
            throw new \Exception('OJS Base URL is not configured.');
        }

        // 2. Resolve Journal Path: pinned snapshot -> parsed from publication_link -> current journal link/slug
        $journalPath = null;
        if (!empty($submission->ojs_journal_path)) {
            $journalPath = trim($submission->ojs_journal_path, '/');
        } elseif ($isExistingOnOjs && !empty($parsedLink['journal_path'])) {
            $journalPath = trim($parsedLink['journal_path'], '/');
        } else {
            $journalPath = $journal->slug;
            if (!empty($journal->link)) {
                $parsedJournalLink = parse_url($journal->link);
                if (isset($parsedJournalLink['path'])) {
                    $pathParts = explode('/', trim($parsedJournalLink['path'], '/'));
                    $lastPart = end($pathParts);
                    if (!empty($lastPart) && $lastPart !== 'index.php') {
                        $journalPath = $lastPart;
                    }
                }
            }
        }

        if (empty($journalPath)) {
            throw new \Exception('Journal slug/path is not configured.');
        }

        // 3. Anti-duplicate guard: never send an already-published submission to a different OJS host
        if ($isExistingOnOjs && !empty($parsedLink['base_url'])) {
            $originHost = strtolower((string) parse_url($parsedLink['base_url'], PHP_URL_HOST));
            $targetHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
            if ($originHost && $targetHost && $originHost !== $targetHost) {
                throw new \Exception("Sync dibatalkan untuk mencegah duplikasi: target OJS ({$targetHost}) berbeda dengan OJS asal naskah ({$originHost}).");
            }
        }

        // 4. Resolve OJS Submission ID (fallback to ID extracted from publication_link if column is empty)
        $ojsSubmissionId = !empty($submission->ojs_submission_id)
            ? (string) $submission->ojs_submission_id
            : ($parsedLink['submission_id'] ?? null);

        // 5. Resolve Secret Key matching the target host (falls back to default config('ojs.secret_key'))
        $targetHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $journalHost = strtolower((string) parse_url($journal->ojs_base_url ?: config('ojs.base_url'), PHP_URL_HOST));

        if ($targetHost && $targetHost === $journalHost) {
            $secretKey = $journal->ojs_secret_key ?: config('ojs.secret_key');
        } else {
            $matchingSecret = null;
            try {
                $matchingSecret = Journal::query()
                    ->whereNotNull('ojs_secret_key')
                    ->where('ojs_secret_key', '<>', '')
                    ->get()
                    ->first(fn ($j) => strtolower((string) parse_url($j->ojs_base_url ?: '', PHP_URL_HOST)) === $targetHost)
                    ?->ojs_secret_key;
            } catch (\Throwable $e) {
                $matchingSecret = null;
            }
            $secretKey = $matchingSecret ?: config('ojs.secret_key');
        }

        if (empty($secretKey)) {
            throw new \Exception('OJS Secret Key is not configured.');
        }

        // 6. Build API endpoint URL cleanly without duplicating journalPath or index.php
        if (str_ends_with(strtolower($baseUrl), '/' . strtolower($journalPath))) {
            $endpointUrl = "{$baseUrl}/loa-api/submissions";
        } elseif (!str_contains($baseUrl, 'index.php')) {
            $endpointUrl = "{$baseUrl}/index.php/{$journalPath}/loa-api/submissions";
        } else {
            $endpointUrl = "{$baseUrl}/{$journalPath}/loa-api/submissions";
        }

        return [
            'base_url' => $baseUrl,
            'journal_path' => $journalPath,
            'secret_key' => $secretKey,
            'ojs_submission_id' => $ojsSubmissionId,
            'endpoint_url' => $endpointUrl,
        ];
    }
    /**
     * Submit a submission to OJS.
     *
     * @param Submission $submission
     * @return array
     * @throws \Throwable
     */
    public function submit(Submission $submission): array
    {
        if (!config('ojs.enabled')) {
            Log::info("OJS integration is disabled. Skipping submission ID: {$submission->id}");
            return [
                'success' => true,
                'message' => 'OJS integration disabled, skipped.',
            ];
        }

        try {
            // If has_doi is true and repository_identifier is empty, generate it!
            if ($submission->has_doi && empty($submission->repository_identifier)) {
                $identifierService = new \App\Services\RepositoryIdentifierService();
                $identifier = $identifierService->generate($submission);
                
                $repoUrl = rtrim(config('services.repo_url', 'http://127.0.0.1:8001'), '/');
                $redirectUrl = $repoUrl . '/' . $identifier;
                $landingPage = "/article/submission-{$submission->id}";
                
                $submission->update([
                    'repository_identifier' => $identifier,
                    'repository_landing_page' => $landingPage,
                    'repository_redirect_url' => $redirectUrl,
                    'repository_identifier_status' => 'active',
                    'repository_identifier_generated_at' => now(),
                ]);
                $submission->refresh();
            }

            // Update tracking to pending only if not already submitted
            if ($submission->ojs_status !== 'submitted') {
                $submission->update([
                    'ojs_status' => 'pending',
                    'ojs_synced_at' => now(),
                    'ojs_error_message' => null,
                ]);
            }

            $target = $this->resolveOjsTarget($submission);
            $baseUrl = $target['base_url'];
            $secretKey = $target['secret_key'];
            $journalPath = $target['journal_path'];
            $resolvedOjsSubmissionId = $target['ojs_submission_id'];
            $url = $target['endpoint_url'];

            // Construct LOA Number & LOA Date
            $loaNumber = sprintf(
                '%s/CIB%03d/LOA%03d',
                $submission->created_at ? $submission->created_at->format('Y') : now()->format('Y'),
                $submission->journal_id,
                $submission->id
            );

            $loaDate = $submission->date_of_loa ? $submission->date_of_loa->format('Y-m-d') : now()->format('Y-m-d');

            // Parse volume, number, year from volume text
            $vol = null;
            $no = null;
            $year = null;
            if ($submission->volume && preg_match('/Vol\.\s*(.*?)\s+No\.\s*(.*?)\s+(?:Tahun\s+|\()(.*?)\)?$/i', $submission->volume, $matches)) {
                $vol = $matches[1] ?? null;
                $no = $matches[2] ?? null;
                $year = $matches[3] ?? null;
            }

            $pdfUrl = $submission->manuscript_file ? \Illuminate\Support\Facades\Storage::disk('public')->url($submission->manuscript_file) : null;
            if ($pdfUrl) {
                $version = $submission->updated_at ? $submission->updated_at->timestamp : time();
                $pdfUrl .= '?v=' . $version;
            }

            // Prepare Payload
            $payload = [
                'secret' => $secretKey,
                'journal_path' => $journalPath,
                'title' => $submission->title,
                'abstract' => $submission->abstract,
                'keywords' => $submission->keywords,
                'author_name' => $submission->author_name,
                'email' => $submission->email,
                'institution' => null,
                'loa_number' => $loaNumber,
                'loa_date' => $loaDate,
                'pdf_url' => $pdfUrl,
                'volume' => $vol,
                'number' => $no,
                'year' => $year,
                'references' => $submission->references,
                'authors' => $submission->authors,
                'doi' => $submission->repository_redirect_url ?? null,
                'repository_identifier' => $submission->repository_identifier ?? null,
                'ojs_submission_id' => $resolvedOjsSubmissionId,
            ];

            $payload = $this->sanitizeUtf8($payload);

            Log::info("Sending submission ID: {$submission->id} to OJS URL: {$url}", [
                'ojs_submission_id' => $resolvedOjsSubmissionId,
                'pinned_ojs_base_url' => $baseUrl,
                'pinned_ojs_journal_path' => $journalPath,
            ]);

            // Send POST request with 90s timeout to accommodate slow mail sending / file downloads in OJS
            $response = Http::withHeaders([
                'Accept' => 'application/json',
            ])->timeout(90)->post($url, $payload);

            if ($response->failed()) {
                $status = $response->status();
                $body = $response->body();
                $errorMessage = "HTTP request failed with status {$status}: {$body}";
                throw new \Exception($errorMessage);
            }

            $responseJson = $response->json();
            if (empty($responseJson) || !isset($responseJson['success']) || !$responseJson['success']) {
                $msg = $responseJson['message'] ?? 'Unknown API error response';
                throw new \Exception("OJS API returned failure: {$msg}");
            }

            $ojsSubmissionId = $responseJson['submission_id'] ?? $responseJson['submissionId'] ?? $resolvedOjsSubmissionId;
            $articleUrl = $responseJson['article_url'] ?? null;
            $resolvedVolume = $responseJson['volume'] ?? null;

            // Preserve existing publication_link on same host if API doesn't return article_url on update
            $publicationLink = $articleUrl;
            if (empty($publicationLink) && !empty($submission->publication_link)) {
                $existingHost = strtolower((string) parse_url($submission->publication_link, PHP_URL_HOST));
                $currentHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
                if ($existingHost && $existingHost === $currentHost) {
                    $publicationLink = $submission->publication_link;
                }
            }
            if (empty($publicationLink) && $ojsSubmissionId) {
                if (str_ends_with(strtolower($baseUrl), '/' . strtolower($journalPath))) {
                    $publicationLink = "{$baseUrl}/workflow/index/{$ojsSubmissionId}/5";
                } elseif (!str_contains($baseUrl, 'index.php')) {
                    $publicationLink = "{$baseUrl}/index.php/{$journalPath}/workflow/index/{$ojsSubmissionId}/5";
                } else {
                    $publicationLink = "{$baseUrl}/{$journalPath}/workflow/index/{$ojsSubmissionId}/5";
                }
            }

            $ojsUsername = !empty($responseJson['ojs_username'])
                ? $responseJson['ojs_username']
                : ($submission->ojs_username ?: strstr($submission->email, '@', true));

            $ojsPassword = !empty($responseJson['ojs_password'])
                ? $responseJson['ojs_password']
                : $submission->ojs_password;

            // Update submission tracking status on success and pin OJS origin permanently
            $updateData = [
                'ojs_status' => 'submitted',
                'ojs_submission_id' => $ojsSubmissionId,
                'ojs_synced_at' => now(),
                'ojs_error_message' => null,
                'publication_link' => $publicationLink,
                'volume' => $submission->volume ?: $resolvedVolume,
                'ojs_username' => $ojsUsername,
                'ojs_password' => $ojsPassword,
            ];

            if (self::hasOriginColumns()) {
                $updateData['ojs_base_url'] = $submission->ojs_base_url ?: $baseUrl;
                $updateData['ojs_journal_path'] = $submission->ojs_journal_path ?: $journalPath;
            }

            $submission->update($updateData);

            // Trigger Email sending now that it's successfully pushed/published on OJS
            try {
                $submission->sendApprovalEmail();
            } catch (\Throwable $mailError) {
                Log::error("Failed to send approval email after OJS sync for submission ID: {$submission->id}. Error: {$mailError->getMessage()}");
            }

            Log::info("OJS integration succeeded for submission ID: {$submission->id}. OJS Submission ID: {$ojsSubmissionId}");

            // Sync to Repository
            try {
                self::publishToRepository($submission);
            } catch (\Throwable $repoError) {
                Log::error("Failed to publish to Repository for submission ID: {$submission->id}. Error: {$repoError->getMessage()}");
            }

            return [
                'success' => true,
                'message' => 'OJS submission created successfully',
                'ojs_submission_id' => $ojsSubmissionId,
            ];

        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage();
            Log::error("OJS integration failed for submission ID: {$submission->id}. Error: {$errorMessage}");

            $submission->update([
                'ojs_status' => $submission->ojs_submission_id ? 'submitted' : 'failed',
                'ojs_synced_at' => now(),
                'ojs_error_message' => $errorMessage,
            ]);

            throw $e;
        }
    }

    /**
     * Publish article to Repository database via API.
     *
     * @param Submission $submission
     * @return void
     * @throws \Exception
     */
    public static function publishToRepository(Submission $submission): void
    {
        $repoUrl = rtrim(config('services.repo_url', 'http://127.0.0.1:8001'), '/');
        $apiToken = config('services.repo_api_token');

        if (empty($apiToken)) {
            \Illuminate\Support\Facades\Log::warning("Repository API token not set, skipping publish for submission ID: {$submission->id}");
            return;
        }

        $pdfUrl = $submission->manuscript_file ? \Illuminate\Support\Facades\Storage::disk('public')->url($submission->manuscript_file) : null;

        $payload = [
            'identifier' => $submission->repository_identifier,
            'title' => $submission->title,
            'abstract' => $submission->abstract,
            'keywords' => $submission->keywords,
            'author_name' => $submission->author_name,
            'authors' => $submission->authors,
            'journal_name' => $submission->journal?->name ?? 'Jurnal CIB',
            'journal_issn' => $submission->journal?->issn ?? '',
            'volume' => $submission->volume,
            'publication_date' => $submission->approved_date ?? now()->toDateString(),
            'pdf_path' => $submission->manuscript_file,
            'pdf_url' => $pdfUrl,
            'original_article_url' => $submission->publication_link,
            'references' => $submission->references,
        ];

        $response = \Illuminate\Support\Facades\Http::withToken($apiToken)
            ->withHeaders(['Accept' => 'application/json'])
            ->post($repoUrl . '/api/v1/articles/publish', $payload);

        if ($response->failed()) {
            throw new \Exception("Repo API failed: " . $response->status() . " - " . $response->body());
        }

        \Illuminate\Support\Facades\Log::info("Successfully published submission ID: {$submission->id} to Repository.");
    }

    /**
     * Dispatch OJS submission to a background CLI command.
     *
     * @param Submission $submission
     * @return void
     */
    public static function submitInBackground(Submission $submission): void
    {
        // Only set state to pending if not already submitted
        if ($submission->ojs_status !== 'submitted') {
            $submission->update([
                'ojs_status' => 'pending',
                'ojs_synced_at' => now(),
                'ojs_error_message' => null,
            ]);
        }

        $id = (int) $submission->id;
        $artisanPath = base_path('artisan');

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Windows background execution
            pclose(popen("start /B php \"" . $artisanPath . "\" submission:sync-ojs " . $id . " > NUL", "r"));
        } else {
            // Linux/Unix background execution - redirect stdin (< /dev/null) to completely detach from PHP-FPM
            exec("php \"" . $artisanPath . "\" submission:sync-ojs " . $id . " < /dev/null > /dev/null 2>&1 &");
        }
    }

    /**
     * Convert 4-byte mathematical alphanumeric characters to standard ASCII equivalents,
     * and strip any remaining 4-byte characters to prevent database errors on OJS
     * systems using 3-byte utf8 encoding.
     *
     * @param mixed $value
     * @return mixed
     */
    protected function sanitizeUtf8(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $val) {
                $value[$key] = $this->sanitizeUtf8($val);
            }
            return $value;
        }

        if (is_string($value)) {
            // Convert common mathematical alphanumeric characters to standard ASCII
            $value = preg_replace_callback('/[\x{1D400}-\x{1D7FF}]/u', function ($matches) {
                $char = $matches[0];
                $code = mb_ord($char, 'UTF-8');

                // Mathematical Bold Capital (A-Z)
                if ($code >= 0x1D400 && $code <= 0x1D419) {
                    return mb_chr($code - 119743, 'UTF-8');
                }
                // Mathematical Bold Small (a-z)
                if ($code >= 0x1D41A && $code <= 0x1D433) {
                    return mb_chr($code - 119737, 'UTF-8');
                }
                // Mathematical Italic Capital (A-Z)
                if ($code >= 0x1D434 && $code <= 0x1D44D) {
                    return mb_chr($code - 119795, 'UTF-8');
                }
                // Mathematical Italic Small (a-z)
                if ($code >= 0x1D44E && $code <= 0x1D467) {
                    return mb_chr($code - 119789, 'UTF-8');
                }
                // Mathematical Bold Italic Capital (A-Z)
                if ($code >= 0x1D468 && $code <= 0x1D481) {
                    return mb_chr($code - 119847, 'UTF-8');
                }
                // Mathematical Bold Italic Small (a-z)
                if ($code >= 0x1D482 && $code <= 0x1D49B) {
                    return mb_chr($code - 119841, 'UTF-8');
                }
                // Mathematical Double-struck Capital (A-Z)
                if ($code >= 0x1D538 && $code <= 0x1D551) {
                    return mb_chr($code - 120057, 'UTF-8');
                }
                // Mathematical Double-struck Small (a-z)
                if ($code >= 0x1D552 && $code <= 0x1D56B) {
                    return mb_chr($code - 120051, 'UTF-8');
                }
                // Mathematical Sans-serif Bold Capital (A-Z)
                if ($code >= 0x1D5D4 && $code <= 0x1D5ED) {
                    return mb_chr($code - 120213, 'UTF-8');
                }
                // Mathematical Sans-serif Bold Small (a-z)
                if ($code >= 0x1D5EE && $code <= 0x1D607) {
                    return mb_chr($code - 120207, 'UTF-8');
                }
                // Mathematical Monospace Capital (A-Z)
                if ($code >= 0x1D670 && $code <= 0x1D689) {
                    return mb_chr($code - 120369, 'UTF-8');
                }
                // Mathematical Monospace Small (a-z)
                if ($code >= 0x1D68A && $code <= 0x1D6A3) {
                    return mb_chr($code - 120363, 'UTF-8');
                }

                // If no mapping matched, return empty string (strip it)
                return '';
            }, $value);

            // Strip any remaining 4-byte characters (emojis, etc.)
            $value = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);
        }

        return $value;
    }
}
