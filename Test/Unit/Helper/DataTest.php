<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Test\Unit\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Punchout2Go\Punchout\Helper\Data;

class DataTest extends TestCase
{
    /** @var ScopeConfigInterface|MockObject */
    private $scopeConfig;

    /** @var Data */
    private $helper;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $context = $this->createMock(Context::class);
        $context->method('getScopeConfig')->willReturn($this->scopeConfig);
        $this->helper = new Data(new Json(), $context);
    }

    /**
     * @dataProvider referenceProvider
     */
    public function testGetQuoteIdFromReference(string $lineId, int $expected): void
    {
        $this->assertSame($expected, $this->helper->getQuoteIdFromReference($lineId));
    }

    public static function referenceProvider(): array
    {
        return [
            'reference' => ['123/456', 123],
            'reference with spaces' => [' 123/456 ', 123],
            'catalog aux id' => ['2541', 0],
            'three parts' => ['1/2/3', 0],
            'quote id 0' => ['0/456', 0],
            'item id 0' => ['123/0', 0],
            'not numeric' => ['a/1', 0],
            'empty' => ['', 0],
        ];
    }

    /**
     * @dataProvider selectedItemProvider
     * @param mixed $item
     */
    public function testIsSelectedItemAcceptsAnyValue($item, bool $expected): void
    {
        $this->assertSame($expected, $this->helper->isSelectedItem($item));
    }

    public static function selectedItemProvider(): array
    {
        return [
            'selected' => [['type' => 'in'], true],
            'selected, any case' => [['type' => ' IN '], true],
            'cart line' => [['type' => 'out'], false],
            'no type' => [[], false],
            'type not a string' => [['type' => ['in']], false],
            'not an array' => ['in', false],
            'null' => [null, false],
        ];
    }

    public function testIsReorderAllowedReadsPurchaseOrderSettingForTheStore(): void
    {
        $this->scopeConfig->expects($this->once())->method('isSetFlag')
            ->with('punchout2go_purchaseorder/orders/allow_reorder', ScopeInterface::SCOPE_STORE, 2)
            ->willReturn(true);

        $this->assertTrue($this->helper->isReorderAllowed(2));
    }
}
