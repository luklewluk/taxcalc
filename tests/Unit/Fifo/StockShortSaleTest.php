<?php

declare(strict_types=1);

namespace App\Tests\Unit\Fifo;

use App\Fifo\FifoMatch;
use App\Fifo\FifoMatcher;
use App\Fifo\FifoResult;
use App\Fifo\FifoViolation;
use App\Fifo\FifoViolationKind;
use App\Fifo\InstrumentKind;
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
 * A short sale of shares opens a position that its cover closes, oldest first.
 * Only the broker's own code makes a trade a short sale or a cover, never the
 * order of rows, and a cover never becomes the cost of a later sale.
 */
#[CoversClass(FifoMatcher::class)]
#[CoversClass(FifoViolation::class)]
#[CoversClass(FifoViolationKind::class)]
final class StockShortSaleTest extends TestCase
{
    /**
     * @param list<Trade>  $trades
     * @param list<string> $matches   "direction quantity cost proceeds" of each match
     * @param list<string> $findings  "kind quantity" of each violation
     * @param list<string> $unmatched uncovered sale quantities
     * @param list<string> $open      "direction quantity" of what is left
     */
    #[DataProvider('queues')]
    public function testACoverClosesTheShortSaleAndNothingElse(array $trades, array $matches, array $findings, array $unmatched, array $open): void
    {
        $result = (new FifoMatcher())->match($trades);

        self::assertSame($matches, self::pairs($result));
        self::assertSame($findings, self::findings($result));
        self::assertSame($unmatched, array_map(static fn (UnmatchedSell $sell): string => (string) $sell->quantity, $result->unmatchedSells));
        self::assertSame($open, array_map(static fn (OpenPosition $position): string => $position->direction->value.' '.$position->quantity, $result->openPositions));
        foreach ($result->matches as $match) {
            self::assertSame(InstrumentKind::Stock, $match->kind);
        }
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
        ], ['short 10 800.00 1000.00', 'long 10 900.00 950.00'], [], [], []];

        yield 'the short sale is in a statement that was not uploaded' => [[
            self::trade('2024-03-01', '10', '800.00', $close),
            self::trade('2024-04-02', '10', '900.00', $open),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['long 10 900.00 950.00'], ['stock_short_cover 10'], [], []];

        yield 'part of the short sale is in the files' => [[
            self::trade('2024-02-01', '-4', '400.00', $open),
            self::trade('2024-03-01', '10', '800.00', $close),
        ], ['short 4 320.00 400.00'], ['stock_short_cover 6'], [], []];

        yield 'one sale closes the position and goes short' => [[
            self::trade('2024-01-02', '10', '700.00', $open),
            self::trade('2024-02-01', '-15', '1500.00', $both),
            self::trade('2024-03-01', '5', '400.00', $close),
            self::trade('2024-04-02', '10', '900.00', $open),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['long 10 700.00 1000.00', 'short 5 400.00 500.00', 'long 10 900.00 950.00'], [], [], []];

        yield 'one buy covers the short sale and opens a position' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '20', '1800.00', $both),
            self::trade('2024-05-02', '-10', '950.00', $close),
        ], ['short 10 900.00 1000.00', 'long 10 900.00 950.00'], [], [], []];

        yield 'the shares such a buy opened stay open' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '20', '1800.00', $both),
            self::trade('2024-05-02', '-4', '380.00', $close),
        ], ['short 10 900.00 1000.00', 'long 4 360.00 380.00'], [], [], ['long 6']];

        yield 'two short sales, the oldest is covered first' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-02-02', '-10', '1100.00', $open),
            self::trade('2024-03-01', '15', '1350.00', $close),
            self::trade('2024-03-04', '5', '400.00', $close),
        ], ['short 10 900.00 1000.00', 'short 5 450.00 550.00', 'short 5 400.00 550.00'], [], [], []];

        yield 'a short sale that is not covered yet' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '4', '320.00', $close),
        ], ['short 4 320.00 400.00'], [], [], ['short 6']];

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
        ], [], [], ['10'], ['long 10']];

        yield 'an uncovered sale without a code' => [[
            self::trade('2024-02-01', '-10', '1000.00'),
            self::trade('2024-04-02', '10', '900.00'),
        ], [], [], ['10'], ['long 10']];

        // Nothing says whether these buys cover, so they are not guessed to;
        // one question at a time, because its answer may settle the rest.
        yield 'buys without a code while a short sale is open' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '10', '800.00'),
            self::trade('2024-04-02', '10', '900.00'),
        ], [], ['stock_short_undeclared_buy 10'], [], ['long 10', 'long 10', 'short 10']];

        // Two accounts at one broker: the broker says this buy opens.
        yield 'a buy coded as an opening while a short sale is open' => [[
            self::trade('2024-02-01', '-10', '1000.00', $open),
            self::trade('2024-03-01', '10', '800.00', $open),
        ], [], [], [], ['long 10', 'short 10']];
    }

    /**
     * Shares in and out at one instant - a spread assigned and exercised. The
     * importer puts the buy first, so its short sale comes after it.
     *
     * @param list<Trade>  $trades
     * @param list<string> $matches
     * @param list<string> $findings
     * @param list<string> $open
     */
    #[DataProvider('instants')]
    public function testDeliveriesOfOneInstantSettleAsOnePair(array $trades, array $matches, array $findings, array $open): void
    {
        $result = (new FifoMatcher())->match($trades);

        self::assertSame($matches, self::pairs($result));
        self::assertSame($findings, self::findings($result));
        self::assertSame([], $result->unmatchedSells);
        self::assertSame($open, array_map(static fn (OpenPosition $position): string => $position->direction->value.' '.$position->quantity, $result->openPositions));
    }

    /** @return iterable<string, array{list<Trade>, list<string>, list<string>, list<string>}> */
    public static function instants(): iterable
    {
        $open = PositionEffect::Open;
        $close = PositionEffect::Close;
        $both = PositionEffect::CloseThenOpen;

        yield 'coded as a short sale and its cover' => [[
            self::trade('2024-04-19', '100', '10500.00', $close),
            self::trade('2024-04-19', '-100', '10000.00', $open),
        ], ['long 100 10500.00 10000.00'], [], []];

        yield 'without codes' => [[
            self::trade('2024-04-19', '100', '10500.00'),
            self::trade('2024-04-19', '-100', '10000.00', $open),
        ], ['long 100 10500.00 10000.00'], [], []];

        yield 'an older short sale is covered first, and the new one stays open' => [[
            self::trade('2024-02-01', '-100', '11000.00', $open),
            self::trade('2024-04-19', '100', '10500.00', $close),
            self::trade('2024-04-19', '-100', '10000.00', $open),
        ], ['short 100 10500.00 11000.00'], [], ['short 100']];

        yield 'the buy also covers a short sale that is not in the files' => [[
            self::trade('2024-04-19', '100', '10500.00', $close),
            self::trade('2024-04-19', '-40', '4000.00', $open),
        ], ['long 40 4200.00 4000.00'], ['stock_short_cover 60'], []];

        yield 'the buy covers and opens' => [[
            self::trade('2024-04-19', '200', '21000.00', $both),
            self::trade('2024-04-19', '-100', '10000.00', $open),
        ], ['long 100 10500.00 10000.00'], [], ['long 100']];

        // A sale that only closes did not open the short this buy covers.
        yield 'an ordinary sale of the same instant takes no cover' => [[
            self::trade('2024-01-02', '10', '700.00', $open),
            self::trade('2024-04-19', '10', '800.00', $close),
            self::trade('2024-04-19', '-10', '950.00', $close),
        ], ['long 10 700.00 950.00'], ['stock_short_cover 10'], []];
    }

    public function testTheFeesOfBothSidesAreSplitWithTheShares(): void
    {
        $result = (new FifoMatcher())->match([
            self::trade('2024-02-01', '-10', '999.00', PositionEffect::Open, '1.00'),
            self::trade('2024-03-01', '4', '321.00', PositionEffect::Close, '1.00'),
            self::trade('2024-03-04', '12', '1080.00', PositionEffect::CloseThenOpen, '2.00'),
            self::trade('2024-05-02', '-6', '570.00', PositionEffect::Close, '1.00'),
        ]);

        self::assertSame(['short 4 321.00 399.60', 'short 6 540.00 599.40', 'long 6 540.00 570.00'], self::pairs($result));
        self::assertSame(['1.00', '1.00', '1.00'], array_map(static fn (FifoMatch $match): string => (string) $match->buyCommission?->value(), $result->matches));
        self::assertSame(['0.40', '0.60', '1.00'], array_map(static fn (FifoMatch $match): string => (string) $match->sellCommission?->value(), $result->matches));
    }

    /** The cover closes, so the later name and the cover's own day describe the position. */
    public function testAShortPositionIsNamedAndDatedAfterItsCover(): void
    {
        $sale = self::trade('2024-02-01', '-10', '1000.00', PositionEffect::Open);
        $cover = self::trade('2025-01-10', '10', '800.00', PositionEffect::Close);

        $match = (new FifoMatcher())->match([$sale, $cover])->matches[0];

        self::assertSame('2025-01-10', $match->closeDate()->format('Y-m-d'));
        self::assertSame([$cover->id(), $sale->id()], [$match->buyTradeId, $match->sellTradeId]);
    }

    public function testNeitherACoverNorAnOpenShortSaleIsALotToName(): void
    {
        $cover = self::trade('2024-03-01', '10', '800.00', PositionEffect::Close);
        $sale = self::trade('2024-05-02', '-10', '950.00', PositionEffect::Close);
        $trades = [
            $cover,
            self::trade('2024-04-02', '10', '900.00', PositionEffect::Open),
            self::trade('2024-04-03', '-2', '200.00', PositionEffect::Close),
            $sale,
        ];
        $matcher = new FifoMatcher();

        $lots = $matcher->openLotsBefore($trades, new LotAssignments(), $sale->id()) ?? [];
        self::assertSame(['2024-04-02'], array_map(static fn (OpenPosition $lot): string => $lot->trade->date->format('Y-m-d'), $lots));

        $result = $matcher->match($trades, (new LotAssignments())->with($sale->id(), [new LotAllocation($cover->id(), Decimal::of('10'))]));
        self::assertCount(1, $result->matches);
        self::assertSame(['stock_short_cover 10', 'lot_not_eligible 10'], self::findings($result));

        $short = self::trade('2024-02-01', '-10', '1000.00', PositionEffect::Open);
        self::assertSame([], $matcher->openLotsBefore([$short, $sale], new LotAssignments(), $sale->id()));
    }

    public function testOnlyACoverThatCannotBeSplitBlocks(): void
    {
        self::assertTrue(FifoViolationKind::UnmatchedClose->isReview());
        self::assertTrue(FifoViolationKind::StockShortCover->isReview());
        self::assertTrue(FifoViolationKind::StockShortUndeclaredBuy->isReview());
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
    }

    /** @return list<string> */
    private static function pairs(FifoResult $result): array
    {
        return array_map(static fn (FifoMatch $match): string => sprintf(
            '%s %s %s %s',
            $match->direction->value,
            $match->quantity,
            $match->buyCost->value(),
            $match->sellProceeds->value(),
        ), $result->matches);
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
