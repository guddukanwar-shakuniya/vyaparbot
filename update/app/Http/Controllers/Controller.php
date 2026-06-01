<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    /**
     * Send an event to the Node.js Socket.IO server.
     *
     * @param string $channel The channel/room name (e.g., 'chat.123')
     * @param string $event   The event name (e.g., 'new_message')
     * @param mixed  $data    The data to broadcast
     * @return void
     */
    protected function notifySocketServer($channel, $event, $data)
    {
        try {
            // Use internal HTTP port 6112 to avoid SSL issues
            $url = 'http://127.0.0.1:6112/emit-event';

            Http::post($url, [
                'channel' => $channel,
                'event'   => $event,
                'data'    => $data,
            ]);
        } catch (\Exception $e) {
            // Log the error but don't fail the request
            Log::error("Failed to notify socket server: " . $e->getMessage());
        }
    }
}