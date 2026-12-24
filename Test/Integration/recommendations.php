<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\Recommendations;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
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
$websiteStores = array_values($store->getWebsite()->getStoreIds());
$otherStore = (int)(array_values(array_diff($websiteStores, [(int)$store->getId()]))[0] ?? $store->getId());
$paid = getenv('KRAMKIT_PAID_SKU');
$gift = getenv('KRAMKIT_GIFT_SKU');
if (!$paid || !$gift || $paid === $gift) { throw new RuntimeException('Set different simple paid and gift SKUs.'); }
$products = $om->get(ProductRepositoryInterface::class);
$a = $products->get($paid, false, (int)$store->getId());
$b = $products->get($gift, false, (int)$store->getId());
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
if ($db !== $resource->getConnection('sales')) { throw new RuntimeException('Test requires a shared database connection for transactional rollback.'); }
$service = $om->get(Recommendations::class);
$check = static function (bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } };
$makeOffer = static fn (string $mode): array => ['record' => ['recommendation' => $mode], 'selected' => [$gift => 1],
    'inventory' => [$paid => ['product' => $a], $gift => ['product' => $b]]];
$options = [['sku' => $paid, 'price' => '$7.00', 'max' => 2], ['sku' => $gift, 'price' => '$0.00', 'max' => 1]];
$db->beginTransaction();
try {
    $customers = $resource->getTableName('customer_entity');
    $customer = static function () use ($db, $customers, $store): int {
        $db->insert($customers, ['website_id' => $store->getWebsiteId(), 'store_id' => $store->getId(),
            'email' => 'recommendations-' . bin2hex(random_bytes(8)) . '@example.invalid']);
        return (int)$db->lastInsertId($customers);
    };
    $id = $customer();
    $otherId = $customer();
    $orders = $resource->getTableName('sales_order', 'sales');
    $items = $resource->getTableName('sales_order_item', 'sales');
    $insert = static function (int $customerId, string $state, int $storeId, bool $isReward) use ($db, $orders, $items, $b, $gift): void {
        $db->insert($orders, ['customer_id' => $customerId, 'store_id' => $storeId, 'state' => $state]);
        $orderId = (int)$db->lastInsertId($orders);
        $db->insert($items, ['order_id' => $orderId, 'store_id' => $storeId, 'sku' => $gift,
            'product_id' => $b->getId(), 'qty_ordered' => 1, 'qty_canceled' => 0, 'kramkit_gift_id' => $isReward ? 1 : null]);
    };
    $insert($id, 'canceled', (int)$store->getId(), false);
    $insert($id, 'processing', (int)$store->getId(), true);
    $insert($otherId, 'processing', (int)$store->getId(), false);
    foreach ($stores->getStores() as $candidate) {
        if ((int)$candidate->getWebsiteId() !== (int)$store->getWebsiteId()) {
            $insert($id, 'processing', (int)$candidate->getId(), false);
            break;
        }
    }
    $quote = $om->create(Quote::class)->setStore($store)->setCustomerId($id)->setCustomerIsGuest(false);
    $history = $makeOffer('history');
    $service->prepare($quote, [$history]);
    $excluded = $service->rank($quote, $history, $options);
    $check(array_column($excluded, 'sku') === [$paid, $gift] && !array_filter(array_column($excluded, 'recommended')),
        'Canceled, reward, and other customer purchases excluded');
    $insert($id, 'processing', $otherStore, false);
    $cart = $makeOffer('cart');
    $off = $makeOffer('off');
    $service->prepare($quote, [$cart, $history, $off]);
    $ranked = $service->rank($quote, $history, $options);
    $check(array_column($ranked, 'sku') === [$gift, $paid] && $ranked[0]['recommended'], 'Same-website purchase ranks first');
    $check($ranked[0]['price'] === '$0.00' && $ranked[0]['max'] === 1 && $history['selected'] === [$gift => 1], 'Price, limit and selection preserved');
    $check(array_column($service->rank($quote, $cart, $options), 'sku') === [$paid, $gift], 'History does not leak to cart campaign');
    $check(array_column($service->rank($quote, $off, $options), 'sku') === [$paid, $gift], 'Off keeps order');
    $guest = $om->create(Quote::class)->setStore($store)->setCustomerId($id)->setCustomerIsGuest(true);
    $service->prepare($guest, [$history]);
    $guestRanked = $service->rank($guest, $history, $options);
    $check(array_column($guestRanked, 'sku') === [$paid, $gift] && !array_filter(array_column($guestRanked, 'recommended')), 'Guest history unavailable and ties stable');
    $cartQuote = $om->create(Quote::class)->setStore($store)->setCustomerId($id)->setCustomerIsGuest(false);
    $cartQuote->addProduct(clone $a, 1);
    $reversed = array_reverse($options);
    $service->prepare($cartQuote, [$cart, $history]);
    $check(array_column($service->rank($cartQuote, $cart, $reversed), 'sku') === [$paid, $gift], 'Cart affinity ranks matching item first');
    $check(array_column($service->rank($cartQuote, $history, $reversed), 'sku') === [$gift, $paid], 'History and cart direct matches retain tie order');
    echo "Recommendations integration tests passed\n";
} finally {
    $db->rollBack();
}
