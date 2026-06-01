<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\BilldeskToken;
use App\Services\BilldeskService;
use App\Models\BilldeskOrder;
use Illuminate\Support\Facades\Log;

class RecurringChargeJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public $tokenId;
    public $amount;

    public function __construct($tokenId, $amount)
    {
        $this->tokenId = $tokenId;
        $this->amount = $amount;
    }

    public function handle()
    {
        $token = BilldeskToken::find($this->tokenId);
        if (!$token) return;
        if ($token->state !== 'active') return;

        $gw = config('payments.billdesk', []);
        $svc = new BilldeskService($gw);

        $res = $svc->chargeWithToken($token->token, $this->amount);

        if ($res['success']) {
            BilldeskOrder::create([
                'bd_order_id' => null,
                'transaction_id' => $res['transaction_id'] ?? null,
                'status' => 'success',
                'payload' => $res['payload'] ?? [],
            ]);
        } else {
            Log::warning('Recurring charge failed', ['token_id' => $this->tokenId, 'err' => $res]);
            // optionally mark token or enqueue retry
        }
    }
}
