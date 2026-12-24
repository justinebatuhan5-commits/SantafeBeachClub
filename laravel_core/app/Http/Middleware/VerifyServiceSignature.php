<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifyServiceSignature
{
    /**
     * Handle internal inter-service requests (Vanilla PHP <-> Laravel Core)
     * using HMAC-SHA256 service signatures or validated Sanctum Bearer tokens.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Check if authenticated via Sanctum token (explicitly using sanctum guard)
        $sanctumUser = Auth::guard('sanctum')->user();
        if ($sanctumUser) {
            Auth::shouldUse('sanctum');
            return $next($request);
        }

        // Allow if already authenticated on the active session/test guard
        if ($request->user()) {
            return $next($request);
        }

        // Check HMAC-SHA256 internal service signature when secret is configured
        $secret = (string) (config('services.internal_bridge.secret') ?? env('INTERNAL_SERVICE_SECRET', ''));
        $providedSignature = $request->header('X-Service-Signature');
        $timestamp = $request->header('X-Service-Timestamp');

        if ($secret !== '' && is_string($providedSignature) && $providedSignature !== '' && is_string($timestamp) && ctype_digit($timestamp)) {
            $age = abs(time() - (int) $timestamp);
            if ($age <= 300) {
                $body = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true) ? '' : $request->getContent();
                $payload = $timestamp . '.' . $request->method() . '.' . $request->getPathInfo() . '.' . $body;
                $expectedSignature = hash_hmac('sha256', $payload, $secret);

                if (hash_equals($expectedSignature, $providedSignature)) {
                    return $next($request);
                }
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'Unauthorized service request. Missing or invalid authentication credentials.',
        ], 401);
    }
}
