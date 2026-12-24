<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Config;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Denominations extends Value
{
    public function beforeSave()
    {
        self::parse((string)$this->getValue());
        return parent::beforeSave();
    }

    /** Parse explicit catalog amounts without accepting decimal commas or rounding money. */
    public static function parse(string $value): array
    {
        if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new LocalizedException(__('Enter gift card denominations as plain text.'));
        }
        $map = [];
        foreach (preg_split('/\R/u', $value) as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $at = strrpos($line, '=');
            $sku = $at === false ? '' : trim(substr($line, 0, $at));
            $amount = $at === false ? '' : trim(substr($line, $at + 1));
            if ($sku === '' || mb_strlen($sku) > 64 || isset($map[$sku])
                || !preg_match('/\A[0-9]{1,9}(?:\.[0-9]{1,4})?\z/', $amount) || (float)$amount <= 0) {
                throw new LocalizedException(__('Check gift card line %1. Use a unique SKU and a positive amount such as CARD=25.00.', $index + 1));
            }
            $map[$sku] = (float)$amount;
        }
        return $map;
    }
}
