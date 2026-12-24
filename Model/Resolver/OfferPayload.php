<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Resolver;

final class OfferPayload
{
    public static function format(array $offers): array
    {
        return array_map(static function (array $offer): array {
            $selected = [];
            foreach ($offer['selected'] as $sku => $quantity) {
                $selected[] = ['sku' => (string) $sku, 'quantity' => $quantity];
            }
            $offer['selected'] = $selected;
            return $offer;
        }, $offers);
    }
}
