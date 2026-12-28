<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Days a new release of this package waits. Null: as many as the rules of the server say. 0: none.
        Schema::table('packages', function (Blueprint $table) {
            $table->unsignedSmallInteger('cooldown_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn('cooldown_days');
        });
    }
};
