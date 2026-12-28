<?php

declare(strict_types=1);

namespace App\Model;

use App\Exception\InvalidRecordException;
use App\Fifo\FifoMatch;
use App\Fifo\InstrumentKind;
use App\Fifo\LotMethod;
use App\Fifo\PositionDirection;
use App\Money\Amount;
use App\Money\Decimal;
use DateTimeImmutable;

/**
 * A normalized, fully closed position: one buy leg matched to one sell leg.
 * This is the common shape every importer produces and the only shape the tax
 * calculator understands.
 *
 * Przychód is always the sell leg and koszt the buy leg. Usually the sell closes
 * the position; for a written option and a short sale of shares (`Short`) the
 * sell opened it and the buy closes it, which moves the tax year to the buy leg,
 * see {@see closeDate()}. What rate converts the przychód is a separate question,
 * see {@see revenueDate()}.
 */
final readonly class ClosedPosition
{
    public function __construct(
        public string $name,
        public string $countryCode,
        public string $currency,
        public DateTimeImmutable $buyDate,
        public Amount $buyAmount,
        public DateTimeImmutable $sellDate,
        public Amount $sellAmount,
        public ?Decimal $quantity,
        public string $source,
        /**
         * Identity of the raw broker transactions behind this position, when the
         * source provided them. See {@see fingerprint()}.
         */
        public ?string $lineageKey = null,
        /**
         * Broker fees, per leg, in the position's own currency, `null` when the
         * source did not report them (a reported `0` is data, not absence).
         *
         * The two sides are *not* symmetric, and this is the whole reason they
         * exist as fields. `buyAmount` is the cash that left the account, so the
         * buy fee is already inside the acquisition cost. `sellAmount` is the
         * cash that entered it, so the sell fee has already been taken *out* of
         * the proceeds - and Polish rules want the declared przychód to be the
         * gross amount due with that fee counted as a koszt odpłatnego zbycia.
         * {@see disposalFee()} is what the tax layer adds back.
         */
        public ?Amount $buyCommission = null,
        public ?Amount $sellCommission = null,
        public ?Amount $buyAutoFx = null,
        public ?Amount $sellAutoFx = null,
        public string $broker = '',
        public string $symbol = '',
        public string $buyTradeId = '',
        public string $sellTradeId = '',
        /** Audit-only execution prices. Tax amounts remain buyAmount/sellAmount. */
        public ?Amount $buyUnitPrice = null,
        public ?Amount $sellUnitPrice = null,
        public InstrumentKind $kind = InstrumentKind::Stock,
        public PositionDirection $direction = PositionDirection::Long,
        /** How the lot was chosen; deliberately outside {@see fingerprint()}. */
        public LotMethod $lotMethod = LotMethod::Fifo,
        /**
         * The day each leg settles, when a settlement cycle is chosen: the leg's
         * NBP rate follows it, and the closing leg's decides the tax year.
         * `null` - the trade date stands. Outside {@see fingerprint()}.
         */
        public ?DateTimeImmutable $buySettlement = null,
        public ?DateTimeImmutable $sellSettlement = null,
        /** The rate of a short sale's proceeds; read for shares only. Outside {@see fingerprint()}. */
        public ShortSaleRate $shortSaleRate = ShortSaleRate::Sale,
    ) {
        // Fees feed the declared przychód and koszt, so they get the same
        // treatment as the legs. Refusing here rather than in the tax layer is
        // deliberate: Amount::plus() would throw CurrencyMismatchException,
        // a LogicException nothing on the report path catches, while every
        // caller of this constructor already turns InvalidRecordException into
        // a message on the offending row. They come first, because the sell leg
        // is judged together with its fee.
        self::assertFee('prowizja zakupu', $buyCommission, $currency);
        self::assertFee('prowizja sprzedaży', $sellCommission, $currency);
        self::assertFee('AutoFX zakupu', $buyAutoFx, $currency);
        self::assertFee('AutoFX sprzedaży', $sellAutoFx, $currency);

        // Invariants live here because this is the one type every importer
        // produces and every form submission is mapped into. A negative or zero
        // leg would otherwise turn into a plausible-looking tax figure.
        if (InstrumentKind::Option !== $kind) {
            self::assertPositive('kwota zakupu', $buyAmount, $currency);
            $this->assertSale();
        } elseif (PositionDirection::Long === $direction) {
            // An option expires or is assigned at nothing, so its *closing* leg
            // may be zero. The opening leg is a premium that was really paid or
            // received.
            self::assertPositive('kwota zakupu', $buyAmount, $currency);
            $this->assertSale(mayCloseAtNothing: true);
        } else {
            $this->assertSale();
            self::assertNotNegative('kwota zakupu', $buyAmount, $currency);

            // A buy includes its fee, so a buy of zero cannot have cost one. (A
            // sale of zero with a fee is a sale the fee used up.)
            foreach ([$buyCommission, $buyAutoFx] as $fee) {
                if ($buyAmount->isZero() && null !== $fee && !$fee->isZero()) {
                    throw new InvalidRecordException(sprintf(
                        'Zamknięcie opcji kwotą 0 (wygaśnięcie, przydział) nie może mieć opłaty %s %s.',
                        (string) $fee->value(),
                        $fee->currency(),
                    ));
                }
            }
        }

        if (null !== $quantity && !$quantity->isPositive()) {
            throw InvalidRecordException::quantityMustBePositive((string) $quantity);
        }
    }

    /**
     * The cost of *disposing* of this position: the fees the broker took out of
     * the settled proceeds, summed in the position's currency.
     *
     * `null` means no fee was reported on either side, i.e. the split between
     * przychód and koszt cannot be made for this position - the settled cash is
     * all the source gave us. A reported `0` is not absence, and one reported
     * fee next to one absent one sums to the reported one.
     *
     * Note the difference from {@see \App\Import\CsvImportService::sumOptional()},
     * which is deliberately null-annihilating: there, a partial fee would
     * misdescribe an aggregated order, so it is dropped. Here, dropping it would
     * silently understate a tax figure for the commonest DEGIRO export, whose
     * files carry a transaction fee and no AutoFX column at all.
     */
    public function disposalFee(): ?Amount
    {
        $reported = array_values(array_filter(
            [$this->sellCommission, $this->sellAutoFx],
            static fn (?Amount $fee): bool => null !== $fee,
        ));

        return [] === $reported ? null : Amount::sum($this->currency, ...$reported);
    }

    /**
     * The sell leg is net of the broker's fee, so it may be zero or below when
     * the fee used the proceeds up; what counts is the przychód, the net with
     * the fee back. That may round to nothing for a slice of such a sale (one
     * share out of a hundred), never fall below it. A sale of zero without a fee
     * is only an option closing at nothing.
     */
    private function assertSale(bool $mayCloseAtNothing = false): void
    {
        if ($this->sellAmount->currency() !== $this->currency) {
            throw InvalidRecordException::currencyMismatch('kwota sprzedaży', $this->currency, $this->sellAmount->currency());
        }

        if ($this->sellAmount->isPositive() || ($mayCloseAtNothing && $this->sellAmount->isZero())) {
            return;
        }

        $fee = $this->disposalFee();
        if (null === $fee || !$fee->isPositive() || $this->sellAmount->plus($fee)->isNegative()) {
            throw InvalidRecordException::amountMustBePositive('kwota sprzedaży', $this->sellAmount);
        }
    }

    private static function assertFee(string $field, ?Amount $fee, string $currency): void
    {
        if (null === $fee) {
            return;
        }

        if ($fee->currency() !== $currency) {
            throw InvalidRecordException::currencyMismatch($field, $currency, $fee->currency());
        }

        if ($fee->isNegative()) {
            throw InvalidRecordException::amountMustNotBeNegative($field, $fee);
        }
    }

    private static function assertNotNegative(string $field, Amount $amount, string $currency): void
    {
        if ($amount->currency() !== $currency) {
            throw InvalidRecordException::currencyMismatch($field, $currency, $amount->currency());
        }

        if ($amount->isNegative()) {
            throw InvalidRecordException::amountMustNotBeNegative($field, $amount);
        }
    }

    private static function assertPositive(string $field, Amount $amount, string $currency): void
    {
        if ($amount->currency() !== $currency) {
            throw InvalidRecordException::currencyMismatch($field, $currency, $amount->currency());
        }

        if (!$amount->isPositive()) {
            throw InvalidRecordException::amountMustBePositive($field, $amount);
        }
    }

    /**
     * The settled record of one FIFO match. One place builds it, so the kind
     * and direction of an option can never be dropped on the way. Times are
     * reset to midnight: they ordered the queue, but the NBP rate and the tax
     * year are per day.
     *
     * @throws InvalidRecordException when the match breaks a record invariant
     */
    public static function fromMatch(FifoMatch $match, string $name, string $country, string $source): self
    {
        return new self(
            $name,
            $country,
            $match->buyCost->currency(),
            $match->buyDate->setTime(0, 0),
            $match->buyCost,
            $match->sellDate->setTime(0, 0),
            $match->sellProceeds,
            $match->quantity,
            $source,
            $match->lineageKey(),
            $match->buyCommission,
            $match->sellCommission,
            $match->buyAutoFx,
            $match->sellAutoFx,
            $match->broker,
            $match->symbol,
            $match->buyTradeId,
            $match->sellTradeId,
            $match->buyUnitPrice,
            $match->sellUnitPrice,
            $match->kind,
            $match->direction,
            $match->lotMethod,
        );
    }

    /** The same position with the days its legs settle; `null` keeps a leg on its trade date. */
    public function withSettlement(?DateTimeImmutable $buy, ?DateTimeImmutable $sell): self
    {
        return new self(
            $this->name, $this->countryCode, $this->currency, $this->buyDate, $this->buyAmount,
            $this->sellDate, $this->sellAmount, $this->quantity, $this->source, $this->lineageKey,
            $this->buyCommission, $this->sellCommission, $this->buyAutoFx, $this->sellAutoFx,
            $this->broker, $this->symbol, $this->buyTradeId, $this->sellTradeId,
            $this->buyUnitPrice, $this->sellUnitPrice, $this->kind, $this->direction, $this->lotMethod,
            $buy, $sell, $this->shortSaleRate,
        );
    }

    /** The same position with the chosen rate for the proceeds of a short sale. */
    public function withShortSaleRate(ShortSaleRate $rate): self
    {
        return new self(
            $this->name, $this->countryCode, $this->currency, $this->buyDate, $this->buyAmount,
            $this->sellDate, $this->sellAmount, $this->quantity, $this->source, $this->lineageKey,
            $this->buyCommission, $this->sellCommission, $this->buyAutoFx, $this->sellAutoFx,
            $this->broker, $this->symbol, $this->buyTradeId, $this->sellTradeId,
            $this->buyUnitPrice, $this->sellUnitPrice, $this->kind, $this->direction, $this->lotMethod,
            $this->buySettlement, $this->sellSettlement, $rate,
        );
    }

    /** The day whose preceding business day's NBP rate converts the buy leg. */
    public function buyRateDate(): DateTimeImmutable
    {
        return $this->buySettlement ?? $this->buyDate;
    }

    /** The day whose preceding business day's NBP rate converts the sell leg. */
    public function sellRateDate(): DateTimeImmutable
    {
        return $this->sellSettlement ?? $this->sellDate;
    }

    public function isOption(): bool
    {
        return InstrumentKind::Option === $this->kind;
    }

    public function isShort(): bool
    {
        return PositionDirection::Short === $this->direction;
    }

    /** Shares sold short, as opposed to a written option. */
    public function isShortSale(): bool
    {
        return $this->isShort() && !$this->isOption();
    }

    /**
     * An option that expired or was assigned: its closing leg moved no cash and
     * cost no fee. A closing sale of zero *with* a fee was an ordinary trade.
     */
    public function closedAtNothing(): bool
    {
        if (!$this->isOption()) {
            return false;
        }

        return $this->isShort()
            ? $this->buyAmount->isZero()
            : $this->sellAmount->isZero() && !($this->disposalFee()?->isPositive() ?? false);
    }

    public function openDate(): DateTimeImmutable
    {
        return $this->isShort() ? $this->sellDate : $this->buyDate;
    }

    /**
     * The day the position closed: the sale, or for a short position the buy
     * that closed it (a cover, a buy-to-close, expiry, assignment).
     */
    public function closeDate(): DateTimeImmutable
    {
        return $this->isShort() ? $this->buyDate : $this->sellDate;
    }

    /**
     * The day whose preceding business day's NBP rate converts the przychód
     * (art. 11a ust. 1). An option premium is przychód only when the position
     * closes (art. 17 ust. 1b), so for a written option that is the closing
     * buy, not the day the premium was received. For a short sale of shares the
     * law leaves it open and {@see ShortSaleRate} decides.
     */
    public function revenueDate(): DateTimeImmutable
    {
        if (!$this->isShort() || ($this->isShortSale() && ShortSaleRate::Sale === $this->shortSaleRate)) {
            return $this->sellRateDate();
        }

        return $this->buyRateDate();
    }

    /**
     * Every day whose NBP rate this position needs: the cost on the buy, the
     * disposal fee on the sell, and the przychód on {@see revenueDate()}.
     *
     * @return list<DateTimeImmutable>
     */
    public function conversionDates(): array
    {
        $dates = [];
        foreach ([$this->buyRateDate(), $this->sellRateDate(), $this->revenueDate()] as $date) {
            $dates[$date->format('Y-m-d')] ??= $date;
        }

        return array_values($dates);
    }

    /**
     * The tax year a position belongs to is the year the income was realised,
     * i.e. the year it *closed* - the sale of shares held, the cover of shares
     * sold short (art. 24 ust. 13) - or, under a settlement cycle, the year that
     * closing leg settled. The opening leg may well be from an earlier year, and
     * the rate that converts the przychód never moves it.
     */
    public function taxYear(): int
    {
        return (int) ($this->isShort() ? $this->buyRateDate() : $this->sellRateDate())->format('Y');
    }

    /** The year the position was opened, counted on the same day as {@see taxYear()}. */
    public function openYear(): int
    {
        return (int) ($this->isShort() ? $this->sellRateDate() : $this->buyRateDate())->format('Y');
    }

    /**
     * Stable identity used to drop duplicates when the same statement is
     * uploaded twice. Derived purely from content or from the broker's own
     * transaction IDs, so it stays the same across requests without anything
     * being persisted.
     *
     * When a lineage key is available it wins, because content alone cannot
     * distinguish two genuine identical fills of the same instrument on the same
     * day - collapsing those would silently understate the tax due.
     */
    public function fingerprint(): string
    {
        // Appended only for options and short sales, so every ordinary stock
        // position keeps the identity a workbench posted before they existed.
        $kind = $this->isOption() || $this->isShort() ? '|'.$this->kind->value.'|'.$this->direction->value : '';

        if (null !== $this->lineageKey) {
            return hash('sha256', 'position-lineage|'.$this->lineageKey.$kind);
        }

        return hash('sha256', $kind.implode('|', [
            'position',
            $this->name,
            $this->countryCode,
            $this->currency,
            $this->buyDate->format('Y-m-d'),
            (string) $this->buyAmount->value(),
            $this->sellDate->format('Y-m-d'),
            (string) $this->sellAmount->value(),
            (string) $this->quantity,
        ]));
    }
}
