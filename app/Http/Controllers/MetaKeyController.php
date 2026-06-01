<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\MetaKey;
use App\Models\User;

class MetaKeyController extends Controller
{
    public function index()
    {
        $metaKeys = MetaKey::with('user')->get();

        return response()->json([
            'status' => true,
            'message' => 'Meta keys fetched successfully.',
            'data' => $metaKeys,
        ], 200);
    }

    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'user_email' => 'required|email|exists:users,email',
                'whatsapp_business_account_id' => 'nullable|string|max:255',
                'business_account_id' => 'nullable|string|max:255',
                'meta_access_token' => 'nullable|string',
                'whatsapp_phone_id' => 'nullable|string|max:255',
                'app_id' => 'nullable|string|max:255',
            ]);

            $user = User::where('email', $validated['user_email'])->first();
            unset($validated['user_email']);
            $validated['user_id'] = $user->id;

            $metaKey = MetaKey::updateOrCreate(
                ['user_id' => $user->id],
                $validated
            );

            return response()->json([
                'status' => true,
                'message' => 'Meta keys saved successfully for user.',
                'data' => $metaKey,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to save Meta keys.',
                'data' => $e->getMessage(),
            ], 500);
        }
    }

    public function show($email)
    {
        // Find the user first by email
        $user = User::where('email', $email)->first();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found with the provided email.',
                'data' => null,
            ], 404);
        }

        // Then get meta key for that user
        $metaKey = MetaKey::with('user.plan')->where('user_id', $user->id)->first();

        if (!$metaKey) {
            return response()->json([
                'status' => false,
                'message' => 'Meta key not found for this user.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Meta key fetched successfully.',
            'data' => $metaKey,
        ], 200);
    }

    public function destroy($email)
    {
        // Find user by email
        $user = User::where('email', $email)->first();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found with the provided email.',
                'data' => null,
            ], 404);
        }

        // Find meta key for this user
        $metaKey = MetaKey::where('user_id', $user->id)->first();

        if (!$metaKey) {
            return response()->json([
                'status' => false,
                'message' => 'Meta key not found for this user.',
                'data' => null,
            ], 404);
        }

        // Delete the meta key
        $metaKey->delete();

        return response()->json([
            'status' => true,
            'message' => 'Meta key deleted successfully.',
            'data' => null,
        ], 200);
    }

}
