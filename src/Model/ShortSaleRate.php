<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Which day's NBP rate converts the proceeds of a short sale of shares.
 *
 * Art. 24 ust. 13 fixes the day the *income* is established - when the borrowed
 * shares are returned - and with it the tax year, but says nothing about a
 * rate. One reading takes the rate of the sale, when ownership passed to the
 * buyer (art. 17 ust. 1ab pkt 1); the other the rate of the cover. The law
 * leaves it open, so this is a setting, never a finding.
 */
enum ShortSaleRate: string
{
    case Sale = 'sale';
    case Cover = 'cover';

    public function label(): string
    {
        return match ($this) {
            self::Sale => 'Kurs sprzed dnia sprzedaży',
            self::Cover => 'Kurs sprzed dnia odkupu',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Sale => 'Kurs NBP z dnia roboczego przed krótką sprzedażą. Przychód ze zbycia papierów '
                .'powstaje, gdy ich własność przechodzi na nabywcę (art. 17 ust. 1ab pkt 1), a przelicza '
                .'się go kursem sprzed tego dnia (art. 11a ust. 1). Dochód zawiera wtedy także zmianę '
                .'kursu waluty między sprzedażą a odkupem.',
            self::Cover => 'Kurs NBP z dnia roboczego przed odkupem. Dochód z krótkiej sprzedaży ustala się '
                .'na dzień zwrotu pożyczonych papierów (art. 24 ust. 13), więc można przyjąć, że wtedy '
                .'powstaje też przychód. Przychód i koszt mają wtedy ten sam kurs.',
        };
    }
}
