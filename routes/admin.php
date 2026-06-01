<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\SubscriptionPlanController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PartnerController;
use App\Http\Controllers\Admin\FAQController;
use App\Http\Controllers\Admin\StaticPageController;
use App\Http\Controllers\Admin\TestimonialController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\WebhookController;
use App\Http\Controllers\Admin\SettingsControllers;
use App\Http\Controllers\Admin\SocialLoginProviderController;
use App\Http\Controllers\Admin\FlowController as AdminFlowController;
use App\Http\Controllers\Admin\SellerRequestController;
use App\Http\Controllers\Admin\PartnerRequestController;

use App\Http\Controllers\Admin\Auth\LoginController;

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
*/

Route::get('/test', function () {
    return response()->json(['message' => 'Admin routes working']);
});

Route::post('/login', [LoginController::class, 'login']);
Route::post('/logout', [LoginController::class, 'logout']);

Route::middleware('check.api.admin.auth')->group(function () {

    Route::post('/update-profile', [LoginController::class, 'updateProfile']);
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // User Management
    Route::get('/users/export', [UserController::class, 'export']);
    Route::get('/users/autologin/{id}', [UserController::class, 'autoLogin']);
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users/{id}', [UserController::class, 'update']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::delete('/users/{id}', [UserController::class, 'destroy']);

    /* Orders */
    Route::get('/orders', [OrderController::class, 'index']);
    Route::delete('/orders/{id}', [OrderController::class, 'destroy']);
    Route::get('/orders/export', [OrderController::class, 'export']);

    /* settings */
    Route::post('/settings/smtp', [SettingsControllers::class, 'updateSmtpSettings']);

    /* payment gateways */
    Route::post('payment-gateways/stripe/create-webhook', [WebhookController::class, 'createStripeWebhook']);

    // =========================================================================
    // Admin Flow Management (Global Flows)
    // =========================================================================
    Route::prefix('flow')->group(function () {
        Route::get('/',           [AdminFlowController::class, 'index']);
        Route::post('/',          [AdminFlowController::class, 'store']);
        Route::get('/{id}',       [AdminFlowController::class, 'show']);
        Route::put('/{id}',       [AdminFlowController::class, 'update']);
        Route::delete('/{id}',    [AdminFlowController::class, 'destroy']);
        Route::patch('/{id}/toggle-status', [AdminFlowController::class, 'toggleStatus']);
    });
    // =========================================================================

    /* =========================================================
     | SELLER REQUESTS — Admin Management
     ========================================================= */
    Route::prefix('seller-requests')->group(function () {
        Route::get('/',                       [SellerRequestController::class, 'index']);
        Route::get('/{id}',                   [SellerRequestController::class, 'show']);
        Route::patch('/{id}/status',          [SellerRequestController::class, 'updateStatus']);
        Route::delete('/{id}',                [SellerRequestController::class, 'destroy']);
    });
    /* ========================================================= */

    /* =========================================================
     | PARTNER REQUESTS — Admin Management
     ========================================================= */
    Route::prefix('partner-requests')->group(function () {
        Route::get('/',                       [PartnerRequestController::class, 'index']);
        Route::get('/{id}',                   [PartnerRequestController::class, 'show']);
        Route::patch('/{id}/status',          [PartnerRequestController::class, 'updateStatus']);
        Route::delete('/{id}',                [PartnerRequestController::class, 'destroy']);
    });
    /* ========================================================= */

});

/* subscription */
Route::resource('subscription-plans', SubscriptionPlanController::class);

/* partners */
Route::resource('partners', PartnerController::class);

/* faqs */
Route::resource('faqs', FAQController::class);

/* static pages */
Route::resource('static-pages', StaticPageController::class);

/* testimonials */
Route::resource('testimonials', TestimonialController::class);

/* payment gateways */
Route::get('payment-gateways/offline', [PaymentGatewayController::class, 'offlinePay']);
Route::resource('payment-gateways', PaymentGatewayController::class);

/* social login providers */
Route::resource('social-login-providers', SocialLoginProviderController::class);

/* settings */
Route::get('/settings/smtp', [SettingsControllers::class, 'getSmtpSettings']);
