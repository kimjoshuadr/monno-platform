<?php

namespace HiEvents\Services\Domain\Payment\Ganap;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\GanapPaymentDomainObject;
use HiEvents\DomainObjects\Generated\EventSettingDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\GanapPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\GanapPaymentStatus;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Events\OrderStatusChangedEvent;
use HiEvents\Exceptions\CannotAcceptPaymentException;
use HiEvents\Repository\Interfaces\AffiliateRepositoryInterface;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\GanapPaymentsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Order\OccurrenceStatusValidator;
use HiEvents\Services\Domain\Product\ProductQuantityUpdateService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use Illuminate\Database\DatabaseManager;
use Psr\Log\LoggerInterface;

/**
 * Marks an order paid once Ganap reports the transaction as paid.
 *
 * Mirrors the crypto and Stripe paths: same order/attendee/quantity
 * transitions and the same domain events, so emails, invoices and outgoing
 * webhooks behave identically for QR Ph orders.
 */
class GanapPaymentSettlementHandler
{
    public function __construct(
        private readonly GanapPaymentsRepositoryInterface $ganapPaymentsRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly AttendeeRepositoryInterface $attendeeRepository,
        private readonly AffiliateRepositoryInterface $affiliateRepository,
        private readonly ProductQuantityUpdateService $quantityUpdateService,
        private readonly EventSettingsRepositoryInterface $eventSettingsRepository,
        private readonly DomainEventDispatcherService $domainEventDispatcherService,
        private readonly OccurrenceStatusValidator $occurrenceStatusValidator,
        private readonly DatabaseManager $databaseManager,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws CannotAcceptPaymentException
     */
    public function handle(int $organizerId, string $referenceNumber, array $payload): void
    {
        $result = $this->databaseManager->transaction(function () use ($organizerId, $referenceNumber, $payload) {
            $payment = $this->ganapPaymentsRepository->findFirstWhereForUpdate([
                GanapPaymentDomainObjectAbstract::REFERENCE_NUMBER => $referenceNumber,
                GanapPaymentDomainObjectAbstract::ORGANIZER_ID => $organizerId,
            ]);

            if ($payment === null || $payment->getStatus() === GanapPaymentStatus::PAID->value) {
                return null;
            }

            $order = $this->orderRepository
                ->loadRelation(OrderItemDomainObject::class)
                ->findFirst($payment->getOrderId());

            if ($order === null) {
                $this->logger->error('Ganap payment has no order attached', [
                    'reference_number' => $referenceNumber,
                ]);

                return null;
            }

            if ($order->getStatus() === OrderStatus::COMPLETED->name) {
                $this->logAlreadyCompletedPayment($order->getId(), $payment);

                return null;
            }

            $this->validateOrderIsSettleable($order, $payment);

            $this->recordPaid($payment, $payload);

            $updatedOrder = $this->orderRepository
                ->loadRelation(OrderItemDomainObject::class)
                ->updateFromArray($order->getId(), [
                    OrderDomainObjectAbstract::PAYMENT_STATUS => OrderPaymentStatus::PAYMENT_RECEIVED->name,
                    OrderDomainObjectAbstract::STATUS => OrderStatus::COMPLETED->name,
                    OrderDomainObjectAbstract::PAYMENT_PROVIDER => PaymentProviders::GANAP->value,
                ]);

            if ($updatedOrder->getAffiliateId()) {
                $this->affiliateRepository->incrementSales(
                    affiliateId: $updatedOrder->getAffiliateId(),
                    amount: $updatedOrder->getTotalGross(),
                );
            }

            $this->updateAttendeeStatuses($updatedOrder);
            $this->quantityUpdateService->updateQuantitiesFromOrder($updatedOrder);

            $eventSettings = $this->eventSettingsRepository->findFirstWhere([
                EventSettingDomainObjectAbstract::EVENT_ID => $updatedOrder->getEventId(),
            ]);

            return ['order' => $updatedOrder, 'invoicing' => (bool) $eventSettings?->getEnableInvoicing()];
        });

        if ($result === null) {
            return;
        }

        $this->logger->info('Ganap payment settled', [
            'reference_number' => $referenceNumber,
            'order_id' => $result['order']->getId(),
        ]);

        event(new OrderStatusChangedEvent($result['order'], createInvoice: $result['invoicing']));

        $this->domainEventDispatcherService->dispatch(
            new OrderEvent(
                type: DomainEventType::ORDER_CREATED,
                orderId: $result['order']->getId(),
            ),
        );
    }

    private function logAlreadyCompletedPayment(int $orderId, GanapPaymentDomainObject $payment): void
    {
        $settled = $this->ganapPaymentsRepository->findFirstWhere([
            GanapPaymentDomainObjectAbstract::ORDER_ID => $orderId,
            GanapPaymentDomainObjectAbstract::STATUS => GanapPaymentStatus::PAID->value,
        ]);

        if ($settled === null || $settled->getReferenceNumber() === $payment->getReferenceNumber()) {
            $this->logger->info('Order already completed for Ganap payment', [
                'reference_number' => $payment->getReferenceNumber(),
                'order_id' => $orderId,
            ]);

            return;
        }

        $this->logger->warning('Ganap was paid twice for an already completed order', [
            'order_id' => $orderId,
            'settled_reference_number' => $settled->getReferenceNumber(),
            'reference_number' => $payment->getReferenceNumber(),
            'amount' => $payment->getAmount(),
        ]);
    }

    /**
     * @throws CannotAcceptPaymentException
     */
    private function validateOrderIsSettleable(OrderDomainObject $order, GanapPaymentDomainObject $payment): void
    {
        if (in_array($order->getStatus(), [
            OrderStatus::CANCELLED->name,
            OrderStatus::ABANDONED->name,
            OrderStatus::AWAITING_OFFLINE_PAYMENT->name,
        ], true)) {
            throw new CannotAcceptPaymentException(__(
                'Ganap payment was received, but the order is no longer valid. Order: :id',
                ['id' => $order->getId()],
            ));
        }

        $paymentStatus = $order->getPaymentStatus();
        if ($paymentStatus !== null && ! in_array($paymentStatus, [
            OrderPaymentStatus::AWAITING_PAYMENT->name,
            OrderPaymentStatus::PAYMENT_FAILED->name,
        ], true)) {
            throw new CannotAcceptPaymentException(__(
                'Ganap payment was received, but the order is not awaiting payment. Order: :id',
                ['id' => $order->getId()],
            ));
        }

        if ($this->occurrenceStatusValidator->findBlockingOccurrence($order) !== null) {
            throw new CannotAcceptPaymentException(__(
                'Ganap payment was received, but the event date is no longer available. Order: :id',
                ['id' => $order->getId()],
            ));
        }

        if ($order->isReservedOrderExpired()) {
            $this->logger->warning('Settling a Ganap payment against an expired reservation', [
                'reference_number' => $payment->getReferenceNumber(),
                'order_id' => $order->getId(),
                'reserved_until' => $order->getReservedUntil(),
            ]);
        }
    }

    private function recordPaid(GanapPaymentDomainObject $payment, array $payload): void
    {
        $this->ganapPaymentsRepository->updateWhere(
            attributes: [
                GanapPaymentDomainObjectAbstract::STATUS => GanapPaymentStatus::PAID->value,
                GanapPaymentDomainObjectAbstract::LAST_WEBHOOK_PAYLOAD => $payload,
                GanapPaymentDomainObjectAbstract::PAID_AT => now()->toDateTimeString(),
            ],
            where: [
                GanapPaymentDomainObjectAbstract::ID => $payment->getId(),
            ],
        );
    }

    private function updateAttendeeStatuses(OrderDomainObject $updatedOrder): void
    {
        $this->attendeeRepository->updateWhere(
            attributes: [
                'status' => AttendeeStatus::ACTIVE->name,
            ],
            where: [
                'order_id' => $updatedOrder->getId(),
                'status' => AttendeeStatus::AWAITING_PAYMENT->name,
            ],
        );
    }
}
