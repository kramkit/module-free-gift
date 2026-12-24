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
if ($repo->all(true)) {
    throw new RuntimeException('Measure offer timing on an isolated store without other enabled campaigns.');
}
$db->beginTransaction();
try {
    $q = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)
        ->setCustomerIsGuest(true)->setCustomerGroupId(0);
    $q->addProduct(clone $products->get($paid, false, $storeId), 1);
    $carts->save($q->collectTotals());
    $config = [
        'name' => 'Choice performance fixture', 'mode' => 'choose', 'store_ids' => [$storeId],
        'gift_skus' => [$gift, $paid], 'include_skus' => [$paid], 'cap' => 1,
        'free_representation' => 'discount', 'price_type' => 'free', 'enabled' => 0
    ];
    $id = $repo->save($config);
    $modes = [
        'no-offer' => [],
        'choice' => ['enabled' => 1],
        'personalized' => ['enabled' => 1, 'recommendation' => 'cart',
            'banner' => ['enabled' => 1, 'image' => 1, 'palette' => 'midnight', 'headline' => 'Trail gift']]
    ];
    $times = $sizes = [];
    // Rotate the running order, with configuration writes outside the measured region.
    for ($i = 0; $i < 33; $i++) {
        $names = array_keys($modes);
        for ($offset = 0; $offset < 3; $offset++) {
            $name = $names[($i + $offset) % 3];
            $previous = $repo->get($id);
            $repo->save($modes[$name] + $config + ['id' => $id, 'revision' => $previous['revision']]);
            $start = hrtime(true);
            $q->setTotalsCollectedFlag(false)->collectTotals();
            $offers = $api->offers($q);
            $json = json_encode(['offers' => $offers], JSON_THROW_ON_ERROR);
            $ms = (hrtime(true) - $start) / 1e6;
            if ($i >= 3) {
                $times[$name][] = $ms;
                $sizes[$name][] = strlen($json);
            }
            if ($name === 'no-offer' && !$offers) {
                continue;
            }
            $offer = $offers[0] ?? [];
            $ranked = $name === 'personalized';
            if ($name === 'no-offer' || count($offers) !== 1 || !$offer['eligible'] || $offer['selected']
                || $offer['options'][0]['sku'] !== ($ranked ? $paid : $gift)
                || $offer['options'][0]['recommended'] !== $ranked
                || isset($offer['banner']) !== $ranked || count($q->getAllVisibleItems()) !== 1) {
                throw new RuntimeException('The measured cart did not match its fixture.');
            }
        }
    }
    foreach ($times as $name => $values) {
        sort($values);
        printf("%s, n=30, p50 %.2f ms, p95 %.2f ms, payload %d B\n",
            $name, ($values[14] + $values[15]) / 2, $values[28], max($sizes[$name]));
        if (getenv('KRAMKIT_TIMING_SAMPLES') === '1') {
            echo json_encode([$name, $times[$name]], JSON_THROW_ON_ERROR) . "\n";
        }
    }
} finally {
    $db->rollBack();
}
