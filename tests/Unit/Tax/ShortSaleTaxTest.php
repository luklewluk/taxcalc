<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tax;

use App\CurrencyRate\NbpExchange;
use App\Fifo\PositionDirection;
use App\Model\ClosedPosition;
use App\Model\ShortSaleRate;
use App\Money\Amount;
use App\Money\Decimal;
use App\Tax\Result\StockTaxResult;
use App\Tax\StockTaxCalculator;
use App\Tests\Support\DatedNbpRateProvider;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The proceeds of a short sale convert at the rate before the sale or, under
 * the other reading, before the cover. The cost always takes the cover's rate.
 */
#[CoversClass(StockTaxCalculator::class)]
#[CoversClass(StockTaxResult::class)]
#[CoversClass(ShortSaleRate::class)]
final class ShortSaleTaxTest extends TestCase
{
    private const string SALE = '2025-02-03';

    private const string COVER = '2025-06-02';

    #[DataProvider('rates')]
    public function testTheSettingPicksTheRateOfTheProceeds(string $atCover, string $covered, ShortSaleRate $setting, string $revenue, string $cost, string $income): void
    {
        $result = self::calculate($atCover, self::short($covered)->withShortSaleRate($setting));

        self::assertSame($revenue, (string) $result->totalRevenue->value());
        self::assertSame($cost, (string) $result->totalCost->value());
        self::assertSame($income, (string) $result->income->value());
    }

    /** @return iterable<string, array{string, string, ShortSaleRate, string, string, string}> */
    public static function rates(): iterable
    {
        yield 'złoty gained, rate of the sale' => ['3.60', '800', ShortSaleRate::Sale, '4000.00', '2880.00', '1120.00'];
        yield 'złoty gained, rate of the cover' => ['3.60', '800', ShortSaleRate::Cover, '3600.00', '2880.00', '720.00'];
        yield 'złoty lost, rate of the sale' => ['4.40', '800', ShortSaleRate::Sale, '4000.00', '3520.00', '480.00'];
        yield 'złoty lost, rate of the cover' => ['4.40', '800', ShortSaleRate::Cover, '4400.00', '3520.00', '880.00'];
        yield 'a gain in dollars, a loss in złoty' => ['4.40', '950', ShortSaleRate::Sale, '4000.00', '4180.00', '-180.00'];
        yield 'the same gain at one rate' => ['4.40', '950', ShortSaleRate::Cover, '4400.00', '4180.00', '220.00'];
    }

    /** The sale's fee was paid on the day of the sale under either reading. */
    public function testTheFeeOfTheSaleKeepsTheRateOfTheSale(): void
    {
        $position = self::short('800', net: '999', fee: '1');

        $sale = self::calculate('3.60', $position);
        self::assertSame('4000.00', (string) $sale->totalRevenue->value());
        self::assertSame('4.00', (string) $sale->disposalCost->value());
        self::assertTrue($sale->hasShortSales());
        self::assertFalse($sale->hasShortSalesAtCoverRate());

        $cover = self::calculate('3.60', $position->withShortSaleRate(ShortSaleRate::Cover));
        self::assertSame('3600.00', (string) $cover->totalRevenue->value());
        self::assertSame('4.00', (string) $cover->disposalCost->value());
        self::assertTrue($cover->hasShortSalesAtCoverRate());
        self::assertFalse($cover->hasWrittenOptions());
    }

    private static function calculate(string $atCover, ClosedPosition $position): StockTaxResult
    {
        return (new StockTaxCalculator(new NbpExchange(new DatedNbpRateProvider([self::SALE => '4.00', self::COVER => $atCover]))))
            ->calculate([$position]);
    }

    private static function short(string $covered, string $net = '1000', ?string $fee = null): ClosedPosition
    {
        return new ClosedPosition(
            'ALFA CORP',
            'US',
            'USD',
            new DateTimeImmutable(self::COVER),
            Amount::of($covered, 'USD'),
            new DateTimeImmutable(self::SALE),
            Amount::of($net, 'USD'),
            Decimal::of('10'),
            'f.csv',
            sellCommission: null === $fee ? null : Amount::of($fee, 'USD'),
            direction: PositionDirection::Short,
        );
    }
}
