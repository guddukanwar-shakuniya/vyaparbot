<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialLoginProvider;
use Illuminate\Http\Request;

class SocialLoginProviderController extends Controller
{
    public function index()
    {
        try {
            $items = SocialLoginProvider::orderBy('provider_name')->get();
            return response()->json(['success' => true, 'data' => $items]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to fetch providers: ' . $e->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'provider_name' => 'required|string|max:255|unique:social_login_providers,provider_name',
                'values' => 'nullable',
                'status' => 'sometimes|in:0,1',
            ]);

            if (isset($validated['values']) && is_string($validated['values'])) {
                $decoded = json_decode($validated['values'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $validated['values'] = $decoded;
                }
            }

            $provider = SocialLoginProvider::create([
                'provider_name' => $validated['provider_name'],
                'values' => $validated['values'] ?? [],
                'status' => $validated['status'] ?? 1,
            ]);

            return response()->json(['success' => true, 'data' => $provider, 'message' => 'Provider created'], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to create provider: ' . $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        try {
            $provider = SocialLoginProvider::findOrFail($id);
            return response()->json(['success' => true, 'data' => $provider]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Provider not found'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to fetch provider: ' . $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $provider = SocialLoginProvider::findOrFail($id);

            $validated = $request->validate([
                'provider_name' => 'required|string|max:255|unique:social_login_providers,provider_name,' . $id,
                'values' => 'nullable',
                'status' => 'sometimes|in:0,1',
            ]);

            if (isset($validated['values']) && is_string($validated['values'])) {
                $decoded = json_decode($validated['values'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $validated['values'] = $decoded;
                }
            }

            $provider->update([
                'provider_name' => $validated['provider_name'],
                'values' => $validated['values'] ?? $provider->values,
                'status' => $validated['status'] ?? $provider->status,
            ]);

            return response()->json(['success' => true, 'data' => $provider, 'message' => 'Provider updated']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Provider not found'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to update provider: ' . $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $provider = SocialLoginProvider::findOrFail($id);
            $provider->delete();
            return response()->json(['success' => true, 'message' => 'Provider deleted']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Provider not found'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete provider: ' . $e->getMessage()], 500);
        }
    }
}
