<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The servers with Cipi, the environments that .hub.yml names, and every
 * release Hub made on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            // In the address Cipi calls: a number would say how many there are
            $table->ulid('key')->unique();
            $table->string('name', 40)->unique();
            $table->string('url');
            $table->text('token');
            $table->text('webhook_secret');
            $table->boolean('tells')->default(false);
            $table->boolean('all_projects')->default(false);
            $table->string('version', 40)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('heard_at')->nullable();
            $table->timestamps();
        });

        Schema::create('project_server', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'server_id']);
        });

        Schema::create('environments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('name', 32);
            $table->unsignedSmallInteger('position')->default(0);
            $table->json('settings');
            $table->boolean('always_ask')->default(false);
            $table->timestamp('paused_at')->nullable();
            $table->foreignId('paused_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('paused_why')->nullable();
            // What the server said about the application, the last time Hub asked
            $table->json('app')->nullable();
            $table->text('app_error')->nullable();
            $table->string('app_job', 64)->nullable();
            $table->timestamp('checked_at')->nullable();
            // What runs there now
            $table->string('live_commit', 64)->nullable();
            $table->string('live_release', 40)->nullable();
            $table->timestamp('live_at')->nullable();
            $table->unsignedBigInteger('live_deployment_id')->nullable();
            $table->timestamp('gone_at')->nullable();
            $table->timestamps();
            $table->unique(['repository_id', 'name']);
        });

        Schema::create('deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pull_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('pipeline_run_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('number');
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('phase', 20)->nullable();
            $table->string('trigger', 20);
            $table->string('commit_sha', 64);
            $table->string('commit_subject')->nullable();
            $table->string('ref')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->json('settings');
            $table->json('steps')->nullable();
            $table->string('app', 40)->nullable();
            $table->string('url')->nullable();
            $table->string('job', 64)->nullable();
            $table->string('from_release', 40)->nullable();
            $table->string('release', 40)->nullable();
            $table->text('error')->nullable();
            $table->longText('log')->nullable();
            // When the worker last looked: what was left behind is picked up again
            $table->timestamp('advanced_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['repository_id', 'number']);
            $table->index(['environment_id', 'status']);
            $table->index('commit_sha');
        });

        Schema::create('previews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('app', 40)->nullable();
            $table->string('url')->nullable();
            $table->string('live_commit', 64)->nullable();
            $table->string('live_release', 40)->nullable();
            $table->timestamp('live_at')->nullable();
            // The pull request is closed: the application goes, and when it does not this says why
            $table->timestamp('closing_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['environment_id', 'pull_request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('previews');
        Schema::dropIfExists('deployments');
        Schema::dropIfExists('environments');
        Schema::dropIfExists('project_server');
        Schema::dropIfExists('servers');
    }
};
