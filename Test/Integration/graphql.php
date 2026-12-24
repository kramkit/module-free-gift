<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\GraphQl\Query\Fields;
use Magento\Framework\GraphQl\Query\QueryParser;
use Magento\Framework\GraphQl\Query\QueryProcessor;
use Magento\Framework\GraphQl\Schema\SchemaGeneratorInterface;
use Magento\GraphQl\Model\Query\ContextFactoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable') {
    exit("Use a disposable Magento test database.\n");
}
require getenv('KRAMKIT_MAGENTO_ROOT') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('graphql');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('graphql'));
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)(getenv('KRAMKIT_STORE') ?: 1);
$stores->setCurrentStore($storeId);
$store = $stores->getStore();
$paid = getenv('KRAMKIT_PAID_SKU');
$gift = getenv('KRAMKIT_GIFT_SKU');
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
if (!$paid || !$gift || $gift === $paid || $db !== $resources->getConnection('checkout')) {
    throw new RuntimeException('Use one cart connection and two different simple product fixtures.');
}
$query = 'query Offers($id:String!) { kramkitGiftOffers(cart_id:$id) { id token eligible options { sku details full_discount free recommended recommendation_reason } banner { headline checkout palette } } }';
$mutation = 'mutation SelectReward($input:KramKitGiftChoiceInput!) {
    kramkitUpdateGiftChoice(input:$input) { id selected { sku quantity } } }';
$execute = static function (string $operation, array $variables, int $customerId) use ($om, $store, $query, $mutation): array {
    $actor = new class ($customerId) implements UserContextInterface {
        public function __construct(private readonly int $id) {}
        public function getUserId() { return $this->id; }
        public function getUserType() { return $this->id ? self::USER_TYPE_CUSTOMER : self::USER_TYPE_GUEST; }
    };
    $context = $om->get(ContextFactoryInterface::class)->create($actor);
    $context->getExtensionAttributes()->setStore($store);
    $document = $om->get(QueryParser::class)->parse($operation);
    // The request-local registry is shared by the operations in this CLI fixture.
    $om->get(Fields::class)->setQuery($query . "\n" . $mutation, $variables);
    $schema = $om->get(SchemaGeneratorInterface::class)->generate();
    return $om->get(QueryProcessor::class)->process($schema, $document, $context, $variables);
};
$db->beginTransaction();
try {
    $customers = $resources->getTableName('customer_entity');
    $db->insert($customers, ['website_id' => $store->getWebsiteId(), 'store_id' => $storeId, 'group_id' => 1,
        'firstname' => 'Jamie', 'lastname' => 'River', 'email' => 'cart-' . bin2hex(random_bytes(6)) . '@example.invalid']);
    $customer = (int)$db->lastInsertId($customers);
    $campaign = $om->get(CampaignRepository::class)->save(['name' => 'API reward', 'enabled' => 1,
        'banner' => ['enabled' => 1, 'headline' => 'A gift for you', 'palette' => 'ocean'],
        'gift_skus' => [$gift, $paid], 'recommendation' => 'cart', 'mode' => 'choose', 'free_representation' => 'discount', 'store_ids' => [$storeId], 'include_skus' => [$paid]]);
    foreach ([0, $customer] as $shopper) {
        $quote = $om->create(Quote::class)->setStore($store)->setIsActive(true)->setCustomerIsGuest(!$shopper);
        if ($shopper) {
            $quote->assignCustomer($om->get(Magento\Customer\Api\CustomerRepositoryInterface::class)->getById($shopper));
        }
        $quote->addProduct(clone $om->get(ProductRepositoryInterface::class)->get($paid, false, $storeId), 1);
        $om->get(CartRepositoryInterface::class)->save($quote->collectTotals());
        $mask = $om->create(QuoteIdMask::class)->setQuoteId($quote->getId())->save()->getMaskedId();
        $result = $execute($query, ['id' => $mask], $shopper);
        $offer = $result['data']['kramkitGiftOffers'][0] ?? [];
        if ((int)($offer['id'] ?? 0) !== $campaign || !$offer['eligible']
            || count($offer['options']) !== 2 || $offer['options'][0]['sku'] !== $paid
            || $offer['options'][1]['sku'] !== $gift || $offer['options'][1]['details'] !== ''
            || $offer['banner']['headline'] !== 'A gift for you' || $offer['banner']['checkout'] !== true
            || $offer['banner']['palette'] !== 'ocean' || $offer['options'][0]['recommended'] !== true
            || $offer['options'][0]['recommendation_reason'] === ''
            || $offer['options'][1]['recommended'] !== false || $offer['options'][1]['recommendation_reason'] !== ''
            || !$offer['options'][0]['full_discount'] || !$offer['options'][0]['free']) {
            throw new RuntimeException($result['errors'][0]['message'] ?? 'Unexpected offer query result.');
        }
        $input = ['cart_id' => $mask, 'campaign_id' => (string)$campaign, 'token' => $offer['token'],
            'action' => 'SAVE', 'items' => [['sku' => $gift, 'quantity' => 1]]];
        $saved = $execute($mutation, ['input' => $input], $shopper);
        $line = $saved['data']['kramkitUpdateGiftChoice'][0]['selected'][0] ?? [];
        if (($line['sku'] ?? '') !== $gift || $line['quantity'] !== 1) {
            throw new RuntimeException($saved['errors'][0]['message'] ?? 'The GraphQL selection was not returned.');
        }
        $other = $shopper ? 0 : $customer;
        $denied = $execute($query, ['id' => $mask], $other);
        if (($denied['errors'][0]['extensions']['category'] ?? '') !== 'graphql-authorization') {
            throw new RuntimeException('A different shopper context must be denied access.');
        }
        echo ($shopper ? 'Customer' : 'Guest') . " GraphQL query, selection and ownership verified.\n";
    }
} finally {
    $db->rollBack();
}
