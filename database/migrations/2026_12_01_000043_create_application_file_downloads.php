<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_file_downloads', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('application_file_id')->constrained('application_files')->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_file_downloads');
    }
};
