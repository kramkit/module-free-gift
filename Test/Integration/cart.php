<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\Preview;
use KramKit\FreeGift\Model\Storefront;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item\ToOrderItem;
use Magento\Sales\Model\Order;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable') {
    exit("Use a disposable Magento test database.\n");
}
require getenv('KRAMKIT_MAGENTO_ROOT') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('frontend');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('frontend'));
$stores = $om->get(Magento\Store\Model\StoreManagerInterface::class);
$storeId = (int)(getenv('KRAMKIT_STORE') ?: 1);
$stores->setCurrentStore($storeId);
$paid = getenv('KRAMKIT_PAID_SKU');
$gift = getenv('KRAMKIT_GIFT_SKU');
if (!$paid || !$gift || $gift === $paid) {
    throw new RuntimeException('Set different, in-stock simple paid and gift SKUs.');
}
$products = $om->get(ProductRepositoryInterface::class);
$repo = $om->get(CampaignRepository::class);
$api = $om->get(Storefront::class);
$carts = $om->get(CartRepositoryInterface::class);
$db = $om->get(ResourceConnection::class)->getConnection();
$checks = 0;
$check = static function (bool $test, string $message) use (&$checks): void {
    if (!$test) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$reject = static function (callable $call, string $message) use ($check): void {
    try {
        $call();
    } catch (LocalizedException) {
        $check(true, $message);
        return;
    }
    $check(false, $message);
};
$collect = static fn (Quote $q) => $q->setTotalsCollectedFlag(false)->collectTotals();
$rewards = static fn (Quote $q): array => array_values(array_filter($q->getAllVisibleItems(), static fn ($i) => $i->getData('kramkit_gift_id')));
$db->beginTransaction();
try {
    $base = ['name' => 'Basket test', 'title' => 'Café rewards', 'label' => 'Bonus', 'store_ids' => [$storeId],
        'enabled' => 1, 'priority' => 0, 'trigger' => 'same', 'threshold' => 2, 'cap' => 2, 'include_skus' => [$paid], 'stop' => 1];
    $id = $repo->save($base);
    $record = $repo->get($id);
    $check($record['title'] === 'Café rewards', 'Unicode round trip');
    $check($record['recommendation'] === 'off' && !$record['banner']['enabled'], 'Optional settings are off by default');
    $reject(fn () => $repo->save(['recommendation' => 'unknown'] + $record), 'Invalid recommendation source');
    $reject(fn () => $repo->save(['banner' => ['palette' => 'url(bad)']] + $record), 'Invalid banner palette');
    $reject(fn () => $repo->save(['banner' => ['enabled' => 1, 'checkout' => 0, 'cart' => 0]] + $record),
        'An enabled banner requires at least one placement');
    $reject(fn () => $repo->save(['revision' => 99] + $record), 'Stale write');
    $reject(fn () => $repo->save(['threshold' => 0] + $record), 'Invalid threshold');
    $reject(fn () => $repo->save(['starts_at' => '2025-02-31T12:15'] + $record), 'Invalid UTC timestamp');
    $preview = $om->get(Preview::class)->simulate($record, ['sku' => $paid, 'qty' => 2, 'price' => 5, 'store_id' => $storeId]);
    $check($preview['selected'] === [$paid => 1] && !isset($preview['options'][$paid]['full_discount_amount']),
        'Zero-price basket preview');
    $preview = $om->get(Preview::class)->simulate(['free_representation' => 'discount'] + $record,
        ['sku' => $paid, 'qty' => 2, 'price' => 5, 'store_id' => $storeId]);
    $check($preview['options'][$paid]['full_discount_amount'] > 0 && (float)$preview['options'][$paid]['price'] === 0.0,
        'Full-discount basket preview shows the original value alongside a zero charge');
    $reject(fn () => $repo->save(['free_representation' => 'unknown'] + $record), 'Invalid gift representation');
    $q = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)->setCustomerIsGuest(true)->setCustomerGroupId(0);
    $item = $q->addProduct(clone $products->get($paid, false, $storeId), 1);
    $collect($q);
    $single = (float)$q->getBaseSubtotal();
    $check($single > 0 && !$rewards($q), 'Locked offer');
    $item->setQty(2);
    $collect($q);
    $check(count($q->getAllVisibleItems()) === 2 && count($rewards($q)) === 1, 'Separate paid and free lines');
    $check(abs($q->getBaseSubtotal() - 2 * $single) < 0.001 && (float)$rewards($q)[0]->getRowTotal() === 0.0, 'Free row total');
    $rewards($q)[0]->setQty(9);
    $collect($q);
    $check((float)$rewards($q)[0]->getQty() === 1.0, 'Enforce earned quantity after edits');
    $carts->save($q);
    $q = $carts->getActive($q->getId());
    $collect($q);
    $check(count($rewards($q)) === 1 && count($q->getAllVisibleItems()) === 2, 'Persisted marker survives reload');
    $reject(fn () => $q->updateItem($rewards($q)[0]->getId(), new Magento\Framework\DataObject(['qty' => 3])),
        'Prevent cart reconfiguration from converting a gift into a paid purchase');
    $order = $om->create(Order::class);
    foreach ($q->getAllVisibleItems() as $line) {
        $order->addItem($om->get(ToOrderItem::class)->convert($line));
    }
    $check(count($order->getAllItems()) === 2 && (int)$order->getAllItems()[1]->getData('kramkit_gift_id') === $id,
        'Order conversion preserves campaign');
    $verify = static fn () => $om->get(Magento\Framework\Event\ManagerInterface::class)
        ->dispatch('sales_model_service_quote_submit_before', ['quote' => $q, 'order' => $order]);
    $verify();
    $sales = $om->get(ResourceConnection::class)->getConnection('sales');
    if ($sales === $db) {
        $table = $om->get(ResourceConnection::class)->getTableName('sales_order', 'sales');
        $sales->insert($table, ['state' => 'processing', 'store_id' => $storeId, 'base_currency_code' => 'EUR']);
        $orderId = (int)$sales->lastInsertId($table);
        $giftOrderLine = $order->getAllItems()[1];
        $lineTable = $om->get(ResourceConnection::class)->getTableName('sales_order_item', 'sales');
        $sales->insert($lineTable, ['order_id' => $orderId, 'store_id' => $storeId,
            'qty_ordered' => $giftOrderLine->getQtyOrdered(), 'base_row_total' => $giftOrderLine->getBaseRowTotal(),
            'kramkit_gift_id' => $id, 'kramkit_gift_base_price' => $giftOrderLine->getData('kramkit_gift_base_price')]);
        $metric = $repo->metrics()[$id];
        $check((int)$metric['orders'] === 1 && (int)$metric['units'] === 1 && (float)$metric['savings'] === $single
            && $metric['currency'] === 'EUR', 'Reward attribution and savings');
        $sales->update($table, ['state' => 'canceled'], ['entity_id = ?' => $orderId]);
        $check(!isset($repo->metrics()[$id]), 'Ignore canceled orders');
    }
    $order->getAllItems()[1]->setQtyOrdered(4);
    $reject($verify, 'Prevent over-claim at order placement');
    $q->removeItem($rewards($q)[0]->getId());
    $collect($q);
    $offer = array_column($api->offers($q), null, 'id')[$id];
    $check(!$rewards($q) && $offer['declined'], 'Native removal opts out');
    $api->update($q, $id, $offer['token'], 'reset', []);
    $check(count($rewards($q)) === 1, 'Restore declined bonus');
    $q = $carts->getActive($q->getId());
    $q->getAllVisibleItems()[0]->setQty(1);
    $collect($q);
    $check(!$rewards($q), 'Losing qualification removes gifts');
    $repo->save(['trigger' => 'cart', 'gift_skus' => [$gift], 'price_type' => 'percent', 'value' => 50] + $record);
    $collect($q);
    $check(!$rewards($q), 'No paid reward without selection');
    $offer = array_column($api->offers($q), null, 'id')[$id];
    $check(!$offer['options'][0]['free'] && $offer['options'][0]['name'] !== '', 'Product data and price');
    $reject(fn () => $api->update($q, $id, 'stale', 'save', [$gift => 1]), 'Reject stale offer');
    $reject(fn () => $api->update($q, $id, $offer['token'], 'save', [$gift => 2]), 'Reject excess quantity');
    $reject(fn () => $api->update($q, $id, $offer['token'], 'save', [$paid => 1]), 'Reject unlisted SKU');
    $api->update($q, $id, $offer['token'], 'save', [$gift => 1]);
    $q = $carts->getActive($q->getId());
    $collect($q);
    $promo = $rewards($q)[0];
    $check(abs($promo->getBaseRowTotal() - $products->get($gift)->getFinalPrice(1) / 2) < 0.01, 'Correct paid price after reload');
    $repo->save(['value' => 25] + $repo->get($id));
    $collect($q);
    $check(!$rewards($q), 'Changed price requires fresh consent');
    $repo->delete($id, $repo->get($id)['revision']);
    $check(!isset($repo->metrics()[$id]), 'No orders persisted by simulation');
    $rule = $om->create(Magento\SalesRule\Model\Rule::class);
    $code = 'GIFT-' . bin2hex(random_bytes(6));
    $rule->setName('Reward gate test')->setIsActive(1)->setWebsiteIds([$stores->getStore()->getWebsiteId()])
        ->setCustomerGroupIds([0])->setCouponType(2)->setCouponCode($code)->setSimpleAction('by_percent')
        ->setDiscountAmount(10)->setUsesPerCustomer(0)->setUsesPerCoupon(0);
    $rule->getConditions()->setAggregator('all')->setValue(1);
    $rule->getActions()->setAggregator('all')->setValue(1);
    $om->get(Magento\SalesRule\Model\ResourceModel\Rule::class)->save($rule);
    $gate = $repo->save(['trigger' => 'cart', 'gift_skus' => [$gift], 'coupon' => $code, 'rule_id' => $rule->getId(),
        'free_shipping' => 1] + $base);
    $shipping = $q->getShippingAddress();
    $shipping->setCountryId('US')->setPostcode('10001')->setRegionId(43)
        ->setShippingMethod('flatrate_flatrate')->setCollectShippingRates(true);
    $collect($q);
    $normalShipping = (float)$shipping->getShippingAmount();
    $check(!$rewards($q), 'No gift before coupon validation');
    $q->setCouponCode($code);
    $collect($q);
    $check(count($rewards($q)) === 1 && (int)$rewards($q)[0]->getData('kramkit_gift_id') === $gate,
        'Valid coupon and active price rule');
    $check((float)$q->getAllVisibleItems()[0]->getDiscountAmount() > 0 && (float)$rewards($q)[0]->getDiscountAmount() === 0.0,
        'Native discount stays on the purchase');
    $check((bool)$rewards($q)[0]->getFreeShipping() && (float)$shipping->getShippingAmount() === $normalShipping,
        'Reward does not increase per-item shipping');
    $repo->save(['free_shipping' => 0] + $repo->get($gate));
    $collect($q);
    $check(!$rewards($q)[0]->getFreeShipping(), 'Campaign can include reward in normal shipping');
    $q->setCouponCode('');
    $collect($q);
    $check(!$rewards($q), 'Removing coupon retracts the reward');
    $repo->delete($gate, $repo->get($gate)['revision']);
    if ($parent = getenv('KRAMKIT_CONFIGURABLE_SKU')) {
        $picks = $om->get(Preview::class)->simulate(['name' => 'Variant finder', 'gift_skus' => [$parent], 'mode' => 'choose'],
            ['sku' => $paid, 'qty' => 1, 'price' => $single, 'store_id' => $storeId]);
        $check(!empty($picks['options']) && !isset($picks['options'][$parent]), 'Configurable expands to actual choices');
        $soldOut = getenv('KRAMKIT_SOLD_OUT_SKU');
        if ($soldOut) {
            $check(!isset($picks['options'][$soldOut]), 'Unavailable variant excluded');
        }
    }
    echo "Store $storeId passed $checks integration checks.\n";
} finally {
    $db->rollBack();
}
