<?php

namespace RichmondSunlight\VideoProcessor\Analysis\Voice;

use RichmondSunlight\VideoProcessor\Resolution\SurnameResemblance;

/**
 * Who a video's chyrons (or the House floor's speaker list) say is speaking,
 * from when to when: what voiceprints are learned from. Ported from
 * experiments/voiceprint/vp/truth.py, without YouTube's caption changes.
 *
 * A turn runs from a person's first sighting to the next row naming someone
 * else (or the end of the video). Repeated sightings of one chyron are one
 * turn. A link is used only if the text resembles the person's surname
 * (SurnameResemblance), so staff names on the House microphone label, linked
 * to legislators in the past, don't teach a legislator someone else's voice.
 * An unlinked official's chyron is the official's turn. On the House floor an
 * unlinked list entry still names a real person, so it ends the turn before.
 */
final class EnrollmentTurns
{
    /**
     * @param list<array{time:int, linked_id:?int, raw_text:string, name:?string, alternate_names?:?string}> $rows
     *     video_index rows of type 'legislator', not ignored; name and alternate_names are people's
     * @return list<array{person:int, start:int, end:int}>
     */
    public static function from(array $rows, bool $houseFloor, int $duration): array
    {
        usort($rows, static fn(array $a, array $b): int => $a['time'] <=> $b['time']);

        /** @var list<array{time:int, person:?int}> $bounds */
        $bounds = [];
        foreach ($rows as $row) {
            if ($row['time'] >= $duration) {
                continue;
            }
            $person = self::person($row);
            if ($person === null && !$houseFloor) {
                continue;
            }
            $last = $bounds[count($bounds) - 1] ?? null;
            if ($person !== null && $last !== null && $last['person'] === $person) {
                continue;
            }
            $bounds[] = ['time' => (int) $row['time'], 'person' => $person];
        }

        $turns = [];
        foreach ($bounds as $i => $bound) {
            if ($bound['person'] === null) {
                continue;
            }
            $end = isset($bounds[$i + 1]) ? $bounds[$i + 1]['time'] : $duration;
            $turns[] = ['person' => $bound['person'], 'start' => $bound['time'], 'end' => $end];
        }

        return $turns;
    }

    private static function person(array $row): ?int
    {
        if ($row['linked_id'] !== null) {
            return ($row['name'] ?? null) !== null && SurnameResemblance::namesPerson((string) $row['raw_text'], $row)
                ? (int) $row['linked_id']
                : null;
        }

        return Officials::idFor((string) $row['raw_text']);
    }
}
