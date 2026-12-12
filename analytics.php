<?php
// Two overview analytics. Included by dashboard.php, which supplies $conn and $date.
$anEnd = new DateTimeImmutable($date);
$anStart = $anEnd->modify('-13 days');

// 1. Entries per day: 14 days ending on the report date.
$anDays = [];
for ($anDay = $anStart; $anDay <= $anEnd; $anDay = $anDay->modify('+1 day')) {
    $anDays[$anDay->format('Y-m-d')] = 0;
}
$anStmt = $conn->prepare("SELECT recorded_at::date AS d, COUNT(*) AS n FROM traffic_records
    WHERE event_type='ENTRY' AND recorded_at >= ? AND recorded_at < CAST(? AS date) + INTERVAL '1 day'
    GROUP BY recorded_at::date");
$anStmt->execute([$anStart->format('Y-m-d'), $date]);
foreach ($anStmt as $anRow) $anDays[$anRow['d']] = (int)$anRow['n'];
$anTotal = array_sum($anDays);
$anMax = max(1, max($anDays));

// 2. Average entries by weekday: the 8 weeks before the report date.
// Only days with recorded traffic count, so offline days do not drag averages down.
$anStmt = $conn->prepare("SELECT dow, ROUND(AVG(n), 1) AS avg_entries FROM (
    SELECT EXTRACT(ISODOW FROM recorded_at)::int AS dow, recorded_at::date AS d,
           COUNT(*) FILTER (WHERE event_type='ENTRY') AS n
    FROM traffic_records
    WHERE recorded_at >= CAST(? AS date) - 56 AND recorded_at < CAST(? AS date)
    GROUP BY 1, 2) t GROUP BY dow");
$anStmt->execute([$date, $date]);
$anWeek = array_fill(1, 7, null);
foreach ($anStmt as $anRow) $anWeek[(int)$anRow['dow']] = (float)$anRow['avg_entries'];
$anValues = array_filter($anWeek, fn($v) => $v !== null);
$anWeekMax = $anValues ? max($anValues) : 0;
$anBest = $anWeekMax > 0 ? array_search($anWeekMax, $anValues, true) : null;
$anScale = $anWeekMax > 0 ? $anWeekMax : 1;
$anNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday',
            5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
?>
<section class="panel cc-analytic" aria-labelledby="cc-trend-title">
<h2 id="cc-trend-title">Entries per day</h2>
<p><?= $anStart->format('M j') ?> – <?= $anEnd->format('M j, Y') ?> · <?= number_format($anTotal) ?> entries · <?= number_format($anTotal / 14, 1) ?> a day</p>
<?php if ($anTotal): ?>
<div class="cc-trend-scroll" tabindex="0" role="region" aria-label="Entries per day, scroll horizontally if needed">
<div class="cc-trend">
<?php foreach ($anDays as $anKey => $anCount): $anDate = new DateTimeImmutable($anKey); ?>
<div class="cc-trend-day<?= $anKey === $date ? ' is-selected' : '' ?>" role="group" aria-label="<?= $anDate->format('M j') ?>: <?= $anCount ?> entries">
<strong><?= number_format($anCount) ?></strong>
<span class="cc-trend-bar" aria-hidden="true"><i style="height:<?= 100 * $anCount / $anMax ?>%"></i></span>
<time datetime="<?= $anKey ?>"><?= $anDate->format('j') ?></time>
</div>
<?php endforeach; ?>
</div></div>
<?php else: ?><p class="empty">No entries recorded in this period.</p><?php endif; ?>
</section>
<section class="panel cc-analytic" aria-labelledby="cc-weekday-title">
<h2 id="cc-weekday-title">Busiest weekdays</h2>
<p>Average entries per day · 8 weeks before <?= $anEnd->format('M j, Y') ?><?= $anBest ? ' · ' . $anNames[$anBest] . ' is busiest' : '' ?></p>
<?php if ($anValues): ?>
<table class="cc-weekday">
<thead class="cc-sr"><tr><th scope="col">Weekday</th><th scope="col">Share of busiest day</th><th scope="col">Average entries</th></tr></thead>
<tbody>
<?php foreach ($anNames as $anNum => $anName): $anAvg = $anWeek[$anNum]; ?>
<tr<?= $anNum === $anBest ? ' class="is-best"' : '' ?>><th scope="row"><?= $anName ?></th>
<td class="cc-meter"><span aria-hidden="true"><i style="width:<?= $anAvg === null ? 0 : 100 * $anAvg / $anScale ?>%"></i></span></td>
<td><?= $anAvg === null ? '—' : number_format($anAvg, 1) ?></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php else: ?><p class="empty">Waiting for a few days of traffic.</p><?php endif; ?>
</section>
