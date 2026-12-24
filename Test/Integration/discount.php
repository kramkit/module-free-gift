<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\Storefront;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\OrderInterfaceFactory;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Service\CreditmemoService;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\Rule;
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
$paid = getenv('KRAMKIT_PAID_SKU');
$gift = getenv('KRAMKIT_GIFT_SKU');
if (!$paid || !$gift || $gift === $paid || $db !== $resource->getConnection('sales')
    || $db !== $resource->getConnection('checkout')) {
    throw new RuntimeException('Use one local connection and two different simple product fixtures.');
}

$check = static function (bool $test, string $message): void {
    if (!$test) {
        throw new RuntimeException($message);
    }
};
$near = static fn ($value, float $expected): bool => abs((float)$value - $expected) < 0.001;
$collect = static fn (Quote $quote) => $quote->setTotalsCollectedFlag(false)->collectTotals();
$giftItems = static fn (Quote $quote): array => array_values(array_filter(
    $quote->getAllVisibleItems(), static fn ($item) => (int)$item->getData('kramkit_gift_id') > 0
));
$repo = $om->get(CampaignRepository::class);
$carts = $om->get(CartRepositoryInterface::class);
$products = $om->get(ProductRepositoryInterface::class);
$api = $om->get(Storefront::class);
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
$newQuote = static function () use ($om, $store, $products, $paid, $storeId, $address, $check): Quote {
    $quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)
        ->setCustomerIsGuest(true)->setCustomerGroupId(0)->setCustomerEmail($address['email'])
        ->setCustomerFirstname($address['firstname'])->setCustomerLastname($address['lastname']);
    $item = $quote->addProduct(clone $products->get($paid, false, $storeId), 1);
    $check($item instanceof Quote\Item, 'Add a paid simple fixture.');
    $quote->getBillingAddress()->addData($address);
    $quote->getShippingAddress()->addData($address)->setCollectShippingRates(true)->setShippingMethod('flatrate_flatrate');
    $quote->getPayment()->setMethod('checkmo');
    return $quote;
};

$db->beginTransaction();
try {
    $taxClass = 0;
    if (getenv('KRAMKIT_GIFT_TAX') === '1') {
        // Tax only the gift, leaving the independent sales rule and paid baseline unchanged.
        $code = 'Reward ' . bin2hex(random_bytes(5));
        $db->insert($resource->getTableName('tax_class'), ['class_name' => $code, 'class_type' => 'PRODUCT']);
        $taxClass = (int)$db->lastInsertId();
        $db->insert($resource->getTableName('tax_calculation_rate'), [
            'tax_country_id' => 'US', 'tax_region_id' => 0, 'tax_postcode' => '*', 'code' => $code, 'rate' => 20
        ]);
        $taxRate = (int)$db->lastInsertId();
        $db->insert($resource->getTableName('tax_calculation_rule'), [
            'code' => $code, 'priority' => 0, 'position' => 0, 'calculate_subtotal' => 0
        ]);
        $taxRule = (int)$db->lastInsertId();
        $group = $db->select()->from($resource->getTableName('customer_group'), 'tax_class_id')
            ->where('customer_group_id = ?', 0);
        $db->insert($resource->getTableName('tax_calculation'), [
            'tax_calculation_rate_id' => $taxRate, 'tax_calculation_rule_id' => $taxRule,
            'product_tax_class_id' => $taxClass, 'customer_tax_class_id' => (int)$db->fetchOne($group)
        ]);
    }
    $eav = $om->get(EavConfig::class);
    $costAttribute = (int)$eav->getAttribute('catalog_product', 'cost')->getId();
    $taxAttribute = (int)$eav->getAttribute('catalog_product', 'tax_class_id')->getId();
    foreach ([$paid, $gift] as $sku) {
        $product = $products->get($sku, false, $storeId, true);
        $check($product->getTypeId() === 'simple', 'Both test SKUs must be simple products.');
        $link = $product->getResource()->getLinkField();
        foreach (['decimal' => [$costAttribute, 1.0], 'int' => [$taxAttribute, $sku === $gift ? $taxClass : 0]] as $type => [$attribute, $value]) {
            $table = $resource->getTableName('catalog_product_entity_' . $type);
            foreach ([0, $storeId] as $scope) {
                $db->insertOnDuplicate($table, [$link => $product->getData($link), 'store_id' => $scope,
                    'attribute_id' => $attribute, 'value' => $value], ['value']);
            }
        }
        $products->get($sku, false, $storeId, true);
    }
    $finalPrice = (float)$products->get($gift, false, $storeId)->getFinalPrice(1);
    $retail = round($finalPrice, 2);
    $taxConfig = $om->get(Magento\Tax\Model\Config::class);
    $inclusive = $taxConfig->priceIncludesTax($store);
    $check(!$taxClass || $taxConfig->applyTaxAfterDiscount($store),
        'Configure this fixture store to calculate tax after discounts.');
    $row = $inclusive && $taxClass ? round($retail / 1.2, 2) : $retail;
    $check($retail > 0.01 && abs($finalPrice - $retail) < 0.00001,
        'Use a reward fixture with a positive two-decimal final price.');

    $rule = $om->create(Rule::class);
    $rule->setName('Offline paid line discount')->setIsActive(1)->setWebsiteIds([(int)$store->getWebsiteId()])
        ->setCustomerGroupIds([0])->setCouponType(Rule::COUPON_TYPE_NO_COUPON)->setSimpleAction(Rule::BY_PERCENT_ACTION)
        ->setDiscountAmount(20)->setSortOrder(0);
    $rule->getConditions()->setAggregator('all')->setValue(1);
    $rule->getActions()->setAggregator('all')->setValue(1);
    $om->get(RuleResource::class)->save($rule);

    $quote = $newQuote();
    $carts->save($collect($quote));
    $cartId = (int)$quote->getId();
    $paidItem = $quote->getAllVisibleItems()[0];
    $paidSubtotal = (float)$paidItem->getBaseRowTotal();
    $paidDiscount = (float)$paidItem->getBaseDiscountAmount();
    $shipping = (float)$quote->getShippingAddress()->getBaseShippingAmount();
    $baseline = (float)$quote->getBaseGrandTotal();
    $check($near($paidDiscount, round($paidSubtotal * 0.2, 2)) && $paidSubtotal - $paidDiscount > 3.0 && $shipping > 0
        && $near($quote->getShippingAddress()->getBaseTaxAmount(), 0.0)
        && $near($baseline, $paidSubtotal - $paidDiscount + $shipping)
        && $quote->getBaseCurrencyCode() === $quote->getQuoteCurrencyCode(),
        'Use a tax-free flat-rate store, matching currencies and a paid fixture with more than 3 after its 20% discount.');

    $id = $repo->save([
        'enabled' => 1, 'store_ids' => [$storeId], 'priority' => 0, 'stop' => 1, 'name' => 'Offline free reward',
        'gift_skus' => [$gift], 'include_skus' => [$paid], 'trigger' => 'cart', 'mode' => 'auto', 'price_type' => 'free',
        'units' => 2, 'cap' => 2, 'free_shipping' => 1, 'budget' => $retail, 'order_cap' => 1, 'min_margin' => 10,
    ]);
    $assertQuote = static function (Quote $quote, bool $discount) use (
        $check, $near, $giftItems, $id, $retail, $row, $taxClass, $paidSubtotal, $paidDiscount, $shipping, $baseline
    ): void {
        $reward = $giftItems($quote);
        $check(count($reward) === 1 && count($quote->getAllVisibleItems()) === 2, 'Exactly one eligible reward line is present.');
        $reward = $reward[0];
        $amount = $discount ? $retail : 0.0;
        $expectedRow = $discount ? $row : 0.0;
        $check(!$taxClass || !$discount || $near($reward->getTaxPercent(), 20.0), 'The reward must use the 20% fixture rate.');
        $check((int)$reward->getData('kramkit_gift_id') === $id && $near($reward->getQty(), 1.0)
            && $near($reward->getBaseRowTotal(), $expectedRow) && $near($reward->getBaseDiscountAmount(), $amount)
            && $near($reward->getRowTotal(), $expectedRow) && $near($reward->getDiscountAmount(), $amount)
            && $near($reward->getBaseTaxAmount(), 0.0), 'The free representation charges zero with the expected line amounts.');
        $label = (string)__('Free gift · 100% off');
        $check(str_contains((string)$quote->getShippingAddress()->getDiscountDescription(), $label) === $discount
            && ((float)$reward->getDiscountPercent() === 100.0) === $discount, 'The discount caption and percentage follow the display mode.');
        if ($discount) {
            $breakdown = $reward->getExtensionAttributes()->getDiscounts();
            $check(count($breakdown) === 1 && $breakdown[0]->getRuleLabel() === $label
                && $near($breakdown[0]->getDiscountData()->getAmount(), $retail), 'Expose one full discount in cart API details.');
        }
        $ordinary = array_values(array_filter($quote->getAllVisibleItems(), static fn ($item) => $item !== $reward))[0];
        $check(!$ordinary->hasCustomPrice() && $near($ordinary->getBaseRowTotal(), $paidSubtotal)
            && $near($ordinary->getBaseDiscountAmount(), $paidDiscount), 'The original cart rule still discounts the paid line once.');
        $address = $quote->getShippingAddress();
        $check($near($quote->getBaseSubtotal(), $paidSubtotal + $expectedRow)
            && $near($address->getBaseDiscountAmount(), -$paidDiscount - $amount)
            && $near($address->getBaseShippingAmount(), $shipping)
            && $near($quote->getBaseGrandTotal(), $baseline), 'The subtotal, discount, shipping and payable total reconcile.');
    };

    $assertQuote($collect($quote), false);
    $repo->save(['free_representation' => 'discount'] + $repo->get($id));
    for ($i = 0; $i < 3; $i++) {
        $assertQuote($collect($quote), true);
    }
    $repo->save(['free_representation' => 'zero'] + $repo->get($id));
    $assertQuote($collect($quote), false);
    $repo->save(['free_representation' => 'discount', 'min_margin' => 100] + $repo->get($id));
    $collect($quote);
    $check(!$giftItems($quote) && $near($quote->getBaseGrandTotal(), $baseline),
        'A 100% margin requirement treats the fully discounted reward as zero revenue.');
    $repo->save(['min_margin' => 10] + $repo->get($id));
    $assertQuote($collect($quote), true);
    $carts->save($quote);
    $quote = $om->create(Quote::class)->setStore($store)->load($cartId);
    $check((int)$quote->getId() === $cartId, 'Reload the persisted quote.');
    $assertQuote($collect($quote), true);
    $offer = array_column($api->offers($quote), null, 'id')[$id] ?? [];
    $check(($offer['selected'] ?? null) === [$gift => 1] && !empty($offer['options'][0]['free']),
        'The shopper offer remains free and budget permits just one unit.');

    $order = $manager->submit($quote);
    $orderId = (int)$order->getId();
    $check($orderId > 0 && !$order->getCanSendNewEmailFlag() && $order->getPayment()->getMethod() === 'checkmo',
        'Place the order with offline payment and order email disabled.');
    $orderRewards = array_values(array_filter($order->getAllItems(), static fn ($item) => (int)$item->getData('kramkit_gift_id') === $id));
    $check(count($orderRewards) === 1 && $near($orderRewards[0]->getBaseRowTotal(), $row)
        && $near($orderRewards[0]->getBaseDiscountAmount(), $retail), 'The order reward retains its 100% discount.');
    $pricing = $om->get(KramKit\FreeGift\Model\FullDiscount::class);
    $source = $giftItems($quote)[0];
    $check($pricing->matches($source, $orderRewards[0], true)
        && !$pricing->matches($source, (clone $orderRewards[0])->setBaseDiscountAmount($retail - 0.01), true)
        && !$pricing->matches($source, (clone $orderRewards[0])->setDiscountAmount($retail + 0.01), true)
        && !$pricing->matches($source, (clone $orderRewards[0])->setDiscountPercent(99), true),
        'Reject inconsistent discount amounts and percentages on submission.');
    $rewardOrderItemId = (int)$orderRewards[0]->getId();
    $assertSalesTotals = static function ($sale) use ($check, $near, $paidSubtotal, $paidDiscount, $retail, $row, $shipping, $baseline): void {
        $check($near($sale->getBaseSubtotal(), $paidSubtotal + $row)
            && $near($sale->getBaseDiscountAmount(), -$paidDiscount - $retail)
            && $near($sale->getBaseShippingAmount(), $shipping)
            && $near($sale->getBaseTaxAmount(), 0.0)
            && $near($sale->getBaseGrandTotal(), $baseline) && $near($sale->getGrandTotal(), $baseline),
            'The sale retains the same gross subtotal, discounts, shipping, tax and net amount.');
    };
    $assertSalesTotals($order);
    $metric = $repo->metrics()[$id] ?? [];
    $check((int)($metric['orders'] ?? 0) === 1 && (int)($metric['units'] ?? 0) === 1 && (int)($metric['claimed'] ?? 0) === 1
        && $near($metric['savings'] ?? null, $retail) && $near($metric['committed'] ?? null, $retail)
        && isset($metric['revenue']) && $near($metric['revenue'], 0.0) && $near($metric['cost'] ?? null, 1.0)
        && $near($metric['profit'] ?? null, $paidSubtotal - $paidDiscount - 2.0),
        'Report full savings, zero reward revenue, its cost and the discounted order margin.');
    $repo->save(['order_cap' => 0] + $repo->get($id));
    $check(!isset(array_column($api->offers($newQuote()), null, 'id')[$id]), 'The full discount exhausts the campaign budget.');
    $repo->save(['order_cap' => 1, 'budget' => 0] + $repo->get($id));
    $check(!isset(array_column($api->offers($newQuote()), null, 'id')[$id]), 'The discounted order counts toward the order cap.');

    $salesReward = static fn ($sale): array => array_values(array_filter(
        $sale->getAllItems(), static fn ($item) => (int)$item->getOrderItemId() === $rewardOrderItemId
    ));
    $invoice = $om->get(InvoiceService::class)->prepareInvoice($order);
    $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE)->register();
    $om->get(InvoiceRepositoryInterface::class)->save($invoice);
    $om->get(OrderRepositoryInterface::class)->save($order);
    $invoiceId = (int)$invoice->getId();
    $assertSalesTotals($invoice);
    $check($invoiceId > 0 && $near($invoice->getTotalQty(), 2.0) && $near($order->getBaseTotalPaid(), $baseline),
        'Register the full invoice with offline capture.');
    $invoiceRewards = $salesReward($invoice);
    $check(count($invoiceRewards) === 1 && $near($invoiceRewards[0]->getBaseRowTotal(), $row)
        && $near($invoiceRewards[0]->getBaseDiscountAmount(), $retail), 'The invoice preserves the fully discounted reward line.');

    $creditmemo = $om->get(CreditmemoFactory::class)->createByOrder($order);
    $creditmemo = $om->get(CreditmemoService::class)->refund($creditmemo, true);
    $creditmemoId = (int)$creditmemo->getId();
    $assertSalesTotals($creditmemo);
    $memoRewards = $salesReward($creditmemo);
    $check($creditmemoId > 0 && $near($creditmemo->getTotalQty(), 2.0)
        && count($memoRewards) === 1 && $near($memoRewards[0]->getBaseRowTotal(), $row)
        && $near($memoRewards[0]->getBaseDiscountAmount(), $retail)
        && $near($creditmemo->getOrder()->getBaseTotalRefunded(), $baseline),
        'The offline credit memo refunds only the net amount paid.');
    $ruleId = (int)$rule->getId();
} finally {
    $db->rollBack();
}

foreach ([
    ['quote', 'entity_id', $cartId],
    ['sales_order', 'entity_id', $orderId],
    ['sales_invoice', 'entity_id', $invoiceId],
    ['sales_creditmemo', 'entity_id', $creditmemoId],
    ['kramkit_gift_campaign', 'id', $id],
    ['salesrule', 'rule_id', $ruleId],
] as [$table, $key, $value]) {
    $query = $db->select()->from($resource->getTableName($table), $key)->where($key . ' = ?', $value);
    $check(!$db->fetchOne($query), 'An offline discount test record survived rollback.');
}
if ($taxClass) {
    $query = $db->select()->from($resource->getTableName('tax_class'), 'class_id')->where('class_id = ?', $taxClass);
    $check(!$db->fetchOne($query), 'The isolated tax class survived rollback.');
    echo "Gift tax rate and net paid amount verified.\n";
}
echo "Offline free reward discount, invoice, credit memo, reporting and rollback verified.\n";
