<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use App\Models\Chatbot;
use App\Models\Flow;
use Exception;

class ChatbotController extends Controller
{
    /**
     * Display a listing of all chatbots with their flows.
     */
    public function index(): JsonResponse
    {
        try {
            $chatbots = Chatbot::with('flow')->orderByDesc('created_at')->get();

            return response()->json([
                'success' => true,
                'data' => $chatbots,
                'message' => $chatbots->isEmpty()
                    ? 'No chatbots found.'
                    : 'Chatbots fetched successfully.',
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch chatbots.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Store a newly created chatbot in storage.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'title'   => 'required|string|max:255',
                // 'name'    => 'required|string|max:255',
                'origin'  => 'required|string|max:255',
                'flow_id' => 'required|exists:flows,id',
            ]);

            // Optional: Check if a chatbot with same title/origin exists
            $existing = Chatbot::where('title', $validated['title'])
                ->where('origin', $validated['origin'])
                ->first();

            if ($existing) {
                return response()->json([
                    'success' => false,
                    'message' => 'A chatbot with the same title and origin already exists.',
                ], 409);
            }

            // Check subscription limit for chatbots
            // Assuming user context is available via email in request (matching other controllers)
            $user = null;
            if ($request->has('user_email')) {
                 $user = \App\Models\User::where('email', $request->user_email)->first();
            } else {
                 $user = auth()->user();
            }

            if (!$user->plan) {
                return response()->json([
                    'status' => false, // or 'success' => false, depending on your response format
                    'message' => 'No active subscription plan found. Please upgrade your plan.',
            ], 403);
            }

            if ($user && !$user->hasFeature('basic_chatbot') && !$user->hasFeature('auto_chatbot_basic') && !$user->hasFeature('auto_chatbot_enhanced') && !$user->hasFeature('auto_chatbot_advanced')) {
                return response()->json(['success' => false, 'message' => 'Your plan does not support chatbots.'], 403);
            }

            $chatbotData = $validated;
            /* If the chat bot table has a user_id column, we should probably set it here if not present in validated */
            $chatbotData['user_id'] = $user->id;
            $chatbotData['name'] = $validated['title'];
            $chatbotData['trigger_keywords'] = '';

            $chatbot = Chatbot::create($chatbotData);

            return response()->json([
                'success' => true,
                'message' => 'Chatbot created successfully.',
                'chatbot' => $chatbot->load('flow'),
            ], 201);
        }
        catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors(),
            ], 422);
        }
        catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create chatbot.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified chatbot from storage.
     */
    public function destroy($id): JsonResponse
    {
        try {
            $chatbot = Chatbot::findOrFail($id);
            $chatbot->delete();

            return response()->json([
                'success' => true,
                'message' => 'Chatbot deleted successfully.',
            ], 200);
        }
        catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Chatbot not found.',
            ], 404);
        }
        catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete chatbot.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Show a specific chatbot with its flow.
     */
    public function show($id): JsonResponse
    {
        try {
            $chatbot = Chatbot::with('flow')->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $chatbot,
                'message' => 'Chatbot fetched successfully.',
            ], 200);
        }
        catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Chatbot not found.',
            ], 404);
        }
        catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch chatbot.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function toggleStatus($id)
    {
        $chatbot = Chatbot::findOrFail($id);

        // If we are activating this chatbot, deactivate all others
        if (!$chatbot->status) {
            Chatbot::where('id', '!=', $id)->update(['status' => false]);
        }

        $chatbot->status = !$chatbot->status;
        $chatbot->save();

        return response()->json([
            'success' => true,
            'message' => 'Chatbot status updated successfully!',
            'status' => $chatbot->status ? 'Active' : 'Inactive',
        ]);
    }


}
