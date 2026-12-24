<?php
declare(strict_types=1);

use KramKit\FreeGift\Model\CampaignRepository;
use KramKit\FreeGift\Plugin\ReserveBudget;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable'
    || getenv('KRAMKIT_CONCURRENCY') !== 'isolated') {
    exit("Use a disposable Magento database with KRAMKIT_TEST_DB=disposable and KRAMKIT_CONCURRENCY=isolated.\n");
}
require getenv('KRAMKIT_MAGENTO_ROOT') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('frontend');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('frontend'));
$stores = $om->get(StoreManagerInterface::class);
$storeId = (int)(getenv('KRAMKIT_STORE') ?: 1);
$store = $stores->getStore($storeId);
$stores->setCurrentStore($storeId);

$place = static function (int $campaign, string $increment, string $mode) use ($om, $storeId, $store): void {
    $order = $om->create(Order::class)->setStoreId($storeId)->setIncrementId($increment)
        ->setBaseCurrencyCode($store->getBaseCurrencyCode())->setData('kramkit_gift_revisions', [$campaign => 1]);
    $item = $om->create(Item::class)->setData('kramkit_gift_id', $campaign)
        ->setData('kramkit_gift_base_price', 35)->setQtyOrdered(1)->setBaseRowTotal(0);
    $order->addItem($item);
    $om->get(ReserveBudget::class)->aroundPlace($om->get(OrderManagementInterface::class),
        static function ($order) use ($mode) {
            if ($mode === 'hold') {
                fwrite(STDOUT, "TEST:HELD\n"); fflush(STDOUT);
                $read = [STDIN]; $write = $except = [];
                if (stream_select($read, $write, $except, 120) !== 1 || trim((string)fgets(STDIN)) !== 'release') {
                    throw new RuntimeException('Timed out waiting for release');
                }
            }
            if ($mode === 'fail') { throw new RuntimeException('Expected proceed failure'); }
            return $order;
        }, $order);
};

if (($argv[1] ?? '') === '--worker') {
    $place((int)$argv[2], $argv[3], 'hold');
    fwrite(STDOUT, "TEST:SUCCESS\n");
    exit(0);
}

$gift = getenv('KRAMKIT_GIFT_SKU');
if (!$gift) { throw new RuntimeException('Set KRAMKIT_GIFT_SKU to an existing supported product.'); }
$repo = $om->get(CampaignRepository::class);
$resources = $om->get(ResourceConnection::class);
$db = $resources->getConnection();
$holds = $resources->getTableName('kramkit_gift_hold');
$campaignIds = $workers = [];
$tag = bin2hex(random_bytes(6));
$start = static function (int $id, string $increment) use (&$workers): int {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', (string)$id, $increment],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not start worker'); }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $workers[] = ['process' => $process, 'pipes' => $pipes, 'buffer' => '', 'error' => ''];
    return array_key_last($workers);
};
$expect = static function (int $index, string $expected, int $timeout = 180) use (&$workers): void {
    $deadline = microtime(true) + $timeout;
    do {
        $worker = &$workers[$index];
        $read = [$worker['pipes'][1], $worker['pipes'][2]]; $write = $except = [];
        if (stream_select($read, $write, $except, 1) !== false) {
            foreach ($read as $pipe) {
                $chunk = stream_get_contents($pipe);
                if ($pipe === $worker['pipes'][1]) { $worker['buffer'] .= $chunk; }
                else { $worker['error'] .= $chunk; }
            }
        }
        if (str_contains($worker['buffer'], 'TEST:' . $expected)) { return; }
        $status = proc_get_status($worker['process']);
        if (!$status['running']) { break; }
    } while (microtime(true) < $deadline);
    throw new RuntimeException("Expected $expected; worker output: {$worker['buffer']} {$worker['error']}");
};
$assertHolds = static function (int $campaign, int $expected) use ($db, $holds): void {
    $actual = (int)$db->fetchOne($db->select()->from($holds, new Zend_Db_Expr('COUNT(*)'))->where('campaign_id = ?', $campaign));
    if ($actual !== $expected) { throw new RuntimeException("Campaign $campaign has $actual holds; expected $expected"); }
};
try {
    foreach (['budget', 'order_cap'] as $limit) {
        $campaign = $repo->save(['name' => 'Concurrency ' . $tag . ' ' . $limit, 'title' => 'Concurrency fixture',
            'enabled' => 1, 'store_ids' => [$storeId], 'gift_skus' => [$gift],
            'include_skus' => ['unmatched-' . $tag], 'budget' => $limit === 'budget' ? 35 : 0,
            'order_cap' => $limit === 'order_cap' ? 1 : 0]);
        $campaignIds[] = $campaign;
        if ((int)$repo->get($campaign)['revision'] !== 1) { throw new RuntimeException('Unexpected fixture revision'); }
        $first = $start($campaign, $tag . '-' . $limit . '-1');
        $expect($first, 'HELD');
        $assertHolds($campaign, 1);
        try {
            $place($campaign, $tag . '-' . $limit . '-2', 'normal');
            throw new RuntimeException('Contender exceeded the available campaign capacity.');
        } catch (LocalizedException $error) {
            if ($error->getRawMessage() !== 'Your gift offer changed. Review your cart and try again.') {
                throw $error;
            }
        }
        $assertHolds($campaign, 1);
        fwrite($workers[$first]['pipes'][0], "release\n"); fflush($workers[$first]['pipes'][0]);
        $expect($first, 'SUCCESS');
        $assertHolds($campaign, 0);
        $place($campaign, $tag . '-' . $limit . '-3', 'normal');
        $assertHolds($campaign, 0);
        try {
            $place($campaign, $tag . '-' . $limit . '-4', 'fail');
            throw new RuntimeException('Expected callback failure.');
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'Expected proceed failure') {
                throw $error;
            }
        }
        $assertHolds($campaign, 0);
        $place($campaign, $tag . '-' . $limit . '-5', 'normal');
        $assertHolds($campaign, 0);
        echo "$limit contention, release and reuse passed\n";
    }
} finally {
    foreach ($workers as $worker) {
        $status = proc_get_status($worker['process']);
        if ($status['running']) { proc_terminate($worker['process']); }
        foreach ($worker['pipes'] as $pipe) { fclose($pipe); }
        proc_close($worker['process']);
    }
    foreach ($campaignIds as $campaign) {
        $db->delete($holds, ['campaign_id = ?' => $campaign]);
        $record = $repo->get($campaign);
        $repo->delete($campaign, (int)$record['revision']);
    }
}
