<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Controller\Callback;

use Magento\Checkout\Model\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Gateway\Validator\ResultInterface as ValidationResult;
use Magento\Sales\Model\Order;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use Magento\Vault\Model\PaymentTokenFactory;
use Magento\Vault\Model\PaymentTokenManagement;
use Paytrail\PaymentService\Controller\Callback\PayAndAddCardCallback;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Gateway\Validator\ResponseValidator;
use Paytrail\PaymentService\Logger\PaytrailLogger;
use Paytrail\PaymentService\Model\FinnishReferenceNumber;
use Paytrail\PaymentService\Model\Receipt\ProcessPayment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PayAndAddCardCallbackTest extends TestCase
{
    private const CUSTOMER_ID = 1;

    /**
     * @var RequestInterface|MockObject
     */
    private RequestInterface|MockObject $request;
    /**
     * @var ResponseValidator|MockObject
     */
    private ResponseValidator|MockObject $responseValidator;
    /**
     * @var FinnishReferenceNumber|MockObject
     */
    private FinnishReferenceNumber|MockObject $referenceNumber;
    /**
     * @var ProcessPayment|MockObject
     */
    private ProcessPayment|MockObject $processPayment;
    /**
     * @var PaymentTokenFactory|MockObject
     */
    private PaymentTokenFactory|MockObject $paymentTokenFactory;
    /**
     * @var PaymentTokenRepositoryInterface|MockObject
     */
    private PaymentTokenRepositoryInterface|MockObject $tokenRepository;
    /**
     * @var PaymentTokenManagement|MockObject
     */
    private PaymentTokenManagement|MockObject $paymentTokenManagement;
    /**
     * @var PaytrailLogger|MockObject
     */
    private PaytrailLogger|MockObject $logger;
    /**
     * @var Order|MockObject
     */
    private Order|MockObject $order;
    /**
     * @var PayAndAddCardCallback
     */
    private PayAndAddCardCallback $controller;

    /**
     * Data passed to the JSON result.
     *
     * @var array
     */
    private array $responseData = [];

    protected function setUp(): void
    {
        $this->request                = $this->createMock(RequestInterface::class);
        $this->responseValidator      = $this->createMock(ResponseValidator::class);
        $this->referenceNumber        = $this->createMock(FinnishReferenceNumber::class);
        $this->processPayment         = $this->createMock(ProcessPayment::class);
        $this->paymentTokenFactory    = $this->createMock(PaymentTokenFactory::class);
        $this->tokenRepository        = $this->createMock(PaymentTokenRepositoryInterface::class);
        $this->paymentTokenManagement = $this->createMock(PaymentTokenManagement::class);
        $this->logger                 = $this->createMock(PaytrailLogger::class);
        $this->order                  = $this->createMock(Order::class);
        $this->paymentTokenFactory->method('create')
            ->willReturnCallback(fn() => $this->createMock(PaymentTokenInterface::class));

        $this->rebuildController();
    }

    public function testInvalidSignatureIsRejectedBeforeAnyProcessing(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(false);

        $this->referenceNumber->expects($this->never())->method('getOrderByReference');
        $this->tokenRepository->expects($this->never())->method('save');
        $this->processPayment->expects($this->never())->method('process');

        $this->controller->execute();

        $this->assertSame('false', $this->responseData['success']);
        $this->assertSame(['process_error' => 'Invalid request'], $this->responseData['error']);
    }

    /**
     * Before the fix, cards were saved without any signature check for orders
     * that were no longer pending (payment processing, which validates HMAC, was skipped).
     */
    public function testInvalidSignatureIsRejectedForProcessedOrder(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(false);
        $this->givenOrder('processing', self::CUSTOMER_ID);

        $this->tokenRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame('false', $this->responseData['success']);
    }

    public function testValidCallbackSavesNewCard(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->givenOrder('processing', self::CUSTOMER_ID);
        $this->paymentTokenManagement->method('getByPublicHash')->willReturn(null);

        $token = $this->createMock(PaymentTokenInterface::class);
        $this->paymentTokenFactory = $this->createMock(PaymentTokenFactory::class);
        $this->paymentTokenFactory->method('create')->willReturn($token);
        $this->rebuildController();

        $token->expects($this->once())->method('setCustomerId')->with(self::CUSTOMER_ID);
        $token->expects($this->once())->method('setPaymentMethodCode')->with(Config::CC_VAULT_CODE);
        $token->expects($this->once())->method('setGatewayToken')->with('CARD-TOKEN');
        $token->expects($this->once())->method('setExpiresAt')->with('2030-12-31 23:59:59');
        $token->expects($this->once())->method('setTokenDetails')
            ->with('{"type":"VI","maskedCC":"4242","expirationDate":"2030\/12"}');
        $this->tokenRepository->expects($this->once())->method('save')->with($token);

        $this->controller->execute();

        $this->assertSame('true', $this->responseData['success']);
    }

    public function testValidCallbackReactivatesExistingCard(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->givenOrder('processing', self::CUSTOMER_ID);

        $existingToken = $this->createMock(PaymentTokenInterface::class);
        $this->paymentTokenManagement->method('getByPublicHash')->willReturn($existingToken);

        $existingToken->expects($this->once())->method('setIsActive')->with(true);
        $existingToken->expects($this->once())->method('setIsVisible')->with(true);
        $this->paymentTokenFactory = $this->createMock(PaymentTokenFactory::class);
        $this->paymentTokenFactory->expects($this->never())->method('create');
        $this->rebuildController();
        $this->tokenRepository->expects($this->once())->method('save')->with($existingToken);

        $this->controller->execute();
    }

    public function testCardIsNotSavedForFailedPayment(): void
    {
        $this->givenRequest($this->callbackParams(['checkout-status' => 'fail']));
        $this->givenSignature(true);
        $this->givenOrder('processing', self::CUSTOMER_ID);

        $this->tokenRepository->expects($this->never())->method('save');

        $this->controller->execute();
    }

    public function testCardIsNotSavedForGuestOrder(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->givenOrder('processing', null);

        $this->tokenRepository->expects($this->never())->method('save');

        $this->controller->execute();
    }

    public function testCardIsNotSavedWithoutCardToken(): void
    {
        $params = $this->callbackParams();
        unset($params['checkout-card-token']);
        $this->givenRequest($params);
        $this->givenSignature(true);
        $this->givenOrder('processing', self::CUSTOMER_ID);

        $this->tokenRepository->expects($this->never())->method('save');

        $this->controller->execute();
    }

    /**
     * @dataProvider invalidCardDataProvider
     */
    public function testInvalidCardDataDoesNotBlockPaymentProcessing(array $override): void
    {
        $this->givenRequest($this->callbackParams($override));
        $this->givenSignature(true);
        $this->givenOrder('pending_payment', self::CUSTOMER_ID);

        $this->tokenRepository->expects($this->never())->method('save');
        $this->logger->expects($this->once())->method('error')
            ->with($this->stringContains('unable to save card'));
        $this->processPayment->expects($this->once())->method('process')->willReturn([]);

        $this->controller->execute();

        $this->assertSame('true', $this->responseData['success']);
    }

    public static function invalidCardDataProvider(): array
    {
        return [
            'unknown card type' => [['type' => 'Foo']],
            'array card type'   => [['type' => ['Visa']]],
            'missing type'      => [['type' => null]],
            'non numeric pan'   => [['partial_pan' => 'abcd']],
            'too long pan'      => [['partial_pan' => '424242']],
            'month 13'          => [['expire_month' => '13']],
            'month 0'           => [['expire_month' => '0']],
            'short year'        => [['expire_year' => '30']],
        ];
    }

    public function testErrorWhileSavingCardDoesNotBlockPaymentProcessing(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->givenOrder('pending_payment', self::CUSTOMER_ID);
        $this->tokenRepository->method('save')->willThrowException(new \TypeError('broken token'));

        $this->processPayment->expects($this->once())->method('process')->willReturn([]);

        $this->controller->execute();

        $this->assertSame('true', $this->responseData['success']);
    }

    public function testPendingOrderPaymentIsProcessed(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->givenOrder('pending_payment', self::CUSTOMER_ID);

        $this->processPayment->expects($this->once())->method('process')->willReturn([]);

        $this->controller->execute();
    }

    public function testProcessedOrderPaymentIsNotProcessedAgain(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->givenOrder('processing', self::CUSTOMER_ID);

        $this->processPayment->expects($this->never())->method('process');

        $this->controller->execute();
    }

    public function testInternalErrorIsNotExposedInResponse(): void
    {
        $this->givenRequest($this->callbackParams());
        $this->givenSignature(true);
        $this->referenceNumber->method('getOrderByReference')
            ->willThrowException(new \RuntimeException('SQLSTATE[42S02]: table sales_order missing'));

        $this->logger->expects($this->once())->method('error')->with($this->stringContains('SQLSTATE'));

        $this->controller->execute();

        $this->assertSame('false', $this->responseData['success']);
        $this->assertSame(['process_error' => 'Unable to process callback'], $this->responseData['error']);
    }

    private function rebuildController(): void
    {
        $jsonResult = $this->createMock(JsonResult::class);
        $jsonResult->method('setData')->willReturnCallback(function ($data) use ($jsonResult) {
            $this->responseData = $data;

            return $jsonResult;
        });
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($jsonResult);

        $gatewayConfig = $this->createMock(Config::class);
        $gatewayConfig->method('getCcVaultCode')->willReturn(Config::CC_VAULT_CODE);

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('getHash')
            ->willReturnCallback(static fn($value) => 'hash-' . hash('sha256', (string)$value));

        $this->controller = new PayAndAddCardCallback(
            $this->createMock(Session::class),
            $this->processPayment,
            $this->request,
            $resultFactory,
            $gatewayConfig,
            $this->referenceNumber,
            $this->paymentTokenFactory,
            new Json(),
            $this->tokenRepository,
            $this->paymentTokenManagement,
            $encryptor,
            $this->logger,
            $this->responseValidator
        );
    }

    private function callbackParams(array $override = []): array
    {
        $params = array_merge([
            'checkout-account'        => '375917',
            'checkout-algorithm'      => 'sha256',
            'checkout-reference'      => '1000001014',
            'checkout-transaction-id' => 'transaction-id',
            'checkout-status'         => 'ok',
            'checkout-card-token'     => 'CARD-TOKEN',
            'signature'               => 'signature',
            'type'                    => 'Visa',
            'partial_pan'             => '4242',
            'expire_month'            => '12',
            'expire_year'             => '2030',
        ], $override);

        return array_filter($params, static fn($value) => $value !== null);
    }

    private function givenRequest(array $params): void
    {
        $this->request->method('getParams')->willReturn($params);
        $this->request->method('getParam')
            ->willReturnCallback(static fn($key, $default = null) => $params[$key] ?? $default);
    }

    private function givenSignature(bool $isValid): void
    {
        $result = $this->createMock(ValidationResult::class);
        $result->method('isValid')->willReturn($isValid);
        $result->method('getFailsDescription')->willReturn($isValid ? [] : ['Invalid response data from Paytrail']);
        $this->responseValidator->method('validate')->willReturn($result);
    }

    private function givenOrder(string $status, ?int $customerId): void
    {
        $this->order->method('getStatus')->willReturn($status);
        $this->order->method('getCustomerId')->willReturn($customerId);
        $this->order->method('getId')->willReturn(101);
        $this->referenceNumber->method('getOrderByReference')->willReturn($this->order);
    }
}
