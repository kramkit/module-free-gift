<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\Storefront;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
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
$storeId = (int)(getenv('KRAMKIT_STORE') ?: 1);
$stores = $om->get(StoreManagerInterface::class);
$stores->setCurrentStore($storeId);
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$paid = getenv('KRAMKIT_PAID_SKU');
$gift = getenv('KRAMKIT_GIFT_SKU');
if (!$paid || !$gift || $gift === $paid || $db !== $resource->getConnection('sales')
    || $db !== $resource->getConnection('checkout')) {
    throw new RuntimeException('Use one local connection and two different simple product fixtures.');
}
$factory = new class ($om) extends OrderInterfaceFactory {
    public function create(array $data = [])
    {
        return parent::create($data)->setCanSendNewEmailFlag(false);
    }
};
$repo = $om->get(CampaignRepository::class);
$carts = $om->get(CartRepositoryInterface::class);
$products = $om->get(ProductRepositoryInterface::class);
$manager = $om->create(QuoteManagement::class, ['orderFactory' => $factory]);
$address = ['firstname' => 'Jamie', 'lastname' => 'River', 'email' => 'sample@example.invalid',
    'street' => ['10 Example Road'], 'country_id' => 'US', 'region_id' => 43, 'region' => 'New York',
    'city' => 'New York', 'postcode' => '10001', 'telephone' => '2125550199'];

$withCost = getenv('KRAMKIT_COST_FIXTURE') === 'isolated';
foreach (['free', 'percent'] as $type) {
    $db->beginTransaction();
    try {
        if ($withCost) {
            $attributeId = $om->get(\Magento\Eav\Model\Config::class)->getAttribute('catalog_product', 'cost')->getId();
            $table = $resource->getTableName('catalog_product_entity_decimal');
            foreach ([$paid, $gift] as $sku) {
                $product = $products->get($sku, false, $storeId, true);
                $link = $product->getResource()->getLinkField();
                foreach ([0, $storeId] as $scope) {
                    $db->insertOnDuplicate($table, [$link => $product->getData($link), 'store_id' => $scope,
                        'attribute_id' => $attributeId, 'value' => 1.0], ['value']);
                }
                $products->get($sku, false, $storeId, true);
            }
        }
        $id = $repo->save(['enabled' => 1, 'store_ids' => [$storeId], 'priority' => 0, 'stop' => 1,
            'min_margin' => $withCost ? 10 : 0, 'budget' => 1000, 'order_cap' => 1, 'name' => 'Offline checkout', 'label' => 'Cart bonus', 'gift_skus' => [$gift],
            'mode' => $type === 'free' ? 'auto' : 'choose', 'price_type' => $type, 'value' => 50]);
        $quote = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)
            ->setCustomerIsGuest(true)->setCustomerGroupId(0)->setCustomerEmail($address['email'])
            ->setCustomerFirstname($address['firstname'])->setCustomerLastname($address['lastname']);
        $quote->addProduct(clone $products->get($paid, false, $storeId), 1);
        $quote->getBillingAddress()->addData($address);
        $quote->getShippingAddress()->addData($address)->setCollectShippingRates(true)->setShippingMethod('flatrate_flatrate');
        $quote->getPayment()->setMethod('checkmo');
        $carts->save($quote->collectTotals());
        $cartId = $quote->getId();
        $quote = $carts->getActive($cartId);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $api = $om->get(Storefront::class);
        $api->offers($quote);
        if ($type === 'percent') {
            $offer = array_column($api->offers($quote), null, 'id')[$id];
            $api->update($quote, $id, $offer['token'], 'save', [$gift => 1]);
            $quote = $carts->getActive($cartId);
            $quote->setTotalsCollectedFlag(false)->collectTotals();
        }
        $api->offers($quote);
        $order = $manager->submit($quote);
        $lines = $order->getAllVisibleItems();
        $metric = $repo->metrics()[$id] ?? [];
        $normal = (float)$products->get($gift, false, $storeId)->getFinalPrice(1);
        $promo = $type === 'free' ? 0.0 : round($normal / 2, 2);
        if ($order->getCanSendNewEmailFlag() || $order->getPayment()->getMethod() !== 'checkmo' || count($lines) !== 2
            || (int)$lines[1]->getData('kramkit_gift_id') !== $id || (int)($metric['orders'] ?? 0) !== 1
            || (int)$metric['offered'] !== 1 || (int)$metric['chosen'] !== 1 || (int)$metric['converted'] !== 1
            || (int)$metric['claimed'] !== 1 || (float)$metric['committed'] !== (float)$metric['savings']
            || abs((float)$lines[1]->getBaseRowTotal() - $promo) > 0.001
            || abs((float)$metric['revenue'] - $promo) > 0.001 || abs((float)$metric['savings'] - ($normal - $promo)) > 0.001) {
            throw new RuntimeException('Unexpected offline order or campaign totals.');
        }
        if ($withCost && ((float)$metric['cost'] !== 1.0
            || abs((float)$metric['profit'] - ((float)$order->getBaseSubtotal() - 2)) > 0.001)) {
            throw new RuntimeException('Unexpected gift cost or gross margin on the attributed order.');
        }
        $next = $om->create(Quote::class)->setStore($stores->getStore())->setIsActive(true)->setCustomerIsGuest(true);
        $next->addProduct(clone $products->get($paid, false, $storeId), 1);
        if (isset(array_column($api->offers($next), null, 'id')[$id])) {
            throw new RuntimeException('Completed order must exhaust the campaign cap.');
        }
        $orderId = $order->getId();
    } finally {
        $db->rollBack();
    }
    foreach (['sales_order' => $orderId, 'quote' => $cartId] as $entity => $entityId) {
        $table = $resource->getTableName($entity);
        if ($db->fetchOne($db->select()->from($table, 'entity_id')->where('entity_id = ?', $entityId))) {
            throw new RuntimeException('A test record survived rollback.');
        }
    }
    echo "Offline $type order and rollback verified.\n";
}
