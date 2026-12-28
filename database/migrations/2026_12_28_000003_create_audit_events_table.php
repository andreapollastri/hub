<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('action', 50);
            // Who did it. The name stays when the account goes.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('repository_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject')->nullable();
            $table->json('details')->nullable();
            // browser, api, https (Git), ssh (Git) or server (a command)
            $table->string('door', 10);
            $table->string('ip', 45)->nullable();
            $table->string('agent')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['user_id', 'id']);
            $table->index(['project_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
