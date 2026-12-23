<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\Request\Validate;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Punchout2Go\Punchout\Api\SessionInterface;
use Punchout2Go\Punchout\Helper\Data;

/**
 * CN-1632: verifies that a PunchOut start request was signed by TradeCentric
 * and not changed, before anything in it is decrypted or parsed.
 *
 * TradeCentric signs with one private key; this module verifies with the
 * matching public key (Ed25519). No per-store secret is needed.
 */
class SignatureValidator
{
    const PARAM_TIMESTAMP = 'tc_ts';
    const PARAM_SIGNATURE = 'tc_sig';

    const MESSAGE_PREFIX = 'TCPUN1';

    const GENERIC_ERROR = 'PunchOut is not a valid session';

    /**
     * @var Data
     */
    protected $helper;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * How old (or how far in the future) a signed request may be, in seconds.
     *
     * @var int
     */
    protected $maxAge;

    /**
     * @param Data $helper
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param int $maxAge
     */
    public function __construct(
        Data $helper,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        int $maxAge = 300
    ) {
        $this->helper = $helper;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
        $this->maxAge = $maxAge;
    }

    /**
     * @param array $rawParams request params exactly as received
     * @return void
     * @throws LocalizedException when signatures are required and the request is not validly signed
     */
    public function validate(array $rawParams): void
    {
        if (!$this->helper->isSignatureRequired()) {
            return;
        }

        $publicKey = base64_decode((string) $this->helper->getSignaturePublicKey(), true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            // fail closed: no usable key means nothing can be verified
            $this->reject('signature public key is missing or invalid');
        }

        $pos = $this->getString($rawParams, SessionInterface::PUNCHOUT_SESSION);
        $timestamp = $this->getString($rawParams, self::PARAM_TIMESTAMP);
        $signature = base64_decode($this->getString($rawParams, self::PARAM_SIGNATURE), true);

        if (!preg_match('/^[A-Za-z0-9]{1,64}$/', $pos)) {
            $this->reject('invalid session id');
        }
        if (!preg_match('/^\d{1,12}$/', $timestamp) || abs(time() - (int) $timestamp) > $this->maxAge) {
            $this->reject('missing or expired timestamp');
        }
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            $this->reject('missing or malformed signature');
        }

        // The signature must be for one of this store's own configured addresses,
        // not whatever Host header the request claims.
        $verified = false;
        foreach ($this->getStoreHosts() as $host) {
            $message = $this->buildMessage([
                $timestamp,
                $host,
                $pos,
                $this->getString($rawParams, SessionInterface::RETURN_URL),
                $this->getString($rawParams, SessionInterface::IV_PARAM),
                $this->getString($rawParams, SessionInterface::PARAMS),
            ]);
            if (sodium_crypto_sign_verify_detached($signature, $message, $publicKey)) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            $this->reject('signature does not match');
        }
    }

    /**
     * Must match Procurement_Ecomm_Proxy_Abstract::buildStoreSignatureMessage() in the Gateway.
     *
     * @param string[] $values
     * @return string
     */
    public function buildMessage(array $values): string
    {
        $message = self::MESSAGE_PREFIX;
        foreach ($values as $value) {
            $message .= "\n" . strlen($value) . ':' . $value;
        }
        return $message;
    }

    /**
     * Hosts of the current store's configured base URLs (secure and unsecure).
     *
     * @return string[]
     */
    protected function getStoreHosts(): array
    {
        $store = $this->storeManager->getStore();
        $hosts = [];
        foreach ([UrlInterface::URL_TYPE_WEB, UrlInterface::URL_TYPE_LINK] as $type) {
            foreach ([true, false] as $secure) {
                $host = parse_url((string) $store->getBaseUrl($type, $secure), PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $hosts[strtolower($host)] = true;
                }
            }
        }
        return array_keys($hosts);
    }

    /**
     * @param array $params
     * @param string $key
     * @return string
     */
    protected function getString(array $params, string $key): string
    {
        return isset($params[$key]) && is_string($params[$key]) ? $params[$key] : '';
    }

    /**
     * Log the reason; show the user one generic message.
     *
     * @param string $reason
     * @return void
     * @throws LocalizedException
     */
    protected function reject(string $reason): void
    {
        $this->logger->warning('PunchOut signature check failed: ' . $reason);
        throw new LocalizedException(__(self::GENERIC_ERROR));
    }
}
