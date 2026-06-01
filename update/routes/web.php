<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/welcome', function () {
    return view('welcome');
});

// ─────────────────────────────────────────────────────────────────────────────
// ARTISAN UTILITY ROUTES  (protect with a secret key in production!)
// Usage: /artisan/migrate?secret=YOUR_SECRET
//        /artisan/migrate-fresh?secret=YOUR_SECRET
//        /artisan/optimize?secret=YOUR_SECRET
//        /artisan/optimize-clear?secret=YOUR_SECRET
// Set ARTISAN_SECRET in your .env file
// ─────────────────────────────────────────────────────────────────────────────
Route::prefix('artisan')->group(function () {

    /**
     * Guard: abort 403 if the secret does not match.
     */
    $guard = function () {
        $secret = config('app.artisan_secret', env('ARTISAN_SECRET', ''));
        if (empty($secret) || request('secret') !== $secret) {
            abort(403, 'Unauthorized: invalid or missing secret.');
        }
    };

    /* php artisan migrate */
    Route::get('/migrate', function () use ($guard) {
        $guard();
        try {
            Artisan::call('migrate', ['--force' => true]);
            return response()->json([
                'success' => true,
                'command' => 'php artisan migrate --force',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan migrate:fresh --seed  (⚠️ destructive — drops all tables) */
    Route::get('/migrate-fresh', function () use ($guard) {
        $guard();
        try {
            Artisan::call('migrate:fresh', ['--force' => true]);
            return response()->json([
                'success' => true,
                'command' => 'php artisan migrate:fresh --force',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan migrate:rollback */
    Route::get('/migrate-rollback', function () use ($guard) {
        $guard();
        try {
            Artisan::call('migrate:rollback', ['--force' => true]);
            return response()->json([
                'success' => true,
                'command' => 'php artisan migrate:rollback --force',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan optimize */
    Route::get('/optimize', function () use ($guard) {
        $guard();
        try {
            Artisan::call('optimize');
            return response()->json([
                'success' => true,
                'command' => 'php artisan optimize',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan optimize:clear */
    Route::get('/optimize-clear', function () use ($guard) {
        $guard();
        try {
            Artisan::call('optimize:clear');
            return response()->json([
                'success' => true,
                'command' => 'php artisan optimize:clear',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan config:clear */
    Route::get('/config-clear', function () use ($guard) {
        $guard();
        try {
            Artisan::call('config:clear');
            return response()->json([
                'success' => true,
                'command' => 'php artisan config:clear',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan cache:clear */
    Route::get('/cache-clear', function () use ($guard) {
        $guard();
        try {
            Artisan::call('cache:clear');
            return response()->json([
                'success' => true,
                'command' => 'php artisan cache:clear',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* php artisan storage:link */
    Route::get('/storage-link', function () use ($guard) {
        $guard();
        try {
            Artisan::call('storage:link');
            return response()->json([
                'success' => true,
                'command' => 'php artisan storage:link',
                'output'  => Artisan::output(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    });

    /* List all available artisan routes */
    Route::get('/', function () use ($guard) {
        $guard();
        return response()->json([
            'available_routes' => [
                '/artisan/migrate?secret=X'          => 'php artisan migrate --force',
                '/artisan/migrate-fresh?secret=X'    => 'php artisan migrate:fresh --force  ⚠️ destructive',
                '/artisan/migrate-rollback?secret=X' => 'php artisan migrate:rollback --force',
                '/artisan/optimize?secret=X'         => 'php artisan optimize',
                '/artisan/optimize-clear?secret=X'   => 'php artisan optimize:clear',
                '/artisan/config-clear?secret=X'     => 'php artisan config:clear',
                '/artisan/cache-clear?secret=X'      => 'php artisan cache:clear',
                '/artisan/storage-link?secret=X'     => 'php artisan storage:link',
            ],
            'note' => 'Set ARTISAN_SECRET in your .env to enable these routes.',
        ]);
    });
});
// ─────────────────────────────────────────────────────────────────────────────


// ✅ Serve static assets for Next.js (_next, assets, etc.)
Route::get('/frontend/_next/{path}', function ($path) {
    $file = public_path("frontend/_next/{$path}");
    if (File::exists($file)) {
        return Response::file($file);
    }
    abort(404);
})->where('path', '.*');

// ✅ Serve static images, fonts, etc.
Route::get('/frontend/{asset}', function ($asset) {
    $file = public_path("frontend/{$asset}");
    if (File::exists($file)) {
        return Response::file($file);
    }
    abort(404);
})->where('asset', '.*\.(js|css|png|jpg|jpeg|gif|svg|ico|webp|woff2?|ttf|map)$');

// ✅ Fallback: serve Next.js index.html for SPA routing
Route::get('/{any}', function () {
    $indexPath = public_path('frontend/index.html');
    if (File::exists($indexPath)) {
        return File::get($indexPath);
    }
    abort(404, 'Frontend not found');
})->where('any', '^(?!api|artisan).*');
