<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use App\Models\User;

class ProfileController extends Controller
{
    private function getUserFromRequest(Request $request): ?User
    {
        $email = $request->header('X-User-Email') ?? $request->input('user_email');

        if (!$email) {
            return null;
        }

        return User::where('email', $email)->with('plan')->first();
    }

    public function show(Request $request)
    {
        $user = $this->getUserFromRequest($request);

        if (!$user) {
            return response()->json(['message' => 'You must login first'], 404);
        }

        return response()->json(['user' => $user]);
    }

    public function update(Request $request)
    {
        $user = $this->getUserFromRequest($request);

        if (!$user) {
            return response()->json(['message' => 'You must login first'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'mobile' => 'nullable|string|max:20',
            'timezone' => 'nullable|string|max:50',
            'password' => 'nullable|string|min:8',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user->name = $request->name;
        $user->mobile = $request->mobile ?? $user->mobile;
        $user->timezone = $request->timezone ?? $user->timezone;

        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        $user->save();

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => $user
        ]);
    }
}
