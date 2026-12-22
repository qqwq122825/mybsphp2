<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_files', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('file_key', 64);
            $table->string('version', 64)->nullable();
            $table->string('original_name');
            $table->string('path');
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['application_id', 'file_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_files');
    }
};
