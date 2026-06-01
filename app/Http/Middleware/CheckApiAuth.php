<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckApiAuth
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    { 
        // Define your expected headers
        $expectedAuthKey = config('app.api_auth_key', 'my-secret-key');
        $expectedHost = config('app.api_host', 'yourdomain.com');
        
        // Get headers from request
        $authKey = $request->header('X-Auth-Key');
        $host = rtrim($request->header('X-Host'), '/');
        $userEmail = $request->header('X-User-Email');
        if ($userEmail) {
            // Merge into request input so downstream code can use $request->input('email') or $request->user_email if accessed as input
            $request->merge(['user_email' => $userEmail]);
        }

        // Check for missing headers
        if (!$authKey || !$host) {
            return response()->json([
                'success' => false,
                'message' => 'Missing required headers.'
            ], 400);
        }
        
        // Check authentication key
        if ($authKey !== $expectedAuthKey) {
            return response()->json([
                'success' => false,
                'message' => '-Invalid API authentication key.-'
            ], 401);
        }

        // Check host
        if ($host !== rtrim($expectedHost, '/')) {
            return response()->json([
                'success' => false,
                'message' => '-Unauthorized host.-'
            ], 403);
        }


        
        // Everything is valid
        return $next($request);
    }
}
