<?php

namespace Tests\Unit\Services\Infrastructure\Payment\Ganap;

use HiEvents\Services\Infrastructure\Payment\Ganap\GanapWebhookVerifier;
use Tests\TestCase;

class GanapWebhookVerifierTest extends TestCase
{
    private const SECRET = 'organizer-webhook-secret';

    private GanapWebhookVerifier $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->verifier = new GanapWebhookVerifier;
    }

    public function test_it_accepts_a_delivery_signed_with_the_organizers_secret(): void
    {
        $body = '{"event":"transaction.paid","referenceNumber":"GANAP-REF-1"}';

        $this->assertTrue($this->verifier->verify(
            $body,
            hash_hmac('sha256', $body, self::SECRET),
            self::SECRET,
        ));
    }

    public function test_it_rejects_a_signature_computed_with_another_secret(): void
    {
        $body = '{"event":"transaction.paid","referenceNumber":"GANAP-REF-1"}';

        $this->assertFalse($this->verifier->verify(
            $body,
            hash_hmac('sha256', $body, 'some-other-secret'),
            self::SECRET,
        ));
    }

    public function test_it_rejects_a_body_tampered_with_after_signing(): void
    {
        $signature = hash_hmac('sha256', '{"amount":200}', self::SECRET);

        $this->assertFalse($this->verifier->verify('{"amount":2}', $signature, self::SECRET));
    }

    public function test_it_rejects_an_organizer_without_a_webhook_secret(): void
    {
        $body = '{"event":"transaction.paid"}';

        $this->assertFalse($this->verifier->verify($body, hash_hmac('sha256', $body, self::SECRET), null));
    }
}
