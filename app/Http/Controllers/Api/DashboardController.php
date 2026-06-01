<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Agents;
use App\Models\Chatbot;
use App\Models\Contact;
use App\Models\AgentTask;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function stats(Request $request)
    {
        $email = $request->header('X-User-Email') ?? $request->input('user_email');

        if (!$email) {
            return response()->json(['message' => 'User email not provided.'], 400);
        }

        $user = User::where('email', $email)->with('plan')->first();

        if (!$user) {
            return response()->json(['message' => 'You must login first'], 404);
        }

        $userId = $user->id;

        // --- Core Counts ---
        $aiAgents = Agents::where('user_id', $userId)->count();

        $activeChats = Contact::where('user_id', $userId)
            ->whereHas('latestMessage', function ($q) {
                $q->where('created_at', '>=', Carbon::now()->subHours(24));
            })
            ->count();

        $completedTasks = AgentTask::whereHas('agent', function ($query) use ($userId) {
            $query->where('user_id', $userId);
        })->where('status', 'Completed')->count();

        $activeInstances = Chatbot::where('user_id', $userId)
            ->where('status', true)
            ->count();

        // --- Message Activity (Last 7 Days) ---
        $messageActivity = Message::select(
            DB::raw('DATE(created_at) as date'),
            DB::raw('count(*) as count')
        )
            ->where('user_id', $userId)
            ->where('created_at', '>=', Carbon::now()->subDays(7))
            ->groupBy('date')
            ->orderBy('date', 'ASC')
            ->get();

        $activityData = [];
        for ($i = 6; $i >= 0; $i--) {
            $date  = Carbon::now()->subDays($i)->format('Y-m-d');
            $found = $messageActivity->first(function ($item) use ($date) {
                return $item->date == $date;
            });

            $activityData[] = [
                'date'  => Carbon::parse($date)->format('M d'),
                'count' => $found ? $found->count : 0,
            ];
        }

        // --- Unread Messages Count ---
        $unreadMessages = Message::where('user_id', $userId)
            ->where('direction', 'incoming')
            ->where('status', '!=', 'read')
            ->count();

        // --- Active Chatbots List (Top 5) ---
        $activeChatbotsList = Chatbot::where('user_id', $userId)
            ->where('status', true)
            ->select('id', 'title', 'origin', 'status')
            ->limit(5)
            ->get()
            ->map(function ($chatbot) {
                return [
                    'id'               => $chatbot->id,
                    'name'             => $chatbot->title,
                    'trigger_keywords' => $chatbot->origin,
                    'status'           => $chatbot->status ? 'Active' : 'Inactive',
                ];
            });

        // --- Recent Conversations (Top 5 Contacts) ---
        $recentConversations = Contact::where('user_id', $userId)
            ->with(['latestMessage'])
            ->whereHas('latestMessage')
            ->get()
            ->sortByDesc(function ($contact) {
                return $contact->latestMessage ? $contact->latestMessage->created_at : null;
            })
            ->take(5)
            ->values()
            ->map(function ($contact) {
                return [
                    'id'           => $contact->id,
                    'name'         => $contact->name ?: $contact->phone_number,
                    'phone'        => $contact->phone_number,
                    'last_message' => $contact->latestMessage
                        ? substr($contact->latestMessage->body, 0, 40) . (strlen($contact->latestMessage->body) > 40 ? '...' : '')
                        : '',
                    'time'         => $contact->latestMessage
                        ? $contact->latestMessage->created_at->diffForHumans()
                        : '',
                    'direction'    => $contact->latestMessage ? $contact->latestMessage->direction : 'input',
                    'wa_id'        => $contact->wa_id,
                ];
            });

        // ------------------------------------------------------------------
        // Plan Expiry Notification
        // ------------------------------------------------------------------
        $planExpiryAlert = $this->getPlanExpiryAlert($user);

        return response()->json([
            'status' => true,
            'data'   => [
                'ai_agents'             => $aiAgents,
                'active_chats'          => $activeChats,
                'completed_tasks'       => $completedTasks,
                'active_instances'      => $activeInstances,
                'message_activity'      => $activityData,
                'unread_messages'       => $unreadMessages,
                'active_chatbots_list'  => $activeChatbotsList,
                'recent_conversations'  => $recentConversations,
                'plan_expiry_alert'     => $planExpiryAlert,   // NEW: null if no alert needed
            ],
        ]);
    }

    /**
     * Build a plan-expiry alert object for the dashboard.
     *
     * Returns null  → no alert needed (plan is fine or user has no plan).
     * Returns array → show an alert popup / banner on the frontend.
     *
     * Alert is triggered when plan_validity is within 5 days from now.
     */
    protected function getPlanExpiryAlert(User $user): ?array
    {
        if (!$user->plan_validity) {
            return null;
        }

        $validity = Carbon::parse($user->plan_validity);
        $now      = Carbon::now();

        if ($validity->isPast()) {
            // Plan has already expired
            return [
                'show'     => true,
                'type'     => 'expired',
                'days_left'=> 0,
                'message'  => 'Your subscription plan has expired. Please renew to continue services.',
                'severity' => 'danger',
            ];
        }

        $daysLeft = (int) $now->diffInDays($validity, false);

        // Only alert at 5, 2, or 1 day thresholds (inclusive ranges)
        if ($daysLeft > 5) {
            return null;
        }

        $severity = match (true) {
            $daysLeft <= 1 => 'danger',
            $daysLeft <= 2 => 'warning',
            default        => 'info',
        };

        $dayLabel = $daysLeft === 1 ? '1 day' : "{$daysLeft} days";

        return [
            'show'     => true,
            'type'     => 'expiring_soon',
            'days_left'=> $daysLeft,
            'message'  => "Your plan will expire in {$dayLabel}. Please renew to continue services.",
            'severity' => $severity,            // 'info' | 'warning' | 'danger'
            'expires_at'=> $validity->toDateTimeString(),
        ];
    }
}
