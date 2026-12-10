<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\DTO\OperationAttempt;
use App\Application\DTO\OperationAttemptResult;
use App\Application\Port\OperationStoreInterface;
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

/**
 * User Story 2 of specs/001-flight-operation-status/spec.md and its table
 * 「方向ごとの状態と表示」. TEST ONLY data.
 */
final class BoardOperationStaleTest extends WebTestCase
{
    use SeedsOperationBoard;

    private const OFFICIAL_SENTENCE = '最新の運航状況は、ご利用の航空会社の公式サイトでご確認ください。';

    public function testExpiredStatusIsReplacedByTheNotice(): void
    {
        $this->publishDeparture();
        $this->storeOperations([FictionalOperation::flight(status: OperationStatus::Cancelled)]);
        Clock::set(new MockClock('2026-11-15T23:36:01+00:00'));

        $this->client->request('GET', '/');

        $this->assertStopped('最終取得から時間が経過しています');
    }

    public function testNothingStoredSaysItCannotBeFetched(): void
    {
        $this->publishDeparture();

        $this->client->request('GET', '/');

        $this->assertStopped('運航情報を取得できません');
    }

    public function testAFailedFetchKeepsShowingTheStatusUntilItExpires(): void
    {
        $this->publishDeparture();
        $this->storeOperations([FictionalOperation::flight()]);
        /** @var OperationStoreInterface $store */
        $store = static::getContainer()->get('test.operation_store');
        $store->saveAttempt(new OperationAttempt(Direction::Departure, new \DateTimeImmutable('2026-11-15T23:29:50+00:00'), OperationAttemptResult::Failed));

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('table.flights', '天候調査中');
        self::assertSelectorTextContains('.operation-meta', '08:29');
        self::assertSelectorNotExists('.operation-notice');
    }

    public function testAnEmptyResponseKeepsTheStatusUntilItExpires(): void
    {
        $this->publishDeparture();
        $this->storeOperations([FictionalOperation::flight()]);
        // The store never receives an empty snapshot: the fetch use case
        // only records the attempt (RefreshFlightOperationsTest).
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('table.flights', '天候調査中');

        Clock::set(new MockClock('2026-11-15T23:36:01+00:00'));
        $this->client->request('GET', '/');

        $this->assertStopped('最終取得から時間が経過しています');
    }

    public function testYesterdaysStatusIsNotShownAfterMidnight(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Tuesday, '09:00')]);
        // Fetched at 23:59 JST, still valid at 00:01.
        $this->storeOperations(
            [FictionalOperation::flight(generatedAt: '2026-11-16T23:58:00+09:00', validUntil: '2026-11-17T00:05:00+09:00')],
            fetchedAt: '2026-11-16T14:59:00+00:00',
        );
        Clock::set(new MockClock('2026-11-16T15:01:00+00:00'));

        $this->client->request('GET', '/');

        $this->assertStopped('運航情報を取得できません');
    }

    public function testOneDirectionDoesNotAffectTheOther(): void
    {
        $this->publishTimetable([FictionalTimetable::arrival('ZZ1002', Weekday::Monday, '11:10')], Direction::Arrival);
        $this->storeOperations([FictionalOperation::flight()]);

        $this->client->request('GET', '/?direction=arrival');

        self::assertSelectorTextContains('.operation-notice', '運航情報を取得できません');
        self::assertSelectorExists('table.flights');
    }

    public function testShowsOnlyTheTimetableMessageWhenNeitherIsUsable(): void
    {
        $this->client->request('GET', '/');

        self::assertSelectorTextContains('.board .message--error', '現在、本サイトでは便の情報を表示できません。'.self::OFFICIAL_SENTENCE);
        self::assertSelectorNotExists('.operation-notice');
        self::assertSelectorNotExists('.operation-unlinked');
        self::assertSelectorNotExists('[data-operation-expires-in]');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function todaysPages(): iterable
    {
        yield 'today' => ['/'];
        yield 'today by date' => ['/flights?date=2026-11-16'];
        yield 'flights without a date' => ['/flights'];
    }

    #[DataProvider('todaysPages')]
    public function testTodaysPagesAreNeverStored(string $url): void
    {
        $this->publishDeparture();

        $this->client->request('GET', $url);

        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testOtherDaysKeepTheirCacheHeaders(): void
    {
        $this->client->request('GET', '/flights?date=2026-11-17');

        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testTheInfoPagesDescribeTheOperationStatus(): void
    {
        $this->client->request('GET', '/about');

        self::assertSelectorTextContains('main', '運航状況は約2分ごとに取得します。有効期限を過ぎた情報は表示しません。');
        self::assertSelectorTextContains('main', '運航状況を表示できないときは「更新停止／要公式確認」と表示します。');
        self::assertSelectorTextContains('main', '時刻表しかない便は「運航状況未確認」と表示し');
        self::assertSelectorTextNotContains('main', '運航状況（遅延・欠航など）は表示していません。');
        $this->assertNamesNoAirline();

        $this->client->request('GET', '/sources');

        self::assertSelectorTextContains('main', '運航状況は、公共交通オープンデータセンターの出発・到着情報を表示します。');
        self::assertSelectorTextNotContains('main', '表示していません。時刻表しかない便');
        self::assertSelectorTextNotContains('main', '準備中');
        $this->assertNamesNoAirline();
    }

    public function testAnOpenPageKnowsWhenItsStatusExpires(): void
    {
        $this->publishDeparture();
        $this->storeOperations([FictionalOperation::flight()]);

        $crawler = $this->client->request('GET', '/');

        // 08:30:00 now; generated at 08:29:00 with a 7 minute limit, valid until 08:36:00.
        self::assertSame('360', $crawler->filter('section.board')->attr('data-operation-expires-in'));
        self::assertSelectorExists('script[src="/scripts/operation-expiry.js"][defer]');
        // Hidden until the script shows it.
        self::assertSelectorExists('[data-operation-stale][hidden]');
        self::assertSelectorTextContains('[data-operation-stale]', '情報が古くなりました。再読み込みしてください');
        // The same body as a page built after the expiry.
        self::assertSelectorTextContains('[data-operation-stale]', '運航状況（遅延・欠航など）を表示できません。');
        self::assertSelectorTextContains('[data-operation-stale]', '更新停止／要公式確認');
        self::assertSelectorTextContains('[data-operation-stale]', self::OFFICIAL_SENTENCE);
        self::assertSame('再読み込み', $crawler->filter('[data-operation-stale] a')->text());
        self::assertSame('/', $crawler->filter('[data-operation-stale] a')->attr('href'));
        // What a flight row and the explanation fall back to.
        self::assertSelectorExists('table.flights [data-operation-value][data-operation-fallback="運航状況未確認"]');
        self::assertSame(
            '本サイトは時刻表を表示しています。当日の遅れや欠航は反映していません。'.self::OFFICIAL_SENTENCE,
            $crawler->filter('.board-explanation')->attr('data-operation-fallback'),
        );
    }

    public function testAPageWithoutUsableStatusLoadsNoScript(): void
    {
        $this->publishDeparture();

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('script[src="/scripts/operation-expiry.js"]');
        self::assertSelectorNotExists('[data-operation-stale]');
    }

    public function testAPageWithoutATimetableAlsoExpires(): void
    {
        $this->storeOperations([FictionalOperation::flight()]);

        $this->client->request('GET', '/');

        self::assertSelectorExists('section.board[data-operation-expires-in]');
        self::assertSelectorExists('script[src="/scripts/operation-expiry.js"]');
        self::assertSelectorExists('[data-operation-stale][hidden]');
        // The heading and the description go with the list.
        self::assertSelectorExists('.operation-unlinked[data-operation-value] h3');
    }

    private function publishDeparture(): void
    {
        $this->publishTimetable([FictionalTimetable::departure('ZZ1001', Weekday::Monday, '09:00')]);
    }

    /**
     * No status, no time of the operation data, and the notice instead.
     */
    private function assertStopped(string $title): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.operation-notice .message-title', $title);
        self::assertSelectorTextContains('.operation-notice', '運航状況（遅延・欠航など）を表示できません。');
        self::assertSelectorTextContains('.operation-notice', '更新停止／要公式確認');
        // No generation time is on the page, so the explanation must not point to one.
        self::assertSelectorTextContains('.board-explanation', '当日の遅れや欠航は反映していません。');
        self::assertSelectorTextContains('.operation-notice', self::OFFICIAL_SENTENCE);
        self::assertSelectorTextContains('table.flights', 'ZZ1001');
        self::assertSelectorTextContains('table.flights', '運航状況未確認');
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['天候調査中', '欠航</span>', '運航情報の予定', '見込み', 'テスト用の自由記述', 'data-operation-'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html);
        }
        $this->assertNamesNoAirline();
    }
}
