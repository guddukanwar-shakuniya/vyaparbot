<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $query = User::query()->with('plan');

        // Global Search
        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        // Advanced Filter
        if ($request->has('filter_column') && $request->has('filter_value')) {
            $column = $request->filter_column;
            $value = $request->filter_value;
            $operator = $request->filter_operator ?? 'contains';

            // Map frontend columns to DB columns if needed
            $dbColumn = $column;
            if ($column === 'plan') {
                // Handle relationship filtering later if needed, or join
                // For now, let's assume simple filtering on user table columns or skip complex relation filtering
            } else {
                switch ($operator) {
                    case 'contains':
                        $query->where($dbColumn, 'like', "%{$value}%");
                        break;
                    case 'equals':
                        $query->where($dbColumn, '=', $value);
                        break;
                    case 'startsWith':
                        $query->where($dbColumn, 'like', "{$value}%");
                        break;
                    case 'endsWith':
                        $query->where($dbColumn, 'like', "%{$value}");
                        break;
                    case 'isEmpty':
                        $query->where(function($q) use ($dbColumn) {
                            $q->whereNull($dbColumn)->orWhere($dbColumn, '');
                        });
                        break;
                    case 'isNotEmpty':
                        $query->where(function($q) use ($dbColumn) {
                            $q->whereNotNull($dbColumn)->where($dbColumn, '!=', '');
                        });
                        break;
                }
            }
        }

        $perPage = $request->input('per_page', 10);
        $users = $query->latest()->paginate($perPage);

        // Transform data to match frontend expectations
        $users->getCollection()->transform(function ($user) {
            return [
                'id'              => $user->id,
                'name'            => $user->name,
                'email'           => $user->email,
                'mobile'          => $user->mobile,
                'role'            => $user->role ?? 'user',
                'created_at'      => $user->created_at->format('Y-m-d'),
                'timezone'        => $user->timezone ?? 'Asia/Kolkata',
                'plan'            => $user->plan ? $user->plan->title : 'NA',
                'plan_expiring'   => $user->plan_validity ? \Carbon\Carbon::parse($user->plan_validity)->format('d M Y') : 'NA',
                'crm_customer_id' => $user->crm_customer_id,
                'auto_login'      => true,
            ];
        });
        
        return response()->json([
            'success' => true,
            'data' => $users
        ]);
    }

    public function update(Request $request, $id)
    {
        $user = User::find($id);
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'User not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $id,
            'mobile' => 'nullable|string|max:20',
            'password' => 'nullable|string|min:6',
            'plan_id' => 'nullable|exists:subscription_plans,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        if ($request->has('name')) $user->name = $request->name;
        if ($request->has('email')) $user->email = $request->email;
        if ($request->has('mobile')) $user->mobile = $request->mobile;
        if ($request->filled('password')) {
            $user->password = Hash::make($request->password);
        }

        if ($request->has('plan_id') && $request->plan_id) {
            $user->subscription_plan_id = $request->plan_id;
            // You might want to update plan_validity here based on the plan duration
             $plan = SubscriptionPlan::find($request->plan_id);
             if ($plan) {
                 $user->plan_validity = now()->addDays($plan->duration_days);
             }
        }

        $user->save();

        return response()->json(['success' => true, 'message' => 'User updated successfully']);
    }

    public function destroy($id)

    {

        $user = User::find($id);

        if (!$user) {

            return response()->json(['success' => false, 'message' => 'User not found'], 404);

        }



        $user->delete();

        return response()->json(['success' => true, 'message' => 'User deleted successfully']);

    }



    public function autoLogin($id)

    {

        $user = User::find($id);

        if (!$user) {

            return response()->json(['success' => false, 'message' => 'User not found'], 404);

        }



        if (empty($user->login_token)) {

            $user->login_token = \Illuminate\Support\Str::random(60);

            $user->save();

        }



        return response()->json([

            'success' => true,

            'data' => [

                'login_token' => $user->login_token,

                'name' => $user->name,

                'email' => $user->email

            ]

        ]);

    }



    public function export(Request $request)
    {
        $query = User::query()->with('plan');

        // Apply same filters as index
         if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        $users = $query->get();

        $headers = [
            "Content-type" => "text/csv",
            "Content-Disposition" => "attachment; filename=users_export.csv",
            "Pragma" => "no-cache",
            "Cache-Control" => "must-revalidate, post-check=0, pre-check=0",
            "Expires" => "0"
        ];

        $columns = ['ID', 'Name', 'Email', 'Mobile', 'Plan', 'Plan Expiring', 'Created At'];

        $callback = function() use ($users, $columns) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $columns);

            foreach($users as $user) {
                fputcsv($file, [
                    $user->id,
                    $user->name,
                    $user->email,
                    $user->mobile,
                    $user->plan ? $user->plan->title : 'NA',
                    $user->plan_validity ? \Carbon\Carbon::parse($user->plan_validity)->format('d M Y') : 'NA',
                    $user->created_at->format('Y-m-d H:i:s')
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}