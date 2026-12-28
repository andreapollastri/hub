<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Models\PackageEvent;
use App\Models\Setting;
use App\Services\Packages\PackageDesk;
use App\Services\Packages\PackageView;
use App\Services\Packages\PolicyEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The rules of the registry. Everybody may read them; administrators edit them.
 */
class PackageRulesController extends Controller
{
    public function edit(Request $request): Response
    {
        $malware = Setting::read(PolicyEngine::MALWARE);

        return Inertia::render('packages/rules', [
            'rules' => PackageView::rules(),
            // The mirrored packages an administrator gave a waiting time of their own.
            'cooldowns' => Package::where('kind', Package::MIRROR)->whereNotNull('cooldown_days')->orderBy('name')->get()
                ->map(fn (Package $package) => ['ecosystem' => $package->ecosystem->value, 'name' => $package->name, 'days' => $package->cooldown_days, 'url' => PackageView::url($package)]),
            'malware' => ['count' => count($malware['list'] ?? []), 'fetched_at' => $malware['fetched_at'] ?? null],
            'history' => PackageEvent::where('action', PackageEvent::RULES)->with('user:id,name')->latest('id')->limit(10)->get()
                ->map(fn (PackageEvent $event) => ['detail' => $event->detail, 'user' => $event->user?->name, 'at' => $event->created_at?->getTimestamp()]),
            'can' => ['admin' => $request->user()->isAdmin()],
        ]);
    }

    public function update(Request $request, PackageDesk $desk): RedirectResponse
    {
        $desk->setRules($request->all(), $request->user());

        return back();
    }
}
