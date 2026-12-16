<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\QuoteAccess;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Punchout2Go\Punchout\Helper\Data as DataHelper;

/**
 * Decides which carts a PunchOut session may open.
 *
 * - A session id that already started may only start again with the same operation and buyer.
 * - Edit and inspect take the cart from the "{quote_id}/{item_id}" references on the request's cart lines, which
 *   must all name the same cart. It opens only if a PunchOut create session in the same website created it, it
 *   belongs to the session's shopper (a guest cart for an anonymous session, the customer's own cart otherwise), it
 *   was not ordered in full (unless Magento_PurchaseOrder's Allow Reorder is on for the cart's store view), and the
 *   request comes from the buyer organisation whose session created it (when that session has a From credential).
 *
 * The checks are always on, as in Magento_PurchaseOrder. Refusals give the shopper one generic message that names no
 * cart; the reason goes to the log only.
 */
class Guard
{
    public const OPERATION_CREATE = 'create';
    public const OPERATION_EDIT = 'edit';
    public const OPERATION_INSPECT = 'inspect';

    public const REFUSAL_MESSAGE = 'This cart can\'t be opened in this PunchOut session.';

    public const REASON_NO_REFERENCE = 'no_cart_reference';
    public const REASON_SEVERAL_CARTS = 'several_carts';
    public const REASON_NOT_FOUND = 'cart_not_found';
    public const REASON_OTHER_WEBSITE = 'other_website';
    public const REASON_CUSTOMER_CART = 'customer_cart';
    public const REASON_NO_CUSTOMER = 'no_customer';
    public const REASON_OTHER_CUSTOMER = 'other_customer';
    public const REASON_NOT_CREATED_BY_PUNCHOUT = 'not_created_by_punchout';
    public const REASON_ORDERED = 'ordered';
    public const REASON_OTHER_BUYER = 'other_buyer';
    public const REASON_NO_REQUEST_BUYER = 'no_buyer_in_request';

    /**
     * @var QuoteLookup
     */
    private $lookup;

    /**
     * @var BuyerMatcher
     */
    private $buyerMatcher;

    /**
     * @var DataHelper
     */
    private $helper;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param QuoteLookup $lookup
     * @param BuyerMatcher $buyerMatcher
     * @param DataHelper $helper
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        QuoteLookup $lookup,
        BuyerMatcher $buyerMatcher,
        DataHelper $helper,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger
    ) {
        $this->lookup = $lookup;
        $this->buyerMatcher = $buyerMatcher;
        $this->helper = $helper;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
    }

    /**
     * Every start operation other than edit and inspect is a create.
     *
     * @param string $operation
     * @return string one of the OPERATION_ constants
     */
    public static function normalizeOperation(string $operation): string
    {
        return in_array($operation, [self::OPERATION_EDIT, self::OPERATION_INSPECT], true)
            ? $operation
            : self::OPERATION_CREATE;
    }

    /**
     * Whether a session id that already has a punchout_quote row may start again: only with the operation it first
     * started with, and, when that start had a buyer credential, for the same buyer.
     *
     * @param array $storedParams the params stored when the session id first started
     * @param array $requestParams the params of the new start
     * @return bool
     */
    public function isRestartAllowed(array $storedParams, array $requestParams): bool
    {
        $stored = self::normalizeOperation((string) ($storedParams['operation'] ?? ''));
        $requested = self::normalizeOperation((string) ($requestParams['operation'] ?? ''));
        if ($stored !== $requested) {
            $reason = 'operation';
        } else {
            $buyer = $this->buyerMatcher->compare($storedParams, $requestParams);
            $reason = in_array($buyer, [BuyerMatcher::MISMATCH, BuyerMatcher::NO_REQUEST_BUYER], true) ? $buyer : null;
        }
        if ($reason === null) {
            return true;
        }
        $this->logger->warning(
            'PunchOut session start refused: the session id already started with a different operation or buyer.',
            ['stored_operation' => $stored, 'operation' => $requested, 'reason' => $reason]
        );
        return false;
    }

    /**
     * @param int[] $quoteIds the quotes the request's cart lines reference
     * @param string $operation edit or inspect
     * @param int|null $customerId the session's customer; null for an anonymous session
     * @param array $requestParams the params of the edit or inspect request
     * @return int the cart, when the lines name exactly one and it passes every check
     * @throws LocalizedException otherwise
     */
    public function resolveEditTarget(array $quoteIds, string $operation, ?int $customerId, array $requestParams): int
    {
        $quoteIds = array_values(array_unique(array_filter(
            array_map('intval', $quoteIds),
            static function (int $quoteId): bool {
                return $quoteId > 0;
            }
        )));
        if (count($quoteIds) !== 1) {
            $this->refuse($operation, $quoteIds ? self::REASON_SEVERAL_CARTS : self::REASON_NO_REFERENCE);
        }
        $quoteId = $quoteIds[0];
        $quotes = $this->lookup->getQuotes($quoteIds);
        $createParams = $this->lookup->getCreateParams(array_keys($quotes));
        $ordered = array_flip(
            $this->lookup->getOrderedQuoteIds($this->getQuoteIdsToCheckForOrders($quotes, $createParams))
        );

        $reason = $this->getRefusalReason(
            $quotes[$quoteId] ?? null,
            isset($createParams[$quoteId]),
            isset($ordered[$quoteId]),
            $this->getWebsiteId(null),
            $customerId
        ) ?? $this->checkBuyer($quoteId, $createParams[$quoteId], $requestParams, $operation);
        if ($reason !== null) {
            $this->refuse($operation, [$quoteId => $reason]);
        }
        return $quoteId;
    }

    /**
     * @param string $operation
     * @param array|string $refused the reason by quote id, or a reason that applies to the whole request
     * @return void
     * @throws LocalizedException always
     */
    private function refuse(string $operation, $refused): void
    {
        $this->logger->warning(
            'PunchOut edit/inspect refused: the cart the request names can\'t be opened in this session.',
            ['operation' => $operation, 'refused' => $refused]
        );
        throw new LocalizedException(__(self::REFUSAL_MESSAGE));
    }

    /**
     * @param array|null $quote the quote's store and customer, or null when it does not exist
     * @param bool $createdByPunchout
     * @param bool $ordered whether the cart was ordered in full, where Allow Reorder is off
     * @param int|null $websiteId the current website
     * @param int|null $customerId the session's customer; null for an anonymous session
     * @return string|null the reason the cart is refused, or null when these checks pass
     */
    private function getRefusalReason(
        ?array $quote,
        bool $createdByPunchout,
        bool $ordered,
        ?int $websiteId,
        ?int $customerId
    ): ?string {
        if ($quote === null) {
            return self::REASON_NOT_FOUND;
        }
        // Magento shares and moves quotes across a website's store views, so the website is compared.
        if ($websiteId === null || $this->getWebsiteId($quote['store_id']) !== $websiteId) {
            return self::REASON_OTHER_WEBSITE;
        }
        $ownerReason = $this->getOwnerRefusalReason($quote['customer_id'], $customerId);
        if ($ownerReason !== null) {
            return $ownerReason;
        }
        if (!$createdByPunchout) {
            return self::REASON_NOT_CREATED_BY_PUNCHOUT;
        }
        if ($ordered) {
            return self::REASON_ORDERED;
        }
        return null;
    }

    /**
     * Carts in a store view where Magento_PurchaseOrder's Allow Reorder is on may be reopened after an order, so they
     * are not looked up.
     *
     * @param array $quotes by quote id
     * @param array $createParams by quote id, for the carts a create session made
     * @return int[]
     */
    private function getQuoteIdsToCheckForOrders(array $quotes, array $createParams): array
    {
        $quoteIds = [];
        foreach (array_keys($createParams) as $quoteId) {
            if (!$this->helper->isReorderAllowed($quotes[$quoteId]['store_id'])) {
                $quoteIds[] = $quoteId;
            }
        }
        return $quoteIds;
    }

    /**
     * @param int $quoteCustomerId 0 for a guest quote
     * @param int|null $customerId the session's customer; null for an anonymous session
     * @return string|null
     */
    private function getOwnerRefusalReason(int $quoteCustomerId, ?int $customerId): ?string
    {
        if ($customerId === null) {
            return $quoteCustomerId === 0 ? null : self::REASON_CUSTOMER_CART;
        }
        if ($customerId <= 0) {
            return self::REASON_NO_CUSTOMER;
        }
        return $quoteCustomerId === $customerId ? null : self::REASON_OTHER_CUSTOMER;
    }

    /**
     * Same rule as Magento_PurchaseOrder's buyer check: when the session that created the cart has a From credential,
     * the request must carry the same one.
     *
     * @param int $quoteId
     * @param array $createParams the params of the PunchOut session that created the cart
     * @param array $requestParams
     * @param string $operation
     * @return string|null the reason the cart is refused, or null when the buyer matches
     */
    private function checkBuyer(int $quoteId, array $createParams, array $requestParams, string $operation): ?string
    {
        $result = $this->buyerMatcher->compare($createParams, $requestParams);
        if ($result === BuyerMatcher::NO_CART_BUYER) {
            $this->logger->warning(
                'PunchOut edit/inspect: the session that created the cart has no buyer credential, so the buyer was '
                . 'not compared.',
                ['operation' => $operation, 'quote_id' => $quoteId]
            );
            return null;
        }
        if ($result === BuyerMatcher::NO_REQUEST_BUYER) {
            return self::REASON_NO_REQUEST_BUYER;
        }
        return $result === BuyerMatcher::MATCH ? null : self::REASON_OTHER_BUYER;
    }

    /**
     * @param int|null $storeId null for the current store
     * @return int|null null when the store does not exist
     */
    private function getWebsiteId(?int $storeId): ?int
    {
        try {
            return (int) $this->storeManager->getStore($storeId)->getWebsiteId();
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }
}
