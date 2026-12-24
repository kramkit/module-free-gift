<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Assistant;

/**
 * Exposes storefront placement settings when the optional Assistant is installed.
 */
class ConfigurationProvider
{
    public function getDefinition(): array
    {
        $placements = [
            'header' => 'Gift shortcut',
            'product' => 'Product page preview',
            'category' => 'Category campaign banners',
            'cart' => 'Cart reward picker',
            'checkout' => 'Checkout reward picker',
        ];

        $fields = [];
        foreach ($placements as $alias => $title) {
            $fields[$alias] = [
                'path' => 'kramkit_freegift/display/' . $alias,
                'scopes' => ['default', 'websites', 'stores'],
                'schema' => ['type' => 'boolean', 'title' => $title],
            ];
        }

        return [
            'acl' => 'KramKit_FreeGift::config',
            'fields' => $fields,
            'cache_types' => ['block_html', 'full_page'],
        ];
    }
}
