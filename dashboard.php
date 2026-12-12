<?php
require __DIR__ . '/common.php';
require_user();
require __DIR__ . '/config.php';

// ===== Helpers =====
function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES);
}

function hour_label(int $hour): string
{
    return date('g A', mktime($hour, 0, 0));
}

// ===== Data loaders =====

// Entries and exits per hour (0-23) for one Manila reporting day.
function fetch_hourly(PDO $conn, string $date): array
{
    $hourly = ['ENTRY' => array_fill(0, 24, 0), 'EXIT' => array_fill(0, 24, 0)];
    $stmt = $conn->prepare("SELECT EXTRACT(HOUR FROM recorded_at) AS h, event_type, COUNT(*) AS total
        FROM traffic_records WHERE recorded_at >= ? AND recorded_at < CAST(? AS date) + INTERVAL '1 day'
        GROUP BY EXTRACT(HOUR FROM recorded_at), event_type");
    $stmt->execute([$date, $date]);
    foreach ($stmt as $row) {
        $hourly[$row['event_type']][(int)$row['h']] = (int)$row['total'];
    }
    return $hourly;
}

// Busiest day, week and month by entries. Calendar weeks start on Monday.
function fetch_busiest_periods(PDO $conn): array
{
    $periods = [
        'Day'   => 'DATE(recorded_at)',
        'Week'  => "date_trunc('week', recorded_at)::date",
        'Month' => "date_trunc('month', recorded_at)::date",
    ];
    $leaders = [];
    foreach ($periods as $kind => $bucket) {
        $leaders[$kind] = $conn->query("SELECT $bucket AS period_start,
                COUNT(*) FILTER (WHERE event_type='ENTRY') AS arrivals,
                COUNT(*) FILTER (WHERE event_type='EXIT') AS departures
            FROM traffic_records GROUP BY period_start
            HAVING COUNT(*) FILTER (WHERE event_type='ENTRY') > 0
            ORDER BY arrivals DESC, period_start DESC LIMIT 1")->fetch();
    }
    return $leaders;
}

// Triggered alarms per day, including days with none.
function fetch_alarm_days(PDO $conn, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    $days = [];
    for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
        $days[$day->format('Y-m-d')] = 0;
    }
    $stmt = $conn->prepare("SELECT DATE(created_at) AS day_key, COUNT(*) AS total
        FROM alarm_events WHERE event_type='TRIGGERED'
        AND created_at >= ? AND created_at < CAST(? AS date) + INTERVAL '1 day'
        GROUP BY DATE(created_at)");
    $stmt->execute([$start->format('Y-m-d'), $end->format('Y-m-d')]);
    foreach ($stmt as $row) {
        $days[$row['day_key']] = (int)$row['total'];
    }
    return $days;
}

// ===== Page data =====
$date = report_date($_GET['date'] ?? null);  // defaults to today
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';

// Hourly chart and summary cards
$hourly = fetch_hourly($conn, $date);
$entries = array_sum($hourly['ENTRY']);
$exits = array_sum($hourly['EXIT']);
$active = [];
for ($h = 0; $h < 24; ++$h) {
    if ($hourly['ENTRY'][$h] || $hourly['EXIT'][$h]) $active[] = $h;
}
$peakCount = max($hourly['ENTRY']);
$peak = $peakCount ? array_search($peakCount, $hourly['ENTRY'], true) : null;
$top = max(4, 4 * ceil(max($peakCount, max($hourly['EXIT'])) / 4));

// Live occupancy. Saved crossings are replayed in order; an exit at zero leaves the store empty.
$traffic = $conn->query("SELECT * FROM public.crossing_occupancy ORDER BY record_id DESC LIMIT 5")->fetchAll();
$currentInside = $conn->query("SELECT inside_count FROM public.doorway_occupancy ORDER BY device_id LIMIT 1")->fetchColumn();

// Device status: online if it sent something in the last 5 minutes
$device = $conn->query("SELECT device_name, last_sync, alarm_armed FROM devices ORDER BY device_id LIMIT 1")->fetch();
$armed = $device && $device['alarm_armed'];
$online = $device && $device['last_sync'] && (time() - strtotime($device['last_sync'])) <= 300;

// Used by busiest-table.php
$leaders = fetch_busiest_periods($conn);

// Seven-day alarm history ending on the selected Manila report date
$alarmEnd = new DateTimeImmutable($date);
$alarmStart = $alarmEnd->modify('-6 days');
$alarmFrom = $alarmStart->format('Y-m-d');
$alarmDays = fetch_alarm_days($conn, $alarmStart, $alarmEnd);
$alarmScale = max(1, max($alarmDays));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <script defer src="script.js"></script>
  <title>Dashboard - Customer Counter</title>
  <link rel="stylesheet" href="style.css">
  <link rel="stylesheet" href="dashboard-green.css">
  <link rel="stylesheet" href="reporting.css?v=charts1">
  <link rel="stylesheet" href="busiest-table.css?v=1">
  <link rel="stylesheet" href="analytics.css?v=1">
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="wrap" id="main" data-dashboard>

  <header class="titlebar">
    <div><h1>Dashboard</h1><p>Foot traffic overview</p></div>
    <form>
      <label>Report date<input type="date" name="date" value="<?= h($date) ?>"></label>
      <button>View</button>
    </form>
  </header>

  <section aria-labelledby="notification-title" class="panel">
    <h2 id="notification-title">Alarm notifications</h2>
    <div class="report-links">
      <button type="button" id="desktop-test" disabled>Test desktop notification</button>
      <button type="button" id="listen">Enable PIR sound</button>
    </div>
    <p id="notification-status" role="status">Waiting for the notification script to load.</p>
  </section>

  <!-- Refreshed in place every 15 s by script.js -->
  <div id="traffic-summary">
    <dl class="stats">
      <div><dt>Total entries</dt><dd><?= number_format($entries) ?><small>Selected date</small></dd></div>
      <div><dt>Total exits</dt><dd><?= number_format($exits) ?><small>Selected date</small></dd></div>
      <div>
        <dt>Currently inside</dt>
        <dd>
  <span id="live-inside-count">
    <?= number_format((int)$currentInside) ?>
  </span>
  <small>Live doorway count</small>
</dd>
        <?php if ($isAdmin): ?>
        <form method="post" action="reset-inside.php" onsubmit="return confirm('Set Currently inside to zero?')">
          <?php csrf_field(); ?>
          <button type="submit">Reset inside count</button>
        </form>
        <?php endif; ?>
      </div>
      <div>
        <dt>Peak hour</dt>
        <dd class="peak-time">
          <?= $peak === null ? '—' : hour_label($peak) . ' – ' . hour_label($peak + 1) ?>
          <small><?= $peakCount ? "$peakCount entries" : 'Waiting for an entry' ?></small>
        </dd>
      </div>
    </dl>

    <section class="panel">
      <h2>Busiest periods</h2>
      <p>All recorded entries · Manila time · most recent period wins a tie.</p>
      <?php include __DIR__ . '/busiest-table.php'; ?>
    </section>

    <?php include __DIR__ . '/analytics.php'; ?>

    <section class="panel">
      <header class="chart-head">
        <h2>Hourly foot traffic</h2>
        <div class="legend"><span>Entries</span><span>Exits</span></div>
      </header>
      <?php if ($active): $hours = range(min($active), max($active)); ?>
      <div class="chart-scroll" tabindex="0" aria-label="Hourly chart, scroll horizontally if needed">
        <div class="plot" style="min-width:<?= max(260, count($hours) * 62) ?>px">
          <div class="ticks" aria-hidden="true">
            <?php for ($tick = 4; $tick >= 0; --$tick): ?><span><?= $tick * $top / 4 ?></span><?php endfor; ?>
          </div>
          <div class="bars">
            <?php foreach ($hours as $h): ?>
            <div class="group <?= $h === $peak ? 'peak' : '' ?>"
                 aria-label="<?= hour_label($h) ?>: <?= $hourly['ENTRY'][$h] ?> entries, <?= $hourly['EXIT'][$h] ?> exits">
              <?php if ($h === $peak): ?><b class="flag">Peak hour</b><?php endif; ?>
              <?php foreach (['ENTRY', 'EXIT'] as $kind): $value = $hourly[$kind][$h]; ?>
              <div aria-hidden="true" class="bar <?= $kind ?>" style="height:<?= 100 * $value / $top ?>%"><span><?= $value ?></span></div>
              <?php endforeach; ?>
              <small><?= hour_label($h) ?></small>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <p class="axis">Hour of day · Manila</p>
      <?php else: ?>
      <p class="empty">No crossings recorded on <?= h($date) ?>.</p>
      <?php endif; ?>
    </section>

    <section class="panel">
      <header class="chart-head">
        <h2>Latest crossings</h2>
        <a href="records.php?from=<?= h($date) ?>&amp;to=<?= h($date) ?>">View day's records →</a>
      </header>
      <?php if ($traffic): ?>
      <table>
        <caption>Latest crossings · Manila time</caption>
        <thead><tr><th>Time</th><th>Movement</th><th>Inside after</th></tr></thead>
        <tbody>
          <?php foreach ($traffic as $row): ?>
          <tr>
            <td><?= h($row['recorded_at']) ?></td>
            <td><?= $row['event_type'] === 'ENTRY' ? 'IN' : 'OUT' ?></td>
            <td><?= (int)$row['inside_count'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?>
      <p>Waiting for the first crossing.</p>
      <?php endif; ?>
    </section>
  </div>

  <div class="lower">
    <aside class="panel">
      <h2>After-hours alarm</h2>
      <p class="stamp" id="alarm-request"><?= !$device ? 'No device' : ($armed ? 'Arm requested' : 'Disarm requested') ?></p>

      <?php if ($device && $isAdmin): ?>
      <form method="post" action="alarm_toggle.php">
        <?php csrf_field(); ?>
        <input type="hidden" name="state" value="<?= $armed ? 'disarm' : 'arm' ?>">
        <button><?= $armed ? 'Request disarm' : 'Request arm' ?></button>
      </form>
      <?php endif; ?>

      <p><strong id="live-mode" role="status">Waiting for device status…</strong></p>
      <p id="motion-time"></p>
      <script src="alarm-live.js?v=notification-controls-2" defer></script>

      <div id="last-contact">
  <h2>Doorway device</h2>
  <p>
    <span id="live-device-name">
      <?= h($device['device_name'] ?? 'No device registered') ?>
    </span>
    ·
    <span id="live-device-online">
      <?= $online ? 'Online' : 'Offline' ?>
    </span>
  </p>
  <p>Last contact<br>
    <strong id="live-last-sync">
      <?= h($device['last_sync'] ?? 'No heartbeat received') ?>
    </strong>
  </p>
</div>

    <section class="panel" id="alarm-log">
      <h2>After-hours motion alarms</h2>
      <p><?= $alarmStart->format('M j, Y') ?> – <?= $alarmEnd->format('M j, Y') ?> · <?= number_format(array_sum($alarmDays)) ?> triggered</p>
      <div class="alarm-week">
        <?php foreach ($alarmDays as $day => $count): ?>
        <div class="alarm-day">
          <strong><?= number_format($count) ?></strong>
          <span class="alarm-track" aria-hidden="true"><i style="height:<?= 100 * $count / $alarmScale ?>%"></i></span>
          <time datetime="<?= $day ?>"><?= (new DateTimeImmutable($day))->format('M j') ?></time>
        </div>
        <?php endforeach; ?>
      </div>
      <a href="alarm-records.php?type=TRIGGERED&amp;from=<?= $alarmFrom ?>&amp;to=<?= h($date) ?>">View motion alarm records →</a>
    </section>
  </div>

  <p id="refresh-status" role="status">Overview refreshes every 15 seconds.</p>
</main>
</body>
</html>
