<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Model\Quote;

/** Request-local, advisory ordering; never changes gift eligibility or selection. */
class Recommendations
{
    private ?Quote $quote = null;
    private array $cart = [];
    private array $history = [];
    private array $categories = [];

    public function __construct(private readonly ResourceConnection $resources) {}

    /** Prepare once per offers call, even when the quote object has been used before. */
    public function prepare(Quote $quote, array $offers): void
    {
        $this->quote = $quote;
        $this->cart = $this->history = $this->categories = [];
        $modes = [];
        $ids = [];
        foreach ($offers as $offer) {
            $mode = $offer['record']['recommendation'] ?? 'off';
            if (!in_array($mode, ['cart', 'history'], true)) { continue; }
            $modes[$mode] = true;
            foreach ($offer['inventory'] ?? [] as $entry) {
                foreach (['product', 'parent'] as $key) {
                    $id = (int)($entry[$key] ?? null)?->getId();
                    if ($id > 0) { $ids[$id] = true; }
                }
            }
        }
        if (!$modes) { return; }
        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item->getData('kramkit_gift_id') || (float)$item->getQty() <= 0) { continue; }
            $id = (int)$item->getProductId();
            if ($id > 0) { $this->cart[$id] = true; $ids[$id] = true; }
        }
        try {
            if (isset($modes['history']) && (int)$quote->getCustomerId() > 0 && !$quote->getCustomerIsGuest()) {
                $db = $this->resources->getConnection('sales');
                $orders = $this->resources->getTableName('sales_order', 'sales');
                $items = $this->resources->getTableName('sales_order_item', 'sales');
                $stores = $quote->getStore()->getWebsite()->getStoreIds();
                if ($stores) {
                    $select = $db->select()->from(['i' => $items], ['product_id'])
                        ->join(['o' => $orders], 'o.entity_id = i.order_id', [])
                        ->where('o.customer_id = ?', (int)$quote->getCustomerId())
                        ->where('o.store_id IN (?)', $stores)->where('o.state != ?', 'canceled')
                        ->where('i.parent_item_id IS NULL')->where('(i.kramkit_gift_id IS NULL OR i.kramkit_gift_id = 0)')
                        ->where('i.qty_ordered > COALESCE(i.qty_canceled,0) + COALESCE(i.qty_refunded,0)')->order('i.item_id DESC')->limit(500);
                    foreach ($db->fetchCol($select) as $id) {
                        $id = (int)$id;
                        if ($id > 0) { $this->history[$id] = true; $ids[$id] = true; }
                    }
                }
            }
            if ($ids) {
                $db = $this->resources->getConnection();
                $select = $db->select()->from($this->resources->getTableName('catalog_category_product'),
                    ['product_id', 'category_id'])->where('product_id IN (?)', array_keys($ids));
                foreach ($db->fetchAll($select) as $row) {
                    $this->categories[(int)$row['product_id']][(int)$row['category_id']] = true;
                }
            }
        } catch (\Exception $e) {
            // Recommendations are optional; leave the original choices usable on lookup failure.
            $this->cart = $this->history = $this->categories = [];
        }
    }

    public function rank(Quote $quote, array $offer, array $options): array
    {
        $mode = $offer['record']['recommendation'] ?? 'off';
        $source = $this->quote === $quote && in_array($mode, ['cart', 'history'], true) ? $this->cart : [];
        if ($this->quote === $quote && $mode === 'history') {
            $source += $this->history;
        }
        if (!$source) {
            return array_map(static fn (array $option): array => $option + [
                'recommended' => false, 'recommendation_reason' => ''
            ], $options);
        }
        $sourceCategories = [];
        foreach ($source as $id => $_) { $sourceCategories += $this->categories[$id] ?? []; }
        $ranked = [];
        foreach (array_values($options) as $index => $option) {
            $entry = $offer['inventory'][$option['sku'] ?? ''] ?? [];
            $score = 0;
            foreach (['product', 'parent'] as $key) {
                $id = (int)($entry[$key] ?? null)?->getId();
                if (!$id) { continue; }
                if (isset($source[$id])) { $score = 2; break; }
                if (array_intersect_key($sourceCategories, $this->categories[$id] ?? [])) { $score = 1; }
            }
            $option['recommended'] = false;
            $option['recommendation_reason'] = '';
            $ranked[] = ['score' => $score, 'index' => $index, 'option' => $option];
        }
        usort($ranked, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['index'] <=> $b['index']));
        if (!empty($ranked[0]['score'])) {
            $ranked[0]['option']['recommended'] = true;
            $ranked[0]['option']['recommendation_reason'] = (string)__('A match for your interests');
        }
        return array_column($ranked, 'option');
    }
}
