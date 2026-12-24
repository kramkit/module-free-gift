<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Model\Guardrails;
use KramKit\FreeGift\Model\Insights;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderManagementInterface;
use Psr\Log\LoggerInterface;

class ReserveBudget
{
    public function __construct(
        private readonly ResourceConnection $db,
        private readonly CampaignRepository $campaigns,
        private readonly Insights $insights,
        private readonly Guardrails $guardrails,
        private readonly LoggerInterface $logger
    ) {
    }

    public function aroundPlace(OrderManagementInterface $subject, callable $proceed, $order)
    {
        $amounts = [];
        $net = $cost = 0.0;
        foreach ($order->getAllItems() as $item) {
            if ($item->getParentItem() || $item->getParentItemId()) {
                continue;
            }
            $qty = (float)$item->getQtyOrdered();
            $id = (int)$item->getData('kramkit_gift_id');
            $revenue = $id && (float)$item->getDiscountPercent() === 100.0
                ? 0.0 : max(0.0, $item->getBaseRowTotal() - $item->getBaseDiscountAmount());
            $net += $revenue;
            $unitCost = $item->getBaseCost();
            $cost = $cost !== null && is_numeric($unitCost) && $unitCost >= 0 && $item->getProductType() !== 'bundle'
                ? $cost + $unitCost * $qty : null;
            if ($id) {
                $saving = $item->getData('kramkit_gift_base_price') * $qty - $revenue;
                $amounts[$id] = ($amounts[$id] ?? 0) + max(0.0, $saving);
            }
        }
        if (!$amounts) {
            return $proceed($order);
        }
        ksort($amounts);
        $db = $this->db->getConnection();
        $table = $this->db->getTableName('kramkit_gift_hold');
        $ids = array_keys($amounts);
        $store = (int)$order->getStoreId();
        $ref = (string)$order->getIncrementId();
        $currency = (string)$order->getBaseCurrencyCode();
        $revisions = (array)$order->getData('kramkit_gift_revisions');
        $message = __('Your gift offer changed. Review your cart and try again.');
        $holds = [];
        // Lock campaigns in the same order across checkouts. Release all row locks before invoking payment.
        $db->beginTransaction();
        try {
            $locked = $db->fetchPairs($db->select()->from($this->db->getTableName('kramkit_gift_campaign'),
                ['id', 'revision'])->where('id IN (?)', $ids)->where('enabled = 1')->order('id ASC')->forUpdate());
            $limited = [];
            foreach ($amounts as $id => $amount) {
                if (!isset($locked[$id]) || (int)$locked[$id] !== ($revisions[$id] ?? null)) {
                    throw new LocalizedException($message);
                }
                $campaign = $this->campaigns->get($id);
                if ($campaign['min_margin'] && !$this->guardrails->meetsMargin($net, $cost, $campaign['min_margin'])) {
                    throw new LocalizedException($message);
                }
                if ($campaign['budget'] || $campaign['order_cap']) {
                    $limited[$id] = $campaign;
                }
            }
            $totals = $this->insights->totals(array_keys($limited));
            foreach ($limited as $id => $campaign) {
                $amount = round($amounts[$id], 4);
                if ($ref === '' || !$this->guardrails->allows($campaign, $totals[$id] ?? [], $currency, $amount)) {
                    throw new LocalizedException($message);
                }
                $holds[] = ['campaign_id' => $id, 'store_id' => $store, 'increment_id' => $ref,
                    'amount' => $amount, 'currency' => $currency];
            }
            if ($holds) {
                $db->insertMultiple($table, $holds);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        try {
            return $proceed($order);
        } finally {
            if ($holds) {
                try {
                    $db->delete($table, ['campaign_id IN (?)' => array_column($holds, 'campaign_id'),
                        'store_id = ?' => $store, 'increment_id = ?' => $ref]);
                } catch (\Throwable $error) {
                    // A cleanup problem must never trigger a second payment.
                    $this->logger->critical('Check the gift reservation for order {order}.',
                        ['order' => $ref, 'exception' => $error]);
                }
            }
        }
    }
}
