<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Services\BilldeskService;
use App\Models\BilldeskToken;
use App\Models\BilldeskOrder;

class BilldeskController extends Controller
{
    protected function service(): BilldeskService
    {
        $gw = config('payments.billdesk', []);
        return new BilldeskService($gw);
    }

    public function webhook(Request $request)
    {
        $raw = $request->getContent();
        Log::info('Billdesk webhook raw', ['len' => strlen($raw)]);

        if (empty($raw)) {
            return response()->json(['ok' => false, 'error' => 'empty body'], 400);
        }

        $svc = $this->service();
        $resp = $svc->decryptResponse($raw);

        if (!$resp['success']) {
            Log::warning('Billdesk webhook decrypt failed', ['err' => $resp['error']]);
            return response()->json(['ok' => false, 'error' => 'decrypt_failed'], 400);
        }

        $payload = $resp['payload'];

        $eventId = $payload['event_id'] ?? null;
        if ($eventId) {
            $key = "billdesk:events:" . $eventId;
            if (Cache::has($key)) {
                return response()->json(['ok' => true, 'skipped' => true]);
            }
            Cache::put($key, true, 60 * 60 * 24);
        }

        // Basic mapping
        $type = $payload['event_type'] ?? $payload['type'] ?? null;

        if ($type === 'token_created' || $type === 'tokenization_success') {
            $token = $payload['token'] ?? null;
            $custId = $payload['customer_id'] ?? null;
            if ($token && $custId) {
                BilldeskToken::updateOrCreate([
                    'token' => $token,
                ], [
                    'customer_id' => $custId,
                    'state' => 'active',
                    'last_payload' => $payload,
                ]);
            }
        }

        if ($type === 'payment_success' || $type === 'charge_success') {
            $tx = $payload['transaction_id'] ?? null;
            $orderId = $payload['order_id'] ?? null;
            BilldeskOrder::updateOrCreate([
                'bd_order_id' => $orderId,
            ], [
                'bd_order_id' => $orderId,
                'transaction_id' => $tx,
                'payload' => $payload,
                'status' => 'success',
            ]);
        }

        return response()->json(['ok' => true]);
    }

    public function check(Request $request)
    {
        $svc = $this->service();
        $payload = ['ts' => now()->toIsoString(), 'ping' => true];
        $jws = $svc->debugCreateSignedJwsForPayload($payload);
        return response($jws, 200)->header('Content-Type', 'application/jose');
    }
}
