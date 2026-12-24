<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use KramKit\FreeGift\Model\CampaignRepository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Result\PageFactory;

class Edit extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;
    public const FORM_DATA_KEY = 'kramkit_free_gift_campaign';

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $pages,
        private readonly CampaignRepository $campaigns
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $id = (int)$this->getRequest()->getParam('id', 0);
        $campaign = [];
        if ($id !== 0) {
            try {
                $campaign = $this->campaigns->get($id);
                if (!$campaign) {
                    throw new LocalizedException(__('This campaign is no longer available.'));
                }
            } catch (LocalizedException $error) {
                $this->messageManager->addErrorMessage($error->getMessage());
                return $this->resultRedirectFactory->create()->setPath('*/*/index');
            }
        }

        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend($id ? __('Edit Gift Campaign') : __('New Gift Campaign'));
        $page->getLayout()->getBlock('kramkit.freegift.editor')->setData('campaign', $campaign);
        return $page;
    }
}
