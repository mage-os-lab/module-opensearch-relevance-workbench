<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Merchant;

class Index extends \Magento\Backend\App\Action implements \Magento\Framework\App\Action\HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::merchant_review';

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        private readonly \Magento\Framework\View\Result\PageFactory $pages
    ) {
        parent::__construct($context);
    }

    public function execute(): \Magento\Framework\View\Result\Page
    {
        $page = $this->pages->create();
        $page->getConfig()->getTitle()->prepend((string)__('Search performance'));
        return $page;
    }
}
