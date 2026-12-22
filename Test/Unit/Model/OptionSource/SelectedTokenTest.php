<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Model\OptionSource;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderRepository;
use Magento\Vault\Model\PaymentToken;
use Magento\Vault\Model\PaymentTokenManagement;
use Paytrail\PaymentService\Api\SubscriptionLinkRepositoryInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Model\OptionSource\SelectedToken;
use Paytrail\PaymentService\Model\Subscription;
use Paytrail\PaymentService\Model\Validation\CustomerData;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SelectedTokenTest extends TestCase
{
    private const SUBSCRIPTION_ID = 7;
    private const CUSTOMER_ID     = 1;

    /**
     * @var PaymentTokenManagement|MockObject
     */
    private PaymentTokenManagement|MockObject $paymentTokenManagement;
    /**
     * @var Subscription|MockObject
     */
    private Subscription|MockObject $subscription;
    /**
     * @var SelectedToken
     */
    private SelectedToken $optionSource;

    protected function setUp(): void
    {
        $request = $this->createMock(Http::class);
        $request->method('getParams')->willReturn(['id' => (string)self::SUBSCRIPTION_ID]);
        $request->method('getParam')->willReturnMap([['id', null, (string)self::SUBSCRIPTION_ID]]);

        $subscriptionLinkRepository = $this->createMock(SubscriptionLinkRepositoryInterface::class);
        $subscriptionLinkRepository->method('getOrderIdsBySubscriptionId')->willReturn([100]);

        $order = $this->createMock(Order::class);
        $order->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $orderRepository = $this->createMock(OrderRepository::class);
        $orderRepository->method('get')->willReturn($order);

        $this->subscription = $this->createMock(Subscription::class);
        $this->subscription->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $subscriptionRepository = $this->createMock(SubscriptionRepositoryInterface::class);
        $subscriptionRepository->method('get')->willReturn($this->subscription);

        $this->paymentTokenManagement = $this->createMock(PaymentTokenManagement::class);

        $this->optionSource = new SelectedToken(
            $orderRepository,
            $request,
            $this->paymentTokenManagement,
            new Json(),
            $subscriptionLinkRepository,
            $subscriptionRepository,
            new SubscriptionToken(new CustomerData())
        );
    }

    public function testOnlyValidPaytrailCardsAreListed(): void
    {
        $valid     = $this->createToken(1, '1111', '+1 year');
        $otherType = $this->createToken(2, '2222', '+1 year', 'braintree_cc_vault');
        $expired   = $this->createToken(3, '3333', '-1 day');
        $this->givenCurrentToken(1);

        // core already filters inactive/hidden/expired tokens, the option source must not rely only on that
        $this->paymentTokenManagement->expects($this->once())->method('getVisibleAvailableTokens')
            ->with(self::CUSTOMER_ID)
            ->willReturn([$valid, $otherType, $expired]);

        $options = $this->optionSource->toOptionArray();

        $this->assertSame([1], array_column($options, 'value'));
        $this->assertStringContainsString('1111', (string)$options[0]['label']);
        $this->assertStringContainsString('2030/12', (string)$options[0]['label']);
    }

    /**
     * The currently assigned card stays visible (marked) when it's no longer valid,
     * so the form doesn't silently switch the subscription to another card.
     */
    public function testCurrentExpiredCardIsShownAsMarkedOption(): void
    {
        $valid   = $this->createToken(1, '1111', '+1 year');
        $current = $this->createToken(5, '5555', '-1 month');
        $this->givenCurrentToken(5);

        $this->paymentTokenManagement->method('getVisibleAvailableTokens')->willReturn([$valid]);
        $this->paymentTokenManagement->method('getListByCustomerId')->willReturn([$valid, $current]);

        $options = $this->optionSource->toOptionArray();

        $this->assertSame([5, 1], array_column($options, 'value'));
        $this->assertStringContainsString('expired or inactive', (string)$options[0]['label']);
    }

    public function testCurrentValidCardIsNotDuplicated(): void
    {
        $valid = $this->createToken(1, '1111', '+1 year');
        $this->givenCurrentToken(1);

        $this->paymentTokenManagement->method('getVisibleAvailableTokens')->willReturn([$valid]);
        $this->paymentTokenManagement->expects($this->never())->method('getListByCustomerId');

        $this->assertSame([1], array_column($this->optionSource->toOptionArray(), 'value'));
    }

    private function givenCurrentToken(int $tokenId): void
    {
        $this->subscription->method('getData')->willReturnMap([['selected_token', null, $tokenId]]);
    }

    private function createToken(
        int $id,
        string $maskedCc,
        string $expiresModifier,
        string $methodCode = Config::VAULT_CODE
    ): PaymentToken {
        // option source uses getId(), which only exists on the model (core returns models)
        $token = $this->createMock(PaymentToken::class);
        $token->method('getEntityId')->willReturn($id);
        $token->method('getId')->willReturn($id);
        $token->method('getPaymentMethodCode')->willReturn($methodCode);
        $token->method('getExpiresAt')
            ->willReturn((new \DateTimeImmutable($expiresModifier))->format('Y-m-d H:i:s'));
        $token->method('getTokenDetails')
            ->willReturn(json_encode(['maskedCC' => $maskedCc, 'expirationDate' => '2030/12']));

        return $token;
    }
}
