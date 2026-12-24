<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;

class CampaignRepository
{
    private const TABLE = 'kramkit_gift_campaign';

    public function __construct(
        private readonly ResourceConnection $db,
        private readonly Json $json,
        private readonly CampaignInput $input,
        private readonly ProductRepositoryInterface $products,
        private readonly \Magento\Store\Model\StoreManagerInterface $stores,
        private readonly Audience $audience,
        private readonly Insights $insights
    ) {
    }

    public function all(bool $enabledOnly = false): array
    {
        $connection = $this->db->getConnection();
        $query = $connection->select()->from($this->db->getTableName(self::TABLE))->order(['priority ASC', 'id ASC']);
        if ($enabledOnly) {
            $query->where('enabled = ?', 1);
        }
        return array_map($this->decode(...), $connection->fetchAll($query));
    }

    public function get(int $id): array
    {
        $connection = $this->db->getConnection();
        $row = $connection->fetchRow($connection->select()->from($this->db->getTableName(self::TABLE))->where('id = ?', $id));
        if (!$row) {
            throw new NoSuchEntityException(__('This gift campaign no longer exists.'));
        }
        return $this->decode($row);
    }

    public function save(array $data): int
    {
        $settings = $this->input->normalize($data);
        $connection = $this->db->getConnection();
        $table = $this->db->getTableName(self::TABLE);
        $this->audience->validate($settings['conditions']);
        $settings['budget_currency'] = '';
        if ($settings['budget']) {
            $currencies = [];
            foreach ($settings['store_ids'] ?: array_keys($this->stores->getStores()) as $storeId) {
                $currencies[$this->stores->getStore($storeId)->getBaseCurrencyCode()] = true;
            }
            if (count($currencies) !== 1) {
                throw new LocalizedException(__('Select store views with one base currency for a savings budget.'));
            }
            $settings['budget_currency'] = (string)array_key_first($currencies);
        }
        if ($settings['enabled']) {
            foreach ($settings['gift_skus'] as $sku) {
                $product = $this->products->get($sku, false, 0);
                if ($product->getSku() !== $sku || !GiftCatalog::supports($product)) {
                    throw new LocalizedException(__('Check SKU %1. Use exact case and a supported product without required custom options.', $sku));
                }
            }
            if ($settings['rule_id'] && !$connection->fetchOne($connection->select()
                ->from($this->db->getTableName('salesrule'), ['rule_id'])->where('rule_id = ?', $settings['rule_id']))) {
                throw new LocalizedException(__('Select an existing cart price rule ID.'));
            }
        }
        $id = (int)($data['id'] ?? 0);
        $record = [
            'enabled' => $settings['enabled'],
            'priority' => $settings['priority'],
            'experiment' => $settings['experiment'] === '' ? null : $settings['experiment'],
            'variant' => $settings['experiment'] === '' ? null : $settings['variant'],
            'settings' => $this->json->serialize($settings)
        ];
        $ownTransaction = !$connection->getTransactionLevel();
        if ($ownTransaction) {
            $connection->beginTransaction();
        }
        try {
            if ($record['experiment'] !== null) {
                $partners = $connection->fetchAll($connection->select()->from($table)
                    ->where('experiment = ?', $record['experiment'])->where('id <> ?', $id)->forUpdate());
                foreach ($partners as $partner) {
                    if ($partner['variant'] === $record['variant']
                        || $this->decode($partner)['allocation'] !== $settings['allocation']) {
                        throw new LocalizedException(__('Use distinct variants and the same traffic split for both campaigns.'));
                    }
                }
            }
            if (!$id) {
                $connection->insert($table, $record);
                $id = (int)$connection->lastInsertId($table);
            } else {
                $previous = $this->get($id);
                if (($previous['experiment'] !== $settings['experiment'] || $previous['variant'] !== $settings['variant']
                    || $previous['allocation'] !== $settings['allocation'])
                    && $connection->fetchOne($connection->select()->from($this->db->getTableName('kramkit_gift_exposure'),
                        ['quote_id'])->where('campaign_id = ?', $id)->limit(1))) {
                    throw new LocalizedException(__('Duplicate this campaign to change an experiment that has recorded carts.'));
                }
                $revision = (int)($data['revision'] ?? 0);
                $record['revision'] = $revision + 1;
                $this->checkWrite($connection->update($table, $record, ['id = ?' => $id, 'revision = ?' => $revision]));
            }
            if ($ownTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $error) {
            if ($ownTransaction) {
                $connection->rollBack();
            }
            throw $error;
        }
        return $id;
    }

    public function delete(int $id, int $revision): void
    {
        $this->checkWrite($this->db->getConnection()->delete(
            $this->db->getTableName(self::TABLE),
            ['id = ?' => $id, 'revision = ?' => $revision]
        ));
    }

    public function metrics(): array
    {
        return $this->insights->report();
    }

    private function decode(array $row): array
    {
        return [
            'id' => (int)$row['id'], 'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at'],
            'enabled' => (int)$row['enabled'], 'priority' => (int)$row['priority']
        ] + $this->json->unserialize($row['settings']) + [
            'free_representation' => 'zero', 'experiment' => '', 'variant' => 'A', 'allocation' => 50, 'conditions' => [],
            'budget' => 0, 'order_cap' => 0, 'min_margin' => 0, 'budget_currency' => '',
            'recommendation' => 'off', 'banner' => []
        ];
    }

    private function checkWrite(int $count): void
    {
        if ($count !== 1) {
            throw new LocalizedException(__('This campaign changed since you opened it. Reload before saving or deleting.'));
        }
    }
}
