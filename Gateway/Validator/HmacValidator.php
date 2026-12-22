<?php

namespace Paytrail\PaymentService\Gateway\Validator;

use Paytrail\PaymentService\Logger\PaytrailLogger;
use Paytrail\PaymentService\Model\Adapter\Adapter;

class HmacValidator
{
    /**
     * HmacValidator constructor.
     *
     * @param PaytrailLogger $log
     * @param Adapter $paytrailAdapter
     */
    public function __construct(
        private PaytrailLogger $log,
        private Adapter $paytrailAdapter
    ) {
    }

    /**
     * Validate HMAC signature.
     *
     * @param array $params
     * @param string $signature
     * @return bool
     */
    public function validateHmac(array $params, string $signature): bool
    {
        $transactionId = (string)($params['checkout-transaction-id'] ?? '');

        try {
            $this->log->debugLog(
                'request',
                \sprintf(
                    'Validating Hmac for transaction: %s',
                    $transactionId
                )
            );
            $paytrailClient = $this->paytrailAdapter->initPaytrailMerchantClient();

            $paytrailClient->validateHmac($params, '', $signature);
        } catch (\Exception $e) {
            $this->log->error(sprintf(
                'Paytrail PaymentService error: Hmac validation failed for transaction %s',
                $transactionId
            ));

            return false;
        }
        $this->log->debugLog(
            'response',
            sprintf(
                'Hmac validation successful for transaction: %s',
                $transactionId
            )
        );

        return true;
    }
}
