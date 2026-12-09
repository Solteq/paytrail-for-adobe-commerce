<?php

namespace Paytrail\PaymentService\Model\Config\Source;

use Magento\Config\Model\Config\Source\Email\Template;
use Magento\Email\Model\ResourceModel\Template\CollectionFactory;
use Magento\Email\Model\Template\Config as EmailConfig;
use Magento\Framework\Registry;

class RestoreOrderEmailTemplate extends Template
{
    public const DEFAULT_TEMPLATE_ID = 'restore_order_notification';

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
     * Generate list of email templates with the module default template first.
     *
     * @return array
     */
    public function toOptionArray()
    {
        $this->unsetData('path');
        $options = parent::toOptionArray();
        array_unshift($options, [
            'value' => self::DEFAULT_TEMPLATE_ID,
            'label' => __('%1 (Default)', $this->emailConfig->getTemplateLabel(self::DEFAULT_TEMPLATE_ID)),
        ]);

        return $options;
    }
}
