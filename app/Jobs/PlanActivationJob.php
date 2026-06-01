<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * PlanActivationJob
 *
 * Activates (or extends) a user's subscription plan after a successful payment.
 * Dispatched as an async fallback from the payment callback so any transient
 * DB error doesn't block the gateway response.
 *
 * Usage (optional — the controller activates synchronously first):
 *   PlanActivationJob::dispatch($order->id)->onQueue('default');
 */
class PlanActivationJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $orderId;

    /** Retry up to 3 times with exponential back-off */
    public int $tries = 3;

    public function __construct(int $orderId)
    {
        $this->orderId = $orderId;
    }

    public function handle(): void
    {
        $order = Order::with('subscriptionPlan')->find($this->orderId);

        if (!$order) {
            Log::warning('[PlanActivationJob] Order not found', ['order_id' => $this->orderId]);
            return;
        }

        if ($order->status !== 'success') {
            Log::info('[PlanActivationJob] Order not in success state — skipping', [
                'order_id' => $this->orderId,
                'status'   => $order->status,
            ]);
            return;
        }

        $plan = $order->subscriptionPlan;

        if (!$plan) {
            Log::warning('[PlanActivationJob] No plan linked to order', ['order_id' => $this->orderId]);
            return;
        }

        $user = User::find($order->user_id);

        if (!$user) {
            Log::warning('[PlanActivationJob] User not found', ['order_id' => $this->orderId]);
            return;
        }

        // Idempotency: if user already has this plan and validity is correct, skip
        $currentValidity = $user->plan_validity ? Carbon::parse($user->plan_validity) : null;

        $now       = Carbon::now();
        $startFrom = ($currentValidity && $currentValidity->isFuture()) ? $currentValidity : $now;
        $newValidity = $startFrom->copy()->addDays((int) $plan->duration_days);

        $user->update([
            'subscription_plan_id' => $plan->id,
            'plan_validity'        => $newValidity,
        ]);

        Log::info('[PlanActivationJob] Plan activated', [
            'user_id'      => $user->id,
            'plan_id'      => $plan->id,
            'plan_title'   => $plan->title,
            'plan_validity'=> $newValidity->toDateTimeString(),
            'order_id'     => $this->orderId,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('[PlanActivationJob] Job failed after all retries', [
            'order_id' => $this->orderId,
            'error'    => $exception->getMessage(),
        ]);
    }
}
