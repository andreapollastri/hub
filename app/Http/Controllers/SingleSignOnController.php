<?php

namespace App\Http\Controllers;

use App\Enums\SsoRole;
use App\Models\SsoProvider;
use App\Services\Sso\SsoPresets;
use App\Services\Sso\SsoProviders;
use App\Services\Sso\SsoSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The providers people can sign in with, for administrators.
 */
class SingleSignOnController extends Controller
{
    public function __construct(private readonly SsoProviders $providers) {}

    public function index(Request $request): Response
    {
        return Inertia::render('server/single-sign-on', [
            'providers' => SsoProviders::present(),
            'presets' => SsoPresets::all(),
            'roles' => array_map(fn (SsoRole $role) => ['value' => $role->value, 'label' => $role->label()], SsoRole::cases()),
            'only' => SsoSettings::only(),
            'callback_pattern' => str_replace('provider-name', '{name}', route('sso.callback', 'provider-name')),
            'tested' => $request->session()->get('sso_tested'),
        ]);
    }

    /** Whether it answers is said at once: a wrong address is found by who wrote it, not by who signs in. */
    public function store(Request $request): RedirectResponse
    {
        return back()->with('sso_tested', $this->providers->test($this->providers->save(null, $request->all(), $request->user())));
    }

    public function update(Request $request, SsoProvider $provider): RedirectResponse
    {
        return back()->with('sso_tested', $this->providers->test($this->providers->save($provider, $request->all(), $request->user())));
    }

    public function destroy(Request $request, SsoProvider $provider): RedirectResponse
    {
        $this->providers->remove($provider, $request->user());

        return back();
    }

    public function test(string $slug): RedirectResponse
    {
        $environment = SsoProvider::fromEnvironment();

        return back()->with('sso_tested', $this->providers->test($environment?->slug === $slug ? $environment : SsoProvider::where('slug', $slug)->firstOrFail()));
    }

    public function only(Request $request): RedirectResponse
    {
        $this->providers->setOnly((bool) $request->validate(['only' => ['required', 'boolean']])['only'], $request->user());

        return back();
    }
}
