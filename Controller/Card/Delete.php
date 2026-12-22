<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Controller\Card;

use Exception;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenManagementInterface;
use Paytrail\PaymentService\Api\CardManagementInterface;
use Paytrail\PaymentService\Model\Validation\PreventAdminActions;
use Psr\Log\LoggerInterface;

/**
 * Storefront card delete action.
 *
 * Replaces the core vault/cards/deleteaction on Paytrail pages so the same rules as the
 * REST API apply (e.g. a card used by an active subscription can't be deleted).
 */
class Delete implements HttpPostActionInterface
{
    /**
     * Messages thrown by CardManagement::delete() that are safe to show to the customer.
     * Any other error may contain internal details and is replaced by a generic message.
     */
    private const CUSTOMER_FACING_ERRORS = [
        'Card not found',
        'The card has active subscriptions',
    ];

    /**
     * @param Context $context
     * @param Session $customerSession
     * @param PaymentTokenManagementInterface $paymentTokenManagement
     * @param CardManagementInterface $cardManagement
     * @param PreventAdminActions $preventAdminActions
     * @param LoggerInterface $logger
     */
    public function __construct(
        private Context                         $context,
        private Session                         $customerSession,
        private PaymentTokenManagementInterface $paymentTokenManagement,
        private CardManagementInterface         $cardManagement,
        private PreventAdminActions             $preventAdminActions,
        private LoggerInterface                 $logger
    ) {
    }

    /**
     * Delete customer's stored card.
     *
     * @return Redirect
     */
    public function execute()
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->context->getResultFactory()->create(ResultFactory::TYPE_REDIRECT);
        $resultRedirect->setRefererOrBaseUrl();

        if (!$this->customerSession->isLoggedIn()) {
            return $resultRedirect->setPath('customer/account/login');
        }

        if ($this->preventAdminActions->isAdminAsCustomer()) {
            $this->context->getMessageManager()
                ->addErrorMessage(__('Admin user is not authorized for this operation'));

            return $resultRedirect;
        }

        $publicHash   = (string)$this->context->getRequest()->getParam(PaymentTokenInterface::PUBLIC_HASH);
        $paymentToken = $publicHash
            ? $this->paymentTokenManagement->getByPublicHash($publicHash, (int)$this->customerSession->getCustomerId())
            : null;

        if (!$paymentToken) {
            $this->context->getMessageManager()->addErrorMessage(__('Card not found'));

            return $resultRedirect;
        }

        try {
            $this->cardManagement->delete((string)$paymentToken->getEntityId());
            $this->context->getMessageManager()
                ->addSuccessMessage(__('Stored Payment Method was successfully removed'));
        } catch (LocalizedException $e) {
            if (in_array($e->getRawMessage(), self::CUSTOMER_FACING_ERRORS, true)) {
                $this->context->getMessageManager()->addErrorMessage($e->getMessage());
            } else {
                $this->logger->error($e->getMessage());
                $this->context->getMessageManager()
                    ->addErrorMessage(__('Deletion failure. Please try again.'));
            }
        } catch (Exception $e) {
            $this->logger->error($e->getMessage());
            $this->context->getMessageManager()
                ->addErrorMessage(__('Deletion failure. Please try again.'));
        }

        return $resultRedirect;
    }
}
