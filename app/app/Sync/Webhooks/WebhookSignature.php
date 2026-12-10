<?php

namespace App\Sync\Webhooks;

/**
 * HMAC-SHA256 webhook signatures.
 *
 * Headers: X-Webhook-Timestamp (unix seconds) and
 * X-Webhook-Signature: "sha256=" . hex(HMAC(secret, "{timestamp}.{raw body}")).
 * Signing the timestamp with the body stops an old request being replayed
 * with a fresh timestamp.
 */
final class WebhookSignature
{
    public const TIMESTAMP_HEADER = 'X-Webhook-Timestamp';

    public const SIGNATURE_HEADER = 'X-Webhook-Signature';

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }

    /** @return string|null why the request is rejected, or null when it is valid */
    public static function check(string $secret, ?string $timestamp, ?string $signature, string $body, int $toleranceSeconds): ?string
    {
        if ($timestamp === null || $signature === null || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return 'missing signature headers';
        }
        if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
            return 'timestamp outside the allowed window';
        }
        if (! hash_equals(self::sign($secret, (int) $timestamp, $body), $signature)) {
            return 'invalid signature';
        }

        return null;
    }
}
