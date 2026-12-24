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
    $conditions = ['match' => 'all', 'groups' => [
        ['match' => 'all', 'rules' => [
            ['field' => 'quantity', 'operator' => 'gte', 'value' => '2'],
            ['field' => 'skus', 'operator' => 'in', 'value' => $paid],
        ]],
        ['match' => 'any', 'rules' => [
            ['field' => 'orders', 'operator' => 'gt', 'value' => '0'],
            ['field' => 'group_id', 'operator' => 'eq', 'value' => '0'],
        ]]
    ]];
    $attribute = getenv('KRAMKIT_TEST_ATTRIBUTE');
    $sample = ['store_id' => $storeId, 'sku' => $paid, 'price' => 15, 'qty' => 2];
    if ($attribute) {
        [$code, $value] = explode('=', $attribute, 2);
        $conditions['groups'][0]['rules'][] = ['field' => 'attribute', 'operator' => 'in',
            'attribute' => $code, 'value' => $value];
        $sample['attributes'] = $attribute;
    }
    $normal = (float)$products->get($gift, false, $storeId)->getFinalPrice(1);
    $base = ['enabled' => 1, 'name' => 'Trial', 'priority' => 0, 'store_ids' => [$storeId],
        'conditions' => $conditions, 'gift_skus' => [$gift], 'units' => 2, 'budget' => $normal,
        'experiment' => 'season-' . bin2hex(random_bytes(6)), 'variant' => 'A', 'allocation' => 30];
    $a = $repo->save($base);
    $reject(fn () => $repo->save($base), 'Duplicate experiment arm');
    $reject(fn () => $repo->save(['variant' => 'B', 'allocation' => 50] + $base), 'Inconsistent allocation');
    $b = $repo->save(['variant' => 'B'] + $base);
    $reject(fn () => $repo->save(['min_margin' => 101] + $base), 'Reject an impossible margin');
    $preview = $om->get(Preview::class);
    $check(!empty($preview->simulate($base, $sample)['eligible']), 'Preview matches all groups');
    $check(!$preview->simulate($base, ['qty' => 1] + $sample), 'Preview fails quantity group');
    $q = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)
        ->setCustomerIsGuest(true)->setCustomerGroupId(0);
    $paidItem = $q->addProduct(clone $products->get($paid, false, $storeId), 1);
    $collect($q);
    $check(!$rewards($q), 'Guest cannot use purchase history or insufficient quantity');
    $paidItem->setQty(2);
    $collect($q);
    $offers = $api->offers($q);
    $check(count($offers) === 1 && count($rewards($q)) === 1 && $offers[0]['limit'] === 1,
        'One experiment arm and a budget of one reward');
    $id = $offers[0]['id'];
    $carts->save($q);
    $seed = $q->getData('kramkit_gift_seed');
    $reloaded = $om->create(Quote::class)->setStore($stores->getStore())->load($q->getId());
    $check($seed && $reloaded->getData('kramkit_gift_seed') === $seed
        && $api->offers($reloaded)[0]['id'] === $id, 'Stable guest arm across persistence');
    $api->offers($reloaded);
    $metric = $repo->metrics()[$id];
    $check((int)$metric['offered'] === 1 && (int)$metric['chosen'] === 1, 'Repeat views count once');
    $reject(fn () => $repo->save(['experiment' => 'new-test'] + $repo->get($id)), 'Freeze observed experiment');
    $repo->save(['budget' => $normal - 0.01] + $repo->get($id));
    $collect($q);
    $check(!$rewards($q), 'A budget below the catalog saving suppresses the offer');
    $repo->save(['budget' => 0, 'min_margin' => 100] + $repo->get($id));
    $paidItem->setBaseCost(1.0);
    $collect($q);
    $check(!$rewards($q), 'Margin constraint suppresses loss-making or uncosted gifts');
    $rules = $om->get(\KramKit\FreeGift\Model\Guardrails::class);
    $check($rules->meetsMargin(100, 75, 25) && !$rules->meetsMargin(99, 75, 25)
        && !$rules->meetsMargin(100, null, 25), 'Exact, insufficient and unknown order margins');
    $repo->delete($id, $repo->get($id)['revision']);
    $check(!isset($repo->metrics()[$id]), 'Deleting a campaign removes its cart events');
    echo "Store $storeId passed $checks targeting, split, reporting and limit checks.\n";
} finally {
    $db->rollBack();
}
