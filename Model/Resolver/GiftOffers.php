<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Resolver;

use KramKit\FreeGift\Model\Storefront;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;

class GiftOffers implements ResolverInterface
{
    public function __construct(
        private readonly CartAccess $cartAccess,
        private readonly Storefront $storefront,
    ) {
    }

    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null,
    ): array {
        $cart = $this->cartAccess->get($context, $args['cart_id'] ?? '');

        return OfferPayload::format($this->storefront->offers($cart));
    }
}
