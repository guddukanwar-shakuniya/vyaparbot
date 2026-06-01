<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\CRMService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncUserToCrmJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted.
     * Note: when QUEUE_CONNECTION=sync the job runs inline; attempts are
     * effectively always 1.  When using a real queue driver, failed
     * attempts will be retried up to this limit.
     */
    public int $tries = 3;

    /**
     * Seconds before the job is considered failed due to timeout.
     */
    public int $timeout = 30;

    /**
     * Seconds to wait before retrying a failed attempt.
     */
    public int $backoff = 60;

    public function __construct(public User $user)
    {
    }

    /**
     * Execute the job.
     *
     * This method NEVER throws — registration/login must never fail due to
     * a CRM issue.
     */
    public function handle(CRMService $crmService): void
    {
        try {
            // Refresh the user to get the latest persisted state
            $user = $this->user->fresh();

            if (!$user) {
                Log::warning('[CRM_JOB] User no longer exists — aborting.', [
                    'user_id' => $this->user->id,
                ]);
                return;
            }

            if (!$crmService->needsSync($user)) {
                return;
            }

            Log::info('[CRM_JOB] Dispatching CRM sync.', [
                'user_id' => $user->id,
                'attempt' => $this->attempts(),
            ]);

            $result = $crmService->syncUser($user);

            Log::info('[CRM_JOB] CRM sync completed.', [
                'user_id' => $user->id,
                'status'  => $result['status'],
                'crm_id'  => $result['crm_customer_id'] ?? null,
            ]);

        } catch (\Throwable $e) {
            // Swallow all exceptions — the job must never bubble up and
            // break the HTTP response that triggered it.
            Log::error('[CRM_JOB] Unexpected exception in job handler.', [
                'user_id' => $this->user->id ?? null,
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Handle a job that has failed (called by the queue system when all retry
     * attempts are exhausted with an unhandled exception).
     * In practice this is not triggered because handle() catches everything,
     * but it is kept as a safety net.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('[CRM_JOB] All retry attempts exhausted.', [
            'user_id' => $this->user->id ?? null,
            'error'   => $exception->getMessage(),
        ]);
    }
}
