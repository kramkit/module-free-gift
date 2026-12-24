<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Resolver;

use KramKit\FreeGift\Model\Storefront;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;

class UpdateGiftChoice implements ResolverInterface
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
        $input = $args['input'] ?? [];
        $id = filter_var($input['campaign_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $token = $input['token'] ?? '';
        $action = strtolower($input['action'] ?? '');
        if ($id === false || $token === '' || !in_array($action, ['save', 'decline', 'reset'], true)) {
            throw new GraphQlInputException(__('Supply a campaign ID, a current offer token and a gift action.'));
        }

        $items = $this->items($input['items'] ?? []);
        if ($action !== 'save' && $items !== []) {
            throw new GraphQlInputException(__('Supply gift quantities only when saving a choice.'));
        }

        $cart = $this->cartAccess->get($context, $input['cart_id'] ?? '');
        try {
            return OfferPayload::format($this->storefront->update($cart, $id, $token, $action, $items));
        } catch (LocalizedException $exception) {
            throw new GraphQlInputException(
                new Phrase($exception->getRawMessage(), $exception->getParameters()),
                $exception,
            );
        }
    }

    private function items(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $sku = $row['sku'];
            if (trim($sku) === '' || $row['quantity'] < 1 || array_key_exists($sku, $items)) {
                throw new GraphQlInputException(__('Supply a unique SKU and a positive quantity for each gift.'));
            }
            $items[$sku] = $row['quantity'];
        }

        return $items;
    }
}
