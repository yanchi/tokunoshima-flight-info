<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Application\DTO\DayOutcome;
use App\Domain\Flight\Direction;
use App\Domain\Flight\ServiceDate;
use App\Tests\Support\ResetsDatabaseSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class InfoPagesTest extends WebTestCase
{
    use ResetsDatabaseSchema;

    private const OFFICIAL_SENTENCE = '最新の運航状況は、ご利用の航空会社の公式サイトでご確認ください。';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // The board reads the database; start every test from empty tables.
        self::resetDatabaseSchema(static::getContainer());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pagesWithHeadings(): iterable
    {
        yield 'about' => ['/about', 'このサイトについて'];
        yield 'sources' => ['/sources', 'データの出典'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'about' => ['/about'];
        yield 'sources' => ['/sources'];
    }

    #[DataProvider('pagesWithHeadings')]
    public function testShowsPage(string $path, string $heading): void
    {
        $this->client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', $heading);
        self::assertPageTitleContains($heading);
    }

    #[DataProvider('pages')]
    public function testShowsOfficialNoticeWithoutLinkingToJal(string $path): void
    {
        $crawler = $this->client->request('GET', $path);

        self::assertSelectorTextContains('.official-notice', self::OFFICIAL_SENTENCE);
        self::assertStringNotContainsString('jal.co.jp', $crawler->html());
        self::assertStringNotContainsString('jal.com', $crawler->html());
    }

    #[DataProvider('pages')]
    public function testLinksBackToTodaysBoard(string $path): void
    {
        $this->client->request('GET', $path);

        self::assertSelectorTextSame('main .back-link a[href="/"]', '← 本日の発着便に戻る');
        self::assertSelectorTextSame('main .back-link a [aria-hidden="true"]', '←');
    }

    public function testTodaysBoardHasNoBackLink(): void
    {
        $this->client->request('GET', '/');

        self::assertSelectorNotExists('.back-link');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allPages(): iterable
    {
        yield 'board' => ['/'];
        yield 'about' => ['/about'];
        yield 'sources' => ['/sources'];
    }

    #[DataProvider('allPages')]
    public function testFooterLinksToEveryPageAndMarksTheCurrentOne(string $path): void
    {
        $this->client->request('GET', $path);

        self::assertSelectorExists('.footer-nav a[href="/"]');
        self::assertSelectorExists('.footer-nav a[href="/about"]');
        self::assertSelectorExists('.footer-nav a[href="/sources"]');
        self::assertSelectorCount(1, '.footer-nav a[aria-current="page"]');
        self::assertSelectorExists(\sprintf('.footer-nav a[href="%s"][aria-current="page"]', $path));
    }

    #[DataProvider('pages')]
    public function testOfficialNoticeLinksToTheContactForm(string $path): void
    {
        $this->client->request('GET', $path);

        self::assertSelectorTextContains('.official-notice', 'お問い合わせはお問い合わせフォームまで。');
        self::assertSelectorExists('.official-notice a[href="/contact"]');
    }

    public function testAboutStatesHowOftenTheTimetableIsFetched(): void
    {
        $this->client->request('GET', '/about');

        self::assertSelectorTextContains('[aria-labelledby="about-policy"]', '時刻表は1日1回取得します。');
    }

    public function testAboutLinksToTheContactForm(): void
    {
        $this->client->request('GET', '/about');

        self::assertSelectorExists('.contact-link a[href="/contact"]');
    }

    public function testHeaderLinksToSiblingFerrySite(): void
    {
        $this->client->request('GET', '/');

        self::assertSelectorTextSame('.site-header a[href="https://ship.isl-mentor.com/"]', 'フェリーの運航情報はこちら');
    }

    public function testSourcesNamesOdptAsTheTimetableSource(): void
    {
        $crawler = $this->client->request('GET', '/sources');

        self::assertSame(
            [['時刻表', '公共交通オープンデータセンター', '運営者が航空会社の公開している時刻表と照合できた期間だけ表示'], ['運航状況', 'なし', '準備中']],
            $crawler->filter('.info-table tbody tr')->each(
                static fn (Crawler $row): array => $row->filter('th, td')->each(static fn (Crawler $c): string => $c->text()),
            ),
        );
    }

    /**
     * Every page with the footer; error pages are checked in ErrorPagesTest.
     *
     * @return iterable<string, array{string}>
     */
    public static function footerPages(): iterable
    {
        yield from self::allPages();
        yield 'flights' => ['/flights'];
        yield 'contact' => ['/contact'];
    }

    #[DataProvider('footerPages')]
    public function testFooterShowsTheShortOdptCreditAndLinksToTheFullNotice(string $path): void
    {
        $crawler = $this->client->request('GET', $path);

        $credit = $crawler->filter('.site-footer .data-credit');
        self::assertSame('データ：公共交通オープンデータセンター（データの出典と免責事項）', $credit->text());
        self::assertCount(1, $credit->filter('a[href="/sources"]'));
    }

    public function testSourcesShowsTheFullOdptNoticeWithoutAProviderName(): void
    {
        $crawler = $this->client->request('GET', '/sources');

        $notice = $crawler->filter('[aria-labelledby="sources-notice"]');
        self::assertStringContainsString(
            '本サイトが利用する公共交通データは、公共交通オープンデータセンターにおいて提供されるものです。公共交通事業者により提供されたデータを元にしていますが、必ずしも正確・完全なものとは限りません。本サイトの表示内容について、公共交通事業者への直接の問合せは行わないでください。 本サイトに関するお問い合わせは、以下のお問い合わせフォームにお願いします。',
            $notice->text(),
        );
        self::assertSame('お問い合わせフォーム', $notice->filter('.data-credit-contact a[href="/contact"]')->text());
        // No data provider name in the credit (§2 「クレジット表記の決定」).
        self::assertStringNotContainsString('日本航空', $notice->text());
        self::assertStringNotContainsString('JAL', $notice->text());
    }

    #[DataProvider('infoPagesAboutStoredData')]
    public function testSaysThatDaysAreKeptOnlyWhileTheyAre(string $path): void
    {
        $sentence = '日付・出発到着ごとの予定便数と欠航便数';
        $this->client->request('GET', $path);
        self::assertStringNotContainsString($sentence, (string) $this->client->getResponse()->getContent());

        static::ensureKernelShutdown();
        $names = ['OUTLOOK_ENABLED', 'OUTLOOK_DAILY_RECORD_ENABLED'];
        try {
            foreach ($names as $name) {
                $_SERVER[$name] = $_ENV[$name] = '1';
            }
            $client = static::createClient();
            $client->request('GET', $path);

            $html = (string) $client->getResponse()->getContent();
            self::assertStringContainsString($sentence, $html);
            self::assertStringNotContainsString('特定の日・便の記録は保存しません', $html);
        } finally {
            foreach ($names as $name) {
                $_SERVER[$name] = $_ENV[$name] = '';
            }
        }
    }

    #[DataProvider('infoPagesAboutStoredData')]
    public function testKeepsSayingSoWhileRecordedDaysAreStored(string $path): void
    {
        $repository = static::getContainer()->get('test.outlook_repository');
        $repository->addDailyRecord(ServiceDate::fromString('2026-12-01'), [new DayOutcome(Direction::Departure, 3, 0)]);

        $this->client->request('GET', $path);

        self::assertStringContainsString('日付・出発到着ごとの予定便数と欠航便数', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function infoPagesAboutStoredData(): iterable
    {
        yield 'about' => ['/about'];
        yield 'sources' => ['/sources'];
    }
}
