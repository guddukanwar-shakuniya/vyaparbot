<?php

namespace App\Jobs;

use App\Models\PhonebookContact;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class ProcessScheduledCampaign implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $campaign;

    /**
     * Create a new job instance.
     */
    public function __construct($campaign)
    {
        $this->campaign = $campaign;
    }

    /**
     * Execute the job.
     */
    public function handle(WhatsAppService $whatsapp)
    {
        try {
            $contacts = PhonebookContact::where('phonebook', $this->campaign->phonebook)->get();

            foreach ($contacts as $contact) {
                $params = [];

                // Collect dynamic vars
                for ($i = 1; $i <= 8; $i++) {
                    $varKey = "var{$i}";
                    if (!empty($contact->$varKey)) {
                        $params[] = $contact->$varKey;
                    }
                }

                // Fallback to static parameters
                $staticParams = json_decode($this->campaign->parameters ?? '[]', true);
                if (empty($params) && !empty($staticParams)) {
                    $params = $staticParams;
                }

                // Send message
                $whatsapp->sendTemplate(
                    $contact->mobile,
                    $this->campaign->template_name,
                    'en_US',
                    $params
                );
            }

            // Mark as sent
            DB::table('scheduled_campaigns')
                ->where('id', $this->campaign->id)
                ->update([
                    'status' => 'sent',
                    'updated_at' => Carbon::now()
                ]);

        } catch (\Throwable $th) {
            Log::error("Failed to process campaign ID {$this->campaign->id}: " . $th->getMessage());
        }
    }
}
