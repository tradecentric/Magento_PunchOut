<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Test\Unit\Model\QuoteAccess;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Punchout2Go\Punchout\Helper\Data as DataHelper;
use Punchout2Go\Punchout\Model\QuoteAccess\BuyerMatcher;
use Punchout2Go\Punchout\Model\QuoteAccess\Guard;
use Punchout2Go\Punchout\Model\QuoteAccess\QuoteLookup;

class GuardTest extends TestCase
{
    private const WEBSITE = 1;
    private const OTHER_WEBSITE = 2;
    /** Store id => website id. Store 99 does not exist. */
    private const STORES = [1 => self::WEBSITE, 2 => self::WEBSITE, 3 => self::OTHER_WEBSITE];

    /** @var QuoteLookup|MockObject */
    private $lookup;

    /** @var DataHelper|MockObject */
    private $helper;

    /** @var LoggerInterface|MockObject */
    private $logger;

    /** @var array<int, array{store_id: int, customer_id: int}> */
    private $quotes = [];

    /** @var array<int, array> */
    private $createParams = [];

    /** @var int[] */
    private $ordered = [];

    /** @var bool[] by store id */
    private $reorderAllowed = [];

    /** @var Guard */
    private $guard;

    protected function setUp(): void
    {
        $this->lookup = $this->createMock(QuoteLookup::class);
        $this->lookup->method('getQuotes')->willReturnCallback(function (array $ids): array {
            return array_intersect_key($this->quotes, array_flip($ids));
        });
        $this->lookup->method('getCreateParams')->willReturnCallback(function (array $ids): array {
            return array_intersect_key($this->createParams, array_flip($ids));
        });
        $this->lookup->method('getOrderedQuoteIds')->willReturnCallback(function (array $ids): array {
            return array_values(array_intersect($this->ordered, $ids));
        });

        $this->helper = $this->createMock(DataHelper::class);
        $this->helper->method('isReorderAllowed')->willReturnCallback(function ($storeId): bool {
            return $this->reorderAllowed[(int) $storeId] ?? false;
        });

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($storeId): StoreInterface {
            $storeId = $storeId === null ? 1 : (int) $storeId;
            if (!isset(self::STORES[$storeId])) {
                throw new NoSuchEntityException(__('No such store'));
            }
            $store = $this->createMock(StoreInterface::class);
            $store->method('getWebsiteId')->willReturn(self::STORES[$storeId]);
            return $store;
        });

        $this->logger = $this->createMock(LoggerInterface::class);
        $this->guard = new Guard($this->lookup, new BuyerMatcher(), $this->helper, $storeManager, $this->logger);
    }

    public function testOpensAGuestCartCreatedByPunchoutForTheSameBuyer(): void
    {
        $this->addPunchoutCart(10, 0);

        $this->assertSame(10, $this->guard->resolveEditTarget([10], 'edit', null, $this->buyer('acme')));
    }

    public function testOpensTheCustomersOwnCartInLoginMode(): void
    {
        $this->addPunchoutCart(10, 5);

        $this->assertSame(10, $this->guard->resolveEditTarget([10], 'inspect', 5, $this->buyer('acme')));
    }

    /**
     * @dataProvider refusedCartProvider
     */
    public function testRefusesCart(callable $arrange, ?int $customerId, string $reason): void
    {
        $arrange($this);
        $this->expectRefusal([10 => $reason]);

        $this->guard->resolveEditTarget([10], 'edit', $customerId, $this->buyer('acme'));
    }

    public static function refusedCartProvider(): array
    {
        return [
            'quote does not exist' => [
                static function (): void {
                },
                null,
                Guard::REASON_NOT_FOUND,
            ],
            'quote not created by a PunchOut create session (no row, or only edit/inspect rows)' => [
                static function (self $test): void {
                    $test->quotes[10] = ['store_id' => 1, 'customer_id' => 0];
                },
                null,
                Guard::REASON_NOT_CREATED_BY_PUNCHOUT,
            ],
            'anonymous session naming a customer cart' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 5);
                },
                null,
                Guard::REASON_CUSTOMER_CART,
            ],
            'login session naming another customer cart' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 6);
                },
                5,
                Guard::REASON_OTHER_CUSTOMER,
            ],
            'login session naming a guest cart' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 0);
                },
                5,
                Guard::REASON_OTHER_CUSTOMER,
            ],
            'login session without a customer' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 0);
                },
                0,
                Guard::REASON_NO_CUSTOMER,
            ],
            'cart in another website' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 0, 3);
                },
                null,
                Guard::REASON_OTHER_WEBSITE,
            ],
            'cart in a store that no longer exists' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 0, 99);
                },
                null,
                Guard::REASON_OTHER_WEBSITE,
            ],
            'cart ordered in full, Allow Reorder off' => [
                static function (self $test): void {
                    $test->addPunchoutCart(10, 0);
                    $test->ordered = [10];
                },
                null,
                Guard::REASON_ORDERED,
            ],
        ];
    }

    public function testOpensACartInAnotherStoreViewOfTheSameWebsite(): void
    {
        $this->addPunchoutCart(10, 0, 2);

        $this->assertSame(10, $this->guard->resolveEditTarget([10], 'edit', null, $this->buyer('acme')));
    }

    public function testOpensACartOrderedInFullWhereAllowReorderIsOnForTheCartsStoreView(): void
    {
        $this->addPunchoutCart(10, 0, 2);
        $this->ordered = [10];
        $this->reorderAllowed = [2 => true];

        $this->assertSame(10, $this->guard->resolveEditTarget([10], 'edit', null, $this->buyer('acme')));
    }

    public function testRefusesLinesThatNameSeveralCarts(): void
    {
        $this->addPunchoutCart(10, 0);
        $this->addPunchoutCart(11, 0);
        $this->expectRefusal(Guard::REASON_SEVERAL_CARTS);

        $this->guard->resolveEditTarget([10, 11], 'edit', null, $this->buyer('acme'));
    }

    public function testLinesThatNameTheSameCartMoreThanOnceCountAsOneCart(): void
    {
        $this->addPunchoutCart(11, 0);

        $this->assertSame(11, $this->guard->resolveEditTarget([11, 0, 11], 'edit', null, $this->buyer('acme')));
    }

    public function testRefusesARequestWithoutCartReferences(): void
    {
        $this->expectRefusal(Guard::REASON_NO_REFERENCE);

        $this->guard->resolveEditTarget([], 'edit', null, $this->buyer('acme'));
    }

    public function testRefusalMessageNamesNoCart(): void
    {
        try {
            $this->guard->resolveEditTarget([4711], 'edit', null, []);
            $this->fail('Expected a refusal');
        } catch (LocalizedException $e) {
            $this->assertSame(Guard::REFUSAL_MESSAGE, $e->getMessage());
            $this->assertStringNotContainsString('4711', $e->getMessage());
        }
    }

    public function testRefusesADifferentBuyer(): void
    {
        $this->addPunchoutCart(10, 0);
        $this->expectRefusal([10 => Guard::REASON_OTHER_BUYER]);

        $this->guard->resolveEditTarget([10], 'edit', null, $this->buyer('other'));
    }

    public function testRefusesARequestWithoutABuyerForACartThatHasOne(): void
    {
        $this->addPunchoutCart(10, 0);
        $this->expectRefusal([10 => Guard::REASON_NO_REQUEST_BUYER]);

        $this->guard->resolveEditTarget([10], 'edit', null, ['operation' => 'edit']);
    }

    public function testComparesTheBuyerWithoutRegardToCase(): void
    {
        $this->addPunchoutCart(10, 0);

        $this->assertSame(10, $this->guard->resolveEditTarget([10], 'edit', null, $this->buyer('ACME ')));
    }

    public function testOpensACartWhoseSessionHadNoBuyerAndLogsAWarning(): void
    {
        $this->addPunchoutCart(10, 0);
        $this->createParams[10] = ['operation' => 'create'];
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('no buyer credential'), ['operation' => 'edit', 'quote_id' => 10]);

        $this->assertSame(10, $this->guard->resolveEditTarget([10], 'edit', null, $this->buyer('other')));
    }

    public function testDoesNotLookUpOrdersForCartsWhereAllowReorderIsOn(): void
    {
        $this->addPunchoutCart(11, 0, 2);
        $this->reorderAllowed = [2 => true];
        $lookup = $this->createMock(QuoteLookup::class);
        $lookup->method('getQuotes')->willReturn($this->quotes);
        $lookup->method('getCreateParams')->willReturn($this->createParams);
        $lookup->expects($this->once())->method('getOrderedQuoteIds')->with([])->willReturn([]);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(self::WEBSITE);
        $storeManager->method('getStore')->willReturn($store);
        $guard = new Guard($lookup, new BuyerMatcher(), $this->helper, $storeManager, $this->logger);

        $this->assertSame(11, $guard->resolveEditTarget([11], 'edit', null, $this->buyer('acme')));
    }

    /**
     * @dataProvider restartProvider
     */
    public function testRestart(array $storedParams, array $requestParams, bool $allowed): void
    {
        $this->logger->expects($allowed ? $this->never() : $this->once())->method('warning');

        $this->assertSame($allowed, $this->guard->isRestartAllowed($storedParams, $requestParams));
    }

    public static function restartProvider(): array
    {
        $acme = self::buyerParams('acme');
        $other = self::buyerParams('other');
        return [
            'create again, same buyer' => [['operation' => 'create'] + $acme, ['operation' => 'create'] + $acme, true],
            'missing operation counts as create' => [$acme, ['operation' => 'create'] + $acme, true],
            'unknown operation counts as create' => [['operation' => 'create'] + $acme, ['operation' => 'x'] + $acme, true],
            'edit again, same buyer' => [['operation' => 'edit'] + $acme, ['operation' => 'edit'] + $acme, true],
            'inspect again, same buyer' => [['operation' => 'inspect'] + $acme, ['operation' => 'inspect'] + $acme, true],
            'first start had no buyer (OCI)' => [['operation' => 'create'], ['operation' => 'create'] + $other, true],
            'edit restarted as create' => [['operation' => 'edit'] + $acme, ['operation' => 'create'] + $acme, false],
            'inspect restarted as create' => [['operation' => 'inspect'] + $acme, $acme, false],
            'create restarted as edit' => [['operation' => 'create'] + $acme, ['operation' => 'edit'] + $acme, false],
            'edit restarted as inspect' => [['operation' => 'edit'] + $acme, ['operation' => 'inspect'] + $acme, false],
            'other buyer' => [['operation' => 'create'] + $acme, ['operation' => 'create'] + $other, false],
            'no buyer on the restart' => [['operation' => 'create'] + $acme, ['operation' => 'create'], false],
        ];
    }

    /**
     * @param int $quoteId
     * @param int $customerId
     * @param int $storeId
     */
    private function addPunchoutCart(int $quoteId, int $customerId, int $storeId = 1): void
    {
        $this->quotes[$quoteId] = ['store_id' => $storeId, 'customer_id' => $customerId];
        $this->createParams[$quoteId] = ['operation' => 'create'] + $this->buyer('acme');
    }

    /**
     * @param string $identity
     * @return array params carrying a From credential, shaped like Gateway's Identity::toArray()
     */
    private function buyer(string $identity): array
    {
        return ['operation' => 'edit'] + self::buyerParams($identity);
    }

    /**
     * @param string $identity
     * @return array params.header.from shaped like Gateway's Identity::toArray()
     */
    private static function buyerParams(string $identity): array
    {
        return [
            'header' => ['from' => [
                'data' => ['identity' => $identity],
                0 => ['data' => [], 'value' => $identity, 'domain' => 'NetworkID'],
            ]],
        ];
    }

    /**
     * @param array|string $refused the reason by quote id, or REASON_NO_REFERENCE
     */
    private function expectRefusal($refused): void
    {
        $this->logger->expects($this->once())->method('warning')->with(
            $this->stringContains('edit/inspect refused'),
            $this->callback(function (array $context) use ($refused): bool {
                $this->assertSame($refused, $context['refused']);
                return true;
            })
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(Guard::REFUSAL_MESSAGE);
    }
}
