<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Controller\Adminhtml\Recurring;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Controller\Adminhtml\Recurring\Save;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Model\Subscription;
use Paytrail\PaymentService\Model\Validation\CustomerData;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SaveTest extends TestCase
{
    private const SUBSCRIPTION_ID  = 7;
    private const CUSTOMER_ID      = 1;
    private const CURRENT_TOKEN_ID = 10;
    private const NEW_TOKEN_ID     = 11;

    /**
     * @var SubscriptionRepositoryInterface|MockObject
     */
    private SubscriptionRepositoryInterface|MockObject $subscriptionRepository;
    /**
     * @var PaymentTokenRepositoryInterface|MockObject
     */
    private PaymentTokenRepositoryInterface|MockObject $paymentTokenRepository;
    /**
     * @var Subscription|MockObject
     */
    private Subscription|MockObject $subscription;
    /**
     * @var Redirect|MockObject
     */
    private Redirect|MockObject $redirect;

    /**
     * @var array
     */
    private array $params = [];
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
        $this->paymentTokenRepository = $this->createMock(PaymentTokenRepositoryInterface::class);

        $this->subscription = $this->createMock(Subscription::class);
        $this->subscription->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
        $this->subscription->method('getData')->willReturnMap([
            ['selected_token', null, self::CURRENT_TOKEN_ID],
        ]);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
    }

    public function testValidCardIsSaved(): void
    {
        $this->givenParams(['entity_id' => self::SUBSCRIPTION_ID, 'selected_token' => self::NEW_TOKEN_ID]);
        $this->givenSubscriptionExists();
        $this->givenToken(self::NEW_TOKEN_ID);

        $this->subscription->expects($this->once())->method('setSelectedToken')->with(self::NEW_TOKEN_ID);
        $this->subscriptionRepository->expects($this->once())->method('save')->with($this->subscription);
        $this->redirect->expects($this->once())->method('setPath')->with('recurring_payments/recurring');

        $this->createController()->execute();

        $this->assertSame(['Recurring payment has been saved.'], $this->successes);
    }

    /**
     * @dataProvider invalidTokenProvider
     */
    public function testInvalidCardIsNotSaved(array $tokenData, string $expectedError): void
    {
        $this->givenParams(['entity_id' => self::SUBSCRIPTION_ID, 'selected_token' => self::NEW_TOKEN_ID]);
        $this->givenSubscriptionExists();
        $this->givenToken(self::NEW_TOKEN_ID, $tokenData);

        $this->subscription->expects($this->never())->method('setSelectedToken');
        $this->subscriptionRepository->expects($this->never())->method('save');
        $this->redirect->expects($this->once())->method('setPath')
            ->with('recurring_payments/recurring/view', ['id' => self::SUBSCRIPTION_ID]);

        $this->createController()->execute();

        $this->assertSame([$expectedError], $this->errors);
    }

    public static function invalidTokenProvider(): array
    {
        return [
            'expired'        => [['expires_at' => '2020-01-31 23:59:59'], 'The selected card has expired.'],
            'inactive'       => [['is_active' => false], 'The selected card is not active.'],
            'other customer' => [
                ['customer_id' => 99],
                "The selected card doesn't belong to the subscription's customer."
            ],
            'not existing'   => [['entity_id' => null], 'The selected card does not exist.'],
        ];
    }

    /**
     * Saving other fields must be possible even when the currently assigned card is no longer valid.
     */
    public function testUnchangedCardIsNotValidated(): void
    {
        $this->givenParams([
            'entity_id'      => self::SUBSCRIPTION_ID,
            'selected_token' => self::CURRENT_TOKEN_ID,
            'retry_count'    => '3',
        ]);
        $this->givenSubscriptionExists();

        $this->paymentTokenRepository->expects($this->never())->method('getById');
        $this->subscription->expects($this->never())->method('setSelectedToken');
        $this->subscription->expects($this->once())->method('setRetryCount')->with(3);
        $this->subscriptionRepository->expects($this->once())->method('save');

        $this->createController()->execute();
    }

    /**
     * @dataProvider invalidRetryCountProvider
     */
    public function testInvalidRetryCountIsRejected(string $retryCount): void
    {
        $this->givenParams(['entity_id' => self::SUBSCRIPTION_ID, 'retry_count' => $retryCount]);
        $this->givenSubscriptionExists();

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->createController()->execute();

        $this->assertSame(['Failure retries left must be a non-negative number.'], $this->errors);
    }

    public static function invalidRetryCountProvider(): array
    {
        return [
            'negative'    => ['-1'],
            'not numeric' => ['abc'],
        ];
    }

    /**
     * Only fields editable in the form are saved, other request params are ignored.
     */
    public function testNonEditableFieldsAreIgnored(): void
    {
        $this->givenParams([
            'entity_id'   => self::SUBSCRIPTION_ID,
            'customer_id' => 99,
            'status'      => 'closed',
            'retry_count' => '1',
        ]);
        $this->givenSubscriptionExists();

        $this->subscription->expects($this->never())->method('setData');
        $this->subscription->expects($this->never())->method('setCustomerId');
        $this->subscription->expects($this->never())->method('setStatus');
        $this->subscriptionRepository->expects($this->once())->method('save');

        $this->createController()->execute();
    }

    public function testMissingIdIsRejected(): void
    {
        $this->givenParams(['selected_token' => self::NEW_TOKEN_ID]);

        $this->subscriptionRepository->expects($this->never())->method('save');
        $this->redirect->expects($this->once())->method('setPath')->with('recurring_payments/recurring');

        $this->createController()->execute();

        $this->assertSame(['Recurring payment not found.'], $this->errors);
    }

    public function testNotExistingSubscriptionIsRejected(): void
    {
        $this->givenParams(['entity_id' => self::SUBSCRIPTION_ID]);
        $this->subscriptionRepository->method('get')
            ->willThrowException(new NoSuchEntityException(__('No recurring payment found with id 7')));

        $this->subscriptionRepository->expects($this->never())->method('save');

        $this->createController()->execute();

        $this->assertSame(['No recurring payment found with id 7'], $this->errors);
    }

    private function createController(): Save
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')
            ->willReturnCallback(fn($key, $default = null) => $this->params[$key] ?? $default);

        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->redirect);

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

        return new Save(
            $context,
            $this->subscriptionRepository,
            $this->paymentTokenRepository,
            new SubscriptionToken(new CustomerData())
        );
    }

    private function givenParams(array $params): void
    {
        $this->params = $params;
    }

    private function givenSubscriptionExists(): void
    {
        $this->subscriptionRepository->method('get')->with(self::SUBSCRIPTION_ID)->willReturn($this->subscription);
    }

    private function givenToken(int $tokenId, array $overrides = []): void
    {
        $data = array_merge([
            'entity_id'   => $tokenId,
            'customer_id' => self::CUSTOMER_ID,
            'is_active'   => true,
            'expires_at'  => (new \DateTimeImmutable('+1 year'))->format('Y-m-d H:i:s'),
        ], $overrides);

        $token = $this->createMock(PaymentTokenInterface::class);
        $token->method('getEntityId')->willReturn($data['entity_id']);
        $token->method('getCustomerId')->willReturn($data['customer_id']);
        $token->method('getPaymentMethodCode')->willReturn(Config::VAULT_CODE);
        $token->method('getIsActive')->willReturn($data['is_active']);
        $token->method('getIsVisible')->willReturn(true);
        $token->method('getExpiresAt')->willReturn($data['expires_at']);

        $this->paymentTokenRepository->method('getById')->with($tokenId)->willReturn($token);
    }
}
