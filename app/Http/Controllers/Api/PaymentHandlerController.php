<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;

class PaymentHandlerController extends Controller
{
    /**
     * Payment Gateway Callback
     * Handles the callback from BillDesk after payment completion.
     * On success, it marks the order as 'success' AND activates the user's plan.
     */
    public function paymentSuccess(Request $request)
    {
        try {
            $payload = [
                'method'     => $request->method() ?? 'unknown',
                'url'        => $request->fullUrl() ?: $request->url() ?: 'url_not_available',
                'ip'         => $request->ip() ?? 'ip_not_found',
                'headers'    => $request->headers ? $request->headers->all() : [],
                'query'      => $request->query() ?? [],
                'body'       => $request->all() ?? [],
                'raw_body'   => $request->getContent() ?? 'empty',
                'time'       => now()->toDateTimeString(),
            ];

            Log::info('Payment Gateway Callback Received:', $payload);

            $data      = $request->all();
            $orderId   = $data['reference'] ?? null;

            if (!$orderId) {
                Log::warning('Payment Callback: reference (Order ID) missing in callback', ['data' => $data]);
                return response()->json([
                    'success' => false,
                    'message' => 'Reference not found',
                ], 400);
            }

            $order = Order::with('subscriptionPlan')->find($orderId);

            if (!$order) {
                Log::warning('Payment Callback: Order not found', ['reference' => $orderId]);
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found',
                ], 404);
            }

            // Idempotency guard — do not re-process an already completed order
            if ($order->status === 'success') {
                Log::info('Payment Callback: Order already marked as success, skipping re-processing', [
                    'order_id' => $orderId,
                ]);
                return response()->json([
                    'success' => true,
                    'message' => 'Already processed',
                ], 200);
            }

            $invoiceId     = $request->input('invoice_id');
            $invoiceNumber = $request->input('invoice_number');

            // ------------------------------------------------------------------
            // 1. Mark the order as successful
            // ------------------------------------------------------------------
            $order->update([
                'status'             => 'success',      // was incorrectly set to 'completed'
                'crm_invoice_id'     => $invoiceId ?? null,
                'crm_invoice_number' => $invoiceNumber ?? null,
                'gateway_payload'    => $data,
            ]);

            Log::info('Payment Callback: Order updated to success', ['order_id' => $orderId]);

            // ------------------------------------------------------------------
            // 2. Activate the subscription plan on the user
            // ------------------------------------------------------------------
            $this->activateUserPlan($order);

            return response()->json([
                'success' => true,
                'message' => 'Callback processed successfully',
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Payment Callback Error', [
                'error'    => $th->getMessage(),
                'file'     => $th->getFile(),
                'line'     => $th->getLine(),
                'raw_body' => $request->getContent(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Callback error',
            ], 500);
        }
    }

    /**
     * Activate (or extend) the subscription plan for the user associated with the order.
     *
     * Logic:
     *  - Load the SubscriptionPlan from the order.
     *  - Calculate new plan_validity = now() + plan.duration_days.
     *    If the user already has an active plan that has NOT yet expired, we extend
     *    from the current plan_validity instead (grace stacking).
     *  - Update users.subscription_plan_id and users.plan_validity.
     */
    protected function activateUserPlan(Order $order): void
    {
        try {
            $plan = $order->subscriptionPlan;

            if (!$plan) {
                Log::warning('Plan Activation: No subscription plan linked to order', [
                    'order_id'             => $order->id,
                    'subscription_plan_id' => $order->subscription_plan_id,
                ]);
                return;
            }

            $user = User::find($order->user_id);

            if (!$user) {
                Log::warning('Plan Activation: User not found for order', [
                    'order_id' => $order->id,
                    'user_id'  => $order->user_id,
                ]);
                return;
            }

            // Determine start point for validity calculation
            $now          = Carbon::now();
            $currentValidity = $user->plan_validity ? Carbon::parse($user->plan_validity) : null;

            // Stack on top of existing active validity; otherwise start from now
            $startFrom = ($currentValidity && $currentValidity->isFuture())
                ? $currentValidity
                : $now;

            $newValidity = $startFrom->copy()->addDays((int) $plan->duration_days);

            $user->update([
                'subscription_plan_id' => $plan->id,
                'plan_validity'        => $newValidity,
            ]);

            Log::info('Plan Activation: Plan successfully activated for user', [
                'user_id'      => $user->id,
                'user_email'   => $user->email,
                'plan_id'      => $plan->id,
                'plan_title'   => $plan->title,
                'plan_validity'=> $newValidity->toDateTimeString(),
                'order_id'     => $order->id,
            ]);

        } catch (\Throwable $th) {
            // Never let plan activation failure break the payment callback response
            Log::error('Plan Activation: Unexpected error', [
                'order_id' => $order->id,
                'error'    => $th->getMessage(),
                'line'     => $th->getLine(),
            ]);
        }
    }
}
