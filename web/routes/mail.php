<?php

use App\Http\Controllers\SesWebhookController;
use Illuminate\Support\Facades\Route;

// Prefix mail/webhooks (bootstrap/app.php), outside the web middleware. Subscribe this URL, over HTTPS, to the SNS
// topic Amazon SES reports to, and put the topic's ARN in Admin → Settings → Email.
Route::post('/ses', SesWebhookController::class)->name('mail.webhooks.ses');
