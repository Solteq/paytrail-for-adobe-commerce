<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Controller\Card;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use Magento\Vault\Model\ResourceModel\PaymentToken;
use Paytrail\PaymentService\Api\Data\SubscriptionInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Controller\Card\Change;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Model\Validation\CustomerData;
use Paytrail\PaymentService\Model\Validation\PreventAdminActions;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ChangeTest extends TestCase
{
    private const CUSTOMER_ID     = 2;
    private const SUBSCRIPTION_ID = 1;
    private const TOKEN_ID        = 20;

    /**
     * @var SubscriptionRepositoryInterface|MockObject
     */
    private SubscriptionRepositoryInterface|MockObject $subscriptionRepository;
    /**
     * @var PaymentToken|MockObject
     */
    private PaymentToken|MockObject $paymentTokenResource;
    /**
     * @var PaymentTokenRepositoryInterface|MockObject
     */
    private PaymentTokenRepositoryInterface|MockObject $paymentTokenRepository;
    /**
     * @var PreventAdminActions|MockObject
     */
    private PreventAdminActions|MockObject $preventAdminActions;
    /**
     * @var LoggerInterface|MockObject
     */
    private LoggerInterface|MockObject $logger;
    /**
     * @var Change
     */
    private Change $controller;

    /**
     * @var array
     */
    private array $errors = [];
    /**
     * @var array
     */
    private array $successes = [];

    protected function setUp(): void
    {
        $this->subscriptionRepository = $this->createMock(SubscriptionRepositoryInterface::class);
        $this->paymentTokenResource   = $this->createMock(PaymentToken::class);
        $this->paymentTokenRepository = $this->createMock(PaymentTokenRepositoryInterface::class);
        $this->preventAdminActions    = $this->createMock(PreventAdminActions::class);
        $this->logger                 = $this->createMock(LoggerInterface::class);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            ['subscription_id', null, (string)self::SUBSCRIPTION_ID],
            ['selected_token', null, 'public-hash'],
        ]);

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);

        $messageManager = $this->createMock(ManagerInterface::class);
        $messageManager->method('addErrorMessage')->willReturnCallback(function ($message) use ($messageManager) {
            $this->errors[] = (string)$message;

            return $messageManager;
        });
        $messageManager->method('addSuccessMessage')->willReturnCallback(function ($message) use ($messageManager) {
            $this->successes[] = (string)$message;

            return $messageManager;
        });

        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messageManager);

        $customerSession = $this->createMock(Session::class);
        $customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);

        $this->controller = new Change(
            $context,
            $this->subscriptionRepository,
            $this->logger,
            $this->paymentTokenResource,
            $customerSession,
            $this->preventAdminActions,
            $this->paymentTokenRepository,
            new CustomerData(),
            new SubscriptionToken()
        );
    }

    public function testCardIsChanged(): void
    {
        $subscription = $this->givenSubscription(self::CUSTOMER_ID);
        $this->givenCustomerToken($this->createToken());

        $subscription->expects($this->once())->method('setSelectedToken')->with(self::TOKEN_ID);
        $this->subscriptionRepository->expects($this->once())->method('save')->with($subscription);

        $this->controller->execute();

        $this->assertSame(['Card for subscription changed successfully'], $this->successes);
        $this->assertSame([], $this->errors);
    }

    /**
     * Customer must not be able to move another customer's subscription to their own card.
     */
    public function testForeignSubscriptionIsRejected(): void
    {
        $this->givenSubscription(1);
        $this->givenCustomerToken($this->createToken());

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['Unable to change card'], $this->errors);
    }

    /**
     * Missing and foreign subscriptions return the same message, so subscription ids can't be enumerated.
     */
    public function testMissingSubscriptionReturnsSameMessageAsForeign(): void
    {
        $this->subscriptionRepository->method('get')
            ->willThrowException(new NoSuchEntityException(__('No recurring payment found with id 1')));
        $this->givenCustomerToken($this->createToken());

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['Unable to change card'], $this->errors);
    }

    public function testExpiredCardIsRejectedWithReason(): void
    {
        $this->givenSubscription(self::CUSTOMER_ID);
        $this->givenCustomerToken($this->createToken(['expires_at' => '2020-01-31 23:59:59']));

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['Unable to change card: The selected card has expired.'], $this->errors);
    }

    public function testInactiveCardIsRejectedWithReason(): void
    {
        $this->givenSubscription(self::CUSTOMER_ID);
        $this->givenCustomerToken($this->createToken(['is_active' => false]));

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['Unable to change card: The selected card is not active.'], $this->errors);
    }

    public function testUnknownCardIsRejected(): void
    {
        $this->paymentTokenResource->method('getByPublicHash')->willReturn([]);

        $this->subscriptionRepository->expects($this->never())->method('get');
        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['Unable to change card'], $this->errors);
    }

    public function testSaveErrorDetailsAreNotShownToCustomer(): void
    {
        $this->givenSubscription(self::CUSTOMER_ID);
        $this->givenCustomerToken($this->createToken());
        $this->subscriptionRepository->method('save')->willThrowException(
            new CouldNotSaveException(__('Could not save Recurring Payment: SQLSTATE[23000]'))
        );

        $this->logger->expects($this->once())->method('error')->with($this->stringContains('SQLSTATE'));

        $this->controller->execute();

        $this->assertSame(['Unable to change card'], $this->errors);
    }

    public function testAdminLoggedInAsCustomerIsRejected(): void
    {
        $this->preventAdminActions->method('isAdminAsCustomer')->willReturn(true);

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame(['Admin user is not authorized for this operation'], $this->errors);
    }

    private function givenSubscription(int $customerId): SubscriptionInterface|MockObject
    {
        $subscription = $this->createMock(SubscriptionInterface::class);
        $subscription->method('getCustomerId')->willReturn($customerId);
        $this->subscriptionRepository->method('get')->with(self::SUBSCRIPTION_ID)->willReturn($subscription);

        return $subscription;
    }

    private function givenCustomerToken(PaymentTokenInterface $token): void
    {
        $this->paymentTokenResource->method('getByPublicHash')
            ->with('public-hash', self::CUSTOMER_ID)
            ->willReturn([SubscriptionInterface::FIELD_ENTITY_ID => self::TOKEN_ID]);
        $this->paymentTokenRepository->method('getById')->with(self::TOKEN_ID)->willReturn($token);
    }

    private function createToken(array $overrides = []): PaymentTokenInterface
    {
        $data = array_merge([
            'is_active'  => true,
            'expires_at' => (new \DateTimeImmutable('+1 year'))->format('Y-m-d H:i:s'),
        ], $overrides);

        $token = $this->createMock(PaymentTokenInterface::class);
        $token->method('getEntityId')->willReturn(self::TOKEN_ID);
        $token->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $token->method('getPaymentMethodCode')->willReturn(Config::VAULT_CODE);
        $token->method('getIsActive')->willReturn($data['is_active']);
        $token->method('getIsVisible')->willReturn(true);
        $token->method('getExpiresAt')->willReturn($data['expires_at']);

        return $token;
    }
}
