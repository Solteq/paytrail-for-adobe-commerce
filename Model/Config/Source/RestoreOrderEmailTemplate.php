<?php

namespace Paytrail\PaymentService\Model\Config\Source;

use Magento\Config\Model\Config\Source\Email\Template;
use Magento\Email\Model\ResourceModel\Template\CollectionFactory;
use Magento\Email\Model\Template\Config as EmailConfig;
use Magento\Framework\Registry;
use Paytrail\PaymentService\Gateway\Config\Config;

class RestoreOrderEmailTemplate extends Template
{
    /**
     * @param Registry $coreRegistry
     * @param CollectionFactory $templatesFactory
     * @param EmailConfig $emailConfig
     * @param array $data
     */
    public function __construct(
        Registry $coreRegistry,
        CollectionFactory $templatesFactory,
        private EmailConfig $emailConfig,
        array $data = []
    ) {
        parent::__construct($coreRegistry, $templatesFactory, $emailConfig, $data);
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        // Path is set automatically by the config field; ignore it so the parent does not
        // look up a template id derived from it.
        $this->unsetData('path');
        $options = parent::toOptionArray();

        array_unshift($options, [
            'value' => Config::DEFAULT_RESTORE_ORDER_EMAIL_TEMPLATE,
            'label' => __(
                '%1 (Default)',
                $this->emailConfig->getTemplateLabel(Config::DEFAULT_RESTORE_ORDER_EMAIL_TEMPLATE)
            ),
        ]);

        return $options;
    }
}
