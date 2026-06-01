<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppService;
use Illuminate\Http\Request;

use App\Models\WhatsappMedia;
use App\Models\WhatsappTemplate;
use App\Models\WhatsappTemplateButton;
use App\Models\WhatsappTemplateVariable;
use App\Models\PhonebookContact;
use App\Models\CampaignStatistic;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use App\Models\User;
use App\Models\Agents;
use App\Models\Message;
use App\Models\Contact;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class WhatsAppController extends Controller
{
    protected $whatsapp;

    public function __construct(WhatsAppService $whatsapp)
    {
        $this->whatsapp = $whatsapp;
    }

    public function store(Request $request)
    {
        // 🔍 LOG: Template store - user fetch
        Log::info('[WHATSAPP] store - Starting template creation', [
            'user_email' => $request->user_email,
            'template_name' => $request->input('name')
        ]);

        $user = User::where('email', $request->user_email)->first();
        
        Log::info('[WHATSAPP] store - User query result', [
            'email' => $request->user_email,
            'found' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id,
            'has_plan' => $user?->plan ? 'YES' : 'NO'
        ]);

        if ($user) {
            if (!$user->plan) {
                Log::warning('[WHATSAPP] store - User has no active plan', [
                    'user_id' => $user->id,
                    'user_email' => $user->email
                ]);
                return response()->json([
                    'status' => false,
                    'message' => 'No active subscription plan found. Please upgrade your plan.',
                ], 403);
            }
        } else {
            Log::warning('[WHATSAPP] store - User not found', [
                'email' => $request->user_email
            ]);
        }

        $request->merge([
            'call_to_action_buttons' => json_decode($request->input('call_to_action_buttons'), true),
            'quick_reply_buttons' => json_decode($request->input('quick_reply_buttons'), true),
            'variables' => json_decode($request->input('variables'), true),
        ]);

        $data = $request->validate([
            'name' => 'required|string|max:512',
            'category' => 'required|string|in:UTILITY,MARKETING,TRANSACTIONAL',
            'language' => 'required|string|size:2',
            'body' => 'required|string|max:1024',
            'header_format' => 'nullable|string|in:TEXT,IMAGE,VIDEO,DOCUMENT',
            'header_text' => 'nullable|string|max:60',
            'footer' => 'nullable|string|max:60',
            'button_type' => 'nullable|string|in:None,Call to Action,Quick Reply',
            'call_to_action_buttons' => 'nullable|array|max:2',
            'quick_reply_buttons' => 'nullable|array|max:3',
            'variables' => 'nullable|array',

            // ✅ File validation with proper rules
            'file' => [
                'nullable',
                'file',
                'mimes:jpeg,jpg,png,mp4,pdf',
                'max:10240', // 10MB max
                function ($attribute, $value, $fail) {
                    $mime = $value->getMimeType();
                    $size = $value->getSize();
                    $mb = $size / 1024 / 1024;

                    if (in_array($mime, ['image/jpeg', 'image/jpg', 'image/png'])) {
                        if ($mb > 5) {
                            $fail('Image file size must not exceed 5MB.');
                        }
                    } elseif (str_starts_with($mime, 'video/')) {
                        if ($mb > 16) {
                            $fail('Video file size must not exceed 16MB.');
                        }
                    } elseif ($mime === 'application/pdf') {
                        if ($mb > 5) {
                            $fail('PDF file size must not exceed 5MB.');
                        }
                    } else {
                        $fail('Only JPG, JPEG, PNG, MP4, or PDF files are allowed.');
                    }
                },
            ],
        ]);

        try {
            $mimeToFormat = [
                'image/jpeg' => 'IMAGE',
                'image/jpg'  => 'IMAGE',
                'image/png'  => 'IMAGE',
                'video/mp4'  => 'VIDEO',
                'video/quicktime' => 'VIDEO',
                'application/pdf' => 'DOCUMENT',
            ];

            // ✅ If file exists, upload to WhatsApp first
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $mime = $file->getMimeType();
                $detectedFormat = $mimeToFormat[$mime] ?? 'DOCUMENT';
                $data['header_format'] = $detectedFormat;
                $data['file'] = $file;

                $this->whatsapp->loadCredentialsFromEmail($request->user_email);
                $headerHandle = $this->whatsapp->generateHeaderHandle($file);

                if (isset($headerHandle) && !empty($headerHandle)) {
                    $data['media_id'] = $headerHandle;
                } else {
                    throw new \Exception('Failed to upload media to WhatsApp');
                }
            }

            $result = $this->createTemplate($request, $data);

            Log::info('[WHATSAPP] store - Template created successfully', [
                'user_email' => $request->user_email,
                'template_name' => $data['name']
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Template created successfully.',
                'data' => $result,
            ], 201);

        } catch (\Throwable $e) {
            Log::error('[WHATSAPP] store - Template creation failed', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'user_email' => $request->user_email
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create template: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function mapMimeTypeToHeaderFormat($mime)
    {
        if (str_starts_with($mime, 'image/')) return 'IMAGE';
        if (str_starts_with($mime, 'video/')) return 'VIDEO';
        if ($mime === 'application/pdf') return 'DOCUMENT';
        return 'TEXT';
    }

    public function index()
    {
        Log::info('[WHATSAPP] index - Fetching templates');
        
        $templates = WhatsappTemplate::with(['buttons', 'variables'])->paginate(10);

        Log::info('[WHATSAPP] index - Templates fetched', [
            'count' => $templates->count(),
            'total' => $templates->total()
        ]);

        return response()->json([
            'success' => true,
            'data' => $templates,
        ]);
    }

    public function show($id)
    {
        Log::info('[WHATSAPP] show - Fetching template', ['template_id' => $id]);
        
        $template = WhatsappTemplate::with(['buttons', 'variables'])->find($id);

        if (!$template) {
            Log::warning('[WHATSAPP] show - Template not found', ['template_id' => $id]);
            return response()->json(['success' => false, 'message' => 'Template not found.'], 404);
        }

        Log::info('[WHATSAPP] show - Template found', [
            'template_id' => $id,
            'name' => $template->name
        ]);

        return response()->json(['success' => true, 'data' => $template]);
    }

    public function getTemplatesByStatus(Request $request)
    {
        Log::info('[WHATSAPP] getTemplatesByStatus - Starting', [
            'user_email' => $request->user_email,
            'status' => $request->get('status')
        ]);

        $status = $request->get('status');
        
        try {
            $this->whatsapp->loadCredentialsFromEmail($request->user_email);
            
            $result = $this->whatsapp->getTemplatesByStatus($status);
            
            // Format the templates to match frontend expectations
            $formattedTemplates = [];
            
            if (!empty($result['data'])) {
                foreach ($result['data'] as $template) {
                    // Check if template exists in local database to get local ID
                    $localTemplate = WhatsappTemplate::where('name', $template['name'])->first();
                    
                    $formattedTemplates[] = [
                        'id' => $localTemplate->id ?? $template['id'] ?? uniqid(),
                        'name' => $template['name'],
                        'status' => $template['status'],
                        'category' => $template['category'] ?? 'UTILITY',
                        'language' => $template['language'] ?? 'en',
                        'components' => $template['components'] ?? [],
                        'original' => $template // Keep original for reference
                    ];
                }
            }
            
            Log::info('[WHATSAPP] getTemplatesByStatus - Success', [
                'templates_count' => count($formattedTemplates),
                'status' => $status
            ]);
            
            return response()->json([
                'success' => true,
                'data' => $formattedTemplates,
                'paging' => $result['paging'] ?? null,
                'message' => 'Templates fetched successfully'
            ]);
            
        } catch (\Exception $e) {
            Log::error('[WHATSAPP] getTemplatesByStatus - Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'user_email' => $request->user_email
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch templates: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function deleteTemplate(Request $request)
    {
        Log::info('[WHATSAPP] deleteTemplate - Starting', [
            'user_email' => $request->user_email,
            'template_id' => $request->input('id'),
            'template_name' => $request->input('name')
        ]);

        $data = $request->validate([
            'id'   => 'required',
            'name' => 'required|string'
        ]);

        try {
            $this->whatsapp->loadCredentialsFromEmail($request->user_email);

            $response = $this->whatsapp->deleteTemplateFromMeta(
                $data['id'],
                $data['name']
            );

            Log::info('[WHATSAPP] deleteTemplate - Success', [
                'template_name' => $data['name']
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Template deleted successfully',
                'meta_response' => $response
            ]);

        } catch (\Throwable $e) {
            Log::error('[WHATSAPP] deleteTemplate - Failed', [
                'error' => $e->getMessage(),
                'template_name' => $data['name']
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete template: ' . $e->getMessage(),
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    public function sendText()
    {
        Log::info('[WHATSAPP] sendText - Called');
        
        try {
            $this->whatsapp->sendText('8824479751', 'Hello! This is a test from Laravel.');
            Log::info('[WHATSAPP] sendText - Success');
            return response()->json(['success' => true]);
        } catch (\Throwable $th) {
            Log::error('[WHATSAPP] sendText - Failed', ['error' => $th->getMessage()]);
            return response()->json(['success' => false, 'msg' => $th->getMessage()]);
        }
    }

    public function sendMedia()
    {
        Log::info('[WHATSAPP] sendMedia - Called');
        
        $this->whatsapp->sendMedia('8824479751', 'https://example.com/image.jpg', 'image', 'Sample Image');
        
        Log::info('[WHATSAPP] sendMedia - Completed');
        return response()->json(['success' => true]);
    }

    public function sendList()
    {
        Log::info('[WHATSAPP] sendList - Called');
        
        $sections = [
            [
                'title' => 'Options',
                'rows' => [
                    ['id' => 'opt1', 'title' => 'Option 1', 'description' => 'Desc 1'],
                    ['id' => 'opt2', 'title' => 'Option 2', 'description' => 'Desc 2'],
                ],
            ]
        ];

        $this->whatsapp->sendList('8824479751', 'Choose an option:', 'Select', $sections);
        
        Log::info('[WHATSAPP] sendList - Completed');
        return response()->json(['success' => true]);
    }

    public function createTemplate($request, array $data)
    {
        Log::info('[WHATSAPP] createTemplate - Starting', [
            'template_name' => $data['name'],
            'category' => $data['category']
        ]);

        DB::beginTransaction();
        try {
            // 🔹 Save Template in DB
            $template = WhatsappTemplate::create([
                'name' => $data['name'],
                'language' => $data['language'],
                'category' => $data['category'],
                'header' => $data['header_text'] ?? null,
                'body' => $data['body'],
                'footer' => $data['footer'] ?? null,
            ]);

            Log::info('[WHATSAPP] createTemplate - Template saved to DB', [
                'template_id' => $template->id
            ]);

            // 🔹 Save Buttons (CTA + Quick Reply)
            if (!empty($data['call_to_action_buttons'])) {
                foreach($data['call_to_action_buttons'] as $btn) {
                    WhatsappTemplateButton::create([
                        'template_id' => $template->id,
                        'type' => $btn['type'] ?? null,
                        'label' => $btn['text'] ?? null,
                        'value' => $btn['value'] ?? null,
                    ]);
                }
                Log::info('[WHATSAPP] createTemplate - CTA buttons saved', [
                    'count' => count($data['call_to_action_buttons'])
                ]);
            }

            if (!empty($data['quick_reply_buttons'])) {
                foreach($data['quick_reply_buttons'] as $btn) {
                    WhatsappTemplateButton::create([
                        'template_id' => $template->id,
                        'type' => 'QUICK_REPLY',
                        'label' => $btn['text'] ?? null,
                        'value' => null,
                    ]);
                }
                Log::info('[WHATSAPP] createTemplate - Quick reply buttons saved', [
                    'count' => count($data['quick_reply_buttons'])
                ]);
            }

            // ✅ Process variables
            $bodyExampleData = null;
            $parameterFormat = 'positional';
            $positionalExamples = [];
            $namedExamples = [];
            $hasVariables = false;

            if (!empty($data['variables'])) {
                $hasVariables = true;
                foreach ($data['variables'] as $variable) {
                    // Save to DB
                    WhatsappTemplateVariable::create([
                        'template_id' => $template->id,
                        'key' => $variable['title'] ?? null,
                        'example' => $variable['value'] ?? null,
                    ]);

                    $variableTitle = $variable['title'] ?? null;
                    $variableValue = $variable['value'] ?? null;

                    if ($variableTitle && $variableValue) {
                        if (is_numeric($variableTitle) && (int)$variableTitle >= 1) {
                            $positionalExamples[] = $variableValue;
                            $parameterFormat = 'positional';
                        } else {
                            $namedExamples[] = [
                                'param_name' => $variableTitle,
                                'example' => $variableValue
                            ];
                            $parameterFormat = 'named';
                        }
                    }
                }
                Log::info('[WHATSAPP] createTemplate - Variables processed', [
                    'count' => count($data['variables']),
                    'format' => $parameterFormat
                ]);
            }

            if ($hasVariables) {
                if ($parameterFormat === 'named' && !empty($namedExamples)) {
                    $bodyExampleData = ['body_text_named_params' => $namedExamples];
                } elseif ($parameterFormat === 'positional' && !empty($positionalExamples)) {
                    $bodyExampleData = ['body_text' => [$positionalExamples]];
                }
            }

            // ✅ Normalize Buttons for WhatsApp API
            $mergedButtons = array_merge(
                $data['call_to_action_buttons'] ?? [],
                $data['quick_reply_buttons'] ?? []
            );

            foreach ($mergedButtons as &$btn) {
                $type = strtoupper($btn['type'] ?? '');

                if ($type === 'PHONE_NUMBER') {
                    $btn['phone_number'] = $btn['value'] ?? null;
                    unset($btn['value']);
                }

                if ($type === 'URL') {
                    $btn['url'] = $btn['value'] ?? null;
                    unset($btn['value']);
                }

                if ($type === 'QUICK_REPLY') {
                    unset($btn['value']);
                }
            }
            unset($btn);

            $this->whatsapp->loadCredentialsFromEmail($request->user_email);

            // 🔹 Call WhatsApp API
            Log::info('[WHATSAPP] createTemplate - Calling WhatsApp API');
            
            $apiResponse = $this->whatsapp->createTemplate(
                $data['name'],
                $data['category'],
                $data['language'],
                $data['body'],
                $data['header_text'] ?? null,
                $data['footer'] ?? null,
                $mergedButtons,
                $data['media_id'] ?? null,
                $data['header_format'] ?? 'TEXT',
                $parameterFormat,
                $bodyExampleData,
                $data['carousel_cards'] ?? null
            );

            // Save media information if exists
            if (isset($data['media_id']) || isset($data['file'])) {
                WhatsappMedia::create([
                    'template_id' => $template->id,
                    'media_id' => $data['media_id'] ?? null,
                    'url' => $data['media_url'] ?? null,
                    'media_handle' => $data['media_id'] ?? null,
                    'sha256' => 'pending',
                    'mime_type' => isset($data['file']) ? $data['file']->getMimeType() : null,
                    'file_size' => isset($data['file']) ? $data['file']->getSize() : null,
                ]);
                Log::info('[WHATSAPP] createTemplate - Media saved', [
                    'media_id' => $data['media_id'] ?? null
                ]);
            }

            DB::commit();

            Log::info('[WHATSAPP] createTemplate - Template creation completed successfully', [
                'template_id' => $template->id,
                'name' => $data['name']
            ]);

            return [
                'success' => true,
                'template' => $template->load(['buttons', 'variables']),
                'meta_response' => $apiResponse
            ];

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[WHATSAPP] createTemplate - Failed', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'template_name' => $data['name'] ?? null
            ]);

            return [
                'success' => false,
                'message' => 'Failed to create template: ' . $e->getMessage(),
                'error' => 'Line: ' . $e->getLine() . ' File: ' . $e->getFile() . ' Message: ' . $e->getMessage(),
            ];
        }
    }

    public function listTemplates(Request $request)
    {
        Log::info('[WHATSAPP] listTemplates - Called', [
            'user_email' => $request->user_email,
            'status' => $request->query('status')
        ]);

        $status = $request->query('status');
        $limit = $request->query('limit', 50);

        try {
            $this->whatsapp->loadCredentialsFromEmail($request->user_email);

            $result = $this->whatsapp->getTemplates($status, $limit);
            
            Log::info('[WHATSAPP] listTemplates - Success', [
                'templates_count' => count($result['data'] ?? [])
            ]);
            
            return response()->json([
                'success' => true,
                'data' => $result['data'] ?? [],
                'paging' => $result['paging'] ?? null
            ]);
        } catch (\Exception $e) {
            Log::error('[WHATSAPP] listTemplates - Failed', [
                'error' => $e->getMessage(),
                'user_email' => $request->user_email
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch templates.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // Check Template Status
    public function checkTemplateStatus(Request $request, $name)
    {
        Log::info('[WHATSAPP] checkTemplateStatus - Called', [
            'user_email' => $request->user_email,
            'template_name' => $name
        ]);
        
        $this->whatsapp->loadCredentialsFromEmail($request->user_email);
        $result = $this->whatsapp->getTemplateStatus($name);
        
        Log::info('[WHATSAPP] checkTemplateStatus - Result', [
            'template_name' => $name,
            'status' => $result['data'][0]['status'] ?? 'unknown'
        ]);
        
        return response()->json($result);
    }

    // Helper functions
    function extractArr(array $array, string $key): array
    {
        $results = [];
        array_walk_recursive($array, function ($value, $k) use ($key, &$results) {
            if ($k === $key) {
                $results[] = $value;
            }
        });
        return $results;
    }

    function findBodyText(array $components): ?string
    {
        foreach ($components as $component) {
            if (isset($component['type']) && strtoupper($component['type']) === 'BODY' && isset($component['text'])) {
                return $component['text'];
            }
        }
        return null;
    }

    function extractPlaceholders(string $text): array
    {
        preg_match_all('/\{\{\s*(.*?)\s*\}\}/', $text, $matches);
        return $matches[1] ?? [];
    }

    public function sendTemplateCampaign(Request $request)
    {
        // 🔍 LOG: Campaign - user fetch start
        Log::info('[WHATSAPP] sendTemplateCampaign - Starting', [
            'user_email' => $request->user_email,
            'campaign_title' => $request->input('campaign_title'),
            'template_name' => $request->input('template_name')
        ]);

        $user = User::where('email', $request->user_email)->first();
        
        Log::info('[WHATSAPP] sendTemplateCampaign - User query', [
            'email' => $request->user_email,
            'found_in_users' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'has_plan' => $user?->plan ? 'YES' : 'NO'
        ]);

        if ($user) {
            if (!$user->plan) {
                Log::warning('[WHATSAPP] sendTemplateCampaign - No active plan', [
                    'user_id' => $user->id,
                    'user_email' => $user->email
                ]);
                return response()->json([
                    'status' => false,
                    'message' => 'No active subscription plan found. Please upgrade your plan.',
                ], 403);
            }
        } else {
            Log::error('[WHATSAPP] sendTemplateCampaign - User not found', [
                'email' => $request->user_email
            ]);
            return response()->json([
                'status' => false,
                'message' => 'User not found. Please login again.',
            ], 404);
        }

        $data = $request->validate([
            'campaign_title' => 'required|string|max:255',
            'template_name'  => 'required|string',
            'phonebook'      => 'required|string',
            'schedule_time'  => 'nullable|date',
            'parameters'     => 'nullable|array',
        ]);

        try {
            DB::beginTransaction();

            // 1️⃣ Fetch contacts
            $phonebook = PhonebookContact::where('id', $data['phonebook'])->first();
            
            Log::info('[WHATSAPP] sendTemplateCampaign - Phonebook fetch', [
                'phonebook_id' => $data['phonebook'],
                'found' => $phonebook ? 'YES' : 'NO',
                'phonebook_name' => $phonebook?->phonebook
            ]);

            if (!$phonebook) {
                Log::warning('[WHATSAPP] sendTemplateCampaign - Phonebook not found', [
                    'phonebook_id' => $data['phonebook']
                ]);
                return response()->json(['status' => false, 'message' => 'Phonebook not found'], 404);
            }

            $contacts = PhonebookContact::where('phonebook', $phonebook->phonebook)
                ->where('user_id', $user->id)
                ->get();

            Log::info('[WHATSAPP] sendTemplateCampaign - Contacts fetched', [
                'user_id' => $user->id,
                'phonebook' => $phonebook->phonebook,
                'contacts_count' => $contacts->count()
            ]);

            if ($contacts->isEmpty()) {
                Log::warning('[WHATSAPP] sendTemplateCampaign - No contacts found', [
                    'phonebook' => $phonebook->phonebook,
                    'user_id' => $user->id
                ]);
                return response()->json(['status' => false, 'message' => 'No contacts found in this phonebook'], 404);
            }

            $impkeys = $this->whatsapp->loadCredentialsFromEmail($request->user_email);

            // 2️⃣ Get template details from Meta API
            $templateStatus = $this->whatsapp->getTemplateStatus($data['template_name']);
            Log::info('[WHATSAPP] sendTemplateCampaign - Template status fetched', [
                'template_name' => $data['template_name'],
                'status_data' => $templateStatus
            ]);

            $templateDetail = Arr::get($templateStatus, 'data.0');

            $tempname = Arr::get($templateDetail, 'name', $data['template_name']);
            $templanguage = Arr::get($templateDetail, 'language', 'en_US');
            $tempTextBody = $this->findBodyText($templateDetail['components'] ?? []);
            $tempVariable = $this->extractPlaceholders($tempTextBody ?? '');

            $parameterFormat = Arr::get($templateDetail, 'parameter_format', 'POSITIONAL');
            $isNamed = ($parameterFormat === 'NAMED');
            $namedParamKeys = [];

            if ($isNamed) {
                $bodyComponents = Arr::where(Arr::get($templateDetail, 'components', []), function ($component) {
                    return strtoupper(Arr::get($component, 'type')) === 'BODY';
                });

                $bodyExampleData = Arr::get(array_values($bodyComponents), '0.example.body_text_named_params', []);
                $namedParamKeys = collect($bodyExampleData)->pluck('param_name')->toArray();
            }

            // Fetch local template
            $localTemplate = WhatsappTemplate::where('name', $data['template_name'])->with('variables')->first();
            if (!$localTemplate) {
                Log::error('[WHATSAPP] sendTemplateCampaign - Local template not found', [
                    'template_name' => $data['template_name']
                ]);
                throw new \Exception("Template '{$data['template_name']}' not found locally.");
            }

            $defaultParams = $localTemplate && $localTemplate->variables->isNotEmpty()
                ? $localTemplate->variables->pluck('example')->toArray()
                : [];

            // Handle Media Header
            $mediaParams = [];
            $contentType = null;
            $headerUrl = null;

            $headerComponentMeta = Arr::first(Arr::get($templateDetail, 'components', []), function ($component) {
                $type = strtoupper(Arr::get($component, 'type'));
                return $type === 'HEADER' && in_array(strtoupper(Arr::get($component, 'format')), ['IMAGE', 'VIDEO', 'DOCUMENT']);
            });

            $imageMediaId = null;

            if ($headerComponentMeta) {
                $headerUrl = Arr::get($headerComponentMeta, "example.header_handle.0");
                $contentType = strtolower(Arr::get($headerComponentMeta, 'format', 'image'));

                if ($headerUrl) {
                    $imageMediaId = $this->whatsapp->uploadMediaFromLink($headerUrl, $contentType);
                }
            }

            if ($imageMediaId) {
                $mediaParams = [
                    'header_params' => [
                        [
                            'type' => $contentType,
                            $contentType => [
                                'id' => $imageMediaId['media_id'] ?? $imageMediaId
                            ]
                        ]
                    ]
                ];
            }

            // 3️⃣ Scheduling logic
            if (!empty($data['schedule_time'])) {
                DB::table('scheduled_campaigns')->insert([
                    'title' => $data['campaign_title'],
                    'template_name' => $data['template_name'],
                    'phonebook' => $data['phonebook'],
                    'parameters' => json_encode($data['parameters'] ?? $defaultParams),
                    'schedule_time' => Carbon::parse($data['schedule_time']),
                    'status' => 'scheduled',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                CampaignStatistic::create([
                    'campaign_title' => $data['campaign_title'],
                    'status' => 'Scheduled',
                    'scheduled_at' => Carbon::parse($data['schedule_time']),
                    'messages_sent' => 0,
                    'messages_delivered' => 0,
                    'messages_failed' => 0,
                ]);

                DB::commit();
                
                Log::info('[WHATSAPP] sendTemplateCampaign - Campaign scheduled', [
                    'campaign_title' => $data['campaign_title'],
                    'schedule_time' => $data['schedule_time']
                ]);
                
                return response()->json([
                    'status' => true,
                    'message' => 'Campaign scheduled successfully.'
                ]);
            }

            // 4️⃣ Send immediately
            $successCount = 0;
            $failCount = 0;
            $response = null;

            foreach ($contacts as $key => $contact) {
                $bodyParamValues = [];

                if ($isNamed && !empty($namedParamKeys)) {
                    foreach ($namedParamKeys as $index => $keyName) {
                        $varKey = "var" . ($index + 1);
                        $contactValue = $contact->$varKey ?? null;
                        $defaultValue = $defaultParams[$index] ?? null;
                        $finalValue = $defaultValue ?? $contactValue;

                        if ($finalValue !== null) {
                            $bodyParamValues[$keyName] = $finalValue;
                        }
                    }
                } else {
                    $varCount = count($tempVariable);
                    for ($i = 1; $i <= $varCount; $i++) {
                        $varKey = "var{$i}";
                        if (!empty($contact->$varKey)) {
                            $bodyParamValues[] = $contact->$varKey;
                        }
                    }
                }

                if (empty($bodyParamValues)) {
                    $fallbackInput = $data['parameters'] ?? [];

                    if (!empty($fallbackInput)) {
                        if ($isNamed && !Arr::isAssoc($fallbackInput) && !empty($namedParamKeys)) {
                            $bodyParamValues = array_combine(
                                array_slice($namedParamKeys, 0, count($fallbackInput)),
                                $fallbackInput
                            );
                        } else {
                            $bodyParamValues = $fallbackInput;
                        }
                    }
                }

                // Build structured parameters
                $structuredParams = [];

                if (!empty($bodyParamValues)) {
                    $structuredParams['body_params'] = $bodyParamValues;
                }

                // Handle Text Header with Variables
                $headerComponent = Arr::first(Arr::get($templateDetail, 'components', []), function ($component) {
                    return strtoupper(Arr::get($component, 'type')) === 'HEADER';
                });

                if ($headerComponent && Arr::get($headerComponent, 'format') === 'TEXT' && empty($mediaParams)) {
                    $headerText = Arr::get($headerComponent, 'text', '');
                    preg_match_all('/\{\{\s*(.*?)\s*\}\}/', $headerText, $headerMatches);
                    $headerPlaceholders = $headerMatches[1] ?? [];

                    if (!empty($headerPlaceholders)) {
                        $headerParamValues = [];

                        if ($isNamed) {
                            foreach ($headerPlaceholders as $index => $paramName) {
                                $varKey = "var" . ($index + 1);
                                $contactValue = $contact->$varKey ?? null;
                                $defaultValue = $defaultParams[$index] ?? null;
                                $finalValue = $defaultValue ?? $contactValue ?? ($data['parameters'][$paramName] ?? null);

                                if ($finalValue !== null) {
                                    $headerParamValues[$paramName] = $finalValue;
                                }
                            }
                        } else {
                            for ($i = 0; $i < count($headerPlaceholders); $i++) {
                                $varKey = "var" . ($i + 1);
                                $contactValue = $contact->$varKey ?? null;
                                $defaultValue = $defaultParams[$i] ?? null;
                                $finalValue = $defaultValue ?? $contactValue ?? ($data['parameters'][$i] ?? null);

                                if ($finalValue !== null) {
                                    $headerParamValues[] = $finalValue;
                                }
                            }
                        }

                        if (!empty($headerParamValues)) {
                            $headerParamsFormatted = [];
                            if ($isNamed) {
                                foreach ($headerParamValues as $paramName => $value) {
                                    $headerParamsFormatted[] = [
                                        'type' => 'text',
                                        'text' => (string)$value,
                                        'parameter_name' => $paramName
                                    ];
                                }
                            } else {
                                foreach ($headerParamValues as $value) {
                                    $headerParamsFormatted[] = [
                                        'type' => 'text',
                                        'text' => (string)$value
                                    ];
                                }
                            }

                            $structuredParams['header_params'] = $headerParamsFormatted;
                        }
                    }
                }

                // Merge Media Header Parameters
                if (!empty($mediaParams)) {
                    $structuredParams = array_merge($structuredParams, $mediaParams);
                }

                try {
                    $this->whatsapp->loadCredentialsFromEmail($request->user_email);
                    $response = $this->whatsapp->sendTemplate(
                        $contact->mobile,
                        $tempname,
                        $templanguage,
                        $structuredParams
                    );

                    if (Arr::get($response, 'messages.0.message_status') === 'accepted') {
                        $successCount++;
                    } else {
                        $failCount++;
                    }
                } catch (\Throwable $e) {
                    Log::error('[WHATSAPP] sendTemplateCampaign - Failed to send to contact', [
                        'contact' => $contact->mobile,
                        'error' => $e->getMessage()
                    ]);
                    $response = ['error' => $e->getMessage()];
                    $failCount++;
                }

                $waid = Arr::get($response, 'messages.0.id');
                if ($waid) {
                    $contactac = Contact::firstOrCreate(
                        ['wa_id' => $contact->mobile, 'user_id' => $user->id],
                        [
                            'name' => $contact->name ?? null,
                            'phone_number' => $contact->mobile,
                            'phonebook_contact_id' => $contact->id ?? null,
                        ]
                    );

                    Message::create([
                        'contact_id' => $contactac->id,
                        'user_id' => $user->id,
                        'message_id' => $waid,
                        'body' => $tempTextBody ?? 'Template message',
                        'direction' => 'outgoing',
                        'status' => 'sent',
                        'timestamp' => now(),
                        'mime_type' => $contentType ?? 'text/plain',
                        'media_url' => $headerUrl,
                    ]);
                }
            }

            // Update statistics
            $stat = CampaignStatistic::firstOrCreate(
                [
                    'campaign_title' => $data['campaign_title'],
                    'phonebook' => $data['phonebook']
                ],
                [
                    'template_name' => $tempname,
                    'status' => 'In Progress',
                    'scheduled_at' => now(),
                    'messages_sent' => 0,
                    'messages_delivered' => 0,
                    'messages_failed' => 0,
                ]
            );

            $stat->increment('messages_sent', $successCount);
            $stat->increment('messages_failed', $failCount);

            if ($failCount === 0) {
                $stat->update(['status' => 'Completed']);
            } else {
                $stat->update(['status' => 'Partially Failed']);
            }

            DB::commit();

            Log::info('[WHATSAPP] sendTemplateCampaign - Campaign completed', [
                'user_id' => $user->id,
                'campaign_title' => $data['campaign_title'],
                'success_count' => $successCount,
                'fail_count' => $failCount
            ]);

            return response()->json([
                'status' => true,
                'from_meta' => $response,
                'message' => "Campaign sent successfully to {$successCount} contacts. Failed: {$failCount}",
            ]);

        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('[WHATSAPP] sendTemplateCampaign - Failed', [
                'error' => $th->getMessage(),
                'line' => $th->getLine(),
                'user_email' => $request->user_email,
                'campaign_title' => $data['campaign_title'] ?? null
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Error: ' . $th->getMessage()
            ], 500);
        }
    }

    public function replyToPreviousMessage(Request $request)
    {
        // 🔍 LOG: Reply to message - user fetch
        Log::info('[WHATSAPP] replyToPreviousMessage - Starting', [
            'user_email' => $request->user_email,
            'to' => $request->input('to'),
            'type' => $request->input('type')
        ]);

        /*
         * FIX 1: reply_to_id is now nullable/optional.
         *
         * BEFORE: 'reply_to_id' => 'required|string'
         *   → If the frontend didn't include reply_to_id, Laravel threw a
         *     ValidationException (422) which the catch block re-threw as 500.
         *
         * AFTER: 'reply_to_id' => 'nullable|string'
         *   → Works for both reply-to-a-message and plain send scenarios.
         */
        $request->validate([
            'to'           => 'required|string',
            'reply_to_id'  => 'nullable|string',   // FIX 1 — was 'required|string'
            'type'         => 'nullable|string|in:text,image,video,audio,document,location,button,list',
        ]);

        $to          = $request->input('to');
        $replyToId   = $request->input('reply_to_id') ?: null;  // FIX 1 — null when absent
        $type        = $request->input('type') ?? 'text';

        $user = User::where('email', $request->user_email)->first();
        
        Log::info('[WHATSAPP] replyToPreviousMessage - User query', [
            'email' => $request->user_email,
            'found_in_users' => $user ? 'YES' : 'NO',
            'user_id' => $user?->id
        ]);

        if (!$user) {
            Log::info('[WHATSAPP] replyToPreviousMessage - User not found, checking agents');
            $agent = Agents::where('email', $request->user_email)->first();
            
            Log::info('[WHATSAPP] replyToPreviousMessage - Agent query', [
                'email' => $request->user_email,
                'found_in_agents' => $agent ? 'YES' : 'NO',
                'agent_id' => $agent?->id,
                'agent_user_id' => $agent?->user_id
            ]);
            
            if (!$agent) {
                Log::error('[WHATSAPP] replyToPreviousMessage - No user or agent found', [
                    'email' => $request->user_email
                ]);
                return response()->json(['success' => false, 'message' => 'User not found'], 404);
            }
            $user = User::where('id', $agent->user_id)->first();
            Log::info('[WHATSAPP] replyToPreviousMessage - User found via agent', [
                'agent_id' => $agent->id,
                'user_id' => $user?->id
            ]);
        }

        try {
            $cleanNumber = preg_replace('/\D/', '', $to);
            $last10      = substr($cleanNumber, -10);

            // Lookup contact in phonebook
            $contact = PhonebookContact::whereRaw('RIGHT(mobile, 10) = ?', [$last10])
                ->where('user_id', $user->id)
                ->first();

            Log::info('[WHATSAPP] replyToPreviousMessage - Phonebook contact lookup', [
                'to' => $to,
                'last10' => $last10,
                'user_id' => $user->id,
                'found' => $contact ? 'YES' : 'NO',
                'contact_name' => $contact?->name,
                'contact_mobile' => $contact?->mobile
            ]);

            if (!$contact) {
                $contact = PhonebookContact::where('mobile', $to)
                    ->where('user_id', $user->id)
                    ->first();
                    
                Log::info('[WHATSAPP] replyToPreviousMessage - Fallback contact lookup', [
                    'mobile' => $to,
                    'found' => $contact ? 'YES' : 'NO'
                ]);
            }

            if (!$contact) {
                Log::warning('[WHATSAPP] replyToPreviousMessage - Recipient not found in phonebook', [
                    'to' => $to,
                    'user_id' => $user->id
                ]);
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Recipient contact not found in phonebook.',
                ], 404);
            }

            // Find or create the conversation Contact record
            $contactForMessage = Contact::where('wa_id', $contact->mobile)
                ->where('user_id', $user->id)
                ->first();

            if (!$contactForMessage) {
                $contactForMessage = Contact::create([
                    'wa_id'                => $contact->mobile,
                    'user_id'              => $user->id,
                    'name'                 => $contact->name,
                    'phone_number'         => $contact->mobile,
                    'phonebook_contact_id' => $contact->id,
                ]);
                Log::info('[WHATSAPP] replyToPreviousMessage - Created new contact record', [
                    'contact_id' => $contactForMessage->id,
                    'wa_id' => $contact->mobile
                ]);
            }

            $this->whatsapp->loadCredentialsFromEmail($request->user_email);

            $response       = null;
            $messageBody    = null;
            $messageMimeType= null;
            $mediaUrl       = null;

            switch ($type) {

                // ── Plain text ────────────────────────────────────────────────
                case 'text':
                    $validated   = $request->validate(['message' => 'required|string']);
                    $message     = $validated['message'];

                    /*
                     * FIX 4: pass $replyToId (may be null).
                     * WhatsAppService::sendText() should accept null and send
                     * a plain message when no reply context is available.
                     */
                    $response        = $this->whatsapp->sendText($to, $message, $replyToId);
                    $messageBody     = $message;
                    $messageMimeType = 'text/plain';

                    $this->notifySocketServer('chat.' . $contactForMessage->id, 'new_message', [
                        'chat_id' => $contactForMessage->id,
                        'message' => [
                            'text'      => $messageBody,
                            'sender'    => 'agent',
                            'time'      => now()->format('h:i A'),
                            'timestamp' => now()->toISOString(),
                        ],
                    ]);
                    break;

                // ── Media (image / video / audio / document) ──────────────────
                case 'image':
                case 'video':
                case 'audio':
                case 'document':
                    $validated = $request->validate([
                        'file_base64' => 'required|string',
                        'file_name'   => 'required|string',
                        'caption'     => 'nullable|string',
                    ]);

                    $base64Data = $validated['file_base64'];
                    $fileName   = $validated['file_name'];
                    $caption    = $validated['caption'] ?? null;

                    // Parse data-URI safely
                    $mimeType  = null;
                    $rawBase64 = null;

                    if (preg_match('/^data:([a-z0-9\/\-\+]+);base64,(.+)$/i', $base64Data, $m)) {
                        $mimeType  = $m[1];
                        $rawBase64 = $m[2];
                    } elseif (strpos($base64Data, ';base64,') !== false) {
                        [$mimePart, $dataPart] = explode(';', $base64Data, 2);
                        $mimeType  = str_replace('data:', '', $mimePart);
                        $rawBase64 = explode(',', $dataPart, 2)[1] ?? null;
                    } else {
                        $rawBase64 = $base64Data;
                        $ext       = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                        $guessMap  = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                                      'png' => 'image/png',  'gif'  => 'image/gif',
                                      'mp4' => 'video/mp4',  'pdf'  => 'application/pdf',
                                      'mp3' => 'audio/mpeg', 'ogg'  => 'audio/ogg'];
                        $mimeType  = $guessMap[$ext] ?? 'application/octet-stream';
                    }

                    if (empty($rawBase64)) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'Invalid base64 file data provided.',
                        ], 422);
                    }

                    $rawMediaData = base64_decode($rawBase64);
                    if ($rawMediaData === false) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'Base64 decoding failed.',
                        ], 422);
                    }

                    // Ensure file has an extension
                    if (!pathinfo($fileName, PATHINFO_EXTENSION)) {
                        $extension = explode('/', $mimeType)[1] ?? 'bin';
                        $fileName  = Str::slug(pathinfo($fileName, PATHINFO_FILENAME)) . '.' . $extension;
                    }

                    // Save to local storage for chat display
                    $targetFolder = 'public/uploads/' . $cleanNumber;
                    $path         = $targetFolder . '/' . $fileName;
                    Storage::put($path, $rawMediaData);

                    // Build fully qualified public URL
                    $fileUrl = rtrim(env('APP_URL', ''), '/') . Storage::url($path);

                    /*
                     * ROOT CAUSE FIX — "#100 Param image.link is not a valid URI"
                     *
                     * WhatsApp's servers cannot fetch URLs that are:
                     *   - On a private/local network
                     *   - Behind a firewall
                     *   - Using self-signed SSL certificates
                     *
                     * SOLUTION: Upload the binary to WhatsApp's /media endpoint
                     * first to obtain a media ID, then send by ID (not by URL).
                     * This bypasses the URL accessibility requirement entirely.
                     *
                     * Fallback: if upload fails, try sending by URL (works when
                     * APP_URL is truly public with valid SSL).
                     */
                    $waMediaId = null;
                    try {
                        $waMediaId = $this->whatsapp->uploadMediaBinary($rawMediaData, $mimeType, $fileName);
                        Log::info('[WHATSAPP] replyToPreviousMessage - Media uploaded to WhatsApp API', [
                            'media_id' => $waMediaId,
                            'type' => $type
                        ]);
                    } catch (\Exception $e) {
                        Log::warning('[WHATSAPP] replyToPreviousMessage - WA media upload failed, trying URL fallback: ' . $e->getMessage());
                    }

                    if ($waMediaId) {
                        $response = $this->whatsapp->sendMediaById(
                            $to,
                            $waMediaId,
                            $type,
                            $caption,
                            $replyToId
                        );
                    } else {
                        $response = $this->whatsapp->sendMedia(
                            $to,
                            $fileUrl,
                            $type,
                            $caption,
                            $replyToId
                        );
                    }

                    $messageBody     = $caption ?? "[{$type} sent]";
                    $messageMimeType = $mimeType;
                    $mediaUrl        = $fileUrl;

                    // Structured socket payload so frontend renders the media
                    $this->notifySocketServer('chat.' . $contactForMessage->id, 'new_message', [
                        'chat_id' => $contactForMessage->id,
                        'message' => [
                            'text'      => $messageBody,
                            'image'     => $fileUrl,
                            'sender'    => 'agent',
                            'mediaType' => $type,
                            'mime'      => $mimeType,
                            'time'      => now()->format('h:i A'),
                            'timestamp' => now()->toISOString(),
                        ],
                    ]);
                    break;

                // ── Location ──────────────────────────────────────────────────
                case 'location':
                    $validated = $request->validate([
                        'latitude'  => 'required|numeric',
                        'longitude' => 'required|numeric',
                        'caption'   => 'nullable|string',
                    ]);

                    $response = $this->whatsapp->sendLocation(
                        $to,
                        $validated['latitude'],
                        $validated['longitude'],
                        $validated['caption'] ?? null,
                        $replyToId   // FIX 4 — may be null
                    );

                    $messageBody     = $validated['caption'] ?? '[Location sent]';
                    $messageMimeType = 'location/coordinates';
                    $mediaUrl        = null;
                    break;

                // ── Interactive button ────────────────────────────────────────
                case 'button':
                    $validated = $request->validate([
                        'interactive.body.text'                         => 'required|string',
                        'interactive.action.buttons'                    => 'required|array|min:1|max:3',
                        'interactive.action.buttons.*.reply.id'         => 'required|string',
                        'interactive.action.buttons.*.reply.title'      => 'required|string',
                    ]);

                    $bodyText = $validated['interactive']['body']['text'];
                    $buttons  = array_map(fn($b) => [
                        'id'    => $b['reply']['id'],
                        'title' => $b['reply']['title'],
                    ], $validated['interactive']['action']['buttons']);

                    $response        = $this->whatsapp->sendButtons($to, $bodyText, $buttons, $replyToId);
                    $messageBody     = 'Interactive Button: ' . $bodyText;
                    $messageMimeType = 'interactive/button';
                    break;

                // ── Interactive list ──────────────────────────────────────────
                case 'list':
                    $validated = $request->validate([
                        'interactive.body.text'              => 'required|string',
                        'interactive.action.button'          => 'required|string',
                        'interactive.action.sections'        => 'required|array|min:1',
                        'interactive.action.sections.*.rows' => 'required|array|min:1',
                    ]);

                    $response = $this->whatsapp->sendList(
                        $to,
                        $validated['interactive']['body']['text'],
                        $validated['interactive']['action']['button'],
                        $validated['interactive']['action']['sections'],
                        $replyToId   // FIX 4 — may be null
                    );

                    $messageBody     = 'Interactive List: ' . $validated['interactive']['body']['text'];
                    $messageMimeType = 'interactive/list';
                    break;

                default:
                    Log::warning('[WHATSAPP] replyToPreviousMessage - Unsupported message type', ['type' => $type]);
                    return response()->json([
                        'status'  => 'error',
                        'message' => "Unsupported message type: {$type}",
                    ], 422);
            }

            // WhatsApp must return a message ID for us to consider it sent
            $messageId = data_get($response, 'messages.0.id');
            if (!$messageId) {
                Log::error('[WHATSAPP] replyToPreviousMessage - WhatsApp API did not return a message ID', [
                    'response' => $response,
                    'to'       => $to,
                    'type'     => $type,
                ]);
                return response()->json([
                    'status'  => 'error',
                    'message' => 'WhatsApp API did not confirm the message was sent.',
                    'raw'     => $response,
                ], 502);
            }

            // Persist the outgoing message
            Message::create([
                'contact_id' => $contactForMessage->id,
                'user_id'    => $user->id,
                'message_id' => $messageId,
                'body'       => $messageBody,
                'direction'  => 'outgoing',
                'status'     => 'sent',
                'timestamp'  => now(),
                'mime_type'  => $messageMimeType,
                'media_url'  => $mediaUrl,
            ]);

            Log::info('[WHATSAPP] replyToPreviousMessage - Message sent successfully', [
                'to' => $to,
                'type' => $type,
                'user_id' => $user->id,
                'message_id' => $messageId
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Message sent successfully.',
            ]);

        } catch (\Exception $e) {
            Log::error('[WHATSAPP] replyToPreviousMessage - Failed', [
                'error' => $e->getMessage(),
                'to'   => $to   ?? null,
                'type' => $type ?? null,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
            return response()->json([
                'status'  => 'error',
                'message' => 'Failed to send message: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function debugTemplate(Request $request)
    {
        Log::info('[WHATSAPP] debugTemplate - Called', [
            'user_email' => $request->user_email,
            'template_name' => $request->input('name')
        ]);

        $request->validate([
            'name' => 'required|string',
        ]);

        try {
            $this->whatsapp->loadCredentialsFromEmail($request->user_email);
            $data = $this->whatsapp->getTemplateDebug($request->name);

            Log::info('[WHATSAPP] debugTemplate - Success', [
                'template_name' => $request->name
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Template status fetched successfully.',
                'data' => $data['data'] ?? [],
            ]);
        } catch (\Throwable $e) {
            Log::error('[WHATSAPP] debugTemplate - Failed', [
                'error' => $e->getMessage(),
                'template_name' => $request->name
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch template debug info.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // FIX: Use env('SOCKET_SERVER_URL') consistently.
    // The original hardcoded 'https://api.vyaparbot.in:6111' directly.
    // Now centralised so changing the env var updates both this controller
    // and FlowExecutor at the same time.
    protected function notifySocketServer($channel, $event, $data)
    {
        try {
            $url = env('SOCKET_SERVER_URL', 'https://api.vyaparbot.in:6111') . '/emit-event';
            Http::post($url, ['channel' => $channel, 'event' => $event, 'data' => $data]);
        } catch (\Exception $e) {
            Log::error("Failed to notify socket server: " . $e->getMessage());
        }
    }
}