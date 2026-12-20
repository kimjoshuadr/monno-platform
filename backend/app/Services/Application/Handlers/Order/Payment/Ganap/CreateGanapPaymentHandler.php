<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\Ganap;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventDomainObject;
use HiEvents\DomainObjects\GanapPaymentDomainObject;
use HiEvents\DomainObjects\Generated\EventSettingDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\GanapPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\GanapPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\Ganap\GanapApiException;
use HiEvents\Exceptions\Ganap\GanapPaymentUnavailableException;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Eloquent\Value\OrderAndDirection;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\GanapPaymentsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\Payment\Ganap\DTOs\GanapCheckoutDTO;
use HiEvents\Services\Domain\Payment\Ganap\GanapCredentialResolver;
use HiEvents\Services\Domain\Payment\Ganap\GanapRedirectClassifier;
use HiEvents\Services\Infrastructure\Payment\Ganap\GanapClient;
use HiEvents\Services\Infrastructure\Session\CheckoutSessionManagementService;
use Illuminate\Support\Carbon;

/**
 * Opens a Ganap QR Ph checkout for a reserved order.
 *
 * Ganap charges in Philippine pesos, so the order total is sent as-is: there is
 * no currency conversion and no fee gross-up, unlike the crypto gateway.
 *
 * Ganap hands back the original transaction for an idempotency key it has
 * already seen, and only holds a QR code for ten minutes, so a retry past that
 * hold has to be a new checkout under a key Ganap has not seen. Each attempt is
 * recorded as its own row: a late webhook for an earlier reference must still
 * find the payment it belongs to.
 */
readonly class CreateGanapPaymentHandler
{
    public const CURRENCY = 'PHP';

    public const MINIMUM_AMOUNT = 200;

    public const GANAP_HOLD_MINUTES = 10;

    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private EventSettingsRepositoryInterface $eventSettingsRepository,
        private GanapPaymentsRepositoryInterface $ganapPaymentsRepository,
        private GanapClient $ganapClient,
        private GanapCredentialResolver $credentialResolver,
        private GanapRedirectClassifier $redirectClassifier,
        private CheckoutSessionManagementService $sessionIdentifierService,
    ) {}

    /**
     * @throws UnauthorizedException
     * @throws ResourceConflictException
     * @throws GanapPaymentUnavailableException
     * @throws GanapApiException
     */
    public function handle(string $orderShortId): GanapCheckoutDTO
    {
        $order = $this->orderRepository
            ->loadRelation(new Relationship(EventDomainObject::class, name: 'event'))
            ->findByShortId($orderShortId);

        if (! $order || ! $this->sessionIdentifierService->verifySession((string) $order->getSessionId())) {
            throw new UnauthorizedException(__('Sorry, we could not verify your session. Please create a new order.'));
        }

        if ($order->getStatus() !== OrderStatus::RESERVED->name || $order->isReservedOrderExpired()) {
            throw new ResourceConflictException(__('Sorry, this order has expired or is not in a valid state.'));
        }

        $this->assertGanapIsEnabledForEvent($order->getEventId());
        $this->assertOrderIsPayableWithGanap($order);

        $organizerId = $order->getEvent()?->getOrganizerId();

        if ($organizerId === null) {
            throw new GanapPaymentUnavailableException(__('This organizer has not connected Ganap yet, so Ganap payments are unavailable.'));
        }

        $account = $this->credentialResolver->checkoutAccount($organizerId);

        $existing = $this->latestPaymentForOrder($order->getId());

        if ($existing !== null && $this->isWithinGanapHold($existing)) {
            return new GanapCheckoutDTO(
                referenceNumber: $existing->getReferenceNumber(),
                redirect: $this->redirectClassifier->classify((string) $existing->getRedirectValue()),
            );
        }

        $checkout = $this->ganapClient->createCheckout(
            projectUuid: (string) $account->getCheckoutProjectUuid(),
            checkoutSecret: (string) $account->getCheckoutSecret(),
            amount: (float) $order->getTotalGross(),
            idempotencyKey: $this->nextIdempotencyKey($order),
            customerName: trim($order->getFirstName().' '.$order->getLastName()),
            customerEmail: (string) $order->getEmail(),
            externalReference: $order->getShortId(),
            metadata: [
                'order_id' => $order->getId(),
                'event_id' => $order->getEventId(),
            ],
            successRedirectUrl: $this->paymentReturnUrl($order),
            failureRedirectUrl: $this->paymentReturnUrl($order),
        );

        $this->ganapPaymentsRepository->create([
            GanapPaymentDomainObjectAbstract::ORDER_ID => $order->getId(),
            GanapPaymentDomainObjectAbstract::ORGANIZER_ID => $organizerId,
            GanapPaymentDomainObjectAbstract::REFERENCE_NUMBER => $checkout->referenceNumber,
            GanapPaymentDomainObjectAbstract::AMOUNT => (float) $order->getTotalGross(),
            GanapPaymentDomainObjectAbstract::STATUS => GanapPaymentStatus::PENDING->value,
            GanapPaymentDomainObjectAbstract::REDIRECT_KIND => $checkout->redirect->kind->value,
            GanapPaymentDomainObjectAbstract::REDIRECT_VALUE => $checkout->redirect->value,
        ]);

        $this->orderRepository->updateFromArray($order->getId(), [
            OrderDomainObjectAbstract::PAYMENT_PROVIDER => PaymentProviders::GANAP->value,
        ]);

        return $checkout;
    }

    private function latestPaymentForOrder(int $orderId): ?GanapPaymentDomainObject
    {
        return $this->ganapPaymentsRepository
            ->findWhere(
                where: [GanapPaymentDomainObjectAbstract::ORDER_ID => $orderId],
                orderAndDirections: [new OrderAndDirection(GanapPaymentDomainObjectAbstract::ID, OrderAndDirection::DIRECTION_DESC)],
                limit: 1,
            )
            ->first();
    }

    private function isWithinGanapHold(GanapPaymentDomainObject $payment): bool
    {
        if ($payment->getStatus() !== GanapPaymentStatus::PENDING->value || $payment->getRedirectValue() === null) {
            return false;
        }

        $createdAt = $payment->getCreatedAt();

        return $createdAt !== null
            && Carbon::parse($createdAt)->addMinutes(self::GANAP_HOLD_MINUTES)->isFuture();
    }

    private function nextIdempotencyKey(OrderDomainObject $order): string
    {
        $attempt = $this->ganapPaymentsRepository->countWhere([
            GanapPaymentDomainObjectAbstract::ORDER_ID => $order->getId(),
        ]) + 1;

        return sprintf('%s-%d', $order->getShortId(), $attempt);
    }

    /**
     * @throws GanapPaymentUnavailableException
     */
    private function assertOrderIsPayableWithGanap(OrderDomainObject $order): void
    {
        if (strtoupper((string) $order->getCurrency()) !== self::CURRENCY) {
            throw new GanapPaymentUnavailableException(
                __('Ganap payments are only available for orders in Philippine pesos.')
            );
        }

        if ((float) $order->getTotalGross() < self::MINIMUM_AMOUNT) {
            throw new GanapPaymentUnavailableException(__(
                'Ganap payments are only available for orders of at least :amount.',
                ['amount' => '₱'.number_format(self::MINIMUM_AMOUNT)],
            ));
        }
    }

    /**
     * @throws GanapPaymentUnavailableException
     */
    private function assertGanapIsEnabledForEvent(int $eventId): void
    {
        $eventSettings = $this->eventSettingsRepository->findFirstWhere([
            EventSettingDomainObjectAbstract::EVENT_ID => $eventId,
        ]);

        $providers = $eventSettings === null ? [] : (array) $eventSettings->getPaymentProviders();

        if (! in_array(PaymentProviders::GANAP->value, $providers, true)) {
            throw new GanapPaymentUnavailableException(__('Ganap payments are not enabled for this event.'));
        }
    }

    private function paymentReturnUrl(OrderDomainObject $order): string
    {
        return rtrim((string) config('app.frontend_url'), '/').sprintf(
            '/checkout/%d/%s/payment_return',
            $order->getEventId(),
            $order->getShortId(),
        );
    }
}
