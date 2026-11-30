<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('application_files', function (Blueprint $table): void {
            $table->boolean('force_update')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('application_files', function (Blueprint $table): void {
            $table->dropColumn('force_update');
        });
    }
};
