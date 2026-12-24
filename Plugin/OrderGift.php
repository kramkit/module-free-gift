<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Model\FullDiscount;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote\Item\ToOrderItem;

class OrderGift
{
    public function __construct(private readonly Json $json)
    {
    }

    public function afterConvert(ToOrderItem $subject, $orderItem, $item)
    {
        // Magento skips discount fields for no_discount items. Transfer only our verified gift rows.
        if (FullDiscount::marked($item)) {
            $orderItem->setDiscountPercent($item->getDiscountPercent())
                ->setDiscountAmount($item->getDiscountAmount())
                ->setBaseDiscountAmount($item->getBaseDiscountAmount());
        }
        if ($item->getData('kramkit_gift_id')) {
            $orderItem->setData('kramkit_gift_id', $item->getData('kramkit_gift_id'))
                ->setData('kramkit_gift_base_price', $item->getData('kramkit_gift_base_price'));
            $label = $item->getOptionByCode('additional_options');
            if ($label) {
                $options = (array)$orderItem->getProductOptions();
                $options['additional_options'] = $this->json->unserialize($label->getValue());
                $orderItem->setProductOptions($options);
            }
        }
        return $orderItem;
    }
}
