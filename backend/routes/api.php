<?php

use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PricingController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['ok' => true, 'ts' => now()->toISOString()]);
});

Route::prefix('v1')->group(function () {
    Route::post('files', [FileController::class, 'store']);

    Route::post('pricing/quote', [PricingController::class, 'quote']);
    Route::get('pricing/rules', [PricingController::class, 'index']);
    Route::post('pricing/rules', [PricingController::class, 'store']);
    Route::patch('pricing/rules/{pricingRule}', [PricingController::class, 'update']);

    Route::post('orders', [OrderController::class, 'store']);
    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{order}', [OrderController::class, 'show']);
    Route::get('users/{user}/orders', [OrderController::class, 'userOrders']);
    Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus']);

    Route::post('orders/{order}/payments', [PaymentController::class, 'store']);
    Route::post('payments/{payment}/verify', [PaymentController::class, 'verify']);

    Route::get('admin/metrics', [OrderController::class, 'metrics']);
    Route::get('admin/queues/payment-verifications', [PaymentController::class, 'pendingVerifications']);
    Route::get('admin/queues/print', [OrderController::class, 'printQueue']);
});
