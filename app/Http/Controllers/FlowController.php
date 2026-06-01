<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Flow;
use App\Models\FlowNode;
use App\Models\FlowEdge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;

class FlowController extends Controller
{
    /**
     * Display a listing of all flows with their nodes and edges.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            // Resolve the requesting user via the custom header-based auth
            $user = null;
            if ($request->has('user_email')) {
                $user = User::where('email', $request->user_email)->first();
            }

            if (!$user) {
                return response()->json(['success' => false, 'message' => 'User not found.'], 404);
            }

            // Return the user's own flows plus active admin/global flows
            $flows = Flow::with(['nodes', 'edges'])
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhere(function ($q2) {
                          $q2->where('is_admin_flow', true)
                             ->where('status', 'active');
                      });
                })
                ->orderByDesc('created_at')
                ->get();

            $transformedFlows = $flows->map(function ($flow) {
                $nodes = $flow->nodes->map(function ($node) {
                    $nodeData     = is_string($node->data) ? json_decode($node->data, true) : ($node->data ?? []);
                    $nodeData     = is_array($nodeData) ? $nodeData : [];
                    $nodePosition = is_string($node->position) ? json_decode($node->position, true) : ($node->position ?? []);
                    $nodePosition = is_array($nodePosition) ? $nodePosition : ['x' => 0, 'y' => 0];

                    return [
                        'id'       => $node->reactflow_id,
                        'type'     => 'custom', // ReactFlow always renders as 'custom' on frontend
                        'position' => $nodePosition,
                        'data'     => $nodeData,
                    ];
                })->values();

                $edges = $flow->edges->map(function ($edge) {
                    $edgeData = is_string($edge->data) ? json_decode($edge->data, true) : ($edge->data ?? []);
                    $edgeData = is_array($edgeData) ? $edgeData : [];

                    return [
                        'id'           => $edgeData['id'] ?? $edge->source . '-' . $edge->target,
                        'source'       => $edge->source,
                        'target'       => $edge->target,
                        'sourceHandle' => $edge->source_handle,
                        'targetHandle' => $edge->target_handle,
                        'type'         => $edgeData['type'] ?? 'default',
                        'style'        => $edgeData['style'] ?? ['strokeWidth' => 2, 'stroke' => '#3b82f6'],
                        ...$edgeData,
                    ];
                })->values();

                return [
                    'id'           => $flow->id,
                    'name'         => $flow->name,
                    'description'  => $flow->description,
                    'is_global'    => (bool) $flow->is_admin_flow,
                    'nodes'        => $nodes,
                    'edges'        => $edges,
                    'created_at'   => $flow->created_at,
                    'updated_at'   => $flow->updated_at,
                ];
            });

            return response()->json([
                'success' => true,
                'data'    => $transformedFlows,
                'message' => $transformedFlows->isEmpty() ? 'No flows found.' : 'Flows fetched successfully.',
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch flows.',
                'error'   => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
            ], 500);
        }
    }

    /**
     * Display the specified flow with its nodes and edges.
     */
    public function show($id): JsonResponse
    {
        try {
            $flow = Flow::with(['nodes', 'edges'])->findOrFail($id);

            $nodes = $flow->nodes->map(function ($node) {
                $nodeData     = is_string($node->data) ? json_decode($node->data, true) : ($node->data ?? []);
                $nodeData     = is_array($nodeData) ? $nodeData : [];
                $nodePosition = is_string($node->position) ? json_decode($node->position, true) : ($node->position ?? []);
                $nodePosition = is_array($nodePosition) ? $nodePosition : ['x' => 0, 'y' => 0];

                return [
                    'id'       => $node->reactflow_id,
                    'type'     => 'custom',
                    'position' => $nodePosition,
                    'data'     => $nodeData,
                ];
            })->values();

            $edges = $flow->edges->map(function ($edge) {
                $edgeData = is_string($edge->data) ? json_decode($edge->data, true) : ($edge->data ?? []);
                $edgeData = is_array($edgeData) ? $edgeData : [];

                return [
                    'id'           => $edgeData['id'] ?? $edge->source . '-' . $edge->target,
                    'source'       => $edge->source,
                    'target'       => $edge->target,
                    'sourceHandle' => $edge->source_handle,
                    'targetHandle' => $edge->target_handle,
                    'type'         => $edgeData['type'] ?? 'default',
                    'style'        => $edgeData['style'] ?? ['strokeWidth' => 2, 'stroke' => '#3b82f6'],
                    ...$edgeData,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data'    => [
                    'id'         => $flow->id,
                    'name'       => $flow->name,
                    'nodes'      => $nodes,
                    'edges'      => $edges,
                    'created_at' => $flow->created_at,
                    'updated_at' => $flow->updated_at,
                ],
                'message' => 'Flow fetched successfully.',
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Flow not found.'], 404);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch flow.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Store a newly created flow in storage.
     *
     * ROOT CAUSE FIX — "chatbot executes no nodes":
     *
     * BEFORE (broken):
     *   $nodeType = $nodeData['type'] ?? $nodeData['nodeType'] ?? 'custom';
     *   The frontend sends nodes where data['nodeType'] = 'condition' / 'send_message' etc.
     *   BUT data['type'] is usually absent (or also 'custom' for ReactFlow).
     *   So the DB `type` column was always saved as 'custom'.
     *
     * FlowExecutor then does:
     *   $type = $node->type ?: ($node->data['type'] ?? $node->data['nodeType'] ?? null);
     *   → $node->type = 'custom' (non-empty string, truthy)
     *   → $type = 'custom' for EVERY node
     *   → Only the Console case runs; condition / send_message / delay all fall through to default
     *   → "No node executes"
     *
     * AFTER (fixed):
     *   Read nodeType from data in priority order:
     *     1. data['nodeType']  ← what frontend actually sets
     *     2. data['type']      ← fallback
     *     3. 'custom'          ← only for true Console/unknown nodes
     *   Store this REAL type in the DB `type` column.
     *   FlowExecutor now reads the correct type from the DB.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'name'     => 'required|string|max:255',
                'nodes'    => 'required|array',
                'edges'    => 'required|array',
                'metadata' => 'nullable|array',
            ]);

            $user = null;
            if ($request->has('user_email')) {
                $user = User::where('email', $request->user_email)->first();
            } else {
                $user = auth()->user();
            }

            if (!$user) {
                return response()->json(['success' => false, 'message' => 'User not found'], 404);
            }

            // Soft plan check — log warning but do not block flow creation
            if (!$user->plan) {
                \Log::warning('FlowController::store — user has no active plan', ['user_id' => $user->id]);
            }

            return DB::transaction(function () use ($validated, $user) {

                $flow = Flow::create([
                    'name'        => $validated['name'],
                    'user_id'     => $user->id,
                    'description' => $validated['metadata']['description'] ?? null,
                ]);

                $nodesToInsert = [];
                foreach ($validated['nodes'] as $node) {
                    $nodeData = $node['data'] ?? [];

                    /*
                     * FIX: Read the REAL node type from data.
                     * Frontend saves the logic type in data['nodeType']:
                     *   'condition', 'send_message', 'delay', 'agent_transfer', etc.
                     * The ReactFlow render type (always 'custom') is irrelevant for backend logic.
                     */
                    $nodeType = $this->resolveNodeType($nodeData, $node);

                    $nodesToInsert[] = [
                        'flow_id'      => $flow->id,
                        'reactflow_id' => $node['id'],
                        'type'         => $nodeType,           // ← REAL type now stored
                        'label'        => $nodeData['label'] ?? '',
                        'data'         => json_encode($nodeData),
                        'position'     => json_encode($node['position'] ?? ['x' => 0, 'y' => 0]),
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ];
                }

                if (!empty($nodesToInsert)) {
                    FlowNode::insert($nodesToInsert);
                }

                $edgesToInsert = [];
                foreach ($validated['edges'] as $edge) {
                    $edgesToInsert[] = [
                        'flow_id'       => $flow->id,
                        'source'        => $edge['source']       ?? '',
                        'target'        => $edge['target']       ?? '',
                        'source_handle' => $edge['sourceHandle'] ?? null,
                        'target_handle' => $edge['targetHandle'] ?? null,
                        'data'          => json_encode($edge),
                        'created_at'    => now(),
                        'updated_at'    => now(),
                    ];
                }

                if (!empty($edgesToInsert)) {
                    FlowEdge::insert($edgesToInsert);
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Flow saved successfully.',
                    'flow'    => [
                        'id'         => $flow->id,
                        'name'       => $flow->name,
                        'created_at' => $flow->created_at,
                        'updated_at' => $flow->updated_at,
                    ],
                ], 201);
            });

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create flow.',
                'error'   => $e->getMessage(),
                'line'    => $e->getLine(),
                'file'    => $e->getFile(),
            ], 500);
        }
    }

    /**
     * Update the specified flow in storage.
     */
    public function update(Request $request, $id): JsonResponse
    {
        try {
            $flow = Flow::findOrFail($id);

            $validated = $request->validate([
                'name'     => 'required|string|max:255',
                'nodes'    => 'required|array',
                'edges'    => 'required|array',
                'metadata' => 'nullable|array',
            ]);

            $user = null;
            if ($request->has('user_email')) {
                $user = User::where('email', $request->user_email)->first();
            } else {
                $user = auth()->user();
            }

            if (!$user || $flow->user_id !== $user->id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to update this flow.'], 403);
            }

            // Soft plan check — log warning but do not block flow updates
            if (!$user->plan) {
                \Log::warning('FlowController::update — user has no active plan', ['user_id' => $user->id]);
            }

            return DB::transaction(function () use ($flow, $validated) {

                $flow->update([
                    'name'        => $validated['name'],
                    'description' => $validated['metadata']['description'] ?? $flow->description,
                ]);

                // Delete all existing relations first
                $flow->nodes()->delete();
                $flow->edges()->delete();

                // Recreate nodes with CORRECT type
                $nodesToInsert = [];
                foreach ($validated['nodes'] as $node) {
                    $nodeData = $node['data'] ?? [];
                    $nodeType = $this->resolveNodeType($nodeData, $node);

                    $nodesToInsert[] = [
                        'flow_id'      => $flow->id,
                        'reactflow_id' => $node['id'],
                        'type'         => $nodeType,           // ← REAL type now stored
                        'label'        => $nodeData['label'] ?? '',
                        'data'         => json_encode($nodeData),
                        'position'     => json_encode($node['position'] ?? ['x' => 0, 'y' => 0]),
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ];
                }

                if (!empty($nodesToInsert)) {
                    FlowNode::insert($nodesToInsert);
                }

                $edgesToInsert = [];
                foreach ($validated['edges'] as $edge) {
                    $edgesToInsert[] = [
                        'flow_id'       => $flow->id,
                        'source'        => $edge['source']       ?? '',
                        'target'        => $edge['target']       ?? '',
                        'source_handle' => $edge['sourceHandle'] ?? null,
                        'target_handle' => $edge['targetHandle'] ?? null,
                        'data'          => json_encode($edge),
                        'created_at'    => now(),
                        'updated_at'    => now(),
                    ];
                }

                if (!empty($edgesToInsert)) {
                    FlowEdge::insert($edgesToInsert);
                }

                return response()->json(['success' => true, 'message' => 'Flow updated successfully.']);
            });

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Flow not found.'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update flow.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified flow from storage.
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        try {
            $flow = Flow::findOrFail($id);

            // Admin flows cannot be deleted via the user API
            if ($flow->is_admin_flow) {
                return response()->json(['success' => false, 'message' => 'Global flows can only be managed by an admin.'], 403);
            }

            $user = null;
            if ($request->has('user_email')) {
                $user = User::where('email', $request->user_email)->first();
            }

            if (!$user || $flow->user_id !== $user->id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to delete this flow.'], 403);
            }

            $flow->delete();

            return response()->json(['success' => true, 'message' => 'Flow deleted successfully.'], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Flow not found.'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete flow.', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Resolve the actual backend node type from the node data.
     *
     * Priority order:
     *  1. data['nodeType']  — what the frontend builder sets (most reliable)
     *  2. data['type']      — some nodes may use this key
     *  3. 'Console' label   — start node is always 'custom' type
     *  4. 'custom'          — final fallback
     *
     * Known nodeType values from frontend:
     *   'condition', 'send_message', 'delay', 'agent_transfer',
     *   'response_saver', 'disable_autoreply', 'spreadsheet',
     *   'email', 'ai_transfer', 'make_request', 'mysql_query'
     */
    private function resolveNodeType(array $nodeData, array $node): string
    {
        // Prefer data['nodeType'] (set by frontend builder)
        if (!empty($nodeData['nodeType'])) {
            return $nodeData['nodeType'];
        }

        // Fallback to data['type']
        if (!empty($nodeData['type'])) {
            return $nodeData['type'];
        }

        // Console/start node is identified by label
        if (($nodeData['label'] ?? '') === 'Console') {
            return 'custom';
        }

        // Use the top-level 'type' from ReactFlow node if not 'custom'
        $topLevelType = $node['type'] ?? 'custom';
        if ($topLevelType !== 'custom') {
            return $topLevelType;
        }

        return 'custom';
    }
}