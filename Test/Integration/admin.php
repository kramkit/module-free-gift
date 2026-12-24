<?php
declare(strict_types=1);

use KramKit\FreeGift\Controller\Adminhtml\Campaign\Edit;
use KramKit\FreeGift\Controller\Adminhtml\Campaign\Index;
use Magento\Framework\App\Bootstrap;

if (PHP_SAPI !== 'cli' || !getenv('KRAMKIT_MAGENTO_ROOT') || getenv('KRAMKIT_TEST_DB') !== 'disposable') {
    exit("Use a disposable Magento test database.\n");
}
require getenv('KRAMKIT_MAGENTO_ROOT') . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('adminhtml');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('adminhtml'));
$om->get(Magento\Framework\View\DesignInterface::class)->setDesignTheme('Magento/backend', 'adminhtml');
$request = $om->get(Magento\Framework\App\RequestInterface::class);
$edit = ($argv[1] ?? '') === 'edit';
$request->setRouteName('kramkitgiftadmin')->setModuleName('kramkitgiftadmin')
    ->setControllerName('campaign')->setActionName($edit ? 'edit' : 'index');
$resources = $om->get(Magento\Framework\App\ResourceConnection::class);
$db = $resources->getConnection();
$db->beginTransaction();
try {
    if (!$edit) {
        $key = 'report-' . bin2hex(random_bytes(6));
        $store = (int)(getenv('KRAMKIT_STORE') ?: 1);
        $repo = $om->get(KramKit\FreeGift\Model\CampaignRepository::class);
        $request->setParam('search', $key);
        foreach (['A', 'B'] as $variant) {
            $id = $repo->save(['enabled' => 0, 'store_ids' => [$store], 'name' => "$key $variant",
                'gift_skus' => ['SAMPLE'], 'budget' => 250, 'order_cap' => 10,
                'experiment' => $key, 'variant' => $variant, 'allocation' => 60]);
            $db->insert($resources->getTableName('kramkit_gift_exposure'),
                ['campaign_id' => $id, 'quote_id' => 1, 'chosen' => (int)($variant === 'B')]);
        }
    }
    $page = $om->create($edit ? Edit::class : Index::class)->execute();
    $block = $page->getLayout()->getBlock($edit ? 'kramkit.freegift.editor' : 'kramkit.freegift.listing');
    $html = $block->toHtml();
    $expected = $edit ? ['data-preset=', 'campaign[gift_skus]', 'name="form_key"', 'sample[sku]', 'campaign[store_ids][]',
        'data-conditions-builder', 'campaign[free_representation]', 'campaign[budget]', 'campaign[order_cap]', 'campaign[min_margin]',
        'campaign[experiment]', 'campaign[recommendation]', 'campaign[banner][headline]', 'data-banner-preview', 'sample[purchased_skus]', 'sample[attributes]']
        : ['kramkitgiftadmin/campaign/edit', 'name="search"', 'name="status"'];
    foreach ($expected as $text) {
        if (!str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), $text)) {
            throw new RuntimeException('Missing admin control ' . $text);
        }
    }
    if ($edit) {
        $checkRepresentation = static function (string $markup, string $selected, bool $enabled): void {
            $dom = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try { $dom->loadHTML('<?xml encoding="UTF-8">' . $markup); }
            finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
            $xpath = new DOMXPath($dom);
            $select = $xpath->query('//*[@id="kkgift-free_representation"]')->item(0);
            $field = $xpath->query('//*[@data-field="free_representation"]')->item(0);
            $hint = $xpath->query('//*[@id="kkgift-hint-free_representation"]')->item(0);
            if (!$select || !$field || !$hint || $select->getAttribute('name') !== 'campaign[free_representation]'
                || $select->getAttribute('aria-describedby') !== 'kkgift-hint-free_representation'
                || $select->hasAttribute('disabled') === $enabled || $field->hasAttribute('hidden') === $enabled) {
                throw new RuntimeException('Unexpected free representation control accessibility or state.');
            }
            $options = $xpath->query('.//option[@selected]', $select);
            if ($options->length !== 1 || $options->item(0)->getAttribute('value') !== $selected
                || $xpath->query('.//option[@value="zero"]', $select)->length !== 1
                || $xpath->query('.//option[@value="discount"]', $select)->length !== 1) {
                throw new RuntimeException('Unexpected free representation options or selection.');
            }
            foreach (['subtotal', 'taxes', 'rules'] as $term) {
                if (!str_contains(strtolower($hint->textContent), $term)) {
                    throw new RuntimeException('Missing free representation explanation: ' . $term);
                }
            }
        };
        $checkRepresentation($html, 'zero', true);
        $block->setData('campaign', ['price_type' => 'free', 'free_representation' => 'discount']);
        $checkRepresentation($block->toHtml(), 'discount', true);
        $block->setData('campaign', ['price_type' => 'fixed', 'free_representation' => 'discount']);
        $checkRepresentation($block->toHtml(), 'discount', false);
        echo "Free representation control rendered with accessible hint and conditional state.\n";
    }
    if (!$edit) {
        foreach (['kkgift-report-title', 'kkgift-experiments-title', "$key A", "$key B", '<progress', '60%', '40%'] as $text) {
            if (!str_contains(html_entity_decode($html, ENT_QUOTES | ENT_HTML5), $text)) {
                throw new RuntimeException('Missing campaign report content ' . $text);
            }
        }
        echo "Campaign reports rendered both variants and lifetime limits.\n";
    }
} finally {
    $db->rollBack();
}
$config = $om->get(Magento\Config\Model\Config\Structure::class)->getElement('kramkit_freegift');
$settings = [];
foreach ($config->getChildren() as $group) {
    foreach ($group->getChildren() as $field) {
        $settings[] = $field->getId();
        $field->getOptions();
    }
}
if ($settings !== ['enabled', 'header', 'product', 'category', 'cart', 'checkout', 'denominations']) {
    throw new RuntimeException('Unexpected store configuration.');
}
echo ($edit ? 'Editor' : 'Campaign list') . " rendered with expected controls and store settings.\n";
if ($edit && getenv('KRAMKIT_PAID_SKU')) {
    $renderer = $om->create(KramKit\FreeGift\Block\Adminhtml\Config\CardStatus::class);
    $field = $om->create(Magento\Framework\Data\Form::class)->addField('denominations', 'textarea', [
        'name' => 'denominations', 'value' => 'CARD=25', 'label' => 'Fixed denominations'
    ]);
    $status = $renderer->inspect((int)$request->getParam('store'), 'CARD=25');
    $markup = $renderer->render($field);
    if (!$status || !(string)$status[0] || !str_contains($markup, '<textarea')
        || !str_contains($markup, 'CARD=25') || !str_contains(html_entity_decode($markup), (string)$status[0])) {
        throw new RuntimeException('Missing native module status.');
    }
    $amounts = KramKit\FreeGift\Model\Config\Denominations::parse("CARD-ONE=25.00\nCafé=19.95");
    if ($amounts !== ['CARD-ONE' => 25.0, 'Café' => 19.95]) {
        throw new RuntimeException('Unexpected fixed denomination map.');
    }
    foreach (['INVALID', 'CARD=-1', 'CARD=0', 'CARD=1e2', 'CARD=0.00001', "CARD=25\nCARD=55"] as $line) {
        try {
            KramKit\FreeGift\Model\Config\Denominations::parse($line);
            throw new RuntimeException('Invalid gift card entry was accepted.');
        } catch (Magento\Framework\Exception\LocalizedException) {
        }
    }
    echo "Store denomination validation passed.\n";
    $request->setActionName('products')->setMethod('POST')->setPostValue([
        'store_id' => getenv('KRAMKIT_STORE') ?: '1', 'query' => getenv('KRAMKIT_PAID_SKU')
    ]);
    $result = $om->create(KramKit\FreeGift\Controller\Adminhtml\Campaign\Products::class)->execute();
    $response = $om->get(Magento\Framework\App\Response\Http::class);
    $result->renderResult($response);
    $payload = json_decode($response->getBody(), true, 16, JSON_THROW_ON_ERROR);
    if (($payload['products'][0]['sku'] ?? '') !== getenv('KRAMKIT_PAID_SKU')) {
        throw new RuntimeException('Unexpected product search response.');
    }
    echo "Store-scoped product search returned the exact SKU first.\n";
}
