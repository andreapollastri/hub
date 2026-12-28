<?php

namespace Tests\Feature\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\User;
use App\Services\Packages\Policy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\WithPackages;
use Tests\TestCase;

class PackagePagesTest extends TestCase
{
    use RefreshDatabase, WithPackages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();
    }

    /**
     * Mirror a package with one stored version, one that waits and one with an advisory.
     */
    private function mirror(array $headers): Package
    {
        $this->onPackagist('acme/pdf', [$this->release('acme/pdf', '2.1.0', 1), $this->release('acme/pdf', '2.0.0'), $this->release('acme/pdf', '1.0.0', 300)]);
        $this->upstream['https://packagist.org/api/security-advisories/'] = Http::response(['advisories' => ['acme/pdf' => [
            ['advisoryId' => 'PKSA-1', 'title' => 'Remote code execution', 'cve' => 'CVE-2026-0001', 'link' => 'https://example.test/a', 'affectedVersions' => '<2.0.0', 'severity' => 'critical', 'reportedAt' => '2026-11-01 10:00:00'],
        ]]]);

        $this->composerMetadata('acme/pdf', $headers)->assertOk();
        $this->get('/composer/dist/acme/pdf/'.sha1('acme/pdf@2.0.0').'/2.0.0.zip', $headers)->assertOk();

        return Package::named(Ecosystem::Composer, 'acme/pdf');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/packages')->assertRedirect('/login');
        $this->get('/packages/rules')->assertRedirect('/login');
        $this->get('/packages/composer/acme/pdf')->assertRedirect('/login');
    }

    public function test_the_list_shows_mirrors_and_what_needs_review(): void
    {
        [$user, $headers] = $this->client();
        $package = $this->mirror($headers);

        $this->actingAs($user)->get('/packages')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('packages/index')
            ->where('tab', 'private')
            ->where('counts', ['private' => 0, 'mirrored' => 1, 'review' => 0])
            ->where('registry.composer', 'http://localhost/composer')
            ->where('registry.npm', 'http://localhost/npm/')
            ->where('rules.cooldown_days', 3)
            ->where('can.admin', false)
            ->has('packages', 0));

        $this->actingAs($user)->get('/packages?tab=mirrored')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('packages', 1, fn (Assert $row) => $row
                ->where('name', 'acme/pdf')->where('ecosystem', 'composer')->where('kind', 'mirror')->where('latest', '2.1.0')
                ->where('versions_count', 3)->where('stored_count', 1)->where('installs', 1)->where('advisories_count', 1)
                ->where('requested_by', $user->name)->where('url', '/packages/composer/acme/pdf')->etc()));

        $this->actingAs($user)->get('/packages?tab=mirrored&q=nothing')->assertInertia(fn (Assert $page) => $page->has('packages', 0)->where('search', 'nothing'));

        // A version the scanner flagged puts the package under "Needs review".
        $row = $package->versions()->sole();
        $row->forceFill(['risk' => 'high'])->save();

        $this->actingAs($user)->get('/packages?tab=review')->assertInertia(fn (Assert $page) => $page->where('counts.review', 1)->has('packages', 1)->where('packages.0.flagged_count', 1));
    }

    public function test_the_page_of_a_package_says_what_the_rules_decided_for_each_version(): void
    {
        [$user, $headers] = $this->client();
        $this->mirror($headers);

        $this->actingAs($user)->get('/packages/composer/acme/pdf')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('packages/show')
            ->where('package.name', 'acme/pdf')
            ->where('package.install', 'composer require acme/pdf')
            ->where('package.upstream', 'https://packagist.org/packages/acme/pdf')
            ->where('versions_total', 3)
            ->where('versions.0.version', '2.1.0')->where('versions.0.verdict.status', 'held')->where('versions.0.verdict.code', 'cooldown')
            ->where('versions.1.version', '2.0.0')->where('versions.1.stored', true)->where('versions.1.verdict.status', 'allowed')->where('versions.1.downloads', 1)
            ->where('versions.2.version', '1.0.0')->where('versions.2.verdict.status', 'blocked')->where('versions.2.advisories.0.cve', 'CVE-2026-0001')
            ->where('advisories.0.severity', 'critical')
            ->where('events.0.action', PackageEvent::MIRRORED)
            ->where('can', ['admin' => false, 'manage' => false]));

        $this->actingAs($user)->get('/packages/composer/acme/pdf?version=2.1')->assertInertia(fn (Assert $page) => $page->has('versions', 1)->where('versions.0.version', '2.1.0'));
        $this->actingAs($user)->get('/packages/composer/acme/missing')->assertNotFound();
    }

    public function test_only_an_administrator_syncs_refetches_and_deletes_a_mirror(): void
    {
        [$member, $headers] = $this->client();
        [$admin] = $this->client(admin: true);
        $package = $this->mirror($headers);

        foreach ([['post', "/packages/{$package->id}/sync", []], ['post', "/packages/{$package->id}/status", ['status' => 'blocked']], ['delete', "/packages/{$package->id}", []]] as [$method, $url, $data]) {
            $this->actingAs($member)->{$method}($url, $data)->assertForbidden();
        }

        $this->actingAs($admin)->post("/packages/{$package->id}/sync")->assertRedirect();

        $archive = $package->versions()->sole()->archivePath();
        $this->actingAs($admin)->post("/packages/{$package->id}/versions", ['version' => '2.0.0', 'action' => 'refetch'])->assertRedirect();
        $this->assertFileDoesNotExist($archive);
        $this->assertNull($package->versions()->sole()->archive);
        $this->actingAs($admin)->post("/packages/{$package->id}/versions", ['version' => '7.7.7', 'action' => 'approve'])->assertNotFound();

        $this->actingAs($admin)->delete("/packages/{$package->id}")->assertRedirect('/packages?tab=mirrored');
        $this->assertSame(0, Package::count());
        $this->assertDirectoryDoesNotExist($package->directory());
        $this->assertSame(PackageEvent::REMOVED, PackageEvent::sole()->action);
    }

    public function test_everybody_reads_the_rules_and_administrators_change_them(): void
    {
        [$member] = $this->client();
        [$admin] = $this->client(admin: true);

        $rules = ['composer_mirror' => true, 'npm_mirror' => false, 'new_packages' => 'review', 'cooldown_days' => 7, 'advisories' => 'medium', 'scan' => 'critical',
            'dev_versions' => false, 'install_scripts' => 'block', 'trusted' => ['laravel/*', 'esbuild'], 'denied' => [], 'allowed' => [], 'reserved' => ['acme/*', '@acme/*', 'acme/*']];

        $this->actingAs($member)->get('/packages/rules')->assertOk()->assertInertia(fn (Assert $page) => $page->component('packages/rules')->where('rules.cooldown_days', 3)->where('can.admin', false));
        $this->actingAs($member)->put('/packages/rules', $rules)->assertForbidden();

        $this->actingAs($admin)->put('/packages/rules', $rules)->assertRedirect();

        $policy = Policy::current();
        $this->assertSame([false, 'review', 7, 'medium', 'critical', false, 'block'], [$policy->npmMirror, $policy->newPackages, $policy->cooldownDays, $policy->advisories, $policy->scan, $policy->devVersions, $policy->installScripts]);
        $this->assertSame(['acme/*', '@acme/*'], $policy->reserved);
        $this->assertTrue($policy->isReserved('acme/shop-sdk') && $policy->isReserved('@acme/ui-kit') && ! $policy->isReserved('acmeco/thing') && $policy->isTrusted('esbuild'));

        $event = PackageEvent::where('action', PackageEvent::RULES)->sole();
        $this->assertSame($admin->id, $event->user_id);
        $this->assertStringContainsString('cooldown days', $event->detail);

        // Saving the same rules again changes nothing and writes nothing.
        $this->actingAs($admin)->put('/packages/rules', ['reserved' => ['acme/*', '@acme/*']] + $rules)->assertRedirect();
        $this->assertSame(1, PackageEvent::count());

        $this->actingAs($admin)->put('/packages/rules', ['reserved' => ['../etc/passwd'], 'cooldown_days' => 400, 'scan' => 'low'] + $rules)->assertSessionHasErrors(['reserved.0', 'cooldown_days', 'scan']);
    }

    public function test_the_first_account_is_an_administrator(): void
    {
        $this->post('/register', ['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
        $this->post('/logout');
        $this->post('/register', ['name' => 'Bob', 'email' => 'bob@example.test', 'password' => 'a-long-password-2', 'password_confirmation' => 'a-long-password-2']);

        $this->assertSame(['ada@example.test'], User::where('is_admin', true)->pluck('email')->all());

        $this->artisan('hub:admin', ['email' => 'bob@example.test'])->assertSuccessful();
        $this->artisan('hub:admin', ['email' => 'ada@example.test', '--revoke' => true])->assertSuccessful();
        $this->artisan('hub:admin', ['email' => 'bob@example.test', '--revoke' => true])->assertFailed();
        $this->artisan('hub:admin')->expectsOutput('bob@example.test')->assertSuccessful();
        $this->artisan('hub:make-user', ['--name' => 'Cy', '--email' => 'cy@example.test', '--admin' => true])
            ->expectsQuestion('Password (leave empty to generate one)', '')
            ->expectsOutputToContain('It is an administrator.')
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing(['bob@example.test', 'cy@example.test'], User::where('is_admin', true)->pluck('email')->all());
    }

    public function test_the_registry_can_be_turned_off(): void
    {
        [, $headers] = $this->client();
        config(['hub.packages.enabled' => false]);

        $this->get('/composer/packages.json', $headers)->assertNotFound();
        $this->get('/npm/left-pad', $headers)->assertNotFound();
    }
}
