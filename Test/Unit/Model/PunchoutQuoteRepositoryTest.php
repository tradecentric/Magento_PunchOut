<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Punchout2Go\Punchout\Api\Data\PunchoutQuoteInterfaceFactory;
use Punchout2Go\Punchout\Model\PunchoutQuote;
use Punchout2Go\Punchout\Model\PunchoutQuoteRepository;
use Punchout2Go\Punchout\Model\ResourceModel\PunchoutQuote as PunchoutQuoteResource;

class PunchoutQuoteRepositoryTest extends TestCase
{
    public function testGetByQuoteIdReturnsTheCachedRowForThatQuote(): void
    {
        $rows = [
            100 => $this->row(1, 100, 'sid-a'),
            200 => $this->row(2, 200, 'sid-b'),
        ];
        $resource = $this->createMock(PunchoutQuoteResource::class);
        $loaded = [];
        $resource->method('load')->willReturnCallback(
            function ($entity, $quoteId) use (&$loaded, $resource) {
                $loaded[] = $quoteId;
                return $resource;
            }
        );
        $factory = $this->createMock(PunchoutQuoteInterfaceFactory::class);
        $factory->method('create')->willReturnOnConsecutiveCalls($rows[100], $rows[200]);
        $repository = new PunchoutQuoteRepository($resource, $factory);

        $this->assertSame($rows[100], $repository->getByQuoteId(100));
        $this->assertSame($rows[200], $repository->getByQuoteId(200));
        // Entity ids (1, 2) differ from quote ids: the cache must be read by quote id.
        $this->assertSame($rows[100], $repository->getByQuoteId(100));
        $this->assertSame($rows[200], $repository->getByQuoteId(200));
        $this->assertSame([100, 200], $loaded);
    }

    private function row(int $entityId, int $quoteId, string $sid): PunchoutQuote
    {
        $row = $this->createMock(PunchoutQuote::class);
        $row->method('getId')->willReturn($entityId);
        $row->method('getQuoteId')->willReturn($quoteId);
        $row->method('getPunchoutSessionId')->willReturn($sid);
        return $row;
    }
}
