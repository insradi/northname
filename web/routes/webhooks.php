<?php

use App\Http\Controllers\BtcPayController;
use App\Http\Controllers\PayPalController;
use Illuminate\Support\Facades\Route;

// Prefix payments/webhooks (bootstrap/app.php), outside the web middleware. Each gateway checks its own signatures.
// Register these URLs with the gateway: see Admin → Settings → Payments → Test connection.
Route::post('/paypal', [PayPalController::class, 'webhook'])->name('payments.webhooks.paypal');
Route::post('/btcpay', [BtcPayController::class, 'webhook'])->name('payments.webhooks.btcpay');
