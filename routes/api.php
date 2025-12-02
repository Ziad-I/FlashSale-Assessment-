<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\HoldController;

Route::apiResource('products', ProductController::class);
Route::post('holds', [HoldController::class, 'store']);
Route::post('orders', [App\Http\Controllers\Api\OrderController::class, 'store']);
Route::post('payments/webhook', [App\Http\Controllers\Api\PaymentController::class, 'store']);
