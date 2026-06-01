<?php

namespace App\Http\Controllers;

use App\Models\Agents;
use App\Models\AgentTask;
use App\Models\User;
use App\Models\AgentTaskComment;

use Illuminate\Http\Request;

class AgentTaskController extends Controller
{
    // ------------------------------------------------------
    // LIST ALL TASKS
    // ------------------------------------------------------
    public function index(Request $request)
    {
        // Enforce user-wise isolation: only return tasks for agents belonging to the requesting user
        $user = User::where('email', $request->user_email)->first();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        $userAgentIds = \App\Models\Agents::where('user_id', $user->id)->pluck('id');

        $tasks = AgentTask::with(['agent', 'comments'])
            ->whereIn('agent_id', $userAgentIds)
            ->when($request->agent_id, fn($q) => $q->where('agent_id', $request->agent_id))
            ->when($request->status, fn($q) => $q->where('status', $request->status))
            ->latest()
            ->get()
            ->map(function ($t) {

                $latestComment = $t->comments->sortByDesc('id')->first();

                return [
                    'id'              => $t->id,
                    'agent_email'     => $t->agent->email ?? 'N/A',
                    'agent_name'      => $t->agent->name ?? 'N/A',

                    'title'           => $t->title,
                    'description'     => $t->description,

                    'status'          => $t->status,
                    'agent_comments'  => $latestComment->comment ?? '-',

                    'added_on'        => $t->created_at->format('Y-m-d H:i'),
                    'total_comments'  => $t->comments->count(),
                ];
            });

        return response()->json([
            'success' => true,
            'tasks' => $tasks
        ]);
    }


    // ------------------------------------------------------
    // CREATE TASK
    // ------------------------------------------------------
    public function store(Request $request)
    {
        $request->validate([
            'agent_id'    => 'required|exists:agents,id',
            'title'       => 'required|string|max:255',
            'description' => 'required|string',
        ]);

        // who created the task? resolved from X-User-Email header via middleware
        $creator = User::where('email', $request->user_email)->first();
        if (!$creator) {
            return response()->json(['success' => false, 'message' => 'Session expired or invalid credentials. Please log in again.'], 401);
        }

        // Ownership check: the target agent must belong to the requesting user
        $agent = \App\Models\Agents::where('id', $request->agent_id)
                    ->where('user_id', $creator->id)
                    ->first();
        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found or does not belong to your account'], 403);
        }

        $task = AgentTask::create([
            'agent_id'    => $request->agent_id,
            'created_by'  => $creator->id,
            'title'       => $request->title,
            'description' => $request->description,
            'status'      => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Task added',
            'task'    => $task
        ]);
    }


    // ------------------------------------------------------
    // UPDATE TASK
    // ------------------------------------------------------
    public function update(Request $request, $taskId)
    {
        $task = AgentTask::find($taskId);
        if (!$task) return response()->json(['success' => false, 'message' => 'Task not found'], 404);

        $request->validate([
            'title'       => 'required|string',
            'description' => 'required|string',
            'status'      => 'required|string|in:pending,completed',
            'agent_comment' => 'nullable|string',
        ]);

        $task->update([
            'title'       => $request->title,
            'description' => $request->description,    // FIXED
            'status'      => $request->status,
        ]);

        return response()->json(['success' => true, 'message' => 'Task updated']);
    }


    // ------------------------------------------------------
    // DELETE TASK
    // ------------------------------------------------------
    public function destroy($taskId)
    {
        $task = AgentTask::find($taskId);
        if (!$task) return response()->json(['success' => false, 'message' => 'Task not found'], 404);

        $task->delete();

        return response()->json(['success' => true, 'message' => 'Task deleted']);
    }


    // ------------------------------------------------------
    // SHOW COMMENTS
    // ------------------------------------------------------
    public function showComments($taskId)
    {
        $task = AgentTask::with('comments.agent')->find($taskId);

        if (!$task)
            return response()->json(['success' => false, 'message' => 'Task not found'], 404);

        return response()->json([
            'success'  => true,
            'comments' => $task->comments
        ]);
    }

    public function comments($taskId)
    {
        $task = AgentTask::with(['comments.agent'])->find($taskId);

        if (!$task) {
            return response()->json([
                'success' => false,
                'message' => 'Task not found'
            ], 404);
        }

        $comments = $task->comments->map(function ($c) {
            return [
                'id'        => $c->id,
                'comment'   => $c->comment,
                'agent_id'  => $c->agent_id,
                'agent_name'=> $c->agent->name ?? 'Unknown',
                'agent_email'=> $c->agent->email ?? 'Unknown',
                'created_at'=> $c->created_at->format('Y-m-d H:i'),
            ];
        });

        return response()->json([
            'success'  => true,
            'task_id'  => $taskId,
            'comments' => $comments
        ]);
    }

    public function addComment(Request $request, $taskId)
    {
        // 1️⃣ Validate
        $request->validate([
            'comment'     => 'required|string',
            'created_by'  => 'required|email'
        ]);

        // 2️⃣ Get task
        $task = AgentTask::find($taskId);
        if (!$task) {
            return response()->json(['success' => false, 'message' => 'Task not found'], 404);
        }

        // 3️⃣ Find the agent using the email
        $agent = Agents::where('email', $request->created_by)->first();

        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found'], 404);
        }

        // 4️⃣ Create the comment
        $comment = AgentTaskComment::create([
            'task_id'  => $task->id,
            'agent_id' => $agent->id,
            'comment'  => $request->comment,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Comment added successfully',
            'comment' => $comment
        ]);
    }


}
