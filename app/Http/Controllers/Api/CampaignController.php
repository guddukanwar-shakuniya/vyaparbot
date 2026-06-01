<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CampaignStatistic;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class CampaignController extends Controller
{
    public function dashboardStats(Request $request)
    {
        try {
            Log::info('Campaign dashboard stats requested', [
                'headers' => $request->headers->all(),
                'input' => $request->all()
            ]);

            // Identify user
            $user = $this->getUser($request);

            if (!$user) {
                Log::warning('Unauthenticated access to campaign dashboard');
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthenticated or User not found'
                ], 401);
            }

            Log::info('User authenticated', ['user_id' => $user->id, 'email' => $user->email]);

            // Check if table exists to prevent SQL errors
            try {
                $tableExists = \Schema::hasTable('campaign_statistics');
                if (!$tableExists) {
                    Log::warning('campaign_statistics table does not exist');
                    
                    // Return empty data structure
                    return response()->json([
                        'status' => true,
                        'data' => [
                            'totals' => [
                                'total_campaigns' => 0,
                                'messages_sent' => 0,
                                'messages_delivered' => 0,
                                'messages_failed' => 0,
                            ],
                            'status_distribution' => [],
                            'last_30_days' => $this->getLast30DaysEmpty(),
                            'recent_campaigns' => [],
                        ]
                    ]);
                }
            } catch (\Exception $e) {
                Log::error('Error checking table existence', ['error' => $e->getMessage()]);
            }

            // Get counts with null checks
            $totalCampaigns = CampaignStatistic::where('user_id', $user->id)->count() ?? 0;
            $messagesSent = CampaignStatistic::where('user_id', $user->id)->sum('messages_sent') ?? 0;
            $messagesDelivered = CampaignStatistic::where('user_id', $user->id)->sum('messages_delivered') ?? 0;
            $messagesFailed = CampaignStatistic::where('user_id', $user->id)->sum('messages_failed') ?? 0;

            // Status distribution with null check
            $statusDistribution = [];
            try {
                $statusDistribution = CampaignStatistic::where('user_id', $user->id)
                    ->selectRaw('COALESCE(status, "Unknown") as status, COUNT(*) as count')
                    ->groupBy('status')
                    ->get()
                    ->map(function ($item) {
                        return [
                            'status' => $item->status ?? 'Unknown',
                            'count' => (int)($item->count ?? 0)
                        ];
                    });
            } catch (\Exception $e) {
                Log::error('Error fetching status distribution', ['error' => $e->getMessage()]);
                $statusDistribution = [];
            }

            // Message trends in the last 30 days
            $last30Days = [];
            try {
                $last30Days = CampaignStatistic::where('user_id', $user->id)
                    ->selectRaw('DATE(created_at) as date, COALESCE(SUM(messages_sent), 0) as total_sent')
                    ->where('created_at', '>=', Carbon::now()->subDays(30))
                    ->groupBy('date')
                    ->orderBy('date', 'asc')
                    ->get();
            } catch (\Exception $e) {
                Log::error('Error fetching last 30 days', ['error' => $e->getMessage()]);
                $last30Days = collect([]);
            }

            // Fill in missing dates with 0
            $filledLast30Days = [];
            for ($i = 29; $i >= 0; $i--) {
                $date = Carbon::now()->subDays($i)->format('Y-m-d');
                $found = $last30Days->firstWhere('date', $date);
                $filledLast30Days[] = [
                    'date' => $date,
                    'total_sent' => $found ? (int)$found->total_sent : 0
                ];
            }

            // Recent campaigns with proper field mapping
            $recentCampaigns = [];
            try {
                $recentCampaigns = CampaignStatistic::where('user_id', $user->id)
                    ->latest('created_at')
                    ->take(5)
                    ->get();

                $recentCampaigns = $recentCampaigns->map(function ($campaign) {
                    return [
                        'id' => (string)($campaign->id ?? uniqid()),
                        'campaign_title' => $campaign->campaign_title ?? 'Untitled Campaign',
                        'phonebook' => $campaign->phonebook ?? 'General',
                        'status' => $campaign->status ?? 'Pending',
                        'sent' => (int)($campaign->messages_sent ?? 0),
                        'delivered' => (int)($campaign->messages_delivered ?? 0),
                        'read' => (int)($campaign->messages_read ?? 0),
                        'failed' => (int)($campaign->messages_failed ?? 0),
                        'created_at' => $campaign->created_at ? $campaign->created_at->toIso8601String() : now()->toIso8601String(),
                    ];
                });
            } catch (\Exception $e) {
                Log::error('Error fetching recent campaigns', ['error' => $e->getMessage()]);
                $recentCampaigns = [];
            }

            Log::info('Campaign stats fetched successfully', [
                'user_id' => $user->id,
                'total_campaigns' => $totalCampaigns
            ]);

            return response()->json([
                'status' => true,
                'data' => [
                    'totals' => [
                        'total_campaigns' => (int)$totalCampaigns,
                        'messages_sent' => (int)$messagesSent,
                        'messages_delivered' => (int)$messagesDelivered,
                        'messages_failed' => (int)$messagesFailed,
                    ],
                    'status_distribution' => $statusDistribution,
                    'last_30_days' => $filledLast30Days,
                    'recent_campaigns' => $recentCampaigns,
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch campaign dashboard stats', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString()
            ]);

            // Return empty data structure instead of error to prevent UI breaking
            return response()->json([
                'status' => true,
                'data' => [
                    'totals' => [
                        'total_campaigns' => 0,
                        'messages_sent' => 0,
                        'messages_delivered' => 0,
                        'messages_failed' => 0,
                    ],
                    'status_distribution' => [],
                    'last_30_days' => $this->getLast30DaysEmpty(),
                    'recent_campaigns' => [],
                ]
            ]);
        }
    }

    /**
     * Generate empty last 30 days data
     */
    private function getLast30DaysEmpty()
    {
        $data = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = Carbon::now()->subDays($i)->format('Y-m-d');
            $data[] = [
                'date' => $date,
                'total_sent' => 0
            ];
        }
        return $data;
    }

    /**
     * Helper method to get authenticated user
     */
    private function getUser(Request $request)
    {
        // Try to get user from auth guard first
        if (auth()->check()) {
            return auth()->user();
        }

        // Try to get from header
        $email = $request->header('X-User-Email');
        if ($email) {
            return User::where('email', $email)->first();
        }

        // Try to get from input
        $email = $request->input('user_email');
        if ($email) {
            return User::where('email', $email)->first();
        }

        return null;
    }
}