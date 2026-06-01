<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Flow;
use App\Models\FlowNode;
use App\Models\FlowEdge;
use Illuminate\Support\Facades\DB;

class FlowController extends Controller
{
    // ──────────────────────────────────────────────────────────────────────────
    // Shared: transform DB flow → frontend-ready array with nodes + edges
    // ──────────────────────────────────────────────────────────────────────────
    private function transformFlow(Flow $flow): array
    {
        $nodes = $flow->nodes->map(function ($node) {
            $data     = is_string($node->data)     ? json_decode($node->data,     true) : ($node->data     ?? []);
            $position = is_string($node->position) ? json_decode($node->position, true) : ($node->position ?? []);
            $data     = is_array($data)     ? $data     : [];
            $position = is_array($position) ? $position : ['x' => 0, 'y' => 0];

            return [
                'id'       => $node->reactflow_id,
                'type'     => 'custom',
                'position' => $position,
                'data'     => $data,
            ];
        })->values();

        $edges = $flow->edges->map(function ($edge) {
            $edgeData = is_string($edge->data) ? json_decode($edge->data, true) : ($edge->data ?? []);
            $edgeData = is_array($edgeData) ? $edgeData : [];

            return [
                'id'           => $edgeData['id'] ?? ($edge->source . '-' . $edge->target),
                'source'       => $edge->source,
                'target'       => $edge->target,
                'sourceHandle' => $edge->source_handle,
                'targetHandle' => $edge->target_handle,
                'type'         => $edgeData['type']  ?? 'default',
                'style'        => $edgeData['style'] ?? ['strokeWidth' => 2, 'stroke' => '#3b82f6'],
                ...$edgeData,
            ];
        })->values();

        return [
            'id'           => $flow->id,
            'name'         => $flow->name,
            'description'  => $flow->description,
            'status'       => $flow->status ?? 'inactive',
            'is_admin_flow'=> (bool) $flow->is_admin_flow,
            'nodes'        => $nodes,
            'edges'        => $edges,
            'created_at'   => $flow->created_at,
            'updated_at'   => $flow->updated_at,
        ];
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Resolve real node type from node data (same logic as user FlowController)
    // ──────────────────────────────────────────────────────────────────────────
    private function resolveNodeType(array $nodeData, array $node): string
    {
        if (!empty($nodeData['nodeType'])) return $nodeData['nodeType'];
        if (!empty($nodeData['type']))     return $nodeData['type'];
        if (($nodeData['label'] ?? '') === 'Console') return 'custom';
        $topLevel = $node['type'] ?? 'custom';
        return $topLevel !== 'custom' ? $topLevel : 'custom';
    }

    // ──────────────────────────────────────────────────────────────────────────
    // GET /api/admin/flow  – list all admin flows
    // ──────────────────────────────────────────────────────────────────────────
    public function index(): JsonResponse
    {
        try {
            $flows = Flow::with(['nodes', 'edges'])
                ->where('is_admin_flow', true)
                ->orderByDesc('created_at')
                ->get();

            return response()->json([
                'success' => true,
                'data'    => $flows->map(fn($f) => $this->transformFlow($f))->values(),
                'message' => $flows->isEmpty() ? 'No admin flows found.' : 'Admin flows fetched successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch admin flows.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // GET /api/admin/flow/{id}  – show one admin flow
    // ──────────────────────────────────────────────────────────────────────────
    public function show($id): JsonResponse
    {
        try {
            $flow = Flow::with(['nodes', 'edges'])
                ->where('is_admin_flow', true)
                ->findOrFail($id);

            return response()->json([
                'success' => true,
                'data'    => $this->transformFlow($flow),
                'message' => 'Admin flow fetched successfully.',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => 'Admin flow not found.'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to fetch admin flow.', 'error' => $e->getMessage()], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // POST /api/admin/flow  – create a new admin flow
    // ──────────────────────────────────────────────────────────────────────────
    public function store(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'name'        => 'required|string|max:255',
                'description' => 'nullable|string|max:1000',
                'status'      => 'nullable|string|in:active,inactive',
                'nodes'       => 'required|array',
                'edges'       => 'required|array',
            ]);

            return DB::transaction(function () use ($validated) {
                $flow = Flow::create([
                    'name'          => $validated['name'],
                    'description'   => $validated['description'] ?? null,
                    'status'        => $validated['status'] ?? 'inactive',
                    'is_admin_flow' => true,
                    'user_id'       => null,   // admin flows have no owner
                ]);

                $nodesToInsert = [];
                foreach ($validated['nodes'] as $node) {
                    $nodeData = $node['data'] ?? [];
                    $nodesToInsert[] = [
                        'flow_id'      => $flow->id,
                        'reactflow_id' => $node['id'],
                        'type'         => $this->resolveNodeType($nodeData, $node),
                        'label'        => $nodeData['label'] ?? '',
                        'data'         => json_encode($nodeData),
                        'position'     => json_encode($node['position'] ?? ['x' => 0, 'y' => 0]),
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ];
                }
                if (!empty($nodesToInsert)) FlowNode::insert($nodesToInsert);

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
                if (!empty($edgesToInsert)) FlowEdge::insert($edgesToInsert);

                return response()->json([
                    'success' => true,
                    'message' => 'Admin flow created successfully.',
                    'data'    => $this->transformFlow($flow->load(['nodes', 'edges'])),
                ], 201);
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create admin flow.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // PUT /api/admin/flow/{id}  – update an admin flow
    // ──────────────────────────────────────────────────────────────────────────
    public function update(Request $request, $id): JsonResponse
    {
        try {
            $flow = Flow::where('is_admin_flow', true)->findOrFail($id);

            $validated = $request->validate([
                'name'        => 'required|string|max:255',
                'description' => 'nullable|string|max:1000',
                'status'      => 'nullable|string|in:active,inactive',
                'nodes'       => 'required|array',
                'edges'       => 'required|array',
            ]);

            return DB::transaction(function () use ($flow, $validated) {
                $flow->update([
                    'name'        => $validated['name'],
                    'description' => $validated['description'] ?? $flow->description,
                    'status'      => $validated['status']      ?? $flow->status,
                ]);

                $flow->nodes()->delete();
                $flow->edges()->delete();

                $nodesToInsert = [];
                foreach ($validated['nodes'] as $node) {
                    $nodeData = $node['data'] ?? [];
                    $nodesToInsert[] = [
                        'flow_id'      => $flow->id,
                        'reactflow_id' => $node['id'],
                        'type'         => $this->resolveNodeType($nodeData, $node),
                        'label'        => $nodeData['label'] ?? '',
                        'data'         => json_encode($nodeData),
                        'position'     => json_encode($node['position'] ?? ['x' => 0, 'y' => 0]),
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ];
                }
                if (!empty($nodesToInsert)) FlowNode::insert($nodesToInsert);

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
                if (!empty($edgesToInsert)) FlowEdge::insert($edgesToInsert);

                return response()->json([
                    'success' => true,
                    'message' => 'Admin flow updated successfully.',
                    'data'    => $this->transformFlow($flow->load(['nodes', 'edges'])),
                ]);
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => 'Admin flow not found.'], 404);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to update admin flow.', 'error' => $e->getMessage()], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // DELETE /api/admin/flow/{id}  – delete an admin flow
    // ──────────────────────────────────────────────────────────────────────────
    public function destroy($id): JsonResponse
    {
        try {
            $flow = Flow::where('is_admin_flow', true)->findOrFail($id);
            $flow->delete();

            return response()->json(['success' => true, 'message' => 'Admin flow deleted successfully.']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => 'Admin flow not found.'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete admin flow.', 'error' => $e->getMessage()], 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // PATCH /api/admin/flow/{id}/toggle-status  – toggle active/inactive
    // ──────────────────────────────────────────────────────────────────────────
    public function toggleStatus($id): JsonResponse
    {
        try {
            $flow = Flow::where('is_admin_flow', true)->findOrFail($id);
            $flow->status = $flow->status === 'active' ? 'inactive' : 'active';
            $flow->save();

            return response()->json([
                'success' => true,
                'message' => 'Flow status updated.',
                'data'    => ['id' => $flow->id, 'status' => $flow->status],
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return response()->json(['success' => false, 'message' => 'Admin flow not found.'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to toggle status.', 'error' => $e->getMessage()], 500);
        }
    }
}
