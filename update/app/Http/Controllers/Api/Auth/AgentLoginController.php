<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

use App\Models\Agents;

class AgentLoginController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required'
        ]);

        $agent = Agents::where('email', $request->email)->first();

        if (!$agent) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email or password. 1']
            ]);
        }

        if (!Hash::check($request->password, $agent->password)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email or password. 2']
            ]);
        }

        // Create API token
        $apiToken = base64_encode(Str::random(40));

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'agent' => [
                'name' => $agent->name,
                'email' => $agent->email,
                'mobile' => $agent->mobile,
                'is_active' => $agent->is_active,
                'permission' => $agent->permission
            ],
            'token' => $apiToken
        ]);
    }
}
