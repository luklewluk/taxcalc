<?php

declare(strict_types=1);

namespace App\Tests\Unit\Web;

use App\Fifo\FifoMatcher;
use App\Fifo\InstrumentDetails;
use App\Fifo\InstrumentKind;
use App\Fifo\LotAllocation;
use App\Fifo\LotAssignments;
use App\Fifo\LotMethod;
use App\Fifo\PositionDirection;
use App\Fifo\PositionEffect;
use App\Fifo\Trade;
use App\Money\Amount;
use App\Money\Decimal;
use App\Settlement\SettlementCycle;
use App\Web\WorkbenchCalculator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Beside the positions that reach the return, a settlement exposes which
 * position each FIFO match became and what is still open, so the workbench can
 * explain every trade without running FIFO a second time.
 */
#[CoversClass(WorkbenchCalculator::class)]
final class WorkbenchCalculatorTest extends TestCase
{
    /**
     * The link is keyed by the *match* index, not by the position's place in
     * the list: a match that cannot become a position (bought in USD, sold in
     * EUR) comes first here, so the two indexes differ.
     */
    public function testEveryMatchIsLinkedToThePositionItBecameEvenAfterAMatchThatBecameNone(): void
    {
        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle([
            self::trade('BBB', '2024-01-02', '1', '100.00', 'USD'),
            self::trade('BBB', '2024-02-02', '-1', '120.00', 'EUR'),
            self::trade('AAA', '2024-01-02', '10', '1000.00', 'USD'),
            self::trade('AAA', '2024-03-02', '-4', '600.00', 'USD'),
        ]);

        self::assertCount(2, $settlement->matches);
        self::assertSame('BBB', $settlement->matches[0]->symbol);
        self::assertSame('AAA', $settlement->matches[1]->symbol);
        self::assertCount(1, $settlement->positions);
        self::assertSame([1], array_keys($settlement->matchPositions), 'A match that could not become a position has no entry.');
        self::assertSame($settlement->positions[0], $settlement->matchPositions[1]);
    }

    public function testWhatFifoLeftOpenOrUnmatchedIsPassedThrough(): void
    {
        $buy = self::trade('AAA', '2024-01-02', '10', '1000.00', 'USD');
        $orphan = self::trade('BBB', '2024-03-02', '-1', '120.00', 'USD');

        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle([
            $buy,
            self::trade('AAA', '2024-03-02', '-4', '600.00', 'USD'),
            $orphan,
        ]);

        self::assertCount(1, $settlement->openPositions);
        self::assertSame($buy, $settlement->openPositions[0]->trade);
        self::assertSame('6', (string) $settlement->openPositions[0]->quantity);
        self::assertSame(PositionDirection::Long, $settlement->openPositions[0]->direction);
        self::assertCount(1, $settlement->unmatchedSells);
        self::assertSame($orphan->id(), $settlement->unmatchedSells[0]->tradeId);
        self::assertSame([], $settlement->violations);
    }

    public function testNamedLotsReachThePositionsTheyBecome(): void
    {
        $older = self::trade('AAA', '2024-01-10', '10', '1000.00', 'USD');
        $newer = self::trade('AAA', '2024-02-10', '10', '1500.00', 'USD');
        $sale = self::trade('AAA', '2024-03-10', '-10', '2000.00', 'USD');

        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle(
            [$older, $newer, $sale],
            new LotAssignments([$sale->id() => [new LotAllocation($newer->id(), Decimal::of('10'))]]),
        );

        self::assertSame([], $settlement->errors);
        self::assertSame('1500.00', (string) $settlement->positions[0]->buyAmount->value());
        self::assertSame(LotMethod::Specific, $settlement->positions[0]->lotMethod);
    }

    /**
     * A named lot that cannot be honoured blocks the result and points at the
     * FIFO tab, where the lots are chosen - never a quiet return to FIFO.
     */
    public function testAnAssignmentThatCannotBeHonouredBlocksAndPointsAtTheFifoTab(): void
    {
        $lot = self::trade('AAA', '2024-01-10', '10', '1000.00', 'USD');
        $sale = self::trade('AAA', '2024-03-10', '-10', '2000.00', 'USD');

        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle(
            [$lot, $sale],
            new LotAssignments([$sale->id() => [new LotAllocation($lot->id(), Decimal::of('4'))]]),
        );

        self::assertNotEmpty($settlement->errors);
        self::assertSame([], $settlement->positions);
        $diagnostic = $settlement->diagnostics[0];
        self::assertSame('fifo.lot_quantity_mismatch', $diagnostic->code);
        self::assertSame(\App\Web\DiagnosticLevel::Blocking, $diagnostic->level);
        self::assertSame('fifo', $diagnostic->targetTab);
        self::assertSame($sale->id(), $diagnostic->rowId);
    }

    public function testByDefaultNoLegIsMovedOffItsTradeDate(): void
    {
        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle(self::alfa());

        self::assertNull($settlement->positions[0]->buySettlement);
        self::assertNull($settlement->positions[0]->sellSettlement);
        self::assertSame(2025, $settlement->positions[0]->taxYear());
    }

    /**
     * The listing venue's market decides the calendar: XNYS is New York, so the
     * sale of 31 December settles T+1 on 2 January - and moves to that year.
     */
    public function testTheMarketCycleSettlesEachLegOnItsOwnMarket(): void
    {
        $position = (new WorkbenchCalculator(new FifoMatcher()))
            ->settle(self::alfa(), cycle: SettlementCycle::Market)->positions[0];

        self::assertSame('2025-03-04', $position->buySettlement?->format('Y-m-d'));
        self::assertSame('2026-01-02', $position->sellSettlement?->format('Y-m-d'));
        self::assertSame(2026, $position->taxYear());
    }

    /** Without a venue the row's own country stands in for the market. */
    public function testWithoutAVenueTheCountryOfTheRowNamesTheMarket(): void
    {
        $trades = [
            self::trade('BETA', '2025-03-03', '1', '-100.00', 'EUR'),
            self::trade('BETA', '2025-12-23', '-1', '120.00', 'EUR'),
        ];
        $trades = array_map(static fn (Trade $trade): Trade => new Trade(
            $trade->symbol, $trade->date, $trade->quantity, $trade->grossAmount, $trade->externalId, $trade->source,
            new InstrumentDetails('BETA', 'DE'), broker: 'DEGIRO', fifoPool: 'BETA',
        ), $trades);

        $position = (new WorkbenchCalculator(new FifoMatcher()))->settle($trades, cycle: SettlementCycle::Market)->positions[0];

        // T+2 over Xetra's Christmas Eve and both Christmas days.
        self::assertSame('2025-12-30', $position->sellSettlement?->format('Y-m-d'));
    }

    /** An option that expired closes at nothing: there is no trade to settle. */
    public function testAnExpiryIsNeverMovedButTheWritingIs(): void
    {
        $option = static fn (string $date, string $quantity, string $total, PositionEffect $effect): Trade => new Trade(
            'AAA 16JAN26 50 P',
            new DateTimeImmutable($date.' 10:00:00'),
            Decimal::of($quantity),
            Amount::of($total, 'USD'),
            externalId: 'auto:'.$date,
            instrument: new InstrumentDetails('AAA 16JAN26 50 P', 'US', 'XCBO'),
            broker: 'IBKR',
            fifoPool: 'AAA 16JAN26 50 P@USD',
            kind: InstrumentKind::Option,
            effect: $effect,
        );

        $position = (new WorkbenchCalculator(new FifoMatcher()))->settle([
            $option('2025-12-15', '-1', '99', PositionEffect::Open),
            $option('2026-01-16', '1', '0', PositionEffect::Close),
        ], cycle: SettlementCycle::Market)->positions[0];

        self::assertSame('2025-12-16', $position->sellSettlement?->format('Y-m-d'));
        self::assertNull($position->buySettlement);
        self::assertSame('2026-01-16', $position->revenueDate()->format('Y-m-d'));
    }

    /** Cash of zero is no expiry when a fee used the proceeds up: the sale settles like any other. */
    public function testASaleThatNetsZeroAfterItsFeeStillFollowsTheSettlementCycle(): void
    {
        $option = static fn (string $date, string $quantity, string $total, PositionEffect $effect): Trade => new Trade(
            'AAA 16JAN26 50 P',
            new DateTimeImmutable($date.' 10:00:00'),
            Decimal::of($quantity),
            Amount::of($total, 'USD'),
            externalId: 'auto:'.$date,
            instrument: new InstrumentDetails('AAA 16JAN26 50 P', 'US', 'XCBO'),
            broker: 'IBKR',
            commission: Amount::of('1.00', 'USD'),
            fifoPool: 'AAA 16JAN26 50 P@USD',
            kind: InstrumentKind::Option,
            effect: $effect,
        );

        $position = (new WorkbenchCalculator(new FifoMatcher()))->settle([
            $option('2025-12-01', '1', '51', PositionEffect::Open),
            $option('2025-12-31', '-1', '0.00', PositionEffect::Close),
        ], cycle: SettlementCycle::Market)->positions[0];

        self::assertSame('2026-01-02', $position->sellSettlement?->format('Y-m-d'));
        self::assertSame(2026, $position->taxYear());
    }

    /**
     * The net and the fee of a slice round on their own, so together they could
     * say that some shares brought less than nothing. Every slice brings zero
     * or more and the parts add up to the sale. (A slice whose net *and* fee
     * both round to zero is still refused, as it is for any other sale.)
     *
     * @param list<string> $lots
     */
    #[DataProvider('smallSales')]
    public function testASaleBelowItsFeeSettlesOverAnyLots(array $lots, string $net, string $fee, string $brought): void
    {
        $trades = [];
        $total = Decimal::zero();
        foreach ($lots as $index => $quantity) {
            $trades[] = self::withFee(sprintf('2025-01-%02d', $index + 1), $quantity, '100.00', '1.00');
            $total = $total->plus(Decimal::of($quantity));
        }
        $trades[] = self::withFee('2025-03-03', (string) $total->negated(), $net, $fee);

        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle($trades);

        self::assertSame([], $settlement->errors);
        self::assertCount(count($lots), $settlement->positions);

        $sum = Amount::zero('USD');
        foreach ($settlement->positions as $position) {
            $gross = $position->sellAmount->plus($position->sellCommission ?? Amount::zero('USD'));
            self::assertFalse($gross->isNegative());
            $sum = $sum->plus($gross);
        }
        self::assertSame(0, $sum->compareTo(Amount::of($brought, 'USD')));
    }

    /** @return iterable<string, array{list<string>, string, string, string}> */
    public static function smallSales(): iterable
    {
        yield 'one share out of a hundred' => [['1', '99'], '-0.50', '1.00', '0.50'];
        yield 'the slices would bring more than the sale' => [['24', '19', '29', '26', '8', '54', '16', '3'], '-0.91', '1.31', '0.40'];
        yield 'the last slice would go below zero' => [['1', '22', '20', '45', '57', '55', '50'], '-1.01', '2.94', '1.93'];
        yield 'the sale brought one cent' => [['58', '22', '54', '25', '57', '54', '14'], '-1.98', '1.99', '0.01'];
    }

    /** 0.0067 rounds up to 0.01, so 150 slices of a 1.00 fee would take 1.50 of it. */
    public function testTheSlicesOfASaleFeeNeverTakeMoreThanTheFee(): void
    {
        $trades = [];
        for ($day = 0; $day < 150; ++$day) {
            $trades[] = self::withFee((new DateTimeImmutable('2024-01-01'))->modify(sprintf('+%d days', $day))->format('Y-m-d'), '1', '10.00', '0.00');
        }
        $trades[] = self::withFee('2025-03-03', '-150', '1500.00', '1.00');

        $settlement = (new WorkbenchCalculator(new FifoMatcher()))->settle($trades);

        self::assertSame([], $settlement->errors);
        $fees = Amount::zero('USD');
        foreach ($settlement->positions as $position) {
            self::assertFalse($position->sellCommission?->isNegative());
            $fees = $fees->plus($position->sellCommission ?? Amount::zero('USD'));
        }
        self::assertSame('1.00', (string) $fees->value());
    }

    private static function withFee(string $date, string $quantity, string $total, string $fee): Trade
    {
        return new Trade(
            'AAA',
            new DateTimeImmutable($date),
            Decimal::of($quantity),
            Amount::of($total, 'USD'),
            externalId: $date,
            instrument: new InstrumentDetails('AAA', 'US'),
            commission: Amount::of($fee, 'USD'),
        );
    }

    /** @return list<Trade> */
    private static function alfa(): array
    {
        return array_map(static fn (Trade $trade): Trade => new Trade(
            $trade->symbol, $trade->date, $trade->quantity, $trade->grossAmount, $trade->externalId, $trade->source,
            new InstrumentDetails('ALFA', 'US', 'XNYS'), broker: 'IBKR', fifoPool: 'ALFA',
        ), [
            self::trade('ALFA', '2025-03-03', '1', '-100.00', 'USD'),
            self::trade('ALFA', '2025-12-31', '-1', '120.00', 'USD'),
        ]);
    }

    private static function trade(string $symbol, string $date, string $quantity, string $total, string $currency): Trade
    {
        return new Trade(
            $symbol,
            new DateTimeImmutable($date.' 10:00:00'),
            Decimal::of($quantity),
            Amount::of($total, $currency),
            'auto:'.$symbol.$date.$quantity,
            'as.csv',
            new InstrumentDetails($symbol, 'US'),
            broker: 'IBKR',
            fifoPool: $symbol,
        );
    }
}
