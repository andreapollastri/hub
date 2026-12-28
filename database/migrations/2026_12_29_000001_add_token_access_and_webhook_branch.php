<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A level takes the place of the tick for the API. The tokens that exist can push: they stay that way.
        Schema::table('access_tokens', function (Blueprint $table) {
            $table->string('access', 20)->default('git');
        });

        DB::table('access_tokens')->where('api', true)->update(['access' => 'api']);

        Schema::table('access_tokens', function (Blueprint $table) {
            $table->dropColumn('api');
        });

        Schema::table('webhooks', function (Blueprint $table) {
            $table->string('branch')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhooks', function (Blueprint $table) {
            $table->dropColumn('branch');
        });

        Schema::table('access_tokens', function (Blueprint $table) {
            $table->boolean('api')->default(false);
        });

        DB::table('access_tokens')->where('access', 'api')->update(['api' => true]);

        Schema::table('access_tokens', function (Blueprint $table) {
            $table->dropColumn('access');
        });
    }
};
