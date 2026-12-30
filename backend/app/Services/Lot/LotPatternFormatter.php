<?php

namespace App\Services\Lot;

use Carbon\CarbonInterface;

/**
 * Renders token-based LOT patterns, e.g. "test-[date]-[seq]-[hour]".
 *
 * Supported tokens:
 *   [seq]        sequence number, zero-padded to pad_size
 *   [year]       4-digit year            [year2]   2-digit year        [year1]  last digit of the year
 *   [isoyear]    ISO week-year           [isoyear2] last two digits   [isoyear1] last digit
 *   [month]      2-digit month           [day]     2-digit day of month
 *   [doy]        3-digit day of the year, 1-based (Jan 1 -> 001)
 *   [week]       2-digit ISO week        [weekday] 1-7, Monday = 1
 *   [hour]       2-digit hour (24h)
 *   [product]    product type code (empty string when no product type)
 *   [project]    uppercase ERP project number of the work order
 *   [date]       date as Ymd (e.g. 20260606)
 *   [date:FMT]   advanced: any PHP date format (e.g. [date:y-m-d]); aliases
 *                y1 = last digit of the year, o1 = last digit of the ISO year
 *
 * Anything outside [] is a literal. A valid pattern contains exactly one [seq].
 */
class LotPatternFormatter
{
    public const TOKENS = ['seq', 'year', 'year2', 'year1', 'month', 'day', 'doy', 'week', 'weekday', 'hour', 'product', 'date', 'project', 'isoyear', 'isoyear2', 'isoyear1'];

    public const PROJECT_EXAMPLE = 'PRJ-01';

    private const TOKEN_REGEX = '/\[([a-z][a-z0-9]*)(?::([^\]]+))?\]/';

    public static function usesToken(string $pattern, string $token): bool
    {
        preg_match_all(self::TOKEN_REGEX, $pattern, $matches);

        return in_array($token, $matches[1], true);
    }

    /**
     * Existing week codes such as [year1][week][weekday] must not repeat
     * December's W01 in January, or January's W52 in December. Keep explicit
     * calendar dates and patterns showing both years independent.
     */
    private static function legacyWeekYear(string $pattern): bool
    {
        return str_contains($pattern, '[week]')
            && preg_match('/\[year[12]?\]/', $pattern)
            && ! preg_match('/\[(?:isoyear[12]?|month|day|doy|date(?::[^\]]+)?)\]/', $pattern);
    }

    /** Include custom PHP date formats, excluding escaped literal letters. */
    private static function dateFields(string $pattern): string
    {
        preg_match_all(self::TOKEN_REGEX, $pattern, $matches, PREG_SET_ORDER);
        $fields = '';
        foreach ($matches as $match) {
            $fields .= match ($match[1]) {
                'year', 'year2', 'year1' => self::legacyWeekYear($pattern) ? 'o' : 'Y',
                'isoyear', 'isoyear2', 'isoyear1' => 'o',
                'month' => 'm',
                'day' => 'd',
                'doy' => 'z',
                'week' => 'W',
                'weekday' => 'N',
                'hour' => 'H',
                'date' => preg_replace('/\\\\./', '', $match[2] ?? 'Ymd'),
                default => '',
            };
        }

        return $fields;
    }

    public static function resetsOnIsoYear(string $pattern): bool
    {
        $fields = self::dateFields($pattern);

        return str_contains($fields, 'o') && ! preg_match('/[YyXxcrU]/', $fields);
    }

    public static function distinguishesPeriod(string $pattern, string $period): bool
    {
        $fields = self::dateFields($pattern);

        return match ($period) {
            'yearly' => (bool) preg_match('/[YyoXxcrU]/', $fields),
            'monthly' => (bool) preg_match('/[mnFMzcrU]/', $fields),
            'daily' => (bool) preg_match('/[djzNDlwcrU]/', $fields),
            'hourly' => (bool) preg_match('/[HGhgcrU]/', $fields),
            default => true,
        };
    }

    public static function sanitizeProjectCode(?string $project): ?string
    {
        $trimmed = trim((string) $project);

        return preg_match('/^[A-Za-z0-9._-]+$/', $trimmed) === 1 ? strtoupper($trimmed) : null;
    }

    /**
     * Render a pattern into a LOT number.
     */
    public function format(string $pattern, int $number, int $padSize, ?string $productCode, CarbonInterface $now, ?string $projectCode = null): string
    {
        $isoYear = $now->format('o');
        $year = self::legacyWeekYear($pattern) ? $isoYear : $now->format('Y');

        return preg_replace_callback(self::TOKEN_REGEX, function (array $m) use ($number, $padSize, $productCode, $now, $projectCode, $isoYear, $year) {
            return match ($m[1]) {
                'seq' => str_pad((string) $number, $padSize, '0', STR_PAD_LEFT),
                // A plain [date] has no format group at all, so read it defensively.
                'date' => match ($m[2] ?? 'Ymd') {
                    'y1' => (string) ($now->year % 10),
                    'o1' => (string) ((int) $now->format('o') % 10),
                    default => $now->format($m[2] ?? 'Ymd'),
                },
                'year' => $year,
                'year2' => substr($year, -2),
                'year1' => substr($year, -1),
                'isoyear' => $isoYear,
                'isoyear2' => substr($isoYear, -2),
                'isoyear1' => substr($isoYear, -1),
                'month' => $now->format('m'),
                'day' => $now->format('d'),
                'doy' => str_pad((string) ($now->dayOfYear), 3, '0', STR_PAD_LEFT),
                'week' => $now->format('W'),
                'weekday' => $now->format('N'),
                'hour' => $now->format('H'),
                'product' => $productCode ?? '',
                'project' => self::sanitizeProjectCode($projectCode) ?? '',
                default => $m[0], // unreachable for validated patterns
            };
        }, $pattern);
    }

    /**
     * The tokens as the pattern editor lists them: what each means and what it
     * gives right now, so nobody has to know a date-format letter to build
     * "day of year - year - counter".
     *
     * @return array<int, array{token: string, label: string, example: string}>
     */
    public function describe(CarbonInterface $now, int $padSize = 4, ?string $locale = null): array
    {
        $labels = [
            'seq' => __('Counter, zero-padded to the pad size', locale: $locale),
            'year' => __('Year, 4 digits', locale: $locale),
            'year2' => __('Year, 2 digits', locale: $locale),
            'year1' => __('Year, last digit', locale: $locale),
            'isoyear' => __('ISO week-year, 4 digits', locale: $locale),
            'isoyear2' => __('ISO week-year, 2 digits', locale: $locale),
            'isoyear1' => __('ISO week-year, last digit', locale: $locale),
            'month' => __('Month, 2 digits', locale: $locale),
            'day' => __('Day of month, 2 digits', locale: $locale),
            'doy' => __('Day of year, 3 digits', locale: $locale),
            'week' => __('ISO week, 2 digits', locale: $locale),
            'weekday' => __('Weekday, 1 = Monday … 7 = Sunday', locale: $locale),
            'hour' => __('Hour, 24h', locale: $locale),
            'product' => __('Product type code', locale: $locale),
            'date' => __('Date as YYYYMMDD', locale: $locale),
            'project' => __('Work order ERP project number', locale: $locale),
        ];

        return array_map(fn (string $token) => [
            'token' => $token,
            'label' => $labels[$token],
            'example' => $token === 'product' ? __('e.g. :code', ['code' => 'PT-01'], locale: $locale) : $this->format("[{$token}]", 1, $padSize, null, $now, self::PROJECT_EXAMPLE),
        ], self::TOKENS);
    }

    /**
     * Validate a pattern. Returns a list of error messages (empty = valid).
     *
     * @return string[]
     */
    public function validate(string $pattern, ?string $locale = null): array
    {
        $errors = [];

        preg_match_all(self::TOKEN_REGEX, $pattern, $matches);

        $unknown = array_diff(array_unique($matches[1]), self::TOKENS);
        if ($unknown) {
            $errors[] = __('Unknown tokens: :tokens. Allowed: :allowed.', ['tokens' => '['.implode('], [', $unknown).']', 'allowed' => '['.implode('], [', self::TOKENS).']'], locale: $locale);
        }

        $seqCount = count(array_keys($matches[1], 'seq', true));
        if ($seqCount !== 1) {
            $errors[] = __('Pattern must contain exactly one [seq] token.', locale: $locale);
        }

        // A format argument is only meaningful on [date]
        foreach ($matches[1] as $i => $token) {
            if ($token !== 'date' && ($matches[2][$i] ?? '') !== '') {
                $errors[] = __('Token [:token] does not accept a format argument.', ['token' => $token], locale: $locale);
            }
        }

        // Stray brackets left after removing valid token syntax
        $stripped = preg_replace(self::TOKEN_REGEX, '', $pattern);
        if (str_contains($stripped, '[') || str_contains($stripped, ']')) {
            $errors[] = __('Pattern contains unmatched or malformed brackets.', locale: $locale);
        }

        return $errors;
    }
}
