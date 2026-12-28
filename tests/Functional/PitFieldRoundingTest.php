<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Each field is shown the way the form defines it, so the figures can be copied
 * and add up there: the basis (31), the tax due (35), the dividend tax due (49)
 * and the total (51) in full zloty, the 19% of the basis (33) with grosze.
 *
 * At the fixed test rate of 4.0 the sale brings 250.65 USD = 1002.60 PLN of
 * income, and the dividend of 132.20 USD, with nothing withheld, 100.47 of tax.
 */
final class PitFieldRoundingTest extends WebTestCase
{
    private const string TRANSACTIONS = <<<'CSV'
        Date,Time,Product,ISIN,Reference,Venue,Quantity,Price,,Local value,,Value,,Exchange rate,Transaction and/or third party costs,,Total,,Order ID
        03-03-2025,10:00,ALFA CORP,US000ALFA001,NDQ,XNAS,1,100.0000,USD,-100.00,USD,-100.00,USD,,,,-100.00,USD,t-7001
        04-06-2025,15:00,ALFA CORP,US000ALFA001,NDQ,XNAS,-1,350.6500,USD,350.65,USD,350.65,USD,,,,350.65,USD,t-7002
        CSV;

    private const string ACCOUNT = <<<'CSV'
        Date,Time,Value date,Product,ISIN,Description,FX,Change,,Balance,,Order Id
        02-04-2025,06:32,02-04-2025,ALFA CORP,US000ALFA001,Dividend,,USD,132.20,USD,132.20,
        CSV;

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

    public function testEveryFieldIsRoundedTheWayTheFormRoundsIt(): void
    {
        $client = static::createClient();
        $crawler = $this->import($client);

        $expected = [
            28 => '1 002,60 zł',
            31 => '1 003 zł',
            33 => '190,57 zł',
            35 => '191 zł',
            47 => '100,47 zł',
            48 => '0,00 zł',
            49 => '100 zł',
            51 => '291 zł',
        ];
        $report = $client->request(
            'POST',
            '/kalkulator/raport',
            $crawler->filter('form[data-role="review"]')->form()->getPhpValues(),
        );

        foreach ($expected as $field => $value) {
            self::assertSame($value, self::field($crawler->filter('#panel-summary'), $field), 'Summary, field '.$field);
            self::assertSame($value, self::field($report->filter('body'), $field), 'Report, field '.$field);
        }
        foreach ([47, 48, 49, 51] as $field) {
            self::assertSame($expected[$field], self::field($crawler->filter('#panel-dividends'), $field), 'Dividends, field '.$field);
        }
    }

    private static function field(Crawler $panel, int $number): string
    {
        $pair = $panel->filter('dl > div')->reduce(
            static fn (Crawler $node): bool => str_starts_with($node->filter('dt')->text(), 'Pole '.$number.' '),
        )->first();

        // The figure is the dd's own text; a note may ride in a nested span.
        $value = (string) preg_replace('/\s+/u', ' ', $pair->filter('dd')->text());

        return 1 === preg_match('/^[\d ,]+ zł/u', $value, $match) ? $match[0] : $value;
    }

    private function import(KernelBrowser $client): Crawler
    {
        $crawler = $client->request('GET', '/kalkulator');

        return $client->request(
            'POST',
            '/kalkulator/import',
            ['tax_year' => '2025', '_token' => (string) $crawler->filter('input[name="_token"]')->attr('value')],
            ['files' => [$this->upload('transakcje.csv', self::TRANSACTIONS), $this->upload('rachunek.csv', self::ACCOUNT)]],
        );
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pitround');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }
}
