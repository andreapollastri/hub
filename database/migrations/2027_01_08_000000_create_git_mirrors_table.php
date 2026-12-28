<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The copy of a repository that Hub keeps up to date on GitHub, or on
 * another Git host.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('git_mirrors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('url');
            $table->text('token');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // The names of the branches to copy, with * for anything. Null for all of them
            $table->json('branches')->nullable();
            $table->boolean('tags')->default(true);
            // What Hub put there the last time, ref by ref: what it may move without asking
            $table->json('refs')->nullable();
            // The refs that stay behind, each with the reason
            $table->json('stuck')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('tried_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('retry_at')->nullable()->index();
            $table->timestamp('told_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('git_mirrors');
    }
};
