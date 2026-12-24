<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AccommodationController;
use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\ChatbotController;
use App\Http\Controllers\Api\VoiceAssistantController;

/*
|--------------------------------------------------------------------------
| Santa Fe Beach Club API Routes
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {
    // -------------------------------------------------------------
    // Public Endpoints (Rate Limited)
    // -------------------------------------------------------------
    Route::middleware('throttle:60,1')->group(function () {
        // Health check
        Route::get('/ping', function () {
            return response()->json([
                'status'    => 'ok',
                'system'    => 'Santa Fe Beach Accommodation System (Laravel Core)',
                'timestamp' => now()->toIso8601String(),
            ]);
        });

        // Public accommodations browse & availability check
        Route::get('/accommodations', [AccommodationController::class, 'index']);
        Route::post('/accommodations/check-availability', [AccommodationController::class, 'checkAvailability']);

        // Public price estimation & guest reservation submission
        Route::post('/reservations/calculate', [ReservationController::class, 'calculate']);
        Route::post('/reservations', [ReservationController::class, 'store']);

        // Auth Login
        Route::post('/auth/login', [AuthController::class, 'login']);

        // Phase 7: Multilingual AI Chatbot (Gemini API with rate limiting)
        Route::post('/chatbot/message', [ChatbotController::class, 'message']);

        // Real-Time Multilingual AI Voice Assistant (Gemini Live API ephemeral tokens & DB tools)
        Route::post('/voice/tool', [VoiceAssistantController::class, 'executeTool']);
        Route::post('/voice/transcript', [VoiceAssistantController::class, 'logTurn']);
        Route::post('/voice/session/end', [VoiceAssistantController::class, 'endSession']);
    });

    // AI Speech-to-Text Voice Dictation (ASR)
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('/voice/transcribe', [VoiceAssistantController::class, 'transcribe']);
    });

    // Tighter rate limit for minting short-lived Gemini Live voice session tokens
    Route::middleware('throttle:15,10')->group(function () {
        Route::post('/voice/session', [VoiceAssistantController::class, 'startSession']);
    });

    // -------------------------------------------------------------
    // Authenticated User Operations (Sanctum)
    // -------------------------------------------------------------
    Route::middleware(['auth:sanctum'])->group(function () {
        // Auth management
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
    });

    // -------------------------------------------------------------
    // Authenticated / Protected Operations (Sanctum or HMAC Service Bridge)
    // -------------------------------------------------------------
    Route::middleware(['service.bridge'])->group(function () {
        // Receptionist & Admin operations
        Route::get('/reservations', [ReservationController::class, 'index']);
        Route::post('/reservations/{id}/confirm', [ReservationController::class, 'confirm']);
        Route::post('/reservations/{id}/cancel', [ReservationController::class, 'cancel']);
        Route::post('/reservations/{id}/checkin', [ReservationController::class, 'checkIn']);
        Route::post('/reservations/{id}/checkout', [ReservationController::class, 'checkOut']);

        // Accommodation unit status management
        Route::post('/accommodations/maintenance', [AccommodationController::class, 'setMaintenance']);

        // Automation Management & Scheduled Operations (Restricted)
        Route::get('/automation', [AutomationController::class, 'index']);
        Route::post('/automation/trigger', [AutomationController::class, 'trigger']);
    });
});
