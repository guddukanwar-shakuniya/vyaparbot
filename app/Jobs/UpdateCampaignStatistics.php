<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Models\CampaignStatistic;
use Illuminate\Support\Facades\DB;

class UpdateCampaignStatistics implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(): void
    {
        $campaigns = DB::table('campaign_statistics')
            ->select(
                'id',
                'title as campaign_title',
                'status',
                'scheduled_at',
                'completed_at',
                DB::raw('COUNT(messages.id) as messages_sent'),
                DB::raw('SUM(CASE WHEN messages.status = "delivered" THEN 1 ELSE 0 END) as messages_delivered'),
                DB::raw('SUM(CASE WHEN messages.status = "failed" THEN 1 ELSE 0 END) as messages_failed')
            )
            ->leftJoin('messages', 'campaigns.id', '=', 'messages.campaign_id')
            ->groupBy('campaigns.id', 'campaigns.title', 'campaigns.status', 'campaigns.scheduled_at', 'campaigns.completed_at')
            ->get();

        foreach ($campaigns as $data) {
            CampaignStatistic::updateOrCreate(
                ['campaign_title' => $data->campaign_title],
                [
                    'status' => $data->status,
                    'scheduled_at' => $data->scheduled_at,
                    'completed_at' => $data->completed_at,
                    'messages_sent' => $data->messages_sent,
                    'messages_delivered' => $data->messages_delivered,
                    'messages_failed' => $data->messages_failed,
                ]
            );
        }

        logger('✅ Campaign statistics updated successfully.');
    }
}
