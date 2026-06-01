<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\SocialLoginProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Google_Client;
use Exception;
use google\Exception as GoogleException;

class GoogleController extends Controller
{
    public function googleLoginCheck(Request $request)
    {
        try {
            $request->validate(['token' => 'required|string']);

            $provider = SocialLoginProvider::where('provider_name', 'google')->where('status', 1)->first();
            $clientId = env('GOOGLE_CLIENT_ID');

            if ($provider && isset($provider->values['client_id']) && !empty($provider->values['client_id'])) {
                $clientId = $provider->values['client_id'];
            }

            $client = new Google_Client(['client_id' => $clientId]);
            $payload = $client->verifyIdToken($request->token);

            if (!$payload) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid Google token',
                    'data' => null,
                ], 401);
            }

            $apiToken = base64_encode(Str::random(40));
            /* $webhookURL = env('API_HOST') . 'api/inbox/webhook/' . Str::random(32); */
            $webhookURL = 'https://api.vyaparbot.in/api/inbox/webhook/Ctu1DZUNKJZekBl6GoRabjuVRwJS1krz';

            $user = User::updateOrCreate(
                ['email' => $payload['email'], 'type' => 'user'],
                [
                    'password' => bcrypt($apiToken),
                    'name' => $payload['name'] ?? $payload['email'],
                    'google_id' => $payload['sub'] ?? null,
                    'avatar' => $payload['picture'] ?? null,
                ]
            );

            $isNewUser = $user->wasRecentlyCreated;

            $user->webhookurl = $webhookURL;
            $user->login_token = $apiToken;
            $user->save();

            // Sync to CRM only for newly registered users (not on every login)
            if ($isNewUser) {
                $this->syncUserToCrm($user);
            }

            return response()->json([
                'status' => true,
                'message' => 'Login successful.',
                'data' => [
                    'user' => $user,
                    'token' => $apiToken,
                ],
            ], 200);

        } catch (GoogleException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Google API error: ' . $e->getMessage(),
                'data' => null,
            ], 500);

        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unexpected error: ' . $e->getMessage(),
                'data' => null,
            ], 500);
        }
    }

    /**
     * Sync a newly registered user to the external CRM.
     * Non-blocking — Google login never fails if CRM is down.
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
                return;
            }

            $nameParts = explode(' ', trim($user->name), 2);
            $firstName = $nameParts[0] ?? '';
            $lastName  = $nameParts[1] ?? '';

            $payload = [
                'firstname'       => $firstName,
                'lastname'        => $lastName,
                'email'           => $user->email,
                'phone'           => '',
                'company'         => $user->name,
                'address'         => '',
                'city'            => '',
                'state'           => '',
                'zip'             => '',
                'country'         => 'India',
                'platform'        => 'vyaparbot',
                'platform_userId' => (string) $user->id,
            ];

            Log::info('CRM sync attempt started (Google).', [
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

            Log::info('CRM sync raw response (Google).', [
                'user_id' => $user->id,
                'status'  => $response->status(),
                'body'    => $response->body(),
            ]);

            if ($response->successful()) {
                $responseData  = $response->json() ?? [];
                $crmCustomerId = $responseData['customer']['id']
                    ?? $responseData['id']
                    ?? $responseData['customer_id']
                    ?? $responseData['data']['id']
                    ?? null;

                \Illuminate\Support\Facades\DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'crm_sync_status'  => 'success',
                        'crm_synced_at'    => now(),
                        'crm_customer_id'  => $crmCustomerId,
                        'crm_sync_message' => null,
                    ]);

                Log::info('CRM sync successful — DB updated (Google).', [
                    'user_id'         => $user->id,
                    'crm_customer_id' => $crmCustomerId,
                ]);

            } else {
                \Illuminate\Support\Facades\DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'crm_sync_status'  => 'failed',
                        'crm_sync_message' => substr($response->body(), 0, 1000),
                    ]);

                Log::error('CRM sync failed: non-2xx response (Google).', [
                    'user_id'  => $user->id,
                    'status'   => $response->status(),
                    'response' => $response->body(),
                ]);
            }

        } catch (\Throwable $e) {
            try {
                \Illuminate\Support\Facades\DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'crm_sync_status'  => 'failed',
                        'crm_sync_message' => substr($e->getMessage(), 0, 1000),
                    ]);
            } catch (\Throwable $dbEx) {
                Log::error('CRM sync: could not write failure status to DB (Google).', [
                    'user_id' => $user->id,
                    'error'   => $dbEx->getMessage(),
                ]);
            }

            Log::error('CRM sync threw an exception (Google).', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
        }
    }
}