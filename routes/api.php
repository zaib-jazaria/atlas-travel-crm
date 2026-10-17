<?php

use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify']);
Route::post('/v1/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:120,1');
