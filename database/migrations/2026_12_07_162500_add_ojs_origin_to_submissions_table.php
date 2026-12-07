<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            if (!Schema::hasColumn('submissions', 'ojs_base_url')) {
                $table->string('ojs_base_url')->nullable()->after('ojs_submission_id');
            }
            if (!Schema::hasColumn('submissions', 'ojs_journal_path')) {
                $table->string('ojs_journal_path')->nullable()->after('ojs_base_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('submissions', 'ojs_base_url')) {
                $columns[] = 'ojs_base_url';
            }
            if (Schema::hasColumn('submissions', 'ojs_journal_path')) {
                $columns[] = 'ojs_journal_path';
            }
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
