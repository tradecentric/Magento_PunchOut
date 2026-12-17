<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Test\Unit\Model\QuoteAccess;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Punchout2Go\Punchout\Model\QuoteAccess\QuoteLookup;

class QuoteLookupTest extends TestCase
{
    /** @var AdapterInterface|MockObject */
    private $connection;

    /** @var QuoteLookup */
    private $lookup;

    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'where', 'order', 'distinct'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->lookup = new QuoteLookup($resource, new Json());
    }

    public function testGetQuotesReadsStoreAndCustomer(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['entity_id' => '10', 'store_id' => '2', 'customer_id' => null],
            ['entity_id' => '11', 'store_id' => '1', 'customer_id' => '5'],
        ]);

        $this->assertSame(
            [10 => ['store_id' => 2, 'customer_id' => 0], 11 => ['store_id' => 1, 'customer_id' => 5]],
            $this->lookup->getQuotes([10, 11])
        );
    }

    public function testGetCreateParamsCountsOnlyCreateSessions(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['entity_id' => '1', 'quote_id' => '10', 'params' => '{"operation":"create","n":1}'],
            ['entity_id' => '2', 'quote_id' => '10', 'params' => '{"operation":"edit","n":2}'],
            ['entity_id' => '3', 'quote_id' => '11', 'params' => '{"operation":"edit"}'],
            ['entity_id' => '4', 'quote_id' => '12', 'params' => '{"operation":"inspect"}'],
            ['entity_id' => '5', 'quote_id' => '13', 'params' => '{"n":5}'],
            ['entity_id' => '6', 'quote_id' => '14', 'params' => 'not json'],
            ['entity_id' => '7', 'quote_id' => '15', 'params' => null],
            ['entity_id' => '8', 'quote_id' => '16', 'params' => '"a string"'],
        ]);

        $this->assertSame(
            [10 => ['operation' => 'create', 'n' => 1], 13 => ['n' => 5]],
            $this->lookup->getCreateParams([10, 11, 12, 13, 14, 15, 16])
        );
    }

    public function testGetCreateParamsUsesTheLatestCreateSession(): void
    {
        $this->connection->method('fetchAll')->willReturn([
            ['entity_id' => '1', 'quote_id' => '10', 'params' => '{"operation":"create","n":1}'],
            ['entity_id' => '2', 'quote_id' => '10', 'params' => '{"operation":"create","n":2}'],
        ]);

        $this->assertSame([10 => ['operation' => 'create', 'n' => 2]], $this->lookup->getCreateParams([10]));
    }

    public function testGetOrderedQuoteIdsCountsCartsWhoseRemainingLinesWereAllOrdered(): void
    {
        // Lines: cart 10 has 100 and 101, cart 11 has 110 and 111, cart 12 has 120. Cart 13 has no lines.
        $this->connection->method('fetchAll')->willReturn([
            ['item_id' => '100', 'quote_id' => '10'],
            ['item_id' => '101', 'quote_id' => '10'],
            ['item_id' => '110', 'quote_id' => '11'],
            ['item_id' => '111', 'quote_id' => '11'],
            ['item_id' => '120', 'quote_id' => '12'],
        ]);
        $this->connection->method('fetchCol')->willReturnOnConsecutiveCalls(
            ['100', '101', '110'], // order items placed from these lines
            ['13']                 // carts without lines that have an order
        );

        $this->assertSame([10, 13], $this->lookup->getOrderedQuoteIds([10, 11, 12, 13, 14]));
    }

    public function testEmptyInputMakesNoQuery(): void
    {
        $this->connection->expects($this->never())->method('select');

        $this->assertSame([], $this->lookup->getQuotes([]));
        $this->assertSame([], $this->lookup->getCreateParams([]));
        $this->assertSame([], $this->lookup->getOrderedQuoteIds([]));
    }
}
