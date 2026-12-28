<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What each person wants to hear of by email, where it differs from the defaults
        Schema::table('users', function (Blueprint $table) {
            $table->json('notices')->nullable();
        });

        // What waits to be sent. A row goes away with its email.
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('topic', 30);
            // What it is about: the rows of one pull request become one email
            $table->string('about', 100);
            $table->json('item');
            $table->timestamp('ready_at')->index();
            $table->timestamp('created_at');
            $table->index(['user_id', 'about']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notices'));
    }
};
