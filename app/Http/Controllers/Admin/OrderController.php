<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $query = Order::query()->with(['user', 'subscriptionPlan']);

        // Global Search
        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            })
            ->orWhere('pay_type', 'like', "%{$search}%")
            ->orWhere('transaction_id', 'like', "%{$search}%");
        }

        // Advanced Filter
        if ($request->has('filter_column') && $request->has('filter_value')) {
            $column = $request->filter_column;
            $value = $request->filter_value;
            $operator = $request->filter_operator ?? 'contains';

            switch ($operator) {
                case 'contains':
                    $query->where($column, 'like', "%{$value}%");
                    break;
                case 'equals':
                    $query->where($column, '=', $value);
                    break;
                case 'startsWith':
                    $query->where($column, 'like', "{$value}%");
                    break;
                case 'endsWith':
                    $query->where($column, 'like', "%{$value}");
                    break;
                case 'isEmpty':
                    $query->where(function($q) use ($column) {
                        $q->whereNull($column)->orWhere($column, '');
                    });
                    break;
                case 'isNotEmpty':
                    $query->where(function($q) use ($column) {
                        $q->whereNotNull($column)->where($column, '!=', '');
                    });
                    break;
            }
        }

        $perPage = $request->input('per_page', 10);
        $orders = $query->latest()->paginate($perPage);

        // Transform data to match frontend expectations
        $orders->getCollection()->transform(function ($order) {
            return [
                'id'                 => $order->id,
                'pay_type'           => $order->pay_type,
                'amount'             => $order->amount,
                'status'             => $order->status,
                'name'               => $order->user ? $order->user->name : 'N/A',
                'email'              => $order->user ? $order->user->email : 'N/A',
                'date'               => $order->created_at ? $order->created_at->format('d/m/y | h:iA') : 'N/A',
                'transaction_id'     => $order->transaction_id,
                'bd_order_id'        => $order->bd_order_id,
                'bd_transaction_id'  => $order->bd_transaction_id,
                'crm_invoice_id'     => $order->crm_invoice_id,
                'crm_invoice_number' => $order->crm_invoice_number,
                'plan_title'         => $order->subscriptionPlan ? $order->subscriptionPlan->title : 'N/A',
                'paid_at'            => $order->paid_at ? \Carbon\Carbon::parse($order->paid_at)->format('d/m/y | h:iA') : null,
                'remark'             => $order->remark,
                'created_at'         => $order->created_at,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $orders
        ]);
    }

    public function destroy($id)
    {
        $order = Order::find($id);
        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        $order->delete();

        return response()->json(['success' => true, 'message' => 'Order deleted successfully']);
    }

    public function export(Request $request)
    {
        $query = Order::query()->with(['user', 'subscriptionPlan']);

        // Apply same filters as index
        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            })
            ->orWhere('pay_type', 'like', "%{$search}%")
            ->orWhere('transaction_id', 'like', "%{$search}%");
        }

        $orders = $query->latest()->get();

        $headers = [
            "Content-type" => "text/csv",
            "Content-Disposition" => "attachment; filename=orders_export.csv",
            "Pragma" => "no-cache",
            "Cache-Control" => "must-revalidate, post-check=0, pre-check=0",
            "Expires" => "0"
        ];

        $columns = ['ID', 'Payment Type', 'Amount', 'Status', 'Name', 'Email', 'Transaction ID', 'Date'];

        $callback = function() use ($orders, $columns) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $columns);

            foreach($orders as $order) {
                fputcsv($file, [
                    $order->id,
                    $order->pay_type,
                    $order->amount,
                    $order->status,
                    $order->user ? $order->user->name : 'N/A',
                    $order->user ? $order->user->email : 'N/A',
                    $order->transaction_id,
                    $order->created_at ? $order->created_at->format('d/m/y h:iA') : 'N/A'
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
