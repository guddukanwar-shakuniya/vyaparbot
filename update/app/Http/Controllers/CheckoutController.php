<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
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

            // Get subscription plan details
            $subscriptionPlan = SubscriptionPlan::where('price_id', $validated['price_id'])->first();
            if (!$subscriptionPlan && !empty($validated['subscription_plan_id'])) {
                if (is_numeric($validated['subscription_plan_id'])) {
                    $subscriptionPlan = SubscriptionPlan::find((int)$validated['subscription_plan_id']);
                } else {
                    $subscriptionPlan = SubscriptionPlan::where('id', $validated['subscription_plan_id'])->first();
                }
            }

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

            // Fetch billdesk gateway
            $gateway = PaymentGateway::where('gateway_name', 'billdesk')->first();
            if (!$gateway) {
                return response()->json(['success' => false, 'message' => 'BillDesk gateway not configured'], 422);
            }

            $config = $gateway->values ?? [];
            $env = $config['environment'] ?? 'sandbox';
            
            // $apiUrl = $config['api_url'] ?? 'https://billapi.shakuniya.in/billdeskapi/api/create_order.php';
            $prefix = ($env === 'production') ? 'production_' : 'sandbox_';

            // Create local pending order
            $order = Order::create([
                'subscription_plan_id' => $subscriptionPlan->id,
                'user_id' => $user->id,
                'pay_type' => 'BILLDESK',
                'amount' => $subscriptionPlan->price,
                'status' => 'pending',
                'transaction_id' => null,
                'remark' => 'BillDesk checkout for ' . $subscriptionPlan->title,
            ]);
           
            $order_id=$order->id;
            $crm_product_url=str_replace("user_id",$user->crm_customer_id,$subscriptionPlan->crm_product_url);
            $apiUrl = $crm_product_url."/$order_id";
            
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
                'success' => true,
                'bdorderid' => $res['bdorderid'] ?? null,
                'rdata' => $res['rdata'] ?? null,
                'merchantid' => $res['merchantid'] ?? null,
                'payment_form_url' => $apiUrl ?? null, // External API returns 'url' which might be redirect or form action
                'type' => 'redirect', // 'redirect' or 'form_submit'
                'order_id' => $order->id,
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

    public function orderStatus(Request $request, Order $order)
    {
        // If order is pending and is BillDesk, check status from external API
        if ($order->pay_type === 'BILLDESK' && $order->status === 'pending' && $order->bd_order_id) {
             $this->checkBilldeskStatus($order);
        }

        return response()->json([
            'success' => true,
            'order_id' => $order->id,
            'status' => $order->status,
            'bd_order_id' => $order->bd_order_id,
            'transaction_id' => $order->transaction_id,
            'bd_transaction_id' => $order->bd_transaction_id,
            'gateway_payload' => $order->gateway_payload,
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

            $planId = $request->query('plan_id');
            $priceId = $request->query('price_id');

            $plan = null;
            if ($priceId) {
                $plan = SubscriptionPlan::where('price_id', $priceId)->first();
            }
            if (!$plan && $planId) {
                $plan = SubscriptionPlan::find($planId);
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
     * Handle BillDesk Callback (POST from BillDesk)
     */
    public function handleBilldeskCallback(Request $request)
    {
        try {
            // 1. Get the response
            $allData = $request->all();
            \Illuminate\Support\Facades\Log::info('BillDesk Callback Received', ['data' => $allData]);

            // NOTE: BilldeskService has been removed. 
            // If the external API handles the callback and redirects here with clear parameters, use them.
            // If BillDesk posts encrypted data directly here, you will need an external service to decrypt it.
            
            $transactionId = $request->input('transaction_id') ?? $request->input('txid') ?? 'UNKNOWN';
            $status = $request->input('status') ?? 'PENDING';
            $amount = $request->input('amount') ?? 0;
            $planTitle = $request->input('plan_title') ?? 'Subscription';

            // Redirect to Frontend
            $frontendUrl = env('API_HOST', 'https://vyaparbot.in'); 
            
            $queryParams = http_build_query([
                'transaction_id' => $transactionId,
                'plan_title' => $planTitle,
                'amount' => $amount,
                'currency' => 'INR',
                'status' => strtolower($status) === 'success' ? 'success' : 'failed',
                'created' => date('Y-m-d'),
            ]);

            if (strtolower($status) === 'success') {
                return redirect("$frontendUrl/checkout/billdesk-success?$queryParams");
            } else {
                return redirect("$frontendUrl/checkout/billdesk-failed?$queryParams");
            }

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('BillDesk Callback Exception', ['error' => $e->getMessage()]);
            return response('Error processing payment', 500);
        }
    }
}

