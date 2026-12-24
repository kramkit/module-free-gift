<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Block\Storefront;

use KramKit\FreeGift\Model\Config;
use Magento\Framework\View\Element\Template;

class Offers extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isVisible(): bool
    {
        $storeId = (int) $this->_storeManager->getStore()->getId();
        return $this->config->enabled($storeId)
            && $this->config->placement($storeId, (string) $this->getData('placement'));
    }
}
