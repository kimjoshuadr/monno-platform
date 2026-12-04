<?php

namespace HiEvents\Services\Infrastructure\Payment\Ganap;

/**
 * Webhook deliveries are signed with the organizer's own webhook secret, so
 * the verification key comes from the organizer the delivery was addressed to.
 */
class GanapWebhookVerifier
{
    public function verify(string $rawBody, ?string $signatureHeader, ?string $webhookSecret): bool
    {
        if ($rawBody === '' || $signatureHeader === null || $signatureHeader === '') {
            return false;
        }

        if ($webhookSecret === null || trim($webhookSecret) === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $webhookSecret), $signatureHeader);
    }
}
