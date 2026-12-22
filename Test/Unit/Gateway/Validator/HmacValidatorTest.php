<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Gateway\Validator;

use Paytrail\PaymentService\Gateway\Validator\HmacValidator;
use Paytrail\PaymentService\Logger\PaytrailLogger;
use Paytrail\PaymentService\Model\Adapter\Adapter;
use Paytrail\SDK\Client;
use Paytrail\SDK\Util\Signature;
use PHPUnit\Framework\TestCase;

class HmacValidatorTest extends TestCase
{
    private const MERCHANT_ID = 375917;
    private const SECRET      = 'SAIPPUAKAUPPIAS';

    /**
     * @var HmacValidator
     */
    private HmacValidator $validator;

    protected function setUp(): void
    {
        $adapter = $this->createMock(Adapter::class);
        $adapter->method('initPaytrailMerchantClient')
            ->willReturn(new Client(self::MERCHANT_ID, self::SECRET, 'unit-test'));

        $this->validator = new HmacValidator($this->createMock(PaytrailLogger::class), $adapter);
    }

    public function testValidSignatureIsAccepted(): void
    {
        $params = $this->signedParams();

        $this->assertTrue($this->validator->validateHmac($params, $params['signature']));
    }

    public function testTamperedSignedParamIsRejected(): void
    {
        $params = $this->signedParams();
        $params['checkout-card-token'] = 'ATTACKER-TOKEN';

        $this->assertFalse($this->validator->validateHmac($params, $params['signature']));
    }

    /**
     * Documents a Paytrail limitation: only checkout-* params are signed,
     * so card details sent without the prefix can be changed without breaking the signature.
     */
    public function testUnprefixedParamsAreNotCoveredBySignature(): void
    {
        $params = $this->signedParams();
        $params['partial_pan'] = '0000';

        $this->assertTrue($this->validator->validateHmac($params, $params['signature']));
    }

    public function testMissingTransactionIdDoesNotThrow(): void
    {
        $params = $this->signedParams();
        unset($params['checkout-transaction-id']);

        $this->assertFalse($this->validator->validateHmac($params, $params['signature']));
    }

    private function signedParams(): array
    {
        $params = [
            'checkout-account'        => (string)self::MERCHANT_ID,
            'checkout-algorithm'      => 'sha256',
            'checkout-reference'      => '1000001014',
            'checkout-transaction-id' => 'transaction-id',
            'checkout-status'         => 'ok',
            'checkout-card-token'     => 'CARD-TOKEN',
            'partial_pan'             => '4242',
        ];
        $params['signature'] = Signature::calculateHmac($params, '', self::SECRET);

        return $params;
    }
}
