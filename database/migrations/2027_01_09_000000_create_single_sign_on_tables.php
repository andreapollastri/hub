<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sso_providers', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 120);
            $table->string('preset', 32)->default('custom');
            $table->string('issuer');
            $table->string('client_id');
            $table->text('client_secret')->nullable();
            $table->string('scopes')->default('openid profile email');
            $table->string('email_claim', 64)->default('email');
            $table->boolean('enabled')->default(true);

            // Who gets in
            $table->boolean('trust_email')->default(false);
            $table->boolean('create_users')->default(false);
            $table->json('allowed_domains')->nullable();
            $table->string('default_role', 64)->nullable();
            $table->string('role_claim', 120)->nullable();
            $table->json('role_map')->nullable();
            $table->boolean('sync_roles')->default(false);

            // How the session behaves
            $table->boolean('requires_second_factor')->default(false);
            $table->boolean('logout_at_provider')->default(false);

            $table->timestamps();
        });

        Schema::create('sso_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The slug: a provider that is written in .env has no row of its own
            $table->string('provider', 64);
            $table->string('subject', 191);
            $table->string('email')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'subject']);
        });

        Schema::table('users', function (Blueprint $table) {
            // An account made by a provider has a password that nobody knows, until its owner chooses one
            $table->boolean('has_password')->default(true);
        });

        // From here on an address without this date is one that its person wrote alone, and it finds no
        // account for a provider: whoever wrote the address of somebody else would share an account with them.
        DB::table('users')->whereNull('email_verified_at')->where(fn ($query) => $query
            ->where('is_admin', true)
            ->orWhereNotIn('id', DB::table('audit_events')->select('user_id')->whereNotNull('user_id')->where(fn ($event) => $event
                ->where(fn ($event) => $event->where('action', 'account.registered')->whereNull('subject'))
                ->orWhere(fn ($event) => $event->where('action', 'account.email_changed')->whereNull('person_id')))))
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('has_password'));
        Schema::dropIfExists('sso_identities');
        Schema::dropIfExists('sso_providers');
    }
};
