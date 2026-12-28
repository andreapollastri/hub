<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pipeline_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('status')->default('queued');
            $table->string('trigger');
            $table->string('ref');
            $table->string('ref_type')->default('branch');
            $table->string('commit_sha', 64);
            $table->string('commit_subject')->nullable();
            $table->string('commit_author')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('config')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['repository_id', 'number']);
            $table->index(['status', 'heartbeat_at']);
        });

        Schema::create('pipeline_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pipeline_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('stage');
            $table->string('php', 8);
            $table->string('status')->default('pending');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['pipeline_run_id', 'position']);
        });

        Schema::create('pipeline_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pipeline_job_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('name');
            $table->text('command');
            $table->string('status')->default('pending');
            $table->integer('exit_code')->nullable();
            $table->longText('log')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['pipeline_job_id', 'position']);
        });

        Schema::create('secrets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->text('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('secrets');
        Schema::dropIfExists('pipeline_steps');
        Schema::dropIfExists('pipeline_jobs');
        Schema::dropIfExists('pipeline_runs');
    }
};
