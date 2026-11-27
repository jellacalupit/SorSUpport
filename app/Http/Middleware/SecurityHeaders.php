<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);
        $scripts = "'self' 'nonce-{$nonce}'";
        if (app()->environment('local') && Vite::isRunningHot()) {
            $scripts .= ' http://localhost:* http://127.0.0.1:* http://[::1]:*';
        }
        // The signed-in dashboards use Alpine's expression evaluator.
        if ($request->user()) {
            $scripts .= " 'unsafe-eval'";
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Content-Security-Policy', "script-src {$scripts}; script-src-attr 'none'; base-uri 'none'; object-src 'none'; frame-ancestors 'self'; form-action 'self'");
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
