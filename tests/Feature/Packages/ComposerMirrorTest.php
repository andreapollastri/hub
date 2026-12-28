<?php

namespace Tests\Feature\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\Setting;
use App\Services\Packages\Advisories;
use App\Services\Packages\PolicyEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\WithPackages;
use Tests\TestCase;

class ComposerMirrorTest extends TestCase
{
    use RefreshDatabase, WithPackages;

    private const NAME = 'acme/pdf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();
    }

    private function package(): Package
    {
        return Package::named(Ecosystem::Composer, self::NAME);
    }

    private function dist(string $version, array $headers, ?string $reference = null)
    {
        return $this->get('/composer/dist/'.self::NAME.'/'.($reference ?? sha1(self::NAME.'@'.$version)).'/'.$version.'.zip', $headers);
    }

    public function test_the_registry_wants_a_token(): void
    {
        $this->get('/composer/packages.json')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Basic realm="Hub", charset="UTF-8"');
        $this->get('/composer/packages.json', ['Authorization' => 'Basic '.base64_encode('token:hub_pat_nope')])->assertUnauthorized();
        $this->get('/composer/p2/acme/pdf.json')->assertUnauthorized();

        $this->assertSame([], $this->asked);
    }

    public function test_composer_is_told_to_ask_for_every_package(): void
    {
        [, $headers] = $this->client();

        $this->get('/composer/packages.json', $headers)->assertOk()->assertJson([
            'packages' => [],
            'metadata-url' => 'http://localhost/composer/p2/%package%.json',
            'security-advisories' => ['api-url' => 'http://localhost/composer/advisories'],
        ]);
    }

    public function test_a_package_is_mirrored_the_first_time_it_is_asked_for(): void
    {
        [$user, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.1.0', 1), $this->release(self::NAME, '2.0.0'), $this->release(self::NAME, '1.4.0', 400)], [$this->release(self::NAME, 'dev-main', 0)]);

        $response = $this->composerMetadata(self::NAME, $headers)->assertOk();

        // 2.1.0 came out yesterday: it waits.
        $this->assertSame(['2.0.0', '1.4.0'], $this->listed($response, self::NAME));

        $first = $response->json('packages')[self::NAME][0];
        $this->assertSame('http://localhost/composer/dist/acme/pdf/'.sha1('acme/pdf@2.0.0').'/2.0.0.zip', $first['dist']['url']);
        $this->assertSame(sha1('acme/pdf@2.0.0'), $first['dist']['reference']);
        $this->assertArrayNotHasKey('source', $first);
        $this->assertSame('composer/2.0', $response->json('minified'));

        $package = $this->package();
        $this->assertSame([Package::MIRROR, Package::ACTIVE, '2.1.0', 4, $user->id], [$package->kind, $package->status, $package->latest_version, $package->versions_count, $package->requested_by]);
        $this->assertSame(PackageEvent::MIRRORED, $package->events()->sole()->action);
        $this->assertSame(0, $package->versions()->count());

        // The branch is served: the waiting time cannot apply to something that moves with every commit.
        $this->assertSame(['dev-main'], $this->listed($this->get('/composer/p2/acme/pdf~dev.json', $headers)->assertOk(), self::NAME));

        // Asked again at once: answered from what is stored.
        $asked = count($this->asked);
        $this->composerMetadata(self::NAME, $headers)->assertOk();
        $this->assertCount($asked, $this->asked);
    }

    public function test_a_name_the_public_registry_does_not_have_is_not_found_and_leaves_nothing(): void
    {
        [, $headers] = $this->client();

        $this->composerMetadata('acme/nothing', $headers)->assertNotFound();
        $this->composerMetadata('Not A Name', $headers)->assertNotFound();

        $this->assertSame(0, Package::count());
    }

    public function test_an_archive_is_fetched_scanned_and_stored_on_the_first_install(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0')]);
        $this->composerMetadata(self::NAME, $headers);

        $response = $this->dist('2.0.0', $headers)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertStringStartsWith('PK', (string) file_get_contents($response->baseResponse->getFile()->getPathname()));

        $row = $this->package()->versions()->sole();
        $this->assertSame(['2.0.0', sha1('acme/pdf@2.0.0'), null, 1], [$row->version, $row->reference, $row->risk, (int) $row->downloads]);
        $this->assertNotNull($row->scanned_at);
        $this->assertNotNull($row->archivePath());
        $this->assertSame(hash_file('sha256', $row->archivePath()), $row->archive_sha256);

        // GitHub is asked once, on the host that does not count against the API allowance.
        $this->dist('2.0.0', $headers)->assertOk();
        $this->assertSame(1, $this->askedFor('GET https://codeload.github.com/acme/pdf/legacy.zip/*'));
        $this->assertSame(0, $this->askedFor('*api.github.com*'));
        $this->assertSame(2, (int) $row->refresh()->downloads);
    }

    public function test_an_archive_the_scanner_does_not_like_is_refused_and_then_left_out(): void
    {
        [$user, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0'), $this->release(self::NAME, '1.0.0', 90)], [], ['src/Helper.php' => "<?php\neval(base64_decode('ZWNobyAxOw=='));\n"]);

        $this->assertSame(['2.0.0', '1.0.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));

        $this->dist('2.0.0', $headers)->assertForbidden()->assertSee('Runs PHP code that is stored encoded');

        $row = $this->package()->versions()->where('version', '2.0.0')->sole();
        $this->assertSame('critical', $row->risk);
        $this->assertSame('php.eval-encoded', $row->findings()->sole()->rule);

        $events = $this->package()->events()->pluck('action')->all();
        $this->assertContains(PackageEvent::FLAGGED, $events);
        $this->assertContains(PackageEvent::REFUSED, $events);
        $this->assertSame($user->id, $this->package()->events()->where('action', PackageEvent::REFUSED)->sole()->user_id);

        // Composer no longer sees the version, so it resolves to another one.
        $this->assertSame(['1.0.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));
    }

    public function test_versions_with_a_known_advisory_are_left_out(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.1'), $this->release(self::NAME, '2.0.0'), $this->release(self::NAME, '1.9.0')]);
        $this->upstream['https://packagist.org/api/security-advisories/'] = Http::response(['advisories' => [self::NAME => [
            ['advisoryId' => 'PKSA-high', 'packageName' => self::NAME, 'title' => 'Remote code execution', 'cve' => 'CVE-2026-0001', 'link' => 'https://example.test/a', 'affectedVersions' => '>=2.0.0,<2.0.1', 'severity' => 'high', 'reportedAt' => '2026-11-01 10:00:00'],
            ['advisoryId' => 'PKSA-low', 'packageName' => self::NAME, 'title' => 'Timing difference', 'cve' => null, 'link' => null, 'affectedVersions' => '<2.0.0', 'severity' => 'low', 'reportedAt' => '2026-10-01 10:00:00'],
        ]]]);

        $this->assertSame(['2.0.1', '1.9.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));
        $this->dist('2.0.0', $headers)->assertForbidden()->assertSee('CVE-2026-0001 (high): Remote code execution');

        // The rules can be made stricter, or silent.
        $this->rules(['advisories' => 'low']);
        $this->assertSame(['2.0.1'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));

        $this->rules(['advisories' => 'off']);
        $this->assertSame(['2.0.1', '2.0.0', '1.9.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));

        // `composer audit` gets the advisories from here.
        $this->post('/composer/advisories', ['packages' => [self::NAME, 'acme/unknown']], $headers)->assertOk()
            ->assertJsonPath('advisories.acme/pdf.0.advisoryId', 'PKSA-high')
            ->assertJsonPath('advisories.acme/pdf.0.affectedVersions', '>=2.0.0,<2.0.1')
            ->assertJsonCount(2, 'advisories.acme/pdf');
    }

    public function test_an_administrator_can_approve_or_block_a_version(): void
    {
        [$admin, $headers] = $this->client(admin: true);
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.1.0', 1), $this->release(self::NAME, '2.0.0')]);
        $this->composerMetadata(self::NAME, $headers);

        $this->actingAs($admin)->post('/packages/'.$this->package()->id.'/versions', ['version' => '2.1.0', 'action' => 'approve', 'note' => 'Reviewed the diff'])->assertRedirect();
        $this->actingAs($admin)->post('/packages/'.$this->package()->id.'/versions', ['version' => '2.0.0', 'action' => 'block'])->assertRedirect();

        $this->assertSame(['2.1.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));
        $this->dist('2.1.0', $headers)->assertOk();
        $this->dist('2.0.0', $headers)->assertForbidden()->assertSee('Blocked by an administrator');

        $this->actingAs($admin)->post('/packages/'.$this->package()->id.'/versions', ['version' => '2.0.0', 'action' => 'clear'])->assertRedirect();
        $this->assertSame(['2.1.0', '2.0.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));

        [$member] = $this->client();
        $this->actingAs($member)->post('/packages/'.$this->package()->id.'/versions', ['version' => '2.0.0', 'action' => 'block'])->assertForbidden();
    }

    public function test_reserved_denied_and_not_allowed_names_never_reach_the_public_registry(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist('acme/internal', [$this->release('acme/internal', '9.9.9')]);
        $this->onPackagist('evil/thing', [$this->release('evil/thing', '1.0.0')]);
        $this->onPackagist('other/thing', [$this->release('other/thing', '1.0.0')]);
        $this->onPackagist('good/thing', [$this->release('good/thing', '1.0.0')]);

        $this->rules(['reserved' => ['acme/*'], 'denied' => ['evil/*'], 'allowed' => ['good/*', '@scope/*']]);

        $this->composerMetadata('acme/internal', $headers)->assertNotFound();
        $this->composerMetadata('evil/thing', $headers)->assertNotFound();
        $this->composerMetadata('other/thing', $headers)->assertNotFound();
        $this->assertSame([], $this->asked);

        $this->composerMetadata('good/thing', $headers)->assertOk();
        $this->assertSame(1, Package::count());

        // A name that is blocked after it was mirrored stops being served.
        $this->rules(['denied' => ['good/thing']]);
        $this->assertSame([], $this->listed($this->composerMetadata('good/thing', $headers), 'good/thing'));

        $this->rules(['composer_mirror' => false, 'denied' => []]);
        $this->composerMetadata('good/thing', $headers)->assertNotFound();
    }

    public function test_new_packages_can_wait_for_an_administrator(): void
    {
        [$admin, $headers] = $this->client(admin: true);
        $this->rules(['new_packages' => 'review']);
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0')]);

        $this->assertSame([], $this->listed($this->composerMetadata(self::NAME, $headers)->assertOk(), self::NAME));
        $this->assertSame(Package::REQUESTED, $this->package()->status);
        $this->assertSame(PackageEvent::REQUESTED, $this->package()->events()->sole()->action);
        $this->dist('2.0.0', $headers)->assertForbidden()->assertSee('Waiting for an administrator');

        $this->actingAs($admin)->post('/packages/'.$this->package()->id.'/status', ['status' => 'active'])->assertRedirect();
        $this->assertSame(['2.0.0'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));

        $this->actingAs($admin)->post('/packages/'.$this->package()->id.'/status', ['status' => 'blocked'])->assertRedirect();
        $this->assertSame([], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));
    }

    public function test_the_mirror_goes_on_when_the_public_registry_is_down(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0')]);
        $this->composerMetadata(self::NAME, $headers);
        $this->dist('2.0.0', $headers)->assertOk();

        $this->upstream = ['*' => Http::response('Bad gateway', 502)];
        $this->travel(10)->minutes();

        $this->assertSame(['2.0.0'], $this->listed($this->composerMetadata(self::NAME, $headers)->assertOk(), self::NAME));
        $this->dist('2.0.0', $headers)->assertOk();
        $this->assertStringContainsString('502', (string) $this->package()->sync_error);

        // A package that was never mirrored cannot be had until the registry is back.
        $this->composerMetadata('acme/new', $headers)->assertStatus(502);
    }

    public function test_a_release_that_changes_upstream_keeps_being_served_as_it_was_stored(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0'), $this->release(self::NAME, '1.0.0', 60)]);
        $this->composerMetadata(self::NAME, $headers);
        $this->dist('2.0.0', $headers)->assertOk();

        $moved = fn (string $version) => ['dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/acme/pdf/zipball/'.sha1('moved'.$version), 'reference' => sha1('moved'.$version), 'shasum' => '']];
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0', 30, $moved('2.0.0')), $this->release(self::NAME, '1.0.0', 60, $moved('1.0.0'))]);
        $this->travel(10)->minutes();

        $versions = collect($this->composerMetadata(self::NAME, $headers)->json('packages')[self::NAME])->keyBy('version');

        // 2.0.0 was stored: Hub goes on serving the commit it has, and says so.
        $this->assertSame(sha1('acme/pdf@2.0.0'), $versions['2.0.0']['dist']['reference']);
        $this->assertSame('upstream.changed', $this->package()->versions()->where('version', '2.0.0')->sole()->findings()->sole()->rule);
        $this->dist('2.0.0', $headers)->assertOk();
        $this->dist('2.0.0', $headers, sha1('moved2.0.0'))->assertNotFound();

        // 1.0.0 was never stored and is long published: what it points at now needs a person.
        $this->assertFalse($versions->has('1.0.0'));
        $this->assertSame('upstream.retagged', $this->package()->versions()->where('version', '1.0.0')->sole()->findings()->sole()->rule);
        $this->assertSame(2, $this->package()->events()->where('action', PackageEvent::RETAGGED)->count());
    }

    public function test_versions_on_the_malware_list_of_packagist_are_refused(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, 'v2.0.1'), $this->release(self::NAME, '2.0.0')]);
        $this->upstream['https://repo.packagist.org/lists/all/summary.json'] = Http::response(['filter' => ['malware' => [self::NAME => '2.0.0|9.9.9', 'other/thing' => '1.0.0']]]);
        $this->composerMetadata(self::NAME, $headers);

        $this->assertSame(2, app(Advisories::class)->refreshMalwareList());
        $this->assertSame('2.0.0|9.9.9', Setting::read(PolicyEngine::MALWARE)['list'][self::NAME]);

        $this->assertSame(['v2.0.1'], $this->listed($this->composerMetadata(self::NAME, $headers), self::NAME));
        $this->dist('2.0.0', $headers)->assertForbidden()->assertSee('Reported as malware on Packagist');
    }

    public function test_an_older_commit_of_a_branch_can_still_be_installed(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [], [$this->release(self::NAME, 'dev-main', 0)]);
        $this->get('/composer/p2/acme/pdf~dev.json', $headers)->assertOk();

        $older = sha1('an older commit');
        $this->get('/composer/dist/acme/pdf/'.$older.'/dev-main.zip', $headers)->assertOk();
        $this->assertSame(1, $this->askedFor('GET https://codeload.github.com/acme/pdf/legacy.zip/'.$older));

        $this->rules(['dev_versions' => false]);
        $this->assertSame([], $this->listed($this->get('/composer/p2/acme/pdf~dev.json', $headers), self::NAME));
    }

    public function test_the_nightly_sync_refreshes_mirrors_and_scans_the_latest_release_of_what_is_in_use(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.0.0')]);
        $this->onPackagist('acme/unused', [$this->release('acme/unused', '1.0.0')]);
        $this->upstream['https://repo.packagist.org/lists/all/summary.json'] = Http::response(['filter' => ['malware' => []]]);
        $this->composerMetadata(self::NAME, $headers);
        $this->composerMetadata('acme/unused', $headers);
        $this->dist('2.0.0', $headers)->assertOk();

        $this->onPackagist(self::NAME, [$this->release(self::NAME, '2.1.0', 5), $this->release(self::NAME, '2.0.0')]);

        $this->artisan('hub:packages-sync')->expectsOutputToContain('2 mirrors refreshed.')->assertSuccessful();

        $this->assertSame('2.1.0', $this->package()->latest_version);
        $this->assertSame(['2.0.0', '2.1.0'], $this->package()->versions()->whereNotNull('archive')->orderBy('version')->pluck('version')->all());
        $this->assertSame(0, (int) $this->package()->versions()->where('version', '2.1.0')->sole()->downloads);
        $this->assertSame(0, Package::named(Ecosystem::Composer, 'acme/unused')->versions()->count());
    }
}
