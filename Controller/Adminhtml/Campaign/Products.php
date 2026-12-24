<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use KramKit\FreeGift\Model\GiftCatalog;
use Magento\Backend\App\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\DB\Helper as DbHelper;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Products extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    private const LIMIT = 12;
    private const CANDIDATE_LIMIT = 72;

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly CollectionFactory $collections,
        private readonly StoreManagerInterface $stores,
        private readonly Type $types,
        private readonly DbHelper $dbHelper,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        $postedQuery = $this->getRequest()->getPostValue('query');
        $postedStore = $this->getRequest()->getPostValue('store_id');
        $query = is_string($postedQuery) ? trim($postedQuery) : '';
        $storeId = is_scalar($postedStore) && ctype_digit((string)$postedStore) ? (int)$postedStore : 0;

        if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query) < 2 || mb_strlen($query) > 80) {
            return $result->setHttpResponseCode(422)->setData([
                'message' => (string)__('Enter between 2 and 80 characters to search for products.')
            ]);
        }

        try {
            if ($storeId < 1 || !$this->stores->getStore($storeId)->getIsActive()) {
                throw new NoSuchEntityException();
            }

            return $result->setData($this->search($query, $storeId));
        } catch (NoSuchEntityException $error) {
            return $result->setHttpResponseCode(422)->setData([
                'message' => (string)__('Select an active store view to search its catalog.')
            ]);
        } catch (Throwable $error) {
            $this->logger->error('Could not search for gift products.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Could not search for gift products.')
            ]);
        }
    }

    private function search(string $query, int $storeId): array
    {
        $contains = $this->dbHelper->addLikeEscape($query, ['position' => 'any']);
        $collection = $this->collections->create()
            ->setStoreId($storeId)
            ->addStoreFilter($storeId)
            ->addAttributeToSelect(['name', 'links_purchased_separately'])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('type_id', ['in' => ['simple', 'virtual', 'downloadable', 'configurable', 'grouped', 'bundle', 'giftcard']])
            ->addAttributeToFilter([
                ['attribute' => 'sku', 'like' => $contains],
                ['attribute' => 'name', 'like' => $contains]
            ], null, 'left')
            ->setPageSize(self::CANDIDATE_LIMIT);
        $exact = $collection->getConnection()->quoteInto('e.sku = ?', $query);
        $collection->getSelect()->order(new Expression('CASE WHEN ' . $exact . ' THEN 0 ELSE 1 END'));
        $collection->addAttributeToSort('sku');

        $typeLabels = $this->types->getOptionArray();
        $products = [];
        foreach ($collection as $product) {
            $sku = (string)$product->getSku();
            if (!GiftCatalog::supports($product) || strpbrk($sku, ",\r\n") !== false) {
                continue;
            }

            $type = $product->getTypeId();
            $products[] = [
                'sku' => $sku,
                'name' => (string)$product->getName(),
                'type' => $typeLabels[$type] ?? $type
            ];

            if (count($products) > self::LIMIT) {
                break;
            }
        }

        return [
            'products' => array_slice($products, 0, self::LIMIT),
            'limited' => count($products) > self::LIMIT || count($collection) === self::CANDIDATE_LIMIT
        ];
    }
}
