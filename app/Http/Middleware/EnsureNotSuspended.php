<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a suspended user out of the website. App and watch tokens are revoked on suspension
 * and refused by Sanctum (AppServiceProvider), so this only covers the web session.
 */
class EnsureNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('user')->user();

        if ($user?->isSuspended()) {
            Auth::guard('user')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => __('This account has been suspended.')]);
        }

        return $next($request);
    }
}
