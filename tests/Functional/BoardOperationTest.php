<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\Port\TimetableRepositoryInterface;
use App\Domain\Flight\Direction;
use App\Domain\Flight\OperationStatus;
use App\Domain\Flight\Weekday;
use App\Tests\Support\FictionalOperation;
use App\Tests\Support\FictionalTimetable;
use App\Tests\Support\SeedsOperationBoard;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * User Story 1 of specs/001-flight-operation-status/spec.md. TEST ONLY data.
 */
final class BoardOperationTest extends WebTestCase
{
    use SeedsOperationBoard;

    private const OFFICIAL_SENTENCE = '最新の運航状況は、ご利用の航空会社の公式サイトでご確認ください。';
    private const OMITTED = '提供元の説明は表示していません。ご利用の航空会社の公式サイトでご確認ください。';

    public function testShowsACancelledFlightWithTheGenerationTime(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(status: OperationStatus::Cancelled, freeText: null, scheduledTime: null, estimatedTime: null)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame([['ZZ1001', '徳之島(TKN) → ZZZ', '09:00', '欠航']], $this->rows($crawler, 'table.flights'));
        self::assertSame(
            ['運航情報の生成時刻', '運航情報の有効期限', '運航情報の取得日時', '運航情報の取得元'],
            $crawler->filter('.operation-meta dt')->each(static fn (Crawler $c): string => $c->text()),
        );
        self::assertSame(
            ['2026年11月16日 08:29（日本時間）', '2026年11月16日 08:36（日本時間）', '2026年11月16日 08:29（日本時間）', '公共交通オープンデータセンター'],
            $crawler->filter('.operation-meta dd')->each(static fn (Crawler $c): string => $c->text()),
        );
        // The timetable's own lines are separate.
        self::assertCount(2, $crawler->filter('.board-meta:not(.operation-meta) dd'));
        self::assertSelectorTextSame('.board-explanation', '「運航状況未確認」は、予定どおりという意味ではありません。'.self::OFFICIAL_SENTENCE);
        // dc:date above the list, the rest below it.
        self::assertSelectorTextSame('.operation-as-of[data-operation-value]', '運航情報：11月16日 08:29 時点');
        self::assertSelectorExists('.board > .board-sources:last-child');
        // Hidden on expiry, not reworded.
        self::assertSelectorNotExists('.operation-as-of[data-operation-fallback]');
        self::assertSelectorExists('.board[data-operation-expires-in="360"]');
        self::assertSelectorExists('table.flights .status[data-operation-value]');
        self::assertSelectorNotExists('.operation-unlinked');
        self::assertSelectorNotExists('.operation-text');
        self::assertSelectorNotExists('.operation-note-marker');
        $this->assertNamesNoAirline();
    }

    public function testEstimatedDepartureIsNotShownAsOnTime(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(status: OperationStatus::EstimatedDeparture, freeText: null, estimatedTime: '09:00')]);

        $crawler = $this->client->request('GET', '/');

        // The same time as the row's own column is not repeated.
        self::assertSame('出発前 見込み 09:00', $crawler->filter('table.flights tbody td')->last()->text());
        // The explanation's denial is the one place the words may appear.
        $board = str_replace('「運航状況未確認」は、予定どおりという意味ではありません。', '', $crawler->filter('.board')->text());
        self::assertStringNotContainsString('定刻', $board);
        self::assertStringNotContainsString('予定どおり', $board);
    }

    public function testShowsNoEstimateWhenTheSourceGivesNone(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        // Another time than the timetable: neither is rewritten.
        $this->storeOperations([FictionalOperation::flight(freeText: null, scheduledTime: '10:15', estimatedTime: null)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame([['ZZ1001', '徳之島(TKN) → ZZZ', '09:00', '天候調査中 運航情報の予定 10:15']], $this->rows($crawler, 'table.flights'));
        self::assertStringNotContainsString('見込み', $crawler->filter('.board')->text());
        self::assertStringNotContainsString('遅れ', $crawler->filter('table.flights')->text());
    }

    public function testArrivalsDoNotRepeatTheTimetablesTimeEither(): void
    {
        $this->publishTimetable([FictionalTimetable::arrival('ZZ1001', Weekday::Monday, '09:40')], Direction::Arrival);
        $this->storeOperations(
            [FictionalOperation::flight(Direction::Arrival, status: OperationStatus::EstimatedArrival, freeText: null, scheduledTime: '09:40', estimatedTime: '09:50')],
            Direction::Arrival,
        );

        $crawler = $this->client->request('GET', '/?direction=arrival');

        // The arrival column's own time, with a different estimate kept.
        self::assertSame(['ZZ1001', 'ZZZ → 徳之島(TKN)', '09:40', '到着前 見込み 09:50'], $this->rows($crawler, 'table.flights')[0]);
        self::assertSelectorExists('.board > .board-sources:last-child');
    }

    public function testFreeTextIsShownBelowTheRowAndEscaped(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(freeText: 'テスト用の<script>alert(1)</script>', summary: 'テスト用の概要')]);

        $crawler = $this->client->request('GET', '/');

        // The raw HTML: the crawler's parser garbles a multibyte character
        // here, although the response is correct UTF-8.
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<p class="operation-free-text">テスト用の概要</p>', $html);
        self::assertStringContainsString('<p class="operation-free-text">テスト用の&lt;script&gt;alert(1)&lt;/script&gt;</p>', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertCount(2, $crawler->filter('table.flights tr.operation-text[data-operation-value] p.operation-free-text'));
        self::assertSelectorTextSame('table.flights .operation-note-title', '運航情報の注記');
        // Hidden with the note once the status expires.
        self::assertSelectorTextSame('table.flights .operation-note-marker[data-operation-value]', '⚠ 下に注記あり');
    }

    public function testFreeTextNamingAnAirlineIsHiddenAsAWhole(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(freeText: 'テスト用の見せない文', summary: 'テスト用の日本エアコミューターを含む概要')]);

        $crawler = $this->client->request('GET', '/');

        self::assertSelectorTextSame('table.flights .operation-text', '運航情報の注記 '.self::OMITTED);
        self::assertSelectorExists('table.flights .operation-note-marker');
        self::assertStringNotContainsString('テスト用の見せない文', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('天候調査中', $crawler->filter('table.flights')->text());
        $this->assertNamesNoAirline();
    }

    public function testAFlightWithoutAStatusIsUnconfirmed(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(status: null, freeText: null, scheduledTime: null, estimatedTime: null)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame([['ZZ1001', '徳之島(TKN) → ZZZ', '09:00', '運航状況未確認']], $this->rows($crawler, 'table.flights'));
    }

    public function testLaterDaysShowOnlyTheTimetable(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Tuesday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(status: OperationStatus::Cancelled)]);

        $crawler = $this->client->request('GET', '/flights?date=2026-11-17');

        self::assertSame([['ZZ1001', '徳之島(TKN) → ZZZ', '09:00', '運航状況未確認']], $this->rows($crawler, 'table.flights'));
        self::assertSelectorNotExists('.operation-meta');
        self::assertSelectorNotExists('[data-operation-expires-in]');
        self::assertSelectorTextContains('.board-explanation', '当日の遅れや欠航は反映していません。');
        self::assertStringNotContainsString('欠航', $crawler->filter('table.flights')->text());
    }

    public function testTodayByDateShowsTheStatus(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight()]);

        $this->client->request('GET', '/flights?date=2026-11-16');

        self::assertSelectorTextContains('table.flights', '天候調査中');
    }

    public function testArrivalBoardSaysTheStatusIsAtTheOrigin(): void
    {
        $this->publishTimetable([FictionalTimetable::arrival('ZZ1002', Weekday::Monday, '11:10')], Direction::Arrival);
        $this->storeOperations([FictionalOperation::flight(Direction::Arrival, 'ZZ1002', OperationStatus::NowBoarding)], Direction::Arrival);

        $this->client->request('GET', '/?direction=arrival');

        self::assertSelectorTextContains('table.flights', '出発地で搭乗中');
    }

    public function testNotedFlightKeepsItsTimeCellAndShowsTheStatus(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1003', Weekday::Monday, '15:00', 'テスト用の備考')]);
        $this->storeOperations([FictionalOperation::flight(flightNumber: 'ZZ1003')]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(
            ['ZZ1003', '徳之島(TKN) → ZZZ', '備考参照', '天候調査中 運航情報の予定 09:00 見込み 09:10 ⚠ 下に注記あり'],
            $this->rows($crawler, '.noted-flights table')[0],
        );
        self::assertSelectorTextSame('.noted-flights .operation-text', '運航情報の注記 テスト用の自由記述');
    }

    public function testOperationOnlyFlightsAreListedApart(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
        $this->storeOperations([FictionalOperation::flight(flightNumber: 'ZZ9001', moreFlightNumbers: ['ZZ9002'], status: OperationStatus::ExtraFlight, freeText: null, otherAirport: null)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame([['ZZ1001', '徳之島(TKN) → ZZZ', '09:00', '運航状況未確認']], $this->rows($crawler, '.board > .table-wrap table.flights'));
        self::assertSelectorTextSame('.operation-unlinked[data-operation-value] h3', '時刻表の便と結び付けていない運航情報');
        self::assertSame(
            [['ZZ9001 ZZ9002', '徳之島(TKN) →', '臨時便 運航情報の予定 09:00 見込み 09:10']],
            $this->rows($crawler, '.operation-unlinked table'),
        );
    }

    public function testListsOperationsAloneWhenTheTimetableIsNotFetched(): void
    {
        $this->storeOperations([FictionalOperation::flight(freeText: null)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSelectorTextSame('.operation-unlinked[data-operation-value] h3', '本日の運航情報');
        self::assertSelectorTextContains('.operation-unlinked', '時刻表は表示できません。以下は、時刻表と照合していない運航情報です。');
        self::assertCount(1, $this->rows($crawler, '.operation-unlinked table'));
        self::assertStringNotContainsString('便の情報を表示できません', $crawler->filter('.board')->text());
        self::assertSame(['未取得', 'なし'], $crawler->filter('.board-meta:not(.operation-meta) dd')->each(static fn (Crawler $c): string => $c->text()));
        self::assertCount(4, $crawler->filter('.operation-meta dd'));
        self::assertSelectorExists('.board[data-operation-expires-in]');
        $this->assertNamesNoAirline();
    }

    public function testListsOperationsAloneOutsideThePublishedPeriod(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')], Direction::Arrival);
        $this->storeOperations([FictionalOperation::flight()]);

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('.operation-unlinked h3', '本日の運航情報');
        self::assertSelectorNotExists('.board-empty');
    }

    /**
     * @return iterable<string, array{string, string}> timetable fetch time, time of the request
     */
    public static function stoppedTimetables(): iterable
    {
        yield 'suspended' => ['2026-11-01T00:00:00+00:00', '2026-11-15T23:30:00+00:00'];
        yield 'fetch time in the future' => ['2026-11-16T20:00:00+00:00', '2026-11-15T23:30:00+00:00'];
    }

    #[DataProvider('stoppedTimetables')]
    public function testListsOperationsAloneWhileTheTimetableIsStopped(string $timetableFetchedAt, string $now): void
    {
        /** @var TimetableRepositoryInterface $timetables */
        $timetables = static::getContainer()->get('test.timetable_repository');
        Clock::set(new MockClock($timetableFetchedAt));
        $timetables->save(
            FictionalTimetable::fetch(Direction::Departure, $timetableFetchedAt, [FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]),
            static function (): void {
            },
        );
        Clock::set(new MockClock($now));
        $this->storeOperations([FictionalOperation::flight(freeText: null)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSelectorTextSame('.operation-unlinked h3', '本日の運航情報');
        self::assertSelectorNotExists('.board .message:not([hidden])');
        self::assertStringNotContainsString('表示を停止しています', $crawler->filter('.board')->text());
    }
}
