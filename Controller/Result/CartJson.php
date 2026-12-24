<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Result;

use Magento\Framework\App\Response\Http;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Json;

/** A private cart response must not replace the page's store and customer cache context. */
class CartJson extends Json
{
    protected function render(HttpInterface $response)
    {
        $response->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        if ($response instanceof Http) {
            // Magento PageCache checks this marker before writing X-Magento-Vary.
            $response->setMetadata('NotCacheable', true);
        }
        return parent::render($response);
    }
}
