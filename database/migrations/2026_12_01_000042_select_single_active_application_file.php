<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve the latest enabled file in each app when upgrading from multi-key v1.
        DB::table('applications')->select('id')->orderBy('id')->chunkById(100, function ($applications): void {
            foreach ($applications as $application) {
                $activeId = DB::table('application_files')->where('application_id', $application->id)
                    ->where('enabled', true)->orderByDesc('id')->value('id');
                if ($activeId !== null) {
                    DB::table('application_files')->where('application_id', $application->id)
                        ->where('id', '!=', $activeId)->where('enabled', true)->update(['enabled' => false]);
                }
            }
        });
    }

    public function down(): void
    {
        // A data normalization cannot safely recreate the old choice of enabled files.
    }
};
