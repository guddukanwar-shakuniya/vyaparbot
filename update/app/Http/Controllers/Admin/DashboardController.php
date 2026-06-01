<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Agents;
use App\Models\AgentTask;
use App\Models\Message;
use App\Models\MetaKey;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function index()
    {
        // 1. Stats Counts
        $aiAgentsCount = Agents::count();
        
        // Active Chats: Unique contacts with messages in last 24 hours
        $activeChatsCount = Message::where('created_at', '>=', Carbon::now()->subHours(24))
            ->distinct('contact_id')
            ->count('contact_id');
            
        $completedTasksCount = AgentTask::where('status', 'completed')->count();
        
        $activeInstancesCount = MetaKey::count();

        // 2. User Growth Chart (Last 6 months)
        $userGrowth = User::select(
            DB::raw('count(id) as count'),
            DB::raw('DATE_FORMAT(created_at, "%Y-%m") as month')
        )
        ->where('created_at', '>=', Carbon::now()->subMonths(6))
        ->groupBy('month')
        ->orderBy('month')
        ->get();

        $growthLabels = [];
        $growthData = [];
        
        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()->subMonths($i);
            $monthKey = $date->format('Y-m');
            $growthLabels[] = $date->format('M');
            
            $record = $userGrowth->firstWhere('month', $monthKey);
            $growthData[] = $record ? $record->count : 0;
        }

        // 3. Message Types Chart
        $messageTypes = Message::select('type', DB::raw('count(*) as count'))
            ->whereNotNull('type')
            ->groupBy('type')
            ->get();
            
        $typeLabels = $messageTypes->pluck('type');
        $typeData = $messageTypes->pluck('count');

        return response()->json([
            'success' => true,
            'data' => [
                'stats' => [
                    'ai_agents' => $aiAgentsCount,
                    'active_chats' => $activeChatsCount,
                    'completed_tasks' => $completedTasksCount,
                    'active_instances' => $activeInstancesCount
                ],
                'charts' => [
                    'user_growth' => [
                        'labels' => $growthLabels,
                        'data' => $growthData
                    ],
                    'message_types' => [
                        'labels' => $typeLabels,
                        'data' => $typeData
                    ]
                ]
            ]
        ]);
    }
}
