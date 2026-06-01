<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SellerRequest;
use Illuminate\Http\Request;

class SellerRequestController extends Controller
{
    public function index(Request $request)
    {
        try {
            $query = SellerRequest::latest();

            if ($request->has('status') && $request->status !== 'all') {
                $query->where('status', $request->status);
            }

            $sellers = $query->get();

            return response()->json([
                'success' => true,
                'data' => $sellers,
                'total' => SellerRequest::count(),
                'pending' => SellerRequest::where('status', 'pending')->count(),
                'approved' => SellerRequest::where('status', 'approved')->count(),
                'rejected' => SellerRequest::where('status', 'rejected')->count(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch seller requests'
            ], 500);
        }
    }

    public function show($id)
    {
        try {
            $seller = SellerRequest::findOrFail($id);
            return response()->json(['success' => true, 'data' => $seller]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
    }

    public function updateStatus(Request $request, $id)
    {
        try {
            $request->validate([
                'status' => 'required|in:pending,approved,rejected'
            ]);

            $seller = SellerRequest::findOrFail($id);
            $seller->update(['status' => $request->status]);

            return response()->json([
                'success' => true,
                'message' => 'Status updated successfully',
                'data' => $seller
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to update status'], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $seller = SellerRequest::findOrFail($id);
            $seller->delete();

            return response()->json([
                'success' => true,
                'message' => 'Seller request deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete'], 500);
        }
    }
}
