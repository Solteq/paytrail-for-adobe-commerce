<?php

namespace Paytrail\PaymentService\Model\Receipt;

use Magento\Backend\Model\UrlInterface;
use Magento\Email\Model\ResourceModel\Template as TemplateResource;
use Magento\Email\Model\Template\Config as EmailConfig;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Paytrail\PaymentService\Exceptions\CheckoutException;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Logger\PaytrailLogger;

class CancelOrderService
{
    /**
     * @param Config $gatewayConfig
     * @param UrlInterface $backendUrl
     * @param ScopeConfigInterface $scopeConfig
     * @param TransportBuilder $transportBuilder
     * @param OrderManagementInterface $orderManagementInterface
     * @param PaytrailLogger $logger
     * @param TemplateFactory $templateFactory
     * @param TemplateResource $templateResource
     * @param EmailConfig $emailConfig
     */
    public function __construct(
        private Config $gatewayConfig,
        private UrlInterface $backendUrl,
        private ScopeConfigInterface $scopeConfig,
        private TransportBuilder $transportBuilder,
        private OrderManagementInterface $orderManagementInterface,
        private PaytrailLogger $logger,
        private TemplateFactory $templateFactory,
        private TemplateResource $templateResource,
        private EmailConfig $emailConfig
    ) {
    }

    /**
     * NotifyCanceledOrder
     *
     * @param Order $currentOrder
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     * @throws \Magento\Framework\Exception\MailException
     */
    public function notifyCanceledOrder($currentOrder)
    {
        try {
            $storeId = (int)$currentOrder->getStoreId();
            $notificationEmail = $this->gatewayConfig->getNotificationEmail($storeId);
            if (!filter_var($notificationEmail, FILTER_VALIDATE_EMAIL)) {
                return;
            }

            $transport = $this->transportBuilder
                ->setTemplateIdentifier($this->resolveRestoreOrderTemplateId($storeId))
                ->setTemplateOptions([
                    'area' => \Magento\Framework\App\Area::AREA_FRONTEND,
                    'store' => $storeId
                ])
                ->setTemplateVars([
                    'order' => [
                        'increment' => $currentOrder->getIncrementId(),
                        'url' => $this->backendUrl->getUrl(
                            'sales/order/view',
                            ['order_id' => $currentOrder->getId(), '_nosecret' => true]
                        )
                    ]
                ])
                ->setFrom([
                    'name' => $this->scopeConfig->getValue(
                        'general/store_information/name',
                        ScopeInterface::SCOPE_STORE,
                        $storeId
                    ) . ' - Magento',
                    'email' => $this->scopeConfig->getValue(
                        'trans_email/ident_general/email',
                        ScopeInterface::SCOPE_STORE,
                        $storeId
                    ),
                ])->addTo([
                    $notificationEmail
                ])->getTransport();
            $transport->sendMessage();
        } catch (\Exception $e) {
            $this->logger->logData(\Monolog\Logger::ERROR, $e->getMessage());
        }
    }

    /**
     * Resolve restore order template id, falling back to the module default when a custom template is missing.
     *
     * @param int $storeId
     * @return string
     */
    private function resolveRestoreOrderTemplateId(int $storeId): string
    {
        $templateId = $this->gatewayConfig->getRestoreOrderEmailTemplate($storeId);
        if ($this->templateExists($templateId)) {
            return $templateId;
        }

        $this->logger->logData(
            \Monolog\Logger::WARNING,
            sprintf(
                'Restore order email template with id "%s" not found for store %d, using default template.',
                $templateId,
                $storeId
            )
        );

        return Config::DEFAULT_RESTORE_ORDER_EMAIL_TEMPLATE;
    }

    /**
     * Check whether a template id points to an existing DB template or a registered file template.
     *
     * @param string $templateId
     * @return bool
     */
    private function templateExists(string $templateId): bool
    {
        if (is_numeric($templateId)) {
            $template = $this->templateFactory->create();
            $this->templateResource->load($template, (int)$templateId);

            return (bool)$template->getId();
        }

        try {
            $parts = $this->emailConfig->parseTemplateIdParts($templateId);
            $this->emailConfig->getTemplateLabel($parts['templateId']);

            return true;
        } catch (\UnexpectedValueException $e) {
            return false;
        }
    }

    /**
     * CancelOrderById function
     *
     * @param string $orderId
     * @return void
     * @throws CheckoutException
     */
    public function cancelOrderById($orderId): void
    {
        if ($this->gatewayConfig->getCancelOrderOnFailedPayment()) {
            try {
                $this->orderManagementInterface->cancel($orderId);
            } catch (\Exception $e) {
                $this->logger->critical(sprintf(
                    'Paytrail exception during order cancel: %s,\n error trace: %s',
                    $e->getMessage(),
                    $e->getTraceAsString()
                ));

                // Mask and throw end-user friendly exception
                throw new CheckoutException(__(
                    'Error while cancelling order. 
                    Please contact customer support with order id: %id to release discount coupons.',
                    [ 'id'=> $orderId ]
                ));
            }
        }
    }
}
