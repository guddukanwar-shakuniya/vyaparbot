<?php

namespace App\Http\Controllers\Admin;

use App\Models\PaymentGateway;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

class PaymentGatewayController extends Controller
{
    public function index()
    {
        try {
            $items = PaymentGateway::orderBy('gateway_name')->get();
            return response()->json(['success' => true, 'data' => $items]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to fetch gateways: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Return only the offlinePay gateway configuration
     */
    public function offlinePay()
    {
        try {
            $gateway = PaymentGateway::where('gateway_name', 'offlinePay')->first();
            if (! $gateway) {
                return response()->json(['success' => false, 'message' => 'offlinePay gateway not found'], 404);
            }
            return response()->json(['success' => true, 'data' => $gateway]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to fetch offlinePay gateway: ' . $e->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'gateway_name' => 'required|string|max:255|unique:payment_gateways,gateway_name',
                'values' => 'nullable', // can be array or json string
                'status' => 'sometimes|in:0,1',
            ]);

            // Normalize values to array if JSON string provided
            if (isset($validated['values']) && is_string($validated['values'])) {
                $decoded = json_decode($validated['values'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $validated['values'] = $decoded;
                }
            }

            $gateway = PaymentGateway::create([
                'gateway_name' => $validated['gateway_name'],
                'values' => $validated['values'] ?? [],
                'status' => $validated['status'] ?? 1,
            ]);

            return response()->json(['success' => true, 'data' => $gateway, 'message' => 'Gateway created'], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to create gateway: ' . $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        try {
            $gateway = PaymentGateway::findOrFail($id);
            return response()->json(['success' => true, 'data' => $gateway]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Gateway not found'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to fetch gateway: ' . $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $gateway = PaymentGateway::findOrFail($id);

            $validated = $request->validate([
                'gateway_name' => 'required|string|max:255|unique:payment_gateways,gateway_name,' . $id,
                'values' => 'nullable',
                'status' => 'sometimes|in:0,1',
            ]);

            if (isset($validated['values']) && is_string($validated['values'])) {
                $decoded = json_decode($validated['values'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $validated['values'] = $decoded;
                }
            }

            $gateway->update([
                'gateway_name' => $validated['gateway_name'],
                'values' => $validated['values'] ?? $gateway->values,
                'status' => $validated['status'] ?? $gateway->status,
            ]);

            return response()->json(['success' => true, 'data' => $gateway, 'message' => 'Gateway updated']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Gateway not found'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to update gateway: ' . $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $gateway = PaymentGateway::findOrFail($id);
            $gateway->delete();
            return response()->json(['success' => true, 'message' => 'Gateway deleted']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Gateway not found'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete gateway: ' . $e->getMessage()], 500);
        }
    }
}
