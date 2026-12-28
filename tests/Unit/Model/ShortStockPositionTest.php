<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Exception\InvalidRecordException;
use App\Fifo\InstrumentKind;
use App\Fifo\PositionDirection;
use App\Model\ClosedPosition;
use App\Model\ShortSaleRate;
use App\Money\Amount;
use App\Money\Decimal;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A short sale of shares closes on its cover, which decides the tax year (art.
 * 24 ust. 13). Which day's rate converts the proceeds is the user's choice,
 * and that choice never moves the year or the identity.
 */
#[CoversClass(ClosedPosition::class)]
#[CoversClass(ShortSaleRate::class)]
final class ShortStockPositionTest extends TestCase
{
    public function testTheCoverDecidesTheYearAndTheSaleTheRateOfItsProceeds(): void
    {
        $position = self::position();

        self::assertTrue($position->isShort());
        self::assertSame('2025-12-15', $position->openDate()->format('Y-m-d'));
        self::assertSame('2026-01-16', $position->closeDate()->format('Y-m-d'));
        self::assertSame(2026, $position->taxYear());
        self::assertSame(2025, $position->openYear());
        self::assertSame('2025-12-15', $position->revenueDate()->format('Y-m-d'));
        self::assertSame(['2026-01-16', '2025-12-15'], self::days($position->conversionDates()));
    }

    public function testTheOtherReadingConvertsTheProceedsAtTheCover(): void
    {
        $position = self::position()->withShortSaleRate(ShortSaleRate::Cover);

        self::assertSame('2026-01-16', $position->revenueDate()->format('Y-m-d'));
        self::assertSame(2026, $position->taxYear());
        self::assertSame(['2026-01-16', '2025-12-15'], self::days($position->conversionDates()));
        self::assertSame(self::position()->fingerprint(), $position->fingerprint());
    }

    public function testASettlementCycleMovesBothLegsAndTheYear(): void
    {
        $buy = new DateTimeImmutable('2026-01-02');
        $sell = new DateTimeImmutable('2025-12-16');
        $position = self::position(cover: '2025-12-31')->withShortSaleRate(ShortSaleRate::Cover)->withSettlement($buy, $sell);

        self::assertSame(2026, $position->taxYear());
        self::assertSame(2025, $position->openYear());
        self::assertSame('2026-01-02', $position->revenueDate()->format('Y-m-d'), 'The chosen rate survives the settlement days.');
        self::assertSame('2025-12-16', $position->withShortSaleRate(ShortSaleRate::Sale)->revenueDate()->format('Y-m-d'));
    }

    /** The law is not open there: a premium is przychód only when the option closes. */
    public function testTheChoiceMovesNeitherAWrittenOptionNorAnOrdinarySale(): void
    {
        $written = self::position(InstrumentKind::Option);
        $long = self::position(direction: PositionDirection::Long, cover: '2025-03-03');

        foreach (ShortSaleRate::cases() as $rate) {
            self::assertSame('2026-01-16', $written->withShortSaleRate($rate)->revenueDate()->format('Y-m-d'));
            self::assertSame('2025-12-15', $long->withShortSaleRate($rate)->revenueDate()->format('Y-m-d'));
        }
    }

    public function testAShortSaleIsNotTheSamePositionAsAnOrdinaryOne(): void
    {
        self::assertNotSame(
            self::position(direction: PositionDirection::Long)->fingerprint(),
            self::position()->fingerprint(),
        );
    }

    public function testNeitherLegMayBeNothing(): void
    {
        foreach ([['0', '1000'], ['800', '0'], ['-800', '1000']] as [$buy, $sell]) {
            try {
                self::position(buy: $buy, sell: $sell);
                self::fail(sprintf('Accepted %s / %s.', $buy, $sell));
            } catch (InvalidRecordException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param list<DateTimeImmutable> $dates
     *
     * @return list<string>
     */
    private static function days(array $dates): array
    {
        return array_map(static fn (DateTimeImmutable $date): string => $date->format('Y-m-d'), $dates);
    }

    private static function position(
        InstrumentKind $kind = InstrumentKind::Stock,
        PositionDirection $direction = PositionDirection::Short,
        string $cover = '2026-01-16',
        string $buy = '800',
        string $sell = '1000',
    ): ClosedPosition {
        return new ClosedPosition(
            'ALFA CORP',
            'US',
            'USD',
            new DateTimeImmutable($cover),
            Amount::of($buy, 'USD'),
            new DateTimeImmutable('2025-12-15'),
            Amount::of($sell, 'USD'),
            Decimal::of('10'),
            'f.csv',
            kind: $kind,
            direction: $direction,
        );
    }
}
