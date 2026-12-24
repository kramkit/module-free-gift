<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use InvalidArgumentException;
use Magento\Catalog\Model\Product;
use Magento\Framework\Module\Manager;
use Magento\Quote\Model\Quote\Item;
use TypeError;

class GiftCard
{
    public const TYPE = 'giftcard';

    public function __construct(private readonly Manager $modules)
    {
    }

    public function available(): bool
    {
        return $this->modules->isEnabled('Magento_GiftCard')
            && $this->modules->isEnabled('Magento_GiftCardAccount');
    }

    /** Use the same catalog checks for the store configuration and shopper quote. */
    public function denomination(Product $product, int $websiteId, ?float $selectedAmount): ?float
    {
        if ($websiteId < 1 || $product->getTypeId() !== self::TYPE || !$this->available()
            || $product->getRequiredOptions()
            || !in_array($product->getData('allow_open_amount'), [false, 0, '0'], true)) {
            return null;
        }
        return $this->fixedAmount($product->getData('giftcard_amounts'), $websiteId, $selectedAmount);
    }

    /** @return array{signature: string, price: float, request: array}|null */
    public function plan(Product $product, array $context, ?float $selectedAmount = null): ?array
    {
        $customerId = $context['customer_id'] ?? 0;
        $websiteId = $context['website_id'] ?? 0;
        $currency = $context['base_currency'] ?? '';
        $email = is_string($context['email'] ?? null) ? trim($context['email']) : '';
        $name = is_string($context['customer_name'] ?? null) ? trim($context['customer_name']) : '';
        if (!is_int($customerId) || $customerId < 1 || !is_int($websiteId) || $websiteId < 1
            || !is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)
            || $currency !== ($context['quote_currency'] ?? null)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || $name === '' || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            return null;
        }

        $price = $this->denomination($product, $websiteId, $selectedAmount);
        if ($price === null) {
            return null;
        }

        $request = [
            'giftcard_amount' => $price,
            'giftcard_sender_name' => $name,
            'giftcard_sender_email' => $email,
            'giftcard_recipient_name' => $name,
            'giftcard_recipient_email' => $email,
            'giftcard_message' => ''
        ];
        return [
            'signature' => hash('sha256', json_encode([$customerId, $websiteId, $currency, $request], JSON_THROW_ON_ERROR)),
            'price' => $price,
            'request' => $request
        ];
    }

    public function matches(Item $item, array $plan): bool
    {
        if ($item->getProductType() !== self::TYPE) {
            return false;
        }

        try {
            $request = $item->getBuyRequest();
        } catch (InvalidArgumentException | TypeError) {
            return false;
        }

        $expected = $plan['request'] ?? [];
        $amount = $this->amount($expected['giftcard_amount'] ?? null);
        if ($amount === null || $this->amount($request->getData('giftcard_amount')) !== $amount
            || !in_array($request->getData('custom_giftcard_amount'), [null, ''], true)
            || ($request->getData('giftcard_message') ?? '') !== ($expected['giftcard_message'] ?? '')) {
            return false;
        }

        foreach (['giftcard_sender_name', 'giftcard_sender_email', 'giftcard_recipient_name', 'giftcard_recipient_email'] as $field) {
            if (!isset($expected[$field]) || $request->getData($field) !== $expected[$field]) {
                return false;
            }
        }

        return true;
    }

    private function fixedAmount(mixed $rows, int $websiteId, ?float $selectedAmount): ?float
    {
        if (!is_array($rows) || ($selectedAmount !== null && $this->amount($selectedAmount) === null)) {
            return null;
        }

        $price = null;
        foreach ($rows as $row) {
            $scope = is_array($row) ? filter_var($row['website_id'] ?? null, FILTER_VALIDATE_INT) : false;
            if ($scope === false || $scope < 0) {
                return null;
            }
            if ($scope !== 0 && $scope !== $websiteId) {
                continue;
            }

            $value = $this->amount($row['value'] ?? null);
            if ($value === null || (isset($row['website_value']) && $this->amount($row['website_value']) !== $value)) {
                return null;
            }
            if ($selectedAmount !== null && $value !== $selectedAmount) {
                continue;
            }
            if ($price !== null && $price !== $value) {
                return null;
            }
            $price = $value;
        }

        return $price;
    }

    private function amount(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }

        $amount = (float)$value;
        return is_finite($amount) && $amount > 0 && round($amount, 4) === $amount ? $amount : null;
    }
}
