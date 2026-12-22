<?php

namespace Paytrail\PaymentService\Controller\Adminhtml\Recurring;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use Paytrail\PaymentService\Api\Data\SubscriptionInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;

class Save implements HttpPostActionInterface
{
    /**
     * Save constructor.
     *
     * @param Context $context
     * @param SubscriptionRepositoryInterface $paymentRepo
     * @param PaymentTokenRepositoryInterface $paymentTokenRepository
     * @param SubscriptionToken $subscriptionTokenValidator
     */
    public function __construct(
        private Context                         $context,
        private SubscriptionRepositoryInterface $paymentRepo,
        private PaymentTokenRepositoryInterface $paymentTokenRepository,
        private SubscriptionToken               $subscriptionTokenValidator
    ) {
    }

    /**
     * Execute the save action for a recurring payment subscription.
     *
     * Only fields editable in the admin form (retry_count, selected_token) are saved.
     *
     * @return ResponseInterface|Redirect|ResultInterface
     */
    public function execute()
    {
        $request        = $this->context->getRequest();
        $resultRedirect = $this->context->getResultFactory()->create(ResultFactory::TYPE_REDIRECT);
        $id             = (int)$request->getParam(SubscriptionInterface::FIELD_ENTITY_ID);

        if (!$id) {
            $this->context->getMessageManager()->addErrorMessage(__('Recurring payment not found.'));

            return $resultRedirect->setPath('recurring_payments/recurring');
        }

        try {
            $subscription = $this->paymentRepo->get($id);

            $retryCount = $request->getParam(SubscriptionInterface::FIELD_RETRY_COUNT);
            if ($retryCount !== null && $retryCount !== '') {
                if (!is_numeric($retryCount) || (int)$retryCount < 0) {
                    throw new LocalizedException(__('Failure retries left must be a non-negative number.'));
                }
                $subscription->setRetryCount((int)$retryCount);
            }

            $selectedTokenId = (int)$request->getParam(SubscriptionInterface::FIELD_SELECTED_TOKEN);
            $currentTokenId  = (int)$subscription->getData(SubscriptionInterface::FIELD_SELECTED_TOKEN);
            if ($selectedTokenId && $selectedTokenId !== $currentTokenId) {
                $paymentToken = $this->paymentTokenRepository->getById($selectedTokenId);
                $this->subscriptionTokenValidator->validate($paymentToken, $subscription);
                $subscription->setSelectedToken($selectedTokenId);
            }

            $this->paymentRepo->save($subscription);
            $this->context->getMessageManager()->addSuccessMessage(__('Recurring payment has been saved.'));
            $resultRedirect->setPath('recurring_payments/recurring');
        } catch (LocalizedException $e) {
            $this->context->getMessageManager()->addErrorMessage($e->getMessage());
            $resultRedirect->setPath('recurring_payments/recurring/view', ['id' => $id]);
        }

        return $resultRedirect;
    }
}
