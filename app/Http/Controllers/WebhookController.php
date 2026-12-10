<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPaymentEvent;
use App\Models\WebhookEvent;
use App\Support\Runtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Under /webhooks/: on AWS Lambda (serverless.offload.routes in cipi.yml).
 *
 * A storm of notifications scales out on Lambda, up to the concurrency you
 * allow (serverless.web.concurrency); past it the proxy answers 503 with
 * Retry-After: 1, which providers retry. The server's PHP-FPM pool never
 * fills up with them. The work itself is queued for the server's worker.
 */
class WebhookController extends Controller
{
    public function payments(Request $request): JsonResponse
    {
        $secret = (string) config('demo.webhook_secret');

        if ($secret === '') {
            return response()->json(['error' => 'WEBHOOK_SECRET is not set'], 503);
        }

        // Nginx and the proxy hand the body over byte for byte, and every
        // header with it: the signature checks on Lambda as it would on the server.
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, (string) $request->header('X-Signature'))) {
            return response()->json(['error' => 'invalid signature'], 401);
        }

        $payload = Validator::make((array) $request->json()->all(), [
            'id' => ['required', 'string', 'max:64'],
            'type' => ['required', 'string', 'max:64'],
            'data' => ['nullable', 'array'],
            'data.invoice' => ['nullable', 'string', 'max:32'],
        ])->validate();

        // Providers send the same event more than once: one row per event id.
        $event = WebhookEvent::createOrFirst(['event_id' => $payload['id']], [
            'type' => $payload['type'],
            'invoice_number' => $payload['data']['invoice'] ?? null,
            'payload' => $payload,
            'received_on' => Runtime::where().':'.Runtime::instance()['id'],
        ]);

        if ($event->wasRecentlyCreated) {
            ProcessPaymentEvent::dispatch($event->id);
        }

        return response()->json([
            'received' => true,
            'duplicate' => ! $event->wasRecentlyCreated,
            'runtime' => Runtime::where(),
        ], 202);
    }
}
