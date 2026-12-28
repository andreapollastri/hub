<?php

namespace Tests\Concerns;

use App\Models\AccessToken;
use App\Models\User;
use App\Services\Packages\Policy;
use Composer\Semver\VersionParser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ZipArchive;

/**
 * The registry with a public registry that exists only in the test: every
 * request Hub would send to Packagist, GitHub or npm is answered from
 * $this->upstream, and remembered in $this->asked.
 */
trait WithPackages
{
    /** @var array<string, mixed> Address (with * for anything) => what it answers */
    protected array $upstream = [];

    /** @var list<string> */
    protected array $asked = [];

    private string $packagesPath;

    protected function setUpPackages(): void
    {
        $this->packagesPath = sys_get_temp_dir().'/hub-packages-'.bin2hex(random_bytes(8));
        config(['hub.packages.path' => $this->packagesPath, 'hub.packages.github_token' => null]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->asked[] = $request->method().' '.$request->url();

            foreach ($this->upstream as $pattern => $answer) {
                if (Str::is($pattern, $request->url())) {
                    return is_callable($answer) ? $answer($request) : $answer;
                }
            }

            return Http::response('Not found', 404);
        });

        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->packagesPath));
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    protected function rules(array $rules): void
    {
        Policy::fromArray($rules + Policy::current()->toArray())->save();
    }

    /**
     * @return array{0: User, 1: array<string, string>} The user and the headers of their token
     */
    protected function client(bool $admin = false, string $scheme = 'Basic'): array
    {
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => $admin])->save();
        $token = AccessToken::issue($user, 'test')[1];

        return [$user, ['Authorization' => $scheme === 'Basic' ? 'Basic '.base64_encode('token:'.$token) : 'Bearer '.$token]];
    }

    /**
     * How many requests went to addresses that match a pattern.
     */
    protected function askedFor(string $pattern): int
    {
        return count(array_filter($this->asked, fn (string $line) => Str::is($pattern, $line)));
    }

    // Packagist

    /**
     * One version of a Composer package as Packagist describes it.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function release(string $name, string $version, int $daysAgo = 30, array $extra = []): array
    {
        $commit = sha1($name.'@'.$version);

        return $extra + [
            'name' => $name,
            'description' => 'A package for the tests',
            'version' => $version,
            'version_normalized' => str_starts_with($version, 'dev-') ? $version : (new VersionParser)->normalize($version),
            'time' => now()->subDays($daysAgo)->toIso8601String(),
            'type' => 'library',
            'require' => ['php' => '^8.2'],
            'source' => ['type' => 'git', 'url' => "https://github.com/{$name}.git", 'reference' => $commit],
            'dist' => ['type' => 'zip', 'url' => "https://api.github.com/repos/{$name}/zipball/{$commit}", 'reference' => $commit, 'shasum' => ''],
        ];
    }

    /**
     * Put a Composer package on the public registry of the test.
     *
     * @param  list<array<string, mixed>>  $versions
     * @param  list<array<string, mixed>>  $dev
     * @param  array<string, string>|null  $files  What the archive of every version holds
     */
    protected function onPackagist(string $name, array $versions, array $dev = [], ?array $files = null): void
    {
        $base = 'https://repo.packagist.org/p2/'.$name;

        $this->upstream[$base.'.json'] = Http::response(['packages' => [$name => $versions]], 200, ['ETag' => '"'.md5((string) json_encode($versions)).'"']);
        $this->upstream[$base.'~dev.json'] = Http::response(['packages' => [$name => $dev]], 200, ['ETag' => '"'.md5((string) json_encode($dev)).'"']);
        $this->upstream["https://codeload.github.com/{$name}/legacy.zip/*"] = Http::response($this->zip($files ?? [
            'composer.json' => (string) json_encode(['name' => $name]),
            'src/Thing.php' => "<?php\n\nnamespace Acme;\n\nfinal class Thing {}\n",
        ]));
    }

    protected function composerMetadata(string $name, array $headers): TestResponse
    {
        return $this->get('/composer/p2/'.$name.'.json', $headers);
    }

    /**
     * The versions a Composer metadata response lists.
     *
     * @return list<string>
     */
    protected function listed(TestResponse $response, string $name): array
    {
        return array_column($response->json('packages')[$name] ?? [], 'version');
    }

    // npm

    /**
     * Put an npm package on the public registry of the test.
     *
     * @param  array<string, int>  $versions  Version => days since its release
     * @param  array<string, array<string, mixed>>  $manifests  What differs from a plain manifest, by version
     * @param  array<string, string>|null  $files
     */
    protected function onNpm(string $name, array $versions, array $manifests = [], ?array $files = null, ?string $latest = null): void
    {
        $document = ['_id' => $name, 'name' => $name, 'description' => 'An npm package for the tests', 'dist-tags' => ['latest' => $latest ?? (string) array_key_last($versions)], 'versions' => [], 'time' => ['created' => now()->subYear()->toIso8601ZuluString()], 'readme' => str_repeat('Long text. ', 2000)];
        $base = str_contains($name, '/') ? explode('/', $name)[1] : $name;

        foreach ($versions as $version => $daysAgo) {
            $version = (string) $version;
            $manifest = ($manifests[$version] ?? []) + ['name' => $name, 'version' => $version, 'main' => 'index.js', 'dependencies' => (object) []];
            $tarball = $this->tar(($files ?? ['index.js' => "module.exports = 1;\n"]) + ['package.json' => (string) json_encode(array_diff_key($manifest, ['dependencies' => 1]))]);

            $document['versions'][$version] = $manifest + ['dist' => [
                'tarball' => "https://registry.npmjs.org/{$name}/-/{$base}-{$version}.tgz",
                'shasum' => sha1($tarball),
                'integrity' => 'sha512-'.base64_encode(hash('sha512', $tarball, true)),
            ]];
            $document['time'][$version] = now()->subDays($daysAgo)->toIso8601ZuluString();

            $this->upstream["https://registry.npmjs.org/{$name}/-/{$base}-{$version}.tgz"] = Http::response($tarball);
        }

        $this->upstream['https://registry.npmjs.org/'.str_replace('/', '%2f', $name)] = Http::response((string) json_encode($document), 200, ['ETag' => '"'.md5((string) json_encode($document)).'"']);
    }

    // Archives

    /**
     * A zip as a code host makes it: every file under one directory.
     *
     * @param  array<string, string>  $files
     * @param  array<string, string>  $links  Path => target
     */
    protected function zip(array $files, array $links = [], string $root = 'package-1a2b3c4/'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hub-zip-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($files as $name => $content) {
            $zip->addFromString($root.$name, $content);
        }

        foreach ($links as $name => $target) {
            $zip->addFromString($root.$name, $target);
            $zip->setExternalAttributesName($root.$name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }

        $zip->close();
        $data = (string) file_get_contents($path);
        unlink($path);

        return $data;
    }

    /**
     * A gzipped tar as `npm pack` makes it: every file under "package/".
     *
     * @param  array<string, string>  $files
     * @param  array<string, string>  $links
     */
    protected function tar(array $files, array $links = [], string $root = 'package/'): string
    {
        $tar = '';

        $entry = function (string $name, string $content, string $flag, string $link = '') use (&$tar) {
            $header = str_pad($name, 100, "\0").'0000644'."\0".'0000000'."\0".'0000000'."\0".sprintf('%011o', strlen($content))."\0".sprintf('%011o', 1700000000)."\0"
                .'        '.$flag.str_pad($link, 100, "\0").'ustar'."\0".'00'.str_repeat("\0", 247);
            $header = substr_replace($header, sprintf('%06o', array_sum(array_map('ord', str_split($header))))."\0 ", 148, 8);

            $tar .= $header.$content.str_repeat("\0", (512 - strlen($content) % 512) % 512);
        };

        foreach ($files as $name => $content) {
            $entry($root.$name, $content, '0');
        }

        foreach ($links as $name => $target) {
            $entry($root.$name, '', '2', $target);
        }

        return (string) gzencode($tar.str_repeat("\0", 1024));
    }

    protected function archiveFile(string $data): string
    {
        $path = $this->packagesPath.'/fixture-'.bin2hex(random_bytes(6));
        @mkdir($this->packagesPath, 0750, true);
        file_put_contents($path, $data);

        return $path;
    }
}
