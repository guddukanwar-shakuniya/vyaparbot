<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use GuzzleHttp\Client;

class GeminiController extends Controller
{
    protected $apiKey = 'AIzaSyAa6odB90dDiaApd9gSk0454bZ6FwgIN8I';

    public function generateText(Request $request){
        $prompt = trim((string)$request->prompt);
        
        $client = new Client([
            'base_uri' => 'https://generativelanguage.googleapis.com/v1beta/',
        ]);

        try {
            
            $response = $client->post("models/gemini-2.5-flash:generateContent?key={$this->apiKey}", [
                'json' => [
                    'contents' => [
                        ['parts' => [['text' => $prompt]]]
                    ]
                ]
            ]);

            $data = json_decode($response->getBody(), true);
            $generated_text = $data['candidates'][0]['content']['parts'][0]['text'];
            return response()->json([
                'status' => true,
                'message' => 'Text generated.',
                'data' => $generated_text,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Error: '.$e->getMessage()
            ], 200);
        }
    }

    public function generateImage(Request $request){
        $prompt = trim((string)$request->prompt);

        $client = new Client([
            'base_uri' => 'https://generativelanguage.googleapis.com/v1beta/',
        ]);

        $response = $client->post("models/imagen-3.0:generateImage?key={$this->apiKey}", [
            'json' => [
                'prompt' => ['text' => $prompt]
            ],
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ]);

        $data = json_decode($response->getBody(), true);

        if (isset($data['image']['base64Data'])) {
            $imageData = $data['image']['base64Data'];
            echo "<h3>Generated Image:</h3>";
            echo "<img src='data:image/png;base64,{$imageData}' alt='Generated Image' />";
        } else {
            echo "<pre>";
            print_r($data);
            echo "</pre>";
        }
    }
}
