<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the .hub.yml of the default branch asks to run by the clock
        Schema::create('pipeline_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('cron', 100);
            $table->string('timezone', 64);
            $table->string('branch')->nullable();
            $table->timestamp('next_at')->index();
            $table->foreignId('last_run_id')->nullable()->constrained('pipeline_runs')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('pipeline_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pipeline_run_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('php', 8);
            $table->string('file');
            $table->string('path');
            $table->unsignedBigInteger('size');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        // A test that failed, or what a check has to say about a line
        Schema::create('pipeline_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pipeline_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pipeline_step_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);
            $table->string('level', 8);
            $table->string('title')->nullable();
            $table->text('message');
            $table->string('path', 1000)->nullable();
            $table->unsignedInteger('line')->nullable();
        });

        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->json('warnings')->nullable();
        });

        Schema::table('pipeline_steps', function (Blueprint $table) {
            $table->text('report')->nullable();
            $table->json('tests')->nullable();
        });

        Schema::table('webhooks', function (Blueprint $table) {
            $table->json('events')->nullable();
        });

        DB::table('webhooks')->update(['events' => json_encode(['push'])]);
    }

    public function down(): void
    {
        Schema::table('webhooks', fn (Blueprint $table) => $table->dropColumn('events'));
        Schema::table('pipeline_steps', fn (Blueprint $table) => $table->dropColumn(['report', 'tests']));
        Schema::table('pipeline_runs', fn (Blueprint $table) => $table->dropColumn('warnings'));
        Schema::dropIfExists('pipeline_notes');
        Schema::dropIfExists('pipeline_artifacts');
        Schema::dropIfExists('pipeline_schedules');
    }
};
