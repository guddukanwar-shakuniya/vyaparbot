<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\Auth\GoogleController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\FlowSessionController;

use App\Http\Controllers\GeminiController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\Api\PhoneBookController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\FlowController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\MetaKeyController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\AgentTaskController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\RequestFormController;

use App\Http\Controllers\Api\Auth\AgentLoginController;
use Illuminate\Support\Facades\Mail;

// Add this at the top of routes/api.php, right after imports
Route::post('/whatsapp/test-direct', function() {
    return response()->json(['message' => 'Direct test works!']);
}); 

// TEMPORARY TEST ROUTE - production se pehle hata dena
Route::get('/test-mail', function () {
    try {
        \Illuminate\Support\Facades\Mail::raw(
            "Test email from VyaparBot!\n\nthis is for testing that your smtp configration is correct or not.",
            function ($message) {
                $message->to('guddu.kanwar@shakuniya.in') // 👈 yahan apni email daal
                        ->subject('[VyaparBot] Test Mail');
            }
        );
        return response()->json(['success' => true, 'message' => 'Mail sent!']);
    } catch (\Exception $e) {
        return response()->json(['success' => false, 'error' => $e->getMessage()]);
    }
});
Route::post('/register', [LoginController::class, 'register']);
Route::post('/login', [LoginController::class, 'login']);
Route::get('/email/verify/{id}/{hash}', [LoginController::class, 'verifyEmail'])->name('verification.verify');
Route::post('/forgot-password', [LoginController::class, 'forgotPassword']);
Route::get('/reset-password/{id}', [LoginController::class, 'resetPassword'])->name('password.reset');
Route::post('/reset-password', [LoginController::class, 'updatePassword']);

/* =========================================================
 | PUBLIC FORM SUBMISSION ROUTES (No auth required)
 | Seller & Partner request forms
 ========================================================= */
Route::post('/become-a-seller', [RequestFormController::class, 'submitSeller']);
Route::post('/become-a-partner', [RequestFormController::class, 'submitPartner']);
/* ========================================================= */

Route::get('/test-email', function (\Illuminate\Http\Request $request) {
    $to = $request->query('email', '_mainaccount@vyaparbot.in');
    $mailer = config('mail.default');
    try {
        \Illuminate\Support\Facades\Log::info("Sending test email to: $to using driver: $mailer");
        Mail::raw("This is a test email from VyaparBot sent at " . now(), function ($message) use ($to) {
            $message->to($to)
                ->subject('Test Email - ' . now());
        });
        \Illuminate\Support\Facades\Log::info("Test email sent successfully to: $to");
        return response()->json([
            'message' => "Test email sent successfully to $to",
            'driver' => $mailer,
            'note' => $mailer === 'log' ? 'Check storage/logs/laravel.log for the email content.' : 'Check your inbox.'
        ]);
    } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::error("Test email failed: " . $e->getMessage());
        return response()->json(['error' => $e->getMessage(), 'driver' => $mailer], 500);
    }
});

Route::middleware('check.api.auth')->group(function () {

    Route::get('/profile', [ProfileController::class, 'show']);
    Route::post('/profile/update', [ProfileController::class, 'update']);
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
    Route::post('/auth-check-google', [GoogleController::class, 'googleLoginCheck']);

    /* ai gemini */
    Route::post('/generate-text', [GeminiController::class, 'generateText']);
    Route::post('/generate-image', [GeminiController::class, 'generateImage']);
    /* ai gemini */


    /* whatsapp api */
    Route::get('/send-text', [WhatsAppController::class, 'sendText']);
    Route::get('/send-media', [WhatsAppController::class, 'sendMedia']);
    Route::get('/send-list', [WhatsAppController::class, 'sendList']);

    Route::post('/whatsapp/templates/save', [WhatsAppController::class, 'store']);
    Route::get('/whatsapp/templates', [WhatsAppController::class, 'listTemplates']);

    Route::post('/whatsapp/template/create', [WhatsAppController::class, 'createTemplate']);
    Route::get('/whatsapp/template/status/{name}', [WhatsAppController::class, 'checkTemplateStatus']);
    Route::post('/whatsapp/template/send', [WhatsAppController::class, 'sendTemplateCampaign']);
    Route::get('/whatsapp/templatesbystatus', [WhatsAppController::class, 'getTemplatesByStatus']);
    Route::get('/whatsapp/template/debug', [WhatsAppController::class, 'debugTemplate']);
    Route::get('/whatsapp/template-languages', [WhatsappController::class, 'getTemplateLanguages']);
    Route::post('/whatsapp/template-replay', [WhatsappController::class, 'replyToPreviousMessage']);
    Route::delete('/whatsapp/template/delete', [WhatsappController::class, 'deleteTemplate']);
    /* whatsapp api */

    Route::get('/phonebook-names', [PhoneBookController::class, 'getPhonebookNames']);
    Route::get('/getUniquePhonebooks', [PhoneBookController::class, 'getUniquePhonebooks']);
    Route::get('/phonebook/get', [PhoneBookController::class, 'getContacts']);
    Route::post('/phonebook/create', [PhoneBookController::class, 'createOrUpdateContact']);
    Route::delete('/phonebook/delete', [PhoneBookController::class, 'delete']);
    Route::delete('/phonebook/delete/{phonebook}', [PhoneBookController::class, 'deleteByPhonebook']);
    Route::post('/phonebook/import', [PhoneBookController::class, 'importCsv']);


    Route::get('/campaigns/dashboard-stats', [CampaignController::class, 'dashboardStats']);


    /* flow automation */
    Route::get('/flows', [FlowController::class, 'index']);
    Route::get('/flows/{id}', [FlowController::class, 'show']);
    Route::post('/flows', [FlowController::class, 'store']);
    Route::put('/flows/{id}', [FlowController::class, 'update']);
    Route::delete('/flows/{id}', [FlowController::class, 'destroy']);
    /* flow automation */

    /* chatbot */
    Route::get('/chatbots', [ChatbotController::class, 'index']);
    Route::post('/chatbots', [ChatbotController::class, 'store']);
    Route::delete('/chatbots/{id}', [ChatbotController::class, 'destroy']);
    Route::patch('/chatbots/{id}/toggle-status', [ChatbotController::class, 'toggleStatus']);
    /* chatbot */


    /* meta keys */
    Route::get('/meta-keys', [MetaKeyController::class, 'index']);
    Route::post('/meta-keys/save', [MetaKeyController::class, 'store']);
    Route::get('/meta-keys/{email}', [MetaKeyController::class, 'show']);
    Route::delete('meta-keys/delete/{email}', [MetaKeyController::class, 'destroy']);
    /* meta keys */

    /* inbox */
    // READ
    Route::get('/inbox/chats', [InboxController::class, 'getChats']);
    Route::get('/inbox/chats/{contact}', [InboxController::class, 'getChatDetails']);

    // DROPDOWN DATA
    Route::get('/inbox/available-agents', [InboxController::class, 'getAvailableAgents']);
    Route::get('/inbox/available-labels', [InboxController::class, 'getAvailableLabels']);

    // WRITE (Sidebar Functionality)
    Route::post('/inbox/chats/{contactid}/assign', [InboxController::class, 'assignAgent']);
    Route::post('/inbox/chats/{contact}/label', [InboxController::class, 'applyLabel']);
    Route::post('/inbox/chats/{contact}/label/remove', [InboxController::class, 'removeLabel']);
    Route::post('/chats/save-note', [InboxController::class, 'saveNote']);
    /* inbox */

    Route::post('/agent/login', [AgentLoginController::class, 'login']);
    Route::get('/agent/{id}/check-availability', [AgentController::class, 'checkAvailability']);
    Route::post('/agent/inbox', [AgentController::class, 'getAgentChats']);
    /* agent */
    Route::prefix('agents')->group(function () {
        Route::get('/', [AgentController::class, 'index']);       // list all
        Route::post('/', [AgentController::class, 'store']);      // create
        Route::get('/{id}', [AgentController::class, 'show']);    // view one
        Route::put('/{id}', [AgentController::class, 'update']);  // update
        Route::delete('/{id}', [AgentController::class, 'destroy']); // delete

        Route::patch('/{id}/toggle-active', [AgentController::class, 'toggleActive']);

        Route::post('/report', [AgentController::class, 'generateReport']);

        Route::get('/dashboard/details', [AgentController::class, 'getAgentTasks']);
    });
    /* agent */

    /* agent tasks */
    Route::prefix('agent-tasks')->group(function () {
        Route::get('/', [AgentTaskController::class, 'index']);
        Route::post('/', [AgentTaskController::class, 'store']);

        Route::get('/agent/{agentId}', [AgentTaskController::class, 'tasksByAgent']);

        Route::put('/{id}', [AgentTaskController::class, 'update']);
        Route::delete('/{id}', [AgentTaskController::class, 'destroy']);

        /* comments */
        Route::post('/{taskId}/comment', [AgentTaskController::class, 'addComment']);
        Route::get('/{taskId}/comments', [AgentTaskController::class, 'comments']);
    });
    /* agent tasks */

    /* checkout */
    Route::post('checkout/stripe-checkout', [CheckoutController::class, 'stripCheckout']);
    Route::post('checkout/billdesk-checkout', [CheckoutController::class, 'billdeskCheckout']);
    Route::get('checkout/billdesk-form-data', [CheckoutController::class, 'getBilldeskFormData']);
    Route::get('checkout/orders/{order}/status', [CheckoutController::class, 'orderStatus']);
    Route::post('checkout/orders/{order}/verify-crm-payment', [CheckoutController::class, 'verifyCrmPayment']);
    /* checkout */


    /* ===== FLOW SESSION MANAGEMENT ===== */
    Route::prefix('flow-sessions')->group(function () {
        Route::get('/', [FlowSessionController::class, 'index']);
        Route::get('/{id}', [FlowSessionController::class, 'show']);
        Route::delete('/{id}', [FlowSessionController::class, 'destroy']);
        Route::delete('/clear/all', [FlowSessionController::class, 'clearAll']);
        Route::post('/{id}/variables', [FlowSessionController::class, 'updateVariables']);
        Route::post('/{id}/reset-to-node', [FlowSessionController::class, 'resetToNode']);
    });

});

/*whatsapp Webhooks — excluded from throttle so Meta's requests are never rate-limited */
Route::withoutMiddleware('throttle:api')->group(function () {
    Route::get('/inbox/webhook/{key}', [WebhookController::class, 'verifyWebhook']);
    Route::post('/inbox/webhook/{key}', [WebhookController::class, 'handleWebhook']);
});
/*whatsapp Webhooks */

/* =========================================================
 | CRM / BillDesk Payment Callbacks — PUBLIC (no auth needed)
 | CRM will POST or GET-redirect here after payment.
 ========================================================= */
Route::post('/checkout/billdesk-callback', [CheckoutController::class, 'handleBilldeskCallback']);
Route::get('/checkout/billdesk-callback',  [CheckoutController::class, 'handleBilldeskCallback']);
Route::post('/checkout/verify-crm-payment/{order}', [CheckoutController::class, 'verifyCrmPayment']);
/* ========================================================= */

/* Stripe Webhook */
Route::post('/stripe/webhook', [WebhookController::class, 'handleStripeWebhook']);
/* Stripe Webhook */

// Test route to verify socket connection
Route::get('/test-socket', function () {
    try {
        $url = env('SOCKET_SERVER_URL', 'https://api.vyaparbot.in:6112') . '/emit-event';
        $response = \Illuminate\Support\Facades\Http::post($url, [
            'channel' => 'test-channel',
            'event' => 'test-event',
            'data' => ['message' => 'Hello from Laravel'],
        ]);
        return response()->json([
            'success' => $response->successful(),
            'status' => $response->status(),
            'body' => $response->json(),
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'error' => $e->getMessage(),
        ], 500);
    }
});
// Billdesk routes
Route::post('/billdesk/webhook', [\App\Http\Controllers\WebhookController::class, 'handleBilldeskWebhook']);
Route::post('/checkout/billdesk', [\App\Http\Controllers\CheckoutController::class, 'billdeskCheckout']);



Route::match(['GET', 'POST'], '/__whoami', function () {
    return response()->json([
        'app' => config('app.name'),
        'env' => app()->environment(),
        'time' => now()->toDateTimeString(),
    ]);
});
