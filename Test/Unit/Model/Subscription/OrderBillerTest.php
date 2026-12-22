<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Model\Subscription;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\OrderRepository;
use Paytrail\PaymentService\Api\SubscriptionLinkRepositoryInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Model\ResourceModel\Subscription as SubscriptionResource;
use Paytrail\PaymentService\Model\ResourceModel\Subscription\Collection;
use Paytrail\PaymentService\Model\ResourceModel\Subscription\CollectionFactory;
use Paytrail\PaymentService\Model\Subscription;
use Paytrail\PaymentService\Model\Subscription\NextDateCalculator;
use Paytrail\PaymentService\Model\Subscription\OrderBiller;
use Paytrail\PaymentService\Model\Subscription\PaymentCount;
use Paytrail\PaymentService\Model\Token\Payment;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class OrderBillerTest extends TestCase
{
    private PaymentCount|MockObject $paymentCount;
    private Payment|MockObject $mitPayment;
    private CollectionFactory|MockObject $collectionFactory;
    private SubscriptionRepositoryInterface|MockObject $subscriptionRepository;
    private LoggerInterface|MockObject $logger;
    private OrderBiller $orderBiller;

    protected function setUp(): void
    {
        $this->paymentCount           = $this->createMock(PaymentCount::class);
        $this->mitPayment             = $this->createMock(Payment::class);
        $this->collectionFactory      = $this->createMock(CollectionFactory::class);
        $this->subscriptionRepository = $this->createMock(SubscriptionRepositoryInterface::class);
        $this->logger                 = $this->createMock(LoggerInterface::class);

        $subscriptionLinkRepository = $this->createMock(SubscriptionLinkRepositoryInterface::class);
        $subscriptionLinkRepository->method('getOrderIdsBySubscriptionId')->willReturn([100]);
        $orderRepository = $this->createMock(OrderRepository::class);
        $orderRepository->method('get')->willReturn($this->createMock(Order::class));
        $nextDateCalculator = $this->createMock(NextDateCalculator::class);
        $nextDateCalculator->method('getNextDate')->willReturn('2027-01-01 00:00:00');

        $this->orderBiller = new OrderBiller(
            $this->paymentCount,
            $this->mitPayment,
            $this->collectionFactory,
            $nextDateCalculator,
            $this->subscriptionRepository,
            $this->createMock(SubscriptionResource::class),
            $this->logger,
            $subscriptionLinkRepository,
            $this->createMock(OrderSender::class),
            $orderRepository,
            new SubscriptionToken()
        );
    }

    public function testValidTokenIsCharged(): void
    {
        $subscription = $this->givenSubscriptionToBill([
            'token_expires_at' => (new \DateTimeImmutable('+1 year'))->format('Y-m-d H:i:s'),
        ]);

        $this->mitPayment->expects($this->once())->method('makeMitPayment')
            ->with(100, 'public-hash')
            ->willReturn(true);
        $this->paymentCount->expects($this->never())->method('reduceFailureRetryCount');
        $this->subscriptionRepository->expects($this->once())->method('save')->with($subscription);

        $this->orderBiller->billOrdersById([100]);
    }

    public function testExpiredTokenIsNotCharged(): void
    {
        $subscription = $this->givenSubscriptionToBill(['token_expires_at' => '2020-01-31 23:59:59']);

        $this->mitPayment->expects($this->never())->method('makeMitPayment');
        $this->paymentCount->expects($this->once())->method('reduceFailureRetryCount')->with($subscription);
        $this->logger->expects($this->once())->method('warning')
            ->with($this->callback(static fn($message) => str_contains((string)$message, 'token has expired')));

        $this->orderBiller->billOrdersById([100]);
    }

    public function testInactiveTokenIsNotCharged(): void
    {
        $subscription = $this->givenSubscriptionToBill([
            'token_active'     => 0,
            'token_expires_at' => (new \DateTimeImmutable('+1 year'))->format('Y-m-d H:i:s'),
        ]);

        $this->mitPayment->expects($this->never())->method('makeMitPayment');
        $this->paymentCount->expects($this->once())->method('reduceFailureRetryCount')->with($subscription);

        $this->orderBiller->billOrdersById([100]);
    }

    private function givenSubscriptionToBill(array $data): Subscription|MockObject
    {
        $data = array_merge([
            'order_id'      => 100,
            'token'         => 'public-hash',
            'token_active'  => 1,
            'token_visible' => 1,
        ], $data);

        $subscription = $this->createMock(Subscription::class);
        $subscription->method('getId')->willReturn(1);
        $subscription->method('getData')
            ->willReturnCallback(static fn($key = '', $index = null) => $data[$key] ?? null);

        $collection = $this->createMock(Collection::class);
        $collection->method('getIterator')->willReturn(new \ArrayIterator([$subscription]));
        $this->collectionFactory->method('create')->willReturn($collection);

        return $subscription;
    }
}
