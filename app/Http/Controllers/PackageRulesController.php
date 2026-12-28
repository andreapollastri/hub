<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\Setting;
use App\Services\Audit\AuditLog;
use App\Services\Packages\Policy;
use App\Services\Packages\PolicyEngine;
use App\Services\Packages\Severity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The rules of the registry. Everybody may read them; administrators edit them.
 */
class PackageRulesController extends Controller
{
    private const LISTS = ['trusted', 'denied', 'allowed', 'reserved', 'direct'];

    public function edit(Request $request): Response
    {
        $malware = Setting::read(PolicyEngine::MALWARE);

        return Inertia::render('packages/rules', [
            'rules' => collect(Policy::current()->toArray())->except('revision')->all(),
            // The mirrored packages an administrator gave a waiting time of their own.
            'cooldowns' => Package::where('kind', Package::MIRROR)->whereNotNull('cooldown_days')->orderBy('name')->get()
                ->map(fn (Package $package) => ['ecosystem' => $package->ecosystem->value, 'name' => $package->name, 'days' => $package->cooldown_days, 'url' => '/packages/'.$package->ecosystem->value.'/'.$package->name]),
            'malware' => ['count' => count($malware['list'] ?? []), 'fetched_at' => $malware['fetched_at'] ?? null],
            'history' => PackageEvent::where('action', PackageEvent::RULES)->with('user:id,name')->latest('id')->limit(10)->get()
                ->map(fn (PackageEvent $event) => ['detail' => $event->detail, 'user' => $event->user?->name, 'at' => $event->created_at?->getTimestamp()]),
            'can' => ['admin' => $request->user()->isAdmin()],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $pattern = ['string', 'max:214', 'regex:'.Policy::PATTERN];

        $data = $request->validate([
            'composer_mirror' => ['required', 'boolean'],
            'npm_mirror' => ['required', 'boolean'],
            'new_packages' => ['required', Rule::in(['allow', 'review'])],
            'cooldown_days' => ['required', 'integer', 'min:0', 'max:'.Policy::LONGEST_COOLDOWN],
            'advisories' => ['required', Rule::in([Severity::OFF, ...Severity::LEVELS])],
            'scan' => ['required', Rule::in([Severity::OFF, 'medium', 'high', 'critical'])],
            'dev_versions' => ['required', 'boolean'],
            'install_scripts' => ['required', Rule::in(['allow', 'block'])],
            ...collect(self::LISTS)->mapWithKeys(fn (string $list) => [$list => ['present', 'array', 'max:500'], $list.'.*' => $pattern])->all(),
        ], [
            '*.*.regex' => 'Write names such as spatie/laravel-pdf, spatie/* or @acme/*.',
        ]);

        $before = Policy::current();
        $after = Policy::fromArray(collect($data)->map(fn ($value) => is_array($value) ? array_values(array_unique($value)) : $value)->all() + ['revision' => $before->revision]);
        $changed = array_keys(array_filter(collect($after->toArray())->except('revision')->all(), fn ($value, $key) => $value !== $before->toArray()[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            $after->save();

            $event = new PackageEvent(['action' => PackageEvent::RULES, 'detail' => 'Changed: '.implode(', ', array_map(fn (string $key) => str_replace('_', ' ', $key), $changed))]);
            $event->user_id = $request->user()->id;
            $event->created_at = now();
            $event->save();
            app(AuditLog::class)->record(AuditAction::PackageRulesChanged, $request->user(), null, implode(', ', array_map(fn (string $key) => str_replace('_', ' ', $key), $changed)));
        }

        return back();
    }
}
