<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per site check around an update (MS1): the page snapshot before,
     * the plugin's answer, the snapshot after, the findings and the verdict.
     */
    public function up(): void
    {
        Schema::create('update_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('trigger', 10);            // app | ai | auto
            $table->string('action', 20);             // plugins_all | plugin | theme | core
            $table->string('target', 191)->nullable(); // slug for plugin/theme
            $table->string('status', 10)->default('running'); // running | ok | warning | broken | failed
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('findings')->nullable();
            $table->json('update_result')->nullable();
            $table->json('notes')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('update_checks');
    }
};
