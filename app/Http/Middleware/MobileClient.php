<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every /api/v1 request: always answer in JSON, use the language the app asks for, and tag
 * log lines with the app version and platform so errors can be traced to a release.
 */
class MobileClient
{
    public function handle(Request $request, Closure $next): Response
    {
        // Validation errors and redirects then come back as JSON even if the app forgets the header.
        $request->headers->set('Accept', 'application/json');

        $supported = config('app.supported_locales');

        if ($request->hasHeader('Accept-Language')) {
            app()->setLocale($request->getPreferredLanguage($supported) ?? config('app.locale'));
        }

        Log::shareContext(array_filter([
            'app_version' => $this->header($request, 'X-App-Version'),
            'app_platform' => $this->header($request, 'X-App-Platform'),
        ]));

        return $next($request);
    }

    /**
     * A short, printable header value, or null.
     */
    protected function header(Request $request, string $name): ?string
    {
        $value = $request->header($name);

        return is_string($value) && preg_match('/^[\w.+-]{1,32}$/', $value) ? $value : null;
    }
}
