<?php

namespace Tests\Unit\Services\Infrastructure\Payment\Ganap;

use HiEvents\Exceptions\Ganap\GanapApiException;
use HiEvents\Services\Domain\Payment\Ganap\DTOs\GanapRedirectKind;
use HiEvents\Services\Domain\Payment\Ganap\GanapRedirectClassifier;
use HiEvents\Services\Infrastructure\Payment\Ganap\GanapClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GanapClientTest extends TestCase
{
    private const PROJECT_UUID = '6f1c2f9e-0000-4a00-9000-abcdefabcdef';

    private const CHECKOUT_SECRET = 'checkout-secret-for-hmac';

    private GanapClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ganap.base_url' => 'https://convex-top-api.ganap.net',
            'services.ganap.timeout' => 20,
        ]);

        $this->client = new GanapClient(new GanapRedirectClassifier);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function createCheckout(array $metadata = ['order_id' => 12, 'event_id' => 3]): void
    {
        $this->client->createCheckout(
            projectUuid: self::PROJECT_UUID,
            checkoutSecret: self::CHECKOUT_SECRET,
            amount: 250.00,
            idempotencyKey: 'ORDABC123',
            customerName: 'Maria Santos',
            customerEmail: 'maria@example.com',
            externalReference: 'ORDABC123',
            metadata: $metadata,
            successRedirectUrl: 'https://tickets.example.com/checkout/3/ORDABC123/payment_return',
            failureRedirectUrl: 'https://tickets.example.com/checkout/3/ORDABC123/payment_return',
        );
    }

    private function sentRequest(): Request
    {
        return Http::recorded()->first()[0];
    }

    public function test_the_signature_is_the_hmac_of_the_exact_body_bytes_sent(): void
    {
        Http::fake([
            'convex-top-api.ganap.net/*' => Http::response([
                'referenceNumber' => 'GANAP-REF-1',
                'redirectUrl' => 'https://ganap.net/pay/GANAP-REF-1',
            ]),
        ]);

        $checkout = $this->client->createCheckout(
            projectUuid: self::PROJECT_UUID,
            checkoutSecret: self::CHECKOUT_SECRET,
            amount: 250.00,
            idempotencyKey: 'ORDABC123',
            customerName: 'Maria Santos',
            customerEmail: 'maria@example.com',
            externalReference: 'ORDABC123',
            metadata: ['order_id' => 12, 'event_id' => 3],
            successRedirectUrl: 'https://tickets.example.com/checkout/3/ORDABC123/payment_return',
            failureRedirectUrl: 'https://tickets.example.com/checkout/3/ORDABC123/payment_return',
        );

        $request = $this->sentRequest();
        $body = $request->body();

        $this->assertSame(
            hash_hmac('sha256', $body, self::CHECKOUT_SECRET),
            $request->header('X-Ganap-Signature')[0],
            'The signature must be computed over the bytes actually transmitted.',
        );
        $this->assertSame('application/json', $request->header('Content-Type')[0]);
        $this->assertSame('https://convex-top-api.ganap.net/v1/checkout', $request->url());
        $this->assertSame('GANAP-REF-1', $checkout->referenceNumber);
        $this->assertSame(GanapRedirectKind::URL, $checkout->redirect->kind);
    }

    public function test_the_body_carries_the_pesos_amount_and_the_identifiers_ganap_needs(): void
    {
        Http::fake([
            'convex-top-api.ganap.net/*' => Http::response([
                'referenceNumber' => 'GANAP-REF-2',
                'redirectUrl' => 'https://ganap.net/pay/GANAP-REF-2',
            ]),
        ]);

        $this->createCheckout();

        $body = json_decode($this->sentRequest()->body(), true);

        $this->assertSame(self::PROJECT_UUID, $body['projectUuid']);
        $this->assertSame(250, $body['amount']);
        $this->assertSame('ORDABC123', $body['idempotencyKey']);
        $this->assertSame('ORDABC123', $body['externalReference']);
        $this->assertSame('Maria Santos', $body['customerName']);
        $this->assertSame('maria@example.com', $body['customerEmail']);
        $this->assertSame(['order_id' => 12, 'event_id' => 3], $body['metadata']);
        $this->assertSame(
            'https://tickets.example.com/checkout/3/ORDABC123/payment_return',
            $body['successRedirectUrl'],
        );
    }

    public function test_a_rejected_checkout_throws_with_the_ganap_error_code(): void
    {
        Http::fake([
            'convex-top-api.ganap.net/*' => Http::response(['error' => 'amount_below_minimum'], 422),
        ]);

        try {
            $this->createCheckout();
            $this->fail('Expected the gateway rejection to be thrown.');
        } catch (GanapApiException $exception) {
            $this->assertSame('amount_below_minimum', $exception->errorCode);
            $this->assertSame(422, $exception->statusCode);
        }
    }

    public function test_a_response_without_a_reference_or_redirect_is_an_error(): void
    {
        Http::fake([
            'convex-top-api.ganap.net/*' => Http::response(['referenceNumber' => 'GANAP-REF-3']),
        ]);

        $this->expectException(GanapApiException::class);

        $this->createCheckout();
    }
}
