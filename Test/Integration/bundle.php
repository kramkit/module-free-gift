<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\BundleConfiguration;
use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\Storefront;
use Magento\Bundle\Api\Data\LinkInterfaceFactory;
use Magento\Bundle\Api\Data\OptionInterfaceFactory;
use Magento\Bundle\Model\Product\Price;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ProductFactory;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\InventoryReservationsApi\Model\AppendReservationsInterface;
use Magento\InventoryReservationsApi\Model\ReservationBuilderInterface;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\OrderInterfaceFactory;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable'
    || getenv('KRAMKIT_OFFLINE_CHECKOUT') !== 'isolated') {
    exit("Use only on an isolated local store with offline payments, no outbound integrations and a disposable database.\n");
}
require getenv('KRAMKIT_MAGENTO_ROOT') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('frontend');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('frontend'));
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)(getenv('KRAMKIT_STORE') ?: 1);
$stores->setCurrentStore($storeId);
$store = $stores->getStore();
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$firstSku = getenv('KRAMKIT_PAID_SKU');
$secondSku = getenv('KRAMKIT_GIFT_SKU');
if (!$firstSku || !$secondSku || $firstSku === $secondSku || $db !== $resource->getConnection('sales')
    || $db !== $resource->getConnection('checkout')) {
    throw new RuntimeException('Use one local connection and two different simple product fixtures.');
}

$check = static function (bool $test, string $message): void {
    if (!$test) {
        throw new RuntimeException($message);
    }
};
$near = static fn ($value, float $expected): bool => abs((float)$value - $expected) < 0.01;
$collect = static fn (Quote $quote) => $quote->setTotalsCollectedFlag(false)->collectTotals();
$parents = static fn (Quote $quote): array => array_values(array_filter(
    $quote->getAllVisibleItems(), static fn ($item) => (int)$item->getData('kramkit_gift_id') > 0
));
$repo = $om->get(CampaignRepository::class);
$products = $om->get(ProductRepositoryInterface::class);
$configuration = $om->get(BundleConfiguration::class);
$carts = $om->get(CartRepositoryInterface::class);
$api = $om->get(Storefront::class);
$productFactory = $om->get(ProductFactory::class);
$linkFactory = $om->get(LinkInterfaceFactory::class);
$optionFactory = $om->get(OptionInterfaceFactory::class);
$stockId = (int)$om->get(StockResolverInterface::class)
    ->execute(SalesChannelInterface::TYPE_WEBSITE, $store->getWebsite()->getCode())->getStockId();
$salable = $om->get(GetProductSalableQtyInterface::class);
$factory = new class ($om) extends OrderInterfaceFactory {
    public function create(array $data = [])
    {
        return parent::create($data)->setCanSendNewEmailFlag(false);
    }
};
$manager = $om->create(QuoteManagement::class, ['orderFactory' => $factory]);
$address = ['firstname' => 'Jamie', 'lastname' => 'River', 'email' => 'sample@example.invalid',
    'street' => ['10 Example Road'], 'country_id' => 'US', 'region_id' => 43, 'region' => 'New York',
    'city' => 'New York', 'postcode' => '10001', 'telephone' => '2125550199'];
$check($salable->execute($firstSku, $stockId) >= 10 && $salable->execute($secondSku, $stockId) >= 5,
    'Both fixtures must have stock for the paid and reward bundle quantities.');

$discount = getenv('KRAMKIT_FULL_DISCOUNT') === '1';
foreach (['fixed', 'dynamic'] as $type) {
    $dynamic = $type === 'dynamic';
    $sku = 'reward-test-' . bin2hex(random_bytes(6));
    $db->beginTransaction();
    try {
        $product = $productFactory->create()->setStoreId(0);
        $product->setTypeId('bundle')->setAttributeSetId($product->getDefaultAttributeSetId())
            ->setSku($sku)->setName('Travel bundle')->setWebsiteIds([(int)$store->getWebsiteId()])
            ->setVisibility(4)->setStatus(1)->setTaxClassId(0)->setPriceView(0)
            ->setSkuType($dynamic ? 0 : 1)->setWeightType(0)
            ->setShipmentType($dynamic ? AbstractType::SHIPMENT_SEPARATELY : AbstractType::SHIPMENT_TOGETHER)
            ->setPriceType($dynamic ? Price::PRICE_TYPE_DYNAMIC : Price::PRICE_TYPE_FIXED)
            ->setPrice($dynamic ? null : 40.0)
            ->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1, 'qty' => 100]);
        $options = [];
        foreach ([[$firstSku, 2, 5.0], [$secondSku, 1, 7.0]] as $position => [$component, $qty, $surcharge]) {
            $link = $linkFactory->create()->setSku($component)->setQty($qty)->setIsDefault(true)
                ->setCanChangeQuantity(false)->setPosition(0)->setPriceType($dynamic ? null : 0)
                ->setPrice($dynamic ? null : $surcharge);
            $options[] = $optionFactory->create()->setSku($sku)->setTitle('Travel item ' . ($position + 1))
                ->setType('select')->setRequired(true)->setPosition($position)->setProductLinks([$link]);
        }
        $product->getExtensionAttributes()->setBundleProductOptions($options);
        $saved = $products->save($product);
        // The normal commit callback runs after the transaction. Index only this fixture now.
        $om->get(\Magento\CatalogInventory\Model\Indexer\Stock::class)->executeRow((int)$saved->getId());
        $product = $products->get($sku, false, $storeId, true);
        $bundle = $configuration->defaults($product);
        $check(is_array($bundle) && count($bundle['selections']) === 2, 'The fixture has two native default selections.');
        $retail = $configuration->regularPrice($product, $bundle);
        $check($dynamic ? $retail > 0 : $near($retail, 57.0), 'Default selection price is included in bundle retail.');

        $quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)
            ->setCustomerIsGuest(true)->setCustomerGroupId(0)->setCustomerEmail($address['email'])
            ->setCustomerFirstname($address['firstname'])->setCustomerLastname($address['lastname']);
        $paid = $quote->addProduct(clone $products->get($firstSku, false, $storeId), 1);
        $buyRequest = $configuration->request($bundle, 1)->unsetData('add_to_cart_invalid_product');
        $paidBundle = $quote->addProduct(clone $product, $buyRequest);
        $check($paid instanceof Quote\Item && $paidBundle instanceof Quote\Item, 'Add a paid component and an identical paid bundle.');
        $quote->getBillingAddress()->addData($address);
        $quote->getShippingAddress()->addData($address)->setCollectShippingRates(true)->setShippingMethod('flatrate_flatrate');
        $quote->getPayment()->setMethod('checkmo');
        $carts->save($collect($quote));
        $baseline = (float)$quote->getBaseSubtotal();
        $cartId = (int)$quote->getId();
        $check(count($quote->getAllItems()) === 4 && $baseline > $retail, 'Record the ordinary bundle and component subtotal.');
        $campaign = [
            'enabled' => 1, 'store_ids' => [$storeId], 'priority' => 0, 'stop' => 1,
            'name' => 'Bundle rewards', 'label' => 'Travel reward', 'gift_skus' => [$sku],
            'include_skus' => [$firstSku], 'units' => 2, 'cap' => 2, 'mode' => 'choose',
            'price_type' => 'fixed', 'value' => 5, 'free_shipping' => 1,
        ];
        $id = $repo->save($campaign);
        $getOffer = static fn () => array_column($api->offers($quote), null, 'id')[$id] ?? null;
        if ($dynamic) {
            $check($getOffer() === null, 'Dynamic bundles are excluded from promotional-price campaigns.');
            $repo->save(['price_type' => 'free', 'mode' => 'auto'] + $repo->get($id));
            $collect($quote);
        } else {
            $offer = $getOffer();
            $check($offer && !$parents($quote), 'A fixed-price reward awaits shopper consent.');
            $api->update($quote, $id, $offer['token'], 'save', [$sku => 2]);
        }
        $details = $getOffer()['options'][0]['details'] ?? '';
        $check(str_contains($details, '2 × ') && str_contains($details, '1 × '), 'Show the included items per bundle.');
        $promo = $dynamic ? 0.0 : 5.0;
        $carts->save($collect($quote));
        $quote = $carts->getActive($cartId);
        $collect($quote);
        [$gift] = $parents($quote);
        $check((float)$gift->getQty() === 2.0 && $configuration->matches($gift, $bundle)
            && $configuration->hasPricing($gift, $bundle, $promo), 'Persisted gift contains the expected native tree and prices.');
        $check(count($quote->getAllItems()) === 7 && $near($quote->getBaseSubtotal(), $baseline + 2 * $promo),
            'Paid bundle and reward coexist without split or duplicate charges.');
        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item !== $gift) {
                $check(!$item->hasCustomPrice() && !$item->getNoDiscount(), 'The paid lines retain native prices.');
            }
        }
        foreach ($gift->getChildren() as $child) {
            $check($near($child->getBaseRowTotal(), 0.0) && $near($child->getDiscountAmount(), 0.0),
                'Reward child rows do not contribute a charge or cart-rule discount.');
        }

        $reserve = static function (float $qty) use ($om, $stockId, $firstSku): void {
            $reservation = $om->get(ReservationBuilderInterface::class)->setStockId($stockId)
                ->setSku($firstSku)->setQuantity($qty)->setMetadata('{"event_type":"bundle_test"}')->build();
            $om->get(AppendReservationsInterface::class)->execute([$reservation]);
            // Simulate the following storefront request when MSI has a per-request cache.
            $cache = \Magento\InventoryReservationsApi\Model\GetReservationsQuantityBySkuListCacheInterface::class;
            if (interface_exists($cache)) {
                $om->get($cache)->clean([$firstSku], $stockId);
            }
        };
        $depletion = 4 - $salable->execute($firstSku, $stockId);
        $reserve($depletion);
        $collect($quote);
        $check(!$parents($quote) && count($quote->getAllItems()) === 4 && $near($quote->getBaseSubtotal(), $baseline),
            'Paid child demand consumes stock before bundle rewards. Degradation removes the complete gift tree.');
        $reserve(-$depletion);
        $collect($quote);
        if (!$dynamic) {
            $offer = array_column($api->offers($quote), null, 'id')[$id];
            $api->update($quote, $id, $offer['token'], 'save', [$sku => 2]);
        }
        $carts->save($collect($quote));
        [$gift] = $parents($quote);
        $quote->removeItem($gift->getId());
        $collect($quote);
        $offer = array_column($api->offers($quote), null, 'id')[$id];
        $check($offer['declined'] && !$parents($quote) && count($quote->getAllItems()) === 4,
            'Native removal opts out and deletes only the gift tree.');
        $selectionTable = $resource->getTableName('catalog_product_bundle_selection');
        $selectionKey = ['selection_id = ?' => array_key_first($bundle['selections'])];
        $db->update($selectionTable, ['is_default' => 0], $selectionKey);
        $check(!isset(array_column($api->offers($quote), null, 'id')[$id]),
            'A bundle with a required option lacking a default is unavailable.');
        $db->update($selectionTable, ['is_default' => 1], $selectionKey);
        $api->update($quote, $id, $offer['token'], $dynamic ? 'reset' : 'save', $dynamic ? [] : [$sku => 2]);
        $quote = $carts->getActive($cartId);
        $collect($quote);
        if ($discount) {
            $repo->save(['price_type' => 'free', 'free_representation' => 'discount', 'mode' => 'auto'] + $repo->get($id));
            $collect($quote);
            $carts->save($quote);
            $quote = $om->create(Quote::class)->setStore($store)->load($cartId);
            $collect($quote);
            $check($near($quote->getBaseSubtotal(), $baseline + 2 * $retail)
                && $near($quote->getShippingAddress()->getBaseDiscountAmount(), -2 * $retail),
                'Only the reward bundle is discounted, with its normal row prices.');
            $promo = $retail;
        }
        $order = $manager->submit($quote);
        $orderId = (int)$order->getId();
        $reward = array_values(array_filter($order->getAllItems(), static fn ($line) => (int)$line->getData('kramkit_gift_id') === $id));
        $check(count($reward) === 1 && count($order->getAllItems()) === 7
            && $near($order->getBaseSubtotal(), $baseline + 2 * $promo)
            && $near($reward[0]->getBaseRowTotal(), 2 * $promo) && $near($reward[0]->getQtyOrdered(), 2.0),
            'Native order totals charge the bundle once and attribute only the parent.');
        if ($discount) {
            $metric = $repo->metrics()[$id];
            $check($near($order->getBaseDiscountAmount(), -2 * $retail)
                && $near($reward[0]->getDiscountPercent(), 100.0)
                && $near($reward[0]->getBaseDiscountAmount(), $dynamic ? 0.0 : 2 * $retail)
                && $near($metric['revenue'], 0)
                && $near($metric['savings'], 2 * $retail), 'Bundle savings counted only once.');
            $invoice = $om->get(Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($order);
            $check($near($invoice->getBaseGrandTotal(), $order->getBaseGrandTotal())
                && $near($invoice->getBaseDiscountAmount(), -2 * $retail),
                'The invoice deducts the bundle value only once.');
        }
        $children = $reward[0]->getChildrenItems();
        $expectedQty = [(int)$products->get($firstSku)->getId() => 4.0, (int)$products->get($secondSku)->getId() => 2.0];
        foreach ($children as $child) {
            $childId = (int)$child->getProductId();
            $check(isset($expectedQty[$childId]) && $near($child->getQtyOrdered(), $expectedQty[$childId])
                && $near($child->getBaseRowTotal(), (float)$child->getBaseDiscountAmount()) && !$child->getData('kramkit_gift_id'), 'Order child quantity and identity.');
            unset($expectedQty[$childId]);
        }
        $check(!$expectedQty && !$order->getCanSendNewEmailFlag(), 'The offline order has both fulfillment lines.');
    } finally {
        $db->rollBack();
    }
    foreach (['catalog_product_entity' => $product->getId(), 'quote' => $cartId, 'sales_order' => $orderId] as $entity => $id) {
        $table = $resource->getTableName($entity);
        $check(!$db->fetchOne($db->select()->from($table, 'entity_id')->where('entity_id = ?', $id)),
            'A bundle test record survived rollback.');
    }
    echo "Offline {$type} bundle order, stock degradation, removal and rollback verified.\n";
}
