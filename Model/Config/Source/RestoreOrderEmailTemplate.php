<?php

namespace Paytrail\PaymentService\Model\Config\Source;

use Magento\Config\Model\Config\Source\Email\Template;
use Paytrail\PaymentService\Gateway\Config\Config;

class RestoreOrderEmailTemplate extends Template
{
    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        // Parent derives the default template id from the path; the legacy id has no slashes,
        // so passing it directly yields "restore_order_notification".
        $this->setPath(Config::DEFAULT_RESTORE_ORDER_EMAIL_TEMPLATE);

        return parent::toOptionArray();
    }
}
