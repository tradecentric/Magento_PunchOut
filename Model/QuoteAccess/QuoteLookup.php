<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\QuoteAccess;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Reads what the edit/inspect checks need about the quotes a request names: their store and customer, the PunchOut
 * session that created them, and whether they were ordered.
 *
 * Reads the tables directly. A quote can have several punchout_quote rows: one for the session that created it, and
 * one for every edit or inspect session that later named it. The repository returns only one of them.
 *
 * Uses the same definitions as Magento_PurchaseOrder's QuoteReferenceLookup.
 */
class QuoteLookup
{
    /**
     * Every start operation other than these counts as a create (Session::initQuote()).
     */
    private const NON_CREATING_OPERATIONS = ['edit', 'inspect'];

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var Json
     */
    private $json;

    /**
     * @param ResourceConnection $resource
     * @param Json $json
     */
    public function __construct(ResourceConnection $resource, Json $json)
    {
        $this->resource = $resource;
        $this->json = $json;
    }

    /**
     * @param int[] $quoteIds
     * @return array<int, array{store_id: int, customer_id: int}> by quote id, for the quotes that exist; a guest
     *     quote has customer id 0
     */
    public function getQuotes(array $quoteIds): array
    {
        if (!$quoteIds) {
            return [];
        }
        $connection = $this->resource->getConnection('checkout');
        $select = $connection->select()
            ->from($this->resource->getTableName('quote', 'checkout'), ['entity_id', 'store_id', 'customer_id'])
            ->where('entity_id IN (?)', $quoteIds);
        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[(int) $row['entity_id']] = [
                'store_id' => (int) $row['store_id'],
                'customer_id' => (int) $row['customer_id'],
            ];
        }
        return $result;
    }

    /**
     * A quote counts as created by PunchOut when a punchout_quote row binds it to a session that started with a
     * create operation. Rows written by edit or inspect sessions do not count: those sessions take their quote id
     * from the request, so they can be bound to a quote PunchOut never created.
     *
     * @param int[] $quoteIds
     * @return array<int, array> by quote id, the params of the latest create session bound to it; quotes no create
     *     session is bound to are left out
     */
    public function getCreateParams(array $quoteIds): array
    {
        if (!$quoteIds) {
            return [];
        }
        $connection = $this->resource->getConnection('checkout');
        $select = $connection->select()
            ->from($this->resource->getTableName('punchout_quote', 'checkout'), ['entity_id', 'quote_id', 'params'])
            ->where('quote_id IN (?)', $quoteIds)
            ->order('entity_id ASC');
        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $params = $this->getCreatingSessionParams($row['params'] ?? null);
            if ($params !== null) {
                $result[(int) $row['quote_id']] = $params;
            }
        }
        return $result;
    }

    /**
     * A cart counts as ordered when every one of its remaining lines has an order item placed from it, or, when it
     * has no lines, when an order was placed from it. Magento_PurchaseOrder removes the lines a purchase order does
     * not name when it places the order, so in practice a cart counts as ordered once any order is placed from it.
     *
     * @param int[] $quoteIds
     * @return int[] the quotes that were ordered
     */
    public function getOrderedQuoteIds(array $quoteIds): array
    {
        if (!$quoteIds) {
            return [];
        }
        $itemsByQuote = $this->getLineIdsByQuote($quoteIds);
        $orderedItems = array_flip($this->getOrderedQuoteItemIds(array_merge([], ...array_values($itemsByQuote))));

        $ordered = [];
        foreach ($itemsByQuote as $quoteId => $itemIds) {
            if (!array_diff_key(array_flip($itemIds), $orderedItems)) {
                $ordered[] = $quoteId;
            }
        }
        $withoutLines = array_values(array_diff($quoteIds, array_keys($itemsByQuote)));
        return array_merge($ordered, $this->getQuoteIdsWithOrder($withoutLines));
    }

    /**
     * Only top-level lines: a configurable or bundle line's children are ordered with it.
     *
     * @param int[] $quoteIds
     * @return array<int, int[]> line ids by quote id, for the quotes that have lines
     */
    private function getLineIdsByQuote(array $quoteIds): array
    {
        $connection = $this->resource->getConnection('checkout');
        $select = $connection->select()
            ->from($this->resource->getTableName('quote_item', 'checkout'), ['item_id', 'quote_id'])
            ->where('quote_id IN (?)', $quoteIds)
            ->where('parent_item_id IS NULL');
        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[(int) $row['quote_id']][] = (int) $row['item_id'];
        }
        return $result;
    }

    /**
     * @param int[] $quoteItemIds
     * @return int[] the quote item ids an order item was placed from
     */
    private function getOrderedQuoteItemIds(array $quoteItemIds): array
    {
        if (!$quoteItemIds) {
            return [];
        }
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->distinct()
            ->from($this->resource->getTableName('sales_order_item', 'sales'), ['quote_item_id'])
            ->where('quote_item_id IN (?)', $quoteItemIds);
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * @param int[] $quoteIds
     * @return int[] the quotes an order was placed from
     */
    private function getQuoteIdsWithOrder(array $quoteIds): array
    {
        if (!$quoteIds) {
            return [];
        }
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->distinct()
            ->from($this->resource->getTableName('sales_order', 'sales'), ['quote_id'])
            ->where('quote_id IN (?)', $quoteIds);
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * Rows whose params cannot be read do not count, so an unreadable row never lets a quote through.
     *
     * @param string|null $serializedParams
     * @return array|null the params, or null when the row is not a create session
     */
    private function getCreatingSessionParams(?string $serializedParams): ?array
    {
        if ($serializedParams === null || $serializedParams === '') {
            return null;
        }
        try {
            $params = $this->json->unserialize($serializedParams);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        if (!is_array($params)) {
            return null;
        }
        return in_array((string) ($params['operation'] ?? ''), self::NON_CREATING_OPERATIONS, true) ? null : $params;
    }
}
