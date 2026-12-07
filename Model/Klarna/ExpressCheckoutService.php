<?php

namespace Paytrail\PaymentService\Model\Klarna;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Group as CustomerGroup;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Gateway\Command\CommandManagerPoolInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Paytrail\PaymentService\Gateway\Config\Config;
use Paytrail\PaymentService\Logger\PaytrailLogger;
use Paytrail\PaymentService\Model\PaymentMethod\OrderPaymentMethodData;
use Paytrail\PaymentService\Model\Receipt\ProcessService;
use Paytrail\PaymentService\Model\Validation\PreventAdminActions;
use Paytrail\SDK\Response\KlarnaPaymentResponse;

/**
 * Orchestrates the Klarna Express Checkout flow: dynamic shipping estimation on the quote, and
 * finalizing the purchase by placing the Magento order and charging it through Paytrail's
 * /payments/klarna/charge endpoint.
 */
class ExpressCheckoutService
{
    private const KLARNA_SUB_METHOD = 'klarna';

    /**
     * ExpressCheckoutService constructor.
     *
     * @param CheckoutSession $checkoutSession
     * @param CartRepositoryInterface $quoteRepository
     * @param CartManagementInterface $cartManagement
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderManagementInterface $orderManagement
     * @param CommandManagerPoolInterface $commandManagerPool
     * @param ProcessService $processService
     * @param OrderPaymentMethodData $orderPaymentMethodData
     * @param QuoteAddressUpdater $addressUpdater
     * @param ShippingOptionsBuilder $shippingOptionsBuilder
     * @param LineItemsBuilder $lineItemsBuilder
     * @param Config $gatewayConfig
     * @param PaytrailLogger $log
     * @param PreventAdminActions $preventAdminActions
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly CartManagementInterface $cartManagement,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderManagementInterface $orderManagement,
        private readonly CommandManagerPoolInterface $commandManagerPool,
        private readonly ProcessService $processService,
        private readonly OrderPaymentMethodData $orderPaymentMethodData,
        private readonly QuoteAddressUpdater $addressUpdater,
        private readonly ShippingOptionsBuilder $shippingOptionsBuilder,
        private readonly LineItemsBuilder $lineItemsBuilder,
        private readonly Config $gatewayConfig,
        private readonly PaytrailLogger $log,
        private readonly PreventAdminActions $preventAdminActions
    ) {
    }

    /**
     * Handle Klarna's "shippingaddresschange" event: collect shipping rates for the given (partial)
     * address and return the available shipping options with a preselected default.
     *
     * @param array $klarnaAddress
     * @return array
     * @throws LocalizedException
     */
    public function estimateShipping(array $klarnaAddress): array
    {
        $this->assertNotAdminAsCustomer();

        $quote = $this->getQuote();
        $shippingAddress = $quote->getShippingAddress();

        $this->addressUpdater->applyPartial($shippingAddress, $klarnaAddress);
        $shippingAddress->setCollectShippingRates(true);
        $shippingAddress->collectShippingRates();

        $shippingOptions = $this->shippingOptionsBuilder->build($shippingAddress);
        $selectedReference = $this->shippingOptionsBuilder->getCheapestOptionReference($shippingOptions);

        if ($selectedReference) {
            $shippingAddress->setShippingMethod($selectedReference);
        }

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $this->quoteRepository->save($quote);

        return [
            'amount' => $this->lineItemsBuilder->getAmount($quote),
            'lineItems' => $this->lineItemsBuilder->build($quote),
            'shippingOptions' => $shippingOptions,
            'selectedShippingOptionReference' => $selectedReference,
        ];
    }

    /**
     * Handle Klarna's "shippingoptionselect" event: apply the newly selected shipping option to the
     * quote and return the updated amount and line items.
     *
     * @param string $shippingOptionReference
     * @return array
     * @throws LocalizedException
     */
    public function selectShippingOption(string $shippingOptionReference): array
    {
        $this->assertNotAdminAsCustomer();

        $quote = $this->getQuote();
        $shippingAddress = $quote->getShippingAddress();

        $shippingAddress->setCollectShippingRates(true);
        $shippingAddress->collectShippingRates();
        $rate = $shippingAddress->getShippingRateByCode($shippingOptionReference);
        if (!$rate || $rate->getErrorMessage()) {
            throw new LocalizedException(__('The selected shipping option is no longer available.'));
        }
        $shippingAddress->setShippingMethod($shippingOptionReference);

        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $this->quoteRepository->save($quote);

        return [
            'amount' => $this->lineItemsBuilder->getAmount($quote),
            'lineItems' => $this->lineItemsBuilder->build($quote),
        ];
    }

    /**
     * Handle Klarna's "complete" event: apply the full shipping address, place the Magento order and
     * charge it through Paytrail's Klarna conversion feature using the provided network session token.
     *
     * @param array $payload Expected keys: shippingAddress (array), networkSessionToken (string),
     *                        approvedAmount (int, minor units shown in Klarna),
     *                        shippingOptionReference (string, optional).
     * @return array
     */
    public function completePurchase(array $payload): array
    {
        if ($this->preventAdminActions->isAdminAsCustomer()) {
            // Mirror PaymentInformationManagementPlugin: "Login as Customer" sessions must not place
            // Paytrail orders. Reject before the quote is touched so there is nothing to roll back.
            return [
                'success' => false,
                'message' => __('Admin user is not authorized for this operation')->render(),
            ];
        }

        $order = null;

        try {
            $quote = $this->getQuote();

            $shippingAddress = $quote->getShippingAddress();
            $klarnaAddress = $payload['shippingAddress'] ?? [];
            $this->addressUpdater->applyFull($shippingAddress, $klarnaAddress);

            if (!$quote->isVirtual()) {
                // Always re-collect rates for the final (full) address: it can differ from the last estimate.
                $shippingAddress->setCollectShippingRates(true);
                $shippingAddress->collectShippingRates();

                $shippingMethod = ($payload['shippingOptionReference'] ?? '') ?: $shippingAddress->getShippingMethod();
                $rate = $shippingMethod ? $shippingAddress->getShippingRateByCode($shippingMethod) : false;
                if (!$rate || $rate->getErrorMessage()) {
                    throw new LocalizedException(__('The selected shipping option is no longer available.'));
                }
                $shippingAddress->setShippingMethod($shippingMethod);
            }

            $billingAddress = $quote->getBillingAddress();
            $this->addressUpdater->applyFull($billingAddress, $klarnaAddress);

            $email = $klarnaAddress['email'] ?? $quote->getCustomerEmail();
            if (!$quote->getCustomerId()) {
                $quote->setCheckoutMethod(CartManagementInterface::METHOD_GUEST);
                $quote->setCustomerId(null);
                $quote->setCustomerEmail($email);
                $quote->setCustomerIsGuest(true);
                $quote->setCustomerGroupId(CustomerGroup::NOT_LOGGED_IN_ID);
            }
            $billingAddress->setEmail($email);

            $quote->getPayment()->importData(['method' => Config::CODE]);
            $quote->setInventoryProcessed(false);
            $quote->setTotalsCollectedFlag(false);
            $quote->collectTotals();

            // The customer approved a specific amount in Klarna's UI. The final address can change tax or
            // shipping, and the cart can change in another tab: never charge an amount they did not see.
            $approvedAmount = (int) ($payload['approvedAmount'] ?? 0);
            $grandTotal = $this->lineItemsBuilder->getAmount($quote);
            if ($approvedAmount !== $grandTotal) {
                $this->log->error(\sprintf(
                    'Klarna Express Checkout: approved amount %d does not match quote %s grand total %d',
                    $approvedAmount,
                    $quote->getId(),
                    $grandTotal
                ));

                return [
                    'success' => false,
                    'message' => __('The order total has changed. Please review your cart and try again.')->render(),
                ];
            }

            $this->quoteRepository->save($quote);

            $orderId = $this->cartManagement->placeOrder($quote->getId());
            $order = $this->orderRepository->get($orderId);

            $this->orderPaymentMethodData->setSelectedPaymentMethodData($order, self::KLARNA_SUB_METHOD);

            return $this->chargeOrder($order, $payload['networkSessionToken'] ?? '');
        } catch (\Exception $e) {
            $this->log->error(\sprintf(
                'Klarna Express Checkout: failed to complete purchase: %s',
                $e->getMessage()
            ), $e->getTrace());

            $this->cancelOrder($order);

            return [
                'success' => false,
                'message' => __('Payment failed. Please try again or select another payment method.')->render(),
            ];
        }
    }

    /**
     * Execute the Paytrail Klarna charge gateway command for the placed order and handle its response.
     *
     * @param Order $order
     * @param string $networkSessionToken
     * @return array
     */
    private function chargeOrder(Order $order, string $networkSessionToken): array
    {
        $commandExecutor = $this->commandManagerPool->get('paytrail');
        $response = $commandExecutor->executeByCode(
            'klarna_express_charge',
            null,
            [
                'order' => $order,
                'payment_method' => self::KLARNA_SUB_METHOD,
                'network_session_token' => $networkSessionToken,
            ]
        );

        /** @var KlarnaPaymentResponse|null $klarnaResponse */
        $klarnaResponse = $response['data'] ?? null;

        // A transaction id means Paytrail has charged the customer. Trust it over the error flag: the client
        // can report an error for a failure that happened after the charge request had already succeeded.
        if ($klarnaResponse instanceof KlarnaPaymentResponse && $klarnaResponse->getTransactionId()) {
            if (!empty($response['error'])) {
                $this->log->error(\sprintf(
                    'Klarna Express Checkout: order %s was charged (Paytrail transaction %s) despite client error: %s',
                    $order->getIncrementId(),
                    $klarnaResponse->getTransactionId(),
                    $response['error']
                ));
            }
        } elseif (!$klarnaResponse instanceof KlarnaPaymentResponse && empty($response['declined'])) {
            // No definitive answer from Paytrail (timeout, connection reset, 5xx): the customer may have been
            // charged. Keep the order pending for the Paytrail callback instead of cancelling it.
            $this->handleUnconfirmedCharge($order, (string) ($response['error'] ?? ''));

            return [
                'success' => true,
                'redirectUrl' => 'checkout/onepage/success',
            ];
        } elseif (!empty($response['error']) || !$klarnaResponse instanceof KlarnaPaymentResponse) {
            $this->cancelOrder($order);

            return [
                'success' => false,
                'message' => __('Payment failed. Please try again or select another payment method.')->render(),
            ];
        }

        if ($klarnaResponse->getStepUpUrl()) {
            // Order stays in pending_payment, the existing receipt/callback controllers will finalize
            // it once the customer returns from Klarna's step-up (3DS-like) verification.
            return [
                'success' => true,
                'stepUpUrl' => $klarnaResponse->getStepUpUrl(),
            ];
        }

        if (!$klarnaResponse->getTransactionId()) {
            $this->cancelOrder($order);

            return [
                'success' => false,
                'message' => __('Payment failed. Please try again or select another payment method.')->render(),
            ];
        }

        // From here on the customer has been charged. A failure in local processing must not be treated
        // as a declined payment: the order must not be cancelled nor the cart reopened for another payment.
        try {
            $this->finalizeOrder($order, $klarnaResponse->getTransactionId());
        } catch (\Exception $e) {
            $this->handleFinalizationFailure($order, $klarnaResponse->getTransactionId(), $e);
        }

        return [
            'success' => true,
            'redirectUrl' => 'checkout/onepage/success',
        ];
    }

    /**
     * Finalize the order synchronously after a successful Klarna charge: record the transaction,
     * generate the invoice and set the order to processing.
     *
     * @param Order $order
     * @param string $transactionId
     * @return void
     */
    private function finalizeOrder(Order $order, string $transactionId): void
    {
        $details = [
            'orderNo' => $order->getIncrementId(),
            'method' => self::KLARNA_SUB_METHOD,
            'api_status' => Config::PAYTRAIL_API_PAYMENT_STATUS_OK,
        ];

        $this->processService->processPayment($order, $transactionId, $details);
        $this->processService->processInvoice($order);
        $this->processService->processOrder(Config::PAYTRAIL_API_PAYMENT_STATUS_OK, $order);

        $quote = $this->checkoutSession->getQuote();
        $quote->setIsActive(false);
        $this->quoteRepository->save($quote);
    }

    /**
     * Handle a failure that occurred after Paytrail successfully charged the order.
     *
     * The order is left in its current (pending payment) state with the transaction id recorded, so it can
     * be reconciled by Paytrail's server-to-server callback or by a merchant. The cart stays closed so the
     * customer cannot pay for the same items a second time.
     *
     * @param Order $order
     * @param string $transactionId
     * @param \Exception $exception
     * @return void
     */
    private function handleFinalizationFailure(Order $order, string $transactionId, \Exception $exception): void
    {
        $this->log->critical(\sprintf(
            'Klarna Express Checkout: order %s was charged (Paytrail transaction %s) but local processing failed: %s',
            $order->getIncrementId(),
            $transactionId,
            $exception->getMessage()
        ), $exception->getTrace());

        try {
            $order->addCommentToStatusHistory(__(
                'Klarna Express Checkout payment was charged successfully (Paytrail transaction %1), but processing '
                . 'the order failed: %2. Verify the payment and invoice the order manually if it is not '
                . 'updated by the Paytrail callback.',
                $transactionId,
                $exception->getMessage()
            ));
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            $this->log->critical(\sprintf(
                'Klarna Express Checkout: failed to record transaction %s on order %s: %s',
                $transactionId,
                $order->getIncrementId(),
                $e->getMessage()
            ));
        }

        try {
            $quote = $this->checkoutSession->getQuote();
            if ($quote->getIsActive()) {
                $quote->setIsActive(false);
                $this->quoteRepository->save($quote);
            }
        } catch (\Exception $e) {
            $this->log->error(\sprintf(
                'Klarna Express Checkout: failed to deactivate quote for order %s: %s',
                $order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * Handle a charge whose outcome is unknown because Paytrail did not return a definitive answer.
     *
     * The order stays in pending payment and the cart stays closed, so the customer cannot pay twice. The
     * Paytrail callback finalizes the order if the charge went through; otherwise Magento's pending payment
     * cleanup cancels it.
     *
     * @param Order $order
     * @param string $error
     * @return void
     */
    private function handleUnconfirmedCharge(Order $order, string $error): void
    {
        $this->log->critical(\sprintf(
            'Klarna Express Checkout: charge outcome for order %s is unknown, order left pending: %s',
            $order->getIncrementId(),
            $error
        ));

        try {
            $order->addCommentToStatusHistory(__(
                'Klarna Express Checkout charge was not confirmed by Paytrail (%1). The order is waiting for the '
                . 'Paytrail callback. Verify the payment in the Paytrail merchant panel before cancelling it.',
                $error
            ));
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            $this->log->critical(\sprintf(
                'Klarna Express Checkout: failed to add unconfirmed charge comment to order %s: %s',
                $order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }

    /**
     * Cancel the order and restore the quote, mirroring the existing redirect controller's error handling.
     *
     * @param Order|null $order
     * @return void
     */
    private function cancelOrder(?Order $order): void
    {
        if ($order && $order->getId()) {
            try {
                $this->orderManagement->cancel($order->getId());
                $order->addCommentToStatusHistory(
                    __('Order canceled. Failed to charge Klarna Express Checkout payment.')
                );
                $this->orderRepository->save($order);
            } catch (\Exception $e) {
                $this->log->error(\sprintf('Klarna Express Checkout: failed to cancel order: %s', $e->getMessage()));
            }
        }

        $this->checkoutSession->restoreQuote();
    }

    /**
     * Reject "Login as Customer" sessions, which are not allowed to use Paytrail payments.
     *
     * @return void
     * @throws LocalizedException
     */
    private function assertNotAdminAsCustomer(): void
    {
        if ($this->preventAdminActions->isAdminAsCustomer()) {
            throw new LocalizedException(__('Admin user is not authorized for this operation'));
        }
    }

    /**
     * Get the active quote from the checkout session.
     *
     * @return Quote
     */
    private function getQuote(): Quote
    {
        return $this->checkoutSession->getQuote();
    }
}
