<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The rules of the registry belong to the whole server, not to one project:
        // somebody has to be allowed to change them.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false);
        });

        // On a server that is already running, the first account is the one the installer created.
        if (($first = DB::table('users')->min('id')) !== null) {
            DB::table('users')->where('id', $first)->update(['is_admin' => true]);
        }

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value');
            $table->timestamps();
        });

        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->string('ecosystem', 16);
            $table->string('name');
            // "private": published from this server. "mirror": a copy of a public package.
            $table->string('kind', 16);
            // "active", "requested" (waiting for an administrator) or "blocked".
            $table->string('status', 16)->default('active');
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('repository_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('description', 500)->nullable();
            $table->string('latest_version')->nullable();
            $table->unsignedInteger('versions_count')->default(0);
            $table->json('tags')->nullable();
            $table->string('upstream_etag', 500)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamp('advisories_at')->nullable();
            $table->string('sync_error', 500)->nullable();
            // Grows whenever what the registry answers for this package may have changed.
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->unique(['ecosystem', 'name']);
            $table->index(['kind', 'ecosystem']);
        });

        // For a private package: every version. For a mirror: the versions somebody
        // installed, scanned or decided about. The others live in the upstream document.
        Schema::create('package_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->string('version');
            $table->string('reference', 200)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('archive')->nullable();
            $table->unsignedBigInteger('archive_size')->nullable();
            $table->char('archive_sha256', 64)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->unsignedSmallInteger('scanner')->nullable();
            $table->string('risk', 16)->nullable();
            $table->string('decision', 16)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->unsignedBigInteger('downloads')->default(0);
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamps();

            $table->unique(['package_id', 'version']);
        });

        Schema::create('package_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_version_id')->constrained()->cascadeOnDelete();
            $table->string('rule', 64);
            $table->string('severity', 16);
            $table->string('title');
            $table->string('file', 500)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('excerpt', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('package_advisories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->string('key', 100);
            $table->string('title', 500);
            $table->string('link', 500)->nullable();
            $table->string('cve', 40)->nullable();
            $table->string('severity', 16);
            $table->text('affected');
            $table->timestamp('reported_at')->nullable();
            $table->timestamps();

            $table->unique(['package_id', 'key']);
        });

        Schema::create('package_download_days', function (Blueprint $table) {
            $table->foreignId('package_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('count')->default(0);

            $table->primary(['package_id', 'day']);
        });

        Schema::create('package_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 40);
            $table->string('version')->nullable();
            $table->string('detail', 1000)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_events');
        Schema::dropIfExists('package_download_days');
        Schema::dropIfExists('package_advisories');
        Schema::dropIfExists('package_findings');
        Schema::dropIfExists('package_versions');
        Schema::dropIfExists('packages');
        Schema::dropIfExists('settings');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }
};
