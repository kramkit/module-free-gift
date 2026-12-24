<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\Storefront;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;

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
if ($db !== $om->get(ResourceConnection::class)->getConnection('checkout')) {
    throw new RuntimeException('Use one local connection for cart rollback.');
}
$db->beginTransaction();
try {
    $q = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)
        ->setCustomerIsGuest(true)->setCustomerGroupId(0);
    $q->addProduct(clone $products->get($paid, false, $storeId), 2);
    $carts->save($q->collectTotals());
    $conditions = ['match' => 'all', 'groups' => [['match' => 'all', 'rules' => [
        ['field' => 'quantity', 'operator' => 'gte', 'value' => '2'],
        ['field' => 'skus', 'operator' => 'in', 'value' => $paid],
    ]]]];
    $ids = [];
    foreach ([10, 100] as $size) {
        while (count($ids) < $size) {
            $id = $repo->save(['enabled' => 1, 'name' => 'Test ' . count($ids), 'mode' => 'choose',
                'store_ids' => [$storeId], 'gift_skus' => [$gift], 'conditions' => $conditions,
                'order_cap' => 100, 'include_skus' => [$paid], 'trigger' => 'quantity', 'threshold' => 2]);
            $ids[$id] = true;
        }
        $elapsed = [];
        for ($i = -3; $i < 25; $i++) {
            $start = hrtime(true);
            $q->setTotalsCollectedFlag(false)->collectTotals();
            $offers = $api->offers($q);
            $duration = (hrtime(true) - $start) / 1e6;
            if ($i >= 0) {
                $elapsed[] = $duration;
            }
            $actual = array_filter($offers, static fn ($row) => $row['eligible'] && $row['limit'] === 1
                && empty($row['selected']) && $row['options'][0]['sku'] === $gift);
            if (count($actual) !== $size || array_diff_key($ids, array_column($actual, null, 'id'))) {
                throw new RuntimeException('Unexpected offer count or contents under load.');
            }
        }
        sort($elapsed);
        printf("%d campaigns, 25 warm Magento cart cycles, p50 %.2f ms, p95 %.2f ms, peak %.1f MiB\n",
            $size, $elapsed[12], $elapsed[23], memory_get_peak_usage(true) / 1048576);
    }
} finally {
    $db->rollBack();
}
