<?php

namespace HiEvents\Http\Actions\Common\Webhooks;

use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\ResponseCodes;
use HiEvents\Services\Domain\Payment\Ganap\GanapCredentialResolver;
use HiEvents\Services\Domain\Payment\Ganap\GanapIncomingWebhookHandler;
use HiEvents\Services\Infrastructure\Payment\Ganap\GanapWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Ganap transaction webhooks, addressed per organizer so the delivery can be
 * verified with that organizer's own webhook secret. The signature is checked
 * over the raw body before anything is acknowledged.
 */
class GanapIncomingWebhookAction extends BaseAction
{
    public function __construct(
        private readonly GanapWebhookVerifier $webhookVerifier,
        private readonly GanapCredentialResolver $credentialResolver,
        private readonly GanapIncomingWebhookHandler $webhookHandler,
    ) {}

    public function __invoke(int $organizerId, Request $request): Response
    {
        $rawBody = (string) $request->getContent();
        $signature = $request->header('X-Ganap-Signature');

        if (! $this->webhookVerifier->verify($rawBody, $signature, $this->credentialResolver->webhookSecret($organizerId))) {
            logger()->warning('Rejected Ganap webhook with an invalid signature', [
                'organizer_id' => $organizerId,
            ]);

            return $this->noContentResponse(ResponseCodes::HTTP_UNAUTHORIZED);
        }

        try {
            $this->webhookHandler->handle($organizerId, $rawBody);
        } catch (Throwable $exception) {
            logger()->error(__('Failed to handle incoming Ganap webhook'), [
                'exception' => $exception->getMessage(),
                'payload' => $rawBody,
            ]);

            return $this->noContentResponse(ResponseCodes::HTTP_BAD_REQUEST);
        }

        return $this->noContentResponse(ResponseCodes::HTTP_OK);
    }
}
