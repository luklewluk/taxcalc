<?php

declare(strict_types=1);

namespace App\Web;

/**
 * What the calculator cannot answer about the short sales it settled.
 *
 * Art. 24 ust. 13 puts the income of a short sale in the year of its cover, but
 * speaks of a regulated market, and no ruling confirms that this reaches an
 * exchange outside the EU. A sale covered in its own year belongs to that year
 * under any answer, so only one that was not is worth the user's attention. And
 * the costs of holding a short position are in no trade row, so once per year
 * the user is told they are missing.
 */
final class ShortSaleReview
{
    public const string COSTS = 'position.short_sale_costs';

    public const string OUTSIDE_EU = 'position.short_sale_outside_eu';

    private const array EU = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU',
        'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * @param list<ShortSale> $sales every year's, see {@see SettlementResult::$shortSales}
     *
     * @return list<Diagnostic> for the settled year
     */
    public static function inspect(array $sales, int $year): array
    {
        $diagnostics = [];
        foreach ($sales as $sale) {
            if ($sale->coverYear === $year) {
                $diagnostics[self::COSTS] = Diagnostic::review(
                    self::COSTS,
                    'Do kosztów krótkiej sprzedaży nie wliczono opłat za pożyczenie akcji ani wypłaconych '
                    .'równowartości dywidend, bo nie ma ich w wierszach transakcji. Bez nich dochód może być '
                    .'zawyżony. Znajdź je w wyciągu brokera i uwzględnij samodzielnie.',
                    'fifo',
                );
            }
        }

        foreach ($sales as $sale) {
            if (in_array($sale->market, self::EU, true) || $sale->openYear === $sale->coverYear
                || !in_array($year, [$sale->openYear, $sale->coverYear], true)) {
                continue;
            }
            // One item per sale, however many covers closed it.
            $diagnostics[$sale->tradeId] = Diagnostic::review(
                self::OUTSIDE_EU,
                sprintf(
                    'Krótka sprzedaż %s z dnia %s, zawarta na giełdzie poza Unią Europejską, nie została w całości '
                    .'odkupiona w tym samym roku. Kalkulator zalicza dochód do roku odkupu (art. 24 ust. 13 ustawy '
                    .'o PIT), ale przepis mówi o rynku regulowanym i nie ma potwierdzenia, że obejmuje takie giełdy. '
                    .'Sprawdź, w którym roku ją wykazać.',
                    $sale->symbol,
                    $sale->date,
                ),
                'transactions',
                $sale->tradeId ?: null,
            );
        }

        return array_values($diagnostics);
    }
}
