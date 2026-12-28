<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('pattern');
            // The least role that does it, or "nobody"
            $table->string('push')->default('maintainer');
            $table->string('merge')->default('developer');
            $table->boolean('force')->default(false);
            $table->boolean('delete')->default(false);
            $table->unsignedTinyInteger('approvals')->default(0);
            $table->boolean('pipeline')->default(false);
            $table->timestamps();
            $table->unique(['repository_id', 'pattern']);
        });

        Schema::create('pull_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('source');
            $table->string('target');
            $table->string('status')->default('open');
            $table->boolean('draft')->default(false);
            // The last commit of the source branch, and where it left the target
            $table->string('head_sha', 64);
            $table->string('base_sha', 64);
            $table->string('merge_sha', 64)->nullable();
            $table->foreignId('finished_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['repository_id', 'number']);
            $table->index(['repository_id', 'status']);
        });

        Schema::create('pull_request_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('verdict');
            $table->text('body')->nullable();
            $table->string('commit_sha', 64);
            $table->timestamps();
        });

        Schema::create('pull_request_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // An answer has the comment that started the conversation
            $table->foreignId('thread_id')->nullable()->constrained('pull_request_comments')->cascadeOnDelete();
            $table->text('body');
            $table->string('path', 1000)->nullable();
            $table->string('side', 3)->nullable();
            $table->unsignedInteger('line')->nullable();
            // The commit the line is counted in, and the lines around it then
            $table->string('commit_sha', 64)->nullable();
            $table->json('excerpt')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
        });

        Schema::create('pull_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type');
            $table->json('details')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('pull_request_reviewer', function (Blueprint $table) {
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['pull_request_id', 'user_id']);
        });
    }

    public function down(): void
    {
        foreach (['pull_request_reviewer', 'pull_request_events', 'pull_request_comments', 'pull_request_reviews', 'pull_requests', 'branch_rules'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
