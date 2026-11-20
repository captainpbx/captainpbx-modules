<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use DateTimeImmutable;

/**
 * Builds playlists from the Asterisk core sound files (digits/…) so recorded messages can still say
 * the date, time or a number for each person. Same files Asterisk's own Say applications use.
 */
final class SystemSounds
{
    /** "Tuesday, December second" → digits/day-2, digits/mon-11, digits/h-2 */
    public static function date(DateTimeImmutable $local): array
    {
        return [
            'digits/day-' . (int) $local->format('w'),
            'digits/mon-' . ((int) $local->format('n') - 1),
            ...self::ordinal((int) $local->format('j')),
        ];
    }

    /** "ten thirty a m", "nine oh five p m", "four o'clock p m" */
    public static function time(DateTimeImmutable $local): array
    {
        $hour = (int) $local->format('g');
        $min = (int) $local->format('i');
        $out = ['digits/' . $hour];
        if ($min === 0) {
            $out[] = 'digits/oclock';
        } elseif ($min < 10) {
            $out[] = 'digits/oh';
            $out[] = 'digits/' . $min;
        } else {
            $out = [...$out, ...self::number($min)];
        }
        $out[] = $local->format('A') === 'AM' ? 'digits/a-m' : 'digits/p-m';

        return $out;
    }

    public static function weekday(DateTimeImmutable $local): array
    {
        return ['digits/day-' . (int) $local->format('w')];
    }

    /** Each digit on its own, e.g. an account ending "4 8 2 1". Non-digits are skipped. */
    public static function digits(string $value): array
    {
        $out = [];
        foreach (str_split(preg_replace('/\D/', '', $value) ?? '') as $d) {
            if ($d !== '') {
                $out[] = 'digits/' . $d;
            }
        }

        return $out;
    }

    /** Whole numbers up to 999,999 ("one hundred twenty"); anything else is read digit by digit. */
    public static function number(int|string $value): array
    {
        $n = is_int($value) ? $value : (int) (preg_replace('/[^\d]/', '', explode('.', (string) $value)[0]) ?: '0');
        if ($n < 0 || $n > 999999) {
            return self::digits((string) $n);
        }
        if ($n === 0) {
            return ['digits/0'];
        }
        $out = [];
        if ($n >= 1000) {
            $out = [...$out, ...self::belowThousand(intdiv($n, 1000)), 'digits/thousand'];
            $n %= 1000;
        }

        return [...$out, ...self::belowThousand($n)];
    }

    /** @return list<string> */
    private static function belowThousand(int $n): array
    {
        $out = [];
        if ($n >= 100) {
            $out[] = 'digits/' . intdiv($n, 100);
            $out[] = 'digits/hundred';
            $n %= 100;
        }
        if ($n === 0) {
            return $out;
        }
        if ($n <= 20) {
            $out[] = 'digits/' . $n;

            return $out;
        }
        $out[] = 'digits/' . (intdiv($n, 10) * 10);
        if ($n % 10 > 0) {
            $out[] = 'digits/' . ($n % 10);
        }

        return $out;
    }

    /** @return list<string> "second", "twenty first", "thirtieth" */
    private static function ordinal(int $day): array
    {
        if ($day <= 20 || $day % 10 === 0) {
            return ['digits/h-' . $day];
        }

        return ['digits/' . (intdiv($day, 10) * 10), 'digits/h-' . ($day % 10)];
    }
}
