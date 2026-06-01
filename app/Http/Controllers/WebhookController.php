<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\PhonebookContact;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Flow;
use App\Services\WhatsAppService;
use App\Services\FlowExecutor;
use App\Models\MetaKey;
use App\Models\PaymentGateway;
use App\Models\Order;

class WebhookController extends Controller
{
    // ✅ Webhook verification
    public function verify(Request $request)
    {
        $mode = $request->get('hub_mode');
        $challenge = $request->get('hub_challenge');
        $email = $request->get('email'); // email provided in request

        $user = User::where('email', $email)->first();

        if (!$user || empty($user->webhookurl)) {
            return response()->json([
                'status' => false,
                'message' => 'User or webhook URL not found.',
            ], 404);
        }

        // Step 3: Extract unique key from webhook URL (last segment)
        // Example: http://localhost:8000/api/inbox/webhook/Ctu1DZUNKJZekBl6GoRabjuVRwJS1krz
        $webhookParts = explode('/', trim($user->webhookurl, '/'));
        $token = end($webhookParts); // Extract token part from URL

        // Step 1: Validate presence of required fields
        if (!$mode || !$token || !$challenge || !$email) {
            return response()->json([
                'status' => false,
                'message' => 'Missing required verification parameters.',
            ], 400);
        }

        // Step 2: Find user by email
        $user = User::where('email', $email)->first();

        if (!$user || empty($user->webhookurl)) {
            return response()->json([
                'status' => false,
                'message' => 'User or webhook URL not found.',
            ], 404);
        }

        // Step 3: Extract unique key from webhook URL (last segment)
        // Example: http://localhost:8000/api/inbox/webhook/Ctu1DZUNKJZekBl6GoRabjuVRwJS1krz
        $webhookParts = explode('/', trim($user->webhookurl, '/'));
        $userVerifyToken = end($webhookParts); // Extract token part from URL

        // Step 4: Validate Meta’s verify token
        if ($mode === 'subscribe' && $token === $userVerifyToken) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        // Step 5: Invalid verification
        return response()->json([
            'status' => false,
            'message' => 'Invalid verify token.',
        ], 403);
    }

    public function verifyWebhook(Request $request, $key)
    {
        // 1. Extract the required parameters from the request query string
        $mode      = $request->query('hub_mode');
        $challenge = $request->query('hub_challenge');
        $token     = $request->query('hub_verify_token');

        Log::info('[WEBHOOK] verifyWebhook called', [
            'key_in_url'     => $key,
            'hub_mode'       => $mode,
            'hub_verify_token' => $token,
            'hub_challenge'  => $challenge,
            'all_query'      => $request->query(),
            'ip'             => $request->ip(),
        ]);

        // 2. Validate the mode and the token
        if ($mode === 'subscribe' && $token === $key) {

            Log::info('[WEBHOOK] WhatsApp Webhook VERIFIED successfully.', [
                'key' => $key,
            ]);

            // 3. SUCCESS: Return the challenge string with a 200 status.
            // Meta requires the response body to be the plain text challenge.
            return response($challenge, 200)->header('Content-Type', 'text/plain');

        } else {
            // 4. FAILURE: log what was received vs what was expected
            Log::warning('[WEBHOOK] WhatsApp Webhook verification failed.', [
                'mode'           => $mode,
                'received_token' => $token,
                'expected_token' => $key,
                'reason'         => $mode !== 'subscribe' ? 'mode is not "subscribe"' : 'token mismatch',
            ]);

            return response('Invalid verify token or mode', 403);
        }
    }

    // ✅ Webhook event receiver for each user
    public function receive(Request $request)
    {
        Log::info('Incoming WhatsApp Webhook', $request->all());

        try {
            // ✅ 1. Webhook verification (Meta challenge check)
            if ($request->has('hub_mode') && $request->has('hub_challenge')) {
                if ($request->hub_verify_token === env('WHATSAPP_VERIFY_TOKEN')) {
                    return response($request->hub_challenge, 200);
                }
                return response('Verification token mismatch', 403);
            }

            // ✅ 2. Identify user (if multi-account setup)
            $email = $request->input('email');
            $user = $email
                ? User::where('email', $email)->first()
                : auth()->user();

            if (!$user) {
                Log::warning('Webhook: Invalid user email', ['email' => $email]);
                return response()->json(['status' => false, 'message' => 'Invalid user'], 404);
            }

            $data = $request->all();

            // ✅ 3. Meta webhook format validation
            $entry = $data['entry'][0]['changes'][0]['value'] ?? null;
            if (empty($entry['messages'])) {
                return response()->json(['status' => true, 'message' => 'No new messages'], 200);
            }

            $messages = $entry['messages'];
            $contacts = $entry['contacts'] ?? [];

            // ✅ 4. Initialize WhatsAppService with user's credentials
            $waService = app(WhatsAppService::class)->loadCredentialsFromEmail($email);

            foreach ($messages as $msg) {
                $from = $msg['from'];
                $body = strtolower(trim($msg['text']['body'] ?? ($msg['button']['text'] ?? '[non-text message]')));
                $timestamp = now();

                // ✅ 5. Find or create contact
                $phonebook = PhonebookContact::where('mobile', $from)
                    ->where('user_id', $user->id)
                    ->first();

                $contact = Contact::firstOrCreate(
                    ['wa_id' => $from, 'user_id' => $user->id],
                    [
                        'name' => $phonebook->name ?? ($contacts[0]['profile']['name'] ?? null),
                        'phone_number' => $from,
                        'phonebook_contact_id' => $phonebook->id ?? null,
                    ]
                );

                // ✅ 6. Log incoming message
                Message::create([
                    'contact_id' => $contact->id,
                    'user_id' => $user->id,
                    'body' => $body,
                    'direction' => 'incoming',
                    'status' => 'delivered',
                    'timestamp' => $timestamp,
                ]);

                // Notify socket server about incoming message
                $socketPayload = [
                    'chat_id' => $contact->id,
                    'message' => [
                        'text' => $body,
                        'sender' => 'user', // Incoming message is from user
                        'time' => now()->format('h:i A'),
                    ]
                ];
                
                Log::info('Attempting to notify socket server for incoming message', ['payload' => $socketPayload]);
                $this->notifySocketServer(
                    'chat.' . $contact->id,
                    'new_message',
                    $socketPayload
                );

                // ✅ 7. Fetch the latest active flow
                $flow = Flow::with(['nodes', 'edges'])
                    ->where('user_id', $user->id)
                    ->latest()
                    ->first();

                if (!$flow) {
                    Log::warning("No active flow found for user: {$user->email}");
                    continue;
                }

                // ✅ 8. Find the condition router node
                $conditionNode = collect($flow->nodes)->firstWhere('data->type', 'condition');
                if (!$conditionNode) {
                    Log::warning("No condition node found in flow for user: {$user->email}");
                    continue;
                }

                $nodeData = json_decode($conditionNode->data, true);
                $config = $nodeData['config'] ?? [];

                // ✅ 9. Match incoming text with flow conditions
                $matchedEdge = null;
                foreach ($flow->edges as $edge) {
                    foreach ($config['conditions'] ?? [] as $condition) {
                        if (
                            $condition['type'] === 'text_exact' &&
                            strtolower($condition['value']) === $body &&
                            $edge->source_handle === "big_{$condition['id']}"
                        ) {
                            $matchedEdge = $edge;
                            break 2;
                        }
                    }
                }

                // ✅ 10. Default path
                if (!$matchedEdge) {
                    $matchedEdge = collect($flow->edges)->firstWhere('source_handle', 'big');
                }

                if (!$matchedEdge) {
                    Log::warning("No matching edge found for message: {$body}");
                    continue;
                }

                // ✅ 11. Target node reply
                $targetNode = collect($flow->nodes)->firstWhere('reactflow_id', $matchedEdge->target);
                $targetConfig = json_decode($targetNode->data, true)['config'] ?? [];
                $replyText = $targetConfig['content'] ?? 'Sorry, I didn’t understand that.';

                // ✅ 12. Send reply through WhatsAppService
                try {
                    $waService->sendText($from, $replyText);
                } catch (\Exception $e) {
                    Log::error('Failed to send reply', ['error' => $e->getMessage()]);
                }

                // ✅ 13. Save outgoing message
                Message::create([
                    'contact_id' => $contact->id,
                    'user_id' => $user->id,
                    'body' => $replyText,
                    'direction' => 'outgoing',
                    'status' => 'sent',
                    'timestamp' => now(),
                ]);

                // Notify socket server about outgoing reply
                $socketPayload = [
                    'chat_id' => $contact->id,
                    'message' => [
                        'text' => $replyText,
                        'sender' => 'agent', // Outgoing reply is from agent/bot
                        'time' => now()->format('h:i A'),
                    ]
                ];

                $this->notifySocketServer(
                    'chat.' . $contact->id,
                    'new_message',
                    $socketPayload
                );
            }

            return response()->json(['status' => true, 'message' => 'Messages processed'], 200);
        } catch (\Throwable $e) {
            Log::error('Webhook error', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return response()->json(['status' => false, 'error' => $e->getMessage()], 500);
        }
    }


    private function mapIncomingMessageData(array $data): ?array
    {
        Log::info('In Map Function-', $data);
        // Check for the required 'entry' structure
        $entry = $data['entry'][0] ?? null;
        if (!$entry) return null;

        $wabaId = $entry['id'] ?? null;
        
        // Check for a 'change' event in messages field
        $changes = $entry['changes'][0] ?? null;
        if (($changes['field'] ?? null) !== 'messages') return null;

        // 🔥 NEW CRITICAL CHECK: Status updates do not have a 'messages' node.
        // If 'statuses' exist and 'messages' don't, it's a status update (sent/delivered/read) 
        // and should be handled separately or ignored by this message processing function.
        if (isset($value['statuses']) && !isset($value['messages'])) {
            Log::info('Ignoring WhatsApp Status Update', ['wabaId' => $wabaId, 'status' => $value['statuses'][0]['status'] ?? 'unknown']);
            Message::where('message_id', $wabaId)
            ->update([
                'message_id' => $wabaId,  // Update to the new permanent message ID (wamid...)
                'status' => 'delivered',      // Or 'delivered', 'read' based on the payload
                'timestamp' => now(),
            ]);
            
            return null; // Ignore status updates in this function
        }

        $value = $changes['value'] ?? [];
        $messages = $value['messages'][0] ?? null;

        if (!$messages || !$wabaId) return null;
        
        $messageType = $messages['type'] ?? null;

        // --- Core Logic: Extract data based on message type ---
        $messageBody = null;

        if ($messageType === 'text') {
            $messageBody = $messages['text']['body'] ?? null;
        } 
        // Handle Interactive (buttons, lists)
        else if ($messageType === 'interactive') {
            $interactive = $messages['interactive'] ?? [];
            $messageBody = $interactive['button_reply']['title'] ?? 
                        $interactive['list_reply']['title'] ?? null;
        }
        // Handle Quick Reply Button
        else if ($messageType === 'button') {
            $messageBody = $messages['button']['text'] ?? null;
        }
        // Handle Media (image, video, document, audio) - Use caption or placeholder
        $mediaDetails = null; // Initialize a new variable to store media data
        if (in_array($messageType, ['image', 'video', 'document', 'audio'])) {
            $mediaData = $messages[$messageType] ?? [];
            
            // Use the caption as the message body for flow processing
            $messageBody = $mediaData['caption'] ?? "[{$messageType} received]";
            
            // Store critical details for fetching the file
            $mediaDetails = [
                'mediaId' => $mediaData['id'] ?? null,
                'mimeType' => $mediaData['mime_type'] ?? null,
                'sha256' => $mediaData['sha256'] ?? null,
            ];
        }
        // Handle Location Messages
        if ($messageType === 'location') {
            // Use a placeholder text
            $messageBody = "[Location received]"; 
        }
        // Handle Contacts Messages
        if ($messageType === 'contacts') {
            // Use a placeholder text
            $messageBody = "[Contact received]"; 
        }
        
        // This check now ONLY catches messages that DID NOT have a body/caption and were NOT set 
        // with a placeholder (e.g., reaction, sticker, status, unknown).
        if (!$messageBody) {
            // Types to explicitly ignore as they are noise/system events
            $ignoreTypes = ['reaction', 'status', 'unsupported', 'read', 'sticker', 'unknown'];
            
            if (!in_array($messageType, $ignoreTypes)) {
                // If you want to log new, unhandled types that still have no body, log here.
                // Log::info("⚠️ Ignoring message of type '{$messageType}' or missing body.");
            }
            return null;
        }

        // Extract common data
        $from = $messages['from'] ?? null;
        $timestamp = $messages['timestamp'] ?? time(); 
        $contacts = $value['contacts'] ?? []; 
        $messageId = $messages['id'] ?? null;

        if (!$from) return null;

        return [
            'messageId' => $messageId,
            'wabaId' => $wabaId,
            'from' => $from,
            'messageBody' => $messageBody,
            'timestamp' => $timestamp,
            'contacts' => $contacts,
            'mediaDetails' => $mediaDetails,
        ];
    }

    public function handleWebhook(Request $request, $key)
    {
        $data = $request->all();
        Log::info('Incoming WhatsApp Webhook-', $data);

        // ✅ 1. Webhook verification (Meta challenge check)
        if ($request->has('hub_mode') && $request->has('hub_challenge')) {
            if ($request->hub_verify_token === $key) {
                Log::info('Return after success notthing to do', ['status' => 'success']);
                return response($request->hub_challenge, 200);
            }
            // CORRECTED LOG CALL
            Log::error('Verification token mismatch: ', [
                'my_token' => $key, 
                'hub_token' => $request->hub_verify_token
            ]);
            return response('Verification token mismatch', 403);
        }
        // 1. Use the mapper function to extract and validate message data
        $mappedData = $this->mapIncomingMessageData($data);
        Log::info('Mapped in Handle-', ['mappedData'=>$mappedData]);
        if (!$mappedData) {
            return response('ignored', 200);
        }

        extract($mappedData); // Sets $wabaId, $from, $messageBody, $timestamp, $contacts

        if (!$from || !$messageBody || !$wabaId) return response('ignored', 200);

        // 2. Fetch the MetaKey record and the associated User
        $metaKey = MetaKey::with('user')
            ->where('whatsapp_business_account_id', $wabaId)
            ->first();

        $user = $metaKey->user ?? null;

        // Fallback: if meta_keys table is empty or WABA ID isn't there yet,
        // try to match via the env-configured WHATSAPP_BUSINESS_ACCOUNT_ID.
        // This keeps single-tenant local/staging setups working even before
        // the admin has saved credentials through the UI.
        if (!$user) {
            $envWabaId = config('services.whatsapp.waba_id', env('WHATSAPP_BUSINESS_ACCOUNT_ID'));
            if ($wabaId === $envWabaId) {
                $user = \App\Models\User::whereNotNull('email')->orderBy('id')->first();
                Log::warning('[WEBHOOK] meta_keys lookup missed — fell back to env WABA credentials', [
                    'waba_id'     => $wabaId,
                    'fallback_user_id' => $user?->id,
                ]);

                // Auto-seed meta_keys so future lookups hit the fast path.
                if ($user) {
                    MetaKey::firstOrCreate(
                        ['user_id' => $user->id],
                        [
                            'whatsapp_business_account_id' => $wabaId,
                            'business_account_id'          => $wabaId,
                            'meta_access_token'            => env('WHATSAPP_TOKEN'),
                            'whatsapp_phone_id'            => env('WHATSAPP_PHONE_NUMBER_ID'),
                            'app_id'                       => env('WHATSAPP_APP_ID'),
                        ]
                    );
                    Log::info('[WEBHOOK] meta_keys row auto-created from env', ['user_id' => $user->id]);
                }
            }
        }

        if (!$user) {
            Log::error('⚠️ User not found for WABA ID', ['waba_id' => $wabaId]);
            return response('ignored: user not found', 200);
        }

        // 3. Dispatch job, injecting the retrieved $user
        dispatch(function () use ($messageId, $from, $messageBody, $timestamp, $contacts, $user, $mediaDetails) {
            // Instantiate FlowExecutor with the retrieved user
            app(FlowExecutor::class, ['user' => $user])->run($messageId, $from, $messageBody, $timestamp, $contacts, $mediaDetails);
        });
        
        return response('ok', 200);
    }

    public function handleStripeWebhook(Request $request)
    {
        $stripeGateway = PaymentGateway::where('gateway_name', 'stripe')->first();
        
        // Fallback to ENV if DB setting is missing, but handle null gateway gracefully
        $webhookSecret = null;
        if ($stripeGateway && isset($stripeGateway->values['webhook_secret'])) {
            $webhookSecret = $stripeGateway->values['webhook_secret'];
        } else {
            $webhookSecret = env('STRIPE_WEBHOOK_SECRET');
        }

        if (!$webhookSecret) {
             Log::error('Stripe Webhook Error: Webhook secret not found in DB or ENV.');
             return response()->json(['error' => 'Webhook secret not configured'], 500);
        }

        $payload = $request->getContent();
        $sig_header = $request->header('Stripe-Signature');
        $event = null;

        try {
            $event = \Stripe\Webhook::constructEvent(
                $payload, $sig_header, $webhookSecret
            );
        } catch (\UnexpectedValueException $e) {
            // Invalid payload
            return response()->json(['error' => 'Invalid payload'], 400);
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            // Invalid signature
            return response()->json(['error' => 'Invalid signature'], 400);
        }

        // Handle the event
        Log::info('Stripe Webhook Event Received: ' . $event->type);
        // Log::info('Stripe Webhook Event Data: ', ['data' => $event->data]);

        switch ($event->type) {
            case 'payment_intent.succeeded':
                $paymentIntent = $event->data->object;
                $this->handleCheckoutSessionCompleted($paymentIntent, 'success');
                Log::info('Stripe Payment Intent Succeeded', ['id' => $paymentIntent->id]);
                break;
            case 'payment_method.attached':
                $paymentMethod = $event->data->object;
                $this->handleCheckoutSessionCompleted($paymentMethod);
                Log::info('Stripe Payment Method Attached', ['id' => $paymentMethod->id]);
                break;
            case 'charge.failed':
                $charge = $event->data->object;
                $this->handleCheckoutSessionCompleted($charge, 'failed');
                Log::info('Stripe Charge failed', ['id' => $charge->id]);
                break;
            case 'charge.succeeded':
                $charge = $event->data->object;
                $this->handleCheckoutSessionCompleted($charge, 'success');
                Log::info('Stripe Charge Succeeded', ['id' => $charge->id]);
                break;
            case 'checkout.session.completed':
                $session = $event->data->object;
                $this->handleCheckoutSessionCompleted($session, 'success');
                break;
            case 'checkout.session.expired':
                $session = $event->data->object;
                $this->handleCheckoutSessionCompleted($session, 'failed');
                break;
            case 'checkout.session.async_payment_failed':
                $session = $event->data->object;
                $this->handleCheckoutSessionCompleted($session, 'failed');
                break;
            case 'checkout.session.async_payment_succeeded':
                $session = $event->data->object;
                $this->handleCheckoutSessionCompleted($session, 'success');
                break;
            default:
                Log::info('Received unknown event type ' . $event->type);
        }

        return response()->json(['status' => 'success'], 200);
    }

    protected function handleCheckoutSessionCompleted($object, $status = 'pending')
    {
        // Try to find order by transaction_id (which could be session ID, payment intent ID, etc.)
        $order = Order::where('transaction_id', $object->id)->first();
        
        if ($order) {
            // Determine amount safely
            $amount = 0;
            if (isset($object->amount_total)) {
                $amount = $object->amount_total;
            } elseif (isset($object->amount)) {
                $amount = $object->amount;
            }
            
            $updateData = ['status' => $status];
            if ($amount > 0) {
                $updateData['amount'] = $amount / 100;
            }

            $order->update($updateData);

            if ($status === 'success') {
                $user = User::find($order->user_id);
                if ($user) {
                    $user->update(['subscription_plan_id' => $order->subscription_plan_id]);
                    Log::info('User subscription plan updated', ['user_id' => $user->id, 'plan_id' => $order->subscription_plan_id]);
                }
            }

            Log::info('Order updated via Stripe webhook', ['order_id' => $order->id, 'status' => $status]);
        } else {
            Log::warning('Order not found for Stripe event', ['id' => $object->id, 'type' => $object->object ?? 'unknown']);
        }

        return response()->json(['status' => 'success'], 200);
    }

    public function handleBilldeskWebhook(Request $request)
    {
        Log::info('BillDesk Webhook Received', $request->all());

        try {
            $data = $request->all();
            
            // Try to find order by various possible keys
            $orderId = $data['orderid'] ?? $data['order_id'] ?? null;
            $transactionId = $data['transactionid'] ?? $data['transaction_id'] ?? null;
            $status = $data['auth_status'] ?? $data['status'] ?? null;
            
            // If we have an order ID (e.g. ORD123), extract the ID
            if ($orderId && str_starts_with($orderId, 'ORD')) {
                $localId = substr($orderId, 3);
                $order = Order::find($localId);
            } elseif ($transactionId) {
                $order = Order::where('bd_transaction_id', $transactionId)
                    ->orWhere('transaction_id', $transactionId)
                    ->first();
            } else {
                $order = null;
            }

            if (!$order) {
                Log::warning('BillDesk Webhook: Order not found', $data);
                return response()->json(['status' => 'error', 'message' => 'Order not found'], 404);
            }

            // Update Order
            if ($transactionId) {
                $order->bd_transaction_id = $transactionId;
                $order->transaction_id = $transactionId; // Unified transaction ID
            }

            // Check status (0300 is success in BillDesk, or 'success' string)
            $isSuccess = ($status === '0300' || strtolower($status) === 'success');
            
            if ($isSuccess) {
                $order->status = 'completed';
                $order->save();
                Log::info('BillDesk Order Completed via Webhook', ['order_id' => $order->id]);
            } else {
                $order->status = 'failed';
                $order->remark = $data['transaction_error_desc'] ?? 'Payment Failed';
                $order->save();
                Log::info('BillDesk Order Failed via Webhook', ['order_id' => $order->id]);
            }

            return response()->json(['status' => 'success']);

        } catch (\Exception $e) {
            Log::error('BillDesk Webhook Error', ['error' => $e->getMessage()]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

}