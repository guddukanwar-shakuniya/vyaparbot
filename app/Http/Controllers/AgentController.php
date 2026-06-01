<?php

namespace App\Http\Controllers;

use App\Models\Agents;
use App\Models\AgentTask;
use App\Models\User;
use App\Models\ChatAssignments;
use App\Models\Contact;
use App\Models\Message;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AgentController extends Controller
{
    // ------------------------------------------------------
    // LIST ALL AGENTS FOR LOGGED-IN USER
    // ------------------------------------------------------
    public function index(Request $request)
    {
        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        $agents = Agents::where('user_id', $user->id)->latest()->get();

        $formatted = $agents->map(function ($ag) {
            return [
                'id'        => $ag->id,
                'name'      => $ag->name,
                'email'     => $ag->email,
                'mobile'    => $ag->mobile,
                'comments'  => $ag->comments,
                'is_active' => $ag->is_active === '1', // convert enum -> bool
                'permission'=> $ag->permission ?? [],
            ];
        });

        return response()->json(['success' => true, 'agents' => $formatted]);
    }

    // ------------------------------------------------------
    // SHOW AGENT
    // ------------------------------------------------------
    public function show($id)
    {
        $agent = Agents::find($id);

        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        return response()->json([
            'success' => true,
            'agent' => $agent
        ]);
    }

    // ------------------------------------------------------
    // CREATE AGENT
    // ------------------------------------------------------
    public function store(Request $request)
    {
        $request->validate([
            'email'      => 'required|email',
            'name'       => 'required|string|max:255',
            'mobile'     => 'required|string|max:20',
            'password'   => 'required|string|max:20',
            'comments'   => 'nullable|string',
            'is_active'  => 'nullable|boolean',
            'permission' => 'nullable|array',
        ]);

        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        if (!$user->plan) {
            return response()->json([
                'success' => false,
                'message' => 'No active subscription plan found. Please upgrade your plan.',
            ], 403);
        }

        if (!$user->canAddAgent()) {
             return response()->json(['success' => false, 'message' => 'Agent limit reached for your subscription plan.'], 403);
        }

        // ensure unique agent email for same user
        if (Agents::where('user_id', $user->id)->where('email', $request->email)->exists()) {
            return response()->json(['success' => false, 'message' => 'dddAgent email already exists - '.$request->email], 422);
        }

        $agent = Agents::create([
            'user_id'    => $user->id,
            'email'      => $request->email,
            'name'       => $request->name,
            'mobile'     => $request->mobile,
            'password'   => $request->password,
            'comments'   => $request->comments,
            'is_active'  => $request->is_active ? '1' : '0',
            'permission' => $request->permission ?? [],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Agent added successfully',
            'agent'   => $agent
        ]);
    }

    // ------------------------------------------------------
    // UPDATE AGENT
    // ------------------------------------------------------
    public function update(Request $request, $id)
    {

        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        // Ownership check: ensure the agent belongs to the requesting user
        $agent = Agents::where('id', $id)->where('user_id', $user->id)->first();
        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        $request->validate([
            'email'      => 'email|unique:agents,email,' . $agent->id,
            'name'       => 'string|max:255',
            'mobile'     => 'string|max:20',
            'comments'   => 'nullable|string',
            'is_active'  => 'nullable|boolean',
            'permission' => 'nullable|array',
        ]);

        $agent->update([
            'email'      => $request->email,
            'name'       => $request->name,
            'mobile'     => $request->mobile,
            'comments'   => $request->comments,
            'is_active'  => $request->is_active ? '1' : '0',
            'permission' => $request->permission ?? $agent->permission,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Agent updated',
            'agent'   => $agent
        ]);
    }

    // ------------------------------------------------------
    // DELETE AGENT
    // ------------------------------------------------------
    public function destroy(Request $request, $id)
    {
        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        $agent = Agents::where('id', $id)->where('user_id', $user->id)->first();

        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        $agent->delete();

        return response()->json(['success' => true, 'message' => 'Agent deleted']);
    }

    // ------------------------------------------------------
    // TOGGLE ACTIVE (ENUM '1' / '0')
    // ------------------------------------------------------
    public function toggleActive(Request $request, $id)
    {
        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        $agent = Agents::where('id', $id)->where('user_id', $user->id)->first();

        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        $newStatus = $agent->is_active === '1' ? '0' : '1';

        $agent->update(['is_active' => $newStatus]);

        return response()->json([
            'success' => true,
            'is_active' => $newStatus
        ]);
    }

    /* agent chat */
    public function getAgentChats(Request $request)
    {

        $agent = Agents::where('email', $request->user_email)
        ->first();
        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        // 1. Get permission chat IDs
        $permissionChatIds = $agent->permission['chat'] ?? [];

        // 2. Get assigned chat IDs
        $assignedChatIds = ChatAssignments::where('assigned_to', $agent->id)
                            ->pluck('contact_id')
                            ->toArray();

        // 3. Merge unique chat IDs
        $chatIds = array_unique(array_merge($permissionChatIds, $assignedChatIds));

        if (empty($chatIds)) {
            return response()->json(['success' => true, 'chats' => []]);
        }

        // 4. Fetch chats
        $contacts = Contact::with(['latestMessage', 'messages', 'labels', 'notes', 'latestAssignment'])
                        ->whereIn('id', $chatIds)
                        ->latest()
                        ->get();

        $formatted = $contacts->map(function ($contact) {
            return [
                'id' => (string)$contact->id,
                'name' => $contact->name ?? 'Unknown',
                'phone' => $contact->phone_number ?? '',
                'active' => $contact->response_window_status === 'active',
                'note' => $contact->notes ?? '',
                'labels' => $contact->labels->pluck('name')->toArray() ?? [],
                'assignedTo' => $contact->latestAssignment->assigned_to ?? null,
                'messages' => $contact->messages->map(fn($msg) => [
                    'text' => $msg->body,
                    'image' => $msg->media_url,
                    'message_id' => $msg->message_id,
                    'mime' => $msg->mime_type,
                    'sender' => $msg->direction === 'incoming' ? 'user' : 'agent',
                ]),
            ];
        });

        return response()->json([
            'success' => true,
            'chats' => $formatted,
        ]);
    }
    /* agent chat */

    public function checkAvailability(Request $request)
    {
        if(!$request->id){
            return response()->json([
                'available' => false
            ]);
        }

        $agent = Agents::where('id', $request->id)
                    ->where('is_active', '1')      // Optional: Only active agents
                    ->first();

        return response()->json([
            'available' => $agent ? true : false
        ]);
    }

    /* dashboard */
    public function getAgentTasks(Request $request)
    {
        $agent = Agents::where('email', $request->user_email)->first();
        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        // Fetch agent tasks + comments relation
        $tasks = AgentTask::with(['comments', 'creator'])
                    ->where('agent_id', $agent->id)
                    ->orderBy('id', 'desc')
                    ->get();

        // Counters
        $total = $tasks->count();
        $pending = $tasks->where('status', 'pending')->count();
        $completed = $tasks->where('status', 'completed')->count();

        // Format output
        $formatted = $tasks->map(function ($task) {
            $progress = $task->status === 'completed' ? 100 : 0;

            return [
                'task_id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'status' => $task->status,
                'progress' => $progress,
                'priority' => $task->priority ?? null,    // optional if you add column
                'completed_on' => $task->completed_at ? $task->completed_at->format('Y-m-d H:i:s') : null,

                // Comments
                'comments' => $task->comments->map(fn ($c) => [
                    'comment_id' => $c->id,
                    'task_id' => $c->task_id,
                    'agent_id' => $c->agent_id,
                    'comment' => $c->comment,
                    'created_at' => $c->created_at->format('Y-m-d H:i A'),
                ]),

                'last_comment' => $task->comments->last()->comment ?? null,

                'created_by' => [
                    'id' => $task->creator->id,
                    'name' => $task->creator->name,
                ],
            ];
        });

        return response()->json([
            'success' => true,
            'counts' => [
                'total' => $total,
                'pending' => $pending,
                'completed' => $completed,
            ],
            'tasks' => $formatted,
        ]);
    }
    /* dashboard */


    // ------------------------------------------------------
    // GENERATE AGENT REPORT
    // ------------------------------------------------------
    public function generateReport(Request $request)
    {
        $request->validate([
            'agent_id' => 'required|integer',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $agentId = $request->input('agent_id');
        $startDate = Carbon::parse($request->input('start_date'))->startOfDay();
        $endDate = Carbon::parse($request->input('end_date'))->endOfDay();

        $agent = Agents::find($agentId);
        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        // 1. TASKS STATISTICS
        // --------------------------------------------------
        $tasksQuery = AgentTask::where('agent_id', $agentId)
            ->whereBetween('created_at', [$startDate, $endDate]);

        $totalTasks = $tasksQuery->count();
        $completedTasks = (clone $tasksQuery)->where('status', 'completed')->count();
        $pendingTasks = (clone $tasksQuery)->where('status', 'pending')->count();

        $completionRate = $totalTasks > 0 ? round(($completedTasks / $totalTasks) * 100, 2) : 0;

        // 2. CHAT ASSIGNMENTS (Workload)
        // --------------------------------------------------
        // Get contact IDs assigned to this agent within the date range
        $assignedChatIds = ChatAssignments::where('assigned_to', $agentId)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->pluck('contact_id')
            ->unique();

        $totalChatsAssigned = $assignedChatIds->count();

        // 3. MESSAGES METRICS (Volume & Response Time)
        // --------------------------------------------------
        // We consider messages for contacts that were assigned to the agent.
        // To be broad, we include any contact ever assigned to this agent.
        // This might be broad, but safer than missing data.
        $allAgentContactIds = ChatAssignments::where('assigned_to', $agentId)
            ->pluck('contact_id')
            ->unique();

        $messagesQuery = Message::whereIn('contact_id', $allAgentContactIds)
            ->whereBetween('created_at', [$startDate, $endDate]);

        $incomingCount = (clone $messagesQuery)->where('direction', 'incoming')->count();
        $outgoingCount = (clone $messagesQuery)->where('direction', 'outgoing')->count();

        // Response Time Calculation
        // We fetch messages to calculate the delay between incoming and the next outgoing message.
        $chatMessages = Message::whereIn('contact_id', $allAgentContactIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->select('contact_id', 'direction', 'created_at')
            ->orderBy('contact_id')
            ->orderBy('created_at')
            ->get();

        $totalResponseTime = 0;
        $responseCount = 0;

        $groupedMessages = $chatMessages->groupBy('contact_id');

        foreach ($groupedMessages as $contactId => $msgs) {
            $lastIncomingTime = null;

            foreach ($msgs as $msg) {
                if ($msg->direction === 'incoming') {
                    $lastIncomingTime = $msg->created_at;
                } elseif ($msg->direction === 'outgoing' && $lastIncomingTime) {
                    $seconds = $msg->created_at->diffInSeconds($lastIncomingTime);
                    $totalResponseTime += $seconds;
                    $responseCount++;
                    $lastIncomingTime = null; // Reset
                }
            }
        }

        $avgResponseTimeSeconds = $responseCount > 0 ? round($totalResponseTime / $responseCount) : 0;
        $avgResponseTime = gmdate("H:i:s", $avgResponseTimeSeconds);

        // 4. CONVERSATIONS LIST (Optional Detailed View)
        // --------------------------------------------------
        $conversations = Contact::whereIn('id', $assignedChatIds)
            ->withCount(['messages as total_messages' => function($q) use ($startDate, $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate]);
            }])
            ->get()
            ->map(function($contact) {
                return [
                    'contact_id' => $contact->id,
                    'name' => $contact->name ?? $contact->phone_number,
                    'status' => $contact->response_window_status,
                    'message_count' => $contact->total_messages,
                ];
            });

        return response()->json([
            'success' => true,
            'report' => [
                'agent' => [
                    'name' => $agent->name,
                    'email' => $agent->email,
                ],
                'period' => [
                    'start' => $startDate->toDateString(),
                    'end' => $endDate->toDateString(),
                ],
                'tasks' => [
                    'total' => $totalTasks,
                    'completed' => $completedTasks,
                    'pending' => $pendingTasks,
                    'completion_rate' => $completionRate,
                ],
                'chats' => [
                    'assigned_count' => $totalChatsAssigned,
                    'active_now' => Agents::whereIn('id', $allAgentContactIds)->count(),
                ],
                'messages' => [
                    'incoming' => $incomingCount,
                    'outgoing' => $outgoingCount,
                    'total' => $incomingCount + $outgoingCount,
                    'avg_response_time' => $avgResponseTime,
                ],
                'conversations' => $conversations
            ]
        ]);
    }

}
