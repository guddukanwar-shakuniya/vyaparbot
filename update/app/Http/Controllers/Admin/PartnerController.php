<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use Illuminate\Http\Request;

class PartnerController extends Controller
{
    public function index()
    {
        try {
            $partners = Partner::latest()->get();

            // Add full URL to logo if it's a relative path
            $partners = $partners->map(function ($partner) {
                if ($partner->logo && !filter_var($partner->logo, FILTER_VALIDATE_URL)) {
                    $partner->logo = config('app.url') . '/public/storage/' . $partner->logo;
                }
                return $partner;
            });

            return response()->json([
                'success' => true,
                'data' => $partners
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch partners'
            ], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'logo' => 'nullable|image|mimes:jpeg,jpg,png|max:2048'
            ]);

            $logo = null;

            if ($request->hasFile('logo')) {
                $logo = $request->file('logo')->store('partners', 'public');
            }

            $partner = Partner::create([
                'name' => $validated['name'],
                'logo' => $logo,
            ]);

            // Add full URL to logo if it's a relative path
            if ($partner->logo && !filter_var($partner->logo, FILTER_VALIDATE_URL)) {
                $partner->logo = config('app.url') . '/public/storage/' . $partner->logo;
            }

            return response()->json([
                'success' => true,
                'message' => 'Partner added successfully',
                'data' => $partner
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to add partner'
            ], 500);
        }
    }

    public function show(Partner $partner)
    {
        // Add full URL to logo if it's a relative path
        if ($partner->logo && !filter_var($partner->logo, FILTER_VALIDATE_URL)) {
            $partner->logo = config('app.url') . '/public/storage/' . $partner->logo;
        }

        return response()->json([
            'success' => true,
            'data' => $partner
        ]);
    }

    public function update(Request $request, Partner $partner)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'logo' => 'nullable|image|mimes:jpeg,jpg,png|max:2048'
            ]);

            $logo = $partner->logo;

            if ($request->hasFile('logo')) {
                // Delete old logo if exists
                if ($logo && \Storage::exists($logo)) {
                    \Storage::delete($logo);
                }
                $logo = $request->file('logo')->store('partners', 'public');
            }

            $partner->update([
                'name' => $validated['name'],
                'logo' => $logo,
            ]);

            // Add full URL to logo if it's a relative path
            if ($partner->logo && !filter_var($partner->logo, FILTER_VALIDATE_URL)) {
                $partner->logo = config('app.url') . '/public/storage/' . $partner->logo;
            }

            return response()->json([
                'success' => true,
                'message' => 'Partner updated successfully',
                'data' => $partner
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update partner'
            ], 500);
        }
    }

    public function destroy(Partner $partner)
    {
        try {
            // Delete logo from storage if exists
            if ($partner->logo && \Storage::exists($partner->logo)) {
                \Storage::delete($partner->logo);
            }

            $partner->delete();

            return response()->json([
                'success' => true,
                'message' => 'Partner deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete partner'
            ], 500);
        }
    }
}
