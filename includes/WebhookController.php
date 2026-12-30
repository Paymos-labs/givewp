<?php

declare(strict_types=1);

namespace PaymosGivewp;

use PaymosGivewpVendor\Paymos\Plugin\AmountGuard;
use PaymosGivewpVendor\Paymos\Plugin\EnvironmentGuard;
use PaymosGivewpVendor\Paymos\Webhook\WebhookEvent;
use PaymosGivewpVendor\Paymos\Webhook\WebhookVerifier;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

final class WebhookController
{
    private const STATUS_BY_TYPE = [
        'invoice.awaiting_payment' => ['awaiting_payment'],
        'invoice.confirming' => ['confirming'],
        'invoice.underpaid_waiting' => ['underpaid_waiting'],
        'invoice.paid' => ['paid'],
        'invoice.paid_over' => ['paid_over'],
        'invoice.underpaid' => ['underpaid'],
        'invoice.expired' => ['expired'],
        'invoice.cancelled' => ['cancelled'],
        'invoice.paid_late' => ['expired', 'underpaid'],
    ];

    public static function registerRoutes(): void
    {
        if (!Install::settlementReady()) {
            return;
        }
        register_rest_route(ConnectController::REST_NAMESPACE, '/webhook', [
            'methods' => 'POST',
            // A Paymos server signs the exact body. This route has no WordPress browser session.
            'permission_callback' => '__return_true',
            'callback' => [self::class, 'handle'],
        ]);
    }

    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        if (!Install::settlementReady() || !Plugin::supportsNativeRuntime()) {
            return self::reply(503, 'unavailable');
        }
        $raw = (string) $request->get_body();
        $signature = $request->get_header('x-webhook-signature');
        if ($raw === '' || strlen($raw) > 65536) {
            return self::reply(strlen($raw) > 65536 ? 413 : 400, 'invalid_body');
        }
        if (!is_string($signature) || $signature === '' || strlen($signature) > 768) {
            return self::reply(401, 'invalid_signature');
        }
        $payload = json_decode($raw, true, 24);
        if (!self::validEnvelope($payload)) {
            return self::reply(400, 'invalid_event');
        }
        $headerId = $request->get_header('x-webhook-id');
        if ($headerId !== null && $headerId !== '' && $headerId !== $payload['event_id']) {
            return self::reply(400, 'invalid_event');
        }

        $type = $payload['event_type'];
        $invoiceEvent = isset(self::STATUS_BY_TYPE[$type]);
        $data = $payload['data'];
        $invoiceId = $data['invoice_id'] ?? null;
        if ($invoiceEvent && !self::validInvoiceData($data, $type)) {
            return self::reply(400, 'invalid_event');
        }

        $blog = (int) get_current_blog_id();
        $projectId = $invoiceEvent
            ? $data['project_id']
            : (self::id($data['project_id'] ?? null, 'prj') ? $data['project_id'] : null);
        $environment = $invoiceEvent
            ? ($data['is_test'] ? 'sandbox' : 'live')
            : (is_bool($data['is_test'] ?? null) ? ($data['is_test'] ? 'sandbox' : 'live') : null);

        try {
            $attempt = self::id($invoiceId, 'inv') ? AttemptStore::byInvoice($invoiceId) : null;
            if ($attempt === null && $invoiceEvent && strlen($data['order']['external_id']) <= 80) {
                $attempt = AttemptStore::byExternalOrder($data['order']['external_id']);
            }
            if ($attempt === null) {
                if (!ConnectionStore::verifyWebhook($blog, $signature, $raw, $projectId, $environment)) {
                    return self::reply(401, 'invalid_signature');
                }

                // No local association to authenticate or mutate.
                return self::reply(200, 'ignored');
            }

            $keys = ConnectionStore::forAttempt($attempt);
            if ($keys === null) {
                if (!ConnectionStore::verifyWebhook($blog, $signature, $raw, $projectId, $environment)) {
                    return self::reply(401, 'invalid_signature');
                }

                return self::reply(503, 'unavailable');
            }
            if (!(new WebhookVerifier($keys['webhook_secret']))->verify($signature, $raw)) {
                return self::reply(401, 'invalid_signature');
            }
            if (!$invoiceEvent) {
                // Refunds are reconciled through their own signed API reads.
                return self::reply(200, 'ignored');
            }

            $lock = AttemptStore::lock($attempt['donation_id']);
            if (!$lock->acquire()) {
                return self::reply(409, 'busy');
            }
            try {
                $current = AttemptStore::byId($attempt['id']);
                if ($current === null) {
                    return self::reply(200, 'ignored');
                }

                $key = EventStore::eventKey($current, $payload['event_id']);
                $bodyHash = hash('sha256', $raw);
                $reservation = EventStore::begin($current, $key, $bodyHash, $lock);
                if ($reservation === 'conflict') {
                    return self::reply(409, 'event_conflict');
                }
                if ($reservation === 'duplicate') {
                    return self::reply(200, 'duplicate');
                }

                if ($current['generation'] !== $attempt['generation'] || !self::matches($current, $data)) {
                    Settlement::markManualReview($current, 'binding_mismatch', $lock);
                    EventStore::finish($current, $key, $bodyHash, $lock);

                    return self::reply(200, 'manual_review');
                }

                $active = ConnectionStore::active($blog);
                $activeEnv = $active !== null ? ($active['environment'] ?? null) : null;
                if (!EnvironmentGuard::isSettlementAllowed($current['environment'] ?? '', $activeEnv)) {
                    Settlement::verifyAndApply($current, $lock, new WebhookEvent($payload));
                    EventStore::finish($current, $key, $bodyHash, $lock);

                    return self::reply(200, 'environment_mismatch');
                }

                Settlement::verifyAndApply($current, $lock, new WebhookEvent($payload));
                EventStore::finish($current, $key, $bodyHash, $lock);

                return self::reply(200, 'accepted');
            } finally {
                $lock->release();
            }
        } catch (\Throwable $error) {
            // Retain the exact event reservation and durable marker for a retry.
            return self::reply(503, 'retry');
        }
    }

    private static function validEnvelope($payload): bool
    {
        return is_array($payload)
            && self::id($payload['event_id'] ?? null, 'evt')
            && is_string($payload['event_type'] ?? null)
            && preg_match('/\A[a-z][a-z_]{0,24}(?:\.[a-z][a-z_]{0,32}){1,3}\z/', $payload['event_type']) === 1
            && ($payload['version'] ?? null) === 1
            && is_int($payload['occurred_at'] ?? null) && $payload['occurred_at'] > 0
            && is_array($payload['data'] ?? null);
    }

    private static function validInvoiceData(array $data, string $type): bool
    {
        $order = $data['order'] ?? null;
        $status = $data['status'] ?? null;
        $externalId = is_array($order) ? ($order['external_id'] ?? null) : null;

        return self::id($data['invoice_id'] ?? null, 'inv')
            && self::id($data['project_id'] ?? null, 'prj')
            && is_string($status) && in_array($status, self::STATUS_BY_TYPE[$type], true)
            && ($data['is_final'] ?? null) === in_array($status, ['paid', 'paid_over', 'underpaid', 'expired', 'cancelled'], true)
            && is_bool($data['is_test'] ?? null)
            && is_string($externalId) && trim($externalId) !== ''
            && self::withinUtf16Units($externalId, 200)
            && preg_match('/[\x00-\x1f\x7f]/', $externalId) !== 1
            && is_string($order['amount'] ?? null) && preg_match('/\A[0-9]{1,28}(?:\.[0-9]{1,18})?\z/', $order['amount']) === 1
            && is_string($order['currency'] ?? null) && preg_match('/\A[A-Z]{3}\z/', $order['currency']) === 1;
    }

    private static function withinUtf16Units(string $value, int $max): bool
    {
        // .NET string limits count UTF-16 code units, including two for astral characters.
        $characters = preg_match_all('/./us', $value);
        $surrogatePairs = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value);

        return $characters !== false && $surrogatePairs !== false && ($characters + $surrogatePairs) <= $max;
    }

    private static function matches(array $attempt, array $data): bool
    {
        return $attempt['site'] === (int) get_current_blog_id()
            && ($attempt['invoice_id'] === $data['invoice_id'] || ($attempt['invoice_id'] === null && $attempt['status'] === 'creating'))
            && $attempt['project_id'] === $data['project_id']
            && EnvironmentGuard::matchesIsTest($data['is_test'] ?? null, $attempt['environment'] ?? '')
            && $attempt['external_order_id'] === $data['order']['external_id']
            && $attempt['currency'] === $data['order']['currency']
            && AmountGuard::amountsEqual($attempt['amount'], $data['order']['amount']);
    }

    private static function id($value, string $prefix): bool
    {
        return is_string($value) && preg_match('/\A' . $prefix . '_[A-Za-z0-9_-]{1,120}\z/', $value) === 1;
    }

    private static function reply(int $code, string $result): WP_REST_Response
    {
        $response = new WP_REST_Response(['result' => $result], $code);
        $response->header('Cache-Control', 'private, no-store');

        return $response;
    }
}
