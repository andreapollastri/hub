<?php

namespace App\Http\Requests\Auth;

use App\Enums\AuditAction;
use App\Http\Middleware\KnowThePerson;
use App\Models\SsoProvider;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Check the email address and the password, and say whose they are.
     * Nobody is signed in yet: there may be a second factor to ask for.
     *
     * @throws ValidationException
     */
    public function authenticate(): User
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->only('email', 'password');

        if (! Auth::validate($credentials)) {
            RateLimiter::hit($this->throttleKey());
            app(AuditLog::class)->record(AuditAction::SignInFailed, User::firstWhere('email', $this->string('email')->lower()), subject: (string) $this->string('email'));

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        /** @var User $user */
        $user = Auth::getLastAttempted();

        // Only to whoever knows the password: the others learn nothing about the account
        if ($user->isSuspended()) {
            throw ValidationException::withMessages(['email' => KnowThePerson::MESSAGE]);
        }

        if (! $user->isAdmin() && SsoProvider::isTheOnlyWayIn()) {
            throw ValidationException::withMessages(['email' => 'On this Hub passwords are for administrators. Sign in with '.implode(' or ', array_column(SsoProvider::buttons(), 'name')).'.']);
        }

        Auth::getProvider()->rehashPasswordIfRequired($user, $credentials);

        return $user;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));
        app(AuditLog::class)->record(AuditAction::SignInBlocked, User::firstWhere('email', $this->string('email')->lower()), subject: (string) $this->string('email'));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
