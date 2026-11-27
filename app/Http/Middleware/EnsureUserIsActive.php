<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        // Only the browser that followed the verification link can upgrade its pending session.
        if ($user->is_active && ! $request->session()->get('awaiting_activation')) {
            return $next($request);
        }

        $allowedRouteNames = [
            'verification.notice',
            'verification.send',
            'verification.verify',
            'logout',
            'logout.get',
        ];

        if (in_array($request->route()?->getName(), $allowedRouteNames, true)) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->withErrors([
                'username' => $user->is_active ? 'Your account is active. Sign in again to continue.'
                    : 'This account is inactive. Please contact Student Development Services.',
            ]);
    }
}
