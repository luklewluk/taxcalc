<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\CurrencyRate\NbpRate;
use App\CurrencyRate\NbpRateProviderInterface;
use App\Exception\ExchangeRateUnavailableException;
use App\Money\Decimal;
use DateTimeImmutable;

/**
 * An offline provider with a rate per transaction day, so a test can prove in
 * złoty which day's rate converted an amount.
 */
final readonly class DatedNbpRateProvider implements NbpRateProviderInterface
{
    /**
     * @param array<string, string> $rates Y-m-d transaction date => rate
     */
    public function __construct(private array $rates)
    {
    }

    public function rateForPreviousBusinessDay(string $currency, DateTimeImmutable $transactionDate): NbpRate
    {
        $rate = $this->rates[$transactionDate->format('Y-m-d')]
            ?? throw ExchangeRateUnavailableException::forCurrency($currency, $transactionDate);

        return new NbpRate(strtoupper($currency), Decimal::of($rate), $transactionDate->modify('-1 day'), 'TEST/A/NBP');
    }
}
