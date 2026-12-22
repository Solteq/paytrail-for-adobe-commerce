<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Test\Unit\Model\Validation;

use Magento\Framework\Exception\LocalizedException;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Paytrail\PaymentService\Api\Data\SubscriptionInterface;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Model\Validation\CustomerData;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SubscriptionTokenTest extends TestCase
{
    private const CUSTOMER_ID = 5;

    /**
     * @var SubscriptionToken
     */
    private SubscriptionToken $validator;

    /**
     * @var SubscriptionInterface|MockObject
     */
    private SubscriptionInterface|MockObject $subscription;

    protected function setUp(): void
    {
        $this->validator    = new SubscriptionToken(new CustomerData());
        $this->subscription = $this->createMock(SubscriptionInterface::class);
        $this->subscription->method('getCustomerId')->willReturn(self::CUSTOMER_ID);
    }

    public function testValidTokenPasses(): void
    {
        $this->validator->validate($this->createToken(), $this->subscription);

        $this->addToAssertionCount(1);
    }

    /**
     * Legacy/migrated tokens may have no expires_at; they must stay usable.
     */
    public function testTokenWithoutExpiryDatePasses(): void
    {
        $this->validator->validate($this->createToken(['expires_at' => null]), $this->subscription);

        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider invalidTokenProvider
     */
    public function testInvalidTokenIsRejected(array $overrides, string $expectedMessage): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->validator->validate($this->createToken($overrides), $this->subscription);
    }

    public static function invalidTokenProvider(): array
    {
        return [
            'not existing'     => [['entity_id' => null], 'does not exist'],
            'other customer'   => [['customer_id' => 99], "doesn't belong"],
            'other method'     => [['payment_method_code' => 'braintree_cc_vault'], 'not a Paytrail card'],
            'inactive'         => [['is_active' => false], 'not active'],
            'hidden'           => [['is_visible' => false], 'not active'],
            'expired'          => [['expires_at' => self::date('-1 day')], 'has expired'],
        ];
    }

    /**
     * @dataProvider expiresAtProvider
     */
    public function testIsExpired(?string $expiresAt, bool $expected): void
    {
        $this->assertSame($expected, $this->validator->isExpired($expiresAt));
    }

    public static function expiresAtProvider(): array
    {
        return [
            'future'        => [self::date('+1 day'), false],
            'past'          => [self::date('-1 second'), true],
            'null'          => [null, false],
            'empty'         => ['', false],
            'invalid'       => ['not-a-date', true],
        ];
    }

    private function createToken(array $overrides = []): PaymentTokenInterface
    {
        $data = array_merge([
            'entity_id'           => 10,
            'customer_id'         => self::CUSTOMER_ID,
            'payment_method_code' => Config::VAULT_CODE,
            'is_active'           => true,
            'is_visible'          => true,
            'expires_at'          => self::date('+1 year'),
        ], $overrides);

        $token = $this->createMock(PaymentTokenInterface::class);
        $token->method('getEntityId')->willReturn($data['entity_id']);
        $token->method('getCustomerId')->willReturn($data['customer_id']);
        $token->method('getPaymentMethodCode')->willReturn($data['payment_method_code']);
        $token->method('getIsActive')->willReturn($data['is_active']);
        $token->method('getIsVisible')->willReturn($data['is_visible']);
        $token->method('getExpiresAt')->willReturn($data['expires_at']);

        return $token;
    }

    private static function date(string $modifier): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify($modifier)->format('Y-m-d H:i:s');
    }
}
