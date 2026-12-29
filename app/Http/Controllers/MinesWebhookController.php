<?php

namespace App\Http\Controllers;

use App\Models\IntegrationWebhookDelivery;
use App\Models\MinesConnection;
use App\Services\Mines\WebhookApplier;
use App\Services\Mines\WebhookSignature;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use PDOException;
use Throwable;

/**
 * POST /webhooks/mines/{connection} — signed deliveries from Dot.Mines.
 * Order: find connection → verify signature → store → dedupe → apply.
 *
 * EA-3 (S-10, F-04):
 * - an unknown connection, a connection with no secret and a bad signature all get the same 401, so the endpoint does not
 *   say which connection ids exist;
 * - deliveries are de-duplicated by a hash of the SIGNED body, not by the unsigned X-Mines-Delivery header, so a captured
 *   delivery replayed inside the signature window with a new header is still a duplicate;
 * - a poison payload is stored as failed and answered 2xx, so Dot.Mines never retries it; a transient database failure is
 *   answered 503 so Dot.Mines redelivers (it retries four times), and a redelivery of a failed delivery is applied again;
 * - a malformed occurred_at is ignored instead of answering 500; the route is throttled.
 */
class MinesWebhookController extends Controller
{
    public function __invoke(Request $request, int $connection, WebhookApplier $applier): JsonResponse
    {
        $minesConnection = MinesConnection::withoutGlobalScopes()->find($connection);

        $rawBody = $request->getContent();
        $header = (string) $request->header(WebhookSignature::HEADER, '');

        if ($minesConnection === null
            || $minesConnection->webhook_secret === null || $minesConnection->webhook_secret === ''
            || ! WebhookSignature::verify($header, $rawBody, $minesConnection->webhook_secret, (int) config('mines.webhook_skew_seconds', 300))) {
            return response()->json(['message' => 'Not accepted.'], 401);
        }

        if ($minesConnection->status === 'disabled') {
            return response()->json(['status' => 'ignored', 'reason' => 'connection disabled'], 202);
        }

        $payload = json_decode($rawBody, true);
        $payload = is_array($payload) ? $payload : [];
        $event = (string) ($request->header('X-Mines-Event') ?? $payload['event'] ?? 'unknown');
        $deliveryId = 'sha256:'.hash('sha256', $rawBody);

        $delivery = IntegrationWebhookDelivery::where('mines_connection_id', $minesConnection->id)->where('delivery_id', $deliveryId)->first();

        // One redelivery takes a failed delivery up again; another one at the same moment finds it taken.
        $free = $delivery === null || IntegrationWebhookDelivery::whereKey($delivery->id)->where('status', 'retryable')->update(['status' => 'received']) === 1;

        if (! $free) {
            return response()->json(['status' => 'ignored', 'reason' => 'duplicate delivery']);
        }

        try {
            $delivery ??= IntegrationWebhookDelivery::create([
                'mines_connection_id' => $minesConnection->id,
                'delivery_id' => $deliveryId,
                'event' => $event,
                'occurred_at' => $this->occurredAt($payload['occurred_at'] ?? null),
                'payload' => $payload,
                'status' => 'received',
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'ignored', 'reason' => 'duplicate delivery']);
        }

        try {
            $status = $applier->apply($minesConnection, $delivery);
            $delivery->update(['status' => $status, 'error' => null]);
        } catch (QueryException|PDOException $e) {
            if (! $this->transient($e)) {
                $delivery->update(['status' => 'failed', 'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 500)]);

                return response()->json(['status' => 'failed']);
            }

            // Transient (the database was busy or locked): ask Dot.Mines to deliver it again.
            $delivery->update(['status' => 'retryable', 'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 500)]);

            return response()->json(['status' => 'retry'], 503)->header('Retry-After', '60');
        } catch (Throwable $e) {
            $delivery->update(['status' => 'failed', 'error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 500)]);

            return response()->json(['status' => 'failed']);
        }

        return response()->json(['status' => $status]);
    }

    private function occurredAt(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /** A busy or locked database, or a lost connection: worth a redelivery. Anything else would fail again. */
    private function transient(Throwable $e): bool
    {
        return (bool) preg_match('/database is locked|database is busy|SQLITE_BUSY|deadlock|lock wait timeout|server has gone away|lost connection/i', $e->getMessage());
    }
}
