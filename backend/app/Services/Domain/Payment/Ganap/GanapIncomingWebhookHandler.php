<?php

namespace HiEvents\Services\Domain\Payment\Ganap;

use HiEvents\DomainObjects\Generated\GanapPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\Status\GanapPaymentStatus;
use HiEvents\Repository\Interfaces\GanapPaymentsRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Ganap only sends paid transactions, and re-sends them: everything here is
 * keyed off the reference number so a repeat delivery settles nothing twice.
 *
 * The organizer the delivery was addressed to is part of the key. Every
 * organizer holds their own signing secret, so a signature only ever proves
 * that the sender controls *that* organizer's secret — it says nothing about
 * payments belonging to anyone else.
 */
class GanapIncomingWebhookHandler
{
    public const EVENT_PAID = 'transaction.paid';

    public function __construct(
        private readonly GanapPaymentsRepositoryInterface $ganapPaymentsRepository,
        private readonly GanapPaymentSettlementHandler $settlementHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(int $organizerId, string $rawBody): void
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
            GanapPaymentDomainObjectAbstract::ORGANIZER_ID => $organizerId,
        ]);

        if ($payment === null) {
            $this->logUnusablePayment($organizerId, $referenceNumber);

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

        $this->settlementHandler->handle($organizerId, $referenceNumber, $payload);
    }

    private function logUnusablePayment(int $organizerId, string $referenceNumber): void
    {
        $owner = $this->ganapPaymentsRepository->findFirstWhere([
            GanapPaymentDomainObjectAbstract::REFERENCE_NUMBER => $referenceNumber,
        ]);

        if ($owner !== null) {
            $this->logger->warning('Refused a Ganap webhook addressed to the wrong organizer', [
                'organizer_id' => $organizerId,
                'payment_organizer_id' => $owner->getOrganizerId(),
                'reference_number' => $referenceNumber,
            ]);

            return;
        }

        $this->logger->error('Received a Ganap webhook for an unknown payment', [
            'organizer_id' => $organizerId,
            'reference_number' => $referenceNumber,
        ]);
    }

    private function amountDoesNotMatch(array $payload, float $expected): bool
    {
        if (! isset($payload['amount']) || ! is_numeric($payload['amount'])) {
            return true;
        }

        return round((float) $payload['amount'], 2) !== round($expected, 2);
    }
}
