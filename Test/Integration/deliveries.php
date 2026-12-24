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
use Magento\Multishipping\Model\Checkout\Type\Multishipping;
use Magento\Sales\Model\Order;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable'
    || getenv('KRAMKIT_OFFLINE_CHECKOUT') !== 'isolated') {
    exit("Use a disposable store with offline payments and outbound services disabled.\n");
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
$resource = $om->get(ResourceConnection::class);
if ($db !== $resource->getConnection('sales') || $db !== $resource->getConnection('checkout')) {
    throw new RuntimeException('Use one local connection for cart and order rollback.');
}
$discount = getenv('KRAMKIT_FULL_DISCOUNT') === '1';
$db->beginTransaction();
try {
    $id = $repo->save(['enabled' => 1, 'priority' => 0, 'name' => 'Delivery rewards', 'store_ids' => [$storeId],
        'trigger' => 'quantity', 'threshold' => 2, 'units' => 1, 'cap' => 1, 'gift_skus' => [$gift],
        'include_skus' => [$paid], 'countries' => ['US'], 'free_representation' => $discount ? 'discount' : 'zero']);
    $q = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)->setCustomerIsGuest(true);
    $details = ['firstname' => 'Jamie', 'lastname' => 'River', 'email' => 'sample@example.invalid',
        'street' => ['10 Example Road'], 'country_id' => 'US', 'region_id' => 43, 'region' => 'New York',
        'city' => 'New York', 'postcode' => '10001', 'telephone' => '2125550199'];
    $q->setCustomerEmail($details['email'])->setCustomerFirstname('Jamie')->setCustomerLastname('River');
    $q->getBillingAddress()->addData($details);
    $q->getPayment()->setMethod('checkmo');
    $q->addProduct(clone $products->get($paid, false, $storeId), 3);
    $first = $q->getShippingAddress()->addData($details)->setCollectShippingRates(true)->setShippingMethod('flatrate_flatrate');
    $carts->save($collect($q));
    $first = $q->getShippingAddress();
    $second = $om->create(Quote\Address::class)->setAddressType('shipping')->setCountryId('US');
    $second->addData(['street' => ['12 Example Road']] + $details)->setCollectShippingRates(true)
        ->setShippingMethod('flatrate_flatrate');
    $q->addAddress($second)->setIsMultiShipping(true);
    [$purchase, $reward] = array_values($q->getAllVisibleItems());
    $first->addItem($purchase, 2)->addItem($reward, 1);
    $second->addItem($purchase, 1);
    $collect($q);
    $part = $first->getItemByQuoteItemId($reward->getId());
    $amount = $discount ? (float)$products->get($gift, false, $storeId)->getFinalPrice(1) : 0.0;
    $check($part && $part->hasCustomPrice() && $part->getNoDiscount()
        && abs((float)$part->getBaseRowTotal() - $amount) < 0.0001
        && abs((float)$part->getBaseDiscountAmount() - $amount) < 0.0001
        && (int)$part->getData('kramkit_gift_id') === $id, 'Address retains reward identity and price');
    $om->get(Magento\Checkout\Model\Session::class)->replaceQuote($q);
    $checkout = $om->create(Multishipping::class);
    $method = new ReflectionMethod(Multishipping::class, '_prepareOrder');
    $prepare = static fn ($address) => $method->invoke($checkout, $address)->setCanSendNewEmailFlag(false);
    $verify = static fn ($address, $order) => $om->get(Magento\Framework\Event\ManagerInterface::class)
        ->dispatch('checkout_type_multishipping_create_orders_single', compact('address', 'order') + ['quote' => $q]);
    $one = $prepare($first);
    $two = $prepare($second);
    $verify($first, $one);
    $verify($second, $two);
    $check(abs((float)$one->getBaseDiscountAmount() + $amount) < 0.0001
        && (float)$two->getBaseDiscountAmount() === 0.0, 'Only the receiving address has the reward discount');
    $check($one->getData('kramkit_gift_revisions') === [$id => 1] && !$two->getData('kramkit_gift_revisions'),
        'Exactly one order receives the gift');
    $first->getItemByQuoteItemId($purchase->getId())->setQty(1);
    $reject(fn () => $verify($first, $one), 'Each destination must independently qualify');
    $first->getItemByQuoteItemId($purchase->getId())->setQty(2);
    $part->setQty(2);
    $reject(fn () => $verify($first, $one), 'Extra address quantities are rejected');
    $part->setQty(1);
    $second->addItem($reward, 1);
    $reject(fn () => $verify($first, $one), 'Duplicating the gift at a second destination is rejected');
    $second->getItemByQuoteItemId($reward->getId())->isDeleted(true);
    $verify($first, $one);
    $errors = $om->get(Multishipping\PlaceOrderDefault::class)->place([$one, $two]);
    if ($errors) {
        throw reset($errors);
    }
    $check($one->getId() && $two->getId() && $one->getId() !== $two->getId()
        && !$one->getCanSendNewEmailFlag() && !$two->getCanSendNewEmailFlag()
        && (int)$repo->metrics()[$id]['orders'] === 1, 'Two orders, one attributed delivery');
    $ids = [$one->getId(), $two->getId()];
    echo "Store $storeId passed $checks multi-address checks.\n";
} finally {
    $db->rollBack();
}
$table = $om->get(ResourceConnection::class)->getTableName('sales_order');
$check(!$db->fetchOne($db->select()->from($table, 'entity_id')->where('entity_id IN (?)', $ids)),
    'Delivery orders rolled back');
echo "Both delivery orders rolled back.\n";
