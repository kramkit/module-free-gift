<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\Audience;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable') {
    exit("Use a disposable Magento test database.\n");
}
require getenv('KRAMKIT_MAGENTO_ROOT') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('frontend');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('frontend'));
$stores = $om->get(StoreManagerInterface::class);
$store = $stores->getStore((int)(getenv('KRAMKIT_STORE') ?: 1));
$stores->setCurrentStore($store->getId());
$sku = getenv('KRAMKIT_PAID_SKU');
if (!$sku) { throw new RuntimeException('Set KRAMKIT_PAID_SKU to an existing product.'); }
$product = $om->get(ProductRepositoryInterface::class)->get($sku, false, (int)$store->getId());
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$sales = $resource->getConnection('sales');
if ($db !== $sales) { throw new RuntimeException('Test requires a shared database connection for transactional rollback.'); }
$audience = $om->get(Audience::class);
$check = static function (bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } };
$rule = static fn ($field, $operator, $value) => compact('field', 'operator', 'value');
$campaigns = [['conditions' => ['match' => 'all', 'groups' => [['match' => 'all', 'rules' => [
    $rule('subtotal', 'gte', '1'), $rule('quantity', 'gte', '1'), $rule('distinct', 'gte', '1'),
    $rule('skus', 'in', $sku), $rule('categories', 'in', '1'), $rule('countries', 'in', 'US'),
    $rule('orders', 'gte', '0'), $rule('spend', 'gte', '0'), $rule('days_since_order', 'gte', '0'),
    $rule('account_days', 'gte', '0'), $rule('purchased_skus', 'in', $sku), $rule('purchased_categories', 'in', '1'),
]]]]]];
$context = ['lines' => [['sku' => $sku, 'parent_sku' => $sku, 'product_id' => (int)$product->getId(),
    'qty' => 2, 'price' => 12.5, 'category_ids' => $product->getCategoryIds()]], 'country' => 'US', 'group_id' => 1];
$db->beginTransaction();
try {
    $customers = $resource->getTableName('customer_entity');
    $db->insert($customers, ['website_id' => $store->getWebsiteId(), 'store_id' => $store->getId(),
        'email' => 'audience-' . bin2hex(random_bytes(8)) . '@example.invalid', 'created_at' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
    $customerId = (int)$db->lastInsertId($customers);
    $orderTable = $resource->getTableName('sales_order', 'sales');
    $itemTable = $resource->getTableName('sales_order_item', 'sales');
    $baseOrder = ['customer_id' => $customerId, 'store_id' => $store->getId(), 'state' => 'processing',
        'base_currency_code' => $store->getBaseCurrencyCode(), 'base_grand_total' => '30.00', 'base_total_refunded' => '5.00',
        'created_at' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)];
    $db->insert($orderTable, $baseOrder);
    $orderId = (int)$db->lastInsertId($orderTable);
    $db->insert($orderTable, array_replace($baseOrder, ['base_currency_code' => 'ZZZ', 'base_grand_total' => '999']));
    $db->insert($orderTable, array_replace($baseOrder, ['state' => 'canceled', 'base_grand_total' => '999']));
    $db->insert($itemTable, ['order_id' => $orderId, 'store_id' => $store->getId(), 'sku' => $sku, 'product_id' => $product->getId(), 'qty_ordered' => 1]);
    $db->insert($itemTable, ['order_id' => $orderId, 'store_id' => $store->getId(), 'sku' => 'reward-test', 'qty_ordered' => 1, 'kramkit_gift_id' => 1]);
    $rewardId = (int)$db->lastInsertId($itemTable);
    $db->insert($itemTable, ['order_id' => $orderId, 'store_id' => $store->getId(), 'sku' => 'reward-child-test', 'qty_ordered' => 1, 'parent_item_id' => $rewardId]);
    $quote = $om->create(Quote::class)->setStore($store)->setCustomerId($customerId)->setCustomerIsGuest(false);
    $actual = $audience->context($quote, $campaigns, $context);
    $check((float)$actual['subtotal'] === 25.0 && (int)$actual['quantity'] === 2 && (int)$actual['distinct'] === 1, 'paid cart metrics');
    $check((int)$actual['orders'] === 2 && (float)$actual['spend'] === 25.0, 'noncanceled history and same-currency net spend');
    $check((int)$actual['days_since_order'] >= 2 && (int)$actual['account_days'] >= 3, 'customer and order ages');
    $check(in_array($sku, $actual['purchased_skus'], true) && !in_array('reward-test', $actual['purchased_skus'], true)
        && !in_array('reward-child-test', $actual['purchased_skus'], true), 'reward and child excluded');
    $check($actual['countries'] === ['US'] && $actual['group_id'] === 1, 'country and existing group');
    $guest = $om->create(Quote::class)->setStore($store)->setCustomerIsGuest(true);
    $guestContext = $audience->context($guest, $campaigns, $context);
    foreach (['orders', 'spend', 'days_since_order', 'account_days', 'purchased_skus', 'purchased_categories'] as $field) {
        $check(!array_key_exists($field, $guestContext), 'guest history unavailable: ' . $field);
    }
    $invalid = ['match' => 'all', 'groups' => [['match' => 'all', 'rules' => [
        ['field' => 'attribute', 'attribute' => 'sku', 'operator' => 'in', 'value' => 'x']
    ]]]];
    try { $audience->validate($invalid); throw new RuntimeException('System attribute accepted'); }
    catch (LocalizedException) {}
    echo "Audience integration tests passed\n";
} finally {
    $db->rollBack();
}
