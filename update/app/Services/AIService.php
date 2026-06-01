<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class AIService
{
    protected $provider;
    protected $apiKey;
    protected $model;

    public function __construct(string $provider = null)
    {
        $this->provider = $provider ?? config('automation.ai_provider', 'none');
        $this->apiKey = $this->getApiKey();
        $this->model = $this->getDefaultModel();
    }

    /**
     * Send a chat completion request to AI
     */
    public function chat(array $messages, array $config = []): array
    {
        if ($this->provider === 'none') {
            Log::warning('⚠️ AI provider not configured');
            return [
                'success' => false,
                'message' => 'AI provider not configured'
            ];
        }

        try {
            switch ($this->provider) {
                case 'openai':
                    return $this->chatWithOpenAI($messages, $config);
                case 'gemini':
                    return $this->chatWithGemini($messages, $config);
                case 'anthropic':
                    return $this->chatWithAnthropic($messages, $config);
                default:
                    return [
                        'success' => false,
                        'message' => "Unsupported AI provider: {$this->provider}"
                    ];
            }
        } catch (Exception $e) {
            Log::error('❌ AI chat failed', [
                'provider' => $this->provider,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'AI service error: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Chat with OpenAI (ChatGPT)
     */
    protected function chatWithOpenAI(array $messages, array $config): array
    {
        $model = $config['model'] ?? $this->model ?? 'gpt-3.5-turbo';
        $temperature = $config['temperature'] ?? 0.7;
        $maxTokens = $config['max_tokens'] ?? 500;
        
        // Check if functions are enabled
        $functions = $config['functions'] ?? null;
        
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens
        ];
        
        if ($functions) {
            $payload['functions'] = $functions;
        }
        
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type' => 'application/json'
        ])->timeout(60)->post('https://api.openai.com/v1/chat/completions', $payload);
        
        if (!$response->successful()) {
            Log::error('OpenAI API error', [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            
            return [
                'success' => false,
                'message' => 'OpenAI API error: ' . $response->body()
            ];
        }
        
        $data = $response->json();
        
        $result = [
            'success' => true,
            'message' => $data['choices'][0]['message']['content'] ?? null,
            'usage' => $data['usage'] ?? null,
            'model' => $data['model'] ?? $model
        ];
        
        // Check for function calls
        if (isset($data['choices'][0]['message']['function_call'])) {
            $result['function'] = $data['choices'][0]['message']['function_call'];
        }
        
        return $result;
    }

    /**
     * Chat with Google Gemini
     */
    protected function chatWithGemini(array $messages, array $config): array
    {
        $model = $config['model'] ?? $this->model ?? 'gemini-pro';
        $temperature = $config['temperature'] ?? 0.7;
        $maxTokens = $config['max_tokens'] ?? 500;
        
        // Convert messages to Gemini format
        $geminiMessages = [];
        foreach ($messages as $msg) {
            $role = $msg['role'] === 'assistant' ? 'model' : 'user';
            $geminiMessages[] = [
                'role' => $role,
                'parts' => [['text' => $msg['content']]]
            ];
        }
        
        $payload = [
            'contents' => $geminiMessages,
            'generationConfig' => [
                'temperature' => $temperature,
                'maxOutputTokens' => $maxTokens
            ]
        ];
        
        $response = Http::timeout(60)->post(
            "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$this->apiKey}",
            $payload
        );
        
        if (!$response->successful()) {
            Log::error('Gemini API error', [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            
            return [
                'success' => false,
                'message' => 'Gemini API error: ' . $response->body()
            ];
        }
        
        $data = $response->json();
        
        return [
            'success' => true,
            'message' => $data['candidates'][0]['content']['parts'][0]['text'] ?? null,
            'model' => $model
        ];
    }

    /**
     * Chat with Anthropic Claude
     */
    protected function chatWithAnthropic(array $messages, array $config): array
    {
        $model = $config['model'] ?? $this->model ?? 'claude-3-haiku-20240307';
        $temperature = $config['temperature'] ?? 0.7;
        $maxTokens = $config['max_tokens'] ?? 500;
        
        // Convert messages to Anthropic format
        $system = null;
        $anthropicMessages = [];
        
        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system = $msg['content'];
            } else {
                $anthropicMessages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content']
                ];
            }
        }
        
        $payload = [
            'model' => $model,
            'messages' => $anthropicMessages,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature
        ];
        
        if ($system) {
            $payload['system'] = $system;
        }
        
        $response = Http::withHeaders([
            'x-api-key' => $this->apiKey,
            'anthropic-version' => '2023-06-01',
            'Content-Type' => 'application/json'
        ])->timeout(60)->post('https://api.anthropic.com/v1/messages', $payload);
        
        if (!$response->successful()) {
            Log::error('Anthropic API error', [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            
            return [
                'success' => false,
                'message' => 'Anthropic API error: ' . $response->body()
            ];
        }
        
        $data = $response->json();
        
        return [
            'success' => true,
            'message' => $data['content'][0]['text'] ?? null,
            'model' => $model
        ];
    }

    /**
     * Generate text completion (simple prompt)
     */
    public function complete(string $prompt, array $config = []): array
    {
        $messages = [
            ['role' => 'user', 'content' => $prompt]
        ];
        
        return $this->chat($messages, $config);
    }

    /**
     * Get conversation history from messages
     */
    public function formatConversation($messages, int $limit = 10): array
    {
        $conversation = [];
        $count = 0;
        
        foreach ($messages as $msg) {
            if ($count >= $limit) break;
            
            $role = $msg->direction === 'incoming' ? 'user' : 'assistant';
            $conversation[] = [
                'role' => $role,
                'content' => $msg->body
            ];
            
            $count++;
        }
        
        return array_reverse($conversation); // Most recent last
    }

    /**
     * Get API key based on provider
     */
    protected function getApiKey(): ?string
    {
        switch ($this->provider) {
            case 'openai':
                return env('OPENAI_API_KEY');
            case 'gemini':
                return env('GEMINI_API_KEY');
            case 'anthropic':
                return env('ANTHROPIC_API_KEY');
            default:
                return null;
        }
    }

    /**
     * Get default model for provider
     */
    protected function getDefaultModel(): ?string
    {
        switch ($this->provider) {
            case 'openai':
                return 'gpt-3.5-turbo';
            case 'gemini':
                return 'gemini-pro';
            case 'anthropic':
                return 'claude-3-haiku-20240307';
            default:
                return null;
        }
    }
}