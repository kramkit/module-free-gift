<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;

/** Builds only the condition inputs requested by active campaigns. */
class Audience
{
    public function __construct(
        private readonly Conditions $conditions,
        private readonly EavConfig $eav,
        private readonly CollectionFactory $products,
        private readonly ResourceConnection $resources
    ) {}

    public function validate(array $conditions): array
    {
        $normalized = $this->conditions->normalize($conditions);
        foreach ($normalized['groups'] ?? [] as $group) {
            foreach ($group['rules'] as $rule) {
                if ($rule['field'] !== 'attribute') {
                    continue;
                }
                $attribute = $this->eav->getAttribute('catalog_product', $rule['attribute']);
                if (!$attribute->getId() || !(bool)$attribute->getIsUserDefined() || !(bool)$attribute->getIsVisible()
                    || !in_array($attribute->getFrontendInput(), ['select', 'multiselect', 'boolean', 'text'], true)
                    || !in_array($attribute->getBackendType(), ['int', 'varchar', 'text'], true)) {
                    throw new LocalizedException(__('This product attribute cannot be used in gift conditions.'));
                }
            }
        }
        return $normalized;
    }

    public function context(Quote $quote, array $campaigns, array $context, bool $validated = false): array
    {
        $needed = $attributes = [];
        foreach ($campaigns as $campaign) {
            $conditions = $campaign['conditions'] ?? [];
            if (!$validated) {
                $conditions = $this->validate($conditions);
            }
            foreach ($conditions['groups'] ?? [] as $group) {
                foreach ($group['rules'] as $rule) {
                    $needed[$rule['field']] = true;
                    if ($rule['field'] === 'attribute') {
                        $attributes[$rule['attribute']] = true;
                    }
                }
            }
        }
        $lines = $context['lines'] ?? [];
        $skus = $categories = $ids = $distinct = [];
        $quantity = 0.0;
        $subtotal = 0.0;
        foreach ($lines as $line) {
            $qty = (float)($line['qty'] ?? 0);
            $price = (float)($line['price'] ?? 0);
            if ($qty <= 0 || !is_finite($qty) || $price < 0 || !is_finite($price)) { continue; }
            if (!empty($line['sku'])) { $distinct[] = (string)$line['sku']; }
            $quantity += $qty;
            $subtotal += $qty * $price;
            foreach (['sku', 'parent_sku'] as $key) {
                if (!empty($line[$key])) { $skus[] = (string)$line[$key]; }
            }
            foreach ($line['category_ids'] ?? [] as $id) { $categories[] = (string)$id; }
            foreach (['product_id', 'variant_id'] as $key) {
                if (!empty($line[$key])) { $ids[] = (int)$line[$key]; }
            }
        }
        $skuValues = array_values(array_unique($skus));
        if (isset($needed['subtotal'])) { $context['subtotal'] = rtrim(rtrim(number_format($subtotal, 8, '.', ''), '0'), '.') ?: '0'; }
        if (isset($needed['quantity'])) { $context['quantity'] = rtrim(rtrim(number_format($quantity, 8, '.', ''), '0'), '.') ?: '0'; }
        if (isset($needed['distinct'])) {
            $context['distinct'] = (string)count(array_unique($distinct));
        }
        if (isset($needed['skus'])) { $context['skus'] = $skuValues; }
        if (isset($needed['categories'])) { $context['categories'] = array_values(array_unique($categories)); }
        if (isset($needed['countries']) && !empty($context['country'])) { $context['countries'] = [(string)$context['country']]; }
        if ($attributes) {
            $context['attributes'] = array_fill_keys(array_keys($attributes), []);
            $collection = $this->products->create()->setStoreId((int)$quote->getStoreId())
                ->addAttributeToSelect(array_keys($attributes))->addIdFilter(array_values(array_unique($ids)));
            foreach ($collection as $product) {
                foreach ($attributes as $code => $_) {
                    $value = $product->getData($code);
                    if ($value === null || $value === '') { continue; }
                    $context['attributes'][$code] = array_merge($context['attributes'][$code] ?? [], explode(',', (string)$value));
                }
            }
        }
        $customerId = (int)$quote->getCustomerId();
        if (!$customerId || $quote->getCustomerIsGuest()) {
            foreach (['orders', 'spend', 'days_since_order', 'account_days', 'purchased_skus', 'purchased_categories'] as $field) { unset($context[$field]); }
            return $context;
        }
        if (isset($needed['account_days'])) {
            $db = $this->resources->getConnection();
            $created = $db->fetchOne($db->select()->from($this->resources->getTableName('customer_entity'), 'created_at')
                ->where('entity_id = ?', $customerId));
            if ($created && strtotime((string)$created . ' UTC') !== false) {
                $context['account_days'] = (string)max(0, (int)floor((time() - strtotime((string)$created . ' UTC')) / 86400));
            }
        }
        if (array_intersect_key($needed, array_flip(['orders', 'spend', 'days_since_order', 'purchased_skus', 'purchased_categories']))) {
            $this->history($quote, $customerId, $needed, $context);
        }
        return $context;
    }

    private function history(Quote $quote, int $customerId, array $needed, array &$context): void
    {
        $db = $this->resources->getConnection('sales');
        $orders = $this->resources->getTableName('sales_order', 'sales');
        $items = $this->resources->getTableName('sales_order_item', 'sales');
        $storeIds = $quote->getStore()->getWebsite()->getStoreIds();
        $base = $db->select()->from($orders, [])->where('customer_id = ?', $customerId)
            ->where('store_id IN (?)', $storeIds)->where('state != ?', 'canceled');
        $columns = [];
        if (isset($needed['orders'])) { $columns['order_count'] = new \Zend_Db_Expr('COUNT(*)'); }
        if (isset($needed['days_since_order'])) { $columns['latest'] = new \Zend_Db_Expr('MAX(created_at)'); }
        if (isset($needed['spend'])) {
            $currency = $db->quote((string)$quote->getStore()->getBaseCurrencyCode());
            $columns['total'] = new \Zend_Db_Expr("COALESCE(SUM(CASE WHEN base_currency_code = $currency THEN COALESCE(base_grand_total, 0) - COALESCE(base_total_refunded, 0) ELSE 0 END), 0)");
        }
        if ($columns) {
            $row = $db->fetchRow((clone $base)->columns($columns));
            if (isset($needed['orders'])) { $context['orders'] = (string)$row['order_count']; }
            if (isset($needed['spend'])) { $context['spend'] = (string)$row['total']; }
            if (!empty($row['latest']) && strtotime((string)$row['latest'] . ' UTC') !== false) {
                $context['days_since_order'] = (string)max(0, (int)floor((time() - strtotime((string)$row['latest'] . ' UTC')) / 86400));
            }
        }
        if (!isset($needed['purchased_skus']) && !isset($needed['purchased_categories'])) { return; }
        $orderIds = (clone $base)->columns('entity_id');
        $rows = $db->fetchAll($db->select()->from($items, ['item_id', 'parent_item_id', 'sku', 'product_id', 'kramkit_gift_id'])
            ->where('order_id IN (?)', new \Zend_Db_Expr((string)$orderIds)));
        $rewards = [];
        foreach ($rows as $row) { if ($row['kramkit_gift_id']) { $rewards[(int)$row['item_id']] = true; } }
        do {
            $changed = false;
            foreach ($rows as $row) {
                if (isset($rewards[(int)$row['parent_item_id']]) && !isset($rewards[(int)$row['item_id']])) {
                    $rewards[(int)$row['item_id']] = true; $changed = true;
                }
            }
        } while ($changed);
        $skus = $ids = [];
        foreach ($rows as $row) {
            if ($row['kramkit_gift_id'] || isset($rewards[(int)$row['parent_item_id']])) { continue; }
            if ($row['sku'] !== null && $row['sku'] !== '') { $skus[] = (string)$row['sku']; }
            if ($row['product_id']) { $ids[] = (int)$row['product_id']; }
        }
        if (isset($needed['purchased_skus'])) { $context['purchased_skus'] = array_values(array_unique($skus)); }
        if (isset($needed['purchased_categories'])) {
            $categoryIds = [];
            if ($ids) {
                $catalog = $this->resources->getConnection();
                $categoryIds = $catalog->fetchCol($catalog->select()->distinct()->from($this->resources->getTableName('catalog_category_product'), 'category_id')
                    ->where('product_id IN (?)', array_values(array_unique($ids))));
            }
            $context['purchased_categories'] = array_map('strval', $categoryIds);
        }
    }
}
