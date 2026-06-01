<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\MetaKey;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Models\WhatsappMedia;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class WhatsAppService
{
    protected $baseUrl;
    protected $token;
    protected $businessAccountId;
    protected $whatsappbusinessAccountId;
    protected $phoneNumberId;
    protected $appId;

    public function __construct($user = null)
    {
        $this->baseUrl = config('whatsapp.base_url');
        $this->token = config('whatsapp.token');
        $this->businessAccountId = config('whatsapp.business_account_id');
        $this->whatsappbusinessAccountId = config('whatsapp.whatsapp_business_AccountId');
        $this->phoneNumberId = config('whatsapp.phone_number_id');
        $this->appId = config('whatsapp.app_id');

        // If user passed in constructor, load credentials immediately
        if ($user) {
            $metaKey = MetaKey::where('user_id', $user->id)->first();
            if ($metaKey) {
                $this->token = $metaKey->meta_access_token ?? $this->token;
                $this->businessAccountId = $metaKey->business_account_id ?? $this->businessAccountId;
                $this->whatsappbusinessAccountId = $metaKey->whatsapp_business_account_id ?? $this->whatsappbusinessAccountId;
                $this->phoneNumberId = $metaKey->whatsapp_phone_id ?? $this->phoneNumberId;
                $this->appId = $metaKey->app_id ?? $this->appId;
            }
        }
    }

    public function loadCredentialsFromEmail(?string $email = null)
    {
        if (!$email) {
            $user = auth()->user();
        } else {
            $user = User::where('email', $email)->first();
        }

        if ($user) {
            $metaKey = MetaKey::where('user_id', $user->id)->first();
            if ($metaKey) {
                $this->token = $metaKey->meta_access_token ?? $this->token;
                $this->businessAccountId = $metaKey->business_account_id ?? $this->businessAccountId;
                $this->whatsappbusinessAccountId = $metaKey->whatsapp_business_account_id ?? $this->whatsappbusinessAccountId;
                $this->phoneNumberId = $metaKey->whatsapp_phone_id ?? $this->phoneNumberId;
                $this->appId = $metaKey->app_id ?? $this->appId;
            }
        }

        return $this;
    }

    protected function sendRequest($endpoint, $payload)
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/' . $endpoint;
        $response = Http::withToken($this->token)->post($url, $payload);

        if ($response->failed()) {
            throw new \Exception('WhatsApp API Error: ' . $response->body());
        }

        return $response->json();
    }

    // ✅ 1. Send Text Message
    public function sendText($to, $message, $replyToMessageId = null)
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => $message],
        ];

        if ($replyToMessageId) {
            $payload['context'] = ['message_id' => $replyToMessageId];
        }

        return $this->sendRequest('messages', $payload);
    }

    /**
     * ✅ 2. Send Media (image / video / audio / document)
     *
     * FIX: WhatsApp API requires either:
     *   (a) A publicly accessible HTTPS URL (no redirects, no auth), OR
     *   (b) A WhatsApp media ID obtained by uploading to their API first.
     *
     * Using option (b) — upload binary to WA first, then send by ID.
     * This avoids the "#100 Param image.link is not a valid URI" error
     * that occurs when the URL isn't publicly reachable by Meta's servers
     * (e.g. localhost, self-signed cert, or server behind NAT).
     *
     * If upload fails, falls back to sending by URL (works on production
     * when APP_URL is publicly accessible).
     */
    public function sendMedia($to, $mediaUrl, $type = 'image', $caption = null, $replyToMessageId = null)
    {
        // Try to upload the file first and send by media ID
        try {
            $mediaId = $this->uploadMediaFromPublicUrl($mediaUrl, $type);
            if ($mediaId) {
                return $this->sendMediaById($to, $mediaId, $type, $caption, $replyToMessageId);
            }
        } catch (\Exception $e) {
            Log::warning('⚠️ Media upload failed, falling back to URL send: ' . $e->getMessage());
        }

        // Fallback: send by URL (works when APP_URL is publicly accessible)
        // NOTE: WhatsApp does NOT allow caption on audio messages
        $mediaPayload = ['link' => $mediaUrl];
        if ($caption && in_array($type, ['image', 'video', 'document'])) {
            $mediaPayload['caption'] = $caption;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => $type,
            $type => $mediaPayload,
        ];

        if ($replyToMessageId) {
            $payload['context'] = ['message_id' => $replyToMessageId];
        }

        return $this->sendRequest('messages', $payload);
    }

    /**
     * Send media by WhatsApp media ID (preferred method).
     */
    public function sendMediaById($to, $mediaId, $type = 'image', $caption = null, $replyToMessageId = null)
    {
        $mediaPayload = ['id' => $mediaId];
        if ($caption && in_array($type, ['image', 'video', 'document'])) {
            $mediaPayload['caption'] = $caption;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => $type,
            $type => $mediaPayload,
        ];

        if ($replyToMessageId) {
            $payload['context'] = ['message_id' => $replyToMessageId];
        }

        return $this->sendRequest('messages', $payload);
    }

    /**
     * Upload a file from a public URL to WhatsApp and return the media ID.
     */
    public function uploadMediaFromPublicUrl(string $url, string $type = 'image'): ?string
    {
        $fileResponse = Http::timeout(30)->get($url);
        if (!$fileResponse->successful()) {
            throw new \Exception("Failed to download file from URL: {$url}");
        }

        $binary   = $fileResponse->body();
        $mimeType = $fileResponse->header('Content-Type') ?: $this->typeToMime($type);

        // Strip any charset suffix from content-type (e.g. "image/jpeg; charset=binary")
        $mimeType = explode(';', $mimeType)[0];

        $ext      = $this->mimeToExtension($mimeType);
        $fileName = 'upload_' . time() . '.' . $ext;

        $uploadUrl = $this->baseUrl . "{$this->phoneNumberId}/media";
        $response = Http::withToken($this->token)
            ->attach('file', $binary, $fileName, ['Content-Type' => $mimeType])
            ->post($uploadUrl, ['messaging_product' => 'whatsapp']);

        if (!$response->successful()) {
            throw new \Exception("WhatsApp media upload failed: " . $response->body());
        }

        return $response->json('id');
    }

    /**
     * Upload raw binary data (from base64-decoded file) to WhatsApp.
     * Returns WhatsApp media ID.
     */
    public function uploadMediaBinary(string $binary, string $mimeType, string $fileName): string
    {
        $uploadUrl = $this->baseUrl . "{$this->phoneNumberId}/media";

        $response = Http::timeout(120)
            ->withToken($this->token)
            ->attach('file', $binary, $fileName, ['Content-Type' => $mimeType])
            ->post($uploadUrl, ['messaging_product' => 'whatsapp']);

        if (!$response->successful()) {
            throw new \Exception("WhatsApp media upload failed: " . $response->body());
        }

        $mediaId = $response->json('id');
        if (!$mediaId) {
            throw new \Exception("WhatsApp media upload returned no ID. Body: " . $response->body());
        }

        return $mediaId;
    }

    protected function typeToMime(string $type): string
    {
        return [
            'image'    => 'image/jpeg',
            'video'    => 'video/mp4',
            'audio'    => 'audio/mpeg',
            'document' => 'application/pdf',
        ][$type] ?? 'application/octet-stream';
    }

    protected function mimeToExtension(string $mimeType): string
    {
        $map = [
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'image/gif'       => 'gif',
            'image/webp'      => 'webp',
            'video/mp4'       => 'mp4',
            'video/3gpp'      => '3gp',
            'audio/mpeg'      => 'mp3',
            'audio/ogg'       => 'ogg',
            'audio/aac'       => 'aac',
            'audio/opus'      => 'opus',
            'application/pdf' => 'pdf',
        ];
        return $map[$mimeType] ?? 'bin';
    }

    // ✅ 3. Send Document
    public function sendDocument($to, $docUrl, $filename)
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'document',
            'document' => [
                'link' => $docUrl,
                'filename' => $filename,
            ],
        ];
        return $this->sendRequest('messages', $payload);
    }

    // ✅ 4. Send Buttons (Reply Buttons)
    public function sendButtons($to, $bodyText, $buttons, $replyToMessageId = null)
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $bodyText],
                'action' => [
                    'buttons' => array_map(fn($b) => [
                        'type' => 'reply',
                        'reply' => ['id' => $b['id'], 'title' => $b['title']]
                    ], $buttons)
                ]
            ]
        ];

        if ($replyToMessageId) {
            $payload['context'] = ['message_id' => $replyToMessageId];
        }

        return $this->sendRequest('messages', $payload);
    }

    // ✅ 5. Send List Message
    public function sendList($to, $bodyText, $buttonText, $sections, $replyToMessageId = null)
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $bodyText],
                'action' => [
                    'button' => $buttonText,
                    'sections' => $sections,
                ]
            ],
        ];

        if ($replyToMessageId) {
            $payload['context'] = ['message_id' => $replyToMessageId];
        }

        return $this->sendRequest('messages', $payload);
    }

    // ✅ 6. Send Location
    public function sendLocation($to, $latitude, $longitude, $name = null, $replyToMessageId = null)
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'location',
            'location' => array_filter([
                'latitude'  => $latitude,
                'longitude' => $longitude,
                'name'      => $name,
            ]),
        ];

        if ($replyToMessageId) {
            $payload['context'] = ['message_id' => $replyToMessageId];
        }

        return $this->sendRequest('messages', $payload);
    }

    /* templates */
    protected function post($url, $payload)
    {
        $response = Http::withToken($this->token)->post($url, $payload);
        if ($response->failed()) {
            Log::error('WhatsApp API Error', ['url' => $url, 'body' => $response->body()]);
            throw new \Exception($response->body());
        }
        return $response->json();
    }

    protected function get($url)
    {
        $response = Http::withToken($this->token)->get($url);
        if ($response->failed()) {
            Log::error('WhatsApp API Error', ['url' => $url, 'body' => $response->body()]);
            throw new \Exception($response->body());
        }
        return $response->json();
    }

    public function uploadMediaFromLink($link)
    {
        if (!str_starts_with($link, 'http')) {
            throw new \Exception("Invalid media link: {$link}");
        }

        $fileData = Http::get($link);
        if (!$fileData->successful()) {
            throw new \Exception("Failed to download media from URL: {$link}");
        }

        $binary = $fileData->body();

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_buffer($finfo, $binary);
        finfo_close($finfo);

        // Map mime type to extension (expanded to cover common video/audio types)
        $mimeExtMap = [
            'image/jpeg'      => 'jpg',
            'image/jpg'       => 'jpg',
            'image/png'       => 'png',
            'image/gif'       => 'gif',
            'image/webp'      => 'webp',
            'video/mp4'       => 'mp4',
            'video/3gpp'      => '3gp',
            'video/3gpp2'     => '3g2',
            'video/webm'      => 'webm',
            'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',
            'audio/mpeg'      => 'mp3',
            'audio/mp4'       => 'mp4',
            'audio/ogg'       => 'ogg',
            'audio/aac'       => 'aac',
            'audio/opus'      => 'opus',
            'audio/amr'       => 'amr',
            'application/pdf' => 'pdf',
        ];
        $extension = $mimeExtMap[$mimeType] ?? 'bin';

        $tempName = "media_file." . $extension;

        $upload = Http::withToken($this->token)
            ->attach('file', $binary, $tempName)
            ->post("{$this->baseUrl}{$this->phoneNumberId}/media", [
                'messaging_product' => 'whatsapp',
            ]);

        if (!$upload->successful()) {
            throw new \Exception("Failed to upload header media: " . $upload->body());
        }

        $mediaId = $upload->json('id');
        if (!$mediaId) {
            throw new \Exception("Upload succeeded but no media ID returned.");
        }

        $info = Http::withToken($this->token)
            ->get("{$this->baseUrl}{$mediaId}?phone_number_id={$this->phoneNumberId}");

        if (!$info->successful()) {
            throw new \Exception("Failed to fetch media metadata: " . $info->body());
        }

        $meta = $info->json();

        return [
            'media_id'  => $mediaId,
            'url'       => $meta['url'] ?? null,
            'mime_type' => $meta['mime_type'] ?? null,
            'sha256'    => $meta['sha256'] ?? null,
            'file_size' => $meta['file_size'] ?? null
        ];
    }

    public function getTemplates($status = null, $limit = 50)
    {
        $url = $this->baseUrl . $this->whatsappbusinessAccountId . '/message_templates?limit=' . $limit;
        if ($status) {
            $url .= '&status=' . strtoupper($status);
        }
        $response = Http::withToken($this->token)->get($url);
        if ($response->failed()) {
            throw new \Exception('WhatsApp API Error: ' . $response->body());
        }
        return $response->json();
    }

    public function deleteTemplateFromMeta($templateId, $name)
    {
        $url = $this->baseUrl . $this->whatsappbusinessAccountId . "/message_templates?hsm_id={$templateId}&name={$name}";
        $response = Http::withToken($this->token)->delete($url);
        if (!$response->successful()) {
            throw new \Exception("Meta API Delete Error: " . $response->body());
        }
        return $response->json();
    }

    public function createTemplate(
        $name, $category, $language, $bodyText,
        $header = null, $footer = null, $buttons = [],
        $mediaId = null, $headerFormat = 'TEXT',
        $parameterFormat = 'positional',
        $bodyExampleData = null, $carouselCards = null
    ) {
        $url = $this->baseUrl . $this->whatsappbusinessAccountId . '/message_templates';

        $payload = [
            'name' => $name,
            'category' => $category,
            'language' => $language,
            'components' => [['type' => 'BODY', 'text' => $bodyText]],
        ];

        if (!empty($bodyExampleData)) {
            $payload['parameter_format'] = $parameterFormat;
            foreach ($payload['components'] as $key => $component) {
                if ($component['type'] === 'BODY') {
                    $payload['components'][$key]['example'] = $bodyExampleData;
                    break;
                }
            }
        }

        if ($headerFormat === 'PRODUCT') {
            $payload['components'][] = ['type' => 'HEADER', 'format' => 'PRODUCT'];
        } elseif (!empty($mediaId)) {
            $payload['components'][] = [
                'type' => 'HEADER',
                'format' => strtoupper($headerFormat),
                'example' => ['header_handle' => [$mediaId]],
            ];
        } elseif (!empty($header)) {
            $payload['components'][] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $header];
        }

        if (!empty($footer)) {
            $payload['components'][] = ['type' => 'FOOTER', 'text' => $footer];
        }

        if (!empty($carouselCards)) {
            $payload['components'][] = ['type' => 'CAROUSEL', 'cards' => $carouselCards];
        }

        if (!empty($buttons)) {
            $buttonsComponent = ['type' => 'BUTTONS', 'buttons' => []];
            foreach ($buttons as $button) {
                $type = strtoupper($button['type'] ?? 'QUICK_REPLY');
                $btnPayload = ['type' => $type, 'text' => $button['text'] ?? ''];
                if ($type === 'URL') {
                    $btnPayload['url'] = $button['url'] ?? null;
                    if (!empty($button['url_example'])) {
                        $btnPayload['example'] = [$button['url_example']];
                    }
                } elseif ($type === 'PHONE_NUMBER') {
                    $btnPayload['phone_number'] = $button['phone_number'] ?? null;
                }
                $buttonsComponent['buttons'][] = $btnPayload;
            }
            $payload['components'][] = $buttonsComponent;
        }

        Log::info('WhatsApp Template Creation Payload', ['payload' => $payload, 'url' => $url]);

        return $this->post($url, $payload);
    }

    public function uploadMediaOnly($file)
    {
        $uploadUrl = $this->baseUrl . "{$this->phoneNumberId}/media";
        $uploadResponse = Http::withToken($this->token)
            ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName())
            ->post($uploadUrl, ['messaging_product' => 'whatsapp']);

        if (!$uploadResponse->successful()) {
            throw new \Exception("Upload failed: " . $uploadResponse->body());
        }

        return ['id' => $uploadResponse->json('id')];
    }

    public function uploadAndSaveMedia($templateId, $file)
    {
        $uploadUrl = $this->baseUrl . "{$this->phoneNumberId}/media";
        $uploadResponse = Http::withToken($this->token)
            ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName())
            ->post($uploadUrl, ['messaging_product' => 'whatsapp']);

        if (!$uploadResponse->successful()) {
            throw new \Exception("Upload failed: " . $uploadResponse->body());
        }

        $mediaId = $uploadResponse->json('id');
        $handleUrl = $this->baseUrl . "{$mediaId}/register";
        $handleResponse = Http::withToken($this->token)->post($handleUrl, ['messaging_product' => 'whatsapp']);

        if (!$handleResponse->successful()) {
            throw new \Exception("Failed to generate media handle: " . $handleResponse->body());
        }

        $handle = $handleResponse->json('handle');
        if (!$handle) {
            throw new \Exception("Media handle missing in response");
        }

        $mediaInfo = Http::withToken($this->token)
            ->get($this->baseUrl . "{$mediaId}?phone_number_id={$this->phoneNumberId}")
            ->json();

        return WhatsappMedia::create([
            'template_id'  => $templateId,
            'url'          => $mediaInfo['url']       ?? null,
            'mime_type'    => $mediaInfo['mime_type'] ?? null,
            'sha256'       => $mediaInfo['sha256']    ?? null,
            'file_size'    => $mediaInfo['file_size'] ?? null,
            'media_id'     => $mediaId,
            'media_handle' => $handle,
        ]);
    }

    public function generateHeaderHandle($file)
    {
        $url     = $this->baseUrl;
        $appId   = $this->appId;
        $fileSize = $file->getSize();
        $mimeType = $file->getMimeType();

        $sessionUrl = "{$url}{$appId}/uploads?file_length={$fileSize}&file_type={$mimeType}";
        $sessionResponse = Http::withToken($this->token)->post($sessionUrl);

        if (!$sessionResponse->successful()) {
            throw new \Exception("Upload session failed: " . $sessionResponse->body());
        }

        $sessionId = $sessionResponse->json('id');
        $uploadUrl = "{$url}{$sessionId}";
        $binary    = file_get_contents($file->getRealPath());

        $uploadResponse = Http::withToken($this->token)->withBody($binary, $mimeType)->post($uploadUrl);

        if (!$uploadResponse->successful()) {
            throw new \Exception("Upload to session failed: " . $uploadResponse->body());
        }

        $h = $uploadResponse->json('h');
        if (!$h) {
            throw new \Exception("No header_handle returned.");
        }

        $lines = preg_split("/\r\n|\n|\r/", $h);
        return trim($lines[0]);
    }

    public function getTemplateStatus($name)
    {
        $url = $this->baseUrl . $this->whatsappbusinessAccountId . '/message_templates?name=' . $name;
        return $this->get($url);
    }

    public function sendTemplate($to, $templateName, $languageCode = 'en_US', $parameters = [])
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $languageCode],
            ],
        ];

        $components = [];
        $isBodyNamed   = Arr::isAssoc($parameters['body_params']   ?? []);
        $isHeaderNamed = Arr::isAssoc($parameters['header_params'] ?? []);

        if (array_key_exists('header_params', $parameters)) {
            $headerComponent = ['type' => 'header', 'parameters' => []];
            foreach ($parameters['header_params'] as $param) {
                if (isset($param['type'])) {
                    if (in_array($param['type'], ['image', 'video', 'document'])) {
                        $headerComponent['parameters'][] = $param;
                    } elseif ($param['type'] === 'text') {
                        $textParam = ['type' => 'text', 'text' => $param['text']];
                        if ($isHeaderNamed && isset($param['parameter_name'])) {
                            $textParam['parameter_name'] = $param['parameter_name'];
                        }
                        $headerComponent['parameters'][] = $textParam;
                    }
                }
            }
            if (!empty($headerComponent['parameters'])) {
                $components[] = $headerComponent;
            }
        }

        if (array_key_exists('body_params', $parameters)) {
            $bodyParameters  = [];
            $bodyParamsInput = $parameters['body_params'];
            $inputIterator   = $isBodyNamed ? $bodyParamsInput : (is_array($bodyParamsInput) ? $bodyParamsInput : []);

            foreach ($inputIterator as $key => $value) {
                if ($value === null || $value === '') continue;
                $param = ['type' => 'text', 'text' => (string)$value];
                if ($isBodyNamed) $param['parameter_name'] = $key;
                $bodyParameters[] = $param;
            }

            if (!empty($bodyParameters)) {
                $components[] = ['type' => 'body', 'parameters' => $bodyParameters];
            }
        }

        if (array_key_exists('button_params', $parameters)) {
            $buttonComponent = ['type' => 'button', 'parameters' => []];
            foreach ($parameters['button_params'] as $param) {
                if (isset($param['type']) && isset($param['index'])) {
                    $buttonComponent['parameters'][] = $param;
                }
            }
            if (!empty($buttonComponent['parameters'])) {
                $components[] = $buttonComponent;
            }
        }

        if (!empty($components)) {
            $payload['template']['components'] = $components;
        }

        Log::info('Complete Template Payload:', ['payload' => $payload]);

        return $this->post($url, $payload);
    }

    public function getTemplatesByStatus($status = null)
    {
        $url = $this->baseUrl . $this->whatsappbusinessAccountId . '/message_templates';
        if ($status) {
            $url .= '?status=' . strtoupper($status);
        }
        $response = Http::withToken($this->token)->get($url);
        if ($response->failed()) {
            throw new \Exception('Failed to fetch templates: ' . $response->body());
        }
        return $response->json();
    }

    public function getTemplateDebug($templateName)
    {
        $url = $this->baseUrl . $this->whatsappbusinessAccountId . '/message_templates';
        $response = Http::withToken($this->token)->get($url, [
            'name'   => $templateName,
            'fields' => 'name,status,category,language,rejected_reason,last_updated_time',
        ]);
        if ($response->failed()) {
            throw new \Exception('Failed to fetch template info: ' . $response->body());
        }
        return $response->json();
    }

    protected function postMultipart($url, array $files)
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$this->token}"],
            CURLOPT_POSTFIELDS => $files,
        ]);
        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);
        if ($error) throw new \Exception($error);
        return json_decode($response, true);
    }
}