<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\SubscriptionPlan;
use App\Models\PaymentGateway;
use Stripe\Stripe;
use Stripe\Product;
use Stripe\Price;
use Stripe\Coupon;
use Stripe\Exception\ApiErrorException;

class SubscriptionPlanController extends Controller
{
    public function index()
    {
        $plans = SubscriptionPlan::all();
        return response()->json(['success' => true, 'data' => $plans]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'title'        => 'required|string',
            'price'        => 'required|numeric',
            'duration_days'=> 'required|integer',
            'contacts_limit'=> 'required|integer',
            'product_id'   => 'nullable|string|max:100|unique:subscription_plans,product_id',
            'product_link' => 'nullable|string|max:500',
        ]);

        try {
            // Fetch stripe gateway to get secret key
            $stripeGateway = PaymentGateway::where('gateway_name', 'stripe')->first();
            $stripeConfigured = $stripeGateway && isset($stripeGateway->values['secret']);

            $planData = $request->all();
            $stripeProductId = null;
            $stripePriceId   = null;
            $stripeCouponId  = null;
            $discountPercentage = null;

            if ($stripeConfigured) {
                Stripe::setApiKey($stripeGateway->values['secret']);

                // Calculate discount percentage if price_crossed is provided
                if ($request->has('price_crossed') && $request->price_crossed > 0) {
                    $discountPercentage = round((($request->price_crossed - $request->price) / $request->price_crossed) * 100, 2);
                }

                // Create product in Stripe
                $stripeProduct = Product::create([
                    'name' => $request->title,
                    'description' => $request->input('short_description', ''),
                    'metadata' => [
                        'duration_days'       => $request->duration_days,
                        'contacts_limit'      => $request->contacts_limit,
                        'discount_percentage' => $discountPercentage ?? 'N/A',
                    ],
                ]);

                // Create price in Stripe
                $stripePrice = Price::create([
                    'product'     => $stripeProduct->id,
                    'unit_amount' => (int)($request->price * 100),
                    'currency'    => 'inr',
                    'recurring'   => [
                        'interval'       => 'month',
                        'interval_count' => $request->duration_days > 30 ? ceil($request->duration_days / 30) : 1,
                    ],
                ]);

                // Create coupon if discount exists
                if ($discountPercentage && $discountPercentage > 0) {
                    $stripeCoupon   = Coupon::create([
                        'percent_off'        => $discountPercentage,
                        'duration'           => 'repeating',
                        'duration_in_months' => 12,
                    ]);
                    $stripeCouponId = $stripeCoupon->id;
                }

                $stripeProductId = $stripeProduct->id;
                $stripePriceId   = $stripePrice->id;

                // Use admin-provided product_id if given, otherwise fall back to Stripe's
                $planData['product_id'] = $request->input('product_id') ?: $stripeProductId;
                $planData['price_id']   = $stripePriceId;
            }
            // else: save without Stripe IDs; product_id stays as admin-provided (or null)

            // Create subscription plan in database
            $plan = SubscriptionPlan::create($planData);

            return response()->json([
                'success'            => true,
                'data'               => $plan,
                'stripe_product_id'  => $stripeProductId,
                'stripe_price_id'    => $stripePriceId,
                'stripe_coupon_id'   => $stripeCouponId,
                'discount_percentage'=> $discountPercentage,
                'message'            => $stripeConfigured
                    ? 'Plan created successfully with Stripe product, price and coupon'
                    : 'Plan created successfully (Stripe not configured)',
            ], 201);
        } catch (ApiErrorException $e) {
            return response()->json(['success' => false, 'message' => 'Stripe API error: ' . $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to create plan: ' . $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        $plan = SubscriptionPlan::find($id);
        if ($plan) {
            return response()->json(['success' => true, 'data' => $plan]);
        }
        return response()->json(['success' => false, 'message' => 'Plan not found'], 404);
    }

    public function update(Request $request, $id)
    {
        $plan = SubscriptionPlan::find($id);
        if (!$plan) {
            return response()->json(['success' => false, 'message' => 'Plan not found'], 404);
        }

        $validated = $request->validate([
            'title'           => 'sometimes|required|string',
            'price'           => 'sometimes|required|numeric',
            'price_crossed'   => 'sometimes|nullable|numeric',
            'duration_days'   => 'sometimes|required|integer',
            'contacts_limit'  => 'sometimes|required|integer',
            'short_description'=> 'sometimes|nullable|string',
            'is_trial'        => 'sometimes|boolean',
            'most_popular'    => 'sometimes|nullable|integer',
            'product_id'      => 'sometimes|nullable|string|max:100|unique:subscription_plans,product_id,' . $id,
            'product_link'    => 'sometimes|nullable|string|max:500',
        ]);

        $plan->update($validated);

        return response()->json(['success' => true, 'data' => $plan, 'message' => 'Plan updated successfully']);
    }

    public function destroy($id)
    {
        $plan = SubscriptionPlan::find($id);
        if ($plan) {
            $plan->delete();
            return response()->json(['success' => true, 'message' => 'Plan deleted successfully']);
        }
        return response()->json(['success' => false, 'message' => 'Plan not found'], 404);
    }
}
