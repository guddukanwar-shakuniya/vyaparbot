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
    public function index(Request $request): JsonResponse
    {
        try {
            $user = null;
            if ($request->has('user_email')) {
                $user = \App\Models\User::where('email', $request->user_email)->first();
            }

            if (!$user) {
                return response()->json(['success' => false, 'message' => 'User not found.'], 404);
            }

            $chatbots = Chatbot::with('flow')
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->get();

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

            // Resolve user via custom header-based auth
            $user = null;
            if ($request->has('user_email')) {
                $user = \App\Models\User::where('email', $request->user_email)->first();
            } else {
                $user = auth()->user();
            }

            if (!$user) {
                return response()->json(['success' => false, 'message' => 'User not found.'], 404);
            }

            // Soft plan check — log but do not block
            if (!$user->plan) {
                \Log::warning('ChatbotController::store — user has no active plan', ['user_id' => $user->id]);
            } elseif (!$user->hasFeature('basic_chatbot') && !$user->hasFeature('auto_chatbot_basic') && !$user->hasFeature('auto_chatbot_enhanced') && !$user->hasFeature('auto_chatbot_advanced')) {
                return response()->json(['success' => false, 'message' => 'Your plan does not support chatbots.'], 403);
            }

            // Only insert columns that actually exist in the chatbots table
            $chatbot = Chatbot::create([
                'title'   => $validated['title'],
                'origin'  => $validated['origin'],
                'flow_id' => $validated['flow_id'],
                'user_id' => $user->id,
                'status'  => false,
            ]);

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
    public function destroy(Request $request, $id): JsonResponse
    {
        try {
            $chatbot = Chatbot::findOrFail($id);

            // Ownership check
            $user = null;
            if ($request->has('user_email')) {
                $user = \App\Models\User::where('email', $request->user_email)->first();
            }
            if (!$user || $chatbot->user_id !== $user->id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to delete this chatbot.'], 403);
            }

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

        // If activating this chatbot, deactivate all OTHER chatbots of the same user
        if (!$chatbot->status) {
            Chatbot::where('id', '!=', $id)
                ->where('user_id', $chatbot->user_id)
                ->update(['status' => false]);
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
