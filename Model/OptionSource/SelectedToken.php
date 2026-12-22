<?php
declare(strict_types=1);

namespace Paytrail\PaymentService\Model\OptionSource;

use Magento\Framework\App\Request\Http;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Vault\Model\PaymentTokenManagement;
use Paytrail\PaymentService\Api\Data\SubscriptionInterface;
use Paytrail\PaymentService\Api\SubscriptionRepositoryInterface;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Model\Validation\SubscriptionToken;
use Paytrail\PaymentService\Api\SubscriptionLinkRepositoryInterface;
use Paytrail\PaymentService\Model\ResourceModel\Subscription\CollectionFactory;
use Magento\Sales\Model\OrderRepository;

class SelectedToken implements \Magento\Framework\Data\OptionSourceInterface
{
    private const MASKED_CC_VALUE = 'maskedCC';

    /**
     * @var OrderRepository
     */
    private $orderRepository;

    /**
     * @var Http
     */
    private $request;

    /**
     * @var PaymentTokenManagement
     */
    private $paymentTokenManagement;

    /**
     * @var SerializerInterface
     */
    private $serializer;

    /**
     * @var SubscriptionLinkRepositoryInterface
     */
    private $subscriptionLinkRepoInterface;

    /**
     * @param OrderRepository $orderRepository
     * @param Http $request
     * @param PaymentTokenManagement $paymentTokenManagement
     * @param SerializerInterface $serializer
     * @param SubscriptionLinkRepositoryInterface $subscriptionLinkRepoInterface
     * @param SubscriptionRepositoryInterface $subscriptionRepository
     * @param SubscriptionToken $subscriptionTokenValidator
     */
    public function __construct(
        OrderRepository                     $orderRepository,
        Http                                $request,
        PaymentTokenManagement              $paymentTokenManagement,
        SerializerInterface                 $serializer,
        SubscriptionLinkRepositoryInterface $subscriptionLinkRepoInterface,
        private SubscriptionRepositoryInterface $subscriptionRepository,
        private SubscriptionToken           $subscriptionTokenValidator
    ) {
        $this->orderRepository               = $orderRepository;
        $this->request                       = $request;
        $this->paymentTokenManagement        = $paymentTokenManagement;
        $this->serializer                    = $serializer;
        $this->subscriptionLinkRepoInterface = $subscriptionLinkRepoInterface;
    }

    /**
     * Returns available vault cards for the customer.
     *
     * @return array
     * @throws \Magento\Framework\Exception\InputException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function toOptionArray()
    {
        $returnArray = [];
        $orderId     = $this->getOrderIdFromUrl();
        $customerId  = $this->getCustomerIdFromOrderId($orderId);

        // Only active, visible and not expired Paytrail cards can be selected.
        foreach ($this->paymentTokenManagement->getVisibleAvailableTokens($customerId) as $paymentToken) {
            if ($paymentToken->getPaymentMethodCode() !== Config::VAULT_CODE
                || $this->subscriptionTokenValidator->isExpired($paymentToken->getExpiresAt())
            ) {
                continue;
            }
            $returnArray[] = [
                'value' => $paymentToken->getId(),
                'label' => $this->getTokenLabel($paymentToken)
            ];
        }

        $currentOption = $this->getCurrentTokenOption(array_column($returnArray, 'value'));
        if ($currentOption) {
            array_unshift($returnArray, $currentOption);
        }

        return $returnArray;
    }

    /**
     * Keep the currently assigned card visible when it is no longer valid (e.g. expired)
     *
     * @param array $validTokenIds
     *
     * @return array|null
     */
    private function getCurrentTokenOption(array $validTokenIds): ?array
    {
        try {
            $subscription = $this->subscriptionRepository->get((int)$this->request->getParam('id'));
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            return null;
        }

        $currentTokenId = (int)$subscription->getData(SubscriptionInterface::FIELD_SELECTED_TOKEN);
        if (!$currentTokenId || in_array($currentTokenId, array_map('intval', $validTokenIds), true)) {
            return null;
        }

        foreach ($this->getVaultCardToken($subscription->getCustomerId()) as $paymentToken) {
            if ((int)$paymentToken->getId() === $currentTokenId) {
                return [
                    'value' => $paymentToken->getId(),
                    'label' => $this->getTokenLabel($paymentToken) . ' (' . __('expired or inactive') . ')'
                ];
            }
        }

        return null;
    }

    /**
     * Build option label for a token.
     *
     * @param \Magento\Vault\Api\Data\PaymentTokenInterface $paymentToken
     *
     * @return string
     */
    private function getTokenLabel($paymentToken): string
    {
        $details = $this->serializer->unserialize($paymentToken->getTokenDetails());
        $label   = '**** **** **** ' . ($details[self::MASKED_CC_VALUE] ?? '');
        if (!empty($details['expirationDate'])) {
            $label .= ' (' . __('expires') . ' ' . $details['expirationDate'] . ')';
        }

        return $label;
    }

    /**
     * Get order ID from subscription ID
     *
     * @return false|mixed
     */
    private function getOrderIdFromUrl()
    {
        $subscriptionId = (int)$this->request->getParams()['id'];
        $orderIds       = $this->subscriptionLinkRepoInterface->getOrderIdsBySubscriptionId($subscriptionId);

        return reset($orderIds);
    }

    /**
     * Get customer ID from order ID
     *
     * @param int $orderId
     * @return int|null
     * @throws \Magento\Framework\Exception\InputException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    private function getCustomerIdFromOrderId($orderId)
    {
        $order = $this->orderRepository->get($orderId);

        return $order->getCustomerId();
    }

    /**
     * Get vault card token from customer ID
     *
     * @param int|null $customerId
     * @return \Magento\Vault\Api\Data\PaymentTokenSearchResultsInterface[]
     */
    private function getVaultCardToken($customerId)
    {
        return $this->paymentTokenManagement->getListByCustomerId($customerId);
    }
}
