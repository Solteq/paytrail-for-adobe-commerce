<?php

namespace Paytrail\PaymentService\Gateway\Http\Client;

use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Sales\Model\Order;
use Paytrail\PaymentService\Logger\PaytrailLogger;
use Paytrail\PaymentService\Model\Adapter\Adapter;
use Paytrail\SDK\Exception\ClientException;
use Paytrail\SDK\Exception\RequestException;
use Paytrail\SDK\Exception\ValidationException;
use Paytrail\SDK\Request\KlarnaPaymentRequest;

class TransactionKlarnaCharge implements ClientInterface
{
    /**
     * TransactionKlarnaCharge constructor.
     *
     * @param Adapter $paytrailAdapter
     * @param PaytrailLogger $log
     */
    public function __construct(
        private readonly Adapter $paytrailAdapter,
        private readonly PaytrailLogger $log
    ) {
    }

    /**
     * @inheritdoc
     *
     * @param TransferInterface $transferObject
     * @return array
     */
    public function placeRequest(TransferInterface $transferObject)
    {
        $request = $transferObject->getBody();

        return $this->charge(
            $request['request_data'],
            $request['order']
        );
    }

    /**
     * Charge function. Sends the Klarna Express Checkout network session token
     * to Paytrail's /payments/klarna/charge endpoint.
     *
     * @param KlarnaPaymentRequest $klarnaPayment
     * @param Order $order
     * @return array
     */
    public function charge($klarnaPayment, $order): array
    {
        $response["data"] = null;
        $response["error"] = null;
        // True only when Paytrail definitively did not charge the customer (validation failed before the
        // request was sent, or Paytrail answered with a 4xx). Timeouts, connection resets, 5xx responses
        // and unverifiable responses leave the charge outcome unknown: the order must not be cancelled.
        $response["declined"] = false;

        try {
            $paytrailClient = $this->paytrailAdapter->initPaytrailMerchantClient();

            $this->log->debugLog(
                'request',
                \sprintf(
                    'Creating %s request to Paytrail API %s',
                    'klarna/charge',
                    'With order id: ' . $order->getId()
                )
            );

            $response["data"] = $paytrailClient->createKlarnaPaymentCharge($klarnaPayment);
        } catch (ValidationException $e) {
            // Thrown by the SDK before the request is sent, so nothing has been charged.
            $this->log->error(\sprintf('Paytrail Klarna charge request is invalid: %s', $e->getMessage()));
            $response["error"] = $e->getMessage();
            $response["declined"] = true;

            return $response;
        } catch (ClientException $e) {
            // Paytrail answered with a 4xx (403 step-up is handled by the SDK): the charge was rejected.
            $this->log->error(\sprintf(
                'Paytrail rejected Klarna charge: %s Response code: %s Response body: %s',
                $e->getMessage(),
                $e->getResponseCode(),
                $e->getResponseBody()
            ));
            $response["error"] = $e->getMessage();
            $response["declined"] = $e->getResponseCode() !== null;

            return $response;
        } catch (RequestException $e) {
            // Connection error, timeout or 5xx: the charge may have gone through.
            $this->log->error(\sprintf(
                'Connection error to Paytrail Payment Service API: %s Error Code: %s',
                $e->getMessage(),
                $e->getCode()
            ));

            $response["error"] = $e->getMessage();

            return $response;
        } catch (\Exception $e) {
            $this->log->error(
                \sprintf(
                    'A problem occurred during Paytrail Klarna charge request: %s',
                    $e->getMessage()
                ),
                $e->getTrace()
            );
            $response["error"] = $e->getMessage();

            return $response;
        }

        // The charge request has succeeded at this point. Logging must never turn it into an error response,
        // otherwise a charged order would be treated as a failed payment and cancelled.
        try {
            $this->log->debugLog(
                'response',
                sprintf(
                    'Response for order id: %s, transactionId: %s, stepUpUrl: %s, error: %s',
                    $order->getId(),
                    $response["data"]->getTransactionId(),
                    $response["data"]->getStepUpUrl(),
                    $response["data"]->getError()
                )
            );
        } catch (\Exception $e) {
            // Intentionally ignored: see above.
        }

        return $response;
    }
}
