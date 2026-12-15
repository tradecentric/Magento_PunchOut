<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Psr\Log\LoggerInterface;
use Punchout2Go\Punchout\Api\PunchoutQuoteTransferInterface;
use Punchout2Go\Punchout\Api\SessionInterface;
use Punchout2Go\Punchout\Api\TransferCartDataInterface;
use Punchout2Go\Punchout\Helper\Data as DataHelper;

/**
 * Class PunchoutQuoteTransfer
 * @package Punchout2Go\Punchout\Model
 */
class PunchoutQuoteTransfer implements PunchoutQuoteTransferInterface
{
    /**
     * @var CartRepositoryInterface
     */
    protected $quoteRepository;

    /**
     * @var \Punchout2Go\Punchout\Api\PunchoutQuoteRepositoryInterface
     */
    protected $punchoutQuoteRepository;

    /**
     * @var Transfer\QuoteTransferDataFactory
     */
    protected $transferFactory;

    /**
     * @var SessionInterface
     */
    protected $session;

    /**
     * @var DataHelper
     */
    protected $helper;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * PunchoutQuoteTransfer constructor.
     * @param CartRepositoryInterface $quoteRepository
     * @param \Punchout2Go\Punchout\Api\PunchoutQuoteRepositoryInterface $punchoutQuoteRepository
     * @param Transfer\QuoteTransferDataFactory $transferFactory
     * @param SessionInterface|null $session
     * @param DataHelper|null $helper
     * @param LoggerInterface|null $logger
     */
    public function __construct(
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Punchout2Go\Punchout\Api\PunchoutQuoteRepositoryInterface $punchoutQuoteRepository,
        \Punchout2Go\Punchout\Model\Transfer\QuoteTransferDataFactory $transferFactory,
        ?SessionInterface $session = null,
        ?DataHelper $helper = null,
        ?LoggerInterface $logger = null
    ) {
        $this->quoteRepository = $quoteRepository;
        $this->transferFactory = $transferFactory;
        $this->punchoutQuoteRepository = $punchoutQuoteRepository;
        $this->session = $session ?: ObjectManager::getInstance()->get(SessionInterface::class);
        $this->helper = $helper ?: ObjectManager::getInstance()->get(DataHelper::class);
        $this->logger = $logger ?: ObjectManager::getInstance()->get(LoggerInterface::class);
    }

    /**
     * @param string $punchoutQuoteId
     * @return TransferCartDataInterface
     * @throws LocalizedException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getTransferData(string $punchoutQuoteId): TransferCartDataInterface
    {
        $this->assertCallerOwnsSession($punchoutQuoteId);
        try {
            $punchoutQuote = $this->punchoutQuoteRepository->getByPunchoutId($punchoutQuoteId);
            $quote = $this->quoteRepository->get($punchoutQuote->getQuoteId());

            return $this->transferFactory->create([
                'cart' => $quote->collectTotals(),
                'data' =>  [
                    'cart' => [
                        'punchout_session_id' => $punchoutQuote->getPunchoutSessionId(),
                        'punchout_return_url' => $punchoutQuote->getReturnUrl()
                    ]
                ]
            ]);
        } catch (LocalizedException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new LocalizedException(__('Something went wrong, please, try again later'));
        }
    }

    /**
     * Transfer data belongs only to the browser whose store session holds that PunchOut session.
     *
     * @param string $punchoutQuoteId
     * @return void
     * @throws AuthorizationException
     */
    private function assertCallerOwnsSession(string $punchoutQuoteId): void
    {
        if (!$this->helper->isTransferSessionCheck()) {
            return;
        }
        $callerSessionId = $this->session->getPunchoutSessionId();
        if ($callerSessionId !== '' && hash_equals($callerSessionId, $punchoutQuoteId)) {
            return;
        }
        $this->logger->warning(
            'PunchOut cart transfer refused: the requested session is not the caller\'s PunchOut session.',
            ['caller_has_punchout_session' => $callerSessionId !== '']
        );
        throw new AuthorizationException(__('The cart can\'t be transferred from this session.'));
    }
}
