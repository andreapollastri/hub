<?php

/**
 * The demo installation the screenshots of the site are taken from: four people of an imaginary company, five
 * projects, a shop-api repository with three weeks of history on four branches, its pipeline runs and the
 * secrets of its project, and a registry with private and mirrored packages.
 *
 *   DB_DATABASE=/tmp/hub-demo/database.sqlite HUB_REPOSITORIES_PATH=/tmp/hub-demo/repositories \
 *       HUB_PACKAGES_PATH=/tmp/hub-demo/packages php tools/docs-site/demo/seed.php
 *
 * It refuses to run on a database that already has people in it. See tools/docs-site/README.md.
 */

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\Ecosystem;
use App\Enums\PipelineStatus;
use App\Enums\AuditAction;
use App\Enums\ProjectRole;
use App\Enums\TokenAccess;
use App\Events\PipelineFinished;
use App\Listeners\Release;
use App\Models\AccessToken;
use App\Models\AuditEvent;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\Deployment;
use App\Models\DeployToken;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\PackageFinding;
use App\Models\PipelineRun;
use App\Models\PipelineSchedule;
use App\Models\PipelineStep;
use App\Models\Project;
use App\Models\Repository;
use App\Models\Secret;
use App\Models\SecurityScan;
use App\Models\Server;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Backups\RecoverySheet;
use App\Services\Backups\Worker;
use App\Services\Deployments\Deployer;
use App\Services\Deployments\Deployments;
use App\Services\Deployments\Environments;
use App\Services\Git\BranchRules;
use App\Services\Git\GitRepository;
use App\Services\Packages\Composer\ComposerPackages;
use App\Services\Packages\Policy;
use App\Services\Packages\Summary;
use App\Services\People\Invitations;
use App\Services\Pipelines\PipelineConfig;
use App\Services\Pipelines\PipelineRunner;
use App\Services\PullRequests\PullRequests;
use App\Services\Security\SecurityScans;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Concerns\FakeCipi;

$root = dirname(__DIR__, 3);
$app = require __DIR__.'/hub.php';
$app->make(Kernel::class)->bootstrap();

$database = (string) config('database.connections.sqlite.database');
if (! is_file($database)) {
    @mkdir(dirname($database), 0755, true);
    touch($database);
}
Artisan::call('migrate', ['--force' => true]);
if (User::query()->exists()) {
    fwrite(STDERR, "This database already has people in it: the demo wants an empty one.\n");
    exit(1);
}

// ------------------------------------------------------------------ people

$person = static fn (string $name, string $email): User => User::forceCreate([
    'name' => $name, 'email' => $email, 'password' => Hash::make('password'), 'email_verified_at' => now(),
]);
$andrea = $person('Andrea Pollastri', 'andrea@example.com');
$sara = $person('Sara Conti', 'sara@example.com');
$marco = $person('Marco Rinaldi', 'marco@example.com');
$elena = $person('Elena Greco', 'elena@example.com');
// Somebody who left a month ago: the account is there, and opens nothing
$luca = $person('Luca Ferri', 'luca@example.com');
foreach ([[$andrea, 90, 0], [$sara, 88, 26], [$marco, 88, 9], [$elena, 41, 1440 + 190], [$luca, 85, 31 * 1440]] as [$who, $since, $minutesAgo]) {
    $who->timestamps = false;
    $who->forceFill(['created_at' => now()->subDays($since), 'last_active_at' => now()->subMinutes($minutesAgo)])->save();
}
$sara->forceFill(['two_factor_secret' => encrypt('a-secret-of-the-demo'), 'two_factor_confirmed_at' => now()->subDays(60)])->save();
$marco->forceFill(['two_factor_secret' => encrypt('a-secret-of-the-demo'), 'two_factor_confirmed_at' => now()->subDays(12)])->save();
$luca->forceFill(['suspended_at' => now()->subDays(30)])->save();

// Most of them come in with Checkin
SsoProvider::create(['slug' => 'checkin', 'name' => 'Checkin', 'preset' => 'checkin', 'issuer' => 'https://checkin.example.com', 'client_id' => '01a2bef0-506f-7dc6-9948-4875e2b9f4b5',
    'client_secret' => 'demo', 'scopes' => 'openid profile email roles', 'create_users' => true, 'default_role' => 'member', 'role_claim' => 'roles', 'sync_roles' => true,
    'role_map' => [['value' => 'admin', 'role' => 'admin'], ['value' => 'member', 'role' => 'member']]]);
foreach ([[$andrea, 2], [$sara, 1], [$marco, 3], [$elena, 27]] as [$who, $hoursAgo]) {
    SsoIdentity::create(['user_id' => $who->id, 'provider' => 'checkin', 'subject' => "demo-{$who->id}", 'email' => $who->email, 'last_login_at' => now()->subHours($hoursAgo)]);
}

// ------------------------------------------------------------------ git

$git = static function (string $dir, array $args, array $env = []): string {
    $process = new Process(['git', ...$args], $dir, $env + ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
    $process->mustRun();

    return trim($process->getOutput());
};

/** One commit on the checked-out branch of a work tree: files to write, who and when (minutes ago). */
$commit = static function (string $dir, User $who, int $minutesAgo, string $message, array $files) use ($git): void {
    foreach ($files as $path => $content) {
        @mkdir(dirname($dir.'/'.$path), 0755, true);
        file_put_contents($dir.'/'.$path, $content);
    }
    $date = now()->subMinutes($minutesAgo)->toIso8601String();
    $git($dir, ['add', '-A']);
    $git($dir, ['commit', '-q', '-m', $message], [
        'GIT_AUTHOR_NAME' => $who->name, 'GIT_AUTHOR_EMAIL' => $who->email, 'GIT_AUTHOR_DATE' => $date,
        'GIT_COMMITTER_NAME' => $who->name, 'GIT_COMMITTER_EMAIL' => $who->email, 'GIT_COMMITTER_DATE' => $date,
    ]);
};

$work = sys_get_temp_dir().'/hub-demo-work-'.getmypid();

/** A project, its members, and its repositories: name => [description, callable(work tree) | null for an empty one]. */
$project = static function (string $name, string $stack, string $description, array $members, array $repositories) use ($git, $work): Project {
    $project = Project::create(['name' => $name, 'slug' => Project::uniqueSlug($name), 'description' => $description, 'stack' => $stack]);
    foreach ($members as [$user, $role]) {
        $project->addMember($user, $role);
    }
    foreach ($repositories as $slug => [$about, $history, $minutesAgo]) {
        $repository = $project->repositories()->create(['name' => $slug, 'slug' => $slug, 'description' => $about, 'default_branch' => 'main']);
        $bare = GitRepository::init($repository->storagePath(), 'main');
        if ($history === null) {
            continue;
        }
        $dir = $work.'/'.$project->slug.'-'.$slug;
        @mkdir($dir, 0755, true);
        $git($dir, ['init', '-q', '-b', 'main']);
        $history($dir);
        $git($dir, ['push', '-q', $repository->storagePath(), '--all']);
        $bare->ensureHead();
        $repository->forceFill(['pushed_at' => now()->subMinutes($minutesAgo)])->save();
        $latest = min($latest ?? $minutesAgo, $minutesAgo);
    }
    // A project was last touched when its newest push arrived.
    $project->timestamps = false;
    $project->forceFill(['created_at' => now()->subDays(90), 'updated_at' => now()->subMinutes($latest ?? 0)])->save();

    return $project;
};

// ------------------------------------------------------------------ shop-api: the repository of the screenshots

$refundV1 = <<<'PHP'
<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Refund;

class RefundService
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * Refund an order, in full or in part. Amounts are in cents.
     */
    public function refund(Order $order, ?int $amount = null, string $reason = ''): Refund
    {
        $amount ??= $order->total;

        $charge = $this->gateway->refund($order->payment_id, $amount);

        return $order->refunds()->create([
            'amount' => $amount,
            'reason' => $reason,
            'gateway_id' => $charge['id'],
            'refunded_at' => now(),
        ]);
    }
}

PHP;

$refundV2 = <<<'PHP'
<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Refund;
use InvalidArgumentException;

class RefundService
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * Refund an order, in full or in part. Amounts are in cents.
     */
    public function refund(Order $order, ?int $amount = null, string $reason = ''): Refund
    {
        $left = $order->total - $order->refunds()->sum('amount');
        $amount ??= $left;

        if ($amount < 1 || $amount > $left) {
            throw new InvalidArgumentException("Cannot refund {$amount}: {$left} left on order {$order->number}.");
        }

        $charge = $this->gateway->refund($order->payment_id, $amount);

        return $order->refunds()->create([
            'amount' => $amount,
            'reason' => $reason,
            'gateway_id' => $charge['id'],
            'refunded_at' => now(),
        ]);
    }
}

PHP;

// Two people who refund the same order at the same moment: the second one waits, and sees what is left
$refundV3 = strtr($refundV2, [
    "use App\\Models\\Refund;\n" => "use App\\Models\\Refund;\nuse Illuminate\\Support\\Facades\\DB;\n",
    "        \$left = \$order->total - \$order->refunds()->sum('amount');\n" => "        return DB::transaction(function () use (\$order, \$amount, \$reason) {\n            \$order = Order::lockForUpdate()->findOrFail(\$order->id);\n            \$left = \$order->total - \$order->refunds()->sum('amount');\n",
    "        \$amount ??= \$left;\n" => "            \$amount ??= \$left;\n",
    "        if (\$amount < 1 || \$amount > \$left) {\n            throw new InvalidArgumentException(\"Cannot refund {\$amount}: {\$left} left on order {\$order->number}.\");\n        }\n" => "            if (\$amount < 1 || \$amount > \$left) {\n                throw new InvalidArgumentException(\"Cannot refund {\$amount}: {\$left} left on order {\$order->number}.\");\n            }\n",
    "        \$charge = " => "            \$charge = ",
    "        return \$order->refunds()->create([\n            'amount' => \$amount,\n            'reason' => \$reason,\n            'gateway_id' => \$charge['id'],\n            'refunded_at' => now(),\n        ]);\n" => "            return \$order->refunds()->create([\n                'amount' => \$amount,\n                'reason' => \$reason,\n                'gateway_id' => \$charge['id'],\n                'refunded_at' => now(),\n            ]);\n        });\n",
]);

$readme = static fn (bool $refunds): string => "# shop-api\n\nThe REST API of the Acme shop: orders, payments and refunds.\n\n## Endpoints\n\n"
    ."| Method | Path | What it does |\n| --- | --- | --- |\n| GET | `/api/orders` | The orders of the signed-in customer |\n| POST | `/api/orders` | Place an order |\n"
    .($refunds ? "| POST | `/api/orders/{order}/refunds` | Refund an order, in full or in part |\n" : '')
    ."\n## Tests\n\n```sh\ncomposer test\n```\n";

$shopApi = static function (string $dir) use ($commit, $git, $andrea, $sara, $marco, $refundV1, $refundV2, $refundV3, $readme): void {
    $commit($dir, $marco, 21 * 1440, 'Initial commit', [
        'README.md' => $readme(false),
        '.gitignore' => "/vendor\n/node_modules\n.env\n.phpunit.cache\n",
        'composer.json' => json_encode([
            'name' => 'acme/shop-api', 'description' => 'The REST API of the Acme shop.', 'type' => 'project', 'license' => 'proprietary',
            'require' => ['php' => '^8.3', 'laravel/framework' => '^12.0', 'acme/invoice-pdf' => '^2.1'],
            'require-dev' => ['phpunit/phpunit' => '^11.5', 'laravel/pint' => '^1.18'],
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
            'scripts' => ['test' => 'phpunit'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        'phpunit.xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"vendor/autoload.php\" colors=\"true\">\n    <testsuites>\n        <testsuite name=\"Feature\">\n            <directory>tests/Feature</directory>\n        </testsuite>\n    </testsuites>\n</phpunit>\n",
    ]);
    $commit($dir, $marco, 20 * 1440, 'Add the orders API', [
        '.hub.yml' => <<<'YAML'
            php: 8.4
            services: [mariadb]
            secrets: [GATEWAY_KEY]

            stages:
              build:
                - composer
              test:
                - phpunit
              quality:
                - pint
              security:
                - composer-audit

            deploy:
              production:
                target: cipi://prod-01/shop
                approval: required
                health: /up
                smoke: php artisan shop:smoke
                env: [GATEWAY_KEY]
              staging:
                target: cipi://stg-01/shopstaging
                on: develop
                health: /up
              previews:
                target: cipi://stg-01/shopstaging
                on: pull_request

            YAML,
        'app/Models/Order.php' => "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\Relations\\HasMany;\n\nclass Order extends Model\n{\n    protected \$fillable = ['number', 'customer_id', 'total', 'payment_id', 'paid_at'];\n\n    protected function casts(): array\n    {\n        return ['total' => 'integer', 'paid_at' => 'datetime'];\n    }\n\n    public function refunds(): HasMany\n    {\n        return \$this->hasMany(Refund::class);\n    }\n}\n",
        'app/Http/Controllers/OrderController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Order;\nuse Illuminate\\Http\\Request;\n\nclass OrderController extends Controller\n{\n    public function index(Request \$request)\n    {\n        return Order::where('customer_id', \$request->user()->id)->latest()->paginate();\n    }\n\n    public function store(Request \$request)\n    {\n        \$data = \$request->validate(['items' => ['required', 'array', 'min:1']]);\n\n        return Order::place(\$request->user(), \$data['items']);\n    }\n}\n",
        'routes/api.php' => "<?php\n\nuse App\\Http\\Controllers\\OrderController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::middleware('auth:sanctum')->group(function () {\n    Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show']);\n});\n",
        'database/migrations/2026_11_22_090000_create_orders_table.php' => "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('orders', function (Blueprint \$table) {\n            \$table->id();\n            \$table->string('number')->unique();\n            \$table->foreignId('customer_id');\n            \$table->unsignedInteger('total');\n            \$table->string('payment_id')->nullable();\n            \$table->timestamp('paid_at')->nullable();\n            \$table->timestamps();\n        });\n    }\n};\n",
    ]);
    $commit($dir, $sara, 12 * 1440, 'Add the payment gateway client', [
        'app/Services/PaymentGateway.php' => "<?php\n\nnamespace App\\Services;\n\nuse Illuminate\\Support\\Facades\\Http;\n\nclass PaymentGateway\n{\n    public function charge(string \$token, int \$amount): array\n    {\n        return \$this->post('charges', ['source' => \$token, 'amount' => \$amount]);\n    }\n\n    public function refund(string \$paymentId, int \$amount): array\n    {\n        return \$this->post('refunds', ['payment' => \$paymentId, 'amount' => \$amount]);\n    }\n\n    private function post(string \$path, array \$data): array\n    {\n        return Http::withToken(config('shop.gateway.key'))\n            ->timeout(config('shop.gateway.timeout'))\n            ->post(config('shop.gateway.url').'/'.\$path, \$data)\n            ->throw()\n            ->json();\n    }\n}\n",
        'config/shop.php' => "<?php\n\nreturn [\n    'currency' => 'EUR',\n\n    'gateway' => [\n        'url' => env('GATEWAY_URL', 'https://pay.example.com/v1'),\n        'key' => env('GATEWAY_KEY'),\n        'timeout' => 10,\n    ],\n];\n",
    ]);
    $commit($dir, $sara, 6 * 1440, 'Add refunds', [
        'app/Models/Refund.php' => "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Refund extends Model\n{\n    protected \$fillable = ['amount', 'reason', 'gateway_id', 'refunded_at'];\n\n    protected function casts(): array\n    {\n        return ['amount' => 'integer', 'refunded_at' => 'datetime'];\n    }\n}\n",
        'app/Services/RefundService.php' => $refundV1,
        'app/Http/Controllers/RefundController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Order;\nuse App\\Services\\RefundService;\nuse Illuminate\\Http\\Request;\n\nclass RefundController extends Controller\n{\n    public function store(Request \$request, Order \$order, RefundService \$refunds)\n    {\n        \$data = \$request->validate([\n            'amount' => ['nullable', 'integer', 'min:1'],\n            'reason' => ['nullable', 'string', 'max:200'],\n        ]);\n\n        return \$refunds->refund(\$order, \$data['amount'] ?? null, \$data['reason'] ?? '');\n    }\n}\n",
        'tests/Feature/RefundTest.php' => "<?php\n\nnamespace Tests\\Feature;\n\nuse App\\Models\\Order;\nuse Tests\\TestCase;\n\nclass RefundTest extends TestCase\n{\n    public function test_an_order_is_refunded_in_full(): void\n    {\n        \$order = Order::factory()->paid(4990)->create();\n\n        \$this->actingAsStaff()->postJson(\"/api/orders/{\$order->id}/refunds\")->assertCreated();\n\n        \$this->assertSame(4990, \$order->refunds()->sum('amount'));\n    }\n}\n",
        'routes/api.php' => "<?php\n\nuse App\\Http\\Controllers\\OrderController;\nuse App\\Http\\Controllers\\RefundController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::middleware('auth:sanctum')->group(function () {\n    Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show']);\n    Route::post('orders/{order}/refunds', [RefundController::class, 'store'])->middleware('can:refund,order');\n});\n",
    ]);
    $commit($dir, $andrea, 2 * 1440, 'Document the refund endpoint', ['README.md' => $readme(true)]);
    $commit($dir, $sara, 190, 'Refuse refunds larger than what is left', ['app/Services/RefundService.php' => $refundV2]);

    $git($dir, ['checkout', '-q', '-b', 'develop']);
    $commit($dir, $marco, 75, 'Give the gateway fifteen seconds', ['config/shop.php' => "<?php\n\nreturn [\n    'currency' => 'EUR',\n\n    'gateway' => [\n        'url' => env('GATEWAY_URL', 'https://pay.example.com/v1'),\n        'key' => env('GATEWAY_KEY'),\n        'timeout' => 15,\n    ],\n];\n"]);
    $git($dir, ['checkout', '-q', '-b', 'feature/partial-refunds', 'main']);
    $commit($dir, $sara, 40, 'Test several partial refunds on one order', ['tests/Feature/PartialRefundTest.php' => "<?php\n\nnamespace Tests\\Feature;\n\nuse App\\Models\\Order;\nuse Tests\\TestCase;\n\nclass PartialRefundTest extends TestCase\n{\n    public function test_refunds_add_up_to_the_total_and_no_further(): void\n    {\n        \$order = Order::factory()->paid(4990)->create();\n\n        \$this->actingAsStaff()->postJson(\"/api/orders/{\$order->id}/refunds\", ['amount' => 3000])->assertCreated();\n        \$this->actingAsStaff()->postJson(\"/api/orders/{\$order->id}/refunds\", ['amount' => 3000])->assertUnprocessable();\n    }\n}\n"]);
    $commit($dir, $sara, 38, 'Lock the order while it is refunded', ['app/Services/RefundService.php' => $refundV3]);
    $git($dir, ['checkout', '-q', '-b', 'fix/gateway-retries', 'feature/partial-refunds']);
    $commit($dir, $sara, 30, 'Ask the gateway again after a time-out', ['tests/Feature/RefundTest.php' => "<?php\n\nnamespace Tests\\Feature;\n\nuse App\\Models\\Order;\nuse Illuminate\\Support\\Facades\\Http;\nuse Tests\\TestCase;\n\nclass RefundTest extends TestCase\n{\n    public function test_the_gateway_is_asked_once(): void\n    {\n        Http::fakeSequence('pay.example.com/*')->pushStatus(504)->push(['id' => 're_1']);\n        \$order = Order::factory()->paid(4990)->create();\n\n        \$this->actingAsStaff()->postJson(\"/api/orders/{\$order->id}/refunds\")->assertCreated();\n\n        Http::assertSentCount(1);\n    }\n}\n"]);
    $git($dir, ['checkout', '-q', '-b', 'hotfix/vat-rounding', 'main']);
    $commit($dir, $andrea, 26, 'Round VAT half up, to the cent', ['app/Services/Vat.php' => "<?php\n\nnamespace App\\Services;\n\nclass Vat\n{\n    public static function of(int \$net, float \$rate): int\n    {\n        return (int) round(\$net * \$rate, 0, PHP_ROUND_HALF_UP);\n    }\n}\n"]);
    $git($dir, ['checkout', '-q', 'main']);
};

/** A small repository: a README and a composer.json, two commits. */
$small = static fn (string $package, string $about, User $a, User $b, int $ago): Closure => static function (string $dir) use ($commit, $package, $about, $a, $b, $ago): void {
    $commit($dir, $a, $ago + 9 * 1440, 'Initial commit', ['README.md' => '# '.basename($package)."\n\n".$about."\n"]);
    $commit($dir, $b, $ago, 'Add composer.json', ['composer.json' => json_encode(['name' => $package, 'description' => $about, 'require' => ['php' => '^8.3']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"]);
};

/** The back office, with what a scan finds in one: a query, a certificate, two dependencies, and a key in a file. */
$admin = static function (string $dir) use ($commit, $marco, $sara): void {
    $lock = static fn (string $pdf): string => json_encode(['packages' => [
        ['name' => 'example/pdf-renderer', 'version' => $pdf], ['name' => 'laravel/framework', 'version' => 'v12.43.1'],
    ], 'packages-dev' => [['name' => 'pestphp/pest', 'version' => 'v4.2.0']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    $commit($dir, $marco, 40 * 1440, 'Initial commit', ['README.md' => "# shop-admin\n\nThe back office of the Acme shop.\n", 'composer.json' => json_encode(['name' => 'acme/shop-admin', 'require' => ['php' => '^8.3', 'laravel/framework' => '^12.0', 'example/pdf-renderer' => '^2.0']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"]);
    $commit($dir, $sara, 20 * 1440, 'Search in the list of the customers', ['app/Http/Controllers/CustomerController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse App\\Models\\Customer;\nuse Illuminate\\Http\\Request;\n\nclass CustomerController extends Controller\n{\n    public function index(Request \$request)\n    {\n        return Customer::query()\n            ->whereRaw(\"name like '%{\$request->search}%'\")\n            ->paginate();\n    }\n\n    public function store(Request \$request)\n    {\n        return Customer::create(\$request->all());\n    }\n}\n"]);
    $commit($dir, $marco, 11 * 1440, 'Send the parcels to the courier', ['app/Services/Courier.php' => "<?php\n\nnamespace App\\Services;\n\nuse Illuminate\\Support\\Facades\\Http;\n\nclass Courier\n{\n    public function send(array \$parcel): array\n    {\n        return Http::withoutVerifying()\n            ->post('https://api.courier.example/parcels', \$parcel)\n            ->json();\n    }\n}\n",
        'config/services.php' => "<?php\n\nreturn [\n    'stripe' => [\n        'secret' => '".'sk_'."live_Zt4Qm8Lw2Xr6Vb9Kc3Hn7Pd5',\n    ],\n];\n", 'composer.lock' => $lock('2.1.3')]);
    $commit($dir, $sara, 2 * 1440, 'Test the search of the customers', ['tests/Feature/CustomerSearchTest.php' => "<?php\n\nnamespace Tests\\Feature;\n\nuse Tests\\TestCase;\n\nclass CustomerSearchTest extends TestCase\n{\n    //\n}\n"]);
};

// ------------------------------------------------------------------ projects

$project('Acme Shop', 'laravel', 'The online shop of Acme: the API, the back office and the storefront.', [
    [$andrea, ProjectRole::Owner], [$marco, ProjectRole::Maintainer], [$sara, ProjectRole::Developer], [$elena, ProjectRole::Reporter],
], [
    'shop-api' => ['The REST API of the shop: orders, payments and refunds', $shopApi, 26],
    'shop-admin' => ['The back office, in Laravel and Inertia', $admin, 2 * 1440],
    'storefront' => ['The new storefront — nothing pushed yet', null, 0],
]);
$project('Billing', 'package', 'Composer packages the other projects share: invoices and VAT rules.', [
    [$andrea, ProjectRole::Owner], [$sara, ProjectRole::Developer],
], [
    'invoice-pdf' => ['Invoices as PDF, with the numbering the law asks for', $small('acme/invoice-pdf', 'Invoices as PDF.', $andrea, $sara, 5 * 1440), 5 * 1440],
    'vat-rules' => ['VAT rates and rounding, country by country', $small('acme/vat-rules', 'VAT rates and rounding.', $sara, $andrea, 9 * 1440), 9 * 1440],
]);
$project('Intranet', 'symfony', 'Holidays, expenses and the phone book of the company.', [
    [$marco, ProjectRole::Owner], [$andrea, ProjectRole::Maintainer], [$elena, ProjectRole::Developer],
], [
    'intranet' => ['The intranet application', $small('acme/intranet', 'The intranet of Acme.', $marco, $elena, 3 * 1440), 3 * 1440],
]);
$project('Company blog', 'wordpress', 'The theme and the plugins of blog.acme.example.', [
    [$elena, ProjectRole::Owner], [$andrea, ProjectRole::Developer],
], [
    'theme' => ['The theme of the blog', $small('acme/blog-theme', 'The theme of the company blog.', $elena, $elena, 14 * 1440), 14 * 1440],
    'newsletter-signup' => ['The plugin of the sign-up form', $small('acme/newsletter-signup', 'A sign-up form for the newsletter.', $elena, $andrea, 30 * 1440), 30 * 1440],
]);
$project('Operations', 'other', 'Runbooks and the scripts that keep the servers tidy.', [
    [$marco, ProjectRole::Owner], [$andrea, ProjectRole::Reporter],
], [
    'runbooks' => ['What to do when the pager rings', $small('acme/runbooks', 'Runbooks of the operations team.', $marco, $marco, 6 * 1440), 6 * 1440],
]);

// ------------------------------------------------------------------ pipelines of shop-api, and the secrets of its project

// The runs are written as they would have ended, with what their steps would have printed: the demo has no Docker.
$shop = Project::where('slug', 'acme-shop')->firstOrFail();
$api = $shop->repositories()->where('slug', 'shop-api')->firstOrFail();

foreach ([['GATEWAY_KEY', $marco, 12], ['SENTRY_DSN', $marco, 12], ['PACKAGIST_TOKEN', $andrea, 3]] as [$name, $who, $daysAgo]) {
    $secret = new Secret(['name' => $name, 'value' => 'demo-'.bin2hex(random_bytes(12))]);
    $secret->updated_by = $who->id;
    $shop->secrets()->save($secret);
    $secret->timestamps = false;
    $secret->forceFill(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->save();
}

$config = PipelineConfig::parse(<<<'YAML'
    php: 8.4
    services: [mariadb]
    secrets: [GATEWAY_KEY]

    stages:
      build:
        - composer
      test:
        - phpunit
      quality:
        - pint
      security:
        - composer-audit
    YAML);

$logs = [
    PipelineRunner::SETUP => "Starting mariadb (mariadb:11)\nWorkspace ready: the files of commit {commit}, without the Git history\nContainer ready: hub-runner:php8.4, with mariadb\n",
    'composer' => "Installing dependencies from lock file (including require-dev)\nVerifying lock file contents can be installed on current platform.\nPackage operations: 112 installs, 0 updates, 0 removals\nGenerating optimized autoload files\n> Illuminate\\Foundation\\ComposerScripts::postAutoloadDump\n> @php artisan package:discover --ansi\n\n   INFO  Discovering packages.\n\n  acme/invoice-pdf ...................................................... DONE\n  laravel/tinker ........................................................ DONE\n  nesbot/carbon ......................................................... DONE\n\n86 packages you are using are looking for funding.\n",
    'phpunit' => "PHPUnit 11.5.46 by Sebastian Bergmann and contributors.\n\nRuntime:       PHP 8.4.29\nConfiguration: /workspace/phpunit.xml\n\n...............S.                                                 17 / 17 (100%)\n\nTime: 00:02.318, Memory: 38.50 MB\n\nOK, but some tests were skipped!\nTests: 17, Assertions: 53, Skipped: 1.\n",
    'phpunit:failed' => "PHPUnit 11.5.46 by Sebastian Bergmann and contributors.\n\nRuntime:       PHP 8.4.29\nConfiguration: /workspace/phpunit.xml\n\n......F.......F..S                                                18 / 18 (100%)\n\nTime: 00:02.671, Memory: 38.50 MB\n\nThere were 2 failures:\n\n1) Tests\\Feature\\PartialRefundTest::test_refunds_add_up_to_the_total_and_no_further\nExpected response status code [422] but received 201.\n\n/workspace/tests/Feature/PartialRefundTest.php:15\n\n2) Tests\\Feature\\RefundTest::test_the_gateway_is_asked_once\nFailed asserting that 2 matches expected 1.\nThe gateway was called again after a time-out.\n\n/workspace/tests/Feature/RefundTest.php:18\n\nFAILURES!\nTests: 18, Assertions: 55, Failures: 2, Skipped: 1.\n",
    'pint' => "\n  .......................\n\n  ──────────────────────────────────────────────────────────────────── Laravel\n    PASS   ................................................... 23 files\n",
    'pint:failed' => "\n  ......................⨯\n\n  ──────────────────────────────────────────────────────────────────── Laravel\n    FAIL   ................................... 23 files, 1 style issue\n  ⨯ tests/Feature/PartialRefundTest.php      no_unused_imports, ordered_imports\n",
    'composer-audit' => "No security vulnerability advisories found.\n",
];

/** One run of the pipeline: where it ended ('passed', a stage that failed, 'canceled' in a stage) and how long each stage took. */
$run = static function (string $ref, ?User $who, string $trigger, int $minutesAgo, string $end, array $seconds, int $back = 0) use ($api, $config, $logs, $git): PipelineRun {
    $commit = $git($api->storagePath(), ['rev-parse', $ref.'~'.$back]);
    $git = $api->git();
    $last = $git->lastCommit($commit);
    [$outcome, $at] = array_pad(explode(' ', $end), 2, null);

    $run = PipelineRun::start($api, $who, [
        'trigger' => $trigger, 'ref' => $ref, 'ref_type' => 'branch', 'commit_sha' => $commit,
        'commit_subject' => $last['subject'], 'commit_author' => $last['author_name'], 'config' => $config->toArray(),
        'status' => PipelineStatus::from($outcome),
    ]);
    $clock = now()->subMinutes($minutesAgo);
    $started = $clock->copy();
    $state = PipelineStatus::Passed;
    $position = 0;

    foreach ($config->stages as $stage => $steps) {
        $job = $run->jobs()->create(['position' => $position++, 'stage' => $stage, 'php' => '8.4', 'status' => PipelineStatus::Pending]);
        $ends = $at === $stage;
        $jobStarted = $clock->copy();
        $took = $seconds[$stage] ?? 5;

        foreach ([['name' => PipelineRunner::SETUP, 'command' => ''], ...$steps] as $index => $step) {
            $row = $job->steps()->create(['position' => $index, 'name' => $step['name'], 'command' => $step['command'], 'status' => PipelineStatus::Pending]);

            if ($state !== PipelineStatus::Passed) {
                $row->forceFill(['status' => $state === PipelineStatus::Canceled ? PipelineStatus::Canceled : PipelineStatus::Skipped])->save();

                continue;
            }

            $setup = $index === 0;
            $status = $ends && ! $setup ? PipelineStatus::from($outcome) : PipelineStatus::Passed;
            $spent = $setup ? 3 : max(1, $took - 3);
            $log = str_replace('{commit}', substr($commit, 0, 7), $logs[$step['name'].($status === PipelineStatus::Failed ? ':failed' : '')] ?? '');
            $row->forceFill([
                'status' => $status, 'exit_code' => match ($status) { PipelineStatus::Passed => 0, PipelineStatus::Failed => 1, default => null },
                'log' => $status === PipelineStatus::Canceled ? "Canceled.\n" : $log,
                'started_at' => $clock->copy(), 'finished_at' => $clock->addSeconds($spent)->copy(),
            ])->save();
            $state = $status;
        }

        $job->forceFill($jobStarted->equalTo($clock)
            ? ['status' => $state === PipelineStatus::Canceled ? PipelineStatus::Canceled : PipelineStatus::Skipped]
            : ['status' => $state, 'started_at' => $jobStarted, 'finished_at' => $clock->copy()])->save();
    }

    $run->timestamps = false;
    $run->forceFill(['created_at' => $started, 'updated_at' => $clock, 'started_at' => $started, 'finished_at' => $clock->copy(), 'heartbeat_at' => $clock->copy()])->save();

    return $run;
};

// What a failed Pint and a failed test leave next to the lines, on the pull request of the partial refunds
$notes = static function (PipelineRun $run, string $step, array $notes, ?array $tests = null): void {
    $row = PipelineStep::whereIn('pipeline_job_id', $run->jobs()->select('id'))->where('name', $step)->firstOrFail();
    $row->forceFill(['tests' => $tests])->save();
    foreach ($notes as $note) {
        $run->notes()->create(['pipeline_step_id' => $row->id] + $note);
    }
};

$run('main', $marco, 'push', 20 * 1440 - 5, 'passed', ['build' => 41, 'test' => 9, 'quality' => 6, 'security' => 5], back: 4);
$run('main', $marco, 'push', 2 * 1440, 'passed', ['build' => 38, 'test' => 11, 'quality' => 6, 'security' => 5], back: 1);
$run('main', $andrea, 'manual', 2 * 1440 - 30, 'canceled test', ['build' => 37, 'test' => 14], back: 1);
$run('main', $sara, 'push', 189, 'passed', ['build' => 39, 'test' => 12, 'quality' => 6, 'security' => 5]);
$run('develop', $marco, 'push', 74, 'passed', ['build' => 36, 'test' => 12, 'quality' => 7, 'security' => 5]);
$failed = $run('feature/partial-refunds', $sara, 'push', 37, 'failed quality', ['build' => 40, 'test' => 13, 'quality' => 6]);
$notes($failed, 'phpunit', [], ['total' => 17, 'failed' => 0, 'skipped' => 1, 'seconds' => 2.318]);
$notes($failed, 'pint', [['kind' => 'check', 'level' => 'warning', 'message' => 'no_unused_imports, ordered_imports', 'path' => 'tests/Feature/PartialRefundTest.php']]);
$broken = $run('fix/gateway-retries', $sara, 'push', 29, 'failed test', ['build' => 39, 'test' => 14]);
$notes($broken, 'phpunit', [
    ['kind' => 'test', 'level' => 'error', 'title' => 'PartialRefundTest › test_refunds_add_up_to_the_total_and_no_further', 'message' => 'Expected response status code [422] but received 201.', 'path' => 'tests/Feature/PartialRefundTest.php', 'line' => 15],
    ['kind' => 'test', 'level' => 'error', 'title' => 'RefundTest › test_the_gateway_is_asked_once', 'message' => "Failed asserting that 2 matches expected 1.\nThe gateway was called again after a time-out.", 'path' => 'tests/Feature/RefundTest.php', 'line' => 18],
], ['total' => 18, 'failed' => 2, 'skipped' => 1, 'seconds' => 2.671]);
$run('hotfix/vat-rounding', $andrea, 'push', 25, 'passed', ['build' => 38, 'test' => 12, 'quality' => 6, 'security' => 5]);

// ------------------------------------------------------------------ the rules of main, and the pull requests

$rules = app(BranchRules::class);
$rules->save($api, null, ['pattern' => 'main', 'push' => 'nobody', 'merge' => 'maintainer', 'approvals' => 1, 'pipeline' => true], $andrea);
$rules->save($api, null, ['pattern' => 'release/*', 'push' => 'maintainer', 'merge' => 'maintainer'], $andrea);
$pulls = app(PullRequests::class);
$at = static function (int $minutesAgo, Closure $do): mixed {
    Date::setTestNow(now()->subMinutes($minutesAgo));
    try {
        return $do();
    } finally {
        Date::setTestNow();
    }
};

$broken->artifacts()->createMany([
    ['name' => 'coverage', 'php' => '8.4', 'file' => 'coverage.tar.gz', 'path' => 'demo/coverage', 'size' => 418_233, 'expires_at' => now()->addDays(14)],
    ['name' => 'log', 'php' => '8.4', 'file' => 'laravel.log', 'path' => 'demo/log', 'size' => 9_412, 'expires_at' => now()->addDays(14)],
]);
$nightly = (new PipelineSchedule(['cron' => '0 3 * * *', 'timezone' => 'Europe/Rome']))->forceFill(['repository_id' => $api->id]);
$nightly->forceFill(['next_at' => $nightly->next()])->save();

$at(72, fn () => $pulls->open($api, $marco, ['title' => 'Give the gateway fifteen seconds', 'source' => 'develop', 'target' => 'main', 'draft' => true]));
$partial = $at(37, fn () => $pulls->open($api, $sara, ['title' => 'Several partial refunds on one order', 'source' => 'feature/partial-refunds', 'target' => 'main', 'reviewers' => [$marco->id, $andrea->id],
    'description' => "The shop refunds **one item at a time**, so an order gets more refunds than one.\n\n- the sum never goes past what was paid;\n- `RefundService` locks the order, so two people cannot refund the same money twice."]));
$at(28, fn () => $pulls->open($api, $sara, ['title' => 'Ask the gateway again after a time-out', 'source' => 'fix/gateway-retries', 'target' => 'feature/partial-refunds']));
$vat = $at(24, fn () => $pulls->open($api, $andrea, ['title' => 'Round VAT half up, to the cent', 'source' => 'hotfix/vat-rounding', 'target' => 'main', 'reviewers' => [$marco->id], 'description' => 'What the tax office does. `0.5` goes up.']));
$question = $at(31, fn () => $pulls->comment($partial, $marco, ['body' => 'What happens to the refund at the gateway if saving ours fails after it?', 'path' => 'app/Services/RefundService.php', 'side' => 'new', 'line' => 28]));
$at(20, fn () => $pulls->comment($partial, $sara, ['body' => 'Good point: I pass the id of our row as the idempotency key, so asking again does not pay twice. Pushing it after lunch.', 'thread_id' => $question->id]));
$at(18, fn () => $pulls->review($partial, $marco, ['verdict' => 'changes', 'body' => 'The lock is right. Let us close the question on the gateway first, and Pint has something to say.']));
$at(9, fn () => $pulls->review($vat, $marco, ['verdict' => 'approved']));

// ------------------------------------------------------------------ what the scans of the code found

// Packagist is not asked: one advisory, about a package that does not exist
Http::fake(['packagist.org/*' => Http::response(['advisories' => ['example/pdf-renderer' => [['advisoryId' => 'PKSA-demo-7k2m', 'title' => 'A crafted document makes the renderer read files outside its working directory', 'cve' => 'CVE-2026-00000',
    'affectedVersions' => '>=2.0.0,<2.1.4', 'link' => 'https://example.com/advisories/pdf-renderer-path-traversal', 'severity' => 'high']]]])]);
$scans = app(SecurityScans::class);

foreach (Repository::query()->whereNotNull('pushed_at')->orderBy('id')->get() as $scanned) {
    $at(5 * 1440, fn () => $scans->ask($scanned, $scanned->git()->branchCommit('main')));
}

foreach (SecurityScan::query()->whereNull('finished_at')->orderBy('id')->get() as $scan) {
    $at(26, fn () => $scans->run($scan->repository, $scan->commit_sha));
}

$back = Repository::query()->where('slug', 'shop-admin')->sole();
$seen = ['sql-request' => 20, 'mass-assignment' => 20, 'tls' => 11, 'stripe' => 11];
foreach ($back->securityFindings as $finding) {
    $finding->forceFill(['seen_at' => now()->subDays($seen[$finding->rule] ?? 4)])->save();
}
$certificate = $back->securityFindings()->where('rule', 'tls')->sole();
$scans->dismiss($back, $certificate->fingerprint, ['reason' => 'accepted', 'note' => 'The test server of the courier signs its own certificate. To remove in January.'], $marco);

// ------------------------------------------------------------------ two servers, and what was sent there

// The releases are the work of the real engine: only the servers are pretended, by the same class the tests use
$servers = [];
foreach ([['prod-01', false], ['stg-01', true]] as [$name, $open]) {
    $servers[$name] = FakeCipi::start("https://{$name}.example.com", 'demo', fn (string $repository, string $branch) => $api->git()->branchCommit($branch));
    $server = Server::create(['name' => $name, 'url' => "https://{$name}.example.com", 'token' => 'demo', 'all_projects' => $open]);
    $server->forceFill(['version' => '6.2.0', 'tells' => true, 'checked_at' => now()->subMinutes(12), 'heard_at' => now()->subMinutes(26)])->save();
    $open || $server->projects()->attach($shop);
}
foreach ($servers as $pretended) {
    $pretended->prints = [
        'deploy' => "task deploy:info\ntask deploy:setup\ntask deploy:lock\ntask deploy:release\ntask deploy:update_code\ntask deploy:shared\ntask deploy:vendors\ntask artisan:storage:link\ntask artisan:migrate\n[localhost]    INFO  Nothing to migrate.\ntask artisan:optimize\ntask deploy:symlink\ntask workers:restart\ntask deploy:unlock\ntask deploy:cleanup\ntask deploy:success\n[localhost] info successfully deployed!",
        'artisan' => "\n   INFO  An order was placed, paid and refunded in the sandbox of the gateway.\n",
        'rollback' => "task rollback\n[localhost] info rolled back to the release before\ntask workers:restart",
        'preview-create' => "Preview created",
    ];
}
$servers['prod-01']->app('shop', $api->cloneUrl(), 'main', ['domain' => 'api.shop.example.com']);
$servers['stg-01']->app('shopstaging', $api->cloneUrl(), 'develop', ['domain' => 'staging.shop.example.com']);
app(Environments::class)->read($api);
foreach ($api->environments as $environment) {
    app(Environments::class)->look($environment);
}

/** Go on with the releases as the worker would, a few seconds at a time, until they wait for somebody or are over. */
$deployments = app(Deployments::class);
$carry = static function (int $minutesAgo, Closure $begin) use ($scans): void {
    Date::setTestNow(now()->subMinutes($minutesAgo));
    $begin();
    $open = Deployment::whereIn('status', [DeploymentStatus::Checking, DeploymentStatus::Queued, DeploymentStatus::Running]);
    while ((clone $open)->exists()) {
        (clone $open)->get()->each(fn (Deployment $deployment) => app(Deployer::class)->advance($deployment));
        SecurityScan::query()->whereNull('finished_at')->get()->each(fn (SecurityScan $scan) => $scans->run($scan->repository, $scan->commit_sha));
        Date::setTestNow(now()->addSeconds(3));
    }
    Date::setTestNow();
};
$release = static fn (int $run): Closure => static fn () => app(Release::class)->handlePipeline(new PipelineFinished($api->pipelineRun($run)));

$carry(20 * 1440 - 7, $release(1));
$carry(20 * 1440 - 30, fn () => $deployments->approve(Deployment::latest('id')->firstOrFail(), $marco));
$carry(2 * 1440 - 3, $release(2));
$carry(2 * 1440 - 12, fn () => $deployments->approve(Deployment::latest('id')->firstOrFail(), $marco));
$carry(187, $release(4));
$carry(72, $release(5));
$carry(23, $release(8));
// One that went wrong: staging answered an error, and went back by itself
$servers['stg-01']->health['shopstaging'] = '500';
$carry(16, fn () => $deployments->byHand($api->environments()->where('name', 'staging')->sole(), ['ref' => 'develop'], $marco, ProjectRole::Maintainer));
$servers['stg-01']->health['shopstaging'] = '200';

// ------------------------------------------------------------------ the registry: private packages, mirrors, the rules

// Nothing is fetched: the mirrors are written as they would be after a few weeks of installs.
$andrea->forceFill(['is_admin' => true])->save();
Policy::fromArray(['reserved' => ['acme/*', '@acme/*'], 'trusted' => ['laravel/*', 'esbuild'], 'direct' => ['@playwright/browser-*']])->save();

foreach ([['company-blog', 'theme'], ['operations', 'runbooks']] as [$slug, $repository]) {
    app(ComposerPackages::class)->publish(Project::where('slug', $slug)->firstOrFail()->repositories()->where('slug', $repository)->firstOrFail(), $andrea);
}

$installs = static function (Package $package, int $total): void {
    foreach (range(0, 20) as $day) {
        DB::table('package_download_days')->insert(['package_id' => $package->id, 'day' => now()->subDays($day)->toDateString(), 'count' => max(1, intdiv($total, 21) + ($day % 3) - 1)]);
    }
};

$kit = new Package(['ecosystem' => Ecosystem::Npm, 'name' => '@acme/ui-kit', 'kind' => Package::PRIVATE, 'description' => 'The buttons, forms and tables of the Acme back office.']);
$kit->forceFill(['project_id' => $shop->id, 'latest_version' => '2.4.1', 'versions_count' => 3, 'tags' => ['latest' => '2.4.1', 'next' => '3.0.0-beta.2'], 'changed_at' => now()->subHours(3)])->save();
foreach (['2.4.0' => 21, '2.4.1' => 2, '3.0.0-beta.2' => 0] as $version => $days) {
    $kit->versions()->create(['version' => $version, 'reference' => 'sha512-'.base64_encode(hash('sha512', $version, true)), 'metadata' => ['name' => '@acme/ui-kit', 'version' => $version], 'released_at' => now()->subDays($days)->subHours(3)])
        ->forceFill(['downloads' => 40 - $days])->save();
}
$kit->record(PackageEvent::PUBLISHED, $sara, '2.4.1');
$installs($kit, 96);

/**
 * A mirrored package. Versions are [days since the release, whether somebody installed it, whether it runs an install script].
 *
 * @param  array<string, array{0: int, 1?: bool, 2?: bool}>  $versions
 */
$mirror = static function (Ecosystem $ecosystem, string $name, string $about, User $by, int $known, array $versions, int $total, int $syncedMinutesAgo) use ($installs): Package {
    $package = new Package(['ecosystem' => $ecosystem, 'name' => $name, 'kind' => Package::MIRROR, 'description' => $about]);
    $package->forceFill(['requested_by' => $by->id, 'latest_version' => (string) array_key_first($versions), 'versions_count' => $known, 'checked_at' => now()->subMinutes($syncedMinutesAgo),
        'changed_at' => now()->subDays(2), 'advisories_at' => now()->subHours(9), 'created_at' => now()->subDays(26)])->save();

    $summary = [];
    foreach ($versions as $version => $row) {
        [$days, $stored, $scripts] = $row + [1 => false, 2 => false];
        $summary[$version] = ['released' => now()->subDays($days)->subHours(5)->getTimestamp(), 'reference' => sha1($name.$version), 'dev' => false, 'scripts' => $scripts];

        if ($stored) {
            $package->versions()->create(['version' => (string) $version, 'reference' => sha1($name.$version), 'released_at' => now()->subDays($days)])
                ->forceFill(['archive' => sha1((string) $version).'.zip', 'archive_size' => 40000 + crc32($name.$version) % 900000, 'archive_sha256' => hash('sha256', $name.$version),
                    'scanned_at' => now()->subDays(min($days, 20)), 'scanner' => 1, 'risk' => $scripts ? 'low' : null, 'downloads' => 3 + crc32($version.$name) % 60, 'downloaded_at' => now()->subHours(5)])->save();
        }
    }

    Summary::write($package, $summary);
    $package->record(PackageEvent::MIRRORED, $by);
    $installs($package, $total);

    return $package;
};

$mirror(Ecosystem::Composer, 'laravel/framework', 'The Laravel Framework.', $andrea, 742, ['v12.44.0' => [2], 'v12.43.1' => [9, true], 'v12.42.0' => [16, true], 'v12.41.1' => [23]], 412, 6);
$mirror(Ecosystem::Composer, 'pestphp/pest', 'The elegant PHP Testing Framework.', $sara, 181, ['v4.2.0' => [12, true], 'v4.1.6' => [40, true]], 188, 6);
$mirror(Ecosystem::Composer, 'spatie/laravel-pdf', 'Create PDFs in Laravel apps', $marco, 57, ['2.14.1' => [1], '2.14.0' => [84, true], '2.13.1' => [118]], 64, 14);
$mirror(Ecosystem::Composer, 'symfony/console', 'Eases the creation of beautiful and testable command line interfaces', $andrea, 811, ['v7.4.3' => [6, true], 'v7.4.2' => [30, true]], 371, 6);
$mirror(Ecosystem::Npm, 'vite', 'Native-ESM powered web dev build tool', $elena, 779, ['7.3.1' => [8, true], '7.3.0' => [25, true]], 143, 31);
$mirror(Ecosystem::Npm, 'esbuild', 'An extremely fast JavaScript and CSS bundler and minifier.', $elena, 356, ['0.27.2' => [18, true, true], '0.27.1' => [44, true, true]], 139, 31);
$mirror(Ecosystem::Npm, 'tailwindcss', 'A utility-first CSS framework for rapidly building custom user interfaces.', $elena, 2140, ['4.1.18' => [11, true], '4.1.17' => [37, true]], 127, 31);

// Two of them wait more than the three days of the others: they run code on every machine that installs them
Package::whereIn('name', ['vite', 'spatie/laravel-pdf'])->update(['cooldown_days' => 7]);
Package::where('name', 'acme/blog-theme')->firstOrFail()->sharedWith()->attach($shop->id);

// One package with everything the rules can say, under a name nobody owns.
$renderer = $mirror(Ecosystem::Composer, 'example/pdf-renderer', 'Renders HTML to PDF without a browser.', $sara, 31, [
    '2.3.0' => [1], '2.2.1' => [12, true], '2.2.0' => [19, true], '2.1.4' => [47, true], '2.1.3' => [61], '2.0.6' => [140, true], '2.0.5' => [171],
], 52, 14);

$renderer->advisories()->create(['key' => 'PKSA-demo-7k2m', 'title' => 'A crafted document makes the renderer read files outside its working directory', 'cve' => 'CVE-2026-00000',
    'link' => 'https://example.com/advisories/pdf-renderer-path-traversal', 'severity' => 'high', 'affected' => '>=2.0.0,<2.1.4', 'reported_at' => now()->subDays(45)]);

$poisoned = $renderer->versions()->where('version', '2.2.0')->firstOrFail();
$finding = new PackageFinding(['rule' => 'php.eval-encoded', 'severity' => 'critical', 'title' => 'Runs PHP code that is stored encoded', 'file' => 'src/Support/Compat.php', 'line' => 38,
    'excerpt' => '@eval(base64_decode($this->polyfill[\'table\']));']);
$finding->package_version_id = $poisoned->id;
$finding->save();
$poisoned->forceFill(['risk' => 'critical', 'downloads' => 0])->save();

$approved = $renderer->versions()->where('version', '2.0.6')->firstOrFail();
$approved->forceFill(['decision' => 'approved', 'decided_by' => $andrea->id, 'decided_at' => now()->subDays(30), 'decision_note' => 'The reports service does not render documents it did not write. Remove when it moves to 2.1.4.'])->save();

foreach ([
    [PackageEvent::APPROVED, $andrea, '2.0.6', 'The reports service does not render documents it did not write. Remove when it moves to 2.1.4.', 30 * 1440],
    [PackageEvent::FLAGGED, null, '2.2.0', 'Runs PHP code that is stored encoded (src/Support/Compat.php)', 19 * 1440 - 200],
    [PackageEvent::REFUSED, $marco, '2.2.0', 'Scan: Runs PHP code that is stored encoded', 19 * 1440 - 200],
    [PackageEvent::REFUSED, $sara, '2.3.0', 'New release: served from '.now()->addDays(2)->format('j M Y').', 09:12 UTC', 95],
] as [$action, $who, $version, $detail, $minutesAgo]) {
    $renderer->record($action, $who, $version, $detail);
    $renderer->events()->latest('id')->first()->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
}
$renderer->events()->where('action', PackageEvent::MIRRORED)->update(['created_at' => now()->subDays(26)]);

// ------------------------------------------------------------------ access tokens of the person who signs in

[$laptop] = AccessToken::issue($andrea, 'MacBook Pro', null);
$laptop->forceFill(['last_used_at' => now()->subMinutes(26), 'created_at' => now()->subDays(40)])->save();
[$script] = AccessToken::issue($andrea, 'Release script', now()->addDays(71), TokenAccess::Read);
$script->forceFill(['last_used_at' => now()->subDays(2), 'created_at' => now()->subDays(19)])->save();
[$desk] = AccessToken::issue($sara, 'ThinkPad', now()->addDays(52));
$desk->forceFill(['last_used_at' => now()->subMinutes(39), 'created_at' => now()->subDays(38)])->save();
$key = $sara->sshKeys()->create(['name' => 'ThinkPad', 'type' => 'ssh-ed25519', 'public_key' => 'AAAAC3NzaC1lZDI1NTE5AAAAIDemo', 'fingerprint' => 'SHA256:'.substr(base64_encode(hash('sha256', 'demo', true)), 0, 43)]);
$key->forceFill(['last_used_at' => now()->subDays(4), 'created_at' => now()->subDays(80)])->save();

// Who starts on Monday
app(Invitations::class)->bring('giulia@example.com', 'Giulia Ferrero', [Project::firstWhere('slug', 'acme-shop')->id => ProjectRole::Developer, Project::firstWhere('slug', 'intranet')->id => ProjectRole::Developer], $andrea);

// ------------------------------------------------------------------ a webhook, a passkey, and what the security log says

$shopApi = PipelineRun::query()->firstOrFail()->repository;
$shop = $shopApi->project;
$webhook = $shopApi->webhooks()->make(['url' => 'https://webhooks.example.com/shop', 'secret' => 'a-secret-of-the-demo', 'branch' => 'main']);
$webhook->createdBy()->associate($andrea);
$webhook->forceFill(['delivered_at' => now()->subMinutes(189), 'status' => 200, 'created_at' => now()->subDays(12)])->save();
$shopApi->mirror()->make(['url' => 'https://github.com/acme/shop-api.git', 'token' => 'a-token-of-the-demo', 'branches' => ['main', 'release/*']])
    ->forceFill(['created_by' => $andrea->id, 'refs' => [], 'synced_at' => now()->subMinutes(189), 'tried_at' => now()->subMinutes(189), 'created_at' => now()->subDays(9)])->save();
[$deploy] = DeployToken::issue($shopApi, $andrea, 'cipi:shop');
$deploy->forceFill(['last_used_at' => now()->subMinutes(189), 'created_at' => now()->subDays(12)])->save();
$passkey = $andrea->passkeys()->create(['name' => 'MacBook Pro', 'credential_id' => 'demo', 'credential' => []]);
$passkey->forceFill(['last_used_at' => now()->subHours(3), 'created_at' => now()->subDays(12)])->save();

AuditEvent::query()->delete();
$mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36';
$linux = 'Mozilla/5.0 (X11; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0';
foreach ([
    [$andrea, AuditAction::MemberAdded, null, 'Elena Greco: reporter', 'browser', '192.0.2.14', $mac, 9 * 1440],
    [$andrea, AuditAction::SecretSet, null, 'STRIPE_KEY', 'browser', '192.0.2.14', $mac, 4 * 1440],
    [$marco, AuditAction::Fetched, $shopApi, null, 'ssh', '198.51.100.23', null, 2 * 1440 + 40],
    [$marco, AuditAction::Pushed, $shopApi, 'main', 'ssh', '198.51.100.23', null, 2 * 1440],
    [$elena, AuditAction::Downloaded, $shopApi, 'main', 'browser', '203.0.113.80', $linux, 1440],
    [$sara, AuditAction::Pushed, $shopApi, 'main', 'https', '203.0.113.7', 'git/2.52.0', 189],
    [$marco, AuditAction::Pushed, $shopApi, 'develop', 'ssh', '198.51.100.23', null, 74],
    [$sara, AuditAction::ForcePushed, $shopApi, 'feature/partial-refunds', 'https', '203.0.113.7', 'git/2.52.0', 39],
    [$andrea, AuditAction::Pushed, $shopApi, 'hotfix/vat-rounding', 'browser', '192.0.2.14', $mac, 25],
] as [$who, $action, $on, $subject, $door, $ip, $agent, $ago]) {
    AuditEvent::create([
        'user_id' => $who->id, 'actor' => $who->name, 'action' => $action, 'project_id' => $shop->id, 'repository_id' => $on?->id,
        'subject' => $subject, 'door' => $door, 'ip' => $ip, 'agent' => $agent, 'created_at' => now()->subMinutes($ago),
    ]);
}

// ------------------------------------------------------------------ two places for the backups, and what happened there

$bucket = BackupDestination::create(['name' => 'Backblaze', 'driver' => 's3', 'config' => [
    'endpoint' => 'https://s3.eu-central-003.backblazeb2.com', 'region' => 'eu-central-003', 'bucket' => 'acme-hub', 'path' => '', 'key' => '003a1', 'secret' => 'a-secret-of-the-demo',
]]);
$nas = BackupDestination::create(['name' => 'Office NAS', 'driver' => 'sftp', 'config' => [
    'host' => 'nas.example.com', 'port' => 22, 'username' => 'hub', 'auth' => 'key', 'password' => null, 'path' => 'backups/hub', 'host_key' => 'SHA256:demo',
]]);
$night = now()->startOfDay()->addHours(3)->addMinutes(17);
$night = $night->isFuture() ? $night->subDay() : $night;
$worker = app(Worker::class);
// Real backups, to directories of the demo (hub.php), so that they can be opened: three nights, with a test on the first
foreach ([2, 1, 0] as $ago) {
    Date::setTestNow($night->copy()->subDays($ago));
    foreach ([[$bucket, 34], [$nas, 12]] as [$destination, $seconds]) {
        $kinds = $ago === 2 ? [BackupRun::BACKUP, BackupRun::TEST] : [BackupRun::BACKUP];
        foreach ($kinds as $kind) {
            $run = $worker->queue($destination, $kind, null);
            $worker->work(fn () => null);
            if ($run->refresh()->status !== BackupRun::OK) {
                fwrite(STDERR, "The {$kind} of the demo failed: {$run->message}\n");
                exit(1);
            }
            $run->forceFill(['finished_at' => $run->started_at->copy()->addSeconds($kind === BackupRun::TEST ? 9 : $seconds)])->save();
        }
    }
}
Date::setTestNow();
// The sheet names the address of Hub, so it is written with the one of the pictures
url()->forceRootUrl('https://hub.example.com');
url()->forceScheme('https');
app(RecoverySheet::class)->markSaved();

// ------------------------------------------------------------------ what hub-admin would have written about the updates

$version = (string) config('app.version');
file_put_contents((string) config('hub.server.update_state'), json_encode([
    'channel' => 'stable', 'version' => $version, 'repository' => 'https://github.com/andreapollastri/hub', 'nightly' => '04:23', 'auto' => true,
    'current' => $version, 'latest' => $version, 'main' => '', 'target' => '', 'update_available' => false, 'waiting_reason' => '',
    'checked_at' => $night->copy()->setTime(4, 23)->toIso8601ZuluString(), 'status' => 'ok', 'message' => "Updated from main-3964962 to {$version}.", 'pid' => null,
    'started_at' => $night->copy()->setTime(4, 23)->toIso8601ZuluString(), 'finished_at' => $night->copy()->setTime(4, 27)->toIso8601ZuluString(),
    'automatic' => true, 'log' => [],
]));

(new Process(['rm', '-rf', $work]))->run();
echo "Demo ready: sign in as andrea@example.com with the password \"password\".\n";
