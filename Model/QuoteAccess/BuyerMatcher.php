<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\QuoteAccess;

/**
 * Compares the buyer organisation that starts an edit or inspect session with the one whose PunchOut session created
 * the cart.
 *
 * Both come from params.header.from, where Gateway puts the From credentials of the PunchOutSetupRequest. This
 * identifies the buyer organisation, not the user: users of one organisation share it. Uses the same rules as
 * Magento_PurchaseOrder's PunchoutBuyerMatcher.
 */
class BuyerMatcher
{
    public const MATCH = 'match';
    public const MISMATCH = 'mismatch';
    /** The cart has a buyer, but the edit or inspect request carries no From credential. Treated as a different buyer. */
    public const NO_REQUEST_BUYER = 'no_request_buyer';
    /** The PunchOut session that created the cart carries no From credential with a domain, as with OCI buyers. */
    public const NO_CART_BUYER = 'no_cart_buyer';

    /**
     * @param array $createParams the params of the PunchOut session that created the cart
     * @param array $requestParams the params of the edit or inspect request
     * @return string one of the constants above
     */
    public function compare(array $createParams, array $requestParams): string
    {
        $cartCredentials = $this->getCredentials($createParams);
        if (!$cartCredentials) {
            return self::NO_CART_BUYER;
        }
        $requestCredentials = $this->getCredentials($requestParams);
        if (!$requestCredentials) {
            return self::NO_REQUEST_BUYER;
        }
        foreach ($requestCredentials as $credential) {
            if (in_array($credential, $cartCredentials, true)) {
                return self::MATCH;
            }
        }
        return self::MISMATCH;
    }

    /**
     * params.header.from is Gateway's Identity::toArray(): a "data" entry, then one entry per From credential, each
     * with "domain" and "value" (and its own "data"). Entries are read whatever their key; only "domain" and "value"
     * are used.
     *
     * @param array $params
     * @return array<int, array{0: string, 1: string}> [domain, identity] pairs, normalized
     */
    private function getCredentials(array $params): array
    {
        $from = $params['header']['from'] ?? null;
        if (!is_array($from)) {
            return [];
        }
        $credentials = [];
        foreach ($from as $key => $credential) {
            if ($key === 'data' || !is_array($credential) || !isset($credential['value'])
                || !is_scalar($credential['value'])
            ) {
                continue;
            }
            $identity = $this->normalize((string) $credential['value']);
            $domain = isset($credential['domain']) && is_scalar($credential['domain'])
                ? $this->normalize((string) $credential['domain'])
                : '';
            // Without a domain the identity could belong to any numbering scheme: it is not compared.
            if ($identity !== '' && $domain !== '') {
                $credentials[] = [$domain, $identity];
            }
        }
        return $credentials;
    }

    /**
     * cXML compares credential domains and identities without regard to case.
     *
     * @param string $value
     * @return string
     */
    private function normalize(string $value): string
    {
        return strtolower(trim($value));
    }
}
