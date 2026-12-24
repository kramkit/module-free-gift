<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Plugin;

use KramKit\FreeGift\Block\Storefront\Offers;
use Magento\Framework\View\Element\Template;

class StandaloneCheckout
{
    /** The optional standalone checkout renders a document without Magento's page layout. */
    public function afterPart(Template $subject, string $result, string $name): string
    {
        if ($name !== 'form' || $subject->getTemplate() !== 'KramKit_Checkout::checkout.phtml') {
            return $result;
        }
        $panel = $subject->getLayout()->createBlock(Offers::class);
        $panel->setData('placement', 'checkout')->setData('standalone', true);
        return $panel->setTemplate('KramKit_FreeGift::offers.phtml')->toHtml() . $result;
    }
}
