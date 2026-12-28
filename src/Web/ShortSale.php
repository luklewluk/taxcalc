<?php

declare(strict_types=1);

namespace App\Web;

/**
 * One short sale of shares, seen by the years it touches - one for each cover,
 * and one for what is still open. Kept for every year, so the check that needs
 * it ({@see ShortSaleReview}) does not depend on which year is being settled.
 */
final readonly class ShortSale
{
    public function __construct(
        public string $tradeId,
        public string $symbol,
        /** The day of the sale, `Y-m-d`. */
        public string $date,
        /** Country of the exchange it was made on. */
        public string $market,
        public int $openYear,
        /** The year it was covered in, i.e. its tax year; `null` while it is open. */
        public ?int $coverYear,
    ) {
    }
}
