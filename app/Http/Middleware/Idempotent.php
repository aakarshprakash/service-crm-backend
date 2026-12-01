<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Save once, even when the app sends it twice. On a slow connection the app can give up waiting
 * while the server still saves; the user presses Save again and a copy is made. The apps send the
 * same Idempotency-Key when they resend the same save, so the repeat gets the first answer back.
 */
class Idempotent
{
    private const KEEP_SECONDS = 86400;

    private const LOCK_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key');
        if ($request->method() !== 'POST' || $key === '' || strlen($key) > 100 || ! $request->user()) {
            return $next($request);
        }

        $id = 'idem:'.$request->user()->id.':'.hash('sha256', $request->path()."\n".$key);
        if ($saved = Cache::get($id)) {
            return response($saved['body'], $saved['status'], ['Content-Type' => $saved['type'], 'Idempotent-Replayed' => 'true']);
        }

        $lock = Cache::lock($id.':lock', self::LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json([
                'message' => 'Your earlier save is still being processed. Wait a moment, then check before saving again.',
                'code' => 'save_in_progress',
            ], 409);
        }

        try {
            $response = $next($request);
            // Only a finished save is replayed; a validation error or failure may be fixed and sent again.
            if ($response->isSuccessful() && is_string($response->getContent())) {
                Cache::put($id, [
                    'status' => $response->getStatusCode(),
                    'type' => $response->headers->get('Content-Type', 'application/json'),
                    'body' => $response->getContent(),
                ], self::KEEP_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
