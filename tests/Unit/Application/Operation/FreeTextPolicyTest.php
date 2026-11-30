<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Operation;

use App\Application\Operation\FreeTextPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TEST ONLY free text.
 */
final class FreeTextPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function namingAnAirline(): iterable
    {
        yield 'japanese name' => [null, 'テスト用の日本航空を含む文'];
        yield 'regional carrier' => ['テスト用の日本エアコミューターを含む文', null];
        yield 'half width kana' => [null, 'テスト用の日本ｴｱｺﾐｭｰﾀｰを含む文'];
        yield 'upper case' => [null, 'テスト用のJALを含む文'];
        yield 'lower case' => [null, 'test jac text'];
        yield 'full width' => [null, 'テスト用のＪＡＬを含む文'];
        yield 'full width lower case' => [null, 'テスト用のｊａｃを含む文'];
        yield 'followed by digits' => [null, 'JAL123'];
        yield 'only in the summary' => ['JAL', 'テスト用の文'];
        yield 'only in the text' => ['テスト用の概要', 'JAC'];
    }

    #[DataProvider('namingAnAirline')]
    public function testHidesAllFreeTextNamingAnAirline(?string $summary, ?string $text): void
    {
        self::assertFalse(new FreeTextPolicy()->allows($summary, $text));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function notNamingAnAirline(): iterable
    {
        yield 'no free text' => [null, null];
        yield 'plain text' => ['テスト用の概要', 'テスト用の文'];
        yield 'flight number' => [null, 'JL3791便のテスト用の文'];
        yield 'letters before' => [null, 'AJAL'];
        yield 'letters after' => [null, 'JACKET'];
        yield 'full width letters after' => [null, 'ＪＡＣＫ'];
        // The words are not joined across the two items.
        yield 'split across the items' => ['JA', 'L'];
    }

    #[DataProvider('notNamingAnAirline')]
    public function testAllowsOtherFreeText(?string $summary, ?string $text): void
    {
        self::assertTrue(new FreeTextPolicy()->allows($summary, $text));
    }
}
