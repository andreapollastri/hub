<?php

namespace Tests\Feature\Packages;

use App\Enums\Ecosystem;
use App\Models\Package;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\WithPackages;
use Tests\TestCase;

/**
 * The packages that go around the mirror, because an administrator put their
 * name on the direct list.
 */
class DirectPackagesTest extends TestCase
{
    use RefreshDatabase, WithPackages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();
    }

    public function test_composer_is_sent_to_the_public_registry(): void
    {
        [, $headers] = $this->client();
        $this->rules(['direct' => ['big/*']]);

        $this->get('/composer/p2/big/icons.json')->assertUnauthorized();
        $this->composerMetadata('big/icons', $headers)->assertRedirect('https://repo.packagist.org/p2/big/icons.json');
        $this->composerMetadata('big/icons~dev', $headers)->assertRedirect('https://repo.packagist.org/p2/big/icons~dev.json');

        // Nothing was asked, copied or listed here, and the other names are mirrored as before.
        $this->assertSame([[], 0], [$this->asked, Package::count()]);
        $this->onPackagist('acme/pdf', [$this->release('acme/pdf', '2.0.0')]);
        $this->composerMetadata('acme/pdf', $headers)->assertOk();
    }

    public function test_a_lock_file_that_names_this_server_still_installs(): void
    {
        [, $headers] = $this->client();
        $this->onPackagist('acme/pdf', [$this->release('acme/pdf', '2.0.0')], [$this->release('acme/pdf', 'dev-main')]);
        $this->rules(['direct' => ['acme/pdf']]);
        $current = sha1('acme/pdf@2.0.0');
        $older = sha1('an older commit');

        $this->get("/composer/dist/acme/pdf/{$current}/2.0.0.zip", $headers)->assertRedirect("https://api.github.com/repos/acme/pdf/zipball/{$current}");
        $this->get("/composer/dist/acme/pdf/{$older}/dev-main.zip", $headers)->assertRedirect("https://api.github.com/repos/acme/pdf/zipball/{$older}");
        $this->get("/composer/dist/acme/pdf/{$current}/9.9.9.zip", $headers)->assertNotFound();
        $this->assertSame(0, $this->askedFor('https://codeload.github.com/*'));

        // An address without TLS is not one to send a client to.
        $plain = $this->release('acme/old', '1.0.0');
        $plain['dist']['url'] = 'http://example.test/old.zip';
        $this->onPackagist('acme/old', [$plain]);
        $this->rules(['direct' => ['acme/*']]);
        $this->get('/composer/dist/acme/old/'.sha1('acme/old@1.0.0').'/1.0.0.zip', $headers)->assertNotFound();
    }

    public function test_npm_gets_the_whole_document_and_the_archives_from_the_public_registry(): void
    {
        [, $headers] = $this->client(scheme: 'Bearer');
        // 5.0.0 came out today and runs a script: neither matters to a direct package.
        $this->onNpm('@big/icons', ['4.0.0' => 200, '5.0.0' => 0], ['5.0.0' => ['hasInstallScript' => true]]);
        $this->rules(['direct' => ['@big/*'], 'install_scripts' => 'block']);

        $response = $this->get('/npm/@big%2ficons', $headers)->assertOk();
        $document = json_decode($response->streamedContent(), true);

        $this->assertSame(['4.0.0', '5.0.0'], array_keys($document['versions']));
        $this->assertSame('5.0.0', $document['dist-tags']['latest']);
        // npm asks the registry it is configured with, whatever the document says.
        $this->assertSame('http://localhost/npm/@big/icons/-/icons-5.0.0.tgz', $document['versions']['5.0.0']['dist']['tarball']);
        $this->get('/npm/@big/icons/-/icons-5.0.0.tgz', $headers)->assertRedirect('https://registry.npmjs.org/@big/icons/-/icons-5.0.0.tgz');
        $this->get('/npm/@big/icons/-/other-5.0.0.tgz', $headers)->assertNotFound();
        $this->assertSame([1, 0], [count($this->asked), Package::count()]);

        $this->get('/npm/@big%2fmissing', $headers)->assertNotFound()->assertJsonStructure(['error']);
    }

    public function test_npm_keeps_the_copy_it_has_when_nothing_changed(): void
    {
        [, $headers] = $this->client(scheme: 'Bearer');
        $this->rules(['direct' => ['icons']]);
        $this->upstream['https://registry.npmjs.org/icons'] = fn (Request $request) => $request->hasHeader('If-None-Match', '"v1"')
            ? Http::response('', 304)
            : Http::response('{"name":"icons","kind":"'.$request->header('Accept')[0].'"}', 200, ['ETag' => '"v1"']);

        $short = $this->get('/npm/icons', $headers + ['Accept' => 'application/vnd.npm.install-v1+json; q=1.0, application/json; q=0.8, */*'])->assertOk()->assertHeader('ETag', '"v1"');
        $this->assertStringContainsString('vnd.npm.install-v1+json', $short->streamedContent());
        $this->get('/npm/icons', $headers + ['If-None-Match' => '"v1"'])->assertStatus(304);

        $this->upstream['https://registry.npmjs.org/icons'] = Http::response('Down', 503);
        $this->get('/npm/icons', $headers)->assertStatus(502)->assertJsonStructure(['error']);
    }

    public function test_an_address_that_falls_between_two_pieces_of_a_document_is_changed_too(): void
    {
        [, $headers] = $this->client(scheme: 'Bearer');
        $this->rules(['direct' => ['icons']]);
        $tarball = '"tarball":"https://registry.npmjs.org/icons/-/icons-1.0.0.tgz"';

        foreach ([1, 20, strlen($tarball) - 1] as $over) {
            $before = '{"readme":"'.str_repeat('x', (1 << 20) - 13 - $over).'",';
            $this->upstream['https://registry.npmjs.org/icons'] = Http::response($before.$tarball.'}');

            $this->assertSame($before.'"tarball":"http://localhost/npm/icons/-/icons-1.0.0.tgz"}', $this->get('/npm/icons', $headers)->assertOk()->streamedContent());
        }
    }

    public function test_private_reserved_and_blocked_names_never_go_direct(): void
    {
        [$user, $headers] = $this->client();
        $project = Project::factory()->create();
        $private = new Package(['ecosystem' => Ecosystem::Composer, 'name' => 'house/secret', 'kind' => Package::PRIVATE, 'status' => Package::ACTIVE]);
        $private->project_id = $project->id;
        $private->save();
        Package::create(['ecosystem' => Ecosystem::Composer, 'name' => 'vendor/stopped', 'kind' => Package::MIRROR, 'status' => Package::BLOCKED]);
        $this->rules(['direct' => ['house/*', 'vendor/*', '@house/*'], 'reserved' => ['house/reserved', '@house/*'], 'denied' => ['vendor/denied']]);

        foreach (['house/secret', 'house/reserved', 'vendor/denied'] as $name) {
            $this->composerMetadata($name, $headers)->assertNotFound();
        }

        $this->get('/npm/@house%2fui', $headers)->assertNotFound();
        $this->assertSame([], $this->listed($this->composerMetadata('vendor/stopped', $headers), 'vendor/stopped'));
        $this->assertSame(0, $this->askedFor('*house*'));

        // With the mirror of a registry off, this server answers for private packages only.
        $this->rules(['composer_mirror' => false]);
        $this->composerMetadata('vendor/fine', $headers)->assertNotFound();
    }

    public function test_an_audit_covers_the_direct_packages(): void
    {
        [, $headers] = $this->client();
        $this->rules(['direct' => ['big/*'], 'reserved' => ['big/ours']]);
        $asked = null;
        $this->upstream['https://packagist.org/api/security-advisories/'] = function (Request $request) use (&$asked) {
            $asked = $request->data()['packages'];

            return Http::response(['advisories' => ['big/icons' => [['advisoryId' => 'PKSA-9', 'packageName' => 'big/icons']], 'stranger/thing' => [['advisoryId' => 'PKSA-8']]]]);
        };

        $answer = $this->post('/composer/advisories', ['packages' => ['big/icons', 'big/ours', 'acme/pdf']], $headers)->assertOk();

        $this->assertSame(['big/icons'], $asked);
        $this->assertSame(['big/icons'], array_keys($answer->json('advisories')));

        // An audit nobody can answer does not stop an install.
        $this->upstream['https://packagist.org/api/security-advisories/'] = Http::response('Down', 503);
        $this->post('/composer/advisories', ['packages' => ['big/icons']], $headers)->assertOk()->assertJson(['advisories' => []]);
    }

    public function test_the_mirror_of_a_package_that_goes_direct_is_kept_and_left_alone(): void
    {
        [$user, $headers] = $this->client();
        $this->onPackagist('acme/pdf', [$this->release('acme/pdf', '2.1.0', 1), $this->release('acme/pdf', '2.0.0')]);
        $this->composerMetadata('acme/pdf', $headers)->assertOk();
        $this->rules(['direct' => ['acme/pdf']]);

        $this->actingAs($user)->get('/packages/composer/acme/pdf')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('package.direct', true)->where('versions.0.verdict.status', 'allowed')->where('versions.0.verdict.code', 'direct'));
        $this->actingAs($user)->get('/packages?tab=mirrored')->assertInertia(fn (Assert $page) => $page->where('packages.0.direct', true)->where('rules.direct', ['acme/pdf']));

        $this->asked = [];
        $this->upstream['https://repo.packagist.org/lists/all/summary.json'] = Http::response(['filter' => ['malware' => []]]);
        $this->artisan('hub:packages-sync')->expectsOutput('0 mirrors refreshed.')->assertSuccessful();
        $this->assertSame(0, $this->askedFor('*/p2/*'));

        // Off the list, the rules are back.
        $this->rules(['direct' => []]);
        $this->assertSame(['2.0.0'], $this->listed($this->composerMetadata('acme/pdf', $headers), 'acme/pdf'));
    }
}
