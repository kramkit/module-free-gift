<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Bundle\Model\Product\Type as BundleType;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventoryConfigurationApi\Api\GetStockItemConfigurationInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Store\Model\StoreManagerInterface;

class GiftCatalog
{
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores,
        private readonly StockResolverInterface $stocks,
        private readonly GetStockItemConfigurationInterface $configuration,
        private readonly GetProductSalableQtyInterface $quantities,
        private readonly BundleConfiguration $bundles,
        private readonly GiftCard $cards,
        private readonly Config $config,
        private readonly \Magento\Catalog\Api\ProductRepositoryInterface $products,
        private readonly \Magento\Customer\Api\CustomerRepositoryInterface $customers
    ) {
    }

    public static function supports(Product $product): bool
    {
        return in_array($product->getTypeId(), ['configurable', 'grouped', BundleType::TYPE_CODE], true)
            || (in_array($product->getTypeId(), ['simple', 'virtual', 'downloadable', GiftCard::TYPE], true)
                && !$product->getRequiredOptions() && !$product->getLinksPurchasedSeparately());
    }

    /**
     * Resolve selectable variants and configured bundles against stock after purchases.
     */
    public function resolve(array $campaigns, array $context, array $reserved): array
    {
        $skus = [];
        foreach ($campaigns as $campaign) {
            $candidates = in_array($campaign['trigger'], CampaignInput::DYNAMIC, true)
                ? array_column($context['lines'], 'sku') : $campaign['gift_skus'];
            foreach ($candidates as $sku) {
                $skus[$sku] = true;
            }
        }
        if (!$skus) {
            return [$campaigns, []];
        }
        $store = $this->stores->getStore($context['store_id']);
        $stockId = (int)$this->stocks->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode())->getStockId();
        $products = $this->load(array_keys($skus), $context['store_id']);
        $families = $parents = $children = [];
        foreach ($products as $sku => $product) {
            if (!in_array($product->getTypeId(), ['configurable', 'grouped'], true)) {
                continue;
            }
            $type = $product->getTypeInstance();
            $variants = $product->getTypeId() === 'configurable' ? $type->getUsedProducts($product)
                : $type->getAssociatedProducts($product);
            $families[$sku] = [];
            foreach ($variants as $child) {
                $childSku = (string)$child->getSku();
                if ($childSku !== '') {
                    $families[$sku][] = $childSku;
                    $children[$childSku] = true;
                    $parents[$childSku] = $product;
                }
            }
            unset($products[$sku]);
        }
        if ($children) {
            $products += $this->load(array_keys($children), $context['store_id']);
            foreach ($campaigns as &$record) {
                $expanded = [];
                foreach ($record['gift_skus'] as $sku) {
                    array_push($expanded, ...($families[$sku] ?? [$sku]));
                }
                $record['gift_skus'] = array_values(array_unique($expanded));
            }
            unset($record);
        }
        $inventory = [];
        foreach ($products as $key => $product) {
            $sku = (string)$key;
            $product->setCustomerGroupId($context['group_id']);
            if (!self::supports($product) || !$product->isSalable()) {
                continue;
            }
            if ($product->getTypeId() === BundleType::TYPE_CODE) {
                $entry = $this->bundleInventory($product, $stockId, $reserved);
                if ($entry !== null) {
                    $inventory[$sku] = $entry;
                }
                continue;
            }
            $card = null;
            if ($product->getTypeId() === GiftCard::TYPE) {
                if (empty($context['customer_id'])) {
                    continue;
                }
                try {
                    $customer = $this->customers->getById($context['customer_id']);
                    $context['email'] = (string)$customer->getEmail();
                    $context['customer_name'] = trim($customer->getFirstname() . ' ' . $customer->getLastname());
                    $product = $this->products->get($sku, false, $context['store_id']);
                    $card = $this->cards->plan($product, $context, $this->config->cardAmount((int)$context['store_id'], $sku));
                } catch (LocalizedException) {
                    continue;
                }
                if (!$card) {
                    continue;
                }
            } elseif ($product->isComposite()) {
                continue;
            }
            $available = $this->available($sku, $stockId, (float)($reserved[$sku] ?? 0), 1);
            $qty = (int)floor($available);
            if ($qty > 0) {
                $inventory[$sku] = [
                    'price' => $card['price'] ?? max(0.0, (float)$product->getFinalPrice(1)),
                    'card' => $card, 'qty' => $qty,
                    'product' => $product, 'parent' => $parents[$sku] ?? null,
                    'stock' => [$sku => 1], 'stock_qty' => [$sku => $available]
                ];
            }
        }
        return [$campaigns, $inventory];
    }

    private function bundleInventory(Product $product, int $stockId, array $reserved): ?array
    {
        $bundle = $this->bundles->defaults($product);
        if ($bundle === null) {
            return null;
        }
        $stock = [];
        foreach ($bundle['selections'] as $selection) {
            $sku = $selection['sku'];
            $stock[$sku] = ($stock[$sku] ?? 0) + $selection['qty'];
        }
        $capacity = 1000;
        $quantities = [];
        foreach ($stock as $sku => $required) {
            $available = $this->available((string)$sku, $stockId, (float)($reserved[$sku] ?? 0), $required);
            $capacity = min($capacity, (int)floor($available / $required));
            if ($capacity < 1) {
                return null;
            }
            $quantities[$sku] = $available;
        }

        return [
            'price' => $this->bundles->regularPrice($product, $bundle),
            'qty' => $capacity, 'product' => $product, 'parent' => null,
            'stock' => $stock, 'stock_qty' => $quantities, 'bundle' => $bundle,
        ];
    }

    private function available(string $sku, int $stockId, float $reserved, int $required): float
    {
        try {
            $settings = $this->configuration->execute($sku, $stockId);
            $increment = $settings->isEnableQtyIncrements() ? (float)$settings->getQtyIncrements() : 0.0;
            if ($settings->getMinSaleQty() > $required
                || ($increment > 0 && abs($required / $increment - round($required / $increment)) > 0.000001)) {
                return 0.0;
            }
            $available = $settings->getMaxSaleQty() ?: 1000;
            if ($settings->isManageStock()) {
                $available = min($available, $this->quantities->execute($sku, $stockId));
            }
            return max(0.0, $available - $reserved);
        } catch (LocalizedException) {
            // A missing stock assignment must never translate to an unlimited gift.
            return 0.0;
        }
    }

    private function load(array $skus, int $storeId): array
    {
        $collection = $this->collections->create()->setStoreId($storeId)->addStoreFilter($storeId)
            ->addAttributeToSelect('*')->addAttributeToFilter('status', 1)->addAttributeToFilter('sku', ['in' => $skus]);
        $result = [];
        foreach ($collection as $product) {
            $result[(string)$product->getSku()] = $product;
        }
        return $result;
    }
}
