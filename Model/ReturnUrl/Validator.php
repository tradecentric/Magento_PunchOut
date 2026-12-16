<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\ReturnUrl;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Decides whether a PunchOut session's return URL may be redirected to or have the cart sent to it.
 *
 * Allowed: https URLs with no credentials or unusual port, whose host is one of the configured Gateway domains (or a
 * subdomain of one, on a dot boundary) with a path under the Gateway return path, or exactly one of the additional
 * hosts an admin has configured. Failures are logged with the host only: the full URL carries the session key.
 */
class Validator
{
    public const MODE_OFF = 'off';
    public const MODE_WARN = 'warn';
    public const MODE_ENFORCE = 'enforce';

    public const CONTEXT_SESSION_START = 'session_start';
    public const CONTEXT_CLOSE = 'close';
    public const CONTEXT_CART_TRANSFER = 'cart_transfer';

    private const XML_PATH_MODE = 'punchout2go_punchout/return_url/check_mode';
    private const XML_PATH_GATEWAY_DOMAINS = 'punchout2go_punchout/return_url/gateway_domains';
    private const XML_PATH_ADDITIONAL_HOSTS = 'punchout2go_punchout/return_url/additional_hosts';

    private const GATEWAY_RETURN_PATH = '/gateway/link/return/';
    private const HTTPS_PORT = 443;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(ScopeConfigInterface $scopeConfig, LoggerInterface $logger)
    {
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
    }

    /**
     * Applies the configured mode: logs a URL that is not allowed, and says whether it may still be used.
     */
    public function isUsable(string $url, string $context): bool
    {
        $mode = $this->getMode();
        if ($mode === self::MODE_OFF || $this->isAllowed($url)) {
            return true;
        }
        $refused = $this->isRefusedInMode($url, $mode);
        $this->logger->warning(
            'PunchOut return URL is not allowed by the Return URL Check settings.',
            ['context' => $context, 'host' => $this->getHostForLog($url), 'mode' => $mode, 'refused' => $refused]
        );

        return !$refused;
    }

    /**
     * Whether the configured mode refuses the URL, without logging (for pages rendered on every visit).
     */
    public function isRefused(string $url): bool
    {
        return $this->isRefusedInMode($url, $this->getMode());
    }

    /**
     * Enforce refuses every URL that is not allowed. Log Only refuses only those that are not https.
     */
    private function isRefusedInMode(string $url, string $mode): bool
    {
        if ($mode === self::MODE_OFF || $this->isAllowed($url)) {
            return false;
        }

        return $mode === self::MODE_ENFORCE || !$this->isHttps($url);
    }

    private function isHttps(string $url): bool
    {
        return stripos($url, 'https://') === 0;
    }

    public function isAllowed(string $url): bool
    {
        $parts = $this->parseHttpsUrl($url);
        if ($parts === null) {
            return false;
        }
        if (in_array($parts['host'], $this->getAdditionalHosts(), true)) {
            return true;
        }

        return $this->isGatewayHost($parts['host']) && $this->isGatewayReturnPath($parts['path']);
    }

    /**
     * @return array{host: string, path: string}|null
     */
    private function parseHttpsUrl(string $url): ?array
    {
        if (!$this->isHttps($url) || preg_match('/[\s\\\\\x00-\x1F\x7F]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (isset($parts['port']) && (int) $parts['port'] !== self::HTTPS_PORT) {
            return null;
        }
        $host = $this->normalizeHost($parts['host']);
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host)) {
            return null;
        }

        return ['host' => $host, 'path' => (string) ($parts['path'] ?? '')];
    }

    private function isGatewayHost(string $host): bool
    {
        foreach ($this->getGatewayDomains() as $domain) {
            $suffix = '.' . $domain;
            if ($host === $domain || substr($host, -strlen($suffix)) === $suffix) {
                return true;
            }
        }

        return false;
    }

    private function isGatewayReturnPath(string $path): bool
    {
        if (strpos($path, self::GATEWAY_RETURN_PATH) !== 0) {
            return false;
        }

        return strpos($path, '..') === false && stripos($path, '%2e') === false && strpos($path, '//') === false;
    }

    private function getMode(): string
    {
        $mode = (string) $this->scopeConfig->getValue(self::XML_PATH_MODE, ScopeInterface::SCOPE_STORE);

        return in_array($mode, [self::MODE_OFF, self::MODE_ENFORCE], true) ? $mode : self::MODE_WARN;
    }

    /**
     * An entry without a dot (such as "com") would match every host under it as a suffix, so it is ignored.
     *
     * @return string[]
     */
    private function getGatewayDomains(): array
    {
        return array_values(array_filter(
            $this->getHostList(self::XML_PATH_GATEWAY_DOMAINS),
            function (string $domain): bool {
                return strpos($domain, '.') !== false;
            }
        ));
    }

    /**
     * @return string[]
     */
    private function getAdditionalHosts(): array
    {
        return $this->getHostList(self::XML_PATH_ADDITIONAL_HOSTS);
    }

    /**
     * Reads a list of hosts entered one per line or comma separated; a leading "*." or "." is ignored.
     *
     * @return string[]
     */
    private function getHostList(string $path): array
    {
        $value = (string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
        $hosts = [];
        foreach (preg_split('/[\s,]+/', $value) ?: [] as $entry) {
            $host = $this->normalizeHost(preg_replace('/^\*?\./', '', trim($entry)));
            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    private function normalizeHost(string $host): string
    {
        return rtrim(strtolower($host), '.');
    }

    private function getHostForLog(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? substr($this->normalizeHost($host), 0, 253) : '(none)';
    }
}
