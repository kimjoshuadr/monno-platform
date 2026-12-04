<?php

namespace HiEvents\Services\Domain\Payment\Ganap;

use HiEvents\DomainObjects\Generated\GanapPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\Status\GanapPaymentStatus;
use HiEvents\Repository\Interfaces\GanapPaymentsRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Ganap only sends paid transactions, and re-sends them: everything here is
 * keyed off the reference number so a repeat delivery settles nothing twice.
 */
class GanapIncomingWebhookHandler
{
    public const EVENT_PAID = 'transaction.paid';

    public function __construct(
        private readonly GanapPaymentsRepositoryInterface $ganapPaymentsRepository,
        private readonly GanapPaymentSettlementHandler $settlementHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(string $rawBody): void
    {
        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            $this->logger->error('Received a malformed Ganap webhook body');

            return;
        }

        $event = (string) ($payload['event'] ?? '');

        if ($event !== self::EVENT_PAID) {
            $this->logger->info('Ignoring an unhandled Ganap webhook event', [
                'event' => $event,
                'reference_number' => $payload['referenceNumber'] ?? null,
            ]);

            return;
        }

        $referenceNumber = (string) ($payload['referenceNumber'] ?? '');

        if ($referenceNumber === '') {
            $this->logger->error('Ganap webhook is missing a reference number', ['payload' => $payload]);

            return;
        }

        $payment = $this->ganapPaymentsRepository->findFirstWhere([
            GanapPaymentDomainObjectAbstract::REFERENCE_NUMBER => $referenceNumber,
        ]);

        if ($payment === null) {
            $this->logger->error('Received a Ganap webhook for an unknown payment', [
                'reference_number' => $referenceNumber,
            ]);

            return;
        }

        if ($payment->getStatus() === GanapPaymentStatus::PAID->value) {
            $this->logger->info('Ganap payment already settled', ['reference_number' => $referenceNumber]);

            return;
        }

        if ($this->amountDoesNotMatch($payload, $payment->getAmount())) {
            $this->logger->error('Ganap payment amount does not match the order total', [
                'reference_number' => $referenceNumber,
                'order_id' => $payment->getOrderId(),
                'expected' => $payment->getAmount(),
                'received' => $payload['amount'] ?? null,
            ]);

            $this->ganapPaymentsRepository->updateFromArray($payment->getId(), [
                GanapPaymentDomainObjectAbstract::STATUS => GanapPaymentStatus::AMOUNT_MISMATCH->value,
                GanapPaymentDomainObjectAbstract::LAST_WEBHOOK_PAYLOAD => $payload,
            ]);

            return;
        }

        $this->settlementHandler->handle($referenceNumber, $payload);
    }

    private function amountDoesNotMatch(array $payload, float $expected): bool
    {
        if (! isset($payload['amount']) || ! is_numeric($payload['amount'])) {
            return true;
        }

        return round((float) $payload['amount'], 2) !== round($expected, 2);
    }
}
