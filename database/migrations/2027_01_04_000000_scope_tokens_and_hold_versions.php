<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens that open less: one project, some packages, one run of a pipeline.
 * And private packages that wait for their pipeline, or are shared with
 * another project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_tokens', function (Blueprint $table) {
            // The token goes away with its project: it must never open more than it was made for
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->json('packages')->nullable();
        });

        Schema::table('deploy_tokens', function (Blueprint $table) {
            // The ones that are there were made to read a repository, and stay like that
            $table->boolean('packages')->default(false);
        });

        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->char('token_hash', 64)->nullable()->unique();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('gated')->default(false);
        });

        Schema::table('package_versions', function (Blueprint $table) {
            $table->boolean('held')->default(false);
        });

        Schema::create('package_project', function (Blueprint $table) {
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['package_id', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_project');
        Schema::table('package_versions', fn (Blueprint $table) => $table->dropColumn('held'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('gated'));
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropColumn('token_hash');
        });
        Schema::table('deploy_tokens', fn (Blueprint $table) => $table->dropColumn('packages'));
        Schema::table('access_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('packages');
        });
    }
};
