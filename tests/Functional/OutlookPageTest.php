<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\Port\WeatherProviderInterface;
use App\Application\UseCase\RefreshWeatherForecast;
use App\Tests\Support\SeedsOutlook;
use App\Tests\Support\StubWeatherProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * /outlook with the feature on. TEST ONLY numbers.
 */
final class OutlookPageTest extends WebTestCase
{
    use SeedsOutlook;

    protected function tearDown(): void
    {
        self::setOutlook('', '');
        parent::tearDown();
    }

    public function testShowsTheCountsAndTheStageWithWordsAndIcons(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('欠航 8 便／予定 250 便', $html);
        self::assertStringContainsString('ややある', $html);
        self::assertStringContainsString('△', $html);
        self::assertStringContainsString('2026年・2027年の12月（2日分）', $html);
        self::assertStringNotContainsString('最後に数えた日', $html);
        self::assertStringContainsString('2027年12月分までを集計', $html);
        self::assertStringContainsString('集計の元は、運航状況（出発・到着の情報）です。', $html);
        self::assertStringContainsString('確定した運航状況ではありません。', $html);
        self::assertStringContainsString('<th scope="col">出発</th>', $html);
        self::assertStringContainsString('<th scope="row">12月</th>', $html);
    }

    public function testACellUnderTheMinimumShowsNoNumbers(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('集計がまだ足りません', $html);
        // The period and the days are shown for it: Arrival of December 2026, one day.
        self::assertStringContainsString('2026年の12月（1日分）', $html);
        self::assertStringNotContainsString('予定 10 便', $html);
        self::assertStringNotContainsString('欠航 0 便', $html);
    }

    public function testSaysWhenTheCountingHasStoppedAndStaysShown(): void
    {
        self::setOutlook('1');
        $note = '現在、集計の更新が止まっています。';
        try {
            // The last day counted by the seed is 2028-01-01: 7 days later, then 8.
            foreach (['2028-01-08T09:00:00+09:00' => false, '2028-01-09T09:00:00+09:00' => true] as $now => $stale) {
                Clock::set(new MockClock($now));
                $client = static::createClient();
                self::resetDatabaseSchema(static::getContainer());
                self::seedOutlook();

                $client->request('GET', '/outlook');
                $html = (string) $client->getResponse()->getContent();

                self::assertResponseStatusCodeSame(200);
                self::assertSame($stale, str_contains($html, $note), $now);
                self::assertStringContainsString('欠航 8 便／予定 250 便', $html);
                self::assertStringNotContainsString('2028-01-01', $html);
                self::assertStringNotContainsString('1月1日', $html);
                self::ensureKernelShutdown();
            }
        } finally {
            Clock::set(new NativeClock());
        }
    }

    public function testNoPercentageIsShown(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        self::assertStringNotContainsString('%', $html);
        self::assertStringNotContainsString('％', $html);
    }

    public function testExplainsThatItIsAForecastAndNotTheDaysStatus(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        self::assertStringContainsString('過去の集計にもとづく目安です。確定した運航状況ではありません。その日の運航を約束するものではありません。', $html);
        self::assertStringContainsString('実際より欠航が少なく表示されることがあります。', $html);
        self::assertStringContainsString('最新の運航状況は、ご利用の航空会社の公式サイトでご確認ください。', $html);
        self::assertStringContainsString('応答が得られなかった日は数えていません。', $html);
        self::assertStringContainsString('欠航には天気以外の理由も含みます。', $html);
        self::assertStringContainsString('集計がまだありません', $html);
        self::assertStringNotContainsString('欠航予定', $html);
        self::assertStringNotContainsString('欠航の見込み', $html);
    }

    public function testIsNeverStored(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());

        $client->request('GET', '/outlook');

        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    public function testNamesNoAirlineAndNoFlight(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook();

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        foreach (['日本航空', 'JAL', 'JAC', '日本エアコミューター'] as $name) {
            self::assertStringNotContainsString($name, $html);
        }
        self::assertDoesNotMatchRegularExpression('/\b[A-Z]{2}\d{3,4}\b/', $html);
    }

    public function testTheRunningMonthIsNotShownSoTwoVisitsNeverShowOneDay(): void
    {
        self::setOutlook('1');
        // The last day counted is in December 2027: that December must stay out.
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlook(false);

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        // Only December 2026 (150 departures, 3 cancelled: too few to show).
        self::assertStringContainsString('2026年の12月（1日分）', $html);
        self::assertStringNotContainsString('2027年の12月', $html);
        self::assertStringNotContainsString('欠航 8 便', $html);
    }

    public function testADirectionNeverCountedShowsOnlyTheNoticeAndNoPeriod(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        self::seedOutlookDeparturesOnly();

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        // The departure cell has its period; the arrival cell has none.
        self::assertSame(1, substr_count($html, '2026年の12月（1日分）'));
        self::assertStringContainsString('欠航 3 便／予定 300 便', $html);
        self::assertSame(1, substr_count($html, '集計がまだ足りません'));
        self::assertStringContainsString('まだ集計に加えていない月（今月を含む）は、表に載せていません（欠航がないという意味ではありません）。', $html);
    }

    public function testTheComingDaysAreShownWithoutAnyWeatherValue(): void
    {
        $this->withWeather(function (KernelBrowser $client, StubWeatherProvider $weather): void {
            $weather->give('2026-12-14', 70.0, 1500.0);
            $weather->give('2026-12-15', 5.0, 30000.0);
            $this->keepForecast();

            $client->request('GET', '/outlook');
            $html = (string) $client->getResponse()->getContent();

            self::assertResponseStatusCodeSame(200);
            self::assertStringContainsString('今日を含む 7 日間の目安', $html);
            self::assertStringContainsString('Weather data by Open-Meteo.com', $html);
            self::assertStringContainsString('href="https://open-meteo.com/"', $html);
            // The page shows what the cron command kept, with its time (JST).
            self::assertStringContainsString('天気の取得：12月14日 09:00', $html);
            // Nothing is counted yet: two days, two directions, every cell says so.
            self::assertSame(4, substr_count($this->section($html), '集計がまだ足りません'));
            self::assertStringContainsString('先の日ほど、目安は外れやすくなります', $html);
            self::assertStringContainsString('相手の空港の天気は使っていません', $html);
            self::assertStringContainsString('欠航には天気以外の理由も含みます', $this->section($html));
            // The forecast itself and the names of the categories are not shown.
            foreach (['70', '1500', 'km/h', '風速', '視程', 'm/s', 'calm', 'windy', 'strong', '強風', '荒天', '欠航予報', '欠航予想'] as $value) {
                self::assertStringNotContainsString($value, $this->section($html));
            }
        });
    }

    public function testThePageNeverAsksTheWeatherSource(): void
    {
        $this->withWeather(function (KernelBrowser $client, StubWeatherProvider $weather): void {
            $weather->give('2026-12-14', 10.0, 20000.0);
            $this->keepForecast();
            $calls = $weather->calls;

            $client->request('GET', '/outlook');

            self::assertSame($calls, $weather->calls, 'Opening the page makes no request to the weather source.');
        });
    }

    public function testNoComingDaysAreShownWhileTheWeatherIsOff(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());

        $client->request('GET', '/outlook');
        $html = (string) $client->getResponse()->getContent();

        self::assertStringNotContainsString('今日を含む 7 日間の目安', $html);
        self::assertStringNotContainsString('Open-Meteo', $html);
    }

    public function testNothingKeptYetIsSaidSoAndThePageStillWorks(): void
    {
        $this->withWeather(function (KernelBrowser $client): void {
            $client->request('GET', '/outlook');
            $html = (string) $client->getResponse()->getContent();

            self::assertResponseStatusCodeSame(200);
            self::assertStringContainsString('今は天気の情報がないため、日ごとの目安を表示できません。', $html);
            self::assertStringContainsString('月ごとの目安', $html);
            self::assertStringNotContainsString('TEST ONLY', $html);
        });
    }

    public function testTheMonthNotesAreInTheMonthSectionAndTheDaysHaveTheirOwn(): void
    {
        $this->withWeather(function (KernelBrowser $client, StubWeatherProvider $weather): void {
            $weather->give('2026-12-14', 10.0, 20000.0);
            $this->keepForecast();

            $client->request('GET', '/outlook');
            $html = (string) $client->getResponse()->getContent();

            $monthSection = substr($html, (int) strpos($html, 'id="outlook-table"'));
            self::assertStringContainsString('月の最後の日まで数え終えてから、その月を集計に加えます', $monthSection);
            self::assertStringNotContainsString('月の最後の日まで数え終えてから', $this->section($html));
            self::assertStringContainsString('実績は、終わった月の分だけを使います', $this->section($html));
        });
    }

    public function testTheInfoPagesNameTheWeatherSourceOnlyWhileTheWeatherIsOn(): void
    {
        self::setOutlook('1');
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());
        $client->request('GET', '/sources');
        self::assertStringNotContainsString('Open-Meteo', (string) $client->getResponse()->getContent());
        self::ensureKernelShutdown();

        $_SERVER['OUTLOOK_WEATHER_ENABLED'] = $_ENV['OUTLOOK_WEATHER_ENABLED'] = '1';
        try {
            $client = static::createClient();
            self::resetDatabaseSchema(static::getContainer());

            $client->request('GET', '/sources');
            $sources = (string) $client->getResponse()->getContent();
            $client->request('GET', '/about');
            $about = (string) $client->getResponse()->getContent();

            self::assertStringContainsString('href="https://open-meteo.com/"', $sources);
            self::assertStringContainsString('CC BY 4.0', $sources);
            self::assertStringContainsString('天気の値と日付は保存せず', $sources);
            self::assertStringContainsString('今日を含む 7 日間の日ごとの目安', $about);
            foreach ([$sources, $about] as $html) {
                self::assertStringNotContainsString('日本航空', $html);
            }
        } finally {
            $_SERVER['OUTLOOK_WEATHER_ENABLED'] = $_ENV['OUTLOOK_WEATHER_ENABLED'] = '';
        }
    }

    /**
     * Runs a test with the weather on, "now" fixed (JST), and the stub as the
     * weather source. The page itself never asks it.
     *
     * @param callable(KernelBrowser, StubWeatherProvider): void $test
     */
    private function withWeather(callable $test): void
    {
        self::setOutlook('1');
        $_SERVER['OUTLOOK_WEATHER_ENABLED'] = $_ENV['OUTLOOK_WEATHER_ENABLED'] = '1';
        Clock::set(new MockClock('2026-12-14T09:00:00+09:00'));
        try {
            $client = static::createClient();
            self::resetDatabaseSchema(static::getContainer());
            /** @var StubWeatherProvider $weather */
            $weather = static::getContainer()->get(WeatherProviderInterface::class);
            $test($client, $weather);
        } finally {
            $_SERVER['OUTLOOK_WEATHER_ENABLED'] = $_ENV['OUTLOOK_WEATHER_ENABLED'] = '';
            Clock::set(new NativeClock());
        }
    }

    /**
     * What the cron command does: asks the source and keeps the categories.
     */
    private function keepForecast(): void
    {
        /** @var RefreshWeatherForecast $refresh */
        $refresh = static::getContainer()->get('test.refresh_weather_forecast');
        $refresh->execute();
    }

    private function section(string $html): string
    {
        $from = (int) strpos($html, 'id="outlook-days"');
        $to = (int) strpos($html, 'id="outlook-table"');

        return substr($html, $from, $to - $from);
    }
}
