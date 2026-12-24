<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public function __construct(private readonly ScopeConfigInterface $scope)
    {
    }

    public function enabled(int $storeId): bool
    {
        return $this->placement($storeId, 'enabled');
    }

    public function cardAmount(int $storeId, string $sku): ?float
    {
        $value = $this->scope->getValue('kramkit_freegift/commerce/denominations', ScopeInterface::SCOPE_STORE, $storeId);
        return Config\Denominations::parse((string)$value)[$sku] ?? null;
    }

    public function placement(int $storeId, string $placement): bool
    {
        return $this->scope->isSetFlag('kramkit_freegift/display/' . $placement, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
