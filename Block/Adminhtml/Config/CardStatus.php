<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Block\Adminhtml\Config;

use KramKit\FreeGift\Model\Config\Denominations;
use KramKit\FreeGift\Model\GiftCard;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Exception\LocalizedException;

class CardStatus extends Field
{
    private const LIMIT = 12;

    public function __construct(
        Context $context,
        private readonly GiftCard $cards,
        private readonly ProductRepositoryInterface $products,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        $messages = $this->inspect((int)$this->getRequest()->getParam('store'), (string)$element->getValue());
        return parent::_getElementHtml($element) . '<div class="note">' .
            implode('<br>', array_map(fn ($message) => $this->escapeHtml((string)$message), $messages)) . '</div>';
    }

    public function inspect(int $storeId, string $value): array
    {
        if (!$this->cards->available()) {
            return [__('Native gift card rewards are unavailable. Enable both Adobe Commerce gift card modules to use them.')];
        }
        $messages = [__('Native gift card modules detected. Confirm code availability and issuance before launch.')];
        if (!$storeId) {
            $messages[] = __('Select a store view to check saved denominations against its catalog.');
            return $messages;
        }
        try {
            $map = Denominations::parse($value);
            $websiteId = (int)$this->_storeManager->getStore($storeId)->getWebsiteId();
        } catch (LocalizedException $error) {
            return [$error->getMessage()];
        }
        foreach (array_slice($map, 0, self::LIMIT, true) as $sku => $amount) {
            try {
                $product = $this->products->get((string)$sku, false, $storeId);
                if ($product->getSku() === (string)$sku && (int)$product->getStatus() === 1
                    && in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true)
                    && $this->cards->denomination($product, $websiteId, $amount) !== null) {
                    $messages[] = __('%1 matches the fixed amount %2.', $sku, $amount);
                    continue;
                }
            } catch (LocalizedException) {
                // Missing catalog entries are reported alongside invalid amounts.
            }
            $messages[] = __('Check %1 for this website, its fixed amounts and required options.', $sku);
        }
        if (count($map) > self::LIMIT) {
            $messages[] = __('The preview checks the first %1 entries.', self::LIMIT);
        }
        return $messages;
    }
}
