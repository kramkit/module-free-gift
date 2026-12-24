<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use KramKit\FreeGift\Model\CampaignRepository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Psr\Log\LoggerInterface;

abstract class WriteAction extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        protected readonly CampaignRepository $campaigns,
        protected readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }
}
