<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Controller\Session;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Punchout2Go\Punchout\Model\ReturnUrl\Validator as ReturnUrlValidator;

/**
 * Class Close
 * @package Punchout2Go\Punchout\Controller\Session
 */
class Close extends Action implements HttpGetActionInterface
{
    /**
     * @var \Punchout2Go\Punchout\Api\SessionInterface
     */
    protected $punchoutSession;

    /**
     * @var \Punchout2Go\Punchout\Api\LoggerInterface
     */
    protected $logger;

    /**
     * @var ReturnUrlValidator
     */
    private $returnUrlValidator;

    /**
     * Close constructor.
     * @param \Punchout2Go\Punchout\Api\SessionInterface $session
     * @param Context $context
     */
    public function __construct(
        \Punchout2Go\Punchout\Api\SessionInterface $session,
        \Punchout2Go\Punchout\Api\LoggerInterface $logger,
        Context $context,
        ?ReturnUrlValidator $returnUrlValidator = null
    ) {
        $this->returnUrlValidator = $returnUrlValidator
            ?: \Magento\Framework\App\ObjectManager::getInstance()->get(ReturnUrlValidator::class);
        $this->logger = $logger;
        $this->punchoutSession = $session;
        parent::__construct($context);
    }

    /**
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        $this->logger->log("Exit Session");
        $returnUrl = $this->punchoutSession->getReturnUrl();
        $this->punchoutSession->destroySession();
        if ($returnUrl === ''
            || !$this->returnUrlValidator->isUsable($returnUrl, ReturnUrlValidator::CONTEXT_CLOSE)
        ) {
            $returnUrl = $this->_url->getUrl('');
        }
        return $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)
            ->setUrl($returnUrl);
    }
}
