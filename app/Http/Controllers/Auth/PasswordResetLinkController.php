<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Display the password reset email confirmation view.
     */
    public function sent(): View
    {
        return view('auth.password-email-sent');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'username' => ['required', 'string', 'max:255'],
        ], [
            'username.required' => 'Student or Staff ID is required.',
        ]);

        $user = User::where('username', (string) $request->input('username'))->first();

        if ($user?->email) {
            try {
                Password::sendResetLink(['email' => $user->email]);
            } catch (\Throwable $exception) {
                Log::error('Password reset mail delivery failed.', ['user_id' => $user->id]);
            }
        }

        return redirect()->route('password.sent');
    }
}
