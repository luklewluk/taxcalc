<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A short sale of shares is not settled, and neither is its cover: both are
 * left out and reported, and the next sale keeps its own cost. The broker's
 * O / C code has to survive the form for that. Test rate: USD 4.0.
 */
final class StockShortFlowTest extends WebTestCase
{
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

    /**
     * @param list<string> $trades
     * @param list<string> $reported beginnings of the items in "Wymaga uwagi"
     */
    #[DataProvider('statements')]
    public function testTheCoverIsNoCostOfTheNextSale(array $trades, string $revenue, string $cost, array $reported): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement($trades));
        self::assertSame([$revenue, $cost], self::figures($crawler), 'After the import.');
        self::assertReported($reported, $crawler);

        $crawler = $client->request(
            'POST',
            '/kalkulator/wynik',
            $crawler->filter('form[data-role="review"]')->form()->getPhpValues(),
        );
        self::assertSame([$revenue, $cost], self::figures($crawler), 'After a recalculation.');
        self::assertReported($reported, $crawler);
    }

    /** @return iterable<string, array{list<string>, string, string, list<string>}> */
    public static function statements(): iterable
    {
        yield 'cheap cover' => [[
            self::trade('2025-02-03', '-10', '1000', 'O'),
            self::trade('2025-03-03', '10', '-800', 'C'),
            self::trade('2025-04-02', '10', '-900', 'O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ], '3 800,00 zł', '3 600,00 zł', ['Krótka sprzedaż AAA z dnia 2025-02-03 (10 szt.)', 'Kupno AAA z dnia 2025-03-03 (10 szt.)']];

        yield 'dear cover, partial fills' => [[
            self::trade('2025-02-03', '-10', '1000', 'O;P'),
            self::trade('2025-03-03', '10', '-1200', 'C;P'),
            self::trade('2025-04-02', '10', '-900', 'O;P'),
            self::trade('2025-05-02', '-10', '950', 'C;P'),
        ], '3 800,00 zł', '3 600,00 zł', ['Krótka sprzedaż AAA z dnia 2025-02-03 (10 szt.)', 'Kupno AAA z dnia 2025-03-03 (10 szt.)']];

        yield 'the short sale was not uploaded' => [[
            self::trade('2025-03-03', '10', '-800', 'C'),
            self::trade('2025-04-02', '10', '-900', 'O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ], '3 800,00 zł', '3 600,00 zł', ['Kupno AAA z dnia 2025-03-03 (10 szt.)']];

        yield 'one buy covers and opens' => [[
            self::trade('2025-02-03', '-10', '1000', 'O'),
            self::trade('2025-03-03', '20', '-1800', 'C;O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ], '3 800,00 zł', '3 600,00 zł', ['Krótka sprzedaż AAA z dnia 2025-02-03 (10 szt.)', 'Kupno AAA z dnia 2025-03-03 (10 szt.)']];
    }

    public function testTheTabsNameBothSidesAndOfferNoCoverAsALot(): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement([
            self::trade('2025-02-03', '-10', '1000', 'O'),
            self::trade('2025-03-03', '10', '-800', 'C'),
            self::trade('2025-04-02', '10', '-900', 'O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ]));

        $results = $crawler->filter('#panel-transactions tbody[id^="row-"]:not([data-row-id=""]) .trade__result')->each(static fn (Crawler $cell): string => $cell->text());
        self::assertCount(4, $results);
        self::assertStringContainsString('krótka sprzedaż: 10', $results[0]);
        self::assertStringContainsString('odkup krótkiej sprzedaży: 10', $results[1]);
        self::assertStringNotContainsString('krótk', $results[2].$results[3]);

        self::assertSame(
            ['open', 'close', 'open', 'close'],
            $crawler->filter('#panel-transactions tbody[id^="row-"]:not([data-row-id=""]) select[name$="[effect]"] option[selected]')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
        );

        // One lot; the short sale, its cover and the sale are on the other side.
        self::assertCount(1, $crawler->filter('#panel-fifo [id^="lot-open-"]'));
        self::assertCount(3, $crawler->filter('#panel-fifo [id^="lot-close-"]'));
        self::assertStringContainsString('2025-04-02', $crawler->filter('#panel-fifo [id^="lot-open-"]')->text());
        // A short sale takes no lot, so there is none to choose for it.
        self::assertCount(1, $crawler->filter('#panel-fifo button[name="lot_edit"]'));
        self::assertCount(1, $crawler->filter('#panel-fifo .lot-method'));
    }

    /** @param list<string> $expected */
    private static function assertReported(array $expected, Crawler $crawler): void
    {
        $text = $crawler->filter('#panel-attention')->text();
        foreach ($expected as $item) {
            self::assertSame(1, substr_count($text, $item), $item);
        }
        self::assertStringNotContainsString('nie ma pokrycia', $text);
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
    private static function statement(array $trades): string
    {
        return implode("\n", [
            'Statement,Header,Field Name,Field Value',
            'Statement,Data,Title,Activity Statement',
            'Trades,Header,DataDiscriminator,Asset Category,Currency,Symbol,Date/Time,Quantity,T. Price,C. Price,Proceeds,Comm/Fee,Basis,Realized P/L,MTM P/L,Code',
            ...$trades,
            'Financial Instrument Information,Header,Asset Category,Symbol,Description,Conid,Security ID,Underlying,Listing Exch,Multiplier,Type,Code',
            'Financial Instrument Information,Data,Stocks,AAA,ALFA CORP,1001,US000ALFA001,AAA,NASDAQ,1,COMMON,',
        ])."\n";
    }

    private static function trade(string $date, string $quantity, string $proceeds, string $code): string
    {
        return sprintf('Trades,Data,Order,Stocks,USD,AAA,"%s, 10:00:00",%s,90,0,%s,0,0,0,0,%s', $date, $quantity, $proceeds, $code);
    }

    private function import(KernelBrowser $client, string $content): Crawler
    {
        $crawler = $client->request('GET', '/kalkulator');
        $path = tempnam(sys_get_temp_dir(), 'pitshort');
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
