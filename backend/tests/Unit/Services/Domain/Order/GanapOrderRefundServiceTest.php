<?php

namespace Tests\Unit\Services\Domain\Order;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\GanapPaymentDomainObject;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\Status\OrderRefundStatus;
use HiEvents\Repository\Interfaces\OrderRefundRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Domain\EventStatistics\EventStatisticsRefundService;
use HiEvents\Services\Domain\Order\GanapOrderRefundService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use HiEvents\Values\MoneyValue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class GanapOrderRefundServiceTest extends TestCase
{
    private const ORDER_ID = 960;

    private OrderRepositoryInterface|MockInterface $orderRepository;

    private OrderRefundRepositoryInterface|MockInterface $orderRefundRepository;

    private EventStatisticsRefundService|MockInterface $eventStatisticsRefundService;

    private DomainEventDispatcherService|MockInterface $domainEventDispatcherService;

    private GanapOrderRefundService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orderRepository = Mockery::mock(OrderRepositoryInterface::class);
        $this->orderRefundRepository = Mockery::mock(OrderRefundRepositoryInterface::class);
        $this->eventStatisticsRefundService = Mockery::mock(EventStatisticsRefundService::class);
        $this->domainEventDispatcherService = Mockery::mock(DomainEventDispatcherService::class);

        $this->service = new GanapOrderRefundService(
            $this->orderRepository,
            $this->orderRefundRepository,
            $this->eventStatisticsRefundService,
            $this->domainEventDispatcherService,
        );
    }

    public function test_a_full_refund_is_recorded_without_calling_ganap(): void
    {
        $order = $this->givenOrder(totalGross: 500.0, totalRefunded: 0.0);
        $order->setGanapPayment(
            (new GanapPaymentDomainObject)->setReferenceNumber('GANAP-REF-1')
        );

        $this->orderRefundRepository->shouldReceive('create')
            ->once()
            ->withArgs(fn (array $attributes): bool => $attributes['order_id'] === self::ORDER_ID
                && $attributes['payment_provider'] === PaymentProviders::GANAP->value
                && str_starts_with($attributes['refund_id'], 'ganap_')
                && $attributes['amount'] === 500.0
                && $attributes['currency'] === 'PHP'
                && $attributes['status'] === 'succeeded'
                && ($attributes['metadata']['payment_reference_number'] ?? null) === 'GANAP-REF-1');

        $this->orderRepository->shouldReceive('increment')
            ->once()
            ->with(self::ORDER_ID, OrderDomainObjectAbstract::TOTAL_REFUNDED, 500.0);

        $this->orderRepository->shouldReceive('updateFromArray')
            ->once()
            ->with(self::ORDER_ID, [OrderDomainObjectAbstract::REFUND_STATUS => OrderRefundStatus::REFUNDED->name]);

        $this->eventStatisticsRefundService->shouldReceive('updateForRefund')->once();
        $this->domainEventDispatcherService->shouldReceive('dispatch')
            ->once()
            ->withArgs(fn (OrderEvent $event): bool => $event->type === DomainEventType::ORDER_REFUNDED
                && $event->orderId === self::ORDER_ID);

        $this->service->refundOrder($order, MoneyValue::fromFloat(500.0, 'PHP'));
    }

    public function test_a_partial_refund_marks_the_order_partially_refunded(): void
    {
        $order = $this->givenOrder(totalGross: 500.0, totalRefunded: 0.0);

        $this->orderRefundRepository->shouldReceive('create')->once();
        $this->orderRepository->shouldReceive('increment')
            ->once()
            ->with(self::ORDER_ID, OrderDomainObjectAbstract::TOTAL_REFUNDED, 200.0);

        $this->orderRepository->shouldReceive('updateFromArray')
            ->once()
            ->with(self::ORDER_ID, [OrderDomainObjectAbstract::REFUND_STATUS => OrderRefundStatus::PARTIALLY_REFUNDED->name]);

        $this->eventStatisticsRefundService->shouldReceive('updateForRefund')->once();
        $this->domainEventDispatcherService->shouldReceive('dispatch')->once();

        $this->service->refundOrder($order, MoneyValue::fromFloat(200.0, 'PHP'));
    }

    private function givenOrder(float $totalGross, float $totalRefunded): OrderDomainObject
    {
        return (new OrderDomainObject)
            ->setId(self::ORDER_ID)
            ->setCurrency('PHP')
            ->setTotalGross($totalGross)
            ->setTotalRefunded($totalRefunded);
    }
}
