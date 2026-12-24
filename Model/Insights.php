<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;

class Insights
{
    public function __construct(private readonly ResourceConnection $db, private readonly LoggerInterface $logger)
    {
    }

    /** One record per eligible quote and campaign. Selection is a monotone flag. */
    public function record(Quote $quote, array $offers): void
    {
        if (!$quote->getId() || !$quote->getIsActive()) {
            return;
        }
        $rows = [];
        foreach ($offers as $offer) {
            if ($offer['eligible']) {
                $rows[] = ['campaign_id' => $offer['id'], 'quote_id' => (int)$quote->getId(),
                    'chosen' => (int)!empty($offer['selected'])];
            }
        }
        if (!$rows) {
            return;
        }
        try {
            $this->db->getConnection()->insertOnDuplicate($this->db->getTableName('kramkit_gift_exposure'),
                $rows, ['chosen' => new \Zend_Db_Expr('GREATEST(chosen, VALUES(chosen))')]);
        } catch (\Exception $error) {
            $this->logger->warning('Gift reporting could not record an offer.', ['exception' => $error]);
        }
    }

    public function report(): array
    {
        $connection = $this->db->getConnection();
        $exposures = $this->db->getTableName('kramkit_gift_exposure');
        $events = $connection->fetchAssoc($connection->select()->from($exposures, [
            'id' => 'campaign_id', 'offered' => 'COUNT(*)', 'chosen' => 'SUM(chosen)'
        ])->group('campaign_id'));
        $result = $this->totals();
        $orders = $this->db->getTableName('sales_order', 'sales');
        $items = $this->db->getTableName('sales_order_item', 'sales');
        $details = [];
        if ($result && $connection === $this->db->getConnection('sales')) {
            // Sum each attributed order only once even when several reward SKUs were selected.
            $credited = $connection->select()->distinct()->from(['i' => $items],
                ['campaign_id' => 'kramkit_gift_id', 'order_id'])->where('i.kramkit_gift_id IS NOT NULL');
            $margins = $connection->select()->from(['g' => $credited], [
                'id' => 'campaign_id', 'converted' => 'COUNT(DISTINCT e.quote_id)',
                'profit' => "IF(SUM(IF(p.base_cost IS NULL OR p.product_type = 'bundle',1,0)),NULL,"
                    . "SUM(GREATEST(0, p.base_row_total - COALESCE(p.base_discount_amount,0)) - p.base_cost * p.qty_ordered))"
            ])->joinInner(['o' => $orders], 'g.order_id = o.entity_id', [])
                ->joinInner(['p' => $items], 'p.order_id = o.entity_id AND p.parent_item_id IS NULL', [])
                ->joinLeft(['e' => $exposures], 'e.campaign_id = g.campaign_id AND e.quote_id = o.quote_id', [])
                ->where('o.state <> ?', 'canceled')->group('g.campaign_id');
            $details = $connection->fetchAssoc($margins);
        }
        foreach ($result + $events as $id => $row) {
            $result[$id] = ($result[$id] ?? []) + ($events[$id] ?? []) + ($details[$id] ?? []) + [
                'orders' => 0, 'units' => 0, 'savings' => 0, 'revenue' => 0, 'currency' => '',
                'offered' => 0, 'chosen' => 0, 'converted' => 0, 'profit' => null, 'cost' => null,
                'committed' => 0, 'claimed' => 0
            ];
        }
        return $result;
    }

    /** Existing orders plus in-flight reservations. Use the same accounting before and at checkout. */
    public function totals(?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $sales = $this->db->getConnection('sales');
        // Dynamic bundles record the percentage on the parent and the amounts on the components.
        $net = 'IF(i.discount_percent = 100, 0, GREATEST(0, i.base_row_total - COALESCE(i.base_discount_amount, 0)))';
        $query = $sales->select()->from(['i' => $this->db->getTableName('sales_order_item', 'sales')], [
            'id' => 'kramkit_gift_id', 'orders' => 'COUNT(DISTINCT i.order_id)', 'units' => 'SUM(i.qty_ordered)',
            'revenue' => "SUM($net)",
            'savings' => "SUM(GREATEST(0, i.kramkit_gift_base_price * i.qty_ordered - $net))",
            'cost' => "IF(SUM(IF(i.base_cost IS NULL OR i.product_type = 'bundle',1,0)),NULL,SUM(i.base_cost * i.qty_ordered))",
            'currency' => "IF(COUNT(DISTINCT o.base_currency_code) = 1, MIN(o.base_currency_code), 'mixed')"
        ])->joinInner(['o' => $this->db->getTableName('sales_order', 'sales')], 'o.entity_id = i.order_id', [])
            ->where('i.kramkit_gift_id IS NOT NULL')->where('o.state <> ?', 'canceled')->group('i.kramkit_gift_id');
        $db = $this->db->getConnection();
        $holds = $db->select()->from($this->db->getTableName('kramkit_gift_hold'), [
            'id' => 'campaign_id', 'pending' => 'COUNT(*)', 'amount' => 'SUM(amount)',
            'currency' => "IF(COUNT(DISTINCT currency)=1,MIN(currency),'mixed')"
        ])->group('campaign_id');
        if ($ids !== null) {
            $query->where('i.kramkit_gift_id IN (?)', $ids);
            $holds->where('campaign_id IN (?)', $ids);
        }
        // Pending first, so a transfer from a hold to a committed order cannot disappear between reads.
        $pending = $db->fetchAssoc($holds);
        $orders = $sales->fetchAssoc($query);
        foreach ($orders + $pending as $id => $row) {
            $currency = $row['currency'];
            if (($pending[$id]['currency'] ?? $currency) !== $currency) {
                $currency = 'mixed';
            }
            $orders[$id] = array_replace($orders[$id] ?? [], [
                'currency' => $currency,
                'committed' => round((float)($orders[$id]['savings'] ?? 0) + (float)($pending[$id]['amount'] ?? 0), 4),
                'claimed' => (int)($orders[$id]['orders'] ?? 0) + (int)($pending[$id]['pending'] ?? 0)
            ]);
        }
        return $orders;
    }
}
