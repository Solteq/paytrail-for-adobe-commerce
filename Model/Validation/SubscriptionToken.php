<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Model\Validation;

use Magento\Framework\Exception\LocalizedException;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Paytrail\PaymentService\Api\Data\SubscriptionInterface;
use Paytrail\PaymentService\Gateway\Config\Config;

/**
 * Validates that a vault payment token can be used to pay a subscription.
 */
class SubscriptionToken
{
    /**
     * @param CustomerData $customerDataValidator
     */
    public function __construct(
        private CustomerData $customerDataValidator
    ) {
    }

    /**
     * Validate token can be assigned to the subscription.
     *
     * @param PaymentTokenInterface $paymentToken
     * @param SubscriptionInterface $subscription
     *
     * @return void
     * @throws LocalizedException
     */
    public function validate(PaymentTokenInterface $paymentToken, SubscriptionInterface $subscription): void
    {
        if (!$paymentToken->getEntityId()) {
            throw new LocalizedException(__('The selected card does not exist.'));
        }

        try {
            $this->customerDataValidator->validateTokensCustomer(
                $paymentToken,
                (int)$subscription->getCustomerId()
            );
        } catch (LocalizedException $e) {
            throw new LocalizedException(__("The selected card doesn't belong to the subscription's customer."), $e);
        }

        if ($paymentToken->getPaymentMethodCode() !== Config::VAULT_CODE) {
            throw new LocalizedException(__('The selected card is not a Paytrail card.'));
        }

        if (!$this->isUsable($paymentToken)) {
            throw new LocalizedException(__('The selected card is not active.'));
        }

        if ($this->isExpired($paymentToken->getExpiresAt())) {
            throw new LocalizedException(__('The selected card has expired.'));
        }
    }

    /**
     * Check whether token is an active, visible Paytrail card token.
     *
     * @param PaymentTokenInterface $paymentToken
     *
     * @return bool
     */
    public function isUsable(PaymentTokenInterface $paymentToken): bool
    {
        return $paymentToken->getPaymentMethodCode() === Config::VAULT_CODE
            && $paymentToken->getIsActive()
            && $paymentToken->getIsVisible();
    }

    /**
     * Check whether token expiration date has passed.
     *
     * Card tokens store expires_at as the last second of the card's expiration month (UTC),
     * so the card is valid as long as expires_at is in the future. Tokens without an expiration
     * date (the column is nullable, e.g. legacy or migrated tokens) are treated as not expired.
     *
     * @param string|null $expiresAt
     *
     * @return bool
     */
    public function isExpired(?string $expiresAt): bool
    {
        if ($expiresAt === null || $expiresAt === '') {
            return false;
        }

        $utc = new \DateTimeZone('UTC');
        try {
            $expiresAtDate = new \DateTimeImmutable($expiresAt, $utc);
        } catch (\Exception $e) {
            return true;
        }

        return $expiresAtDate <= new \DateTimeImmutable('now', $utc);
    }
}
