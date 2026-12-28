<?php

declare(strict_types=1);

namespace App\Fifo;

/**
 * Why a trade could not be matched. What {@see isReview()} names is reported and
 * the rest of the result stands; every other kind contradicts the data and
 * blocks, because settling around it would drop a premium or a cost silently.
 */
enum FifoViolationKind: string
{
    /**
     * A close found no open position on the opposite side to close - an earlier
     * statement is missing. Like an unmatched stock sale, the close is left out.
     */
    case UnmatchedClose = 'option_unmatched_close';
    /** An open while the opposite side still had lots - a close declared as an open. */
    case OpenAgainstOpposite = 'option_open_against_position';
    /** One queue holds stocks and options; they never settle against each other. */
    case MixedInstrumentKinds = 'mixed_instrument_kinds';
    /** An option trade that does not say whether it opens or closes. */
    case MissingEffect = 'option_effect_missing';

    // Short sales of shares. Only the declared code makes a trade one side.
    /**
     * The part of a cover whose short sale is not in the files. Left out, and
     * never a lot, or it would become the cost of a later sale.
     */
    case StockShortCover = 'stock_short_cover';
    /**
     * A buy without a code while a short sale is open: it may cover it. Kept as
     * a purchase until the user says otherwise.
     */
    case StockShortUndeclaredBuy = 'stock_short_undeclared_buy';
    /** A buy that covers and opens (`C;O`) while the short sale is not in the files: nothing says how to split it. */
    case StockShortOpeningMissing = 'stock_short_opening_missing';

    // A sale tied to named lots (specific identification) that cannot be
    // honoured. Blocking, and never replaced by FIFO in silence.
    /** A named lot is not among the trades at all. */
    case LotMissing = 'lot_missing';
    /** A named lot is not a buy of this queue (another instrument, broker or currency). */
    case LotNotEligible = 'lot_not_eligible';
    /** A named lot was bought after the sale. */
    case LotNotYetOpen = 'lot_not_open';
    /** A named lot holds fewer shares at the sale than named - earlier sales used them. */
    case LotInsufficient = 'lot_insufficient';
    /** The named quantities do not add up to the quantity sold. */
    case LotQuantityMismatch = 'lot_quantity_mismatch';
    /** Lots were named for a trade that is not a stock sale. */
    case AssignmentNotASale = 'lot_not_a_sale';

    /** Reported for the user to check, instead of blocking the result. */
    public function isReview(): bool
    {
        return match ($this) {
            self::UnmatchedClose, self::StockShortCover, self::StockShortUndeclaredBuy => true,
            default => false,
        };
    }

    public function isLotAssignment(): bool
    {
        return match ($this) {
            self::LotMissing, self::LotNotEligible, self::LotNotYetOpen, self::LotInsufficient,
            self::LotQuantityMismatch, self::AssignmentNotASale => true,
            default => false,
        };
    }
}
