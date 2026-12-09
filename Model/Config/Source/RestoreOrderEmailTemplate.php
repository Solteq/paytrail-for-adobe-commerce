<?php

namespace Paytrail\PaymentService\Model\Config\Source;

use Magento\Config\Model\Config\Source\Email\Template;

class RestoreOrderEmailTemplate extends Template
{
    private const CONFIG_PATH = 'payment/paytrail/restore_order_email_template';

    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        $this->setPath(self::CONFIG_PATH);

        return parent::toOptionArray();
    }
}
