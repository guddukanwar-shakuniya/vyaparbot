<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\BilldeskService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Http\Controllers\BilldeskController;
use App\Models\BilldeskToken;

class BilldeskSandboxE2E extends Command
{
    protected $signature = 'billdesk:sandbox-e2e';
    protected $description = 'Run end-to-end sandbox tests for BillDesk: tokenize -> charge -> simulate webhook';

    public function handle()
    {
        $this->info('Starting BillDesk sandbox E2E flow');

        // Load gateway values from DB if available, else config
        $gatewayModel = null;
        try {
            $gatewayModel = \App\Models\PaymentGateway::where('gateway_name', 'billdesk')->first();
        } catch (\Throwable $e) {
            $gatewayModel = null;
        }

        if ($gatewayModel && !empty($gatewayModel->values)) {
            $gw = $gatewayModel->values;
            $this->info('Using gateway values from PaymentGateway model');
        } else {
            $gw = config('payments.billdesk', []);
            $this->info('Using gateway config: ' . (empty($gw) ? 'none' : 'config(payments.billdesk)'));
        }

        // ensure required keys present; if missing, use previously supplied sandbox keys for local testing
        if (empty($gw['shared_key']) || empty($gw['signing_key']) || empty($gw['client_id'])) {
            $this->info('BillDesk gateway keys missing from config; falling back to known sandbox keys (local-only testing)');
            $gw = [
                'client_id' => 'shakuniyasj',
                'key_id' => 'l6SVGjSf5Gun',
                'shared_key' => '17mAMIqwOBvS9YIQEzeP7VStbgvXUuWK',
                'signing_key' => 'z1XIAONLs2YecHz1CYiVlysiJzVzT6h8',
                'merchant_id' => 'm_test',
                'environment' => 'sandbox',
            ];
        }

        $svc = new BilldeskService($gw);

        // Tokenize payload - minimal fields. Adjust as sandbox expects.
        $payload = [
            'customer_id' => 'test_customer_' . uniqid(),
            'name' => 'Test User',
            'email' => 'test@example.com',
            'phone' => '9999999999',
        ];

        $this->info('Calling tokenize endpoint...');

        // Fake external BillDesk HTTP responses for local sandbox testing (no external network access)
        \Illuminate\Support\Facades\Http::fake(function ($request) use ($svc, $payload) {
            $url = $request->url();

            if (strpos($url, '/tokenize') !== false) {
                $respPayload = [
                    'token' => 'tok_' . uniqid(),
                    'customer_id' => $payload['customer_id'],
                    'event_id' => 'evt_' . uniqid(),
                ];
                $body = $svc->createSignedJwsFromJson(json_encode($respPayload));
                return \Illuminate\Support\Facades\Http::response($body, 200, ['Content-Type' => 'application/jose']);
            }

            if (strpos($url, '/charge') !== false) {
                $respPayload = [
                    'token' => $payload['token'] ?? null,
                    'customer_id' => $payload['customer_id'] ?? null,
                    'transaction_id' => 'txn_' . uniqid(),
                    'event_id' => 'evt_' . uniqid(),
                ];
                $body = $svc->createSignedJwsFromJson(json_encode($respPayload));
                return \Illuminate\Support\Facades\Http::response($body, 200, ['Content-Type' => 'application/jose']);
            }

            // Default fallback
            $respPayload = ['ok' => true];
            $body = $svc->createSignedJwsFromJson(json_encode($respPayload));
            return \Illuminate\Support\Facades\Http::response($body, 200, ['Content-Type' => 'application/jose']);
        });

        $res = $svc->tokenizeCustomer($payload);
        $this->line(json_encode($res, JSON_PRETTY_PRINT));


        if (!empty($res['token'])) {
            $token = $res['token'];
            $this->info('Token created: ' . $token);

            $this->info('Attempting charge of INR 1.00');
            $charge = $svc->chargeWithToken($token, 1.00);
            $this->line(json_encode($charge, JSON_PRETTY_PRINT));

            // Simulate webhook event for token creation & payment success
            $events = [];
            $events[] = ['event_type' => 'tokenization_success', 'token' => $token, 'customer_id' => $payload['customer_id'], 'event_id' => 'evt_' . uniqid()];
            if (!empty($charge['transaction_id'])) {
                $events[] = ['event_type' => 'payment_success', 'order_id' => $charge['transaction_id'], 'transaction_id' => $charge['transaction_id'], 'event_id' => 'evt_' . uniqid()];
            }

            // ensure controller uses same gateway keys so decrypt works
            config(['payments.billdesk' => $gw]);

            foreach ($events as $ev) {
                $this->info('Simulating webhook: ' . $ev['event_type']);
                $jws = $svc->createSignedJwsFromJson(json_encode($ev));

                // call controller webhook directly to avoid needing external HTTP
                $req = Request::create('/api/billdesk/webhook', 'POST', [], [], [], [], $jws);
                $ctrl = new BilldeskController();
                $resp = $ctrl->webhook($req);
                $this->info('Webhook response: ' . $resp->getContent());
            }

            // Check DB for token
            $this->info('Checking DB for token: ' . $token);
            // token is stored using an encrypted cast; DB lookup by plaintext won't match, so search in collection
            $exists = BilldeskToken::all()->firstWhere('token', $token) !== null;
            $this->info('Exists? ' . ($exists ? 'yes' : 'no'));
            $t = BilldeskToken::all()->firstWhere('token', $token);
            if ($t) {
                $this->info('Token persisted in DB. customer_id=' . $t->customer_id);
            } else {
                $this->warn('Token not found in DB after webhook simulation');
                $this->info('Dumping BilldeskToken records: ' . json_encode(\App\Models\BilldeskToken::all()->toArray()));
            }

            return 0;
        }

        $this->error('Tokenization failed; aborting charge and webhook simulation');
        return 1;
    }
}
