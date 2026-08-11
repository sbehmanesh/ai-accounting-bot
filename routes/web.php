<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Messaging webhooks (spec: messaging-platforms; brief §23). These are POST
// endpoints excluded from CSRF in bootstrap/app.php; each is rate-limited and
// verified per-platform before any side effect.
Route::post('/webhooks/telegram', [WebhookController::class, 'telegram'])
    ->middleware('throttle:120,1');

Route::post('/webhooks/bale', [WebhookController::class, 'bale'])
    ->middleware('throttle:120,1');
