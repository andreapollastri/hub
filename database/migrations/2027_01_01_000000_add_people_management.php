<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('last_active_at')->nullable();
        });

        // One for each address, whatever the number of projects it opens.
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('name')->nullable();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('invitation_project', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);

            $table->unique(['invitation_id', 'project_id']);
        });

        // Where a project or a repository was before it was renamed or moved. An empty
        // repository_slug is the project itself: a null would not be unique.
        Schema::create('former_addresses', function (Blueprint $table) {
            $table->id();
            $table->string('project_slug');
            $table->string('repository_slug')->default('');
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('repository_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['project_slug', 'repository_slug']);
        });

        Schema::table('audit_events', function (Blueprint $table) {
            // "project/repository" as it was called then: it stays when they are deleted
            $table->string('about')->nullable();
            // Whose account it is about, when somebody else did it
            $table->foreignId('person_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('person_id');
            $table->dropColumn('about');
        });
        Schema::dropIfExists('former_addresses');
        Schema::dropIfExists('invitation_project');
        Schema::dropIfExists('invitations');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['suspended_at', 'last_active_at']));
    }
};
