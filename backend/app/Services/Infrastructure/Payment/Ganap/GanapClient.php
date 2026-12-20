<?php

namespace HiEvents\Services\Infrastructure\Payment\Ganap;

use HiEvents\Exceptions\Ganap\GanapApiException;
use HiEvents\Services\Domain\Payment\Ganap\DTOs\GanapCheckoutDTO;
use HiEvents\Services\Domain\Payment\Ganap\GanapRedirectClassifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Signs the checkout request like Ganap expects: the HMAC is over the exact
 * bytes of the body, so the JSON is encoded once and sent verbatim.
 */
class GanapClient
{
    public function __construct(
        private readonly GanapRedirectClassifier $redirectClassifier,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     *
     * @throws GanapApiException
     */
    public function createCheckout(
        string $projectUuid,
        string $checkoutSecret,
        float $amount,
        string $idempotencyKey,
        string $customerName,
        string $customerEmail,
        string $externalReference,
        array $metadata,
        string $successRedirectUrl,
        string $failureRedirectUrl,
    ): GanapCheckoutDTO {
        $rawBody = json_encode([
            'projectUuid' => $projectUuid,
            'amount' => $amount,
            'idempotencyKey' => $idempotencyKey,
            'customerName' => $customerName,
            'customerEmail' => $customerEmail,
            'externalReference' => $externalReference,
            'metadata' => $metadata,
            'successRedirectUrl' => $successRedirectUrl,
            'failureRedirectUrl' => $failureRedirectUrl,
        ], JSON_THROW_ON_ERROR);

        try {
            $response = Http::withOptions(['timeout' => (int) config('services.ganap.timeout', 20)])
                ->withHeaders([
                    'X-Ganap-Signature' => hash_hmac('sha256', $rawBody, $checkoutSecret),
                    'Accept' => 'application/json',
                ])
                ->withBody($rawBody, 'application/json')
                ->post($this->baseUrl().'/v1/checkout');
        } catch (ConnectionException $exception) {
            throw new GanapApiException(
                message: __('Could not reach the payment gateway.'),
                previous: $exception,
            );
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->failed()) {
            throw new GanapApiException(
                message: __('The payment gateway rejected the request.'),
                statusCode: $response->status(),
                rawBody: $response->body(),
                errorCode: isset($body['error']) && is_string($body['error']) ? $body['error'] : null,
            );
        }

        $referenceNumber = (string) ($body['referenceNumber'] ?? '');
        $redirectUrl = (string) ($body['redirectUrl'] ?? '');

        if ($referenceNumber === '' || $redirectUrl === '') {
            throw new GanapApiException(__('Ganap did not return a payment reference.'));
        }

        return new GanapCheckoutDTO(
            referenceNumber: $referenceNumber,
            redirect: $this->redirectClassifier->classify($redirectUrl),
        );
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.ganap.base_url', 'https://convex-top-api.ganap.net'), '/');
    }
}
