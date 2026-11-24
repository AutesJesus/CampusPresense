<?php
/**
 * Analytics V2 — experimental metrics that go a step beyond the totals on the main page.
 * Everything here is counts and trends only, in the same privacy spirit as includes/analytics.php:
 * no individual records leave these functions. A person is COALESCE(account, temporary profile), so
 * temporary users are included everywhere, the same way the main page now counts them.
 */

/**
 * Peak occupancy per day: the most people inside at the same time, rebuilt from the order of entry and
 * exit taps. Each day is counted on its own (an entry with no later exit that day just stays counted),
 * matching the one-visit-per-person-per-day model the dashboard and main analytics already use.
 * Returns ['series' => [['date','peak']...], 'peak' => int, 'peakDate' => ?string].
 */
function analytics_v2_peak(mysqli $conn, string $from, string $to): array
{
    $rows = analytics_rows($conn, "SELECT DATE(scanned_at) AS day, direction, UNIX_TIMESTAMP(scanned_at) AS ts
        FROM rfid_scans
        WHERE source = 'card' AND result = 'recognized' AND direction IN ('entry', 'exit')
          AND (user_id IS NOT NULL OR temporary_profile_id IS NOT NULL)
          AND scanned_at >= ? AND scanned_at < ?
        ORDER BY day, ts, direction = 'exit'", 'ss', [$from, $to]); // on a tie, count the entry before the exit
    $byDay = [];
    foreach ($rows as $row) $byDay[$row['day']][] = $row['direction'];
    $series = [];
    $peak = 0; $peakDate = null;
    foreach ($byDay as $day => $events) {
        $inside = 0; $dayPeak = 0;
        foreach ($events as $direction) {
            $inside += $direction === 'entry' ? 1 : -1;
            if ($inside < 0) $inside = 0; // an exit with no matching entry that day
            if ($inside > $dayPeak) $dayPeak = $inside;
        }
        $series[] = ['date' => $day, 'peak' => $dayPeak];
        if ($dayPeak > $peak) { $peak = $dayPeak; $peakDate = $day; }
    }
    return ['series' => $series, 'peak' => $peak, 'peakDate' => $peakDate];
}

/**
 * How often people come: distinct days each person had a recognized entry tap, bucketed. "Regulars" are
 * people who came on several days; "one-time" came on a single day. Shows whether the campus has a steady
 * population or mostly one-off visitors. Returns buckets, totals and the median days per person.
 */
const ANALYTICS_V2_VISIT_BUCKETS = [['Came 1 day', 1, 1], ['2–3 days', 2, 3], ['4–7 days', 4, 7], ['8 days or more', 8, PHP_INT_MAX]];

function analytics_v2_regulars(mysqli $conn, string $from, string $to): array
{
    $rows = analytics_rows($conn, "SELECT COALESCE(CONCAT('u', user_id), CONCAT('t', temporary_profile_id)) AS person, COUNT(DISTINCT DATE(scanned_at)) AS days
        FROM rfid_scans
        WHERE source = 'card' AND result = 'recognized' AND direction = 'entry'
          AND (user_id IS NOT NULL OR temporary_profile_id IS NOT NULL)
          AND scanned_at >= ? AND scanned_at < ?
        GROUP BY person", 'ss', [$from, $to]);
    $counts = array_fill(0, count(ANALYTICS_V2_VISIT_BUCKETS), 0);
    $dayValues = [];
    foreach ($rows as $row) {
        $days = (int) $row['days'];
        $dayValues[] = $days;
        foreach (ANALYTICS_V2_VISIT_BUCKETS as $index => [, $low, $high]) if ($days >= $low && $days <= $high) { $counts[$index]++; break; }
    }
    $buckets = array_map(static fn($bucket, $count) => ['label' => $bucket[0], 'count' => $count], ANALYTICS_V2_VISIT_BUCKETS, $counts);
    $people = count($dayValues);
    $oneTime = $counts[0];
    return [
        'buckets' => $buckets,
        'people' => $people,
        'oneTime' => $oneTime,
        'regulars' => $people - $oneTime,          // came on more than one day
        'medianDays' => analytics_percentile($dayValues, 50),
        'totalDays' => array_sum($dayValues),
    ];
}

/**
 * Temporary → registered: of the temporary cards issued before the end of the period, how many are now
 * linked to a real account (the card's RFID number matches a registered user). This is the onboarding
 * story — the gate works first, people register later. Returns totals and the conversion rate.
 */
function analytics_v2_conversion(mysqli $conn, string $to): array
{
    $row = analytics_rows($conn, "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(EXISTS (SELECT 1 FROM users u WHERE u.rfid_number = t.rfid_number AND u.deleted_at IS NULL)), 0) AS converted,
            COALESCE(SUM(EXISTS (SELECT 1 FROM rfid_scans s WHERE s.temporary_profile_id = t.id AND s.result = 'recognized')), 0) AS tapped
        FROM temporary_rfid_profiles t
        WHERE t.created_at < ?", 's', [$to])[0];
    $total = (int) $row['total'];
    $converted = (int) $row['converted'];
    return [
        'total' => $total,
        'converted' => $converted,
        'pending' => $total - $converted,
        'tapped' => (int) $row['tapped'],
        'rate' => $total ? $converted / $total : 0.0,
    ];
}

/** Everything Analytics V2 needs for one period, in one call. */
function analytics_v2_report(mysqli $conn, array $range): array
{
    return [
        'peak' => analytics_v2_peak($conn, $range['from'], $range['to']),
        'regulars' => analytics_v2_regulars($conn, $range['from'], $range['to']),
        'conversion' => analytics_v2_conversion($conn, $range['to']),
    ];
}
