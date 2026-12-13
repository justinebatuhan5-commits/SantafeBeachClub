<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GeminiLiveVoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VoiceAssistantController extends Controller
{
    public function __construct(
        protected GeminiLiveVoiceService $voiceService
    ) {}

    /**
     * Mint a single-use, server-constrained Gemini Live ephemeral token.
     */
    public function startSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'language'          => 'nullable|string|max:40',
            'resumption_handle' => 'nullable|string|max:512',
            'session_token'     => 'nullable|string|size:64',
        ]);

        $res = $this->voiceService->createEphemeralSession(
            $validated['language'] ?? null,
            $validated['resumption_handle'] ?? null,
            $validated['session_token'] ?? null
        );

        $status = !empty($res['success'])
            ? 200
            : (($res['code'] ?? '') === 'not_configured' || ($res['code'] ?? '') === 'disabled' ? 503 : 502);

        return response()->json($res, $status)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Execute a whitelisted read-only MySQL resort tool invoked by Gemini Live.
     */
    public function executeTool(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:60',
            'args' => 'nullable|array',
        ]);

        $res = $this->voiceService->executeTool(
            $validated['name'],
            $validated['args'] ?? []
        );

        return response()->json($res, !empty($res['success']) ? 200 : 400);
    }

    /**
     * Persist a finalized voice turn transcript (PII-masked) into chatbot_messages.
     */
    public function logTurn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role'          => 'required|in:user,model',
            'text'          => 'required|string|max:2000',
            'language'      => 'nullable|string|max:40',
            'session_token' => 'nullable|string|size:64',
        ]);

        $res = $this->voiceService->logTranscript(
            $validated['session_token'] ?? null,
            $validated['role'],
            $validated['text'],
            $validated['language'] ?? null
        );

        return response()->json($res);
    }

    /**
     * AI Speech-to-Text Voice Dictation (converts recorded audio into editable text).
     */
    public function transcribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'audio_base64' => 'required|string|max:5600000',
            'mime_type'    => 'required|string|max:80',
            'language'     => 'nullable|string|max:40',
        ]);

        $res = $this->voiceService->transcribeAudio(
            $validated['audio_base64'],
            $validated['mime_type'],
            $validated['language'] ?? null
        );

        $status = !empty($res['success'])
            ? 200
            : (in_array($res['code'] ?? '', ['invalid_mime', 'empty_audio', 'audio_too_short', 'audio_too_large'], true)
                ? 400
                : (($res['code'] ?? '') === 'not_configured' ? 503 : 502));

        return response()->json($res, $status);
    }

    /**
     * Record clean voice session termination.
     */
    public function endSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_token' => 'nullable|string|size:64',
        ]);

        return response()->json(
            $this->voiceService->endSession($validated['session_token'] ?? null)
        );
    }
}
