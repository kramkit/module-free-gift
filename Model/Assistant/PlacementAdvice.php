<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Assistant;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;

class PlacementAdvice
{
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function suggest(array $capabilities, array $profile): array
    {
        if (!$this->config->isSetFlag(
            'kramkit_freegift/display/enabled',
            $capabilities['scope'],
            $capabilities['scope_id']
        )) {
            throw new LocalizedException(__('Gift campaigns are disabled. Review campaign eligibility before choosing placements.'));
        }
        $size = $profile['catalog_products'] ?? null;
        if ($size === 'empty') {
            throw new LocalizedException(__('Add products before optimizing gift placements.'));
        }
        $desired = ['product' => true, 'cart' => true, 'checkout' => false];
        $reasons = [
            (string)__('Show the offer on product pages and keep the gift picker in the cart.'),
            (string)__('Keep checkout focused on payment. Shoppers who skip the cart may miss their gift.'),
        ];
        if ($size === '1-100') {
            $desired['category'] = false;
            $reasons[] = (string)__('For this small catalog, skip repeated category banners.');
        } elseif (in_array($size, ['101-10000', '10001+'], true)) {
            $desired['category'] = true;
            $reasons[] = (string)__('In a larger catalog, category banners can help shoppers discover eligible gifts earlier.');
        }
        $changes = [];
        foreach ($desired as $field => $value) {
            $current = $capabilities['current'][$field] ?? null;
            if (!empty($current['writable']) && $current['value'] !== $value) {
                $changes[$field] = $value;
            }
        }
        return ['answer' => implode(' ', $reasons), 'changes' => $changes];
    }
}
