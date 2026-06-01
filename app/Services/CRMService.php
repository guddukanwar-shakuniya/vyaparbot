<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;

class CRMService
{
    private string $url;
    private string $apiKey;

    public function __construct()
    {
        $this->url    = config('services.crm.url', '');
        $this->apiKey = config('services.crm.api_key', '');
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Determine whether a user still needs to be synced.
     * Returns false if already synced successfully, or if a failed attempt
     * happened within the last 30 minutes (rate-limits retries).
     */
    public function needsSync(User $user): bool
    {
        if ($user->crm_sync_status === 'success' && !empty($user->crm_customer_id)) {
            Log::info('[CRM] User already synced — skipping.', [
                'user_id'         => $user->id,
                'crm_customer_id' => $user->crm_customer_id,
            ]);
            return false;
        }

        if ($user->crm_sync_status === 'failed' && !empty($user->crm_synced_at)) {
            $lastAttempt = Carbon::parse($user->crm_synced_at);
            if ($lastAttempt->diffInMinutes(Carbon::now()) < 30) {
                Log::info('[CRM] Recent failed attempt within 30 min — skipping retry.', [
                    'user_id'      => $user->id,
                    'last_attempt' => $lastAttempt->toDateTimeString(),
                ]);
                return false;
            }
        }

        return true;
    }

    /**
     * Sync a single user to the external CRM.
     * Always returns a result array; NEVER throws.
     *
     * @return array{status: string, crm_customer_id: ?string, message: ?string}
     */
    public function syncUser(User $user): array
    {
        // Guard: CRM not configured
        if (empty($this->url) || empty($this->apiKey)) {
            Log::warning('[CRM] Sync skipped: CRM_URL or CRM_API_KEY not configured.', [
                'user_id' => $user->id,
            ]);
            return ['status' => 'skipped', 'crm_customer_id' => null, 'message' => 'CRM not configured'];
        }

        $payload = $this->buildPayload($user);

        Log::info('[CRM] Sync started.', [
            'user_id' => $user->id,
            'email'   => $user->email,
            'url'     => $this->url,
            'payload' => $payload,
        ]);

        try {
            $response = Http::timeout(10)
                ->retry(2, 2000, function (\Throwable $e) {
                    // Retry only on connection / timeout exceptions, not on
                    // application-level errors (e.g. 4xx responses are not exceptions).
                    Log::warning('[CRM] Retrying request after error.', [
                        'error' => $e->getMessage(),
                    ]);
                    return true;
                }, throw: false)
                ->withHeaders([
                    'X-Api-Key'    => $this->apiKey,
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json',
                ])
                ->post($this->url, $payload);

            Log::info('[CRM] Response received.', [
                'user_id'     => $user->id,
                'http_status' => $response->status(),
                'body'        => $response->body(),
            ]);

            if ($response->successful()) {
                return $this->handleSuccessResponse($user, $response->json() ?? []);
            }

            return $this->handleFailedResponse($user, $response->status(), $response->body());

        } catch (\Throwable $e) {
            return $this->handleException($user, $e);
        }
    }

    /**
     * Generate a unique local CRM customer ID when the API does not return one.
     * Format: CRM-USER-0001, CRM-USER-0002, …
     */
    public function generateCrmCustomerId(User $user): string
    {
        return 'CRM-USER-' . str_pad((string) $user->id, 4, '0', STR_PAD_LEFT);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function buildPayload(User $user): array
    {
        $nameParts = explode(' ', trim($user->name), 2);

        return [
            'firstname'       => $nameParts[0] ?? '',
            'lastname'        => $nameParts[1] ?? '',
            'email'           => $user->email,
            'phone'           => $user->mobile ?? '',
            'company'         => $user->name,
            'country'         => 'India',
            'platform'        => 'vyaparbot',
            'platform_userId' => (string) $user->id,
        ];
    }

    /**
     * Extract CRM ID from various possible response shapes.
     */
    private function extractCrmId(array $data): ?string
    {
        $raw = $data['customer']['id']
            ?? $data['id']
            ?? $data['customer_id']
            ?? $data['data']['id']
            ?? $data['user_id']
            ?? $data['crm_id']
            ?? null;

        return $raw !== null ? (string) $raw : null;
    }

    private function handleSuccessResponse(User $user, array $data): array
    {
        $crmCustomerId = $this->extractCrmId($data) ?? $this->generateCrmCustomerId($user);

        $this->persistCrmStatus($user->id, [
            'crm_sync_status'  => 'success',
            'crm_customer_id'  => $crmCustomerId,
            'crm_synced_at'    => now(),
            'crm_sync_message' => null,
        ]);

        Log::info('[CRM] Sync succeeded.', [
            'user_id'         => $user->id,
            'crm_customer_id' => $crmCustomerId,
        ]);

        return ['status' => 'success', 'crm_customer_id' => $crmCustomerId, 'message' => null];
    }

    private function handleFailedResponse(User $user, int $status, string $body): array
    {
        // Detect "Duplicate entry" — user already exists in CRM from a prior sync.
        if (str_contains($body, 'Duplicate entry') || str_contains($body, 'already exists')) {

            // The CRM error format is:
            //   "Error: Duplicate entry '{crmId}-{platform}' for key 'unique_user_platform'"
            // We extract the real CRM customer ID directly from the error message.
            // This means the local DB will store the same ID as production — no mismatch.
            $realCrmId = $this->extractCrmIdFromDuplicateError($body);
            $crmCustomerId = $realCrmId ?? $this->generateCrmCustomerId($user);

            $note = $realCrmId
                ? "CRM duplicate — existing CRM ID {$realCrmId} recovered from error response."
                : "CRM duplicate — CRM ID not parseable; local fallback ID assigned: {$crmCustomerId}.";

            $this->persistCrmStatus($user->id, [
                'crm_sync_status'  => 'success',
                'crm_customer_id'  => $crmCustomerId,
                'crm_synced_at'    => now(),
                'crm_sync_message' => $note,
            ]);

            Log::info('[CRM] Duplicate — user already in CRM.', [
                'user_id'           => $user->id,
                'crm_customer_id'   => $crmCustomerId,
                'id_source'         => $realCrmId ? 'parsed from error' : 'local fallback',
                'crm_response'      => substr($body, 0, 300),
            ]);

            return ['status' => 'success', 'crm_customer_id' => $crmCustomerId, 'message' => null];
        }

        $message = substr($body, 0, 1000);

        $this->persistCrmStatus($user->id, [
            'crm_sync_status'  => 'failed',
            'crm_synced_at'    => now(),
            'crm_sync_message' => "HTTP {$status}: {$message}",
        ]);

        Log::error('[CRM] Sync failed: non-2xx response.', [
            'user_id'     => $user->id,
            'http_status' => $status,
            'response'    => $message,
        ]);

        return ['status' => 'failed', 'crm_customer_id' => null, 'message' => "HTTP {$status}: {$message}"];
    }

    private function handleException(User $user, \Throwable $e): array
    {
        $message = substr($e->getMessage(), 0, 1000);

        try {
            $this->persistCrmStatus($user->id, [
                'crm_sync_status'  => 'failed',
                'crm_synced_at'    => now(),
                'crm_sync_message' => $message,
            ]);
        } catch (\Throwable $dbEx) {
            Log::error('[CRM] Could not persist failure status to DB.', [
                'user_id' => $user->id,
                'db_error' => $dbEx->getMessage(),
            ]);
        }

        Log::error('[CRM] Sync threw an exception.', [
            'user_id' => $user->id,
            'error'   => $message,
            'trace'   => $e->getTraceAsString(),
        ]);

        return ['status' => 'failed', 'crm_customer_id' => null, 'message' => $message];
    }

    /**
     * Write CRM state to DB directly (avoids Eloquent mass-assignment issues on
     * columns that may not yet be in the model's $fillable during a migration
     * transition period).
     */
    private function persistCrmStatus(int $userId, array $updates): void
    {
        DB::table('users')
            ->where('id', $userId)
            ->update($updates);
    }

    /**
     * Extract the real CRM customer ID from a MySQL "Duplicate entry" error.
     *
     * The CRM returns errors in the format:
     *   {"message": "Error: Duplicate entry '{crmId}-{platform}' for key 'unique_user_platform'"}
     *
     * Example: Duplicate entry '44-vyaparbot' → returns "44"
     *
     * This lets both production and local environments store the same CRM ID,
     * avoiding any production/local mismatch.
     */
    private function extractCrmIdFromDuplicateError(string $body): ?string
    {
        // Pattern: Duplicate entry '<digits>-<platform>' for key
        if (preg_match("/Duplicate entry '(\d+)-[^']+'/", $body, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
