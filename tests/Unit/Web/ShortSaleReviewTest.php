<?php

declare(strict_types=1);

namespace App\Tests\Unit\Web;

use App\Fifo\FifoMatcher;
use App\Fifo\InstrumentDetails;
use App\Fifo\InstrumentKind;
use App\Fifo\PositionEffect;
use App\Fifo\Trade;
use App\Model\ShortSaleRate;
use App\Money\Amount;
use App\Money\Decimal;
use App\Settlement\SettlementCycle;
use App\Web\Diagnostic;
use App\Web\DiagnosticLevel;
use App\Web\ShortSale;
use App\Web\ShortSaleReview;
use App\Web\WorkbenchCalculator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a settled short sale leaves for the user to check: once per year the
 * costs no trade row carries, and per sale the year, when it was made outside
 * the EU and not covered in the same year.
 */
#[CoversClass(ShortSaleReview::class)]
#[CoversClass(ShortSale::class)]
#[CoversClass(WorkbenchCalculator::class)]
final class ShortSaleReviewTest extends TestCase
{
    /**
     * @param list<Trade>              $trades
     * @param array<int, list<string>> $expected codes of the items per settled year
     */
    #[DataProvider('accounts')]
    public function testWhatIsLeftToCheck(array $trades, array $expected, SettlementCycle $cycle = SettlementCycle::TradeDate): void
    {
        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle($trades, cycle: $cycle);
        self::assertSame([], $settlement->errors);
        self::assertSame([], $settlement->diagnostics);

        foreach ($expected as $year => $codes) {
            $items = ShortSaleReview::inspect($settlement->shortSales, $year);
            self::assertSame($codes, array_map(static fn (Diagnostic $item): string => $item->code, $items), (string) $year);
            foreach ($items as $item) {
                self::assertSame(DiagnosticLevel::Review, $item->level);
            }
        }
    }

    /** @return iterable<string, array{0: list<Trade>, 1: array<int, list<string>>, 2?: SettlementCycle}> */
    public static function accounts(): iterable
    {
        $open = PositionEffect::Open;
        $close = PositionEffect::Close;
        $costs = ShortSaleReview::COSTS;
        $outside = ShortSaleReview::OUTSIDE_EU;

        yield 'covered in the same year' => [[
            self::trade('2025-02-03', '-10', $open),
            self::trade('2025-03-03', '10', $close),
        ], [2024 => [], 2025 => [$costs], 2026 => []]];

        yield 'two short sales, one reminder of the costs' => [[
            self::trade('2025-02-03', '-10', $open),
            self::trade('2025-03-03', '10', $close),
            self::trade('2025-04-03', '-10', $open),
            self::trade('2025-05-05', '10', $close),
        ], [2025 => [$costs]]];

        yield 'covered in the next year, in the US' => [[
            self::trade('2025-12-15', '-10', $open),
            self::trade('2026-01-16', '10', $close),
        ], [2024 => [], 2025 => [$outside], 2026 => [$costs, $outside], 2027 => []]];

        yield 'covered in the next year, in Germany' => [[
            self::trade('2025-12-15', '-10', $open, 'DE', 'XETR'),
            self::trade('2026-01-16', '10', $close, 'DE', 'XETR'),
        ], [2025 => [], 2026 => [$costs]]];

        yield 'covered in the next year, in London' => [[
            self::trade('2025-12-15', '-10', $open, 'GB', 'XLON'),
            self::trade('2026-01-16', '10', $close, 'GB', 'XLON'),
        ], [2025 => [$outside], 2026 => [$costs, $outside]]];

        yield 'the exchange counts, not the country of the paper' => [[
            self::trade('2025-12-15', '-10', $open, 'IE', 'XNYS'),
            self::trade('2026-01-16', '10', $close, 'IE', 'XNYS'),
        ], [2025 => [$outside]]];

        yield 'not covered yet' => [[
            self::trade('2025-12-15', '-10', $open),
        ], [2024 => [], 2025 => [$outside], 2026 => []]];

        yield 'covered in parts, in two years' => [[
            self::trade('2025-10-15', '-10', $open),
            self::trade('2025-11-17', '4', $close),
            self::trade('2026-01-16', '3', $close),
            self::trade('2026-02-16', '3', $close),
        ], [2025 => [$costs, $outside], 2026 => [$costs, $outside]]];

        yield 'a sale that settles in the next year was made in that year' => [[
            self::trade('2025-12-31', '-10', $open),
            self::trade('2026-01-16', '10', $close),
        ], [2025 => [], 2026 => [$costs]], SettlementCycle::Market];

        yield 'not covered yet, and settled in the next year' => [[
            self::trade('2025-12-31', '-10', $open),
        ], [2025 => [], 2026 => [$outside]], SettlementCycle::Market];

        yield 'a written option' => [[
            self::trade('2025-12-15', '-1', $open, kind: InstrumentKind::Option),
            self::trade('2026-01-16', '1', $close, kind: InstrumentKind::Option),
        ], [2025 => [], 2026 => []]];
    }

    public function testTheItemPointsAtTheSaleAndNamesWhatToCheck(): void
    {
        $sale = self::trade('2025-12-15', '-10', PositionEffect::Open);
        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle([$sale, self::trade('2026-01-16', '10', PositionEffect::Close)]);

        [$costs, $outside] = ShortSaleReview::inspect($settlement->shortSales, 2026);

        self::assertStringContainsString('pożyczenie', $costs->message);
        self::assertStringContainsString('dywidend', $costs->message);
        self::assertSame($sale->id(), $outside->rowId);
        self::assertStringContainsString('2025-12-15', $outside->message);
        self::assertStringContainsString('art. 24 ust. 13', $outside->message);
    }

    public function testTheChosenRateReachesTheShortPositionsOnly(): void
    {
        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle([
            self::trade('2025-02-03', '-10', PositionEffect::Open),
            self::trade('2025-03-03', '20', PositionEffect::CloseThenOpen),
            self::trade('2025-04-03', '-10', PositionEffect::Close),
        ], shortSaleRate: ShortSaleRate::Cover);

        self::assertSame(
            ['2025-03-03', '2025-04-03'],
            array_map(static fn ($position): string => $position->revenueDate()->format('Y-m-d'), $settlement->positions),
        );
    }

    private static function trade(
        string $date,
        string $quantity,
        PositionEffect $effect,
        string $country = 'US',
        string $venue = 'XNAS',
        InstrumentKind $kind = InstrumentKind::Stock,
    ): Trade {
        return new Trade(
            'AAA',
            new DateTimeImmutable($date.' 10:00:00'),
            Decimal::of($quantity),
            Amount::of('1000.00', 'USD'),
            externalId: $date.$quantity,
            instrument: new InstrumentDetails('ALFA CORP', $country, $venue),
            broker: 'IBKR',
            fifoPool: 'US000ALFA001@USD',
            kind: $kind,
            effect: $effect,
        );
    }
}
