<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Bundle\Model\Product\Price;
use Magento\Bundle\Model\Product\Type;
use Magento\Bundle\Model\ResourceModel\Selection\CollectionFactory;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote\Item;

class BundleConfiguration
{
    public function __construct(
        private readonly Json $json,
        private readonly CollectionFactory $selections,
    ) {
    }

    public function defaults(Product $product): ?array
    {
        /** @var Type $type */
        $type = $product->getTypeInstance();
        $type->setStoreFilter($product->getStoreId(), $product);
        $groups = $type->getOptionsCollection($product);
        if (!$groups->getSize()) {
            return null;
        }

        foreach ($product->getProductOptionsCollection() as $option) {
            if ($option->getIsRequire()) {
                return null;
            }
        }

        $options = $selections = [];
        $website = (int)$product->getStore()->getWebsiteId();
        $children = $this->selections->create()->setStoreId($product->getStoreId())
            ->setOptionIdsFilter($groups->getAllIds())->setFlag('product_children', true)
            ->addAttributeToSelect(['name', 'status', 'required_options']);
        foreach ($children as $child) {
            if (!$child->getIsDefault()) {
                continue;
            }
            $qty = (float)$child->getSelectionQty();
            if (!in_array($child->getTypeId(), ['simple', 'virtual'], true)
                || (int)$child->getStatus() !== 1 || $child->getRequiredOptions() || !$child->isSalable()
                || !in_array($website, array_map('intval', $child->getWebsiteIds()), true)
                || !is_finite($qty) || $qty < 1 || $qty !== floor($qty)) {
                return null;
            }
            $selectionId = (int)$child->getSelectionId();
            $options[(int)$child->getOptionId()][] = $selectionId;
            $selections[$selectionId] = [
                'product_id' => (int)$child->getId(),
                'sku' => (string)$child->getData('sku'),
                'name' => (string)($child->getName() ?: $child->getData('sku')),
                'qty' => (int)$qty,
            ];
        }

        foreach ($groups as $group) {
            $count = count($options[(int)$group->getId()] ?? []);
            if ((!$count && $group->getRequired()) || ($count > 1 && !$group->isMultiSelection())) {
                return null;
            }
        }
        if (!$selections) {
            return null;
        }

        ksort($options);
        foreach ($options as &$selectionIds) {
            sort($selectionIds);
        }
        unset($selectionIds);
        ksort($selections);
        $dynamic = (int)$product->getPriceType() === Price::PRICE_TYPE_DYNAMIC;
        return [
            'options' => $options,
            'selections' => $selections,
            'dynamic' => $dynamic,
            'signature' => hash('sha256', $this->json->serialize([$dynamic, $options, $selections])),
        ];
    }

    public function regularPrice(Product $product, array $bundle): float
    {
        $configured = clone $product;
        $configured->setCustomOptions([]);
        $ids = array_keys($bundle['selections']);
        $configured->addCustomOption('bundle_selection_ids', $this->json->serialize($ids));
        foreach ($configured->getTypeInstance()->getSelectionsByIds($ids, $configured) as $selection) {
            $selection->setCustomerGroupId($product->getCustomerGroupId());
        }
        foreach ($bundle['selections'] as $id => $selection) {
            $configured->addCustomOption('selection_qty_' . $id, $selection['qty']);
        }
        return max(0.0, (float)$configured->getFinalPrice(1));
    }

    public function request(array $bundle, int $qty): DataObject
    {
        // Keep Magento's validation enabled. Let the caller discard just the new tree
        // if a child fails, since native cleanup compares options with other quote items.
        return new DataObject([
            'qty' => $qty,
            'bundle_option' => $bundle['options'],
            'add_to_cart_invalid_product' => true,
        ]);
    }

    public function matches(Item $item, array $bundle): bool
    {
        if ($item->getProductType() !== Type::TYPE_CODE || $item->isChildrenCalculated() !== $bundle['dynamic']) {
            return false;
        }
        if (!$this->hasIds($item, 'bundle_option_ids', array_keys($bundle['options']))
            || !$this->hasIds($item, 'bundle_selection_ids', array_keys($bundle['selections']))) {
            return false;
        }

        $expected = $bundle['selections'];
        foreach ($item->getChildren() as $child) {
            $id = (int)$child->getOptionByCode('selection_id')?->getValue();
            $selection = $expected[$id] ?? null;
            if (!$selection || $child->isDeleted() || $child->getParentItem() !== $item
                || (int)$child->getProductId() !== $selection['product_id']
                || (string)$child->getProduct()->getData('sku') !== $selection['sku']
                || (float)$child->getQty() !== (float)$selection['qty']
                || (float)$item->getOptionByCode('selection_qty_' . $id)?->getValue() !== (float)$selection['qty']
                || $child->getData('kramkit_gift_id') || $child->getOptionByCode('kramkit_gift')) {
                return false;
            }
            unset($expected[$id]);
        }
        return !$expected;
    }

    public function hasPricing(Item $item, array $bundle, float $quotePrice, bool $fullDiscount = false): bool
    {
        if (!$item->getNoDiscount() || !FullDiscount::hasPrice($item, $quotePrice, $fullDiscount)
            || ($bundle['dynamic'] && $quotePrice > 0.0)) {
            return false;
        }
        foreach ($item->getChildren() as $child) {
            if (!$child->getNoDiscount() || ($bundle['dynamic'] && !$fullDiscount
                ? (!$child->hasCustomPrice() || (float)$child->getCustomPrice() !== 0.0
                    || (float)$child->getOriginalCustomPrice() !== 0.0)
                : $child->hasCustomPrice())) {
                return false;
            }
        }
        return true;
    }

    private function hasIds(Item $item, string $code, array $expected): bool
    {
        $option = $item->getOptionByCode($code);
        if (!$option) {
            return false;
        }
        try {
            $ids = $this->json->unserialize($option->getValue());
        } catch (\InvalidArgumentException) {
            return false;
        }
        if (!is_array($ids)) {
            return false;
        }
        foreach ($ids as &$id) {
            if (!is_int($id) && (!is_string($id) || !ctype_digit($id))) {
                return false;
            }
            $id = (int)$id;
        }
        unset($id);
        sort($ids);
        sort($expected);
        return $ids === $expected;
    }
}
