<?php

namespace App\Services\Security;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditLog;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * The second factor after a password: the six digits an authenticator app
 * shows, or one of the recovery codes for the day the phone is lost.
 *
 * The key shared with the app is stored encrypted. Of the recovery codes
 * only the hashes are stored, and each one works once.
 */
final class TwoFactor
{
    private const RECOVERY_CODES = 10;

    public function __construct(
        private readonly Google2FA $totp,
        private readonly AuditLog $audit,
    ) {}

    /** A key for the app. Nothing changes for the person until confirm() sees that the app works. */
    public function start(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => $this->totp->generateSecretKey(32),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used' => null,
        ])->save();
    }

    /**
     * The key shared with the app. Null when there is none, and when a backup
     * came back on a server with another APP_KEY: the recovery codes still
     * work there, and hub:reset-two-factor does the rest.
     */
    public function key(User $user): ?string
    {
        try {
            return $user->two_factor_secret;
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * What the app reads with the camera: a drawing, made here.
     */
    public function qrCode(User $user): string
    {
        $name = parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name');
        $url = $this->totp->getQRCodeUrl($name, $user->email, (string) $this->key($user));
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 2), new SvgImageBackEnd)))->writeString($url);

        return trim(substr($svg, (int) strpos($svg, '<svg')));
    }

    /**
     * Turn it on, once a code of the app proves that it works.
     *
     * @return list<string>|null the recovery codes, to show once; null when the code is wrong
     */
    public function confirm(User $user, string $code): ?array
    {
        if ($user->hasTwoFactor() || ! $this->matches($user, $code)) {
            return null;
        }

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = $this->newRecoveryCodes($user);
        $this->audit->record(AuditAction::TwoFactorEnabled, $user);

        return $codes;
    }

    /**
     * @return list<string> the new codes, to show once: the ones of before stop working
     */
    public function renewRecoveryCodes(User $user): array
    {
        $codes = $this->newRecoveryCodes($user);
        $this->audit->record(AuditAction::RecoveryCodesRenewed, $user);

        return $codes;
    }

    /** By the person, or by an administrator for somebody who lost the phone and the codes. */
    public function disable(User $user, ?User $by = null): void
    {
        $was = $user->hasTwoFactor();

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used' => null,
        ])->save();

        if ($was) {
            $this->audit->record(AuditAction::TwoFactorDisabled, $by ?? $user, subject: $by === null ? null : $user->name, person: $user);
        }
    }

    /** Whether this code opens the door: one of the app, or a recovery code, which is then used up. */
    public function accepts(User $user, string $code): bool
    {
        return $user->hasTwoFactor() && ($this->matches($user, $code) || $this->useRecoveryCode($user, $code));
    }

    private function matches(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        $key = $this->key($user);

        if ($key === null || preg_match('/^\d{6}$/', (string) $code) !== 1) {
            return false;
        }

        // The half minute before and the one after are accepted too: clocks drift.
        $step = $this->totp->verifyKeyNewer($key, $code, $user->two_factor_last_used ?? 0, 1);

        if ($step === false) {
            return false;
        }

        // Two requests with the same code at the same moment: one of them wins.
        $won = User::whereKey($user->id)
            ->where(fn ($query) => $query->whereNull('two_factor_last_used')->orWhere('two_factor_last_used', '<', $step))
            ->update(['two_factor_last_used' => $step]) === 1;
        $user->setAttribute('two_factor_last_used', $step)->syncOriginalAttribute('two_factor_last_used');

        return $won;
    }

    private function useRecoveryCode(User $user, string $code): bool
    {
        $hash = self::hash($code);

        $used = DB::transaction(function () use ($user, $hash) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            $left = $fresh?->two_factor_recovery_codes ?? [];

            if (! in_array($hash, $left, true)) {
                return false;
            }

            $fresh->forceFill(['two_factor_recovery_codes' => array_values(array_diff($left, [$hash]))])->save();

            return true;
        });

        if ($used) {
            $user->refresh();
            $this->audit->record(AuditAction::RecoveryCodeUsed, $user, subject: count($user->two_factor_recovery_codes).' left');
        }

        return $used;
    }

    /**
     * @return list<string>
     */
    private function newRecoveryCodes(User $user): array
    {
        $codes = array_map(fn () => Str::lower(implode('-', [Str::random(5), Str::random(5), Str::random(5)])), range(1, self::RECOVERY_CODES));
        $user->forceFill(['two_factor_recovery_codes' => array_map(self::hash(...), $codes)])->save();

        return $codes;
    }

    private static function hash(string $code): string
    {
        return hash('sha256', Str::lower((string) preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }
}
