<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A sale may bring less than its fee took - a cheap option at the minimum
 * commission. The settled cash is then zero or below and keeps its sign, so the
 * przychód is still what the sale brought and the fee still a cost. Test rates:
 * USD 4.0, EUR 4.3.
 */
final class FeeAboveProceedsTest extends WebTestCase
{
    private const string OPTION = 'AAA 20JUN25 120 C';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];

        parent::tearDown();
    }

    #[DataProvider('sales')]
    public function testThePrzychodIsWhatTheSaleBroughtAndTheFeeIsACost(string $file, string $revenue, string $cost): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, $file);

        self::assertSame([$revenue, $cost], self::figures($crawler), 'After the import.');

        // The sign has to survive the form, or the next recalculation loses it.
        $crawler = $client->request(
            'POST',
            '/kalkulator/wynik',
            $crawler->filter('form[data-role="review"]')->form()->getPhpValues(),
        );
        self::assertSame([$revenue, $cost], self::figures($crawler), 'After a recalculation.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function sales(): iterable
    {
        yield 'bought option sold for less than the fee' => [self::ibkr([
            self::option('2025-03-03', '1', '-50', '-1.05', 'O'),
            self::option('2025-05-05', '-1', '1', '-1.05', 'C'),
        ]), '4,00 zł', '208,40 zł'];

        yield 'bought option sold for exactly the fee' => [self::ibkr([
            self::option('2025-03-03', '1', '-50', '-1.05', 'O'),
            self::option('2025-05-05', '-1', '1', '-1', 'C'),
        ]), '4,00 zł', '208,20 zł'];

        yield 'option written for less than the fee, expired' => [self::ibkr([
            self::option('2025-03-03', '-1', '1', '-1.05', 'O'),
            self::option('2025-06-20', '1', '0', '0', 'C;Ep'),
        ]), '4,00 zł', '4,20 zł'];

        yield 'one sale out of two lots' => [self::ibkr([
            self::option('2025-03-03', '1', '-50', '-1', 'O'),
            self::option('2025-04-03', '2', '-80', '-1', 'O'),
            self::option('2025-05-05', '-3', '3', '-3.20', 'C'),
        ]), '12,00 zł', '540,80 zł'];

        yield 'DEGIRO, below zero' => [self::degiro([
            '03-03-2025,10:00,ALFA CORP,US000ALFA001,NDQ,XNAS,1,5.0000,EUR,-5.00,EUR,-2.00,EUR,-7.00,EUR,t-1',
            '05-05-2025,10:00,ALFA CORP,US000ALFA001,NDQ,XNAS,-1,1.5000,EUR,1.50,EUR,-2.00,EUR,-0.50,EUR,t-2',
        ]), '6,45 zł', '38,70 zł'];

        yield 'DEGIRO, exactly zero' => [self::degiro([
            '03-03-2025,10:00,ALFA CORP,US000ALFA001,NDQ,XNAS,1,5.0000,EUR,-5.00,EUR,-2.00,EUR,-7.00,EUR,t-1',
            '05-05-2025,10:00,ALFA CORP,US000ALFA001,NDQ,XNAS,-1,2.0000,EUR,2.00,EUR,-2.00,EUR,0.00,EUR,t-2',
        ]), '8,60 zł', '38,70 zł'];
    }

    public function testASaleThatNetsZeroIsNotCalledAnExpiry(): void
    {
        $client = static::createClient();
        $sold = $this->import($client, self::ibkr([
            self::option('2025-03-03', '1', '-50', '-1.05', 'O'),
            self::option('2025-05-05', '-1', '1', '-1', 'C'),
        ]));
        self::assertStringNotContainsString('wygaśnięcie / przydział', $sold->filter('#panel-fifo [data-fragment="fifo"] tbody')->text());

        $expired = $this->import($client, self::ibkr([
            self::option('2025-03-03', '1', '-50', '-1.05', 'O'),
            self::option('2025-06-20', '-1', '0', '0', 'C;Ep'),
        ]));
        self::assertStringContainsString('wygaśnięcie / przydział', $expired->filter('#panel-fifo [data-fragment="fifo"] tbody')->text());
    }

    /** @return array{string, string} przychód and koszt, as the summary shows them */
    private static function figures(Crawler $crawler): array
    {
        $values = [];
        foreach (['Pole 22 ', 'Pole 23 '] as $label) {
            $pair = $crawler->filter('#panel-summary dl > div')->reduce(
                static fn (Crawler $node): bool => str_starts_with($node->filter('dt')->text(), $label),
            );
            self::assertCount(1, $pair, $crawler->filter('main')->text());
            $values[] = trim((string) preg_replace('/\s+/u', ' ', $pair->filter('dd')->text()));
        }

        return [$values[0], $values[1]];
    }

    /** @param list<string> $trades */
    private static function ibkr(array $trades): string
    {
        return implode("\n", [
            'Statement,Header,Field Name,Field Value',
            'Statement,Data,Title,Activity Statement',
            'Trades,Header,DataDiscriminator,Asset Category,Currency,Symbol,Date/Time,Quantity,T. Price,C. Price,Proceeds,Comm/Fee,Basis,Realized P/L,MTM P/L,Code',
            ...$trades,
            'Financial Instrument Information,Header,Asset Category,Symbol,Description,Conid,Underlying,Listing Exch,Multiplier,Expiry,Delivery Month,Type,Strike,Code',
            'Financial Instrument Information,Data,Equity and Index Options,AAA   250620C00120000,'.self::OPTION.',2001,AAA,CBOE,100,2025-06-20,2025-06,C,120,',
        ])."\n";
    }

    private static function option(string $date, string $quantity, string $proceeds, string $fee, string $code): string
    {
        return sprintf(
            'Trades,Data,Order,Equity and Index Options,USD,%s,"%s, 10:00:00",%s,0.01,0,%s,%s,0,0,0,%s',
            self::OPTION,
            $date,
            $quantity,
            $proceeds,
            $fee,
            $code,
        );
    }

    /** @param list<string> $rows */
    private static function degiro(array $rows): string
    {
        return "Date,Time,Product,ISIN,Reference Exchange,Execution Venue,Quantity,Price,,Value,,Transaction and/or third,,Total,,Order ID\n"
            .implode("\n", $rows)."\n";
    }

    private function import(KernelBrowser $client, string $content): Crawler
    {
        $crawler = $client->request('GET', '/kalkulator');
        $path = tempnam(sys_get_temp_dir(), 'pitfee');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $client->request(
            'POST',
            '/kalkulator/import',
            ['tax_year' => '2025', '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value')],
            ['files' => [new UploadedFile($path, 'plik.csv', 'text/csv', null, true)]],
        );
    }
}
