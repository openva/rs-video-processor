<?php

namespace RichmondSunlight\VideoProcessor\Resolution;

/**
 * Other names a legislator goes or went by (people.alternate_names), so chyrons and speaker
 * lists that use them are matched: a name before marriage (Ellen H. Campbell, now McLaughlin;
 * Emily M. Brewer, now Jordan), or any other name they're known by.
 *
 * people.alternate_names is JSON, a list of names written like people's own columns, each
 * with the dates it was in use if it wasn't always (inclusive, as terms' dates are):
 *
 *   [{"name": "Campbell, Ellen", "name_formal": "Ellen H. Campbell", "date_ended": "2023-04-12"}]
 *
 * name_formal, date_started and date_ended may each be left out: a name without dates is
 * theirs on any date. The dates matter where a name was shared: while Ellen was a Campbell,
 * "Delegate Campbell" could be her or Jeff Campbell; after, only him. An entry that can't be
 * read is skipped, and all of it if it isn't JSON, so a typo never stops matching; nor does a
 * database without the column.
 */
final class AlternateNames
{
    private const DATE = '/^\d{4}-\d{2}-\d{2}$/';

    /**
     * @param array<string, mixed> $person a people row; alternate_names may be absent
     * @return list<array{name:string, name_formal:?string, date_started:?string, date_ended:?string}>
     */
    public static function of(array $person): array
    {
        $decoded = json_decode((string) ($person['alternate_names'] ?? ''), true);
        if (!is_array($decoded) || $decoded !== array_values($decoded)) {
            return [];
        }
        $names = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $started = $entry['date_started'] ?? null;
            $ended = $entry['date_ended'] ?? null;
            if (
                $name === ''
                || $started !== null && !preg_match(self::DATE, (string) $started)
                || $ended !== null && !preg_match(self::DATE, (string) $ended)
            ) {
                continue;
            }
            $formal = trim((string) ($entry['name_formal'] ?? ''));
            $names[] = [
                'name' => $name,
                'name_formal' => $formal === '' ? null : $formal,
                'date_started' => $started === null ? null : (string) $started,
                'date_ended' => $ended === null ? null : (string) $ended,
            ];
        }
        return $names;
    }

    /**
     * The alternate names in use on a date.
     *
     * @param array<string, mixed> $person
     * @return list<array{name:string, name_formal:?string, date_started:?string, date_ended:?string}>
     */
    public static function usedOn(array $person, string $date): array
    {
        return array_values(array_filter(
            self::of($person),
            fn(array $alternate) => ($alternate['date_started'] === null || $alternate['date_started'] <= $date)
                && ($alternate['date_ended'] === null || $alternate['date_ended'] >= $date)
        ));
    }

    /**
     * people.name and every alternate name, each "Last, First".
     *
     * @param array<string, mixed> $person
     * @return list<string>
     */
    public static function allNames(array $person): array
    {
        return array_values(array_unique(array_merge(
            [(string) ($person['name'] ?? '')],
            array_column(self::of($person), 'name')
        )));
    }
}
