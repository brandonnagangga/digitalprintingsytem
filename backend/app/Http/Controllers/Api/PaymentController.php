<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PaymentController extends Controller
{
    public function store(Request $request, Order $order)
    {
        $validated = $request->validate([
            'gcash_number' => 'required|string|max:32',
            'reference_number' => 'required|string|max:128',
            'amount' => 'required|numeric|min:0',
            'proof' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240', // 10MB
        ]);

        $proofPath = null;

        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('payments/proof/'.now()->format('Y/m/d'));
        }

        $payment = Payment::create([
            'order_id' => $order->id,
            'gcash_number' => $validated['gcash_number'],
            'reference_number' => $validated['reference_number'],
            'proof_path' => $proofPath,
            'amount' => $validated['amount'],
            'verified' => false,
        ]);

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'payment_submitted',
            'meta' => [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'amount' => $payment->amount,
            ],
            'created_at' => now(),
        ]);

        return response()->json($payment->fresh('order'), Response::HTTP_CREATED);
    }

    public function verify(Request $request, Payment $payment)
    {
        if ($payment->verified) {
            return response()->json(['message' => 'Payment already verified.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $validated = $request->validate([
            'status' => 'required|in:approved,rejected',
        ]);

        $status = $validated['status'];

        if ($status === 'approved') {
            $payment->update([
                'verified' => true,
                'verified_by' => $request->user()?->id,
                'verified_at' => now(),
            ]);

            $payment->order->update(['status' => 'payment_verified']);
        } else {
            $payment->update([
                'verified' => false,
                'verified_by' => $request->user()?->id,
                'verified_at' => now(),
            ]);
        }

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'payment_'.$status,
            'meta' => [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'amount' => $payment->amount,
            ],
            'created_at' => now(),
        ]);

        return response()->json($payment->fresh('order'));
    }

    public function pendingVerifications()
    {
        $payments = Payment::where('verified', false)
            ->latest()
            ->with(['order.user'])
            ->limit(20)
            ->get();

        return response()->json($payments->map(function (Payment $payment) {
            return [
                'id' => $payment->id,
                'order_number' => $payment->order?->order_number,
                'user_name' => $payment->order?->user?->name ?? 'Guest',
                'amount' => $payment->amount,
                'reference_number' => $payment->reference_number,
                'proof_path' => $payment->proof_path,
                'submitted_at' => optional($payment->created_at)->toISOString(),
            ];
        }));
    }
}
