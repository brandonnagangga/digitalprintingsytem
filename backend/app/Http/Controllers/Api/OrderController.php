<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\File;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $query = Order::query()
            ->with(['user', 'items.file', 'payments'])
            ->latest();

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->query('to'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function (Builder $builder) use ($search) {
                $builder->where('order_number', 'like', "%{$search}%")
                    ->orWhereHas('user', function (Builder $user) use ($search) {
                        $user->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        return $query->paginate(20);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'pickup_time' => 'nullable|date',
            'delivery_address' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.file_id' => 'required|exists:files,id',
            'items.*.copies' => 'required|integer|min:1',
            'items.*.paper_size' => 'nullable|string|max:32',
            'items.*.color_mode' => 'nullable|string|max:32',
            'items.*.sides' => 'nullable|string|max:32',
            'items.*.binding' => 'nullable|string|max:64',
            'items.*.lamination' => 'boolean',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        $userId = Arr::get($validated, 'user_id', $request->user()?->id);

        $order = DB::transaction(function () use ($validated, $userId) {
            $orderNumber = 'ORD-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(4));

            $order = Order::create([
                'user_id' => $userId,
                'order_number' => $orderNumber,
                'status' => 'pending_payment',
                'pickup_time' => Arr::get($validated, 'pickup_time'),
                'delivery_address' => Arr::get($validated, 'delivery_address'),
            ]);

            $total = 0;

            foreach ($validated['items'] as $itemData) {
                $file = File::find($itemData['file_id']);

                $unitPrice = $itemData['unit_price'] ?? 0;
                $subtotal = $unitPrice * $itemData['copies'];
                $total += $subtotal;

                OrderItem::create([
                    'order_id' => $order->id,
                    'file_id' => $file->id,
                    'copies' => $itemData['copies'],
                    'paper_size' => Arr::get($itemData, 'paper_size'),
                    'color_mode' => Arr::get($itemData, 'color_mode'),
                    'sides' => Arr::get($itemData, 'sides'),
                    'binding' => Arr::get($itemData, 'binding'),
                    'lamination' => Arr::get($itemData, 'lamination', false),
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ]);
            }

            $order->update(['total_amount' => $total]);

            AuditLog::create([
                'user_id' => $order->user_id,
                'action' => 'order_created',
                'meta' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'total' => $total,
                ],
                'created_at' => now(),
            ]);

            return $order->fresh(['user', 'items.file', 'payments']);
        });

        return response()->json($order, Response::HTTP_CREATED);
    }

    public function show(Order $order)
    {
        return $order->load(['user', 'items.file', 'payments']);
    }

    public function userOrders(User $user)
    {
        return $user->orders()->with(['items.file', 'payments'])->latest()->paginate(15);
    }

    public function updateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => 'required|string|in:pending_payment,payment_verified,printing,ready_for_pickup,out_for_delivery,completed,cancelled',
        ]);

        $order->update(['status' => $validated['status']]);

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'order_status_updated',
            'meta' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $validated['status'],
            ],
            'created_at' => now(),
        ]);

        return response()->json($order->fresh(['user', 'items.file', 'payments']));
    }

    public function metrics()
    {
        $today = now()->startOfDay();
        $monthStart = now()->startOfMonth();

        $statusCounts = Order::select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->get();

        $dailySales = Payment::where('verified', true)
            ->whereDate('verified_at', '>=', $today)
            ->sum('amount');

        $monthlySales = Payment::where('verified', true)
            ->whereDate('verified_at', '>=', $monthStart)
            ->sum('amount');

        $topPrintTypes = OrderItem::select('color_mode', DB::raw('COUNT(*) as count'))
            ->groupBy('color_mode')
            ->orderByDesc('count')
            ->take(5)
            ->get();

        return response()->json([
            'totals' => [
                'orders' => Order::count(),
                'customers' => User::count(),
            ],
            'sales' => [
                'today' => $dailySales,
                'month' => $monthlySales,
            ],
            'status_counts' => $statusCounts,
            'top_print_types' => $topPrintTypes,
        ]);
    }

    public function printQueue()
    {
        $orders = Order::whereIn('status', ['payment_verified', 'printing'])
            ->with(['user', 'items.file'])
            ->orderByRaw("FIELD(status, 'payment_verified', 'printing')")
            ->latest()
            ->limit(20)
            ->get();

        return response()->json($orders->map(function (Order $order) {
            return [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'user_name' => $order->user?->name ?? 'Guest',
                'files' => $order->items->map(function (OrderItem $item) {
                    return [
                        'filename' => $item->file?->original_filename,
                        'copies' => $item->copies,
                        'media_type' => $item->file?->media_type,
                    ];
                }),
                'submitted_at' => optional($order->created_at)->toISOString(),
            ];
        }));
    }
}
