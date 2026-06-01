<?php

namespace App\Services;

use App\Models\Flow;
use App\Models\FlowNode;
use App\Models\FlowEdge;
use App\Models\PhonebookContact;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MetaKey;
use App\Models\Agents;
use App\Models\ChatAssignments;
use App\Models\Chatbot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Http;
use Exception;
use App\Models\FlowSession;

class FlowExecutor
{
    protected $user;
    protected $whatsapp;
    protected $variableParser;
    protected $googleSheets;
    protected $emailService;
    protected $aiService;

    public function __construct($user = null)
    {
        // 🔍 LOG: FlowExecutor constructor
        Log::info('[FLOW_EXECUTOR] Constructor called', [
            'user_provided' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id,
            'user_email' => $user?->email,
            'timestamp' => now()->toDateTimeString()
        ]);

        $this->user = $user;
        $this->whatsapp = new WhatsAppService($user);
        $this->variableParser = new VariableParserService();
        $this->googleSheets = new GoogleSheetsService();
        $this->emailService = new EmailService();
        $this->aiService = new AIService();
    }

    /**
     * Helper to find and return the Console (start) node from the nodes collection.
     */
    protected function findStartNode($nodes): ?FlowNode
    {
        return $nodes->first(function ($node) {
            $d = $node->data ?? [];
            return ($d['label'] ?? '') === 'Console';
        });
    }

    /**
     * Get or create a flow session, honouring the session lifecycle:
     *
     *  active    → return the existing session so execution continues normally.
     *  completed + lock window not elapsed (< EXPIRY_MINUTES)
     *            → return a special "locked" sentinel so the caller can drop
     *              the incoming message silently.
     *  completed + lock window elapsed  OR  expired
     *            → mark the old session as expired, create a brand-new one,
     *              and return it so the flow restarts from scratch.
     *  no session found
     *            → create a new active session.
     *
     * Return value:
     *   null          – unrecoverable error (no start node, DB error, …)
     *   FlowSession   – use it; check ->isCompletedAndLocked() to decide
     *                   whether to execute or silently ignore.
     */
    protected function getFlowSession($flowId, $senderMobile, $uid, array $context = [])
    {
        // 🔍 LOG: Getting flow session
        Log::info('[FLOW_EXECUTOR] getFlowSession - Starting', [
            'flow_id' => $flowId,
            'sender_mobile' => $senderMobile,
            'uid' => $uid,
            'user_id' => $this->user?->id
        ]);

        try {
            // ------------------------------------------------------------------
            // 1. Find the most-recent session for this user+flow (any status).
            //    We fetch ALL statuses so that even an 'expired' row can be
            //    reused/reset — avoiding the unique_flow_session constraint error
            //    that would occur if we tried to INSERT a duplicate row.
            // ------------------------------------------------------------------
            $session = FlowSession::where('uid', $uid)
                ->where('flow_id', $flowId)
                ->where('sender_mobile', $senderMobile)
                ->latest()
                ->first();

            // 🔍 LOG: Session lookup result
            Log::info('[FLOW_EXECUTOR] getFlowSession - Session lookup', [
                'found' => $session ? 'YES' : 'NO',
                'session_id' => $session?->id,
                'session_status' => $session?->status,
                'completed_at' => $session?->completed_at?->toDateTimeString()
            ]);

            // ------------------------------------------------------------------
            // 2. Existing session found — run lifecycle checks.
            // ------------------------------------------------------------------
            if ($session) {

                // ---- 2a. Completed and still within the 5-minute lock window ----
                if ($session->isCompletedAndLocked()) {
                    $remaining = FlowSession::EXPIRY_MINUTES
                                 - $session->completed_at->diffInMinutes(now());

                    Log::info('[FLOW_EXECUTOR] Session completed and locked — ignoring message', [
                        'session_id'      => $session->id,
                        'flow_id'         => $flowId,
                        'sender'          => $senderMobile,
                        'completed_at'    => $session->completed_at->toDateTimeString(),
                        'expires_in_mins' => max(0, $remaining),
                    ]);

                    // Return the locked session; the caller checks isCompletedAndLocked()
                    // and will drop the message without executing the flow.
                    return $session;
                }

                // ---- 2b. Completed but lock window has elapsed → reset & restart ----
                if ($session->isExpiredOrReadyToExpire()) {
                    Log::info('[FLOW_EXECUTOR] Session lock expired — resetting session for fresh start', [
                        'session_id' => $session->id,
                        'flow_id'    => $flowId,
                        'sender'     => $senderMobile,
                    ]);

                    // ✅ IMPORTANT: Instead of creating a NEW record (which would hit
                    // the unique_flow_session constraint), we REUSE the existing row
                    // by resetting all its fields back to "active" state at Console.
                    $nodes     = FlowNode::where('flow_id', $flowId)->get();
                    $startNode = $nodes->first(function ($node) {
                        $data = $node->data ?? [];
                        return ($data['label'] ?? '') === 'Console';
                    });

                    if (!$startNode) {
                        Log::error('[FLOW_EXECUTOR] No start node found for flow during reset', [
                            'flow_id' => $flowId
                        ]);
                        return null;
                    }

                    $session->status       = 'active';
                    $session->completed_at = null;
                    $session->data         = [
                        'variables' => [
                            'senderMobile'  => $senderMobile,
                            'senderName'    => $context['sender_name'] ?? '',
                            'senderMessage' => $context['message'] ?? '',
                        ],
                        'node'                 => $startNode->toArray(),
                        'disableChat'          => null,
                        'aiTransfer'           => null,
                        'waiting_for_response' => null,
                    ];
                    $session->save();

                    Log::info('[FLOW_EXECUTOR] Session reset to active — flow will restart from Console', [
                        'session_id' => $session->id,
                        'flow_id'    => $flowId,
                        'sender'     => $senderMobile,
                    ]);

                    return $session;
                }

                // ---- 2c. Active session — continue as normal ----
                if ($session && $session->isActive()) {
                    $currentNode = $session->getCurrentNode();
                    Log::info('[FLOW_EXECUTOR] Using existing flow session', [
                        'flow_id'      => $flowId,
                        'sender'       => $senderMobile,
                        'session_id'   => $session->id,
                        'status'       => $session->status,
                        'current_node' => $currentNode['data']['label'] ?? 'Unknown',
                        'node_id'      => $currentNode['reactflow_id'] ?? 'Unknown',
                        'is_waiting'   => $session->isWaitingForResponse(),
                    ]);

                    return $session;
                }
            }

            // ------------------------------------------------------------------
            // 3. No usable session — create a fresh one starting at Console.
            // ------------------------------------------------------------------
            $nodes     = FlowNode::where('flow_id', $flowId)->get();
            $startNode = $nodes->first(function ($node) {
                $data = $node->data ?? [];
                return ($data['label'] ?? '') === 'Console';
            });

            if (!$startNode) {
                Log::error('[FLOW_EXECUTOR] No start node found for flow', [
                    'flow_id' => $flowId
                ]);
                return null;
            }

            $session = FlowSession::create([
                'uid'           => $uid,
                'flow_id'       => $flowId,
                'sender_mobile' => $senderMobile,
                'status'        => 'active',       // explicit lifecycle state
                'completed_at'  => null,
                'origin'        => $context['origin'] ?? null,
                'origin_id'     => $context['session_id'] ?? null,
                'data'          => [
                    'variables' => [
                        'senderMobile'  => $senderMobile,
                        'senderName'    => $context['sender_name'] ?? '',
                        'senderMessage' => $context['message'] ?? '',
                    ],
                    'node'                 => $startNode->toArray(),
                    'disableChat'          => null,
                    'aiTransfer'           => null,
                    'waiting_for_response' => null,
                ],
            ]);

            Log::info('[FLOW_EXECUTOR] New flow session created', [
                'flow_id'    => $flowId,
                'sender'     => $senderMobile,
                'session_id' => $session->id,
                'start_node' => $startNode->data['label'] ?? 'Console',
                'user_id'    => $uid
            ]);

            return $session;

        } catch (\Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to get/create flow session', [
                'error' => $e->getMessage(),
                'line'  => $e->getLine(),
                'file'  => $e->getFile(),
                'flow_id' => $flowId,
                'sender_mobile' => $senderMobile
            ]);
            return null;
        }
    }

    /**
     * Replace variables in text using the VariableParserService
     */
    protected function replaceVariables($input, array $variables = [])
    {
        return $this->variableParser->parse($input, $variables);
    }

    /**
     * Check if chat is disabled
     */
    protected function checkIfChatDisabled($flowSession): bool
    {
        if (!$flowSession || !($flowSession instanceof FlowSession)) {
            return false;
        }
        
        return $flowSession->isChatDisabled();
    }

    /**
     * Add duration to timestamp (for disable_autoreply)
     */
    protected function addDurationToTimestamp(int $hours, int $minutes): int
    {
        return now()->addHours($hours)->addMinutes($minutes)->timestamp;
    }

    /**
     * Update flow session data
     */
    protected function updateFlowSession($flowSession, array $newData): void
    {
        if (!$flowSession || !($flowSession instanceof FlowSession)) {
            Log::warning('[FLOW_EXECUTOR] Invalid flow session in updateFlowSession');
            return;
        }
        
        $flowSession->updateData($newData);
    }

    /**
     * Push new data to a specific key in session
     */
    protected function pushToSessionKey($flowSession, string $key, $value): void
    {
        if (!$flowSession || !($flowSession instanceof FlowSession)) {
            Log::warning('[FLOW_EXECUTOR] Invalid flow session in pushToSessionKey');
            return;
        }
        
        $flowSession->pushToKey($key, $value);
    }

    /**
     * Extract value from array using dot notation path
     */
    protected function extractFromPath(array $array, string $path)
    {
        $keys = explode('.', $path);
        $value = $array;
        
        foreach ($keys as $key) {
            if (!isset($value[$key])) {
                return null;
            }
            $value = $value[$key];
        }
        
        return $value;
    }

    /**
     * Find next node by specific handle - IMPROVED with multiple patterns
     */
    protected function findNextNodeByHandle($node, $edges, $nodes, $handle)
    {
        // Try multiple handle patterns
        $patterns = [
            $handle,
            "big_{$handle}",
            "source",
            "output",
            "true",
            "false",
            "yes",
            "no"
        ];
        
        foreach ($patterns as $pattern) {
            $edge = $edges->firstWhere(function ($edge) use ($node, $pattern) {
                return $edge->source === $node->reactflow_id && 
                       $edge->source_handle === $pattern;
            });
            
            if ($edge) {
                Log::info('[FLOW_EXECUTOR] Found edge', [
                    'node_id' => $node->reactflow_id,
                    'handle' => $pattern,
                    'target' => $edge->target
                ]);
                return $nodes[$edge->target] ?? null;
            }
        }
        
        // If still not found, try any edge from this node
        $anyEdge = $edges->firstWhere('source', $node->reactflow_id);
        if ($anyEdge) {
            Log::info('[FLOW_EXECUTOR] Found any edge (fallback)', [
                'node_id' => $node->reactflow_id,
                'target' => $anyEdge->target
            ]);
            return $nodes[$anyEdge->target] ?? null;
        }
        
        Log::warning('[FLOW_EXECUTOR] No edge found for node', [
            'node_id' => $node->reactflow_id,
            'node_label' => $node->data['label'] ?? 'Unknown',
            'available_edges' => $edges->where('source', $node->reactflow_id)
                ->pluck('source_handle', 'target')
                ->toArray()
        ]);
        
        return null;
    }

    /**
     * Find default next node (for nodes with single output) - FIXED
     */
    protected function findNextNode($node, $edges, $nodes)
    {
        // Try standard handle first
        $next = $this->findNextNodeByHandle($node, $edges, $nodes, 'big');
        
        if ($next) {
            return $next;
        }
        
        // Try 'source' handle (common in agent_transfer nodes)
        $next = $this->findNextNodeByHandle($node, $edges, $nodes, 'source');
        
        if ($next) {
            return $next;
        }
        
        // Try any edge from this node as last resort
        $anyEdge = $edges->firstWhere('source', $node->reactflow_id);
        if ($anyEdge) {
            Log::info('[FLOW_EXECUTOR] Using any edge as fallback', [
                'node_id' => $node->reactflow_id,
                'target' => $anyEdge->target
            ]);
            return $nodes[$anyEdge->target] ?? null;
        }
        
        Log::warning('[FLOW_EXECUTOR] No outgoing edges found for node', [
            'node_id' => $node->reactflow_id,
            'node_label' => $node->data['label'] ?? 'Unknown'
        ]);
        
        return null;
    }

    /**
     * Run the flow when a message is received.
     */
    public function run(?string $messageId = null, string $from, string $messageBody, string $timestamp, array $contacts, ?array $mediaDetails = null): void
    {
        // 🔍 LOG: Flow execution start
        Log::info('[FLOW_EXECUTOR] run - Starting flow execution', [
            'message_id' => $messageId,
            'from' => $from,
            'message_body' => substr($messageBody, 0, 100),
            'user_id' => $this->user?->id,
            'user_email' => $this->user?->email,
            'timestamp' => $timestamp
        ]);

        try {
            // --- START: COMPULSORY MESSAGE SAVING & CONTACT UPDATE ---
            
            // 🔍 LOG: Contact lookup start
            Log::info('[FLOW_EXECUTOR] Looking up phonebook contact', [
                'from' => $from,
                'user_id' => $this->user?->id,
                'user_email' => $this->user?->email
            ]);

            $cleanNumber = preg_replace('/\D/', '', $from);
            $last10 = substr($cleanNumber, -10);
            
            $phonebook = PhonebookContact::whereRaw('RIGHT(mobile, 10) = ?', [$last10])
                ->where('user_id', $this->user->id)
                ->first();
            
            // 🔍 LOG: Phonebook contact result
            Log::info('[FLOW_EXECUTOR] Phonebook contact query result', [
                'from' => $from,
                'last10' => $last10,
                'user_id' => $this->user->id,
                'found_in_phonebook' => $phonebook ? 'YES' : 'NO',
                'phonebook_id' => $phonebook?->id,
                'phonebook_name' => $phonebook?->name,
                'phonebook_mobile' => $phonebook?->mobile,
                'phonebook_phonebook' => $phonebook?->phonebook
            ]);
            
            $contactName = $contacts[0]['profile']['name'] ?? null;
            $numberToUse = $phonebook?->mobile ?? $cleanNumber;
            $nameToUse = $phonebook?->name ?? $contactName ?? $numberToUse;
            
            // 🔍 LOG: Contact record lookup/find
            Log::info('[FLOW_EXECUTOR] Finding or creating Contact record', [
                'wa_id' => $numberToUse,
                'user_id' => $this->user->id,
                'name_to_use' => $nameToUse,
                'has_phonebook' => $phonebook ? 'YES' : 'NO'
            ]);
            
            $contact = Contact::firstOrCreate(
                [
                    'wa_id' => $numberToUse,
                    'user_id' => $this->user->id,
                ],
                [
                    'name' => $nameToUse,
                    'phone_number' => $numberToUse,
                    'phonebook_contact_id' => $phonebook?->id,
                ]
            );
            
            // 🔍 LOG: Contact record result
            Log::info('[FLOW_EXECUTOR] Contact record resolved', [
                'contact_id' => $contact->id,
                'was_created' => $contact->wasRecentlyCreated ? 'YES' : 'NO',
                'name' => $contact->name,
                'phone_number' => $contact->phone_number,
                'phonebook_contact_id' => $contact->phonebook_contact_id,
                'user_id' => $contact->user_id
            ]);
            
            if ($phonebook && $contact->phonebook_contact_id !== $phonebook->id) {
                $contact->update([
                    'phonebook_contact_id' => $phonebook->id,
                    'name' => $phonebook->name ?? $contact->name,
                ]);
                Log::info('[FLOW_EXECUTOR] Updated contact with phonebook info', [
                    'contact_id' => $contact->id,
                    'phonebook_id' => $phonebook->id
                ]);
            }
            
            // --- NEW LOGIC: Fetch Temporary Media URL ---
            $finalMediaUrl = null;
            $finalMimeType = $mediaDetails['mimeType'] ?? null;
            $mediaId = $mediaDetails['mediaId'] ?? null;
            
            // --- START: DOWNLOAD, BASE64 CONVERT, AND SAVE MEDIA ---
            if ($mediaId) {
                Log::info('[FLOW_EXECUTOR] Processing media', [
                    'media_id' => $mediaId,
                    'user_id' => $this->user->id
                ]);
                
                $metaKey = MetaKey::where('user_id', $this->user->id)->first();
                
                // 🔍 LOG: MetaKey lookup
                Log::info('[FLOW_EXECUTOR] MetaKey query result', [
                    'user_id' => $this->user->id,
                    'found' => $metaKey ? 'YES' : 'NO',
                    'has_phone_id' => $metaKey?->whatsapp_phone_id ? 'YES' : 'NO',
                    'has_access_token' => $metaKey?->meta_access_token ? 'YES' : 'NO',
                    'meta_key_id' => $metaKey?->id
                ]);
                
                $phoneNumberId = $metaKey->whatsapp_phone_id ?? null;
                $accessToken = $metaKey->meta_access_token ?? null;
                
                if (!$accessToken || !$phoneNumberId) {
                    Log::warning('[FLOW_EXECUTOR] Cannot process media: Missing Access Token or Phone ID.', [
                        'user_id' => $this->user->id, 
                        'media_id' => $mediaId,
                        'has_access_token' => $accessToken ? 'YES' : 'NO',
                        'has_phone_id' => $phoneNumberId ? 'YES' : 'NO'
                    ]);
                } else {
                    $temporaryDownloadUrl = null;
                    
                    try {
                        $metaMediaUrl = env('WHATSAPP_API_URL') . "{$mediaId}?phone_number_id={$phoneNumberId}";
                        
                        Log::info('[FLOW_EXECUTOR] Attempting to get temporary URL.', [
                            'url' => $metaMediaUrl,
                            'media_id' => $mediaId
                        ]);

                        $responseMetadata = Http::withToken($accessToken)
                                                ->get($metaMediaUrl);

                        if ($responseMetadata->successful()) {
                            $mediaData = $responseMetadata->json();
                            $temporaryDownloadUrl = $mediaData['url'] ?? null;
                            $finalMimeType = $mediaData['mime_type'] ?? $finalMimeType;
                            
                            Log::info('[FLOW_EXECUTOR] Media metadata fetched', [
                                'media_id' => $mediaId,
                                'mime_type' => $finalMimeType,
                                'has_url' => $temporaryDownloadUrl ? 'YES' : 'NO'
                            ]);
                            
                            if (!$temporaryDownloadUrl) {
                                Log::error('[FLOW_EXECUTOR] Failed to extract temporary URL from metadata response.');
                            }
                        } else {
                            Log::error('[FLOW_EXECUTOR] Failed to get media metadata.', [
                                'status' => $responseMetadata->status(), 
                                'media_id' => $mediaId,
                                'response' => substr($responseMetadata->body(), 0, 500)
                            ]);
                        }

                        if ($temporaryDownloadUrl) {
                            $responseFile = Http::withToken($accessToken)
                                                ->timeout(30)
                                                ->get($temporaryDownloadUrl);

                            if ($responseFile->successful()) {
                                $fileContent = $responseFile->body();
                                $base64Content = base64_encode($fileContent);
                                $finalMediaUrl = "data:{$finalMimeType};base64,{$base64Content}";

                                Log::info('[FLOW_EXECUTOR] Successfully converted media to Base64 Data URI.', [
                                    'media_id' => $mediaId, 
                                    'mime_type' => $finalMimeType,
                                    'size_bytes' => strlen($fileContent)
                                ]);
                            } else {
                                Log::error('[FLOW_EXECUTOR] Failed to download media file for Base64 conversion.', [
                                    'status' => $responseFile->status(), 
                                    'media_id' => $mediaId
                                ]);
                            }
                        }

                    } catch (\Throwable $e) { 
                        Log::error('[FLOW_EXECUTOR] Exception during media processing.', [
                            'error' => 'Line '.$e->getLine().': '.$e->getMessage(),
                            'file' => $e->getFile(),
                            'media_id' => $mediaId,
                        ]);
                    }
                }
            }
            // --- END: DOWNLOAD, BASE64 CONVERT, AND SAVE MEDIA ---

            // ✅ 3. Log incoming message
            $savedMessage = Message::create([
                'contact_id' => $contact->id,
                'user_id' => $this->user->id,
                'message_id' => $messageId,
                'body' => $messageBody,
                'direction' => 'incoming',
                'status' => 'delivered',
                'timestamp' => now(),
                'mime_type' => $finalMimeType, 
                'media_url' => $finalMediaUrl,
            ]);

            Log::info('[FLOW_EXECUTOR] Incoming message saved', [
                'contact_id' => $contact->id,
                'message_id' => $messageId,
                'user_id' => $this->user->id,
                'saved_message_id' => $savedMessage->id,
                'has_media' => $finalMediaUrl ? 'YES' : 'NO'
            ]);

            // Notify socket server about incoming message
            $socketPayload = [
                'chat_id' => $contact->id,
                'message' => [
                    'text' => $messageBody,
                    'sender' => 'user',
                    'time' => now()->format('h:i A'),
                    'timestamp' => now()->toISOString(),
                ]
            ];

            $this->notifySocketServer(
                'chat.' . $contact->id,
                'new_message', 
                $socketPayload
            );
            
            Log::info('[FLOW_EXECUTOR] Incoming message saved and Contact updated/created.', [
                'contact_id' => $contact->id,
                'socket_notified' => true
            ]);

            // --- END: COMPULSORY MESSAGE SAVING & CONTACT UPDATE ---

            $getChatBot = Chatbot::where('status', 1)->where('user_id', $this->user->id)->first();
            
            // 🔍 LOG: Chatbot lookup
            Log::info('[FLOW_EXECUTOR] Chatbot query result', [
                'found' => $getChatBot ? 'YES' : 'NO',
                'chatbot_id' => $getChatBot?->id,
                'flow_id' => $getChatBot?->flow_id,
                'status' => $getChatBot?->status,
                'user_id' => $this->user?->id
            ]);
            
            if (!$getChatBot) {
                Log::warning('[FLOW_EXECUTOR] No active Chatbot found', [
                    'user_id' => $this->user->id ?? null
                ]);
                return;
            }

            $flow = Flow::where('id', $getChatBot->flow_id)
                ->when($this->user && isset($this->user->id), function($query) {
                    $query->where('user_id', $this->user->id);
                })
                ->first();

            // 🔍 LOG: Flow query result
            Log::info('[FLOW_EXECUTOR] Flow query result', [
                'flow_id' => $getChatBot->flow_id,
                'found' => $flow ? 'YES' : 'NO',
                'flow_name' => $flow?->name,
                'flow_user_id' => $flow?->user_id,
                'current_user_id' => $this->user?->id,
                'is_active' => $flow?->is_active
            ]);

            if (!$flow) {
                Log::warning('[FLOW_EXECUTOR] No active flow found', [
                    'user_id' => $this->user->id ?? null,
                    'flow_id' => $getChatBot->flow_id
                ]);
                return;
            }

            $nodes = FlowNode::where('flow_id', $flow->id)->get()->keyBy('reactflow_id');
            $edges = FlowEdge::where('flow_id', $flow->id)->get();

            // 🔍 LOG: Nodes and edges count
            Log::info('[FLOW_EXECUTOR] Flow nodes and edges loaded', [
                'flow_id' => $flow->id,
                'nodes_count' => $nodes->count(),
                'edges_count' => $edges->count(),
                'flow_name' => $flow->name
            ]);

            if ($nodes->isEmpty()) {
                Log::warning('[FLOW_EXECUTOR] Flow has no nodes', ['flow_id' => $flow->id]);
                return;
            }

            // ✅ Prepare context for session
            $context = [
                'from' => $from,
                'message' => $messageBody,
                'origin' => 'META',
                'sender_name' => $contacts[0]['profile']['name'] ?? null,
                'contact_id' => $contact->id,
                'message_id' => $messageId,
                'session_id' => null
            ];

            // ✅ Get or create flow session
            $flowSession = $this->getFlowSession(
                $flow->id,
                $from,
                $this->user->id,
                $context
            );

            if (!$flowSession) {
                Log::error('[FLOW_EXECUTOR] Failed to create flow session');
                return;
            }

            // ✅ Session lifecycle gate — completed & still within 5-minute lock window
            if ($flowSession->isCompletedAndLocked()) {
                Log::info('[FLOW_EXECUTOR] Flow execution skipped — session locked after completion', [
                    'session_id'   => $flowSession->id,
                    'completed_at' => $flowSession->completed_at?->toDateTimeString(),
                    'sender'       => $from,
                    'message'      => substr($messageBody, 0, 50),
                ]);
                return; // Drop the message silently; flow does NOT restart.
            }

            // ✅ Check if chat is disabled
            if ($this->checkIfChatDisabled($flowSession)) {
                Log::info('[FLOW_EXECUTOR] Chat is disabled, skipping automation', [
                    'session_id' => $flowSession->id
                ]);
                return;
            }

            // ✅ Check if assigned to AI
            if ($flowSession->isAssignedToAi()) {
                Log::info('[FLOW_EXECUTOR] Chat is assigned to AI', [
                    'session_id' => $flowSession->id
                ]);
                
                $aiNodeData = $flowSession->data['aiTransfer']['node'] ?? null;
                if ($aiNodeData) {
                    $aiNode = new FlowNode($aiNodeData);
                    $this->executeAITransfer($aiNode, $context, $flowSession, $edges, $nodes);
                }
                return;
            }

            // ✅ Get current node from session
            $currentNodeData = $flowSession->getCurrentNode();
            
            // ✅ Debug logging
            Log::info('[FLOW_EXECUTOR] Session Debug - Current Node', [
                'session_id' => $flowSession->id,
                'current_node_data' => $currentNodeData,
                'full_session_data' => $flowSession->data,
                'sender' => $from,
                'message' => substr($messageBody, 0, 100)
            ]);
            
            if (!$currentNodeData) {
                Log::error('[FLOW_EXECUTOR] No current node in session', [
                    'session_id' => $flowSession->id
                ]);
                return;
            }

            // ✅ Find the actual node object
            $currentNode = $nodes[$currentNodeData['reactflow_id']] ?? null;
            if (!$currentNode) {
                Log::warning('[FLOW_EXECUTOR] Current node not found in flow — resetting to start node', [
                    'node_id' => $currentNodeData['reactflow_id'] ?? null,
                    'session_id' => $flowSession->id
                ]);

                $startNode = $this->findStartNode($nodes);
                if ($startNode) {
                    $flowSession->setCurrentNode($startNode->toArray());
                    $currentNode = $startNode;
                    Log::info('[FLOW_EXECUTOR] Reset to start node', [
                        'start_node_id' => $startNode->reactflow_id,
                        'start_node_label' => $startNode->data['label'] ?? 'Unknown'
                    ]);
                } else {
                    Log::error('[FLOW_EXECUTOR] No start node found to reset to');
                    return;
                }
            }

            // ✅ FIX: Current node has no outgoing edges — this is the end of the flow.
            //    Delegate to handleEndOfFlow so the session is marked completed
            //    rather than being silently reset back to the start node, which
            //    would immediately re-run the flow on the very next message.
            $outgoingEdges = $edges->where('source', $currentNode->reactflow_id);
            if ($outgoingEdges->isEmpty()) {
                Log::info('[FLOW_EXECUTOR] Current node has no outgoing edges — treating as end of flow', [
                    'node_id'    => $currentNode->reactflow_id,
                    'node_label' => $currentNode->data['label'] ?? 'Unknown',
                    'session_id' => $flowSession->id,
                ]);

                $this->handleEndOfFlow($currentNode, $flowSession, $nodes);
                return; // Stop; do not execute the node again.
            }

            Log::info('[FLOW_EXECUTOR] Flow started/continued', [
                'flow_id' => $flow->id,
                'from' => $from,
                'session_id' => $flowSession->id,
                'current_node' => $currentNode->data['label'] ?? 'Unknown'
            ]);

            // Store contact_id and message_id in context for later use
            $context['contact_id'] = $contact->id;
            $context['message_id'] = $messageId;

            // If a previous send_message node was waiting for user input, save the response to session variable
            $waitingInfo = $flowSession->data['waiting_for_response'] ?? null;
            if ($waitingInfo && !empty($waitingInfo['variableName'])) {
                $flowSession->addVariables([$waitingInfo['variableName'] => $messageBody]);
                $waitData = $flowSession->data;
                $waitData['waiting_for_response'] = null;
                $flowSession->data = $waitData;
                $flowSession->save();
                Log::info('[FLOW_EXECUTOR] Saved user response to session variable', [
                    'variable' => $waitingInfo['variableName'],
                    'value' => substr($messageBody, 0, 100),
                    'session_id' => $flowSession->id
                ]);
            }

            // ✅ Execute the node with session
            $this->executeNode($currentNode, $nodes, $edges, $context, $flowSession);

        } catch (\Throwable $th) {
            Log::error('[FLOW_EXECUTOR] Flow Execution Error:', [
                'error' => 'line-' . $th->getLine() . '=' . $th->getMessage(),
                'file' => $th->getFile(),
                'from' => $from ?? null,
                'message_id' => $messageId ?? null,
                'user_id' => $this->user?->id
            ]);
        }
    }

    /**
     * Notify socket server
     */
    protected function notifySocketServer($channel, $event, $data)
    {
        try {
            $url = env('SOCKET_SERVER_URL', 'http://127.0.0.1:6112') . '/emit-event';

            $response = Http::timeout(3)->post($url, [
                'channel' => $channel,
                'event'   => $event,
                'data'    => $data,
            ]);
            
            Log::debug('[FLOW_EXECUTOR] Socket notification sent', [
                'channel' => $channel,
                'event' => $event,
                'response_status' => $response->status()
            ]);
        } catch (\Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to notify socket server: ' . $e->getMessage());
        }
    }

    /**
     * Execute a single node.
     */
    protected function executeNode($node, $nodes, $edges, &$context = [], $flowSession = null)
    {
        // Node type extraction logic:
        $type = $node->type 
                ?: ($node->data['type'] ?? $node->data['nodeType'] ?? null);
                
        // Node configuration extraction logic:
        $config = $this->getNodeConfig($node);

        // This ensures the starting node hits the correct case block.
        if (($node->data['label'] ?? '') === 'Console') {
            $type = 'custom';
        }

        // ✅ Read from $context (always available), not session() (null on webhooks)
        $savedContactId = $context['contact_id'] ?? null;
        $savedMessageId = $context['message_id'] ?? null;

        Log::info('[FLOW_EXECUTOR] Executing node', [
            'node_id' => $node->reactflow_id,
            'type' => $type,
            'label' => $node->data['label'] ?? 'Unknown',
            'session_id' => $flowSession?->id,
            'waits_for_response' => $config['wait_for_response'] ?? false,
            'contact_id' => $savedContactId
        ]);

        try {
            switch ($type) {
                case 'custom':
                    // handle Console (source)
                    if (($node->data['label'] ?? '') === 'Console') {
                        $next = $this->findNextNode($node, $edges, $nodes);
                        if ($next) {
                            // ✅ Update session to the next node
                            if ($flowSession) {
                                $flowSession->setCurrentNode($next->toArray());
                                Log::info('[FLOW_EXECUTOR] Console node: moving to next node', [
                                    'next_node' => $next->data['label'] ?? 'Unknown',
                                    'session_id' => $flowSession->id
                                ]);
                            }
                            
                            // Execute the next node (it will handle waiting if needed)
                            $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                        } else {
                            Log::warning('[FLOW_EXECUTOR] Console node has no next node');
                        }
                    }
                    break;

                case 'condition':
                    $rawInput = $context['message'] ?? '';
                    $conditions = $config['conditions'] ?? [];
                    $matchedConditionIndex = null;
                    $matchedConditionId = null;

                    // Resolve customInputValue from session variables if enabled
                    $inputToEvaluate = $rawInput;
                    if (!empty($config['customInputEnabled']) && !empty($config['customInputValue'])) {
                        $condVars = $flowSession ? $flowSession->getVariables() : [];
                        $inputToEvaluate = $this->replaceVariables($config['customInputValue'], $condVars);
                    }

                    Log::info('[FLOW_EXECUTOR] Evaluating condition', [
                        'raw_input' => substr($rawInput, 0, 100),
                        'evaluated_input' => substr($inputToEvaluate, 0, 100),
                        'conditions' => count($conditions)
                    ]);

                    foreach ($conditions as $index => $condition) {
                        if ($this->checkCondition($condition, $inputToEvaluate)) {
                            $matchedConditionIndex = $index;
                            $matchedConditionId = $condition['id'];
                            Log::info('[FLOW_EXECUTOR] Condition matched', [
                                'id' => $matchedConditionId,
                                'index' => $matchedConditionIndex,
                                'type' => $condition['type'],
                                'value' => $condition['value'] ?? null
                            ]);
                            break;
                        }
                    }

                    if ($matchedConditionId !== null) {
                        // Try big_{id} (legacy format), then source-{index} (new format)
                        $next = $this->findNextNodeByHandleDefault($node, $edges, $nodes, "big_{$matchedConditionId}")
                             ?? $this->findNextNodeByHandleDefault($node, $edges, $nodes, "source-{$matchedConditionIndex}");
                    } else {
                        // Default / false branch
                        $next = $this->findNextNodeByHandleDefault($node, $edges, $nodes, 'source-default')
                             ?? $this->findNextNodeByHandleDefault($node, $edges, $nodes, 'default')
                             ?? $this->findNextNode($node, $edges, $nodes);
                    }

                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                            Log::info('[FLOW_EXECUTOR] Condition node: moving to branch', [
                                'next_node' => $next->data['label'] ?? 'Unknown'
                            ]);
                        }
                        
                        // Execute the branch node
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                        return;
                    } else {
                        Log::warning("[FLOW_EXECUTOR] Condition node '{$node->reactflow_id}' reached a dead end.");
                        if ($flowSession) {
                            // Treat a dead-end condition as end-of-flow so the
                            // session lifecycle (complete → lock → expire) applies.
                            $this->handleEndOfFlow($node, $flowSession, $nodes);
                        }
                        return;
                    }
                    break;

                case 'mysql_query':
                    $this->executeSQL($node, $context);
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'make_request':
                    $this->executeHttpRequest($node, $context);
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'agent_transfer':
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    $this->executeAgent($node, $context);
                    break;
                
                case 'delay':
                    $seconds = (int)($config['delayvalue'] ?? 0);
                    if ($seconds > 0 && $seconds <= 5) {
                        sleep($seconds);
                    } elseif ($seconds > 5) {
                        Log::info('[FLOW_EXECUTOR] Delay node - skipping long delay in webhook context', [
                            'seconds' => $seconds,
                            'node_id' => $node->reactflow_id
                        ]);
                    }
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'response_saver':
                case 'save_response':
                    $this->executeResponseSaver($node, $context, $flowSession);
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'disable_autoreply':
                case 'disable_auto_reply':
                    $this->executeDisableAutoReply($node, $context, $flowSession);
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'spreadsheet':
                case 'google_sheets':
                    $this->executeSpreadsheet($node, $context, $flowSession);
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'email':
                case 'send_email':
                    $this->executeEmail($node, $context, $flowSession);
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                case 'ai_transfer':
                case 'ai':
                    $this->executeAITransfer($node, $context, $flowSession, $edges, $nodes);
                    break;

                case 'send_message':
                    // Replace variables in message content
                    if (isset($config['content'])) {
                        $variables = $flowSession ? $flowSession->getVariables() : [];
                        $config['content'] = $this->replaceVariables($config['content'], $variables);
                    }
                    
                    // Send the message
                    $this->sendMessage($node, $context, $flowSession);
                    
                    // ✅ CRITICAL FIX: Check if this node should wait for response
                    $waitsForResponse = $config['wait_for_response'] ?? true;
                    
                    if ($waitsForResponse) {
                        // Find the next node
                        $next = $this->findNextNode($node, $edges, $nodes);
                        
                        if ($next && $flowSession) {
                            // Save next node for later
                            $flowSession->setCurrentNode($next->toArray());
                            
                            // Mark session as waiting for response (store variableName to capture user input)
                            $waitData = $flowSession->data;
                            $waitData['waiting_for_response'] = [
                                'node_id' => $node->reactflow_id,
                                'next_node_id' => $next->reactflow_id,
                                'variableName' => $config['variableName'] ?? null,
                                'timestamp' => now()->toDateTimeString()
                            ];
                            $flowSession->data = $waitData;
                            $flowSession->save();
                            
                            Log::info('[FLOW_EXECUTOR] Waiting for user response', [
                                'current_node' => $node->data['label'] ?? 'Unknown',
                                'next_node' => $next->data['label'] ?? 'Unknown',
                                'session_id' => $flowSession->id
                            ]);
                        } else {
                            // ✅ FIX: No next node found - this is the end of flow
                            $this->handleEndOfFlow($node, $flowSession, $nodes);
                        }
                        // ✅ STOP execution chain - don't proceed to next node
                        return;
                    }
                    
                    // For non-question messages, continue to next node
                    $next = $this->findNextNode($node, $edges, $nodes);
                    if ($next) {
                        if ($flowSession) {
                            $flowSession->setCurrentNode($next->toArray());
                        }
                        $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                    } else {
                        $this->handleEndOfFlow($node, $flowSession, $nodes);
                    }
                    break;

                default:
                    Log::warning("[FLOW_EXECUTOR] Unknown node type: {$type}", [
                        'node_id' => $node->reactflow_id,
                        'node_label' => $node->data['label'] ?? 'Unknown'
                    ]);
                    break;
            }
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Node execution failed', [
                'node_id' => $node->reactflow_id,
                'line' => $e->getLine(),
                'error' => $e->getMessage(),
                'file' => $e->getFile()
            ]);
        }
    }

    /**
     * Handle end of flow.
     *
     * OLD behaviour: reset the session back to the start node immediately so
     *   that the very next message from the user would re-run the whole flow.
     *
     * NEW behaviour (session lifecycle):
     *   1. Mark the session as "completed" with a timestamp.
     *   2. Do NOT touch the current node — it doesn't matter any more.
     *   3. The next incoming message will be evaluated by getFlowSession():
     *        • If < EXPIRY_MINUTES  have passed  → message is silently dropped.
     *        • If >= EXPIRY_MINUTES have passed  → old session is expired and a
     *          brand-new "active" session is created, restarting the flow.
     */
    protected function handleEndOfFlow($node, $flowSession, $nodes)
    {
        Log::info('[FLOW_EXECUTOR] End of flow reached', [
            'node_id'    => $node->reactflow_id,
            'node_label' => $node->data['label'] ?? 'Unknown',
            'session_id' => $flowSession?->id,
        ]);

        if ($flowSession) {
            $flowSession->markCompleted();

            Log::info('[FLOW_EXECUTOR] Session marked as completed — locked for ' . FlowSession::EXPIRY_MINUTES . ' minutes', [
                'session_id'   => $flowSession->id,
                'completed_at' => $flowSession->completed_at->toDateTimeString(),
                'expires_at'   => $flowSession->completed_at
                                    ->addMinutes(FlowSession::EXPIRY_MINUTES)
                                    ->toDateTimeString(),
            ]);
        }
    }

    /**
     * Read node config from root-level data (where frontend saves it).
     * Merges with nested 'config' sub-key as fallback.
     * 
     * ✅ CRITICAL FIX: Automatically set wait_for_response = true for send_message nodes
     */
    protected function getNodeConfig(FlowNode $node): array
    {
        $rawData = is_array($node->data) ? $node->data : [];
        $subConfig = isset($rawData['config']) && is_array($rawData['config'])
                     ? $rawData['config']
                     : [];
        
        // Also check node->config if it exists
        $nodeConfig = $node->config ?? [];
        
        $config = array_merge($nodeConfig, $subConfig, $rawData);
        
        // Set wait_for_response based on whether the node needs to capture user input
        $nodeType = $config['nodeType'] ?? $config['type'] ?? $node->type ?? '';
        
        if ($nodeType === 'send_message' && !isset($config['wait_for_response'])) {
            // Only pause and wait when node explicitly requests saving a response
            $config['wait_for_response'] = !empty($config['saveResponse']);
            Log::debug('[FLOW_EXECUTOR] Set wait_for_response for send_message node', [
                'node_id' => $node->reactflow_id,
                'node_label' => $node->data['label'] ?? 'Unknown',
                'saveResponse' => $config['saveResponse'] ?? false,
                'wait_for_response' => $config['wait_for_response']
            ]);
        }
        
        return $config;
    }

    protected function findNextNodeByHandleDefault($node, $edges, $nodes, $handle)
    {
        $edge = $edges->firstWhere(function ($edge) use ($node, $handle) {
            return $edge->source === $node->reactflow_id && $edge->source_handle === $handle;
        });

        return $edge ? ($nodes[$edge->target] ?? null) : null;
    }

    protected function findNextNodeDefault($node, $edges, $nodes, $handle = 'big')
    {
        return $this->findNextNodeByHandle($node, $edges, $nodes, $handle);
    }

    protected function checkCondition(array $condition, string $input): bool
    {
        $value = strtolower($condition['value'] ?? '');
        
        if (($condition['caseSensitive'] ?? false) !== true) {
            $input = strtolower($input);
        }

        switch ($condition['type']) {
            case 'text_contains':
                return str_contains($input, $value);

            case 'text_exact':
                return $input === $value;

            case 'text_starts':
                return str_starts_with($input, $value);

            case 'text_ends':
                return str_ends_with($input, $value);

            case 'number':
                // Operator-based numeric comparison (>=, <=, >, <, ==, !=)
                $numInput = is_numeric($input) ? (float)$input : 0;
                $numValue = is_numeric($condition['value'] ?? '') ? (float)$condition['value'] : 0;
                $operator = $condition['operator'] ?? '==';
                switch ($operator) {
                    case '>=': return $numInput >= $numValue;
                    case '<=': return $numInput <= $numValue;
                    case '>':  return $numInput > $numValue;
                    case '<':  return $numInput < $numValue;
                    case '!=': return $numInput != $numValue;
                    case '==':
                    case '=':
                    default:   return $numInput == $numValue;
                }

            case 'number_equals':
                return (float)$input === (float)$value;

            case 'number_gt':
                return (float)$input > (float)$value;

            case 'number_lt':
                return (float)$input < (float)$value;

            case 'number_between':
                if (is_array($value) && count($value) === 2) {
                    $min = (float)$value[0];
                    $max = (float)$value[1];
                    return (float)$input >= $min && (float)$input <= $max;
                }
                return false;
                
            default:
                Log::warning("[FLOW_EXECUTOR] Unimplemented condition type: {$condition['type']}");
                return false;
        }
    }

    protected function substituteContextVariables(string $query, array $context): string
    {
        return preg_replace_callback('/{{(.*?)}}/', function ($matches) use ($context) {
            $key = trim($matches[1]);
            return $context[$key] ?? '';
        }, $query);
    }

    protected function executeSQL($node, &$context = [])
    {
        Log::info('[FLOW_EXECUTOR] executeSQL - Starting', [
            'node_id' => $node->reactflow_id
        ]);

        $config = $this->getNodeConfig($node);

        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? '3306';
        $database = $config['dbName'] ?? null;
        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;
        $useSSL = $config['useSSL'] ?? false;
        $query = $config['sqlQuery'] ?? null;
        $mappings = $config['mappings'] ?? [];

        if (!$database || !$username || !$query) {
            Log::warning("[FLOW_EXECUTOR] Missing MySQL config for node {$node->id}", [
                'has_db' => $database ? 'YES' : 'NO',
                'has_user' => $username ? 'YES' : 'NO',
                'has_query' => $query ? 'YES' : 'NO'
            ]);
            return [];
        }

        try {
            $connectionName = 'dynamic_mysql_' . uniqid();

            config([
                "database.connections.{$connectionName}" => [
                    'driver' => 'mysql',
                    'host' => $host,
                    'port' => $port,
                    'database' => $database,
                    'username' => $username,
                    'password' => $password,
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_unicode_ci',
                    'prefix' => '',
                    'strict' => false,
                    'options' => $useSSL ? [
                        \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
                        \PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                    ] : [],
                ],
            ]);

            $conn = DB::connection($connectionName);

            $query = $this->substituteContextVariables($query, $context);
            
            Log::info('[FLOW_EXECUTOR] Executing SQL query', [
                'connection' => $connectionName,
                'query' => substr($query, 0, 500),
                'database' => $database
            ]);
            
            $results = $conn->select(DB::raw($query));

            Log::info('[FLOW_EXECUTOR] SQL executed successfully', [
                'rows' => count($results)
            ]);

            if (!empty($mappings) && isset($results[0])) {
                foreach ($mappings as $map) {
                    $var = $map['variableName'] ?? null;
                    $path = $map['responsePath'] ?? null;

                    if ($var && $path) {
                        $context[$var] = data_get($results, $path);
                        Log::info('[FLOW_EXECUTOR] Mapped SQL result to context', [
                            'variable' => $var,
                            'path' => $path,
                            'value' => substr(json_encode($context[$var]), 0, 200)
                        ]);
                    }
                }

                Log::info('[FLOW_EXECUTOR] Context updated from SQL', [
                    'context_keys' => array_keys($context)
                ]);
            }

            return $results;
        } catch (Exception $e) {
            Log::error("[FLOW_EXECUTOR] SQL execution failed", [
                'error' => $e->getMessage(),
                'query' => substr($query ?? '', 0, 500),
                'line' => $e->getLine()
            ]);
            return [];
        } finally {
            if (isset($connectionName)) {
                DB::disconnect($connectionName);
                config(["database.connections.{$connectionName}" => null]);
            }
        }
    }

    protected function executeHttpRequest($node, &$context)
    {
        Log::info('[FLOW_EXECUTOR] executeHttpRequest - Starting', [
            'node_id' => $node->reactflow_id
        ]);

        $config = $this->getNodeConfig($node);
        $method = strtoupper($config['method'] ?? 'GET');
        $url = $this->substituteContextVariables($config['url'] ?? '', $context);
        $headers = collect($config['headers'] ?? [])->pluck('value', 'key')->toArray();
        $variables = $config['variables'] ?? [];

        Log::info('[FLOW_EXECUTOR] Making HTTP request', [
            'method' => $method,
            'url' => $url,
            'headers' => array_keys($headers)
        ]);

        try {
            $response = Http::withHeaders($headers)->send($method, $url);
            $json = $response->json();

            Log::info('[FLOW_EXECUTOR] HTTP request success', [
                'url' => $url,
                'status' => $response->status()
            ]);

            foreach ($variables as $var) {
                $key = $var['key'] ?? null;
                $valuePath = $var['value'] ?? null;
                if ($key && $valuePath) {
                    $context[$key] = data_get($json, trim($valuePath, '{}'));
                    Log::info('[FLOW_EXECUTOR] Mapped HTTP response to context', [
                        'variable' => $key,
                        'path' => $valuePath
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error('[FLOW_EXECUTOR] HTTP request failed', [
                'url' => $url,
                'error' => $e->getMessage()
            ]);
        }
    }

    public function executeAgent($node, $context)
    {
        Log::info('[FLOW_EXECUTOR] executeAgent - Starting', [
            'node_id' => $node->reactflow_id
        ]);

        $config = $this->getNodeConfig($node);
        $agentid = $config['agentID'];
        $agentemail = $config['agentEmail'];

        $savedContactId = $context['contact_id'] ?? null;
        $savedMessageId = $context['message_id'] ?? null;
        
        Log::info('[FLOW_EXECUTOR] Looking up agent', [
            'agent_id' => $agentid,
            'agent_email' => $agentemail,
            'contact_id' => $savedContactId
        ]);
        
        try {
            $agentdata = Agents::where('id', $agentid)->where('email', $agentemail)->first();
            
            if (!$agentdata) {
                Log::warning('[FLOW_EXECUTOR] Agent not found', [
                    'agent_id' => $agentid,
                    'agent_email' => $agentemail
                ]);
                return;
            }
            
            Log::info('[FLOW_EXECUTOR] Agent found', [
                'agent_id' => $agentdata->id,
                'agent_name' => $agentdata->name,
                'agent_email' => $agentdata->email
            ]);
            
            ChatAssignments::firstOrCreate(
                ['contact_id' => $savedContactId, 'user_id' => $this->user->id],
                [
                    'contact_id' => $savedContactId,
                    'user_id'    => $this->user->id,
                    'assigned_to'=> $agentdata->id,
                ]
            );

            $context['from'] = $agentdata->mobile;

            Log::info('[FLOW_EXECUTOR] Agent assigned successfully', [
                'contact_id' => $savedContactId,
                'agent_id' => $agentdata->id
            ]);
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to execute agent', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
        }
    }

    /**
     * Send a message and update session
     */
    protected function sendMessage($node, $context, $flowSession = null)
    {
        Log::info('[FLOW_EXECUTOR] sendMessage - Starting', [
            'node_id' => $node->reactflow_id,
            'session_id' => $flowSession?->id
        ]);

        try {
            $config = $this->getNodeConfig($node);
                
            $text = $config['content'] ?? 'Default reply';
            $to = $context['from'];
            
            $variables = $flowSession ? $flowSession->getVariables() : [];
            $text = $this->replaceVariables($text, $variables);

            $savedContactId = $context['contact_id'] ?? null;
            $savedMessageId = $context['message_id'] ?? null;

            // Notify socket server about outgoing bot reply
            $socketPayload = [
                'chat_id' => $savedContactId,
                'message' => [
                    'text' => $text,
                    'sender' => 'agent',
                    'time' => now()->format('h:i A'),
                    'timestamp' => now()->toISOString(),
                ]
            ];

            $this->notifySocketServer(
                'chat.' . $savedContactId,
                'new_message', 
                $socketPayload
            );

            // Check if message already exists to avoid duplicates
            $existingMessage = Message::where('contact_id', $savedContactId)
                ->where('body', $text)
                ->where('direction', 'outgoing')
                ->where('created_at', '>', now()->subMinutes(1))
                ->first();
                
            if (!$existingMessage) {
                Message::create([
                    'contact_id' => $savedContactId,
                    'user_id' => $this->user->id,
                    'message_id' => $savedMessageId,
                    'body' => $text,
                    'direction' => 'outgoing',
                    'status' => 'sent',
                    'timestamp' => now(),
                    'mime_type' => null, 
                    'media_url' => null,
                ]);
                Log::info('[FLOW_EXECUTOR] Outgoing message saved to DB', [
                    'contact_id' => $savedContactId,
                    'message_text' => substr($text, 0, 100)
                ]);
            } else {
                Log::info('[FLOW_EXECUTOR] Duplicate message prevented', [
                    'contact_id' => $savedContactId,
                    'existing_message_id' => $existingMessage->id
                ]);
            }

            Log::info('[FLOW_EXECUTOR] Sending message via WhatsApp', [
                'to' => $to,
                'text' => substr($text, 0, 100),
                'session_id' => $flowSession?->id,
                'waits_for_response' => $config['wait_for_response'] ?? true
            ]);

            try {
                $msgType = $config['type'] ?? 'Simple text';
                $buttons = $config['buttons'] ?? [];

                if ($msgType === 'Button message' && !empty($buttons)) {
                    // Map {id, text} → {id, title}; WhatsApp allows max 3 reply buttons
                    $waButtons = array_slice(array_map(fn($b) => [
                        'id'    => $b['id'] ?? $b['text'] ?? 'btn',
                        'title' => substr($b['text'] ?? $b['title'] ?? '', 0, 20),
                    ], $buttons), 0, 3);
                    $this->whatsapp->sendButtons($to, $text, $waButtons);
                    Log::info('[FLOW_EXECUTOR] WhatsApp button message sent', [
                        'to' => $to,
                        'button_count' => count($waButtons)
                    ]);
                } else {
                    $this->whatsapp->sendText($to, $text);
                    Log::info('[FLOW_EXECUTOR] WhatsApp text message sent', [
                        'to' => $to,
                        'text_length' => strlen($text)
                    ]);
                }
            } catch (Exception $e) {
                Log::error('[FLOW_EXECUTOR] Failed to send WhatsApp message', [
                    'to' => $to, 
                    'error' => $e->getMessage()
                ]);
            }
            
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to send message', [
                'to' => $context['from'] ?? 'unknown',
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
        }
    }

    /**
     * Execute Response Saver node - saves user responses to variables
     */
    protected function executeResponseSaver($node, &$context, $flowSession)
    {
        Log::info('[FLOW_EXECUTOR] executeResponseSaver - Starting', [
            'node_id' => $node->reactflow_id,
            'session_id' => $flowSession?->id
        ]);

        try {
            if (!$flowSession) {
                Log::warning('[FLOW_EXECUTOR] No flow session provided for Response Saver');
                return;
            }

            $config = $this->getNodeConfig($node);
            $variables = $config['variables'] ?? [];
            
            if (empty($variables)) {
                Log::info('[FLOW_EXECUTOR] No variables to save in Response Saver');
                return;
            }

            $newVars = [];
            $messageBody = $context['message'] ?? '';
            
            Log::info('[FLOW_EXECUTOR] Saving response variables', [
                'variables_to_save' => count($variables),
                'message_body' => substr($messageBody, 0, 100)
            ]);
            
            foreach ($variables as $var) {
                $varName = $var['varName'] ?? $var['variableName'] ?? null;
                $responsePath = $var['responsePath'] ?? $var['path'] ?? null;
                
                if (!$varName) continue;
                
                if ($responsePath) {
                    $value = $this->extractFromMessageByPath($messageBody, $responsePath);
                } else {
                    $value = $messageBody;
                }
                
                if ($value !== null) {
                    $newVars[$varName] = $value;
                    Log::info('[FLOW_EXECUTOR] Saved response to variable', [
                        'variable' => $varName,
                        'value' => substr((string)$value, 0, 100)
                    ]);
                }
            }
            
            if (!empty($newVars)) {
                $flowSession->addVariables($newVars);
                Log::info('[FLOW_EXECUTOR] Response saved to session', [
                    'variables' => array_keys($newVars),
                    'session_id' => $flowSession->id
                ]);
            }
            
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to execute Response Saver', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
        }
    }

    /**
     * Helper method to extract value from message based on path
     */
    protected function extractFromMessageByPath(string $message, string $path)
    {
        return $this->variableParser->extractFromMessage($message, $path);
    }

    /**
     * Execute Disable Auto Reply node - pauses bot for specified time
     */
    protected function executeDisableAutoReply($node, &$context, $flowSession)
    {
        Log::info('[FLOW_EXECUTOR] executeDisableAutoReply - Starting', [
            'node_id' => $node->reactflow_id,
            'session_id' => $flowSession?->id
        ]);

        try {
            if (!$flowSession) {
                Log::warning('[FLOW_EXECUTOR] No flow session provided for Disable Auto Reply');
                return;
            }

            $config = $this->getNodeConfig($node);
            
            $hours = isset($config['hours']) ? intval($config['hours']) : 0;
            $minutes = isset($config['minutes']) ? intval($config['minutes']) : 0;
            
            if ($hours === 0 && $minutes === 0 && isset($config['delayvalue'])) {
                $totalSeconds = intval($config['delayvalue']);
                $hours = floor($totalSeconds / 3600);
                $minutes = floor(($totalSeconds % 3600) / 60);
            }
            
            $disableUntil = $this->addDurationToTimestamp($hours, $minutes);
            
            $flowSession->pushToKey('disableChat', [
                'node' => $node->toArray(),
                'timestamp' => $disableUntil,
                'hours' => $hours,
                'minutes' => $minutes,
                'disabled_at' => now()->toDateTimeString()
            ]);
            
            $disabledUntilFormatted = date('Y-m-d H:i:s', $disableUntil);
            
            Log::info('[FLOW_EXECUTOR] Auto-reply disabled', [
                'session_id' => $flowSession->id,
                'disabled_until' => $disabledUntilFormatted,
                'duration' => "{$hours}h {$minutes}m",
                'sender' => $context['from'] ?? 'unknown'
            ]);
            
            $config['send_confirmation'] = $config['send_confirmation'] ?? true;
            
            if ($config['send_confirmation']) {
                $confirmationMessage = $config['confirmation_message'] ?? 
                    "🟡 Auto-reply is paused for {$hours}h {$minutes}m. You'll be assisted by a human shortly.";
                
                try {
                    $this->whatsapp->sendText($context['from'], $confirmationMessage);
                    Log::info('[FLOW_EXECUTOR] Disable confirmation sent', ['to' => $context['from']]);
                } catch (Exception $e) {
                    Log::error('[FLOW_EXECUTOR] Failed to send disable confirmation', [
                        'error' => $e->getMessage()
                    ]);
                }
            }
            
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to execute Disable Auto Reply', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
        }
    }

    /**
     * Execute Spreadsheet node - writes data to Google Sheets
     */
    protected function executeSpreadsheet($node, &$context, $flowSession)
    {
        Log::info('[FLOW_EXECUTOR] executeSpreadsheet - Starting', [
            'node_id' => $node->reactflow_id,
            'session_id' => $flowSession?->id
        ]);

        try {
            $config = $this->getNodeConfig($node);
            
            $authUrl = $config['authUrl'] ?? null;
            $sheetName = $config['sheetName'] ?? null;
            $sheetId = $config['sheetId'] ?? null;
            $jsonData = $config['jsonData'] ?? [];
            
            if (!$authUrl || !$sheetName || !$sheetId) {
                Log::warning('[FLOW_EXECUTOR] Missing spreadsheet configuration', [
                    'has_auth_url' => !empty($authUrl),
                    'has_sheet_name' => !empty($sheetName),
                    'has_sheet_id' => !empty($sheetId)
                ]);
                return;
            }
            
            $variables = $flowSession ? $flowSession->getVariables() : [];
            $parsedData = $this->variableParser->parse($jsonData, $variables);
            
            Log::info('[FLOW_EXECUTOR] Writing to spreadsheet', [
                'sheet' => $sheetName,
                'spreadsheet_id' => $sheetId,
                'data' => json_encode($parsedData),
                'session_id' => $flowSession?->id
            ]);
            
            $result = $this->googleSheets->pushToSheet($authUrl, $sheetName, $sheetId, $parsedData);
            
            if ($result['success'] ?? false) {
                Log::info('[FLOW_EXECUTOR] Successfully wrote to spreadsheet', [
                    'cells_updated' => $result['updated_cells'] ?? 0
                ]);
                $context['spreadsheet_result'] = $result;
            } else {
                Log::error('[FLOW_EXECUTOR] Failed to write to spreadsheet', [
                    'message' => $result['message'] ?? 'Unknown error'
                ]);
            }
            
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to execute Spreadsheet node', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
        }
    }

    /**
     * Execute Email node - sends an email
     */
    protected function executeEmail($node, &$context, $flowSession)
    {
        Log::info('[FLOW_EXECUTOR] executeEmail - Starting', [
            'node_id' => $node->reactflow_id,
            'session_id' => $flowSession?->id
        ]);

        try {
            $config = $this->getNodeConfig($node);
            
            $variables = $flowSession ? $flowSession->getVariables() : [];
            
            $emailConfig = [
                'host' => $config['host'] ?? null,
                'port' => $config['port'] ?? null,
                'email' => $config['email'] ?? null,
                'pass' => $config['pass'] ?? null,
                'username' => $config['username'] ?? null,
                'from' => $config['from'] ?? null,
                'to' => $this->variableParser->parse($config['to'] ?? '', $variables),
                'subject' => $this->variableParser->parse($config['subject'] ?? '', $variables),
                'html' => $this->variableParser->parse($config['html'] ?? '', $variables),
                'security' => $config['security'] ?? 'tls',
                'useSSL' => $config['useSSL'] ?? false
            ];
            
            if (empty($emailConfig['to'])) {
                Log::warning('[FLOW_EXECUTOR] Email recipient (to) is empty after variable replacement');
                return;
            }
            
            if (empty($emailConfig['subject'])) {
                Log::warning('[FLOW_EXECUTOR] Email subject is empty after variable replacement');
                return;
            }
            
            if (empty($emailConfig['html'])) {
                Log::warning('[FLOW_EXECUTOR] Email content (html) is empty after variable replacement');
                return;
            }
            
            Log::info('[FLOW_EXECUTOR] Sending email from automation', [
                'to' => $emailConfig['to'],
                'subject' => $emailConfig['subject'],
                'session_id' => $flowSession?->id
            ]);
            
            $result = $this->emailService->send($emailConfig);
            
            if ($result['success']) {
                Log::info('[FLOW_EXECUTOR] Email sent successfully from automation');
                $context['email_result'] = $result;
            } else {
                Log::error('[FLOW_EXECUTOR] Failed to send email from automation', [
                    'message' => $result['message']
                ]);
            }
            
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to execute Email node', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
        }
    }

    /**
     * Execute AI Transfer node - hands off to AI
     */
    protected function executeAITransfer($node, &$context, $flowSession, $edges, $nodes)
    {
        Log::info('[FLOW_EXECUTOR] executeAITransfer - Starting', [
            'node_id' => $node->reactflow_id,
            'session_id' => $flowSession?->id
        ]);

        try {
            if (!$flowSession) {
                Log::warning('[FLOW_EXECUTOR] No flow session provided for AI Transfer');
                return;
            }

            $config = $this->getNodeConfig($node);
            
            $messageBody = $context['message'] ?? '';
            
            if (empty($messageBody)) {
                Log::warning('[FLOW_EXECUTOR] Empty message for AI Transfer');
                return;
            }

            if ($config['assignedToAi'] ?? false) {
                $flowSession->pushToKey('aiTransfer', [
                    'active' => true,
                    'node' => $node->toArray(),
                    'config' => $config,
                    'started_at' => now()->toDateTimeString()
                ]);

                Log::info('[FLOW_EXECUTOR] Chat assigned to AI', [
                    'session_id' => $flowSession->id,
                    'sender' => $context['from']
                ]);

                $contactId = $context['contact_id'] ?? null;
                
                if ($contactId) {
                    $messages = \App\Models\Message::where('contact_id', $contactId)
                        ->orderBy('created_at', 'desc')
                        ->limit($config['messageReferenceCount'] ?? 10)
                        ->get();
                    
                    Log::info('[FLOW_EXECUTOR] Fetching conversation history for AI', [
                        'contact_id' => $contactId,
                        'messages_count' => $messages->count()
                    ]);
                    
                    $conversation = $this->aiService->formatConversation(
                        $messages, 
                        $config['messageReferenceCount'] ?? 10
                    );
                    
                    if (!empty($config['systemPrompt'])) {
                        array_unshift($conversation, [
                            'role' => 'system',
                            'content' => $config['systemPrompt']
                        ]);
                        Log::info('[FLOW_EXECUTOR] Added system prompt to AI conversation');
                    }
                    
                    Log::info('[FLOW_EXECUTOR] Calling AI service', [
                        'model' => $config['model'] ?? 'default',
                        'temperature' => $config['temperature'] ?? 0.7,
                        'max_tokens' => $config['maxTokens'] ?? 500
                    ]);
                    
                    $aiResponse = $this->aiService->chat($conversation, [
                        'model' => $config['model'] ?? null,
                        'temperature' => $config['temperature'] ?? 0.7,
                        'max_tokens' => $config['maxTokens'] ?? 500,
                        'functions' => $config['functions'] ?? null
                    ]);
                    
                    Log::info('[FLOW_EXECUTOR] AI response received', [
                        'success' => $aiResponse['success'] ?? false,
                        'has_message' => isset($aiResponse['message']),
                        'has_function' => isset($aiResponse['function'])
                    ]);
                    
                    if ($aiResponse['success'] ?? false) {
                        
                        if (isset($aiResponse['message']) && !empty($aiResponse['message'])) {
                            $this->whatsapp->sendText($context['from'], $aiResponse['message']);
                            
                            Log::info('[FLOW_EXECUTOR] AI response sent', [
                                'to' => $context['from'],
                                'response_length' => strlen($aiResponse['message'])
                            ]);
                            
                            $flowSession->pushToKey('aiHistory', [
                                'timestamp' => now()->toDateTimeString(),
                                'response' => $aiResponse['message']
                            ]);
                        }
                        
                        if (isset($aiResponse['function'])) {
                            $functionName = $aiResponse['function']['name'] ?? null;
                            $functionId = $config['functionMapping'][$functionName] ?? null;
                            
                            if ($functionId) {
                                $nextNode = $this->findNextNodeByHandleDefault($node, $edges, $nodes, $functionId);
                                
                                if ($nextNode) {
                                    Log::info('[FLOW_EXECUTOR] AI function call, moving to node', [
                                        'function' => $functionName,
                                        'target_node' => $nextNode->reactflow_id
                                    ]);
                                    
                                    $flowSession->pushToKey('aiTransfer', [
                                        'active' => false,
                                        'last_node' => $node->toArray()
                                    ]);
                                    
                                    $flowSession->setCurrentNode($nextNode->toArray());
                                    $this->executeNode($nextNode, $nodes, $edges, $context, $flowSession);
                                    return;
                                }
                            }
                        }
                    } else {
                        $fallback = $config['fallbackMessage'] ?? 
                            "I'm having trouble connecting to AI right now. A human will assist you shortly.";
                        
                        $this->whatsapp->sendText($context['from'], $fallback);
                        
                        Log::warning('[FLOW_EXECUTOR] AI transfer failed, using fallback', [
                            'error' => $aiResponse['message'] ?? 'Unknown error'
                        ]);
                        
                        $flowSession->pushToKey('aiTransfer', [
                            'active' => false,
                            'failed' => true,
                            'error' => $aiResponse['message'] ?? 'Unknown error'
                        ]);
                    }
                }
                
                return;
                
            } else {
                $next = $this->findNextNode($node, $edges, $nodes);
                if ($next) {
                    $flowSession->setCurrentNode($next->toArray());
                    $this->executeNode($next, $nodes, $edges, $context, $flowSession);
                } else {
                    $this->handleEndOfFlow($node, $flowSession, $nodes);
                }
            }
            
        } catch (Exception $e) {
            Log::error('[FLOW_EXECUTOR] Failed to execute AI Transfer', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
            
            try {
                $fallback = $config['fallbackMessage'] ?? 
                    "An error occurred. A human will assist you shortly.";
                $this->whatsapp->sendText($context['from'], $fallback);
            } catch (Exception $inner) {
                // Ignore
            }
        }
    }
}