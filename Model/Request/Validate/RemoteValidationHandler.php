<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\Request\Validate;

use Magento\Framework\App\ObjectManager;
use Psr\Log\LoggerInterface;
use Punchout2Go\Punchout\Api\RequestParamsValidationResultInterface;
use Punchout2Go\Punchout\Api\RequestParamsValidationResultInterfaceFactory;
use Punchout2Go\Punchout\Api\RequestParamsValidatorInterface;
use Punchout2Go\Punchout\Model\Session;

/**
 * Class RemoteValidationHandler
 * @package Punchout2Go\Punchout\Model\Request
 */
class RemoteValidationHandler implements RequestParamsValidatorInterface
{
    const INVALID_SESSION_MESSAGE = 'PunchOut is not a valid session';

    /**
     * @var \Punchout2Go\Punchout\Helper\Data
     */
    protected $helper;

    /**
     * @var RemoteValidationHandler\RemoteInfoHandler
     */
    protected $remoteInfoHandler;

    /**
     * @var RequestParamsValidationResultInterfaceFactory
     */
    protected $resultFactory;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * RemoteValidationHandler constructor.
     * @param \Punchout2Go\Punchout\Helper\Data $helper
     * @param RemoteValidationHandler\RemoteInfoHandler $remoteInfoHandler
     * @param RequestParamsValidationResultInterfaceFactory $resultFactory
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        \Punchout2Go\Punchout\Helper\Data $helper,
        RemoteValidationHandler\RemoteInfoHandler $remoteInfoHandler,
        RequestParamsValidationResultInterfaceFactory $resultFactory,
        ?LoggerInterface $logger = null
    ) {
        $this->helper = $helper;
        $this->remoteInfoHandler = $remoteInfoHandler;
        $this->resultFactory = $resultFactory;
        $this->logger = $logger ?: ObjectManager::getInstance()->get(LoggerInterface::class);
    }

    /**
     * validate session
     *
     * @param array $params
     * @return RequestParamsValidationResultInterface
     */
    public function validate(array $params = []): RequestParamsValidationResultInterface
    {
        $isValidateSession = $this->helper->isSessionValidate();
        $remoteUrl = $this->helper->getValidateSessionUrl();
        if (!$isValidateSession || !$remoteUrl) {
            return $this->resultFactory->create(['message' => '']);
        }
        $pos = (string) ($params[Session::PUNCHOUT_SESSION] ?? '');
        // CN-1635: Gateway session ids are letters and digits only; anything else is not a real session.
        if (!preg_match('/^[A-Za-z0-9]{1,64}$/', $pos)
            || !isset($params[Session::PARAMS])
            || !is_array($params[Session::PARAMS])
        ) {
            return $this->resultFactory->create(['message' => self::INVALID_SESSION_MESSAGE]);
        }
        try {
            $remoteInfo = $this->remoteInfoHandler->getRemoteSession($this->helper->getRemoteInfoUrl($pos));
        } catch (\Exception $e) {
            // CN-1635: a failed or malformed lookup is a clean rejection, not an error page.
            $this->logger->warning('PunchOut Validate Session: lookup failed. ' . $e->getMessage());
            return $this->resultFactory->create(['message' => self::INVALID_SESSION_MESSAGE]);
        }
        if (isset($remoteInfo['errors']) && $remoteInfo['errors'] !== null) {
            return $this->resultFactory->create([
                'message' => is_string($remoteInfo['errors']) ? $remoteInfo['errors'] : self::INVALID_SESSION_MESSAGE
            ]);
        }
        if (!isset($remoteInfo['results']) || !is_array($remoteInfo['results'])) {
            return $this->resultFactory->create(['message' => self::INVALID_SESSION_MESSAGE]);
        }
        $remoteValidationInfo = $this->getValidationInfo($remoteInfo['results']);
        $currentValidationInfo = $this->getValidationInfo($params[Session::PARAMS]);
        if ($remoteValidationInfo !== $currentValidationInfo) {
            return $this->resultFactory->create(['message' => self::INVALID_SESSION_MESSAGE]);
        }
        return $this->resultFactory->create(['message' => '']);
    }

    /**
     * @param array $params
     * @return mixed[]
     */
    protected function getValidationInfo(array $params)
    {
        return [
            $params['body']['contact']['email'] ?? null,
            $params['body']['buyercookie'] ?? null,
            $params['body']['postform'] ?? null
        ];
    }
}
