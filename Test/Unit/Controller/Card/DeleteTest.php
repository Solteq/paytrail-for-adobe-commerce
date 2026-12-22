<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Controller\Card;

use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenManagementInterface;
use Paytrail\PaymentService\Api\CardManagementInterface;
use Paytrail\PaymentService\Controller\Card\Delete;
use Paytrail\PaymentService\Model\Validation\PreventAdminActions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class DeleteTest extends TestCase
{
    private const CUSTOMER_ID = 3;
    private const TOKEN_ID    = 30;

    /**
     * @var Session|MockObject
     */
    private Session|MockObject $customerSession;
    /**
     * @var PaymentTokenManagementInterface|MockObject
     */
    private PaymentTokenManagementInterface|MockObject $paymentTokenManagement;
    /**
     * @var CardManagementInterface|MockObject
     */
    private CardManagementInterface|MockObject $cardManagement;
    /**
     * @var PreventAdminActions|MockObject
     */
    private PreventAdminActions|MockObject $preventAdminActions;
    /**
     * @var LoggerInterface|MockObject
     */
    private LoggerInterface|MockObject $logger;
    /**
     * @var Redirect|MockObject
     */
    private Redirect|MockObject $redirect;
    /**
     * @var Delete
     */
    private Delete $controller;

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
        $this->customerSession        = $this->createMock(Session::class);
        $this->paymentTokenManagement = $this->createMock(PaymentTokenManagementInterface::class);
        $this->cardManagement         = $this->createMock(CardManagementInterface::class);
        $this->preventAdminActions    = $this->createMock(PreventAdminActions::class);
        $this->logger                 = $this->createMock(LoggerInterface::class);

        $this->customerSession->method('getCustomerId')->willReturn(self::CUSTOMER_ID);

        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnMap([
            [PaymentTokenInterface::PUBLIC_HASH, null, 'public-hash'],
        ]);

        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $this->redirect->method('setRefererOrBaseUrl')->willReturnSelf();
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

        $this->controller = new Delete(
            $context,
            $this->customerSession,
            $this->paymentTokenManagement,
            $this->cardManagement,
            $this->preventAdminActions,
            $this->logger
        );
    }

    public function testCardIsDeletedThroughCardManagement(): void
    {
        $this->givenLoggedIn();
        $this->givenCustomerToken();

        $this->cardManagement->expects($this->once())->method('delete')->with((string)self::TOKEN_ID)
            ->willReturn(true);

        $this->controller->execute();

        $this->assertSame(['Stored Payment Method was successfully removed'], $this->successes);
        $this->assertSame([], $this->errors);
    }

    public function testCardWithActiveSubscriptionIsNotDeleted(): void
    {
        $this->givenLoggedIn();
        $this->givenCustomerToken();
        $this->cardManagement->method('delete')
            ->willThrowException(new LocalizedException(__('The card has active subscriptions')));

        $this->controller->execute();

        $this->assertSame(['The card has active subscriptions'], $this->errors);
        $this->assertSame([], $this->successes);
    }

    public function testUnknownCardIsNotDeleted(): void
    {
        $this->givenLoggedIn();
        $this->paymentTokenManagement->method('getByPublicHash')->willReturn(null);

        $this->cardManagement->expects($this->never())->method('delete');

        $this->controller->execute();

        $this->assertSame(['Card not found'], $this->errors);
    }

    public function testInternalLocalizedErrorIsNotShownToCustomer(): void
    {
        $this->givenLoggedIn();
        $this->givenCustomerToken();
        $this->cardManagement->method('delete')
            ->willThrowException(new CouldNotSaveException(__('SQLSTATE[HY000]: General error')));

        $this->logger->expects($this->once())->method('error')->with($this->stringContains('SQLSTATE'));

        $this->controller->execute();

        $this->assertSame(['Deletion failure. Please try again.'], $this->errors);
    }

    public function testUnexpectedErrorIsNotShownToCustomer(): void
    {
        $this->givenLoggedIn();
        $this->givenCustomerToken();
        $this->cardManagement->method('delete')->willThrowException(new \RuntimeException('connection lost'));

        $this->logger->expects($this->once())->method('error')->with('connection lost');

        $this->controller->execute();

        $this->assertSame(['Deletion failure. Please try again.'], $this->errors);
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $this->customerSession->method('isLoggedIn')->willReturn(false);

        $this->cardManagement->expects($this->never())->method('delete');
        $this->redirect->expects($this->once())->method('setPath')->with('customer/account/login');

        $this->controller->execute();
    }

    public function testAdminLoggedInAsCustomerIsRejected(): void
    {
        $this->givenLoggedIn();
        $this->preventAdminActions->method('isAdminAsCustomer')->willReturn(true);

        $this->cardManagement->expects($this->never())->method('delete');

        $this->controller->execute();

        $this->assertSame(['Admin user is not authorized for this operation'], $this->errors);
    }

    private function givenLoggedIn(): void
    {
        $this->customerSession->method('isLoggedIn')->willReturn(true);
    }

    private function givenCustomerToken(): void
    {
        $token = $this->createMock(PaymentTokenInterface::class);
        $token->method('getEntityId')->willReturn(self::TOKEN_ID);
        $this->paymentTokenManagement->method('getByPublicHash')
            ->with('public-hash', self::CUSTOMER_ID)
            ->willReturn($token);
    }
}
