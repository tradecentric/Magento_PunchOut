<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Test\Unit\Model;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\State;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Session\Config\ConfigInterface;
use Magento\Framework\Session\SaveHandlerInterface;
use Magento\Framework\Session\SessionStartChecker;
use Magento\Framework\Session\SidResolverInterface;
use Magento\Framework\Session\Storage;
use Magento\Framework\Session\ValidatorInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address as CustomerAddressConverter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Punchout2Go\Punchout\Api\Data\PunchoutQuoteInterfaceFactory;
use Punchout2Go\Punchout\Api\EntityHandlerInterface;
use Punchout2Go\Punchout\Api\LoggerInterface;
use Punchout2Go\Punchout\Api\PunchoutQuoteRepositoryInterface;
use Punchout2Go\Punchout\Api\SessionContainerInterface;
use Punchout2Go\Punchout\Api\SessionContainerInterfaceFactory;
use Punchout2Go\Punchout\Helper\Data as DataHelper;
use Punchout2Go\Punchout\Model\PunchoutQuote;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface as PsrLoggerInterface;
use Punchout2Go\Punchout\Model\QuoteAccess\BuyerMatcher;
use Punchout2Go\Punchout\Model\QuoteAccess\Guard;
use Punchout2Go\Punchout\Model\QuoteAccess\QuoteLookup;
use Punchout2Go\Punchout\Model\ReturnUrl\Validator as ReturnUrlValidator;
use Punchout2Go\Punchout\Model\Session;
use Punchout2Go\Punchout\Model\Session\SessionEditStatus;
use Punchout2Go\Punchout\Model\System\Config\Source\Login;

/**
 * Session start: a session id that already started keeps its stored params and can't change operation, and edit and
 * inspect open only the cart the guard resolves.
 */
class SessionTest extends TestCase
{
    private const SID = 'sid-1';

    /** @var PunchoutQuoteRepositoryInterface|MockObject */
    private $punchoutQuoteRepository;

    /** @var PunchoutQuoteInterfaceFactory|MockObject */
    private $punchoutQuoteFactory;

    /** @var EntityHandlerInterface|MockObject */
    private $preLoginCollector;

    /** @var EntityHandlerInterface|MockObject */
    private $postLoginCollector;

    /** @var Guard|MockObject */
    private $guard;

    /** @var DataHelper|MockObject */
    private $helper;

    /** @var CustomerSession|MockObject */
    private $customerSession;

    /** @var CartRepositoryInterface|MockObject */
    private $cartRepository;

    /** @var SessionContainerInterface|MockObject */
    private $container;

    /** @var CookieManagerInterface|MockObject */
    private $cookieManager;

    /** @var Session */
    private $session;

    protected function setUp(): void
    {
        $this->punchoutQuoteRepository = $this->createMock(PunchoutQuoteRepositoryInterface::class);
        $this->punchoutQuoteFactory = $this->createMock(PunchoutQuoteInterfaceFactory::class);
        $this->preLoginCollector = $this->createMock(EntityHandlerInterface::class);
        $this->postLoginCollector = $this->createMock(EntityHandlerInterface::class);
        $this->guard = $this->createMock(Guard::class);
        $this->helper = $this->createMock(DataHelper::class);
        $this->helper->method('isPunchoutActive')->willReturn(true);
        $this->customerSession = $this->createMock(CustomerSession::class);
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->cookieManager = $this->createMock(CookieManagerInterface::class);

        $returnUrlValidator = $this->createMock(ReturnUrlValidator::class);
        $returnUrlValidator->method('isUsable')->willReturn(true);

        $sessionStartChecker = $this->createMock(SessionStartChecker::class);
        $sessionStartChecker->method('check')->willReturn(false);

        $this->container = $this->createMock(SessionContainerInterface::class);
        $containerFactory = $this->createMock(SessionContainerInterfaceFactory::class);
        $containerFactory->method('create')->willReturnCallback(function (array $data) {
            $this->container->method('getSession')->willReturn($data['session']);
            $this->container->method('getCustomer')->willReturn($data['customer']);
            return $this->container;
        });

        $customerFactory = $this->createMock(CustomerInterfaceFactory::class);
        $customerFactory->method('create')->willReturn($this->createMock(CustomerInterface::class));

        $cookieMetadata = $this->createMock(PublicCookieMetadata::class);
        foreach (['setDuration', 'setPath', 'setDomain', 'setSecure', 'setHttpOnly'] as $method) {
            $cookieMetadata->method($method)->willReturnSelf();
        }
        $cookieMetadataFactory = $this->createMock(CookieMetadataFactory::class);
        $cookieMetadataFactory->method('createPublicCookieMetadata')->willReturn($cookieMetadata);

        $this->session = new Session(
            $this->createMock(Http::class),
            $this->createMock(SidResolverInterface::class),
            $this->createMock(ConfigInterface::class),
            $this->createMock(SaveHandlerInterface::class),
            $this->createMock(ValidatorInterface::class),
            new Storage(),
            $this->cookieManager,
            $cookieMetadataFactory,
            $this->createMock(State::class),
            $this->createMock(LoggerInterface::class),
            $this->preLoginCollector,
            $this->postLoginCollector,
            $this->createMock(EventManager::class),
            $this->customerSession,
            $this->createMock(CheckoutSession::class),
            $this->helper,
            $containerFactory,
            $this->cartRepository,
            $this->createMock(CartManagementInterface::class),
            new SessionEditStatus(),
            $this->createMock(AddressRepositoryInterface::class),
            $this->createMock(CustomerAddressConverter::class),
            $customerFactory,
            $this->punchoutQuoteRepository,
            $this->punchoutQuoteFactory,
            $sessionStartChecker,
            $returnUrlValidator,
            $this->guard
        );
    }

    /**
     * @dataProvider refusedRestartProvider
     */
    public function testRefusedRestartIsRefusedBeforeAnythingHappens(array $stored, array $request): void
    {
        $row = $this->storedRow($stored, 10);
        $guard = new Guard(
            $this->createMock(QuoteLookup::class),
            new BuyerMatcher(),
            $this->helper,
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(PsrLoggerInterface::class)
        );
        $this->guard->method('isRestartAllowed')->willReturnCallback([$guard, 'isRestartAllowed']);
        $row->expects($this->never())->method('setParams');
        $this->preLoginCollector->expects($this->never())->method('handle');
        $this->customerSession->expects($this->never())->method('loginById');
        $this->cartRepository->expects($this->never())->method('save');
        $this->punchoutQuoteRepository->expects($this->never())->method('save');
        $this->cookieManager->expects($this->once())->method('deleteCookie')->with('punchout_session_key');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('PunchOut session request is invalid.');

        $this->session->startSession($request);
    }

    public static function refusedRestartProvider(): array
    {
        $acme = self::from('acme');
        return [
            'edit restarted as create' => [['operation' => 'edit'] + $acme, self::request('create', [], $acme)],
            'inspect restarted as create' => [['operation' => 'inspect'] + $acme, self::request('create', [], $acme)],
            'create restarted as edit' => [['operation' => 'create'] + $acme, self::request('edit', [], $acme)],
            'create restarted by another buyer' => [
                ['operation' => 'create'] + $acme,
                self::request('create', [], self::from('other')),
            ],
            'create restarted without a buyer' => [['operation' => 'create'] + $acme, self::request('create')],
        ];
    }

    public function testRestartIsHandledWithTheRequestParamsAndSavesTheStoredOnes(): void
    {
        $stored = ['operation' => 'create', 'body' => ['items' => [['primaryId' => 'OLD']]]] + self::from('acme');
        $request = self::request('create', [['primaryId' => 'NEW']], self::from('acme'));
        $row = $this->storedRow($stored, 10);
        $setParams = [];
        $row->method('setParams')->willReturnCallback(function (array $params) use (&$setParams, $row) {
            $setParams[] = $params;
            return $row;
        });
        $this->guard->method('isRestartAllowed')->willReturn(true);
        $this->loginAs(5);
        $this->cartRepository->method('get')->with(10)->willReturn($this->quote(10, 5));
        $this->punchoutQuoteRepository->expects($this->once())->method('save')
            ->with($this->callback(function () use (&$setParams, $stored): bool {
                // At save time the row carries the params it was first stored with.
                return end($setParams) === $stored;
            }));

        $this->session->startSession($request);

        $this->assertSame([$request['params'], $stored, $request['params']], $setParams);
    }

    public function testANewSessionIdStoresTheRequestParams(): void
    {
        $this->punchoutQuoteRepository->method('getByPunchoutId')
            ->willThrowException(new NoSuchEntityException(__('none')));
        $row = $this->createMock(PunchoutQuote::class);
        $row->expects($this->once())->method('setParams')
            ->with($this->callback(function (array $params): bool {
                return ($params['operation'] ?? null) === 'edit';
            }))
            ->willReturnSelf();
        $row->method('setPunchoutSessionId')->willReturnSelf();
        $row->method('setReturnUrl')->willReturnSelf();
        $this->punchoutQuoteFactory->method('create')->willReturn($row);
        $this->guard->expects($this->never())->method('isRestartAllowed');
        $this->preLoginCollector->method('handle')
            ->willThrowException(new \RuntimeException('stop after the restart check'));

        $this->expectExceptionMessage('stop after the restart check');

        $this->session->startSession(self::request('edit'));
    }

    public function testAnonymousEditAsksTheGuardForEveryReferencedCartAndOpensNothingWhenRefused(): void
    {
        $this->newSessionRow();
        $this->helper->method('getCustomerSessionType')->willReturn(Login::LOGIN_ANONYMOUS);
        $this->helper->method('isSelectedItem')->willReturnCallback(function ($item): bool {
            return ($item['type'] ?? '') === 'in';
        });
        $this->helper->method('getQuoteIdFromReference')->willReturnCallback(function (string $reference): int {
            return preg_match('#^(\d+)/\d+$#', $reference, $m) ? (int) $m[1] : 0;
        });
        $request = self::request('edit', [
            ['type' => 'in', 'secondaryId' => '3/1', 'primaryId' => 'SKU-IN'],
            ['secondaryId' => '7/70', 'primaryId' => 'A'],
            ['secondaryId' => 'aux-2541', 'primaryId' => 'B'],
            ['secondaryId' => '9/90', 'primaryId' => 'C'],
            ['secondaryId' => '7/71', 'primaryId' => 'D'],
        ]);
        $this->guard->expects($this->once())->method('resolveEditTarget')
            ->with([7, 9], 'edit', null, $request['params'])
            ->willThrowException(new LocalizedException(__(Guard::REFUSAL_MESSAGE)));
        $this->cartRepository->expects($this->never())->method('get');
        $this->cartRepository->expects($this->never())->method('save');
        $this->punchoutQuoteRepository->expects($this->never())->method('save');
        // The refused start ends the session it began.
        $this->cookieManager->expects($this->once())->method('deleteCookie')->with('punchout_session_key');

        $this->expectExceptionMessage(Guard::REFUSAL_MESSAGE);

        $this->session->startSession($request);
    }

    public function testLoginEditOpensAndBindsTheCartTheGuardResolves(): void
    {
        $row = $this->newSessionRow();
        $this->helper->method('getQuoteIdFromReference')->willReturn(9);
        $this->loginAs(5);
        $this->guard->expects($this->once())->method('resolveEditTarget')
            ->with([9], 'edit', 5, $this->anything())
            ->willReturn(9);
        $quote = $this->quote(9, 5);
        $quote->expects($this->once())->method('setIsActive')->with(true);
        $this->cartRepository->method('get')->with(9)->willReturn($quote);
        $this->cartRepository->expects($this->once())->method('save')->with($quote);
        $row->expects($this->once())->method('setQuoteId')->with(9);
        $this->punchoutQuoteRepository->expects($this->once())->method('save')->with($row);
        $this->cookieManager->expects($this->never())->method('deleteCookie');

        $this->session->startSession(self::request('edit', [['secondaryId' => '9/90', 'primaryId' => 'A']]));
    }

    private function loginAs(int $customerId): void
    {
        $this->helper->method('getCustomerSessionType')->willReturn(Login::LOGIN_LOGGED_IN);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn($customerId);
        $this->container->method('getCustomer')->willReturn($customer);
        $this->customerSession->method('getCustomerId')->willReturn($customerId);
        $this->cartRepository->method('getActiveForCustomer')
            ->willThrowException(new NoSuchEntityException(__('none')));
    }

    /**
     * @return Quote|MockObject an inactive quote of the customer
     */
    private function quote(int $quoteId, int $customerId): Quote
    {
        // getCustomerId() and setTotalsCollectedFlag() are magic data accessors on Quote.
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getIsActive', 'setIsActive', 'getId', 'collectTotals'])
            ->addMethods(['getCustomerId', 'setTotalsCollectedFlag'])
            ->getMock();
        $quote->method('getCustomerId')->willReturn($customerId);
        $quote->method('getIsActive')->willReturn(false);
        $quote->method('getId')->willReturn($quoteId);
        $quote->method('setTotalsCollectedFlag')->willReturnSelf();
        $quote->method('collectTotals')->willReturnSelf();
        return $quote;
    }

    /**
     * @param array $params
     * @param int $quoteId
     * @return PunchoutQuote|MockObject an existing punchout_quote row for SID
     */
    private function storedRow(array $params, int $quoteId): PunchoutQuote
    {
        $row = $this->createMock(PunchoutQuote::class);
        $row->method('getParams')->willReturn($params);
        $row->method('getQuoteId')->willReturn($quoteId);
        $row->method('getPunchoutSessionId')->willReturn(self::SID);
        $row->method('setReturnUrl')->willReturnSelf();
        $this->punchoutQuoteRepository->method('getByPunchoutId')->with(self::SID)->willReturn($row);
        return $row;
    }

    /**
     * @return PunchoutQuote|MockObject the row created for a new session id
     */
    private function newSessionRow(): PunchoutQuote
    {
        $this->punchoutQuoteRepository->method('getByPunchoutId')
            ->willThrowException(new NoSuchEntityException(__('none')));
        $row = $this->createMock(PunchoutQuote::class);
        foreach (['setParams', 'setPunchoutSessionId', 'setReturnUrl', 'setQuoteId'] as $method) {
            $row->method($method)->willReturnSelf();
        }
        $row->method('getQuoteId')->willReturn(null);
        $row->method('getPunchoutSessionId')->willReturn(self::SID);
        $this->punchoutQuoteFactory->method('create')->willReturn($row);
        return $row;
    }

    /**
     * @param string $operation
     * @param array $items
     * @param array $from params carrying header.from, or none
     * @return array start request data as the Start controller stores it
     */
    private static function request(string $operation, array $items = [], array $from = []): array
    {
        return [
            Session::PUNCHOUT_SESSION => self::SID,
            Session::RETURN_URL => 'https://connect.tradecentric.com/gateway/link/return/x',
            Session::PARAMS => ['operation' => $operation, 'body' => ['items' => $items]] + $from,
        ];
    }

    /**
     * @param string $identity
     * @return array params.header.from shaped like Gateway's Identity::toArray()
     */
    private static function from(string $identity): array
    {
        return ['header' => ['from' => ['data' => [], 0 => ['value' => $identity, 'domain' => 'NetworkID']]]];
    }
}
