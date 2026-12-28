<?php

declare(strict_types=1);

namespace App\Tests\Unit\Fifo;

use App\Fifo\FifoMatch;
use App\Fifo\FifoMatcher;
use App\Fifo\FifoResult;
use App\Fifo\FifoViolation;
use App\Fifo\FifoViolationKind;
use App\Fifo\LotAllocation;
use App\Fifo\LotAssignments;
use App\Fifo\OpenPosition;
use App\Fifo\PositionEffect;
use App\Fifo\Trade;
use App\Fifo\UnmatchedSell;
use App\Money\Amount;
use App\Money\Decimal;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Short sales of shares are out of scope, so *both* sides are left out and
 * reported. A cover that stayed in the queue as a purchase would become the
 * cost of the next sale. Only the broker's own code makes a trade a short sale
 * or a cover, never the order of rows.
 */
#[CoversClass(FifoMatcher::class)]
#[CoversClass(FifoViolation::class)]
#[CoversClass(FifoViolationKind::class)]
final class StockShortSaleTest extends TestCase
{
    /**
     * @param list<Trade>  $trades
     * @param list<string> $costs     cost of each match
     * @param list<string> $findings  "kind quantity" of each violation
     * @param list<string> $unmatched uncovered sale quantities
     * @param list<string> $open      what is left of each lot
     */
    #[DataProvider('queues')]
    public function testBothSidesOfAShortSaleStayOutOfTheQueue(array $trades, array $costs, array $findings, array $unmatched, array $open): void
    {
        $result = (new FifoMatcher())->match($trades);

        self::assertSame($costs, array_map(static fn (FifoMatch $match): string => (string) $match->buyCost->value(), $result->matches));
        self::assertSame($findings, self::findings($result));
        self::assertSame($unmatched, array_map(static fn (UnmatchedSell $sell): string => (string) $sell->quantity, $result->unmatchedSells));
        self::assertSame($open, array_map(static fn (OpenPosition $position): string => (string) $position->quantity, $result->openPositions));
    }

    /** @return iterable<string, array{list<Trade>, list<string>, list<string>, list<string>, list<string>}> */
    public static function queues(): iterable
    {
        $open = PositionEffect::Open;
        $close = PositionEffect::Close;
        $both = PositionEffect::CloseThenOpen;

        yield 'a short sale, its cover, then an ordinary position' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '10', '800.00', $close),
            self::trade('2024-04-02', '10', '900.00', $open),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['900.00'], ['stock_short_sale 10', 'stock_short_cover 10'], [], []];

        yield 'the short sale is in a statement that was not uploaded' => [[
            self::trade('2024-03-01', '10', '800.00', $close),
            self::trade('2024-04-02', '10', '900.00', $open),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['900.00'], ['stock_short_cover 10'], [], []];

        yield 'one sale closes the position and goes short' => [[
            self::trade('2024-01-02', '10', '700.00', $open),
            self::trade('2024-02-01', '-15', '1500.00', $both),
            self::trade('2024-03-01', '5', '400.00', $close),
            self::trade('2024-04-02', '10', '900.00', $open),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['700.00', '900.00'], ['stock_short_sale 5', 'stock_short_cover 5'], [], []];

        yield 'one buy covers the short sale and opens a position' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '20', '1800.00', $both),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['900.00'], ['stock_short_sale 10', 'stock_short_cover 10'], [], []];

        yield 'the shares such a buy opened stay open' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '20', '1800.00', $both),
            self::trade('2024-05-02', '-4', '380.00', $close),
        ], ['360.00'], ['stock_short_sale 10', 'stock_short_cover 10'], [], ['6']];

        yield 'a buy that covers and opens, without the short sale' => [[
            self::trade('2024-03-01', '20', '1800.00', $both),
        ], [], ['stock_short_opening_missing 20'], [], []];

        // Its closing part has no purchase in the files, so nothing says how
        // many of the shares were sold short - as for an option coded C;O.
        yield 'a sale that closes and goes short, without the purchase' => [[
            self::trade('2024-02-01', '-15', '1500.00', $both),
            self::trade('2024-03-01', '20', '1800.00', $both),
        ], [], ['stock_short_opening_missing 20'], ['15'], []];

        yield 'an uncovered sale the broker calls a close' => [[
            self::trade('2024-02-01', '-10', '1000.00', $close),
            self::trade('2024-04-02', '10', '900.00', $open),
        ], [], [], ['10'], ['10']];

        yield 'an uncovered sale without a code' => [[
            self::trade('2024-02-01', '-10', '1000.00'),
            self::trade('2024-04-02', '10', '900.00'),
        ], [], [], ['10'], ['10']];

        // Shares in and out at one instant (a spread assigned and exercised):
        // the importer puts the buy first, and the sale takes its lot.
        yield 'an opening sale with a lot in the queue takes the lot' => [[
            self::trade('2024-02-01', '100', '10500.00'),
            self::trade('2024-02-01', '-100', '10000.00', $open),
        ], ['10500.00'], [], [], []];
    }

    public function testACoverTakesItsShareOfTheFeeWithIt(): void
    {
        $result = (new FifoMatcher())->match([
            self::trade('2024-02-01', '-10', '1000.00', PositionEffect::Open),
            self::trade('2024-03-01', '20', '1800.00', PositionEffect::CloseThenOpen, '2.00'),
            self::trade('2024-05-02', '-10', '950.00', PositionEffect::Close, '1.00'),
        ]);

        self::assertSame('1.00', (string) $result->matches[0]->buyCommission?->value());
    }

    public function testACoverCannotBeNamedAsALot(): void
    {
        $cover = self::trade('2024-03-01', '10', '800.00', PositionEffect::Close);
        $sale = self::trade('2024-05-02', '-10', '950.00', PositionEffect::Close);
        $trades = [$cover, self::trade('2024-04-02', '10', '900.00', PositionEffect::Open), $sale];
        $matcher = new FifoMatcher();

        $lots = $matcher->openLotsBefore($trades, new LotAssignments(), $sale->id()) ?? [];
        self::assertSame(['2024-04-02'], array_map(static fn (OpenPosition $lot): string => $lot->trade->date->format('Y-m-d'), $lots));

        $result = $matcher->match($trades, (new LotAssignments())->with($sale->id(), [new LotAllocation($cover->id(), Decimal::of('10'))]));
        self::assertSame([], $result->matches);
        self::assertSame(['stock_short_cover 10', 'lot_not_eligible 10'], self::findings($result));
    }

    public function testOnlyACoverThatCannotBeSplitBlocks(): void
    {
        self::assertTrue(FifoViolationKind::UnmatchedClose->isReview());
        self::assertTrue(FifoViolationKind::StockShortSale->isReview());
        self::assertTrue(FifoViolationKind::StockShortCover->isReview());
        self::assertFalse(FifoViolationKind::StockShortOpeningMissing->isReview());
        self::assertFalse(FifoViolationKind::MixedInstrumentKinds->isReview());
        self::assertFalse(FifoViolationKind::LotMissing->isReview());
    }

    /** The codes O and C never move the identity of a stock trade. */
    public function testTheCodeDoesNotChangeTheIdOfAStockTrade(): void
    {
        $plain = self::trade('2024-02-01', '10', '900.00');
        $coded = self::trade('2024-02-01', '10', '900.00', PositionEffect::Open);

        self::assertSame($plain->id(), $coded->id());
        self::assertNull($coded->withoutEffect()->effect);
        self::assertSame($coded->id(), $coded->withoutEffect()->id());
    }

    /** @return list<string> */
    private static function findings(FifoResult $result): array
    {
        return array_map(static fn (FifoViolation $violation): string => $violation->kind->value.' '.$violation->quantity, $result->violations);
    }

    private static function trade(string $date, string $quantity, string $total, ?PositionEffect $effect = null, ?string $fee = null): Trade
    {
        return new Trade(
            'AAA',
            new DateTimeImmutable($date),
            Decimal::of($quantity),
            Amount::of($total, 'USD'),
            externalId: $date.$quantity,
            commission: null === $fee ? null : Amount::of($fee, 'USD'),
            effect: $effect,
        );
    }
}
