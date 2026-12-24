<?php
declare(strict_types=1);
namespace Magento\Framework\App {
    class ResourceConnection {
        public function getConnection($name = null) { return new \FakeDb(); }
        public function getTableName($name, $connection = null) { return $name; }
    }
}
namespace Magento\Quote\Model {
    class Quote {
        public function getAllVisibleItems() { return [new \FakeItem(1), new \FakeItem(8, true)]; }
        public function getCustomerId() { return 0; }
        public function getCustomerIsGuest() { return true; }
    }
}
namespace {
    function __(string $message): string { return $message; }
    class FakeItem {
        public function __construct(private int $id, private bool $gift = false) {}
        public function getData($key) { return $this->gift; }
        public function getQty() { return 1; }
        public function getProductId() { return $this->id; }
    }
    class FakeProduct {
        public function __construct(private int $id) {}
        public function getId() { return $this->id; }
    }
    class FakeSelect {
        public function from(...$args) { return $this; }
        public function where(...$args) { return $this; }
    }
    class FakeDb {
        public function select() { return new FakeSelect(); }
        public function fetchAll($select) { return [['product_id' => 1, 'category_id' => 10], ['product_id' => 2, 'category_id' => 10], ['product_id' => 8, 'category_id' => 11], ['product_id' => 3, 'category_id' => 11]]; }
    }
    require __DIR__ . '/../Model/Recommendations.php';
    $service = new \KramKit\FreeGift\Model\Recommendations(new \Magento\Framework\App\ResourceConnection());
    $quote = new \Magento\Quote\Model\Quote();
    $offer = ['record' => ['recommendation' => 'history'], 'inventory' => [
        'A' => ['product' => new FakeProduct(3)], 'B' => ['product' => new FakeProduct(2)],
        'C' => ['product' => new FakeProduct(1)], 'D' => ['product' => new FakeProduct(4)]]];
    $options = array_map(static fn ($sku) => ['sku' => $sku], ['A', 'B', 'C', 'D']);
    $service->prepare($quote, [$offer]);
    $result = $service->rank($quote, $offer, $options);
    if (array_column($result, 'sku') !== ['C', 'B', 'A', 'D'] || array_column($result, 'recommended') !== [true, false, false, false]) { throw new \RuntimeException('Ranking or gift exclusion failed'); }
    $offer['record']['recommendation'] = 'off';
    $result = $service->rank($quote, $offer, $options);
    if (array_column($result, 'sku') !== ['A', 'B', 'C', 'D'] || array_filter(array_column($result, 'recommended'))) { throw new \RuntimeException('Off fallback failed'); }
    $service->prepare($quote, []);
    $offer['record']['recommendation'] = 'cart';
    if (array_filter(array_column($service->rank($quote, $offer, $options), 'recommended'))) { throw new \RuntimeException('Context reset failed'); }
    echo "Recommendations tests passed\n";
}
