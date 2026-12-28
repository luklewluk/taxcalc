<?php

declare(strict_types=1);

namespace App\Fifo;

/**
 * Which side opened a position. Long: bought, then sold. Short: sold first - an
 * option written, shares sold short - and closed by a buy.
 */
enum PositionDirection: string
{
    case Long = 'long';
    case Short = 'short';

    public function label(): string
    {
        return match ($this) {
            self::Long => 'długa',
            self::Short => 'krótka',
        };
    }
}
