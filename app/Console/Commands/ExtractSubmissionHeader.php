<?php

namespace App\Console\Commands;

use App\Models\Submission;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ExtractSubmissionHeader extends Command
{
    protected $signature = 'submission:extract-header {id}';

    protected $description = 'Extract lightweight header metadata (title & authors) from page 1 before payment';

    public function handle(): int
    {
        $id = $this->argument('id');
        $submission = Submission::find($id);

        if (!$submission) {
            $this->error("Submission not found for ID: {$id}");
            return Command::FAILURE;
        }

        try {
            $this->info("Extracting pre-payment header for submission ID: {$id}...");
            $submission->extractPrePaymentHeader();
            $this->info("Successfully extracted pre-payment header for submission ID: {$id}.");
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error("Failed to extract header for submission ID: {$id}: " . $e->getMessage());
            Log::error("CLI Submission Header Extraction failed for submission ID: {$id}. Error: {$e->getMessage()}");
            return Command::FAILURE;
        }
    }
}
