<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Key pages the update check loads (paths, at most 6, always "/").
     * Null = pick them automatically from the homepage on the next check.
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->json('check_pages')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('check_pages');
        });
    }
};
