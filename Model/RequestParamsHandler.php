<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model;

use Magento\Framework\Exception\LocalizedException;
use Punchout2Go\Punchout\Api\RequestParamsHandlerInterface;
use Punchout2Go\Punchout\Api\RequestParamsValidatorInterface;
use Magento\Framework\App\ObjectManager;
use Punchout2Go\Punchout\Model\Request\Validate\SignatureValidator;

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
     * RequestParamsHandler constructor.
     * @param RequestParamsHandlerInterface $paramsHandler
     * @param RequestParamsValidatorInterface $paramsValidator
     */
    public function __construct(
        RequestParamsHandlerInterface $paramsHandler,
        RequestParamsValidatorInterface $paramsValidator,
        ?SignatureValidator $signatureValidator = null
    ) {
        $this->paramsHandler = $paramsHandler;
        $this->paramsValidator = $paramsValidator;
        $this->signatureValidator = $signatureValidator
            ?: ObjectManager::getInstance()->get(SignatureValidator::class);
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
