<?php

namespace HiEvents\Http\Actions\Orders\Payment\Ganap;

use HiEvents\Exceptions\Ganap\GanapApiException;
use HiEvents\Exceptions\Ganap\GanapPaymentUnavailableException;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Order\Payment\Ganap\CreateGanapPaymentHandler;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CreateGanapPaymentActionPublic extends BaseAction
{
    public function __construct(
        private readonly CreateGanapPaymentHandler $handler,
    ) {}

    public function __invoke(int $eventId, string $orderShortId): JsonResponse
    {
        try {
            $checkout = $this->handler->handle($orderShortId);
        } catch (ResourceConflictException $exception) {
            return $this->errorResponse($exception->getMessage(), SymfonyResponse::HTTP_CONFLICT);
        } catch (GanapPaymentUnavailableException|GanapApiException $exception) {
            // Ganap's own status, code and body are the only way to tell bad credentials
            // from an unapproved merchant or a wrong endpoint after the fact.
            logger()->error('Ganap payment could not be created', [
                'order' => $orderShortId,
                'error' => $exception->getMessage(),
                'ganap_status' => $exception instanceof GanapApiException ? $exception->statusCode : null,
                'ganap_error' => $exception instanceof GanapApiException ? $exception->errorCode : null,
                'ganap_body' => $exception instanceof GanapApiException
                    ? mb_substr((string) $exception->rawBody, 0, 500)
                    : null,
            ]);

            return $this->errorResponse($exception->getMessage(), SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->jsonResponse([
            'data' => [
                'reference_number' => $checkout->referenceNumber,
                'redirect_kind' => $checkout->redirect->kind->value,
                'redirect_value' => $checkout->redirect->value,
                'pay_url' => $checkout->redirect->payUrl,
            ],
        ]);
    }
}
