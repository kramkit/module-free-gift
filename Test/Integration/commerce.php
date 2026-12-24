<?php

declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\GiftCard;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\OfflinePayments\Model\Checkmo;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Magento\Sales\Api\Data\OrderInterfaceFactory;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

final class CommerceTestFailure extends RuntimeException
{
}

function commerceCheck(bool $valid, string $message): void
{
    if (!$valid) {
        throw new CommerceTestFailure($message);
    }
}

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
$phase = 'prerequisite check';
$status = 1;
$message = 'Commerce test did not complete.';
ob_start();

try {
    $mode = $argv[1] ?? '--check';
    commerceCheck($argc <= 2 && in_array($mode, ['--check', '--run'], true), 'Use --check or --run.');
    $path = getenv('KRAMKIT_MAGENTO_ROOT');
    $root = $path ? realpath($path) : false;
    commerceCheck($root !== false && is_file($root . '/app/etc/config.php')
        && is_file($root . '/app/bootstrap.php'), 'Set KRAMKIT_MAGENTO_ROOT to an installed local Magento root.');

    $modules = (require $root . '/app/etc/config.php')['modules'] ?? [];
    $nativePackages = [
        'Magento_GiftCard' => 'module-gift-card',
        'Magento_GiftCardAccount' => 'module-gift-card-account'
    ];
    $nativeReady = true;
    foreach ($nativePackages as $module => $package) {
        if (empty($modules[$module]) || !is_file($root . '/vendor/magento/' . $package . '/etc/module.xml')) {
            $nativeReady = false;
        }
    }

    if (!$nativeReady) {
        $message = 'SKIP (77): Native Adobe Commerce Gift Card and Gift Card Account modules must be installed and enabled.';
        $status = 77;
    } else {
        commerceCheck(!empty($modules['KramKit_FreeGift']) && !empty($modules['Magento_OfflinePayments']),
            'Enable KramKit Free Gift and Magento Offline Payments on the disposable Commerce installation.');
        if ($mode === '--check') {
            $message = 'Native module prerequisites found. No Magento bootstrapping or database access performed.';
            $status = 0;
        } else {
            commerceRun($root, $phase);
            $message = 'Native Commerce order, invoice, linked gift card balance, and rollback verified.';
            $status = 0;
        }
    }
} catch (CommerceTestFailure $error) {
    $message = $error->getMessage();
} catch (Throwable $error) {
    $message = 'Magento failed during ' . $phase . ' (' . $error::class . ').';
} finally {
    ob_end_clean();
}
fwrite($status === 0 ? STDOUT : STDERR, $message . PHP_EOL);
exit($status);

function commerceRun(string $root, string &$phase): void
{
    commerceCheck(getenv('KRAMKIT_TEST_DB') === 'disposable'
        && getenv('KRAMKIT_OFFLINE_CHECKOUT') === 'isolated'
        && getenv('KRAMKIT_NO_DELIVERY') === 'blocked',
        'Use --run only on a disposable local Commerce installation with outbound traffic and delivery blocked.');
    $storeId = filter_var(getenv('KRAMKIT_STORE'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $customerId = filter_var(getenv('KRAMKIT_CUSTOMER_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $denomination = filter_var(getenv('KRAMKIT_CARD_AMOUNT'), FILTER_VALIDATE_FLOAT);
    $paidSku = getenv('KRAMKIT_PAID_SKU');
    $giftSku = getenv('KRAMKIT_GIFT_SKU');
    commerceCheck($storeId !== false && $customerId !== false && $denomination !== false
        && is_finite($denomination) && $denomination > 0 && $paidSku && $giftSku && $paidSku !== $giftSku,
        'Provide KRAMKIT_STORE, KRAMKIT_CUSTOMER_ID, KRAMKIT_CARD_AMOUNT and two different fixture SKUs.');

    $phase = 'local Commerce bootstrap';
    require $root . '/app/bootstrap.php';
    $om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    $om->get(State::class)->setAreaCode('frontend');
    $resource = $om->get(ResourceConnection::class);
    $db = $resource->getConnection();
    $connection = $db->getConfig();
    $host = (string)($connection['host'] ?? '');
    commerceCheck((!empty($connection['unix_socket']) || $host === '::1'
        || preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?\z/', $host))
        && $db === $resource->getConnection('sales') && $db === $resource->getConnection('checkout'),
        'Use one shared local database connection for Magento, sales and checkout.');

    $om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
    $stores = $om->get(StoreManagerInterface::class);
    $stores->setCurrentStore($storeId);
    $store = $stores->getStore();
    $websiteId = (int)$store->getWebsiteId();
    $currency = $store->getBaseCurrencyCode();
    commerceCheck($websiteId > 0 && $store->getIsActive() && $currency === $store->getCurrentCurrencyCode(),
        'Use an active store view with its current currency equal to its base currency.');

    $phase = 'mail and fixture prerequisites';
    $scope = $om->get(ScopeConfigInterface::class);
    $queryLog = $om->get(DeploymentConfig::class)->get('db_logger/output');
    commerceCheck(in_array($queryLog, [null, 'disabled'], true), 'Turn off Magento database query logging for the fixture.');
    commerceCheck($scope->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)
        && !$scope->isSetFlag('sales_email/order/enabled', ScopeInterface::SCOPE_STORE, $storeId)
        && !$scope->isSetFlag('sales_email/invoice/enabled', ScopeInterface::SCOPE_STORE, $storeId)
        && $scope->isSetFlag('payment/checkmo/active', ScopeInterface::SCOPE_STORE, $storeId),
        'Disable all email communications and order and invoice notifications, and enable native Check / Money order.');

    $customer = $om->get(CustomerRepositoryInterface::class)->getById($customerId);
    commerceCheck(str_ends_with(strtolower($customer->getEmail()), '.invalid')
        && $customer->getDefaultBilling(), 'Use a disposable customer fixture with a .invalid email and a default billing address.');
    $billing = $om->get(AddressRepositoryInterface::class)->getById($customer->getDefaultBilling());
    commerceCheck((int)$billing->getCustomerId() === $customerId, 'The fixture billing address must belong to the supplied customer.');

    $products = $om->get(ProductRepositoryInterface::class);
    $paid = $products->get($paidSku, false, $storeId);
    $gift = $products->get($giftSku, false, $storeId);
    $card = $om->get(GiftCard::class);
    $plan = $card->plan($gift, [
        'customer_id' => $customerId, 'website_id' => $websiteId, 'base_currency' => $currency,
        'quote_currency' => $currency, 'email' => $customer->getEmail(),
        'customer_name' => trim($customer->getFirstname() . ' ' . $customer->getLastname())
    ], $om->get(\KramKit\FreeGift\Model\Config::class)->cardAmount($storeId, $giftSku));
    $near = static fn ($value, float $expected): bool => is_numeric($value) && abs((float)$value - $expected) < 0.00005;
    commerceCheck($paid->getTypeId() === 'virtual' && $paid->isSalable() && !$paid->getRequiredOptions()
        && $paid->getFinalPrice(1) > 0 && $gift->getTypeId() === GiftCard::TYPE && $gift->isSalable()
        && $gift->getTypeInstance()->isVirtual($gift) && $plan !== null && $near($plan['price'], $denomination),
        'Supply an in-stock paid virtual product and an in-stock native virtual gift card with the expected fixed denomination.');

    $fullDiscount = getenv('KRAMKIT_FULL_DISCOUNT') === '1';
    $expectedValue = $fullDiscount ? $denomination : 0.0;
    $freeRow = static fn ($item): bool => $near($item->getBaseRowTotal(), $expectedValue)
        && $near($item->getRowTotal(), $expectedValue)
        && $near($item->getBaseDiscountAmount(), $expectedValue)
        && $near($item->getDiscountAmount(), $expectedValue)
        && $near($item->getBaseTaxAmount(), 0.0);
    $phase = 'native storage prerequisites';
    $native = $om->create('Magento\GiftCardAccount\Model\Giftcardaccount')->getResource();
    $accountTable = $native->getMainTable();
    $accountKey = $native->getIdFieldName();
    $poolTable = $resource->getTableName('magento_giftcardaccount_pool');
    commerceCheck($native->getConnection() === $db, 'The native gift card account must use the shared connection.');
    $tracked = [$accountTable => $accountKey];
    foreach ([
        'quote' => 'entity_id', 'quote_item' => 'item_id', 'kramkit_gift_campaign' => 'id',
        'sales_order' => 'entity_id', 'sales_order_item' => 'item_id', 'sales_invoice' => 'entity_id',
        'sales_invoice_item' => 'entity_id', 'inventory_reservation' => 'reservation_id'
    ] as $table => $column) {
        $tracked[$resource->getTableName($table)] = $column;
    }
    $tables = [...array_keys($tracked), $poolTable];
    $engine = $db->fetchPairs(
        'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
        . implode(', ', array_fill(0, count($tables), '?')) . ')',
        $tables
    );
    foreach ($tables as $table) {
        commerceCheck(strtolower((string)($engine[$table] ?? '')) === 'innodb',
            'Check that all test tables and the native code pool use transactional storage.');
    }
    $accountColumns = $db->describeTable($accountTable);
    commerceCheck(isset($accountColumns[$accountKey], $accountColumns['code'], $accountColumns['balance'],
        $accountColumns['website_id']) && isset($db->describeTable($poolTable)['status']),
        'The installed native account or code-pool schema cannot be verified by this fixture.');
    $pool = static fn (): array => $db->fetchPairs(
        $db->select()->from($poolTable, ['status', 'count' => 'COUNT(*)'])->group('status')->order('status')
    );
    $baselinePool = $pool();
    commerceCheck((bool)$baselinePool, 'Generate a disposable native gift card code pool in advance.');
    $highest = static fn (string $table, string $column): int => (int)$db->fetchOne(
        $db->select()->from($table, 'MAX(' . $db->quoteIdentifier($column) . ')')
    );
    $floors = [];
    foreach ($tracked as $table => $column) {
        $floors[$table] = $highest($table, $column);
    }
    $pdo = $db->getConnection();
    commerceCheck($pdo instanceof PDO && !$pdo->inTransaction() && $db->getTransactionLevel() === 0,
        'Start with an idle local database connection.');

    $withinRollback = static function () use ($db, $pdo): void {
        commerceCheck($db->getTransactionLevel() === 1 && $pdo->inTransaction(),
            'Magento left the test transaction. Discard the disposable test database.');
    };
    $repo = $om->get(CampaignRepository::class);
    $carts = $om->get(CartRepositoryInterface::class);
    $orderFactory = new class ($om) extends OrderInterfaceFactory {
        public function create(array $data = [])
        {
            return parent::create($data)->setCanSendNewEmailFlag(false);
        }
    };
    $manager = $om->create(QuoteManagement::class, ['orderFactory' => $orderFactory]);

    $db->beginTransaction();
    try {
        $phase = 'reward campaign and customer quote';
        $campaignId = $repo->save([
            'enabled' => 1, 'priority' => 0, 'stop' => 1, 'name' => 'Commerce native gift card test',
            'store_ids' => [$storeId], 'group_ids' => [$customer->getGroupId()], 'include_skus' => [$paidSku],
            'gift_skus' => [$giftSku], 'mode' => 'auto', 'price_type' => 'free', 'units' => 1, 'cap' => 1,
            'free_representation' => $fullDiscount ? 'discount' : 'zero'
        ]);
        $quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)
            ->setCustomer($customer)->setCustomerIsGuest(false)->setCheckoutMethod('customer');
        commerceCheck($quote->addProduct(clone $paid, 1) instanceof Quote\Item, 'The paid fixture could not be added.');
        $quote->getBillingAddress()->importCustomerAddressData($billing)->setEmail($customer->getEmail())
            ->setCustomerId($customerId)->setCustomerAddressId((int)$billing->getId())->setSaveInAddressBook(0);
        $quote->getPayment()->setMethod('checkmo');
        $method = $quote->getPayment()->getMethodInstance();
        commerceCheck($method instanceof Checkmo && !$method->isGateway() && !$method->canCapture(),
            'Only native offline Check / Money order with capture unavailable is permitted.');
        $carts->save($quote->collectTotals());
        $withinRollback();

        $quote = $carts->getActive((int)$quote->getId());
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $rewards = array_values(array_filter($quote->getAllVisibleItems(), static fn ($item) =>
            (int)$item->getData('kramkit_gift_id') === $campaignId));
        commerceCheck($quote->isVirtual() && (int)$quote->getCustomerId() === $customerId
            && $quote->getQuoteCurrencyCode() === $currency && count($rewards) === 1
            && $rewards[0]->getSku() === $giftSku && $near($rewards[0]->getQty(), 1)
            && $freeRow($rewards[0]) && $card->matches($rewards[0], $plan),
            'The customer quote must contain the module’s free gift card with the expected native buy request.');

        $phase = 'native order placement';
        $order = $manager->submit($quote);
        $withinRollback();
        commerceCheck($order && (int)$order->getEntityId() > 0 && (int)$order->getCustomerId() === $customerId
            && $order->getBaseCurrencyCode() === $currency && $order->getOrderCurrencyCode() === $currency
            && $order->getPayment()->getMethod() === 'checkmo' && !$order->getCanSendNewEmailFlag(),
            'Native order placement did not preserve the customer and offline checkout settings.');
        $orderId = (int)$order->getEntityId();
        $lines = array_values(array_filter($order->getAllVisibleItems(), static fn ($item) =>
            (int)$item->getData('kramkit_gift_id') === $campaignId));
        commerceCheck(count($lines) === 1 && $lines[0]->getProductType() === GiftCard::TYPE
            && $lines[0]->getSku() === $giftSku && $near($lines[0]->getQtyOrdered(), 1)
            && $freeRow($lines[0]) && (!$fullDiscount || $near($lines[0]->getDiscountPercent(), 100)), 'The order must contain the attributed free gift card.');
        $itemId = (int)$lines[0]->getItemId();
        $readIssuedCodes = static function () use ($db, $resource, $om, $itemId, $orderId): mixed {
            $raw = $db->fetchOne($db->select()->from($resource->getTableName('sales_order_item'), 'product_options')
                ->where('item_id = ?', $itemId)->where('order_id = ?', $orderId));
            $options = $raw ? $om->get(Json::class)->unserialize($raw) : [];
            return $options['giftcard_created_codes'] ?? null;
        };
        $orderCodes = $readIssuedCodes();
        commerceCheck($orderCodes === null || (is_array($orderCodes) && count($orderCodes) <= 1),
            'Unexpected native issuance evidence at order placement.');

        $phase = 'native invoice creation';
        $invoiceId = (int)$om->get(InvoiceOrderInterface::class)->execute($orderId, false, [], false, false);
        $withinRollback();
        $invoice = $om->get(InvoiceRepositoryInterface::class)->get($invoiceId);
        $invoicedGift = [];
        foreach ($invoice->getItems() as $item) {
            if ((int)$item->getOrderItemId() === $itemId) {
                $invoicedGift[] = $item;
            }
        }
        commerceCheck($invoiceId > 0 && (int)$invoice->getOrderId() === $orderId
            && (int)$invoice->getState() === Invoice::STATE_PAID && count($invoicedGift) === 1
            && $near($invoicedGift[0]->getQty(), 1) && $freeRow($invoicedGift[0]), 'The native offline invoice must include the attributed reward.');

        $phase = 'native gift-card issuance evidence';
        $rawOptions = $db->fetchOne($db->select()->from($resource->getTableName('sales_order_item'), 'product_options')
            ->where('item_id = ?', $itemId)->where('order_id = ?', $orderId));
        $options = $rawOptions ? $om->get(Json::class)->unserialize($rawOptions) : [];
        $codes = $options['giftcard_created_codes'] ?? null;
        $code = is_array($codes) && count($codes) === 1 ? reset($codes) : null;
        commerceCheck(is_string($code) && $code !== '',
            'No verifiable native code is linked to the persisted reward item before rollback. Issuance may require a commit.');
        if (is_array($orderCodes) && count($orderCodes) === 1) {
            $orderCode = reset($orderCodes);
            commerceCheck(is_string($orderCode) && hash_equals($orderCode, $code),
                'The native code linked at order placement changed after invoicing.');
        }
        commerceCheck(($options['giftcard_sender_email'] ?? null) === $customer->getEmail()
            && ($options['giftcard_recipient_email'] ?? null) === $customer->getEmail()
            && $near($options['info_buyRequest']['giftcard_amount'] ?? null, $denomination),
            'The persisted native order item must preserve the fixture customer and gift card denomination.');
        $accounts = $db->fetchAll($db->select()->from($accountTable, [$accountKey, 'code', 'balance', 'website_id'])
            ->where($db->quoteIdentifier($accountKey) . ' > ?', $floors[$accountTable])->limit(2));
        commerceCheck(count($accounts) === 1 && hash_equals((string)$accounts[0]['code'], $code)
            && (int)$accounts[0]['website_id'] === $websiteId && $near($accounts[0]['balance'], $denomination),
            'A new native gift card account with the matching code, website and denomination could not be verified.');
    } finally {
        $runPhase = $phase;
        $phase = 'test rollback';
        while ($db->getTransactionLevel() > 0) {
            $db->rollBack();
        }
        commerceCheck(!$pdo->inTransaction(), 'The test transaction remained open.');
        foreach ($tracked as $table => $column) {
            commerceCheck($highest($table, $column) === $floors[$table],
                'A test record survived rollback. Discard the disposable test database.');
        }
        commerceCheck($pool() === $baselinePool, 'Native code-pool status changed outside rollback. Discard the disposable test database.');
        $phase = $runPhase;
    }
}
