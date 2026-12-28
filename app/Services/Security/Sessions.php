<?php

namespace App\Services\Security;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The browsers a person is signed in with. Hub keeps its sessions in the
 * database; with another driver there is nothing to list.
 */
final class Sessions
{
    /**
     * @return list<array{id: string, current: bool, ip: string|null, agent: string|null, last_active_at: int}>
     */
    public function of(User $user, Request $request): array
    {
        return $this->table()?->where('user_id', $user->id)->orderByDesc('last_activity')->limit(50)->get()->map(fn (object $row) => [
            // Not the id itself: whoever knows that one has the session
            'id' => hash('sha256', $row->id),
            'current' => $row->id === $request->session()->getId(),
            'ip' => $row->ip_address,
            'agent' => $row->user_agent,
            'last_active_at' => (int) $row->last_activity,
        ])->all() ?? [];
    }

    /**
     * Sign out every browser but this one (or every one, without a request).
     * The "remember me" of all of them ends too, or they would come back.
     */
    public function endOthers(User $user, ?Request $request = null): int
    {
        $ended = (int) $this->table()?->where('user_id', $user->id)
            ->when($request !== null, fn (Builder $query) => $query->where('id', '!=', $request->session()->getId()))
            ->delete();

        $user->forceFill(['remember_token' => Str::random(60)])->save();

        return $ended;
    }

    private function table(): ?Builder
    {
        return config('session.driver') === 'database'
            ? DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'))
            : null;
    }
}
