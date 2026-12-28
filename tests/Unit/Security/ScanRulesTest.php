<?php

namespace Tests\Unit\Security;

use App\Enums\Ecosystem;
use App\Services\Security\Scan\CodeRules;
use App\Services\Security\Scan\LockFile;
use App\Services\Security\Scan\SecretRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScanRulesTest extends TestCase
{
    /** Made of pieces, so that this file does not look like it has one. */
    public static function secrets(): array
    {
        $random = 'aZ3kP9xQ7mN2vB8cR5tY1wL6';

        return [
            'stripe' => ['stripe', "'secret' => 'sk_".'live_'.$random."',"],
            'aws' => ['aws', 'AWS_ACCESS_KEY_ID=AK'.'IAQ7RZ2MXW4TBN6PLD'],
            'github' => ['github', 'token: gh'.'p_'.$random.'Hj4Kd8Sf0Gq3'],
            'a private key' => ['private-key', '-----BEGIN OPENSSH '.'PRIVATE KEY-----\n'.$random.$random.$random],
            'laravel' => ['laravel-key', 'APP_KEY=base'.'64:'.base64_encode(hash('sha256', 'hub', true))],
            'hub' => ['hub', 'hub_'.'pat_'.$random.$random],
        ];
    }

    #[DataProvider('secrets')]
    public function test_a_key_is_recognised(string $rule, string $line): void
    {
        $found = SecretRules::in($line);
        $this->assertSame([$rule], array_column($found, 'rule'));
        $this->assertSame([], SecretRules::in($line.' # hub:ignore'));

        $this->assertStringNotContainsString(substr($found[0]['found'], $rule === 'private-key' ? 40 : 13), SecretRules::mask($found[0]['found']));
    }

    public function test_what_only_looks_like_a_key_is_left_alone(): void
    {
        foreach ([
            "'key' => env('STRIPE_SECRET'),", 'AKIAIOSFODNN7EXAMPLE', 'STRIPE_SECRET=sk_live_'.str_repeat('x', 24), 'sk_'.'test_aZ3kP9xQ7mN2vB8cR5tY1wL6',
            'APP_KEY=', 'APP_KEY=base64:your-key-here', '"integrity": "sha512-aZ3kP9xQ7mN2vB8cR5tY1wL6=="', '-----BEGIN PUBLIC KEY-----', 'return "not a PEM key: -----BEGIN PRIVATE KEY-----";', '"-----BEGIN PRIVATE KEY-----\\n".$body', 'ghp_000000000000000000000000000000000000',
        ] as $line) {
            $this->assertSame([], SecretRules::in($line), $line);
        }

        $key = 'APP_KEY=base'.'64:'.base64_encode(hash('sha256', 'hub', true));
        $this->assertSame([[], [], 1, 1], [SecretRules::in($key, '.env.testing'), SecretRules::in($key, 'tests/.env.ci'), count(SecretRules::in($key, '.env')), count(SecretRules::in($key, '.env.production'))]);
    }

    public static function risky(): array
    {
        return [
            ['sql-request', 'php', 'DB::select("select * from users where name = \'{$request->name}\'");'],
            ['sql-request', 'php', "\$query->whereRaw('price > ' . request('price'));"],
            ['sql-request', 'php', '$query->orderByRaw($request->input("sort"));'],
            ['sql-variable', 'php', 'DB::statement("update orders set state = \'$state\'");'],
            ['command', 'php', 'exec("convert {$request->file} out.png");'],
            ['command', 'php', 'Process::run("ping ".$request->input("host"));'],
            ['include', 'php', 'include $_GET["page"].".php";'],
            ['unserialize', 'php', '$cart = unserialize(base64_decode($request->cookie("cart")));'],
            ['path', 'php', 'return response()->download(storage_path($request->input("file")));'],
            ['redirect', 'php', 'return redirect($request->input("next"));'],
            ['xss', 'blade', '<p>{!! request("message") !!}</p>'],
            ['xss-echo', 'php', 'echo "Hello ".$_GET["name"];'],
            ['mass-assignment', 'php', 'User::create($request->all());'],
            ['csrf', 'php', "\$middleware->validateCsrfTokens(except: ['*']);"],
            ['tls', 'php', 'Http::withoutVerifying()->get($url);'],
            ['weak-hash', 'php', '$user->password = md5($request->password);'],
            ['random', 'php', '$token = md5(uniqid());'],
            ['written-password', 'php', "'password' => 'Tr0ub4dor&3xyz',"],
            ['database-url', 'php', "'mysql://shop:Tr0ub4dor@db.internal/shop'"],
            ['js-dom', 'js', 'box.innerHTML = decodeURI(location.hash);'],
        ];
    }

    #[DataProvider('risky')]
    public function test_a_risky_line_is_found(string $rule, string $kind, string $line): void
    {
        $this->assertSame([$rule], array_column(CodeRules::in($kind, ['<?php', $line]), 'rule'));
        $this->assertSame([], CodeRules::in($kind, ['<?php', '// '.$line]), 'A comment runs nothing');
        $this->assertSame([], CodeRules::in($kind, ['<?php', $line.' // hub:ignore: only administrators']));
    }

    public function test_honest_lines_are_left_alone(): void
    {
        $php = [
            'DB::select("select * from users where name = ?", [$request->name]);',
            "\$query->whereRaw('price > ?', [\$request->integer('price')]);",
            "->selectRaw('count(*) as total')",
            '->orderByRaw("case severity when \'high\' then 0 else 1 end")',
            'DB::statement("alter table {$this->table} add column x int");',
            'User::create($request->validated());',
            'User::create($request->safe()->only("name"));',
            'return redirect($request->user()->homePath());',
            'return redirect()->route("home");',
            '$user->password = Hash::make($request->password);',
            '$etag = md5($contents);',
            '$token = Str::random(40);',
            "'password' => ['required', 'string', 'min:12'],",
            "'password' => env('DB_PASSWORD', ''),",
            "'password' => 'auth.password',",
            '$process = new Process(["convert", $request->path]);',
            'exec("ping ".escapeshellarg($request->host));',
            'echo e($_GET["name"]);',
            "'verify' => true,",
            '$contents = file_get_contents($path);',
            'include __DIR__."/auth.php";',
            '$includeOutput = (bool) $request->get("include_output", true);',
            'Rule::requiredIf($request->string("name") === "x"),',
            '$rules = ["include" => $request->include];',
        ];

        foreach ($php as $line) {
            $this->assertSame([], CodeRules::in('php', ['<?php', $line]), $line);
        }

        foreach (['{!! $html !!}', '{!! e(request("q")) !!}', '{{ request("q") }}', "{!! json_encode(old('tags')) !!}"] as $line) {
            $this->assertSame([], CodeRules::in('blade', [$line]), $line);
        }

        $this->assertSame([], CodeRules::in('js', ['box.innerHTML = template(items);', "fetch('/x', { headers: { token } });", 'const url = encodeURIComponent(location.href);']));
        $this->assertNull(CodeRules::kind('README.md'));
        $this->assertNull(CodeRules::kind('public/app.min.js'));
    }

    public function test_the_packages_are_read_from_every_lock_file(): void
    {
        $versions = fn (?array $read) => array_map(fn (array $installed) => array_column($installed, 'version'), $read[1]);

        $this->assertSame(['acme/one' => ['v1.0.0'], 'acme/two' => ['2.0']], $versions(LockFile::read('composer.lock', json_encode([
            'packages' => [['name' => 'acme/one', 'version' => 'v1.0.0']], 'packages-dev' => [['name' => 'Acme/Two', 'version' => '2.0']],
        ]))));
        $this->assertSame(['lodash' => ['4.17.20', '3.0.0'], '@acme/ui' => ['1.0.0']], $versions(LockFile::read('web/package-lock.json', json_encode(['lockfileVersion' => 3, 'packages' => [
            '' => ['name' => 'web', 'version' => '1.0.0'], 'node_modules/lodash' => ['version' => '4.17.20'], 'node_modules/@acme/ui' => ['version' => '1.0.0'],
            'node_modules/x/node_modules/lodash' => ['version' => '3.0.0'], 'node_modules/linked' => ['link' => true, 'version' => '1.0.0'],
        ]]))));
        $this->assertSame(['a' => ['1.0.0'], 'b' => ['2.0.0']], $versions(LockFile::read('package-lock.json', json_encode(['lockfileVersion' => 1, 'dependencies' => ['a' => ['version' => '1.0.0', 'dependencies' => ['b' => ['version' => '2.0.0']]]]]))));
        $this->assertSame(['@babel/core' => ['7.1.0'], 'lodash' => ['4.17.20']], $versions(LockFile::read('yarn.lock', "# yarn lockfile v1\n\n\n\"@babel/core@^7.0.0\", \"@babel/core@^7.1.0\":\n  version \"7.1.0\"\n  resolved \"https://registry.yarnpkg.com/x\"\n\nlodash@^4.0.0:\n  version \"4.17.20\"\n")));
        $this->assertSame(['@babel/core' => ['7.1.0'], 'lodash' => ['4.17.20']], $versions(LockFile::read('pnpm-lock.yaml', "lockfileVersion: '9.0'\npackages:\n  '@babel/core@7.1.0':\n    resolution: {integrity: x}\n  lodash@4.17.20:\n    resolution: {integrity: x}\n")));
        $this->assertSame([Ecosystem::Composer, []], LockFile::read('composer.lock', 'not json'));
        $this->assertNull(LockFile::read('pnpm-lock.yaml', "a: [\n"));
    }
}
