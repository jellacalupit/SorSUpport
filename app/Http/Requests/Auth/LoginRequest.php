<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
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
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Get custom validation messages for the login form.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.required' => 'Student or Staff ID is required.',
            'password.required' => 'Password is required.',
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $loginValue = (string) $this->input('username');

        $credentials = [
            'username' => $loginValue,
            'password' => (string) $this->input('password'),
        ];

        $inactive = false;
        $allowed = function (User $user) use (&$inactive): bool {
            $inactive = $user->deactivated_at || (! $user->is_active && $user->hasVerifiedEmail());

            return ! $inactive && ! ($user->isSdsAdmin() && $user->must_change_password);
        };

        $remember = $this->boolean('remember') && strcasecmp($credentials['password'], $loginValue) !== 0;
        if (! Auth::guard('web')->attemptWhen($credentials, $allowed, $remember)) {

            RateLimiter::hit($this->throttleKey());

            if ($inactive) {
                throw ValidationException::withMessages([
                    'username' => 'This account is inactive. Please contact Student Development Services.',
                ]);
            }

            throw ValidationException::withMessages([
                'password' => 'Incorrect ID or password. Try again.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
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

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'username' => trans('auth.throttle', [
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
        return Str::transliterate(
            Str::lower($this->string('username')).'|'.$this->ip()
        );
    }
}
