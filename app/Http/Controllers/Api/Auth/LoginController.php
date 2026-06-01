<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SyncUserToCrmJob;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $webhookURL = 'https://api.vyaparbot.in/api/inbox/webhook/Ctu1DZUNKJZekBl6GoRabjuVRwJS1krz';
        /* $webhookURL = env('API_HOST') . 'api/inbox/webhook/' . Str::random(32); */

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'webhookurl' => $webhookURL
        ]);

        // Dispatch CRM sync job (non-blocking; runs inline when QUEUE_CONNECTION=sync)
        try {
            SyncUserToCrmJob::dispatch($user);
        } catch (\Throwable $e) {
            Log::error('[AUTH] CRM sync job dispatch failed on registration.', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
        }

        // Send Verification Email
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        try {
            Log::info('Attempting to send verification email to: ' . $user->email);
            Mail::raw("Welcome to VyaparBot! Please verify your email by clicking the link below:\n\n$verificationUrl", function ($message) use ($user) {
                $message->to($user->email)
                    ->subject('Verify your email address');
            });
            Log::info('Verification email sent successfully.');
        } catch (\Exception $e) {
            Log::error('Failed to send verification email: ' . $e->getMessage());
            Log::error($e->getTraceAsString());
        }

        return response()->json([
            'message' => 'Registration successful. Please check your email to verify your account.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ]
        ], 201);
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::where('email', $request->email)->where('type', 'user')->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        if (!$user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is not verified. Please check your inbox.'], 403);
        }

        // Dispatch CRM sync job — the job itself decides whether a sync is needed
        try {
            SyncUserToCrmJob::dispatch($user);
        } catch (\Throwable $e) {
            Log::error('[AUTH] CRM sync job dispatch failed on login.', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
        }
       

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'data' => [
                'user' => $user,
                'token' => $token
            ]
        ]);
    }

    public function verifyEmail(Request $request, $id, $hash)
    {
        $user = User::findOrFail($id);

        if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
             return redirect(rtrim(env('API_HOST'), '/').'/login?verified=error&message=Invalid Hash');
        }

        if (!$request->hasValidSignature()) {
             return redirect(rtrim(env('API_HOST'), '/').'/login?verified=error&message=Link Expired');
        }

        if (!$user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect(rtrim(env('API_HOST'), '/').'/login?verified=success');
    }

    public function forgotPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::where('email', $request->email)->where('type', 'user')->first();

        if (!$user) {
             return response()->json(['message' => 'We can\'t find a user with that email address.'], 404);
        }

        $resetUrl = URL::temporarySignedRoute(
            'password.reset',
            Carbon::now()->addMinutes(60),
            ['id' => $user->id]
        );

        try {
             Log::info('Sending password reset link to: ' . $user->email);
             Mail::raw("You are receiving this email because we received a password reset request for your account.\n\nClick the link below to reset your password:\n\n$resetUrl\n\nIf you did not request a password reset, no further action is required.", function ($message) use ($user) {
                $message->to($user->email)
                    ->subject('Reset Password Notification');
            });
             Log::info('Password reset link sent.');
        } catch (\Exception $e) {
             Log::error('Failed to send password reset email: ' . $e->getMessage());
             return response()->json(['message' => 'Failed to send password reset link.'], 500);
        }

        return response()->json(['message' => 'We have e-mailed your password reset link!']);
    }

    public function resetPassword(Request $request, $id)
    {
         if (!$request->hasValidSignature()) {
             return redirect(rtrim(env('API_HOST'), '/').'/reset-password?error=Link Expired');
        }

        return redirect(rtrim(env('API_HOST'), '/').'/reset-password?id='.$id.'&signature='.$request->signature.'&expires='.$request->expires);
    }

    public function updatePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required',
            'password' => 'required|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::findOrFail($request->id);
        $user->password = Hash::make($request->password);
        $user->save();

        return response()->json(['message' => 'Password has been reset!']);
    }
}