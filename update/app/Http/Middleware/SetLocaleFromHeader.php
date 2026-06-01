<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale from request headers.
 * Reads X-Locale (preferred) or Accept-Language. Does not modify auth or payment logic.
 */
class SetLocaleFromHeader
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $supported = config('app.supported_locales', ['en']);
        $locale = $request->header('X-Locale');

        if (!$locale && $request->header('Accept-Language')) {
            $locale = substr($request->header('Accept-Language'), 0, 2);
        }

        if ($locale && in_array($locale, $supported, true)) {
            App::setLocale($locale);
        }

        return $next($request);
    }
}
