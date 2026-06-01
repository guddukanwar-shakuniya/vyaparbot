<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\PaymentGateway;
use Stripe\StripeClient;
use Stripe\Exception\ApiErrorException;

class WebhookController extends Controller
{
    public function createStripeWebhook()
    {
        $stripeGateway = PaymentGateway::where('gateway_name', 'stripe')->first();
        if (!$stripeGateway || !isset($stripeGateway->values['secret'])) {
            return response()->json(['success' => false, 'message' => 'Stripe gateway not configured'], 422);
        }

        $stripe = new StripeClient($stripeGateway->values['secret']);

        try {
            $webhookEndpoint = $stripe->webhookEndpoints->create([
                'enabled_events' => ['charge.succeeded', 'charge.failed', "charge.dispute.created", 'payment_intent.succeeded', 'payment_method.attached', 'checkout.session.async_payment_failed', 'checkout.session.async_payment_succeeded', 'checkout.session.completed', 'checkout.session.expired'],
                'url' => url('/api/stripe/webhook'),
            ]);

            return response()->json(['success' => true, 'data' => $webhookEndpoint]);
        } 
        catch (ApiErrorException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
