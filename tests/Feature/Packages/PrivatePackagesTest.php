<?php

namespace Tests\Feature\Packages;

use App\Enums\Ecosystem;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Models\AccessToken;
use App\Models\AuditEvent;
use App\Models\Package;
use App\Models\Project;
use App\Models\Repository;
use App\Models\User;
use App\Services\Git\GitRepository;
use App\Services\Packages\Composer\ComposerPackages;
use App\Services\Packages\Composer\Metadata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\WithPackages;
use Tests\TestCase;
use ZipArchive;

class PrivatePackagesTest extends TestCase
{
    use RefreshDatabase, WithPackages;

    private Project $project;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPackages();

        $this->project = Project::factory()->create(['slug' => 'shop']);
        $this->repository = $this->project->repositories()->create(['name' => 'sdk', 'slug' => 'sdk']);

        GitRepository::init($this->repository->storagePath())
            ->commitFile('main', null, 'composer.json', (string) json_encode(['name' => 'acme/shop-sdk', 'description' => 'PHP client for the shop', 'require' => ['php' => '^8.2'], 'autoload' => ['psr-4' => ['Acme\\Sdk\\' => 'src/']]]), 'Initial commit', 'Ada', 'ada@example.test');
    }

    /**
     * @return array{0: User, 1: array<string, string>}
     */
    private function member(ProjectRole $role, string $scheme = 'Basic'): array
    {
        [$user, $headers] = $this->client(scheme: $scheme);
        $this->project->addMember($user, $role);

        return [$user, $headers];
    }

    private function tag(string $name, string $branch = 'main'): string
    {
        $git = $this->repository->git();
        $commit = (string) $git->resolveCommit($branch);
        Process::path($this->repository->storagePath())->run(['git', 'tag', $name, $commit])->throw();

        return $commit;
    }

    private function commit(string $branch, string $path, string $content): string
    {
        $git = $this->repository->git();
        $parent = $git->resolveCommit($branch);
        $git->commitFile($branch, $parent ?? $git->resolveCommit('main'), $path, $content, 'Change '.$path, 'Ada', 'ada@example.test', $parent === null);

        return (string) $git->resolveCommit($branch);
    }

    private function publishNpm(array $headers, string $name, string $version, ?string $project = 'shop', array $manifest = [])
    {
        $manifest += ['name' => $name, 'version' => $version, 'main' => 'index.js', 'dependencies' => ['left-pad' => '^1.3.0']];
        $tarball = $this->tar(['package.json' => (string) json_encode($manifest), 'index.js' => "module.exports = 'kit';\n"]);
        $file = basename($name).'-'.$version.'.tgz';

        return $this->call('PUT', '/npm/'.($project === null ? '' : '-/projects/'.$project.'/').str_replace('/', '%2f', $name), server: $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']), content: (string) json_encode([
            '_id' => $name,
            'name' => $name,
            'dist-tags' => ['latest' => $version],
            'versions' => [$version => $manifest + ['dist' => ['tarball' => 'http://localhost/npm/'.$name.'/-/'.$file]]],
            '_attachments' => [$file => ['content_type' => 'application/octet-stream', 'data' => base64_encode($tarball), 'length' => strlen($tarball)]],
        ]));
    }

    public function test_a_repository_is_published_as_a_composer_package(): void
    {
        [$maintainer, $headers] = $this->member(ProjectRole::Maintainer);
        $first = $this->tag('v1.0.0');
        $second = $this->commit('main', 'src/Client.php', "<?php\n\nnamespace Acme\\Sdk;\n\nfinal class Client {}\n");
        $this->tag('v1.1.0');
        $this->tag('nightly');
        $branch = $this->commit('feature/retries', 'src/Retry.php', "<?php\n");

        $this->actingAs($maintainer)->post('/packages', ['repository' => $this->repository->id])->assertRedirect('/packages/composer/acme/shop-sdk');

        $package = Package::named(Ecosystem::Composer, 'acme/shop-sdk');
        $this->assertSame([Package::PRIVATE, $this->project->id, $this->repository->id, 'v1.1.0', 'PHP client for the shop'], [$package->kind, $package->project_id, $package->repository_id, $package->latest_version, $package->description]);
        $this->assertEqualsCanonicalizing(['v1.0.0', 'v1.1.0', 'dev-main', 'dev-feature/retries'], $package->versions()->pluck('version')->all());

        $stable = collect(Metadata::expand($this->composerMetadata('acme/shop-sdk', $headers)->assertOk()->json('packages')['acme/shop-sdk']))->keyBy('version');
        $this->assertEqualsCanonicalizing(['v1.0.0', 'v1.1.0'], $stable->keys()->all());
        $this->assertSame('1.0.0.0', $stable['v1.0.0']['version_normalized']);
        $this->assertSame(['type' => 'zip', 'url' => "http://localhost/composer/dist/acme/shop-sdk/{$first}/v1.0.0.zip", 'reference' => $first, 'shasum' => ''], $stable['v1.0.0']['dist']);
        $this->assertSame(['type' => 'git', 'url' => 'http://localhost/git/shop/sdk.git', 'reference' => $first], $stable['v1.0.0']['source']);
        $this->assertSame(['psr-4' => ['Acme\\Sdk\\' => 'src/']], $stable['v1.0.0']['autoload']);

        $dev = collect(Metadata::expand($this->get('/composer/p2/acme/shop-sdk~dev.json', $headers)->assertOk()->json('packages')['acme/shop-sdk']))->keyBy('version');
        $this->assertEqualsCanonicalizing(['dev-main', 'dev-feature/retries'], $dev->keys()->all());
        $this->assertSame($second, $dev['dev-main']['dist']['reference']);
        $this->assertTrue($dev['dev-main']['default-branch']);
        $this->assertSame("http://localhost/composer/dist/acme/shop-sdk/{$branch}/dev-feature/retries.zip", $dev['dev-feature/retries']['dist']['url']);

        // The archive is the repository at that commit.
        $zip = $this->get("/composer/dist/acme/shop-sdk/{$first}/v1.0.0.zip", $headers)->assertOk()->streamedContent();
        file_put_contents($path = $this->archiveFile($zip), $zip);
        $archive = new ZipArchive;
        $archive->open($path);
        $this->assertSame(1, $archive->numFiles - 1);
        $this->assertNotFalse($archive->locateName('acme-shop-sdk-'.substr($first, 0, 7).'/composer.json'));
        $this->get("/composer/dist/acme/shop-sdk/{$branch}/dev-feature/retries.zip", $headers)->assertOk();
        $this->get('/composer/dist/acme/shop-sdk/'.sha1('nope').'/v1.0.0.zip', $headers)->assertNotFound();

        $this->assertSame([], $this->asked);
    }

    public function test_a_push_brings_new_tags_and_branches_as_versions(): void
    {
        [$maintainer] = $this->member(ProjectRole::Maintainer);
        $package = app(ComposerPackages::class)->publish($this->repository, $maintainer);
        $this->assertSame(['dev-main'], $package->versions()->pluck('version')->all());

        $this->commit('main', 'src/Client.php', "<?php\n");
        $moved = $this->tag('2.0.0');
        app(ComposerPackages::class)->pushed($this->repository);

        $this->assertSame('2.0.0', $package->refresh()->latest_version);
        $this->assertSame($moved, $package->versions()->where('version', 'dev-main')->sole()->reference);

        // A tag that is deleted is a version that is gone.
        Process::path($this->repository->storagePath())->run(['git', 'tag', '-d', '2.0.0'])->throw();
        app(ComposerPackages::class)->pushed($this->repository);
        $this->assertSame(['dev-main'], $package->versions()->pluck('version')->all());
    }

    public function test_only_members_of_the_project_get_a_private_package_and_nobody_asks_the_public_registry_for_it(): void
    {
        [$maintainer, $headers] = $this->member(ProjectRole::Maintainer);
        [$reporter, $reporterHeaders] = $this->member(ProjectRole::Reporter);
        [$outsider, $outsiderHeaders] = $this->client();
        $this->onPackagist('acme/shop-sdk', [$this->release('acme/shop-sdk', '99.0.0')]);

        $this->actingAs($reporter)->post('/packages', ['repository' => $this->repository->id])->assertForbidden();
        $this->actingAs($maintainer)->post('/packages', ['repository' => $this->repository->id])->assertRedirect();

        $this->composerMetadata('acme/shop-sdk', $reporterHeaders)->assertOk();
        $this->composerMetadata('acme/shop-sdk', $outsiderHeaders)->assertNotFound();
        $this->assertSame([], $this->asked);

        $this->actingAs($outsider)->get('/packages/composer/acme/shop-sdk')->assertNotFound();
        $this->actingAs($reporter)->get('/packages/composer/acme/shop-sdk')->assertOk();
        $this->actingAs($reporter)->delete('/packages/'.Package::sole()->id)->assertForbidden();
        $this->actingAs($maintainer)->delete('/packages/'.Package::sole()->id)->assertRedirect('/packages?tab=private');
        $this->assertSame(0, Package::count());
        $this->assertTrue($this->repository->git()->exists());
    }

    public function test_a_repository_without_a_usable_composer_json_or_with_a_taken_name_is_not_published(): void
    {
        [$maintainer, $headers] = $this->member(ProjectRole::Maintainer);

        $this->onPackagist('acme/shop-sdk', [$this->release('acme/shop-sdk', '1.0.0')]);
        $this->composerMetadata('acme/shop-sdk', $headers)->assertOk();
        $this->actingAs($maintainer)->post('/packages', ['repository' => $this->repository->id])->assertSessionHasErrors('repository');

        $bare = $this->project->repositories()->create(['name' => 'docs', 'slug' => 'docs']);
        GitRepository::init($bare->storagePath())->commitFile('main', null, 'README.md', "# docs\n", 'Initial commit', 'Ada', 'ada@example.test');
        $this->actingAs($maintainer)->post('/packages', ['repository' => $bare->id])->assertSessionHasErrors('repository');
    }

    public function test_npm_packages_are_published_into_a_project_under_a_reserved_name(): void
    {
        [$developer, $headers] = $this->member(ProjectRole::Developer, 'Bearer');
        [, $reporterHeaders] = $this->member(ProjectRole::Reporter, 'Bearer');
        [, $outsiderHeaders] = $this->client(scheme: 'Bearer');

        // Without a reserved scope the name could also exist on the public registry.
        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0')->assertForbidden()->assertJsonPath('error', fn (string $error) => str_contains($error, '@acme/*'));
        $this->rules(['reserved' => ['@acme/*']]);

        $this->publishNpm($reporterHeaders, '@acme/ui-kit', '1.0.0')->assertForbidden();
        $this->publishNpm($outsiderHeaders, '@acme/ui-kit', '1.0.0')->assertNotFound();
        $this->publishNpm($headers, 'ui-kit', '1.0.0')->assertStatus(422);

        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0')->assertCreated()->assertJson(['ok' => true]);
        $this->publishNpm($headers, '@acme/ui-kit', '1.1.0')->assertCreated();
        $this->publishNpm($headers, '@acme/ui-kit', '1.1.0')->assertForbidden()->assertJsonPath('error', 'You cannot publish over the previously published version 1.1.0.');

        $package = Package::named(Ecosystem::Npm, '@acme/ui-kit');
        $this->assertSame([Package::PRIVATE, $this->project->id, '1.1.0', 2], [$package->kind, $package->project_id, $package->latest_version, $package->versions_count]);

        $document = $this->get('/npm/@acme%2fui-kit', $headers)->assertOk();
        $document->assertJsonPath('dist-tags.latest', '1.1.0');
        $this->assertSame('http://localhost/npm/@acme/ui-kit/-/ui-kit-1.1.0.tgz', $document->json('versions')['1.1.0']['dist']['tarball']);
        $this->assertSame(['left-pad' => '^1.3.0'], $document->json('versions')['1.0.0']['dependencies']);
        $this->assertStringStartsWith('sha512-', $document->json('versions')['1.1.0']['dist']['integrity']);

        $tarball = $this->get('/npm/@acme/ui-kit/-/ui-kit-1.1.0.tgz', $headers)->assertOk();
        $this->assertSame($document->json('versions')['1.1.0']['dist']['integrity'], 'sha512-'.base64_encode(hash_file('sha512', $tarball->baseResponse->getFile()->getPathname(), true)));

        $this->get('/npm/@acme%2fui-kit', $outsiderHeaders)->assertNotFound();
        $this->get('/npm/@acme/ui-kit/-/ui-kit-1.1.0.tgz', $outsiderHeaders)->assertNotFound();
        $this->get('/npm/@acme%2fnot-published', $headers)->assertNotFound();
        $this->assertSame([], $this->asked);
    }

    public function test_a_package_published_to_the_registry_itself_goes_to_the_project_of_its_repository(): void
    {
        [, $headers] = $this->member(ProjectRole::Developer, 'Bearer');
        [, $outsiderHeaders] = $this->client(scheme: 'Bearer');
        $this->rules(['reserved' => ['@acme/*']]);
        app(ComposerPackages::class)->publish($this->repository, User::first());

        // Nothing says where it belongs.
        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0', null)->assertStatus(422)->assertJsonPath('error', fn (string $error) => str_contains($error, 'cannot tell which project'));
        // A repository somewhere else says nothing either.
        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0', null, ['repository' => 'https://github.com/git/shop/sdk.git'])->assertStatus(422);
        // The repository of a project the publisher is not in.
        $this->publishNpm($outsiderHeaders, '@acme/ui-kit', '1.0.0', null, ['repository' => ['type' => 'git', 'url' => 'git+http://localhost/git/shop/sdk.git']])->assertNotFound();

        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0', null, ['repository' => ['type' => 'git', 'url' => 'git+http://localhost/git/shop/sdk.git']])->assertCreated();

        $package = Package::named(Ecosystem::Npm, '@acme/ui-kit');
        $this->assertSame([$this->project->id, $this->repository->id], [$package->project_id, $package->repository_id]);

        // Once it exists it stays in its project, whatever the next version says.
        $this->publishNpm($headers, '@acme/ui-kit', '1.1.0', null)->assertCreated();
        $this->publishNpm($outsiderHeaders, '@acme/ui-kit', '1.2.0', null)->assertNotFound();

        // A push to the repository reads the tags for the Composer package and leaves the npm one alone.
        $this->tag('v3.0.0');
        app(ComposerPackages::class)->pushed($this->repository);

        $this->assertSame(['1.0.0', '1.1.0'], $package->versions()->pluck('version')->all());
        $this->assertSame('v3.0.0', Package::named(Ecosystem::Composer, 'acme/shop-sdk')->latest_version);
    }

    public function test_what_is_published_must_be_the_package_it_says_it_is(): void
    {
        [, $headers] = $this->member(ProjectRole::Developer, 'Bearer');
        $this->rules(['reserved' => ['@acme/*']]);

        $tarball = $this->tar(['package.json' => '{"name":"@acme/other","version":"1.0.0"}']);
        $body = fn (string $data) => (string) json_encode(['name' => '@acme/ui-kit', 'versions' => ['1.0.0' => ['name' => '@acme/ui-kit', 'version' => '1.0.0']], '_attachments' => ['ui-kit-1.0.0.tgz' => ['data' => $data]]]);
        $put = fn (string $content) => $this->call('PUT', '/npm/-/projects/shop/@acme%2fui-kit', server: $this->transformHeadersToServerVars($headers), content: $content);

        $put($body(base64_encode($tarball)))->assertStatus(422)->assertJsonPath('error', 'The package.json inside the archive does not say @acme/ui-kit 1.0.0.');
        $put($body(base64_encode('not an archive')))->assertStatus(422);
        $put($body('***'))->assertStatus(422);
        $put('{}')->assertStatus(422);

        $this->assertSame(0, Package::count());
    }

    public function test_a_manager_removes_one_version_of_a_private_npm_package(): void
    {
        [$maintainer, $headers] = $this->member(ProjectRole::Maintainer, 'Bearer');
        $this->rules(['reserved' => ['@acme/*']]);
        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0')->assertCreated();
        $this->publishNpm($headers, '@acme/ui-kit', '1.1.0')->assertCreated();
        $package = Package::sole();

        $this->actingAs($maintainer)->post("/packages/{$package->id}/versions", ['version' => '1.1.0', 'action' => 'delete'])->assertRedirect();

        $this->assertSame(['1.0.0'], $package->versions()->pluck('version')->all());
        $this->get('/npm/@acme/ui-kit/-/ui-kit-1.1.0.tgz', $headers)->assertNotFound();
        $this->get('/npm/@acme%2fui-kit', $headers)->assertOk()->assertJsonMissingPath('dist-tags.latest');
    }

    public function test_a_token_that_only_reads_installs_and_does_not_publish(): void
    {
        $this->rules(['reserved' => ['@acme/*']]);
        [$developer, $headers] = $this->member(ProjectRole::Developer, 'Bearer');
        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0')->assertCreated();

        $readOnly = ['Authorization' => 'Bearer '.AccessToken::issue($developer, 'Web server', access: TokenAccess::Read)[1]];

        $this->get('/npm/@acme%2fui-kit', $readOnly)->assertOk();
        $this->publishNpm($readOnly, '@acme/ui-kit', '1.1.0')->assertForbidden()->assertJson(['error' => 'The token "Web server" is read only: it installs packages, it does not publish them.']);
        $this->assertSame(['1.0.0'], Package::named(Ecosystem::Npm, '@acme/ui-kit')->versions()->pluck('version')->all());
    }

    public function test_the_security_log_says_who_published_and_removed_a_package(): void
    {
        $this->rules(['reserved' => ['@acme/*']]);
        [$maintainer, $headers] = $this->member(ProjectRole::Maintainer, 'Bearer');
        $this->publishNpm($headers, '@acme/ui-kit', '1.0.0')->assertCreated();
        $this->actingAs($maintainer)->post('/packages', ['repository' => $this->repository->id]);
        $this->delete('/packages/'.Package::named(Ecosystem::Npm, '@acme/ui-kit')->id);

        $this->assertSame([
            ['package.published', '@acme/ui-kit 1.0.0', 'registry', $this->project->id],
            ['package.published', 'acme/shop-sdk', 'browser', $this->project->id],
            ['package.removed', '@acme/ui-kit', 'browser', $this->project->id],
        ], AuditEvent::where('action', 'like', 'package.%')->oldest('id')->get()->map(fn ($e) => [$e->action->value, $e->subject, $e->door, $e->project_id])->all());
    }
}
