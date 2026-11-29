<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\ResetsDatabaseSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pages must not name the airline: whether its terms allow that is unconfirmed (CLAUDE.md §6).
 * This covers pages without timetable data. BoardTodayTest covers a board with flights, and
 * ErrorPagesTest the error pages. Raw notes from the data source are not covered.
 */
final class NoAirlineNameTest extends WebTestCase
{
    use ResetsDatabaseSchema;

    private const SENTENCE = '最新の運航状況は、ご利用の航空会社の公式サイトでご確認ください。';

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function pages(): iterable
    {
        yield 'board' => ['/', 200];
        yield 'flights' => ['/flights', 200];
        yield 'about' => ['/about', 200];
        yield 'sources' => ['/sources', 200];
        // The form is not configured in tests, so the page answers 503 with the same notes.
        yield 'contact' => ['/contact', 503];
    }

    #[DataProvider('pages')]
    public function testPageShowsTheGuidanceWithoutTheAirlineName(string $path, int $status): void
    {
        $client = static::createClient();
        self::resetDatabaseSchema(static::getContainer());

        $client->request('GET', $path);

        self::assertResponseStatusCodeSame($status);
        self::assertNamesNoAirline((string) $client->getResponse()->getContent());
    }

    public function testHostErrorPageShowsTheGuidanceWithoutTheAirlineName(): void
    {
        $html = (string) file_get_contents(\dirname(__DIR__, 2).'/deploy/nginx/error-5xx.html');

        // The comments are for operators; only the visible page is checked.
        self::assertNamesNoAirline((string) preg_replace('/<!--.*?-->/s', '', $html));
    }

    private static function assertNamesNoAirline(string $html): void
    {
        self::assertStringContainsString(self::SENTENCE, $html);
        self::assertStringNotContainsString('日本航空', $html);
        self::assertStringNotContainsString('JAL', $html);
    }
}
