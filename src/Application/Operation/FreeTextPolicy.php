<?php

declare(strict_types=1);

namespace App\Application\Operation;

/**
 * Whether the free text of a flight may be shown. Pages do not name an
 * airline, and the text is never cut or reworded, so one name anywhere
 * hides all of it (FR-009, specs/001-flight-operation-status/research.md R6).
 */
final readonly class FreeTextPolicy
{
    private const JAPANESE_NAMES = ['日本航空', '日本エアコミューター'];
    // Not inside a longer word. JL flight numbers do not match.
    private const LATIN_NAMES = '/(?<![a-z])(?:jal|jac)(?![a-z])/i';

    public function allows(?string $summaryJa, ?string $textJa): bool
    {
        foreach ([$summaryJa, $textJa] as $text) {
            if (null !== $text && $this->namesAnAirline($text)) {
                return false;
            }
        }

        return true;
    }

    private function namesAnAirline(string $text): bool
    {
        // Full-width letters and digits to half-width, half-width kana to
        // full-width (with its voiced marks).
        $normalized = mb_convert_kana($text, 'aKV', 'UTF-8');

        foreach (self::JAPANESE_NAMES as $name) {
            if (str_contains($normalized, $name)) {
                return true;
            }
        }

        return 1 === preg_match(self::LATIN_NAMES, $normalized);
    }
}
