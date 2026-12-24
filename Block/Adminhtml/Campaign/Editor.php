<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Block\Adminhtml\Campaign;

use KramKit\FreeGift\Controller\Adminhtml\Campaign\Edit;
use Magento\Backend\Block\Template;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Store\Model\StoreManagerInterface;

class Editor extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly DataPersistorInterface $formData,
        private readonly StoreManagerInterface $stores,
        private readonly GroupRepositoryInterface $groups,
        private readonly SearchCriteriaBuilder $criteria,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function campaign(): array
    {
        $record = (array)$this->getData('campaign');
        $draft = $this->formData->get(Edit::FORM_DATA_KEY);
        if (is_array($draft) && (int)($record['id'] ?? 0) === (int)($draft['id'] ?? 0)) {
            $this->formData->clear(Edit::FORM_DATA_KEY);
            $record = array_replace($record, ['store_ids' => [], 'group_ids' => []], $draft);
        }

        return $record + [
            'enabled' => 0,
            'priority' => 10,
            'trigger' => 'cart',
            'threshold' => 1,
            'mode' => 'auto',
            'units' => 1,
            'cap' => 5,
            'price_type' => 'free',
            'free_representation' => 'zero',
            'free_shipping' => 1,
            'variant' => 'A',
            'allocation' => 50,
            'teaser' => 1,
            'recommendation' => 'off',
            'banner' => []
        ];
    }

    public function storeViews(bool $activeOnly = false): array
    {
        $options = [];
        $websites = $this->stores->getWebsites();
        foreach ($this->stores->getStores() as $id => $store) {
            if ($activeOnly && !$store->getIsActive()) {
                continue;
            }
            $website = $websites[$store->getWebsiteId()];
            $options[$id] = __('%1 / %2 (%3)', $website->getName(), $store->getName(), $store->getCode());
        }
        return $options;
    }

    public function customerGroups(): array
    {
        $options = [];
        foreach ($this->groups->getList($this->criteria->create())->getItems() as $group) {
            $options[$group->getId()] = $group->getCode();
        }
        return $options;
    }
}
