<?php

namespace App\Http\Controllers;

use App\Models\FlowSession;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class FlowSessionController extends Controller
{
    /**
     * Display a listing of flow sessions for the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $userId = auth()->id(); // or however you get user ID
            
            $sessions = FlowSession::where('uid', $userId)
                ->with('flow:id,name')
                ->orderByDesc('updated_at')
                ->get()
                ->map(function ($session) {
                    return [
                        'id' => $session->id,
                        'flow_id' => $session->flow_id,
                        'flow_name' => $session->flow->name ?? 'Unknown',
                        'sender_mobile' => $session->sender_mobile,
                        'origin' => $session->origin,
                        'current_node' => $session->getCurrentNode()['label'] ?? 'Unknown',
                        'variables_count' => count($session->getVariables()),
                        'is_chat_disabled' => $session->isChatDisabled(),
                        'is_assigned_to_ai' => $session->isAssignedToAi(),
                        'last_activity' => $session->updated_at?->diffForHumans(),
                        'created_at' => $session->created_at,
                        'updated_at' => $session->updated_at,
                    ];
                });
            
            return response()->json([
                'success' => true,
                'data' => $sessions,
                'message' => $sessions->isEmpty() ? 'No active sessions found' : 'Sessions fetched successfully'
            ]);
            
        } catch (\Exception $e) {
            Log::error('Failed to fetch flow sessions', [
                'error' => $e->getMessage(),
                'line' => $e->getLine()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch sessions',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified flow session.
     */
    public function show($id): JsonResponse
    {
        try {
            $userId = auth()->id();
            
            $session = FlowSession::where('uid', $userId)
                ->with('flow')
                ->where('id', $id)
                ->firstOrFail();
            
            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $session->id,
                    'flow_id' => $session->flow_id,
                    'flow' => $session->flow,
                    'sender_mobile' => $session->sender_mobile,
                    'origin' => $session->origin,
                    'origin_id' => $session->origin_id,
                    'data' => $session->data,
                    'variables' => $session->getVariables(),
                    'current_node' => $session->getCurrentNode(),
                    'is_chat_disabled' => $session->isChatDisabled(),
                    'is_assigned_to_ai' => $session->isAssignedToAi(),
                    'created_at' => $session->created_at,
                    'updated_at' => $session->updated_at,
                ]
            ]);
            
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Session not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Failed to fetch flow session', [
                'error' => $e->getMessage(),
                'id' => $id
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch session',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified flow session.
     */
    public function destroy($id): JsonResponse
    {
        try {
            $userId = auth()->id();
            
            $session = FlowSession::where('uid', $userId)
                ->where('id', $id)
                ->firstOrFail();
            
            $session->delete();
            
            return response()->json([
                'success' => true,
                'message' => 'Session deleted successfully'
            ]);
            
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Session not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Failed to delete flow session', [
                'error' => $e->getMessage(),
                'id' => $id
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete session',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Clear all sessions for the authenticated user.
     */
    public function clearAll(): JsonResponse
    {
        try {
            $userId = auth()->id();
            
            $deleted = FlowSession::where('uid', $userId)->delete();
            
            return response()->json([
                'success' => true,
                'message' => "{$deleted} sessions cleared successfully"
            ]);
            
        } catch (\Exception $e) {
            Log::error('Failed to clear sessions', [
                'error' => $e->getMessage()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to clear sessions',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update session variables (useful for debugging)
     */
    public function updateVariables(Request $request, $id): JsonResponse
    {
        try {
            $userId = auth()->id();
            
            $request->validate([
                'variables' => 'required|array'
            ]);
            
            $session = FlowSession::where('uid', $userId)
                ->where('id', $id)
                ->firstOrFail();
            
            $session->addVariables($request->variables);
            
            return response()->json([
                'success' => true,
                'message' => 'Variables updated successfully',
                'variables' => $session->getVariables()
            ]);
            
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Session not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Failed to update session variables', [
                'error' => $e->getMessage(),
                'id' => $id
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to update variables',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Reset session to a specific node (for debugging)
     */
    public function resetToNode(Request $request, $id): JsonResponse
    {
        try {
            $userId = auth()->id();
            
            $request->validate([
                'node_id' => 'required|string'
            ]);
            
            $session = FlowSession::where('uid', $userId)
                ->where('id', $id)
                ->firstOrFail();
            
            // Get all nodes for this flow
            $flow = \App\Models\Flow::with('nodes')->find($session->flow_id);
            $targetNode = $flow->nodes->firstWhere('reactflow_id', $request->node_id);
            
            if (!$targetNode) {
                return response()->json([
                    'success' => false,
                    'message' => 'Node not found in flow'
                ], 404);
            }
            
            $session->setCurrentNode($targetNode->toArray());
            
            return response()->json([
                'success' => true,
                'message' => 'Session reset to node successfully',
                'current_node' => $session->getCurrentNode()
            ]);
            
        } catch (\Exception $e) {
            Log::error('Failed to reset session', [
                'error' => $e->getMessage(),
                'id' => $id
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to reset session',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}