<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Controller\Card;

use Exception;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use Magento\Vault\Model\ResourceModel\PaymentToken;
use Paytrail\PaymentService\Api\Data\SubscriptionInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Model\Validation\CustomerData;
use Paytrail\PaymentService\Model\Validation\PreventAdminActions;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use Psr\Log\LoggerInterface;

class Change implements \Magento\Framework\App\ActionInterface
{
    /**
     * @param Context $context
     * @param SubscriptionRepositoryInterface $subscriptionRepositoryInterface
     * @param LoggerInterface $logger
     * @param PaymentToken $paymentToken
     * @param Session $customerSession
     * @param PreventAdminActions $preventAdminActions
     * @param PaymentTokenRepositoryInterface $paymentTokenRepository
     * @param CustomerData $customerDataValidator
     * @param SubscriptionToken $subscriptionTokenValidator
     */
    public function __construct(
        private Context                         $context,
        private SubscriptionRepositoryInterface $subscriptionRepositoryInterface,
        private LoggerInterface                 $logger,
        private PaymentToken                    $paymentToken,
        private Session                         $customerSession,
        private PreventAdminActions             $preventAdminActions,
        private PaymentTokenRepositoryInterface $paymentTokenRepository,
        private CustomerData                    $customerDataValidator,
        private SubscriptionToken               $subscriptionTokenValidator
    ) {
    }

    /**
     * Change payment method for subscription.
     *
     * @return \Magento\Framework\App\ResponseInterface|Redirect|(Redirect&ResultInterface)|ResultInterface
     * @throws LocalizedException
     */
    public function execute()
    {
        $resultRedirect = $this->context->getResultFactory()->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setPath('paytrail/order/payments');

        if ($this->preventAdminActions->isAdminAsCustomer()) {
            $this->context->getMessageManager()->addErrorMessage(__('Admin user is not authorized for this operation'));

            return $resultRedirect;
        }

        $subscriptionId   = $this->context->getRequest()->getParam('subscription_id');
        $selectedTokenRaw = $this->context->getRequest()->getParam('selected_token');

        $selectedToken = $this->paymentToken->getByPublicHash(
            $selectedTokenRaw,
            (int)$this->customerSession->getCustomerId()
        );

        if (!$selectedToken) {
            $this->context->getMessageManager()->addErrorMessage(__('Unable to change card'));
            return $resultRedirect;
        }

        // Missing and foreign subscriptions get the same generic message (no information disclosure).
        try {
            $subscription = $this->subscriptionRepositoryInterface->get((int)$subscriptionId);
            $this->customerDataValidator->validateSubscriptionsCustomer(
                $subscription,
                (int)$this->customerSession->getCustomerId()
            );
        } catch (LocalizedException $e) {
            $this->logger->warning($e->getMessage());
            $this->context->getMessageManager()->addErrorMessage(__('Unable to change card'));

            return $resultRedirect;
        }

        $paymentToken = $this->paymentTokenRepository->getById(
            (int)$selectedToken[SubscriptionInterface::FIELD_ENTITY_ID]
        );

        // Card validation messages are meant for the customer (expired, inactive...).
        try {
            $this->subscriptionTokenValidator->validate($paymentToken, $subscription);
        } catch (LocalizedException $e) {
            $this->context->getMessageManager()->addErrorMessage(__('Unable to change card: %1', $e->getMessage()));

            return $resultRedirect;
        }

        // Save errors may contain internal details (e.g. SQL) - log them, show a generic message.
        try {
            $subscription->setSelectedToken((int)$paymentToken->getEntityId());
            $this->subscriptionRepositoryInterface->save($subscription);

            $this->context->getMessageManager()->addSuccessMessage(__('Card for subscription changed successfully'));
        } catch (Exception $e) {
            $this->logger->error($e->getMessage());
            $this->context->getMessageManager()->addErrorMessage(__('Unable to change card'));
        }

        return $resultRedirect;
    }
}
