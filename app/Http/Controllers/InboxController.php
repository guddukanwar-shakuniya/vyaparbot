<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use App\Models\Contact;
use App\Models\ChatAssignments;
use App\Models\ChatLabel;
use App\Models\ChatNote;
use App\Models\User;
use App\Models\Agents;

class InboxController extends Controller
{
    public function getChats(Request $request)
    {
        // 🔍 LOG: Starting user fetch
        Log::info('[INBOX] getChats - Starting user fetch', [
            'user_email' => $request->user_email,
            'timestamp' => now()->toDateTimeString()
        ]);

        $user = User::where('email', $request->user_email)->first();
        
        // 🔍 LOG: User query result
        Log::info('[INBOX] User query result', [
            'email' => $request->user_email,
            'found' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id,
            'user_name' => $user?->name
        ]);

        if (!$user) {
            Log::warning('[INBOX] User not found in users table, checking agents table', [
                'email' => $request->user_email
            ]);
            
            $agent = Agents::where('email', $request->user_email)->first();
            
            // 🔍 LOG: Agent query result
            Log::info('[INBOX] Agent query result', [
                'email' => $request->user_email,
                'found' => $agent ? 'YES' : 'NO',
                'agent_id' => $agent?->id,
                'agent_name' => $agent?->name,
                'agent_user_id' => $agent?->user_id
            ]);
            
            if (!$agent) {
                Log::error('[INBOX] No user or agent found', [
                    'email' => $request->user_email
                ]);
                return response()->json(['success' => false, 'message' => 'Session expired. Please log in again.'], 401);
            }
            
            $user = User::where('id', $agent->user_id)->first();
            
            // 🔍 LOG: User found via agent
            Log::info('[INBOX] User found via agent', [
                'agent_id' => $agent->id,
                'user_id' => $user?->id,
                'user_email' => $user?->email
            ]);
        }

        // 🔍 LOG: Final user for contact fetch
        Log::info('[INBOX] Fetching contacts for user', [
            'user_id' => $user->id,
            'user_email' => $user->email
        ]);

        /*
         * ISSUE 2 FIX — Sort contacts by latest message timestamp DESC.
         *
         * Before: ->latest()
         *   Sorted by contacts.created_at — a contact created 3 months ago
         *   with a new message today stayed at the bottom.
         *
         * After: LEFT JOIN on messages, ORDER BY latest message created_at DESC
         *   Contacts with the most recent message activity always appear first.
         *   Contacts with no messages fall to the bottom (COALESCE returns 0).
         */
        $contacts = Contact::with([
                'latestMessage',
                // ISSUE 3 FIX — Order messages chronologically so they render
                // top-to-bottom in the correct order in the chat window.
                'messages' => fn($q) => $q->orderBy('created_at', 'asc'),
                'labels',
                'notes',
            ])
            ->where('contacts.user_id', $user->id)
            ->leftJoin(
                DB::raw('(SELECT contact_id, MAX(created_at) AS last_msg_at FROM messages GROUP BY contact_id) AS latest_msgs'),
                'contacts.id', '=', 'latest_msgs.contact_id'
            )
            ->orderByRaw('COALESCE(latest_msgs.last_msg_at, contacts.created_at) DESC')
            ->select('contacts.*')   // avoid column ambiguity
            ->get();

        // 🔍 LOG: Contacts fetched count
        Log::info('[INBOX] Contacts fetched', [
            'user_id' => $user->id,
            'contact_count' => $contacts->count()
        ]);

        $formatted = $contacts->map(function ($contact) {
            /*
             * ISSUE 3 FIX — Return ALL message fields needed by the frontend.
             *
             * Before: 'sender' was the only direction indicator, and 'timestamp'
             *         was missing — so bot/agent replies had no timestamp and the
             *         frontend could not distinguish direction correctly.
             *
             * After: includes both 'sender' AND 'timestamp' on every message.
             */

            // Find the last INCOMING message for the 24-hour response-window check
            $lastIncoming = $contact->messages
                ->where('direction', 'incoming')
                ->last();  // messages are now ordered asc, so last() is newest

            return [
                'id'                          => (string) $contact->id,
                'name'                        => $contact->name ?? 'Unknown',
                'phone'                       => $contact->phone_number ?? '',
                'active'                      => $contact->response_window_status === 'active',
                'note'                        => $contact->notes ?? '',
                'labels'                      => $contact->labels->pluck('name')->toArray(),
                'assignedTo'                  => $contact->latestAssignment->assigned_to ?? null,
                // Timestamp of last customer message — used for 24-h response window
                'lastCustomerMessageTimestamp'=> $lastIncoming
                    ? $lastIncoming->created_at->toISOString()
                    : null,
                'messages' => $contact->messages->map(fn($msg) => [
                    'text'       => $msg->body,
                    'image'      => $msg->media_url,
                    'message_id' => $msg->message_id,
                    'mime'       => $msg->mime_type,
                    // 'user' = customer (incoming), 'agent' = us / bot (outgoing)
                    'sender'     => $msg->direction === 'incoming' ? 'user' : 'agent',
                    // ISO timestamp so the frontend can show "2 min ago" etc.
                    'timestamp'  => $msg->created_at ? $msg->created_at->toISOString() : null,
                ]),
            ];
        });

        Log::info('[INBOX] getChats completed successfully', [
            'user_id' => $user->id,
            'formatted_count' => count($formatted)
        ]);

        return response()->json([
            'success' => true,
            'chats'   => $formatted,
        ]);
    }

    public function getChatDetails(Contact $contact)
    {
        Log::info('[INBOX] getChatDetails called', [
            'contact_id' => $contact->id
        ]);

        $contact->load([
            'messages' => fn($q) => $q->orderBy('created_at', 'asc'),
            'labels',
            'assignedAgent',
        ]);

        Log::info('[INBOX] Chat details loaded', [
            'contact_id' => $contact->id,
            'messages_count' => $contact->messages->count(),
            'labels_count' => $contact->labels->count()
        ]);

        return response()->json([
            'chat' => [
                'id'                  => $contact->id,
                'name'                => $contact->phonebookContact->name ?? 'Unknown Contact',
                'phone'               => $contact->phonebookContact->mobile ?? 'N/A',
                'responseWindowStatus'=> $contact->response_window_status,
                'assignedAgentName'   => $contact->assignedAgent->name ?? 'Unassigned',
                'currentLabels'       => $contact->labels->pluck('name'),
            ],
            'messages' => $contact->messages->map(fn($message) => [
                'id'         => $message->id,
                'content'    => $message->body,
                'isIncoming' => $message->direction === 'incoming',
                'timestamp'  => $message->created_at->toISOString(),
            ]),
        ]);
    }

    // -------------------------------------------------------------------------
    // WRITE OPERATIONS
    // -------------------------------------------------------------------------

    public function assignAgent(Request $request, $contactid)
    {
        Log::info('[INBOX] assignAgent called', [
            'contact_id' => $contactid,
            'user_email' => $request->user_email
        ]);

        $request->validate(['agent_id' => 'required|exists:agents,id']);

        $user = User::where('email', $request->user_email)->first();
        
        Log::info('[INBOX] assignAgent - User query', [
            'email' => $request->user_email,
            'found' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id
        ]);

        if (!$user) {
            Log::error('[INBOX] assignAgent - User not found', [
                'email' => $request->user_email
            ]);
            return response()->json(['status' => false, 'message' => 'Session expired. Please log in again.'], 401);
        }

        $agent = Agents::find($request->agent_id);
        
        Log::info('[INBOX] assignAgent - Agent found', [
            'agent_id' => $request->agent_id,
            'agent_name' => $agent?->name,
            'found' => $agent ? 'YES' : 'NO'
        ]);

        ChatAssignments::create([
            'contact_id'  => $contactid,
            'user_id'     => $user->id,
            'assigned_to' => $agent->id,
        ]);

        $currentPermissions       = $agent->permission ?? [];
        $chatIds                  = $currentPermissions['chat'] ?? [];
        if (!in_array($contactid, $chatIds)) {
            $chatIds[]                  = (int) $contactid;
            $currentPermissions['chat'] = $chatIds;
            $agent->permission          = $currentPermissions;
            $agent->save();
        }

        Log::info('[INBOX] assignAgent completed', [
            'contact_id' => $contactid,
            'agent_id' => $agent->id,
            'user_id' => $user->id
        ]);

        return response()->json([
            'message'           => "Chat assigned to {$agent->name} successfully!",
            'assignedAgentName' => $agent->name,
        ]);
    }

    public function saveNote(Request $request)
    {
        // 🔍 LOG: saveNote - user fetch start
        Log::info('[INBOX] saveNote - Starting', [
            'user_email' => $request->user_email,
            'contact_id' => $request->input('contact_id'),
            'action' => $request->input('action')
        ]);

        $request->validate([
            'contact_id' => 'required|string',
            'note'       => 'nullable|string',
            'action'     => 'nullable|string|in:delete',
        ]);

        $user = User::where('email', $request->user_email)->first();
        
        // 🔍 LOG: User query result for saveNote
        Log::info('[INBOX] saveNote - User query result', [
            'email' => $request->user_email,
            'found_in_users' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id
        ]);

        if (!$user) {
            Log::info('[INBOX] saveNote - User not found, checking agents');
            $agent = Agents::where('email', $request->user_email)->first();
            
            Log::info('[INBOX] saveNote - Agent query result', [
                'email' => $request->user_email,
                'found_in_agents' => $agent ? 'YES' : 'NO',
                'agent_id' => $agent?->id,
                'agent_user_id' => $agent?->user_id
            ]);
            
            if (!$agent) {
                Log::error('[INBOX] saveNote - No user or agent found', [
                    'email' => $request->user_email
                ]);
                return response()->json(['success' => false, 'message' => 'Session expired. Please log in again.'], 401);
            }
            $user = User::where('id', $agent->user_id)->first();
            Log::info('[INBOX] saveNote - User found via agent', ['user_id' => $user?->id]);
        }

        $plan = $user->plan;
        if ($plan && !$plan->chat_notes) {
            Log::warning('[INBOX] saveNote - Plan does not support chat notes', [
                'user_id' => $user->id,
                'plan_id' => $plan->id
            ]);
            return response()->json(['status' => false, 'message' => 'Your plan does not support chat notes.'], 403);
        }

        $contactId = $request->input('contact_id');
        $noteText  = $request->input('note');
        $action    = $request->input('action');

        if ($action === 'delete') {
            if (empty($noteText)) {
                return response()->json(['status' => false, 'message' => 'Note content required for deletion.'], 400);
            }

            $deleted = ChatNote::where('contact_id', $contactId)
                ->where('note', $noteText)
                ->where('user_id', $user->id)
                ->delete();

            $allNotes = ChatNote::where('contact_id', $contactId)->where('user_id', $user->id)->get();
            $formatted = $allNotes->map(fn($n) => [
                'contact_id' => (int) $n->contact_id,
                'user_id'    => (int) $n->user_id,
                'note'       => $n->note,
            ])->toArray();

            Log::info('[INBOX] saveNote - Note deleted', [
                'contact_id' => $contactId,
                'user_id' => $user->id,
                'deleted_count' => $deleted
            ]);

            return $deleted > 0
                ? response()->json(['status' => true,  'message' => 'Note deleted.', 'note' => $formatted])
                : response()->json(['status' => false, 'message' => 'Note not found.'], 404);
        }

        if (empty($noteText)) {
            return response()->json(['status' => false, 'message' => 'Note content cannot be empty.'], 400);
        }

        $chatNote = ChatNote::updateOrCreate(
            ['note' => $noteText],
            ['contact_id' => $contactId, 'user_id' => $user->id]
        );

        Log::info('[INBOX] saveNote completed', [
            'note_id' => $chatNote->id,
            'contact_id' => $contactId,
            'user_id' => $user->id
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Note saved.',
            'note'    => [
                'contact_id' => (int) $chatNote->contact_id,
                'user_id'    => (int) $chatNote->user_id,
                'note'       => $chatNote->note,
            ],
        ]);
    }

    public function applyLabel(Request $request, Contact $contact)
    {
        // 🔍 LOG: applyLabel - user fetch
        Log::info('[INBOX] applyLabel - Starting', [
            'user_email' => $request->user_email,
            'contact_id' => $contact->id,
            'label_names' => $request->label_names
        ]);

        $request->validate([
            'label_names'   => 'required|array',
            'label_names.*' => 'string|max:255',
        ]);

        $user = User::where('email', $request->user_email)->first();
        
        Log::info('[INBOX] applyLabel - User query', [
            'email' => $request->user_email,
            'found' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id
        ]);

        if (!$user) {
            $agent = Agents::where('email', $request->user_email)->first();
            Log::info('[INBOX] applyLabel - Agent query', [
                'email' => $request->user_email,
                'found' => $agent ? 'YES' : 'NO'
            ]);
            
            if (!$agent) {
                Log::error('[INBOX] applyLabel - User not found', [
                    'email' => $request->user_email
                ]);
                return response()->json(['success' => false, 'message' => 'Session expired. Please log in again.'], 401);
            }
            $user = User::where('id', $agent->user_id)->first();
            Log::info('[INBOX] applyLabel - User found via agent', ['user_id' => $user?->id]);
        }

        $plan = $user->plan;
        if ($plan && !$plan->allow_chat_tags) {
            Log::warning('[INBOX] applyLabel - Plan does not support chat labels', [
                'user_id' => $user->id,
                'plan_id' => $plan->id
            ]);
            return response()->json(['success' => false, 'message' => 'Your plan does not support chat labels.'], 403);
        }

        $colors   = ['#EF4444', '#3B82F6', '#F97316'];
        $labelIds = [];

        foreach ($request->label_names as $name) {
            $cleanName = trim($name);
            if (!$cleanName) continue;

            $label = ChatLabel::firstOrCreate(
                ['user_id' => $user->id, 'name' => $cleanName],
                ['color'   => $colors[array_rand($colors)]]
            );
            $labelIds[] = $label->id;
        }

        $contact->labels()->syncWithoutDetaching($labelIds);

        Log::info('[INBOX] applyLabel completed', [
            'user_id' => $user->id,
            'contact_id' => $contact->id,
            'labels_applied' => $labelIds
        ]);

        return response()->json([
            'message'       => 'Labels applied.',
            'currentLabels' => $contact->labels()->pluck('name'),
        ]);
    }

    public function removeLabel(Request $request, Contact $contact)
    {
        Log::info('[INBOX] removeLabel called', [
            'user_email' => $request->user_email,
            'contact_id' => $contact->id,
            'label_name' => $request->label_name
        ]);

        $validated = $request->validate(['label_name' => 'required|string|max:255']);

        $user = User::where('email', $request->user_email)->first();
        
        Log::info('[INBOX] removeLabel - User query', [
            'email' => $request->user_email,
            'found' => $user ? 'YES' : 'NO'
        ]);

        if (!$user) {
            Log::error('[INBOX] removeLabel - User not found', [
                'email' => $request->user_email
            ]);
            return response()->json(['success' => false, 'message' => 'Session expired. Please log in again.'], 401);
        }

        $labelName = trim($validated['label_name']);
        if (!$labelName) {
            return response()->json(['success' => false, 'message' => 'Invalid label name.'], 422);
        }

        $label = ChatLabel::where('user_id', $user->id)->where('name', $labelName)->first();
        if (!$label) {
            Log::warning('[INBOX] removeLabel - Label not found', [
                'user_id' => $user->id,
                'label_name' => $labelName
            ]);
            return response()->json(['success' => false, 'message' => 'Label not found.'], 404);
        }

        $contact->labels()->detach($label->id);

        Log::info('[INBOX] removeLabel completed', [
            'user_id' => $user->id,
            'contact_id' => $contact->id,
            'label_id' => $label->id
        ]);

        return response()->json([
            'message'       => 'Label removed.',
            'currentLabels' => $contact->labels()->pluck('name'),
        ]);
    }

    public function getAvailableAgents()
    {
        Log::info('[INBOX] getAvailableAgents called');
        
        $agents = User::select('id', 'name')->get();
        
        Log::info('[INBOX] getAvailableAgents - Agents fetched', [
            'count' => $agents->count()
        ]);
        
        return response()->json($agents);
    }

    public function getAvailableLabels()
    {
        Log::info('[INBOX] getAvailableLabels called');
        
        $labels = ChatLabel::select('id', 'name')->get();
        
        Log::info('[INBOX] getAvailableLabels - Labels fetched', [
            'count' => $labels->count()
        ]);
        
        return response()->json($labels);
    }
}