<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The places backups are sent to. How to sign in there is encrypted.
        Schema::create('backup_destinations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('driver', 10);
            $table->text('config');
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->timestamps();
        });

        // What was asked and what came of it: backups, tests and restores.
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_destination_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('status', 10)->default('queued')->index();
            $table->string('snapshot', 20)->nullable();
            $table->json('options')->nullable();
            $table->text('message')->nullable();
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('uploaded')->default(0);
            $table->unsignedInteger('pid')->nullable();
            // Null for the ones of every night
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_destinations');
    }
};
