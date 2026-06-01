<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\PaymentGateway;
use App\Models\User;
use App\Models\Order;
use App\Models\SubscriptionPlan;
use Stripe\Stripe;
use Stripe\Checkout;
use Stripe\Exception\ApiErrorException;

class CheckoutController extends Controller
{
    public function stripCheckout(Request $request){
        // Validate request
        $validated = $request->validate([
            'price_id' => 'required|string',
            'mode' => 'required|in:payment,subscription'
        ]);

        // Get user by email
        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        // Get subscription plan details
        $subscriptionPlan = SubscriptionPlan::where('price_id', $validated['price_id'])->first();
        if (!$subscriptionPlan) {
            return response()->json(['success' => false, 'message' => 'Subscription plan not found'], 404);
        }

        // Get frontend base URL from env
        $frontendUrl = env('API_HOST', 'https://vyaparbot.in');

        // Check for Trial Plan - Bypass Gateway
        if ($validated['price_id'] === 'price_trial_monthly') {
            $order = Order::create([
                'subscription_plan_id' => $subscriptionPlan->id,
                'user_id' => $user->id,
                'price_id' => $validated['price_id'],
                'pay_type' => 'OFFLINE',
                'amount' => 0,
                'status' => 'success',
                'transaction_id' => 'TRIAL_' . uniqid(),
                'remark' => 'Trial Plan Activated',
            ]);

            // Update user privileges
            $user->subscription_plan_id = $subscriptionPlan->id;
            $user->save();

            return response()->json([
                'success' => true,
                'message' => 'Trial plan activated successfully',
                'session_id' => 'TRIAL_SESSION',
                'url' => $frontendUrl . '/dashboard?trial_activated=true',
                'order_id' => $order->id,
                'transaction_id' => $order->transaction_id,
                'created' => date('Y-m-d H:i:s'),
                'plan_title' => $subscriptionPlan->title,
                'amount' => 0,
                'currency' => 'INR',
                'payment_status' => 'paid',
                'mode' => 'subscription',
            ]);
        }

        // Fetch stripe gateway to get secret key
        $stripeGateway = PaymentGateway::where('gateway_name', 'stripe')->first();
        if (!$stripeGateway || !isset($stripeGateway->values['secret'])) {
            return response()->json(['success' => false, 'message' => 'Stripe gateway not configured'], 422);
        }

        // Initialize Stripe client
        Stripe::setApiKey($stripeGateway->values['secret']);
        

        try {
            // Get frontend base URL from env
            $frontendUrl = env('API_HOST', 'https://vyaparbot.in');
            
            // Create Stripe checkout session
            $checkout_session = Checkout\Session::create([
                'payment_method_types' => ['card'],
                'line_items' => [
                    [
                        'price' => trim($validated['price_id']),
                        'quantity' => 1,
                    ],
                ],
                'mode' => $validated['mode'],
                'success_url' => $frontendUrl . '/checkout/stripe-success?session_id={CHECKOUT_SESSION_ID}&plan_title=' . urlencode($subscriptionPlan->title) . '&amount=' . $subscriptionPlan->price . '&currency=INR&created=' . date('M d, Y'),
                'cancel_url' => $frontendUrl . '/checkout/stripe-failed?plan_title=' . urlencode($subscriptionPlan->title) . '&amount=' . $subscriptionPlan->price . '&currency=INR&error=Payment%20cancelled%20by%20user',
            ]);

            // Create order entry with pending status
            $order = Order::create([
                'subscription_plan_id' => $subscriptionPlan->id,
                'user_id' => $user->id,
                'price_id' => $validated['price_id'],
                'pay_type' => 'STRIPE',
                'amount' => $checkout_session->amount_total ? $checkout_session->amount_total / 100 : 0,
                'status' => 'pending',
                'transaction_id' => $checkout_session->id,
                'remark' => null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Checkout session created successfully',
                'session_id' => $checkout_session->id,
                'url' => $checkout_session->url,
                'order_id' => $order->id,
                'transaction_id' => $checkout_session->id,
                'created' => date('Y-m-d H:i:s', $checkout_session->created),
                'plan_title' => $subscriptionPlan->title,
                'amount' => $checkout_session->amount_total ? $checkout_session->amount_total / 100 : 0,
                'currency' => strtoupper($checkout_session->currency ?? 'inr'),
                'payment_status' => $checkout_session->payment_status,
                'mode' => $checkout_session->mode,
            ]);
        } 
        catch (ApiErrorException $e) {
            $order = Order::create([
                'subscription_plan_id' => $subscriptionPlan->id,
                'user_id' => $user->id,
                'price_id' => $validated['price_id'],
                'pay_type' => 'STRIPE',
                'amount' => 0,
                'status' => 'failed',
                'transaction_id' => null,
                'remark' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create checkout session',
                'order_id' => $order->id,
                'error' => 'Stripe API error: ' .$e->getMessage(),
                'plan_title' => $subscriptionPlan->title,
                'price_id' => $validated['price_id'],
            ], 422);
        }
        catch (\Exception $e) {
            // Create failed order entry
            $order =  Order::create([
                'subscription_plan_id' => $subscriptionPlan->id,
                'user_id' => $user->id,
                'price_id' => $validated['price_id'],
                'pay_type' => 'STRIPE',
                'amount' => 0,
                'status' => 'failed',
                'transaction_id' => null,
                'remark' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create checkout session',
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'plan_title' => $subscriptionPlan->title,
                'price_id' => $validated['price_id'],
            ], 500);
        }
    }

    public function billdeskCheckout(Request $request)
    {
        try {
            // Validate request
            $validated = $request->validate([
                'price_id' => 'required|string',
                'mode' => 'required|in:payment,subscription',
                'subscription_plan_id' => 'nullable',
            ]);

            // Get user by email from header
            $userEmail = $request->header('X-User-Email');
            if (!$userEmail) {
                return response()->json(['success' => false, 'message' => 'User email header missing'], 400);
            }
            
            $user = User::where('email', $userEmail)->first();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'User not found'], 404);
            }

            $priceId = $validated['price_id'];
            $planId  = $validated['subscription_plan_id'] ?? null;

            // Multi-strategy plan lookup ------------------------------------------------
            $subscriptionPlan = null;

            // 1. Exact Stripe price_id match
            $subscriptionPlan = SubscriptionPlan::where('price_id', $priceId)->first();

            // 2. Handle "price_{X}" fallback the frontend generates when no Stripe price_id is set
            if (!$subscriptionPlan && str_starts_with($priceId, 'price_')) {
                $extractedId = substr($priceId, 6);
                if (is_numeric($extractedId)) {
                    $subscriptionPlan = SubscriptionPlan::find((int) $extractedId)
                                     ?? SubscriptionPlan::where('product_id', $extractedId)->first();
                }
            }

            // 3. Try subscription_plan_id as DB primary key
            if (!$subscriptionPlan && !empty($planId)) {
                $subscriptionPlan = SubscriptionPlan::find((int) $planId);
            }

            // 4. Try subscription_plan_id as product_id (frontend uses product_id as "id" when set)
            if (!$subscriptionPlan && !empty($planId)) {
                $subscriptionPlan = SubscriptionPlan::where('product_id', (string) $planId)->first();
            }
            // --------------------------------------------------------------------------

            if (!$subscriptionPlan) {
                return response()->json(['success' => false, 'message' => 'Subscription plan not found'], 404);
            }

            // Check for Trial Plan - Bypass Gateway
            if ($validated['price_id'] === 'price_trial_monthly1') {
                $order = Order::create([
                    'subscription_plan_id' => $subscriptionPlan->id,
                    'user_id' => $user->id,
                    'pay_type' => 'OFFLINE',
                    'amount' => 0,
                    'status' => 'success',
                    'transaction_id' => 'TRIAL_' . uniqid(),
                    'remark' => 'Trial Plan Activated via BillDesk endpoint',
                ]);

                // Update user privileges
                $user->subscription_plan_id = $subscriptionPlan->id;
                $user->save();

                // Return response that simulates form_submit or redirect causing frontend to go to success
                // For BillDesk frontend usually expects 'payment_form_url' or creates a form
                // We'll return a structure that indicates immediate success or redirect
                // Since frontend logic for BillDesk often expects to submit a form, we might need a workaround.
                // However, providing a direct success redirect URL as 'payment_form_url' might trick it if it's just window.location.href
                // But usually it posts. 
                // Let's assume the frontend can handle "success: true" with no form if we provide a clear signal
                
                // Constructing a "success" redirect URL for the frontend to navigate to
                $frontendUrl = env('API_HOST', 'https://vyaparbot.in');
                $successUrl = "$frontendUrl/checkout/billdesk-success?transaction_id={$order->transaction_id}&plan_title={$subscriptionPlan->title}&amount=0&currency=INR&status=success&created=" . date('Y-m-d');
                
                return response()->json([
                    'success' => true,
                    'bdorderid' => 'TRIAL_ORDER',
                    'rdata' => 'TRIAL',
                    'merchantid' => 'TRIAL',
                    'payment_form_url' => "$successUrl", 
                    'type' => 'redirect', // Changing type to redirect if frontend supports it
                    'order_id' => $order->id,
                    'message' => 'Trial Activated'
                ]);
            }

            // Fetch billdesk gateway config (optional â€” only used when BillDesk
            // direct SDK is enabled; for CRM redirect the $config is not needed).
            $gateway = PaymentGateway::where('gateway_name', 'billdesk')->first();
            $config  = $gateway ? ($gateway->values ?? []) : [];
            $env     = $config['environment'] ?? 'sandbox';

            // â”€â”€ Validate payment prerequisites â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
            $productLink   = $subscriptionPlan->product_link ?? null;
            $crmCustomerId = $user->crm_customer_id ?? null;

            if (!$productLink) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment link not configured for this plan. Please contact support.',
                ], 422);
            }

            // â”€â”€ Create pending order â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
            $order = Order::create([
                'subscription_plan_id' => $subscriptionPlan->id,
                'user_id'              => $user->id,
                'pay_type'             => 'BILLDESK',
                'amount'               => $subscriptionPlan->price,
                'status'               => 'pending',
                'transaction_id'       => null,
                'remark'               => 'BillDesk checkout for ' . $subscriptionPlan->title,
            ]);

            $order_id = $order->id;

            // â”€â”€ Build CRM payment URL â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
            // Correct format: {product_link}/{crm_customer_id}/vyaparbot/{order_id}
            // The order_id MUST be a path segment (not a query param) so the CRM
            // records it as the platform reference and echoes it back in the callback.
            if ($crmCustomerId) {
                $apiUrl = rtrim($productLink, '/') . '/' . $crmCustomerId . '/vyaparbot/' . $order_id;
            } else {
                // No CRM customer ID yet â€” still embed order_id so callback can find the order
                $apiUrl = rtrim($productLink, '/') . '/vyaparbot/' . $order_id;
            }

            // Store the CRM reference in bd_order_id so verifyCrmPayment and
            // checkBilldeskStatus can use it as the lookup key.
            $order->bd_order_id = 'CRM-' . $order_id;
            $order->save();

            Log::info('BillDesk CRM URL built', [
                'order_id'       => $order_id,
                'crm_customer_id'=> $crmCustomerId,
                'payment_url'    => $apiUrl,
            ]);

            // Prepare payload for external API
           /*  $payload = [
                'merchant_id' => $config[$prefix . 'merchant_id'] ?? '',
                'client_id'   => $config[$prefix . 'client_id'] ?? '',
                'key_id'      => $config[$prefix . 'key_id'] ?? '',
                'shared_key'  => $config[$prefix . 'shared_key'] ?? '',
                'signing_key' => $config[$prefix . 'signing_key'] ?? '',
                'env'         => ($env === 'production') ? 'prod' : 'uat',

                'tramt'       => intval($subscriptionPlan->price),
                'csname'      => $user->name ?? 'Customer',
                'csemail'     => $user->email,
                'csnumber'    => $user->phone ?? '',
                'csaddress'   => $user->address ?? '',
                'prodid'      => $subscriptionPlan->id,
                'user_id'     => $user->id,
                'plan_id'     => $subscriptionPlan->id,
            ];

            // Call External API
           $response = \Illuminate\Support\Facades\Http::post($apiUrl, $payload);
            $res = $response->json();
            \Illuminate\Support\Facades\Log::info('bill desk response:', ['res'=>$response]);
            if (!$response->successful() || ($res['status'] ?? '') !== 'success') {
                $order->status = 'failed';
                $order->remark = $res['message'] ?? 'External API Failed';
                $order->save();
                return response()->json([
                    'success' => false, 
                    'message' => 'BillDesk create order failed', 
                    'error' => $res
                ], 422);
            }

            // Update the local order with billdesk references
            $order->bd_order_id = $res['bdorderid'] ?? null;
            $order->save();
            */
            // Return response in format expected by frontend
            return response()->json([
                'success'          => true,
                'bdorderid'        => null,
                'rdata'            => null,
                'merchantid'       => null,
                'payment_form_url' => $apiUrl,
                'type'             => 'redirect',
                'order_id'         => $order->id,
                'plan_title'       => $subscriptionPlan->title,
                'amount'           => $subscriptionPlan->price,
                'currency'         => 'INR',
            ]);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('BillDesk checkout error: ' . $e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'BillDesk checkout failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Removed handleDirectBilldeskCheckout as it is no longer needed.

    /**
     * Manually verify a CRM/BillDesk payment by querying the CRM status API.
     * Called by the frontend success page when the user clicks "I've Completed Payment".
     * Also polled automatically so localhost dev works without a real callback.
     *
     * Route: POST /api/checkout/orders/{order}/verify-crm-payment  (authenticated)
     * Route: POST /api/checkout/verify-crm-payment/{order}         (public, for success page)
     */
    public function verifyCrmPayment(Request $request, Order $order)
    {
        // Only allow verification for BILLDESK pending orders
        if ($order->pay_type !== 'BILLDESK') {
            return response()->json(['success' => false, 'message' => 'Not a BillDesk order'], 400);
        }

        if ($order->status === 'success') {
            $order->loadMissing('subscriptionPlan');
            return response()->json([
                'success'        => true,
                'status'         => 'success',
                'already_paid'   => true,
                'transaction_id' => $order->transaction_id,
                'plan_title'     => $order->subscriptionPlan?->title,
                'amount'         => $order->amount,
                'currency'       => 'INR',
                'paid_at'        => $order->paid_at,
                'order_id'       => $order->id,
            ]);
        }

        try {
            $gateway   = PaymentGateway::where('gateway_name', 'billdesk')->first();
            $config    = $gateway ? ($gateway->values ?? []) : [];
            $statusUrl = $config['status_url'] ?? 'https://billapi.shakuniya.in/billdeskapi/api/get_status.php';
            $env       = $config['environment'] ?? 'sandbox';
            $envValue  = ($env === 'production') ? 'prod' : 'uat';

            // The CRM URL was built as: {product_link}/{crm_customer_id}/vyaparbot/{order_id}
            // So the CRM stores our order_id as the platform reference.
            // Send all possible identifiers the status API may accept.
            $statusPayload = [
                'orderid'    => (string) $order->id,   // our local order ID = CRM's platform ref
                'order_id'   => (string) $order->id,
                'ref'        => (string) $order->id,
                'reference'  => (string) $order->id,
                'platform'   => 'vyaparbot',
                'env'        => $envValue,
            ];

            // Also include bd_order_id / crm_invoice_id if we already have them
            if ($order->bd_order_id) {
                $statusPayload['bd_orderid'] = $order->bd_order_id;
            }
            if ($order->crm_invoice_id) {
                $statusPayload['invoice_id'] = $order->crm_invoice_id;
            }

            Log::info('CRM Verify Payment â€“ calling status API', [
                'order_id'  => $order->id,
                'status_url'=> $statusUrl,
                'payload'   => $statusPayload,
            ]);

            $response = \Illuminate\Support\Facades\Http::timeout(15)->post($statusUrl, $statusPayload);

            Log::info('CRM Verify Payment â€“ status API response', [
                'order_id'    => $order->id,
                'http_status' => $response->status(),
                'body'        => $response->body(),
            ]);

            if ($response->successful()) {
                $resData    = $response->json() ?? [];
                $resStatus  = strtolower((string) ($resData['status'] ?? $resData['payment_status'] ?? ''));
                $authStatus = $resData['data']['auth_status'] ?? $resData['auth_status'] ?? null;

                $isSuccess = in_array($resStatus, ['success', 'paid', 'completed', '1', 'true'])
                          || $authStatus === '0300'; // BillDesk auth_status 0300 = approved

                if ($isSuccess) {
                    $txData        = $resData['data'] ?? $resData;
                    $transactionId = $txData['transaction_id'] ?? $txData['transactionid']
                                  ?? $txData['txid']           ?? $txData['txn_id'] ?? null;
                    $invoiceId     = $txData['invoice_id']     ?? $txData['inv_id']  ?? null;
                    $invoiceNumber = $txData['invoice_number'] ?? $txData['inv_no']  ?? null;
                    $paidAmount    = $txData['amount']         ?? $order->amount;

                    $this->processSuccessfulCrmPayment(
                        $order, $transactionId, $invoiceId, $invoiceNumber, $paidAmount, $txData
                    );

                    $order->refresh()->loadMissing('subscriptionPlan');

                    return response()->json([
                        'success'        => true,
                        'status'         => 'success',
                        'transaction_id' => $order->transaction_id,
                        'plan_title'     => $order->subscriptionPlan?->title,
                        'amount'         => $order->amount,
                        'currency'       => 'INR',
                        'paid_at'        => $order->paid_at,
                        'order_id'       => $order->id,
                    ]);
                }

                // CRM says still pending/failed
                return response()->json([
                    'success' => true,
                    'status'  => 'pending',
                    'message' => 'Payment not yet confirmed by CRM. Please complete payment in the gateway tab.',
                ]);
            }

            // CRM API unreachable â€” still pending
            return response()->json([
                'success' => true,
                'status'  => 'pending',
                'message' => 'Could not reach CRM status API. Payment may still be processing.',
            ]);

        } catch (\Exception $e) {
            Log::error('verifyCrmPayment error', ['order' => $order->id, 'error' => $e->getMessage()]);
            return response()->json([
                'success' => true,
                'status'  => 'pending',
                'message' => 'Verification check failed. Please try again or contact support.',
            ]);
        }
    }

    /**
     * Central method to process a confirmed CRM/BillDesk payment.
     * Updates the order and activates the subscription plan.
     * Used by both verifyCrmPayment and handleBilldeskCallback.
     */
    private function processSuccessfulCrmPayment(
        Order $order,
        ?string $transactionId,
        ?string $invoiceId,
        ?string $invoiceNumber,
        $paidAmount,
        array $gatewayPayload
    ): void {
        DB::transaction(function () use (
            $order, $transactionId, $invoiceId, $invoiceNumber, $paidAmount, $gatewayPayload
        ) {
            // Idempotency guard
            if ($order->status === 'success') {
                Log::info('processSuccessfulCrmPayment: order already success, skipping', ['order_id' => $order->id]);
                return;
            }

            $order->update([
                'status'             => 'success',
                'transaction_id'     => $transactionId ?? ('CRM-' . $order->id . '-' . time()),
                'crm_invoice_id'     => $invoiceId,
                'crm_invoice_number' => $invoiceNumber,
                'gateway_payload'    => $gatewayPayload,
                'paid_at'            => now(),
                'amount'             => $paidAmount ?: $order->amount,
            ]);

            $order->refresh();
            $user             = $order->user;
            $subscriptionPlan = $order->subscriptionPlan;

            if ($user && $subscriptionPlan) {
                $now             = Carbon::now();
                $currentValidity = $user->plan_validity ? Carbon::parse($user->plan_validity) : null;
                $startFrom       = ($currentValidity && $currentValidity->isFuture()) ? $currentValidity : $now;
                $newValidity     = $startFrom->copy()->addDays((int) ($subscriptionPlan->duration_days ?? 30));

                $user->update([
                    'subscription_plan_id' => $subscriptionPlan->id,
                    'plan_validity'        => $newValidity,
                ]);

                Log::info('CRM payment processed: subscription activated', [
                    'user_id'       => $user->id,
                    'user_email'    => $user->email,
                    'plan_id'       => $subscriptionPlan->id,
                    'plan_title'    => $subscriptionPlan->title,
                    'plan_validity' => $newValidity->toDateTimeString(),
                    'order_id'      => $order->id,
                ]);
            }
        });
    }

    public function orderStatus(Request $request, Order $order)
    {
        // Verify the order belongs to the requesting user
        $userEmail = $request->header('X-User-Email');
        if ($userEmail) {
            $user = \App\Models\User::where('email', $userEmail)->first();
            if ($user && $order->user_id !== $user->id) {
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }
        }

        // Eager-load plan so we can return the title
        $order->loadMissing('subscriptionPlan');

        // If order is pending and is BillDesk, check status from external API
        if ($order->pay_type === 'BILLDESK' && $order->status === 'pending' && $order->bd_order_id) {
             $this->checkBilldeskStatus($order);
        }

        return response()->json([
            'success'          => true,
            'order_id'         => $order->id,
            'status'           => $order->status,
            'bd_order_id'      => $order->bd_order_id,
            'transaction_id'   => $order->transaction_id,
            'bd_transaction_id'=> $order->bd_transaction_id,
            'plan_title'       => $order->subscriptionPlan?->title,
            'amount'           => $order->amount,
            'currency'         => 'INR',
            'paid_at'          => $order->paid_at,
            'gateway_payload'  => $order->gateway_payload,
        ]);
    }

    private function checkBilldeskStatus(Order $order) {
        try {
            $gateway = PaymentGateway::where('gateway_name', 'billdesk')->first();
            if (!$gateway) return;
            
            $config = $gateway->values ?? [];
            $statusUrl = $config['status_url'] ?? 'https://billapi.shakuniya.in/billdeskapi/api/get_status.php';
            $env = $config['environment'] ?? 'sandbox';
            
            $response = \Illuminate\Support\Facades\Http::post($statusUrl, [
                'orderid' => $order->bd_order_id,
                'env' => ($env === 'production') ? 'prod' : 'uat'
            ]);
            
            if ($response->successful()) {
                $data = $response->json();
                if (($data['status'] ?? '') === 'success' && isset($data['data'])) {
                    $txData = $data['data'];
                    $authStatus = $txData['auth_status'] ?? '';
                    
                    if ($authStatus === '0300') {
                        $order->status = 'success';
                        $order->transaction_id = $txData['transactionid'] ?? null;
                        $order->bd_transaction_id = $txData['transactionid'] ?? null;
                        $order->gateway_payload = $txData;
                        $order->save();
                    } elseif ($authStatus === '0002') {
                        // Pending
                    } else {
                        $order->status = 'failed';
                        $order->remark = $txData['transaction_error_desc'] ?? 'Payment Failed';
                        $order->gateway_payload = $txData;
                        $order->save();
                    }
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('BillDesk Status Check Failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Get user and plan details for BillDesk payment form
     */
    public function getBilldeskFormData(Request $request)
    {
        try {
            $userEmail = $request->header('X-User-Email');
            $user = User::where('email', $userEmail)->first();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'You must login first'], 401);
            }

            $planId  = $request->query('plan_id');
            $priceId = $request->query('price_id');

            $plan = null;

            // 1. Try exact Stripe price_id match
            if ($priceId) {
                $plan = SubscriptionPlan::where('price_id', $priceId)->first();
            }

            // 2. Handle "price_{X}" fallback pattern the frontend generates when
            //    no Stripe price_id is set (price_id = `price_${plan.db_id}`)
            if (!$plan && $priceId && str_starts_with($priceId, 'price_')) {
                $extractedId = substr($priceId, 6);
                if (is_numeric($extractedId)) {
                    $plan = SubscriptionPlan::find((int) $extractedId)
                         ?? SubscriptionPlan::where('product_id', $extractedId)->first();
                }
            }

            // 3. Try plan_id as DB primary key
            if (!$plan && $planId) {
                $plan = SubscriptionPlan::find($planId);
            }

            // 4. Try plan_id as product_id (frontend uses product_id as the "id" prop when set)
            if (!$plan && $planId) {
                $plan = SubscriptionPlan::where('product_id', (string) $planId)->first();
            }

            if (!$plan) {
                return response()->json(['success' => false, 'message' => 'Plan not found'], 404);
            }

            $gateway = PaymentGateway::where('gateway_name', 'billdesk')->first();
            $env = $gateway->values['environment'] ?? 'sandbox';

            return response()->json([
                'success' => true,
                'user' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'address' => $user->address ?? '',
                ],
                'plan' => $plan,
                'environment' => $env,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Handle CRM / BillDesk Payment Callback.
     *
     * The CRM is configured with our callback URL and will POST (or GET-redirect)
     * here after payment. The URL we sent to the CRM was:
     *   {product_link}/{crm_customer_id}/vyaparbot/{order_id}
     * So the CRM knows our platform reference is {order_id} and echoes it back.
     *
     * Accepted field names for order reference (CRM may use any of these):
     *   order_id | reference | ref | vyaparbot_ref | platform_ref | id
     *
     * Routes (public â€” no auth middleware):
     *   POST /api/checkout/billdesk-callback
     *   GET  /api/checkout/billdesk-callback
     */
    public function handleBilldeskCallback(Request $request)
    {
        $frontendUrl = env('API_HOST', 'https://vyaparbot.in');

        try {
            // Merge GET query params + POST body
            $data = array_merge($request->query(), $request->all());

            Log::info('CRM/BillDesk Callback Received', [
                'method'  => $request->method(),
                'url'     => $request->fullUrl(),
                'payload' => $data,
            ]);

            // ----------------------------------------------------------------
            // 1. Determine payment status
            // ----------------------------------------------------------------
            $rawStatus  = strtolower((string) ($data['status'] ?? $data['payment_status'] ?? 'unknown'));
            $authStatus = $data['auth_status'] ?? $data['data']['auth_status'] ?? null;
            $isSuccess  = in_array($rawStatus, ['success', 'completed', 'paid', '1', 'true'])
                       || $authStatus === '0300';

            // ----------------------------------------------------------------
            // 2. Extract order reference (our local order_id embedded in the URL)
            //    CRM will echo it back â€” try every possible field name.
            // ----------------------------------------------------------------
            $orderId = $data['order_id']       // preferred
                    ?? $data['reference']
                    ?? $data['ref']
                    ?? $data['vyaparbot_ref']
                    ?? $data['platform_ref']
                    ?? $data['id']
                    ?? null;

            $invoiceId     = $data['invoice_id']     ?? $data['inv_id']   ?? null;
            $invoiceNumber = $data['invoice_number'] ?? $data['inv_no']   ?? null;
            $transactionId = $data['transaction_id'] ?? $data['txid']     ?? $data['txn_id'] ?? null;
            $crmCustomerId = $data['crm_customer_id'] ?? $data['customer_id'] ?? null;
            $productId     = $data['product_id'] ?? null;
            $amount        = $data['amount'] ?? 0;

            // ----------------------------------------------------------------
            // 3. Locate the order
            // ----------------------------------------------------------------
            $order = null;

            if ($orderId && is_numeric($orderId)) {
                $order = Order::with(['subscriptionPlan', 'user'])->find((int) $orderId);
            }

            // Fallback B: find by CRM invoice ID (in case CRM sends its invoice ref)
            if (!$order && $invoiceId) {
                $order = Order::with(['subscriptionPlan', 'user'])
                    ->where('crm_invoice_id', $invoiceId)
                    ->latest()->first();
            }

            // Fallback C: find latest pending BILLDESK order for this CRM customer + plan
            if (!$order && $crmCustomerId) {
                $user = User::where('crm_customer_id', $crmCustomerId)->first();
                if ($user) {
                    $q = Order::with(['subscriptionPlan', 'user'])
                        ->where('user_id', $user->id)
                        ->where('pay_type', 'BILLDESK')
                        ->where('status', 'pending')
                        ->latest();

                    if ($productId) {
                        $q->whereHas('subscriptionPlan', fn($sq) =>
                            $sq->where('product_id', (string) $productId)
                        );
                    }

                    $order = $q->first();
                }
            }

            $planTitle = $order?->subscriptionPlan?->title ?? ($data['plan_title'] ?? 'Subscription');

            // ----------------------------------------------------------------
            // 4. Handle failure
            // ----------------------------------------------------------------
            if (!$isSuccess) {
                if ($order && $order->status === 'pending') {
                    $order->update([
                        'status'          => 'failed',
                        'gateway_payload' => $data,
                        'remark'          => 'Payment failed â€“ callback status: ' . $rawStatus,
                    ]);
                }

                Log::warning('CRM Callback: payment not successful', [
                    'raw_status' => $rawStatus,
                    'order_id'   => $order?->id,
                ]);

                $failParams = http_build_query([
                    'status'     => 'failed',
                    'plan_title' => $planTitle,
                    'amount'     => $order?->amount ?? $amount,
                    'currency'   => 'INR',
                ]);

                return redirect("{$frontendUrl}/checkout/billdesk-failed?{$failParams}");
            }

            // ----------------------------------------------------------------
            // 5. Process successful payment
            // ----------------------------------------------------------------
            if (!$order) {
                // CRM sent success but we can't find the order â€” create it on-the-fly
                $autoUser = $crmCustomerId
                    ? User::where('crm_customer_id', $crmCustomerId)->first()
                    : null;
                $autoPlan = $productId
                    ? SubscriptionPlan::where('product_id', (string) $productId)->first()
                    : null;

                if ($autoUser && $autoPlan) {
                    $order = Order::create([
                        'subscription_plan_id' => $autoPlan->id,
                        'user_id'              => $autoUser->id,
                        'pay_type'             => 'BILLDESK',
                        'amount'               => $amount ?: $autoPlan->price,
                        'status'               => 'pending', // will be updated by processSuccessfulCrmPayment
                        'remark'               => 'Auto-created from CRM callback',
                    ]);
                    $order->load(['subscriptionPlan', 'user']);
                } else {
                    Log::error('CRM Callback: cannot identify order, user, or plan', [
                        'order_id'       => $orderId,
                        'crm_customer_id'=> $crmCustomerId,
                        'product_id'     => $productId,
                    ]);
                    return redirect("{$frontendUrl}/checkout/billdesk-failed?status=error&message=" .
                        urlencode('Payment received but could not be linked to an account. Please contact support.'));
                }
            }

            // Delegate to shared processing method (handles idempotency internally)
            $this->processSuccessfulCrmPayment(
                $order,
                $transactionId,
                $invoiceId,
                $invoiceNumber,
                $amount ?: $order->amount,
                $data
            );

            $order->refresh()->load('subscriptionPlan');

            // ----------------------------------------------------------------
            // 6. Redirect to success page
            // ----------------------------------------------------------------
            $successParams = http_build_query([
                'order_id'       => $order->id,
                'transaction_id' => $order->transaction_id,
                'plan_title'     => $order->subscriptionPlan?->title ?? $planTitle,
                'amount'         => $order->amount,
                'currency'       => 'INR',
                'status'         => 'success',
            ]);

            

        } catch (\Exception $e) {
            Log::error('CRM/BillDesk Callback Exception', [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect("{$frontendUrl}/checkout/billdesk-failed?status=error&message=" .
                urlencode('Payment processing error. Please contact support.'));
        }
    }
}

