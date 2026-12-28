<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The tokens that exist were made for Git, to read and to push: they stay that way.
        Schema::table('access_tokens', function (Blueprint $table) {
            $table->string('access', 20)->default('git');
        });

        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->text('secret');
            $table->string('branch')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamp('last_delivered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhooks');

        Schema::table('access_tokens', function (Blueprint $table) {
            $table->dropColumn('access');
        });
    }
};
