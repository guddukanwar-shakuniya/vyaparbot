<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PartnerRequest;
use Illuminate\Http\Request;

class PartnerRequestController extends Controller
{
    public function index(Request $request)
    {
        try {
            $query = PartnerRequest::latest();

            if ($request->has('status') && $request->status !== 'all') {
                $query->where('status', $request->status);
            }

            $partners = $query->get();

            return response()->json([
                'success' => true,
                'data' => $partners,
                'total' => PartnerRequest::count(),
                'pending' => PartnerRequest::where('status', 'pending')->count(),
                'approved' => PartnerRequest::where('status', 'approved')->count(),
                'rejected' => PartnerRequest::where('status', 'rejected')->count(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch partner requests'
            ], 500);
        }
    }

    public function show($id)
    {
        try {
            $partner = PartnerRequest::findOrFail($id);
            return response()->json(['success' => true, 'data' => $partner]);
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

            $partner = PartnerRequest::findOrFail($id);
            $partner->update(['status' => $request->status]);

            return response()->json([
                'success' => true,
                'message' => 'Status updated successfully',
                'data' => $partner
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
            $partner = PartnerRequest::findOrFail($id);
            $partner->delete();

            return response()->json([
                'success' => true,
                'message' => 'Partner request deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete'], 500);
        }
    }
}
