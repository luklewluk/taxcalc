<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A short sale of shares settles against its cover, in the year of the cover,
 * and the next sale keeps its own cost. The broker's O / C code has to survive
 * the form for that. Test rate: USD 4.0; the rate date is the day before.
 */
final class StockShortFlowTest extends WebTestCase
{
    private const string COSTS = 'opłat za pożyczenie';

    private const string OUTSIDE_EU = 'poza Unią Europejską';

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
    public function testAShortSaleSettlesAgainstItsCover(array $trades, string $revenue, string $cost, array $reported): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement($trades));
        self::assertSame([$revenue, $cost], self::figures($crawler), 'After the import.');
        self::assertReported($reported, $crawler);

        $crawler = $client->request('POST', '/kalkulator/wynik', self::payload($crawler));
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
        ], '7 800,00 zł', '6 800,00 zł', [self::COSTS]];

        yield 'dear cover, partial fills' => [[
            self::trade('2025-02-03', '-10', '1000', 'O;P'),
            self::trade('2025-03-03', '10', '-1200', 'C;P'),
            self::trade('2025-04-02', '10', '-900', 'O;P'),
            self::trade('2025-05-02', '-10', '950', 'C;P'),
        ], '7 800,00 zł', '8 400,00 zł', [self::COSTS]];

        yield 'the short sale was not uploaded' => [[
            self::trade('2025-03-03', '10', '-800', 'C'),
            self::trade('2025-04-02', '10', '-900', 'O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ], '3 800,00 zł', '3 600,00 zł', ['Kupno AAA z dnia 2025-03-03 (10 szt.)']];

        yield 'one buy covers and opens' => [[
            self::trade('2025-02-03', '-10', '1000', 'O'),
            self::trade('2025-03-03', '20', '-1800', 'C;O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ], '7 800,00 zł', '7 200,00 zł', [self::COSTS]];

        // A call assigned without shares: the broker sells them short.
        yield 'an assigned call' => [[
            self::option('AAA 21MAR25 100 C', '2025-02-03', '-1', '200', '-1', 'O'),
            self::option('AAA 21MAR25 100 C', '2025-03-21', '1', '0', '0', 'A;C'),
            self::trade('2025-03-21', '-100', '10000', 'A;O'),
            self::trade('2025-03-24', '100', '-10300', 'C'),
            self::trade('2025-04-02', '100', '-9000', 'O'),
            self::trade('2025-05-02', '-100', '9500', 'C'),
        ], '78 800,00 zł', '77 204,00 zł', [self::COSTS]];

        yield 'an exercised put' => [[
            self::option('AAA 21MAR25 95 P', '2025-02-03', '1', '-200', '-1', 'O'),
            self::option('AAA 21MAR25 95 P', '2025-03-21', '-1', '0', '0', 'C;Ex'),
            self::trade('2025-03-21', '-100', '9500', 'Ex;O'),
            self::trade('2025-03-24', '100', '-9200', 'C'),
        ], '38 000,00 zł', '37 604,00 zł', [self::COSTS]];
    }

    public function testAShortSaleCoveredInTheNextYearIsIncomeOfThatYear(): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement([
            self::trade('2025-12-15', '-10', '1000', 'O'),
            self::trade('2026-01-16', '10', '-800', 'C'),
        ]));
        self::assertSame(['0,00 zł', '0,00 zł'], self::figures($crawler));
        self::assertReported([self::OUTSIDE_EU], $crawler);

        $crawler = $client->request('POST', '/kalkulator/wynik', ['tax_year' => '2026'] + self::payload($crawler));
        self::assertSame(['4 000,00 zł', '3 200,00 zł'], self::figures($crawler));
        self::assertReported([self::COSTS, self::OUTSIDE_EU], $crawler);
    }

    public function testTheRateOfTheProceedsIsASetting(): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement([
            self::trade('2025-02-03', '-10', '1000', 'O', '-1'),
            self::trade('2025-03-03', '10', '-800', 'C', '-1'),
        ]));

        $select = $crawler->filter('#panel-settings select[name="short_sale_rate"]');
        self::assertSame(1, $select->count());
        self::assertSame(0, $crawler->filter('[data-fragment] select[name="short_sale_rate"]')->count());
        self::assertSame('sale', $select->filter('option[selected]')->attr('value'));
        self::assertNotNull($select->attr('data-full-reload'));

        $pairs = $crawler->filter('#panel-fifo [data-fragment="fifo"]');
        self::assertStringContainsString('krótka sprzedaż', $pairs->filter('tbody th')->text());
        self::assertStringContainsString('2025-02-02', $pairs->filter('tbody')->text());
        self::assertStringNotContainsString('prowizja: ', $pairs->filter('tbody')->text());
        self::assertStringContainsString('art. 24 ust. 13', $pairs->filter('[data-calc-notes]')->text());
        self::assertStringContainsString('dochód jest ten sam', $crawler->filter('[aria-labelledby="pit-akcje"]')->text());

        $payload = ['short_sale_rate' => 'cover'] + self::payload($crawler);
        $crawler = $client->request('POST', '/kalkulator/wynik', $payload);
        self::assertSame('cover', $crawler->filter('select[name="short_sale_rate"] option[selected]')->attr('value'));
        // The proceeds move to the cover's rate, the fee of the sale does not.
        $cells = $crawler->filter('#panel-fifo [data-fragment="fifo"] tbody td')->each(static fn (Crawler $cell): string => $cell->text());
        self::assertStringContainsString('2025-03-02', $cells[12]);
        self::assertStringContainsString('prowizja: 4.0000 z 2025-02-02', $cells[12]);
        $stock = $crawler->filter('[aria-labelledby="pit-akcje"]')->text();
        self::assertStringNotContainsString('dochód jest ten sam', $stock);
        self::assertStringContainsString('przy krótkiej sprzedaży', $stock);

        $client->request('POST', '/kalkulator/raport.csv', $payload);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"Kurs przychodu z krotkiej sprzedazy"', (string) $client->getResponse()->getContent());

        $client->request('POST', '/kalkulator/raport', $payload);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('krótka sprzedaż', (string) $client->getResponse()->getContent());
    }

    /** DEGIRO and rows typed by hand carry no codes; the form field is what declares a short sale. */
    public function testAShortSaleCanBeDeclaredInTheForm(): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement([
            self::trade('2025-02-03', '-10', '1000', ''),
            self::trade('2025-03-03', '10', '-800', ''),
        ]));
        self::assertStringContainsString('nie ma pokrycia', $crawler->filter('#panel-attention')->text());

        $payload = self::payload($crawler);
        $payload['trades'][0]['effect'] = 'open';
        $crawler = $client->request('POST', '/kalkulator/wynik', $payload);
        self::assertSame(['0,00 zł', '0,00 zł'], self::figures($crawler));
        self::assertReported(['Kupno AAA z dnia 2025-03-03 (10 szt.)', self::OUTSIDE_EU], $crawler);
        self::assertSame('edit', $crawler->filter('#panel-attention a[href^="#row-"]')->attr('data-row-intent'));

        $payload['trades'][1]['effect'] = 'close';
        $crawler = $client->request('POST', '/kalkulator/wynik', $payload);
        self::assertSame(['4 000,00 zł', '3 200,00 zł'], self::figures($crawler));
        self::assertReported([self::COSTS], $crawler);
    }

    public function testTheTabsNameBothSidesOfAShortSale(): void
    {
        $client = static::createClient();
        $crawler = $this->import($client, self::statement([
            self::trade('2025-02-03', '-10', '1000', 'O'),
            self::trade('2025-03-03', '4', '-320', 'C'),
            self::trade('2025-04-02', '10', '-900', 'O'),
            self::trade('2025-05-02', '-10', '950', 'C'),
        ]));

        $rows = $crawler->filter('#panel-transactions tbody[id^="row-"]:not([data-row-id=""]) .trade__summary')->each(static fn (Crawler $row): string => $row->text());
        self::assertCount(4, $rows);
        self::assertStringContainsString('krótka sprzedaż', $rows[0]);
        self::assertStringContainsString('otwarta krótka: 6', $rows[0]);
        self::assertStringContainsString('odkup krótkiej sprzedaży', $rows[1]);
        self::assertStringContainsString('rok 2025', $rows[1]);
        self::assertStringNotContainsString('krótk', $rows[2].$rows[3]);
        self::assertStringContainsString('krótka pozycja 6 szt.', $crawler->filter('#panel-transactions .instrument__meta')->text());
        self::assertStringContainsString('Zamyka krótką sprzedaż', $crawler->filter('#panel-transactions')->text());

        self::assertSame(
            ['open', 'close', 'open', 'close'],
            $crawler->filter('#panel-transactions tbody[id^="row-"]:not([data-row-id=""]) select[name$="[effect]"] option[selected]')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
        );

        // The short sale opens and its cover closes, beside the ordinary pair.
        $openings = $crawler->filter('#panel-fifo [id^="lot-open-"]')->each(static fn (Crawler $lot): string => $lot->text());
        $closings = $crawler->filter('#panel-fifo [id^="lot-close-"]')->each(static fn (Crawler $lot): string => $lot->text());
        self::assertCount(2, $openings);
        self::assertCount(2, $closings);
        self::assertStringContainsString('2025-02-03', $openings[0]);
        self::assertStringContainsString('krótka sprzedaż', $openings[0]);
        self::assertStringContainsString('otwarta krótka 6 szt.', $openings[0]);
        self::assertStringContainsString('← P1', $closings[0]);
        self::assertStringContainsString('← P2', $closings[1]);
        // Only the ordinary sale has lots to choose from.
        self::assertCount(1, $crawler->filter('#panel-fifo button[name="lot_edit"]'));
        self::assertCount(1, $crawler->filter('#panel-fifo .lot-method'));
    }

    /** @param list<string> $expected */
    private static function assertReported(array $expected, Crawler $crawler): void
    {
        $text = $crawler->filter('#panel-attention')->text();
        foreach ($expected as $item) {
            self::assertSame(1, substr_count($text, $item), $item.' in: '.$text);
        }
        foreach (array_diff([self::COSTS, self::OUTSIDE_EU], $expected) as $item) {
            self::assertStringNotContainsString($item, $text);
        }
        self::assertStringNotContainsString('nie ma pokrycia', $text);
    }

    /** @return array<string, mixed> */
    private static function payload(Crawler $crawler): array
    {
        return $crawler->filter('form[data-role="review"]')->form()->getPhpValues();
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
            'Financial Instrument Information,Header,Asset Category,Symbol,Description,Conid,Underlying,Listing Exch,Multiplier,Expiry,Delivery Month,Type,Strike,Code',
            'Financial Instrument Information,Data,Equity and Index Options,AAA   250321C00100000,AAA 21MAR25 100 C,2002,AAA,CBOE,100,2025-03-21,2025-03,C,100,',
            'Financial Instrument Information,Data,Equity and Index Options,AAA   250321P00095000,AAA 21MAR25 95 P,2003,AAA,CBOE,100,2025-03-21,2025-03,P,95,',
        ])."\n";
    }

    private static function trade(string $date, string $quantity, string $proceeds, string $code, string $fee = '0'): string
    {
        return sprintf('Trades,Data,Order,Stocks,USD,AAA,"%s, 10:00:00",%s,90,0,%s,%s,0,0,0,%s', $date, $quantity, $proceeds, $fee, $code);
    }

    private static function option(string $symbol, string $date, string $quantity, string $proceeds, string $fee, string $code): string
    {
        return sprintf('Trades,Data,Order,Equity and Index Options,USD,%s,"%s, 10:00:00",%s,2,0,%s,%s,0,0,0,%s', $symbol, $date, $quantity, $proceeds, $fee, $code);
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
