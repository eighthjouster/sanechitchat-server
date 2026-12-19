<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

/**
 * What names and message bodies may hold (audit L15, L16).
 *
 * Names were held to "no \p{C}", which refused the zero-width joiner that
 * family and profession emoji need, and whose unassigned part (Cn) moves
 * with the host's PCRE Unicode version. The refused set is now a fixed list,
 * the same on every host and in the app's FakeForumServer.
 */
final class Text
{
    /**
     * Refused anywhere in a name: C0 and C1 controls, line and paragraph
     * separators, private use, noncharacters, and every format character
     * (Unicode 15.1's Cf) except U+200C and U+200D, which emoji sequences
     * and several scripts need. That includes the bidi controls.
     */
    private const NAME_REFUSED = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{0600}-\x{0605}\x{061C}\x{06DD}\x{070F}'
        . '\x{0890}\x{0891}\x{08E2}\x{180E}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}'
        . '\x{E000}-\x{F8FF}\x{FDD0}-\x{FDEF}\x{FEFF}\x{FFF9}-\x{FFFB}\x{FFFE}\x{FFFF}\x{110BD}\x{110CD}\x{13430}-\x{1343F}'
        . '\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0001}\x{E0020}-\x{E007F}\x{F0000}-\x{10FFFF}]/u';

    /**
     * Nothing anyone could see: spaces, joiners, variation selectors,
     * combining marks, and the letters and symbols that draw nothing (Hangul
     * fillers, the Braille blank, Khmer inherent vowels, the combining
     * grapheme joiner, Mongolian variation selectors).
     */
    private const INVISIBLE = '/[\p{Z}\x{200C}\x{200D}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}\p{M}'
        . '\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{17B4}\x{17B5}\x{034F}\x{180B}-\x{180F}]/u';

    /** Bidi embeddings and overrides. Isolates (U+2066 to U+2069) stay allowed in bodies. */
    private const BIDI_OVERRIDES = '/[\x{202A}-\x{202E}]/u';

    /** 1 to [max] characters, nothing from NAME_REFUSED, and something visible. */
    public static function isPrintableName(string $name, int $max): bool
    {
        return $name !== '' && mb_strlen($name) <= $max && !preg_match(self::NAME_REFUSED, $name)
            && preg_replace(self::INVISIBLE, '', $name) !== '';
    }

    /**
     * A body without embeddings and overrides, which could reverse or re-embed
     * the text around it. Stripped, not refused: they turn up in ordinary
     * pasted text, such as a phone number wrapped in LRE...PDF.
     */
    public static function stripBidiOverrides(string $body): string
    {
        return (string) preg_replace(self::BIDI_OVERRIDES, '', $body);
    }

    /** C0 and C1 controls other than tab, line feed and carriage return. */
    private const BODY_CONTROLS = '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u';

    /**
     * A body as it is stored: without bidi embeddings and overrides, and
     * without control characters other than tab and line breaks, which
     * draw nothing and can only mislead, an escape sequence on a terminal
     * or a NUL in a log (second sweep L2). Stripped, like the overrides.
     */
    public static function cleanBody(string $body): string
    {
        return (string) preg_replace(self::BODY_CONTROLS, '', self::stripBidiOverrides($body));
    }

    /**
     * A name someone else typed, cleaned rather than refused, for where a
     * name is repeated (the sender a reply quotes): without anything the
     * name rule refuses, so it cannot reverse the text after it or hold a
     * control (second sweep L3).
     */
    public static function cleanName(string $name): string
    {
        return trim((string) preg_replace(self::NAME_REFUSED, '', $name), " \t\n\r");
    }

    /**
     * Nothing anyone could see: empty, or nothing but spaces, controls,
     * format characters and what INVISIBLE lists (a lone combining mark, a
     * variation selector, a Hangul filler, the Braille blank), the same as
     * names count (second sweep L2).
     */
    public static function isBlank(string $body): bool
    {
        $left = (string) preg_replace(self::INVISIBLE, '', (string) preg_replace(self::BODY_CONTROLS, '', $body));
        return preg_match('/^[\p{Z}\s\p{Cf}\p{Cc}]*\z/u', $left) === 1;
    }

    /**
     * A name as it looks, for telling lookalikes apart: NFKC (fullwidth and
     * styled letters, no-break spaces), case folding, format characters
     * dropped, invisible letters dropped and spaces trimmed. Without the intl
     * extension ([intl] false, or no Normalizer) everything but NFKC.
     * Different scripts that look alike (a Cyrillic "а") still differ.
     */
    public static function foldName(string $name, ?bool $intl = null): string
    {
        if (($intl ?? true) && class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_KC);
            if ($name === false) {
                return '';
            }
        }
        $name = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
        $name = (string) preg_replace('/[\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}\x{17B4}\x{17B5}\x{034F}]/u', '', $name);
        return (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $name);
    }
}
