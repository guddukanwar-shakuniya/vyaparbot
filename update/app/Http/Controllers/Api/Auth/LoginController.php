<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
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

        // Sync new user to CRM (non-blocking)
        $this->syncUserToCrm($user);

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

        // Check if user needs to be synced to CRM
        if(!$user->crm_customer_id){
             $this->syncUserToCrmIfNeeded($user);
        };
       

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

    /**
     * Sync user to CRM only if not already synced successfully.
     * This method is called during login to ensure existing users are synced.
     */
    private function syncUserToCrmIfNeeded(User $user): void
    {
        // Check if user already has a successful sync with CRM customer ID
        if ($user->crm_sync_status === 'success' && !empty($user->crm_customer_id)) {
            Log::info('User already synced to CRM, skipping sync.', [
                'user_id' => $user->id,
                'crm_customer_id' => $user->crm_customer_id
            ]);
            return;
        }

        // Check if sync was attempted recently (within last 30 minutes) and failed
        if ($user->crm_sync_status === 'failed' && $user->crm_synced_at) {
            $lastSyncAttempt = Carbon::parse($user->crm_synced_at);
            if ($lastSyncAttempt->diffInMinutes(now()) < 30) {
                Log::info('Recent failed sync attempt, skipping retry.', [
                    'user_id' => $user->id,
                    'last_attempt' => $lastSyncAttempt
                ]);
                return;
            }
        }

        // Perform the sync
        $this->syncUserToCrm($user);
    }

    /**
     * Sync a user to the external CRM.
     * Non-blocking — login never fails if CRM is down.
     */
    private function syncUserToCrm(User $user): void
    {
        try {
            $user = $user->fresh();

            $crmUrl    = config('services.crm.url');
            $crmApiKey = config('services.crm.api_key');
            
            if (empty($crmUrl) || empty($crmApiKey)) {
                Log::warning('CRM sync skipped: CRM_URL or CRM_API_KEY is not configured.', [
                    'user_id' => $user->id,
                ]);
                
                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'crm_sync_status' => 'skipped',
                        'crm_sync_message' => 'CRM configuration missing',
                        'crm_synced_at' => now(),
                    ]);
                return;
            }

            $nameParts = explode(' ', trim($user->name), 2);
            $firstName = $nameParts[0] ?? '';
            $lastName  = $nameParts[1] ?? '';

            $payload = [
                'firstname'       => $firstName,
                'lastname'        => $lastName,
                'email'           => $user->email,
                'phone'           => $user->phone ?? '',
                'company'         => $user->name,
                'address'         => $user->address ?? '',
                'city'            => $user->city ?? '',
                'state'           => $user->state ?? '',
                'zip'             => $user->zip ?? '',
                'country'         => $user->country ?? 'India',
                'platform'        => 'vyaparbot',
                'platform_userId' => (string) $user->id,
            ];

            Log::info('CRM sync attempt started.', [
                'user_id' => $user->id,
                'payload' => $payload,
                'crm_url' => $crmUrl,
            ]);

            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Api-Key'    => $crmApiKey,
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                ])
                ->post($crmUrl, $payload);

            Log::info('CRM sync raw response.', [
                'user_id' => $user->id,
                'status'  => $response->status(),
                'body'    => $response->body(),
            ]);

            if ($response->successful()) {
                $responseData  = $response->json() ?? [];
                
                // Try multiple possible response structures
                $crmCustomerId = $responseData['customer']['id']
                    ?? $responseData['id']
                    ?? $responseData['customer_id']
                    ?? $responseData['data']['id']
                    ?? $responseData['user_id']
                    ?? $responseData['crm_id']
                    ?? null;

                $syncData = [
                    'crm_sync_status'  => 'success',
                    'crm_synced_at'    => now(),
                    'crm_customer_id'  => $crmCustomerId,
                    'crm_sync_message' => null,
                ];

                // Store additional CRM data if available
                if (isset($responseData['crm_data']) || isset($responseData['data'])) {
                    $syncData['crm_data'] = json_encode($responseData['crm_data'] ?? $responseData['data'] ?? []);
                }

                DB::table('users')
                    ->where('id', $user->id)
                    ->update($syncData);

                Log::info('CRM sync successful — DB updated.', [
                    'user_id'         => $user->id,
                    'crm_customer_id' => $crmCustomerId,
                ]);

            } else {
                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'crm_sync_status'  => 'failed',
                        'crm_synced_at'    => now(),
                        'crm_sync_message' => substr($response->body(), 0, 1000),
                    ]);

                Log::error('CRM sync failed: non-2xx response.', [
                    'user_id'  => $user->id,
                    'status'   => $response->status(),
                    'response' => $response->body(),
                ]);
            }

        } catch (\Throwable $e) {
            try {
                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'crm_sync_status'  => 'failed',
                        'crm_synced_at'    => now(),
                        'crm_sync_message' => substr($e->getMessage(), 0, 1000),
                    ]);
            } catch (\Throwable $dbEx) {
                Log::error('CRM sync: could not write failure status to DB.', [
                    'user_id' => $user->id,
                    'error'   => $dbEx->getMessage(),
                ]);
            }

            Log::error('CRM sync threw an exception.', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
        }
    }
}