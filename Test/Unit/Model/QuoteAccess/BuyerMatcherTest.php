<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Test\Unit\Model\QuoteAccess;

use PHPUnit\Framework\TestCase;
use Punchout2Go\Punchout\Model\QuoteAccess\BuyerMatcher;

class BuyerMatcherTest extends TestCase
{
    /**
     * @dataProvider compareProvider
     */
    public function testCompare(array $cartFrom, array $requestFrom, string $expected): void
    {
        $this->assertSame(
            $expected,
            (new BuyerMatcher())->compare($this->params($cartFrom), $this->params($requestFrom))
        );
    }

    public static function compareProvider(): array
    {
        $acme = ['domain' => 'NetworkID', 'value' => 'AN0001'];
        return [
            'same credential' => [[$acme], [$acme], BuyerMatcher::MATCH],
            'case and spaces ignored' => [[$acme], [['domain' => ' networkid', 'value' => 'an0001 ']], BuyerMatcher::MATCH],
            'any shared credential' => [
                [['domain' => 'DUNS', 'value' => '1'], $acme],
                [['domain' => 'DUNS', 'value' => '2'], $acme],
                BuyerMatcher::MATCH,
            ],
            'other identity' => [[$acme], [['domain' => 'NetworkID', 'value' => 'AN0002']], BuyerMatcher::MISMATCH],
            'same identity, other domain' => [[$acme], [['domain' => 'DUNS', 'value' => 'AN0001']], BuyerMatcher::MISMATCH],
            'request has no credential' => [[$acme], [], BuyerMatcher::NO_REQUEST_BUYER],
            'request credential has no domain' => [[$acme], [['value' => 'AN0001']], BuyerMatcher::NO_REQUEST_BUYER],
            'cart has no credential (OCI)' => [[], [$acme], BuyerMatcher::NO_CART_BUYER],
            'cart credential has no domain' => [[['value' => 'AN0001']], [$acme], BuyerMatcher::NO_CART_BUYER],
        ];
    }

    public function testIgnoresMalformedFromValues(): void
    {
        $matcher = new BuyerMatcher();

        $this->assertSame(BuyerMatcher::NO_CART_BUYER, $matcher->compare(['header' => ['from' => 'x']], []));
        $this->assertSame(
            BuyerMatcher::NO_CART_BUYER,
            $matcher->compare(['header' => ['from' => ['data' => ['domain' => 'a', 'value' => 'b'], 'x', [['v']]]]], [])
        );
    }

    public function testReadsCredentialsWhateverTheirKey(): void
    {
        // Identity::toArray() keys may be numbers or lowercased domains; each entry also has its own "data".
        $cart = ['header' => ['from' => [
            'data' => ['x' => 'y'],
            'networkid' => ['data' => [], 'value' => 'AN0001', 'domain' => 'NetworkID'],
        ]]];
        $request = ['header' => ['from' => [
            'data' => [],
            0 => ['data' => [], 'value' => 'an0001', 'domain' => 'networkid'],
        ]]];

        $this->assertSame(BuyerMatcher::MATCH, (new BuyerMatcher())->compare($cart, $request));
    }

    private function params(array $credentials): array
    {
        return ['header' => ['from' => array_merge(['data' => ['credential' => 'x']], $credentials)]];
    }
}
