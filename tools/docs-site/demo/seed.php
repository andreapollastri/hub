<?php

/**
 * The demo installation the screenshots of the site are taken from: four people of an imaginary company, five
 * projects, and a shop-api repository with three weeks of history on four branches.
 *
 *   DB_DATABASE=/tmp/hub-demo/database.sqlite HUB_REPOSITORIES_PATH=/tmp/hub-demo/repositories \
 *       php tools/docs-site/demo/seed.php
 *
 * It refuses to run on a database that already has people in it. See tools/docs-site/README.md.
 */

declare(strict_types=1);

use App\Enums\ProjectRole;
use App\Models\AccessToken;
use App\Models\Project;
use App\Models\User;
use App\Services\Git\GitRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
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

$readme = static fn (bool $refunds): string => "# shop-api\n\nThe REST API of the Acme shop: orders, payments and refunds.\n\n## Endpoints\n\n"
    ."| Method | Path | What it does |\n| --- | --- | --- |\n| GET | `/api/orders` | The orders of the signed-in customer |\n| POST | `/api/orders` | Place an order |\n"
    .($refunds ? "| POST | `/api/orders/{order}/refunds` | Refund an order, in full or in part |\n" : '')
    ."\n## Tests\n\n```sh\ncomposer test\n```\n";

$shopApi = static function (string $dir) use ($commit, $git, $andrea, $sara, $marco, $refundV1, $refundV2, $readme): void {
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
    $git($dir, ['checkout', '-q', '-b', 'hotfix/vat-rounding', 'main']);
    $commit($dir, $andrea, 26, 'Round VAT half up, to the cent', ['app/Services/Vat.php' => "<?php\n\nnamespace App\\Services;\n\nclass Vat\n{\n    public static function of(int \$net, float \$rate): int\n    {\n        return (int) round(\$net * \$rate, 0, PHP_ROUND_HALF_UP);\n    }\n}\n"]);
    $git($dir, ['checkout', '-q', 'main']);
};

/** A small repository: a README and a composer.json, two commits. */
$small = static fn (string $package, string $about, User $a, User $b, int $ago): Closure => static function (string $dir) use ($commit, $package, $about, $a, $b, $ago): void {
    $commit($dir, $a, $ago + 9 * 1440, 'Initial commit', ['README.md' => '# '.basename($package)."\n\n".$about."\n"]);
    $commit($dir, $b, $ago, 'Add composer.json', ['composer.json' => json_encode(['name' => $package, 'description' => $about, 'require' => ['php' => '^8.3']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"]);
};

// ------------------------------------------------------------------ projects

$project('Acme Shop', 'laravel', 'The online shop of Acme: the API, the back office and the storefront.', [
    [$andrea, ProjectRole::Owner], [$marco, ProjectRole::Maintainer], [$sara, ProjectRole::Developer], [$elena, ProjectRole::Reporter],
], [
    'shop-api' => ['The REST API of the shop: orders, payments and refunds', $shopApi, 26],
    'shop-admin' => ['The back office, in Laravel and Inertia', $small('acme/shop-admin', 'The back office of the Acme shop.', $marco, $sara, 2 * 1440), 2 * 1440],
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

// ------------------------------------------------------------------ access tokens of the person who signs in

[$laptop] = AccessToken::issue($andrea, 'MacBook Pro', null);
$laptop->forceFill(['last_used_at' => now()->subMinutes(26), 'created_at' => now()->subDays(40)])->save();
[$script] = AccessToken::issue($andrea, 'Release script', now()->addDays(71));
$script->forceFill(['last_used_at' => now()->subDays(2), 'created_at' => now()->subDays(19)])->save();

(new Process(['rm', '-rf', $work]))->run();
echo "Demo ready: sign in as andrea@example.com with the password \"password\".\n";
