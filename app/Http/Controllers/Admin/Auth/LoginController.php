<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\Validator;

use App\Models\User;

use Illuminate\Support\Facades\Hash;



class LoginController extends Controller

{

    public function login(Request $request)

    {

        $validator = Validator::make($request->all(), [

            'email' => 'required|email',

            'password' => 'required',

        ]);



        if ($validator->fails()) {

            return response()->json(['errors' => $validator->errors()], 422);

        }



        $user = User::where('email', $request->email)->where('type', 'admin')->first();



        if (!$user || !Hash::check($request->password, $user->password)) {

            return response()->json(['message' => 'Invalid credentials'], 401);

        }



        $token = $user->createToken('admin_auth_token')->plainTextToken;



        return response()->json([

            'message' => 'Login successful',

            'data' => [

                'user' => $user,

                'token' => $token

            ]

        ]);

    }



    public function logout(Request $request)



    {



        $request->user()->currentAccessToken()->delete();



        return response()->json(['message' => 'Logged out successfully']);



    }



    public function updateProfile(Request $request)

    {

        $validator = Validator::make($request->all(), [

            'email' => 'required|email|unique:users,email,' . $request->user()->id,

            'password' => 'nullable|min:6',

        ]);



        if ($validator->fails()) {

            return response()->json(['errors' => $validator->errors()], 422);

        }



        $user = $request->user();

        $user->email = $request->email;

        

        if ($request->filled('password')) {

            $user->password = Hash::make($request->password);

        }



        $user->save();



        return response()->json(['message' => 'Profile updated successfully', 'user' => $user]);

    }



}