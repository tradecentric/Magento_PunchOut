<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\Request\Validate\RemoteValidationHandler;

use Magento\Framework\Exception\LocalizedException;

/**
 * Class RemoteValidator
 * @package Punchout2Go\Punchout\Model\Request\Validate\RemoteValidationHandler
 */
class RemoteInfoHandler
{
    /**
     * @var \Magento\Framework\HTTP\Client\CurlFactory
     */
    protected $curlFactory;

    /**
     * @var \Magento\Framework\Serialize\Serializer\Json
     */
    protected $jsonSerializer;

    /**
     * RemoteInfoHandler constructor.
     * @param \Magento\Framework\HTTP\Client\CurlFactory $curlFactory
     * @param \Magento\Framework\Serialize\Serializer\Json $jsonSerializer
     */
    public function __construct(
        \Magento\Framework\HTTP\Client\CurlFactory $curlFactory,
        \Magento\Framework\Serialize\Serializer\Json $jsonSerializer
    ) {
        $this->curlFactory = $curlFactory;
        $this->jsonSerializer = $jsonSerializer;
    }

    /**
     * @param $validateSessionUrl
     * @return mixed[]
     * @throws LocalizedException when the lookup fails or returns something unexpected
     */
    public function getRemoteSession($validateSessionUrl)
    {
        $curl = $this->curlFactory->create();
        $curl->post($validateSessionUrl, []);

        // CN-1635: reject a failed or malformed lookup cleanly instead of erroring later.
        if ((int) $curl->getStatus() !== 200) {
            throw new LocalizedException(
                __('PunchOut session lookup failed with HTTP status %1.', $curl->getStatus())
            );
        }
        try {
            $result = $this->jsonSerializer->unserialize($curl->getBody());
        } catch (\InvalidArgumentException $e) {
            throw new LocalizedException(__('PunchOut session lookup returned an invalid response.'));
        }
        if (!is_array($result)) {
            throw new LocalizedException(__('PunchOut session lookup returned an invalid response.'));
        }
        return $result;
    }
}
