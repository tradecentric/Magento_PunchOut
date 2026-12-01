<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model;

use Magento\Framework\Exception\LocalizedException;
use Punchout2Go\Punchout\Api\RequestParamsHandlerInterface;
use Punchout2Go\Punchout\Api\RequestParamsValidatorInterface;
use Magento\Framework\App\ObjectManager;
use Punchout2Go\Punchout\Model\Request\Validate\SignatureValidator;
use Punchout2Go\Punchout\Model\Request\Validate\RemoteValidationHandler\UsedSessionRegistry;
use Punchout2Go\Punchout\Helper\Data as Helper;

/**
 * Class RequestParamsHandler
 * @package Punchout2Go\Punchout\Model
 */
class RequestParamsHandler implements RequestParamsHandlerInterface
{
    /**
     * @var array|string[]
     */
    protected $requestParams = [
        'posid',
        'iv'
    ];

    /**
     * @var RequestParamsHandlerInterface
     */
    protected $paramsHandler;

    /**
     * @var RequestParamsValidatorInterface
     */
    protected $paramsValidator;

    /**
     * @var SignatureValidator
     */
    protected $signatureValidator;

    /**
     * @var UsedSessionRegistry
     */
    protected $usedSessionRegistry;

    /**
     * @var Helper
     */
    protected $helper;

    /**
     * RequestParamsHandler constructor.
     * @param RequestParamsHandlerInterface $paramsHandler
     * @param RequestParamsValidatorInterface $paramsValidator
     */
    public function __construct(
        RequestParamsHandlerInterface $paramsHandler,
        RequestParamsValidatorInterface $paramsValidator,
        ?SignatureValidator $signatureValidator = null,
        ?UsedSessionRegistry $usedSessionRegistry = null,
        ?Helper $helper = null
    ) {
        $this->paramsHandler = $paramsHandler;
        $this->paramsValidator = $paramsValidator;
        $this->signatureValidator = $signatureValidator
            ?: ObjectManager::getInstance()->get(SignatureValidator::class);
        $this->usedSessionRegistry = $usedSessionRegistry
            ?: ObjectManager::getInstance()->get(UsedSessionRegistry::class);
        $this->helper = $helper ?: ObjectManager::getInstance()->get(Helper::class);
        $this->requestParams = array_merge(
            $this->requestParams,
            [Session::PUNCHOUT_SESSION, Session::PARAMS, Session::RETURN_URL]
        );
    }

    /**
     * @param array $params
     * @return mixed
     * @throws LocalizedException
     */
    public function handle(array $params = []) : array
    {
        // CN-1632: verify TradeCentric's signature on the raw request before decrypting or parsing anything.
        $this->signatureValidator->validate($params);
        $result = $this->paramsHandler->handle($this->getRequiredParams($params));
        $validationResult = $this->paramsValidator->validate($result);
        if (!$validationResult->isValid()) {
            throw new LocalizedException(__($validationResult->getMessage()));
        }
        // CN-1632/CN-1635: whenever a check is on (signature or Validate Session),
        // each session id may start a session only once. Single place, so it can't be skipped or double-counted.
        if ($this->helper->isSignatureRequired() || $this->helper->isSessionValidate()) {
            $pos = (string) ($result[Session::PUNCHOUT_SESSION] ?? '');
            if (!$this->usedSessionRegistry->claim($pos)) {
                throw new LocalizedException(
                    __('This PunchOut session has already been used. Please PunchOut again from your procurement system.')
                );
            }
        }
        return $result;
    }

    /**
     * @param $params
     * @return mixed[]
     */
    protected function getRequiredParams($params): array
    {
        $result = [];
        foreach ($this->requestParams as $param) {
            $result[$param] = isset($params[$param]) ? trim($params[$param]) : '';
        }
        return $result;
    }
}
