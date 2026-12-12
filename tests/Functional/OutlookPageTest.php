<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\SeedsOutlook;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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

        self::assertStringContainsString('過去の集計にもとづく予報（目安）です。確定した運航状況ではありません。その日の運航を約束するものではありません。', $html);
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
}
