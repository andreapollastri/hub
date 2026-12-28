<?php

namespace App\Http\Controllers\Settings;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\SshKey;
use App\Services\Audit\AuditLog;
use App\Services\Ssh\PublicKey;
use App\Services\Ssh\SshAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class SshKeyController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('settings/ssh-keys', [
            'enabled' => SshAccess::enabled(),
            'login' => SshAccess::login(),
            'port' => SshAccess::port(),
            'host_fingerprints' => SshAccess::enabled() ? SshAccess::hostFingerprints() : [],
            'keys' => $request->user()->sshKeys()->latest()->get()->map(fn (SshKey $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'type' => $key->type,
                'fingerprint' => $key->fingerprint,
                'created_at' => $key->created_at->timestamp,
                'last_used_at' => $key->last_used_at?->timestamp,
            ]),
        ]);
    }

    public function store(Request $request, AuditLog $audit): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:60'],
            'key' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $key = PublicKey::parse($data['key']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['key' => $e->getMessage()]);
        }

        $known = SshKey::firstWhere('fingerprint', $key->fingerprint());

        if ($known !== null) {
            throw ValidationException::withMessages(['key' => $known->user_id === $request->user()->id
                ? 'You added this key already, as "'.$known->name.'".'
                : 'This key is in use on another account. A key says who you are: create one for this account.']);
        }

        $added = $request->user()->sshKeys()->create([
            // The end of a .pub line usually says whose computer it is: sara@laptop
            'name' => ($data['name'] ?? '') ?: (Str::limit($key->comment, 57) ?: 'SSH key'),
            'type' => $key->type,
            'public_key' => $key->data,
            'fingerprint' => $key->fingerprint(),
        ]);
        $audit->record(AuditAction::SshKeyAdded, $request->user(), subject: $added->name.' '.$added->fingerprint);

        return to_route('ssh-keys.index');
    }

    public function destroy(Request $request, int $key, AuditLog $audit): RedirectResponse
    {
        $removed = $request->user()->sshKeys()->findOrFail($key);
        $removed->delete();
        $audit->record(AuditAction::SshKeyRemoved, $request->user(), subject: $removed->name.' '.$removed->fingerprint);

        return to_route('ssh-keys.index');
    }
}
