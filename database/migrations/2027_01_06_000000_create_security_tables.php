<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One look at the files of a commit
        Schema::create('security_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('commit_sha', 64);
            $table->json('findings')->nullable();
            $table->unsignedInteger('files')->default(0);
            // What could not be looked at: the registries did not answer, there were too many files
            $table->string('remark', 500)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('finished_at')->nullable();
            $table->unique(['repository_id', 'commit_sha']);
        });

        // What is wrong in the default branch, and what people decided about it
        Schema::create('security_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 40);
            $table->string('kind', 20);
            $table->string('rule', 100);
            $table->string('severity', 16);
            $table->string('title', 500);
            $table->string('path', 1000);
            $table->unsignedInteger('line')->nullable();
            $table->string('excerpt', 300)->nullable();
            $table->json('details')->nullable();
            $table->string('state', 20)->default('open');
            $table->string('reason', 20)->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            // Null for the ones that never were in the default branch
            $table->timestamp('seen_at')->nullable();
            // A secret that is no longer in the files, and still is in the history
            $table->timestamp('gone_at')->nullable();
            $table->timestamp('fixed_at')->nullable();
            $table->timestamps();
            $table->unique(['repository_id', 'fingerprint']);
            $table->index(['repository_id', 'state']);
        });

        Schema::table('repositories', fn (Blueprint $table) => $table->boolean('refuse_secrets')->default(true));
        Schema::table('branch_rules', fn (Blueprint $table) => $table->boolean('security')->default(false));
    }

    public function down(): void
    {
        Schema::table('branch_rules', fn (Blueprint $table) => $table->dropColumn('security'));
        Schema::table('repositories', fn (Blueprint $table) => $table->dropColumn('refuse_secrets'));
        Schema::dropIfExists('security_findings');
        Schema::dropIfExists('security_scans');
    }
};
