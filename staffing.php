<?php
require __DIR__ . '/common.php';
require_user(); // common.php already loads config.php

// --------------------------------------------------
// HELPER FUNCTIONS
// --------------------------------------------------

function sh($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function queryStaff($sql, $params = []) {
    global $conn;

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);

    return $stmt;
}

function redirectStaff($url) {
    header('Location: ' . $url, true, 303);
    exit;
}

// --------------------------------------------------
// USER AND PERMISSIONS
// --------------------------------------------------

$uid = (int)$_SESSION['user_id'];

$role = queryStaff(
    "SELECT role FROM users
     WHERE user_id = ? AND status = 'active'",
    [$uid]
)->fetchColumn();

if (!$role) {
    http_response_code(403);
    exit('Active account required.');
}

$admin = in_array(strtolower((string)$role), ['admin', 'owner'], true);
$staffUser = strtolower((string)$role) === 'staff';

if (!$admin && !$staffUser) {
    http_response_code(403);
    exit('Access denied.');
}

// --------------------------------------------------
// DATE AND HOUR
// --------------------------------------------------

$next = (new DateTimeImmutable())->modify('+1 hour');

$date = report_date(
    $_GET['date'] ?? $next->format('Y-m-d')
);

$hour = filter_var(
    $_GET['hour'] ?? $next->format('G'),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 0, 'max_range' => 23]]
);

if ($hour === false) {
    http_response_code(400);
    exit('Choose an hour from 0 to 23.');
}

$slot = sprintf('%s %02d:00:00', $date, $hour);

$start = new DateTimeImmutable($slot);
$end = $start->modify('+1 hour');

$editable = $end > new DateTimeImmutable();
$defaultStartTime = sprintf('%02d:00', $hour);
$defaultEndTime = $hour < 23
    ? sprintf('%02d:00', $hour + 1)
    : '23:59';

$url = 'staffing.php?' . http_build_query([
    'date' => $date,
    'hour' => $hour
]);

$error = '';

// --------------------------------------------------
// POST ACTIONS
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    require_user();
    check_csrf();

    $action = $_POST['action'] ?? '';

    // ----------------------------------------------
    // COMPLETE ASSIGNMENT
    // ----------------------------------------------

    if ($action === 'complete') {

        // Completion is restricted on the server, not just hidden in the UI.
        if (!$admin) {
            http_response_code(403);
            exit('Only the Admin/Owner can complete assignments.');
        }

        $startsAt = trim($_POST['starts_at'] ?? '');
        $assignedStaff = filter_var(
            $_POST['staff'] ?? null,
            FILTER_VALIDATE_INT
        );
        $submittedTime = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $startsAt
        );

        if (
            !$assignedStaff ||
            !$submittedTime ||
            $submittedTime->format('Y-m-d H:i:s') !== $startsAt
        ) {
            $error = 'Invalid assignment.';
        } elseif (!$error) {
            $updated = queryStaff("
                UPDATE staff_assignments
                SET status = 'Completed',
                    completed_at = CURRENT_TIMESTAMP,
                    completed_by = ?
                WHERE user_id = ?
                  AND starts_at = ?
                  AND status = 'Pending'
            ", [
                    $uid,
                $assignedStaff,
                $startsAt
            ])->rowCount();

            if (!$updated) {
                $error = 'Assignment not found or already completed.';
            }
        }

    // ----------------------------------------------
    // ADMIN-ONLY ACTIONS
    // ----------------------------------------------

    } else {

        if (!$admin) {
            http_response_code(403);
            exit('Admin/Owner access required.');
        }

        if (!$editable) {

            $error = 'Choose a current or future hour.';

        } elseif ($action === 'plan') {

            $threshold = filter_input(
                INPUT_POST,
                'threshold',
                FILTER_VALIDATE_INT
            );

            $target = filter_input(
                INPUT_POST,
                'target',
                FILTER_VALIDATE_INT
            );

            if (
                $threshold === false ||
                $threshold === null ||
                $threshold < 1 ||
                $threshold > 10000 ||
                $target === false ||
                $target === null ||
                $target < 1 ||
                $target > 1000
            ) {
                $error = 'Enter a valid threshold and staffing target.';
            } else {

                queryStaff("
                    INSERT INTO staffing_plans
                        (starts_at, entry_threshold, busy_target, manual_rush)
                    VALUES (?, ?, ?, ?)
                    ON CONFLICT (starts_at)
                    DO UPDATE SET
                        entry_threshold = excluded.entry_threshold,
                        busy_target = excluded.busy_target,
                        manual_rush = excluded.manual_rush
                ", [
                    $slot,
                    $threshold,
                    $target,
                    isset($_POST['rush']) ? 'true' : 'false'
                ]);
            }

        } elseif ($action === 'assign') {

            $staff = filter_input(
                INPUT_POST,
                'staff',
                FILTER_VALIDATE_INT
            );

            $duty = trim($_POST['duty'] ?? '');
            $startTime = trim($_POST['start_time'] ?? '');
            $endTime = trim($_POST['end_time'] ?? '');

            $assignmentStart = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $date . ' ' . $startTime
            );
            $assignmentEnd = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $date . ' ' . $endTime
            );

            $allowedDuties = [
                'Cashier',
                'Floor assistance',
                'Doorway assistance'
            ];

            if (
                !$staff ||
                !in_array($duty, $allowedDuties, true) ||
                !$assignmentStart ||
                !$assignmentEnd ||
                $assignmentStart->format('Y-m-d H:i') !== $date . ' ' . $startTime ||
                $assignmentEnd->format('Y-m-d H:i') !== $date . ' ' . $endTime ||
                $assignmentEnd <= $assignmentStart
            ) {
                $error = 'Choose a valid staff member, duty, starting hour, and finished time. The finished time must be later than the starting time.';
            } elseif ($assignmentStart <= new DateTimeImmutable()) {
                $error = 'The assignment must start in the future.';
            } else {

                $assignmentStartSql = $assignmentStart->format('Y-m-d H:i:s');
                $assignmentEndSql = $assignmentEnd->format('Y-m-d H:i:s');

                $added = queryStaff("
                    INSERT INTO staff_assignments
                        (starts_at, ends_at, user_id, assigned_by, duty)
                    SELECT ?, ?, user_id, ?, ?
                    FROM users
                    WHERE user_id = ?
                      AND LOWER(role) = 'staff'
                      AND status = 'active'
                      AND NOT EXISTS (
                          SELECT 1
                          FROM staff_assignments existing
                          WHERE existing.user_id = users.user_id
                            AND existing.starts_at < ?
                            AND existing.ends_at > ?
                      )
                    ON CONFLICT DO NOTHING
                    RETURNING user_id
                ", [
                    $assignmentStartSql,
                    $assignmentEndSql,
                    $uid,
                    $duty,
                    $staff,
                    $assignmentEndSql,
                    $assignmentStartSql
                ])->fetchColumn();

                if (!$added) {
                    $error = 'That staff member is unavailable or already has an overlapping assignment during that time.';
                }
            }

        } elseif ($action === 'remove') {

            $removeStaff = filter_input(
                INPUT_POST,
                'staff',
                FILTER_VALIDATE_INT
            );
            $removeStartsAt = trim($_POST['starts_at'] ?? '');

            if (!$removeStaff || !$removeStartsAt) {
                $error = 'Invalid assignment.';
            } else {

                queryStaff("
                    DELETE FROM staff_assignments
                    WHERE starts_at = ?
                      AND user_id = ?
                ", [$removeStartsAt, $removeStaff]);
            }

        } else {

            $error = 'Unknown action.';
        }
    }

    if (!$error) {
        redirectStaff($url);
    }
}

// --------------------------------------------------
// ASSIGNMENT QUERY
// --------------------------------------------------

$select = "
    SELECT
        u.full_name,
        a.user_id,
        a.duty,
        a.starts_at,
        a.ends_at,
        COALESCE(a.status, 'Pending') AS status,
        a.completed_at,
        a.completed_by,
        completed_user.full_name AS completed_by_name
    FROM staff_assignments a
    JOIN users u
        ON u.user_id = a.user_id
    LEFT JOIN users completed_user
        ON completed_user.user_id = a.completed_by
";

// --------------------------------------------------
// ADMIN DATA
// --------------------------------------------------

if ($admin) {

    $assigned = queryStaff(
        $select . "
        WHERE a.starts_at < ?
          AND a.ends_at > ?
        ORDER BY a.starts_at, u.full_name
        ",
        [$end->format('Y-m-d H:i:s'), $slot]
    )->fetchAll();

    $available = queryStaff("
        SELECT user_id, full_name
        FROM users
        WHERE status = 'active'
          AND LOWER(role) = 'staff'
        ORDER BY full_name
    ")->fetchAll();

    $plan = queryStaff("
        SELECT
            entry_threshold,
            busy_target,
            manual_rush::integer AS rush
        FROM staffing_plans
        WHERE starts_at = ?
    ", [$slot])->fetch();

    $plan = $plan ?: [
        'entry_threshold' => 20,
        'busy_target' => 3,
        'rush' => 0
    ];

    // Only completed, observed days count.
    $cutoff = min($date, date('Y-m-d'));

    $history = queryStaff("
        SELECT
            COUNT(*) AS days,
            ROUND(AVG(n), 1) AS avg_entries
        FROM (
            SELECT
                recorded_at::date,
                COUNT(*) FILTER (
                    WHERE event_type = 'ENTRY'
                    AND EXTRACT(HOUR FROM recorded_at) = ?
                ) AS n
            FROM traffic_records
            WHERE recorded_at >= CAST(? AS date) - 56
              AND recorded_at < CAST(? AS date)
              AND EXTRACT(ISODOW FROM recorded_at) =
                  EXTRACT(ISODOW FROM CAST(? AS date))
            GROUP BY recorded_at::date
        ) d
    ", [
        $hour,
        $cutoff,
        $cutoff,
        $date
    ])->fetch();

    $busy = $plan['rush'] ||
        (
            $history['days'] >= 3 &&
            $history['avg_entries'] >= $plan['entry_threshold']
        );

    $gap = max(
        0,
        $plan['busy_target'] - count($assigned)
    );

} else {

// --------------------------------------------------
// STAFF DATA
// --------------------------------------------------

    $assigned = queryStaff(
        $select . "
        WHERE a.user_id = ?
          AND a.starts_at >= CAST(? AS date)
          AND a.starts_at < CAST(? AS date) + 1
        ORDER BY a.starts_at
        ",
        [$uid, $date, $date]
    )->fetchAll();
}

// --------------------------------------------------
// COMPLETION COUNTS
// --------------------------------------------------

$completedCount = count(array_filter(
    $assigned,
    fn($row) => $row['status'] === 'Completed'
));

$pendingCount = count($assigned) - $completedCount;

?>

<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">

    <title>Staff deployment · Customer Counter</title>

    <link rel="stylesheet" href="style.css">
</head>

<body>

<?php include __DIR__ . '/nav.php'; ?>

<main id="main" class="wrap">

    <h1>
        <?= $admin ? 'Staff deployment' : 'My assignments' ?>
    </h1>

    <!-- DATE FILTER -->

    <form method="get">

        <label>
            Date (Manila)

            <input
                type="date"
                name="date"
                required
                value="<?= sh($date) ?>"
            >
        </label>

        <?php if ($admin): ?>

            <label>
                Starting hour

                <select name="hour">

                    <?php for ($h = 0; $h < 24; $h++): ?>

                        <option
                            value="<?= $h ?>"
                            <?= $hour === $h ? 'selected' : '' ?>
                        >
                            <?= sprintf('%02d:00', $h) ?>
                        </option>

                    <?php endfor; ?>

                </select>
            </label>

        <?php endif; ?>

        <button class="btn">View</button>

    </form>

    <?php if ($error): ?>

        <p role="alert"><?= sh($error) ?></p>

    <?php endif; ?>

    <!-- ADMIN STAFFING PLAN -->

    <?php if ($admin): ?>

        <section class="box">

            <h2>
                <?= $start->format('M j, H:i') ?>
                –
                <?= $end->format('H:i') ?>
            </h2>

            <p>
                <?= (int)$history['days'] ?>
                comparable days with recorded traffic
                in the last eight weeks.

                <?php if ($history['days']): ?>

                    Average entries this hour:
                    <?= sh($history['avg_entries']) ?>.

                <?php endif; ?>
            </p>

            <?php if ($history['days'] < 3): ?>

                <p>
                    Limited history. Mark an expected rush manually if needed.
                </p>

            <?php endif; ?>

            <p>
                <strong>
                    <?= $busy
                        ? (
                            $gap
                                ? "Busy period expected. Assign $gap more."
                                : 'Busy period covered.'
                        )
                        : 'No rush flagged for this hour.'
                    ?>
                </strong>

                <?= count($assigned) ?> assigned.
            </p>

            <p>
                Completed: <?= $completedCount ?> |
                Pending: <?= $pendingCount ?>
            </p>

            <?php if ($editable): ?>

                <form method="post">

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="plan">

                    <label>
                        Busy at this many entries per hour

                        <input
                            type="number"
                            min="1"
                            max="10000"
                            name="threshold"
                            value="<?= (int)$plan['entry_threshold'] ?>"
                            required
                        >
                    </label>

                    <label>
                        Staff needed when busy

                        <input
                            type="number"
                            min="1"
                            max="1000"
                            name="target"
                            value="<?= (int)$plan['busy_target'] ?>"
                            required
                        >
                    </label>

                    <label>
                        <input
                            type="checkbox"
                            name="rush"
                            <?= $plan['rush'] ? 'checked' : '' ?>
                        >
                        Expect a rush this hour
                    </label>

                    <button class="btn">Save hour plan</button>

                </form>

            <?php endif; ?>

        </section>

        <!-- ASSIGN STAFF -->

        <?php if ($editable && $available): ?>

            <section class="box">

                <h2>Assign staff</h2>

                <form method="post">

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="assign">

                    <label>
                        Staff member

                        <select name="staff" required>

                            <?php foreach ($available as $person): ?>

                                <option value="<?= (int)$person['user_id'] ?>">
                                    <?= sh($person['full_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>
                    </label>

                    <label>
                        Starting hour
                        <input
                            type="time"
                            name="start_time"
                            value="<?= sh($defaultStartTime) ?>"
                            required
                        >
                    </label>

                    <label>
                        Finished time
                        <input
                            type="time"
                            name="end_time"
                            value="<?= sh($defaultEndTime) ?>"
                            required
                        >
                    </label>

                    <label>
                        Duty
                        <select name="duty" required>
                            <option>Cashier</option>
                            <option>Floor assistance</option>
                            <option>Doorway assistance</option>
                        </select>
                    </label>

                    <button class="btn">
                        Assign staff
                    </button>

                </form>

            </section>

        <?php elseif ($editable): ?>

            <p>
                No active staff accounts exist. Check Accounts to add staff.
            </p>

        <?php endif; ?>

    <?php endif; ?>

    <!-- ASSIGNMENT LIST -->

    <section class="box">

        <h2>
            <?= $admin
                ? 'Assigned this hour'
                : 'Your schedule for ' . sh($date)
            ?>
        </h2>

        <p>
            Completed: <?= $completedCount ?> |
            Pending: <?= $pendingCount ?>
        </p>

        <?php if (!$assigned): ?>

            <p>No assignments yet.</p>

        <?php endif; ?>

        <?php foreach ($assigned as $row): ?>

            <div class="box">

                <p>
                    <strong><?= sh($row['full_name']) ?></strong>
                    · <?= sh($row['duty']) ?>
                    · <?= sh((new DateTimeImmutable($row['starts_at']))->format('g:i A')) ?>
                    – <?= sh((new DateTimeImmutable($row['ends_at']))->format('g:i A')) ?>
                </p>

                <!-- COMPLETED -->

                <?php if ($row['status'] === 'Completed'): ?>

                    <p>
                        <strong style="color:green;">
                            Completed
                        </strong>
                    </p>

                    <?php if ($row['completed_at']): ?>

                        <p>
                            Completed on:

                            <?= sh(
                                (new DateTimeImmutable($row['completed_at']))
                                ->format('M j, Y g:i A')
                            ) ?>
                        </p>

                    <?php endif; ?>

                    <?php if ($admin && $row['completed_by_name']): ?>

                        <p>
                            Completed by:
                            <?= sh($row['completed_by_name']) ?>
                        </p>

                    <?php endif; ?>

                <!-- PENDING -->

                <?php else: ?>

                    <p>
                        <strong style="color:#b7791f;">
                            Pending
                        </strong>
                    </p>

                    <!-- ONLY ADMIN/OWNER CAN COMPLETE AN ASSIGNMENT -->

                    <?php if ($admin): ?>

                        <form method="post">

                            <?php csrf_field(); ?>

                            <input type="hidden" name="action" value="complete">
                            <input
                                type="hidden"
                                name="starts_at"
                                value="<?= sh($row['starts_at']) ?>"
                            >
                            <input
                                type="hidden"
                                name="staff"
                                value="<?= (int)$row['user_id'] ?>"
                            >

                            <button class="btn" type="submit">
                                Mark as Completed
                            </button>

                        </form>

                    <?php else: ?>

                        <p>Awaiting Admin/Owner confirmation.</p>

                    <?php endif; ?>

                <?php endif; ?>

                <!-- ADMIN REMOVE BUTTON -->

                <?php if ($admin && $editable): ?>

                    <form method="post">

                        <?php csrf_field(); ?>

                        <input
                            type="hidden"
                            name="action"
                            value="remove"
                        >

                        <input
                            type="hidden"
                            name="staff"
                            value="<?= (int)$row['user_id'] ?>"
                        >
                        <input
                            type="hidden"
                            name="starts_at"
                            value="<?= sh($row['starts_at']) ?>"
                        >

                        <button class="btn" type="submit">
                            Remove <?= sh($row['full_name']) ?>
                        </button>

                    </form>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    </section>

</main>

</body>
</html>
<?php
require __DIR__ . '/common.php';
require_user(); // common.php already loads config.php

// --------------------------------------------------
// HELPER FUNCTIONS
// --------------------------------------------------

function sh($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function queryStaff($sql, $params = []) {
    global $conn;

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);

    return $stmt;
}

function redirectStaff($url) {
    header('Location: ' . $url, true, 303);
    exit;
}

// --------------------------------------------------
// USER AND PERMISSIONS
// --------------------------------------------------

$uid = (int)$_SESSION['user_id'];

$role = queryStaff(
    "SELECT role FROM users
     WHERE user_id = ? AND status = 'active'",
    [$uid]
)->fetchColumn();

if (!$role) {
    http_response_code(403);
    exit('Active account required.');
}

$admin = in_array(strtolower((string)$role), ['admin', 'owner'], true);
$staffUser = strtolower((string)$role) === 'staff';

if (!$admin && !$staffUser) {
    http_response_code(403);
    exit('Access denied.');
}

// --------------------------------------------------
// DATE AND HOUR
// --------------------------------------------------

$next = (new DateTimeImmutable())->modify('+1 hour');

$date = report_date(
    $_GET['date'] ?? $next->format('Y-m-d')
);

$hour = filter_var(
    $_GET['hour'] ?? $next->format('G'),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 0, 'max_range' => 23]]
);

if ($hour === false) {
    http_response_code(400);
    exit('Choose an hour from 0 to 23.');
}

$slot = sprintf('%s %02d:00:00', $date, $hour);

$start = new DateTimeImmutable($slot);
$end = $start->modify('+1 hour');

$editable = $end > new DateTimeImmutable();
$defaultStartTime = sprintf('%02d:00', $hour);
$defaultEndTime = $hour < 23
    ? sprintf('%02d:00', $hour + 1)
    : '23:59';

$url = 'staffing.php?' . http_build_query([
    'date' => $date,
    'hour' => $hour
]);

$error = '';

// --------------------------------------------------
// POST ACTIONS
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    check_csrf();

    $action = $_POST['action'] ?? '';

    // ----------------------------------------------
    // COMPLETE ASSIGNMENT
    // ----------------------------------------------

    if ($action === 'complete') {

        // Completion is restricted on the server, not just hidden in the UI.
        if (!$admin) {
            http_response_code(403);
            exit('Only the Admin/Owner can complete assignments.');
        }

        $startsAt = trim($_POST['starts_at'] ?? '');
        $assignedStaff = filter_var(
            $_POST['staff'] ?? null,
            FILTER_VALIDATE_INT
        );
        $manualCompletedAt = trim($_POST['completed_at'] ?? '');

        $submittedTime = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $startsAt
        );

        // If the Admin/Owner leaves the manual field blank, use the current time.
        $completedAtSql = null;
        if ($manualCompletedAt !== '') {
            $manualTime = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $manualCompletedAt
            );

            if (
                !$manualTime ||
                $manualTime->format('Y-m-d\TH:i') !== $manualCompletedAt
            ) {
                $error = 'Enter a valid manual completion date and time.';
            } elseif ($manualTime > new DateTimeImmutable()) {
                $error = 'Manual completion time cannot be in the future.';
            } else {
                // Include Manila's UTC offset so PostgreSQL stores the intended instant.
                $completedAtSql = $manualTime->format('Y-m-d H:i:sP');
            }
        }

        if (
            !$assignedStaff ||
            !$submittedTime ||
            $submittedTime->format('Y-m-d H:i:s') !== $startsAt
        ) {
            $error = 'Invalid assignment.';
        } elseif (!$error) {
            $updated = queryStaff("
                UPDATE staff_assignments
                SET status = 'Completed',
                    completed_at = COALESCE(CAST(? AS timestamptz), CURRENT_TIMESTAMP),
                    completed_by = ?
                WHERE user_id = ?
                  AND starts_at = ?
                  AND status = 'Pending'
            ", [
                $completedAtSql,
                $uid,
                $assignedStaff,
                $startsAt
            ])->rowCount();

            if (!$updated) {
                $error = 'Assignment not found or already completed.';
            }
        }

    // ----------------------------------------------
    // ADMIN-ONLY ACTIONS
    // ----------------------------------------------

    } else {

        if (!$admin) {
            http_response_code(403);
            exit('Admin/Owner access required.');
        }

        if (!$editable) {

            $error = 'Choose a current or future hour.';

        } elseif ($action === 'plan') {

            $threshold = filter_input(
                INPUT_POST,
                'threshold',
                FILTER_VALIDATE_INT
            );

            $target = filter_input(
                INPUT_POST,
                'target',
                FILTER_VALIDATE_INT
            );

            if (
                $threshold === false ||
                $threshold === null ||
                $threshold < 1 ||
                $threshold > 10000 ||
                $target === false ||
                $target === null ||
                $target < 1 ||
                $target > 1000
            ) {
                $error = 'Enter a valid threshold and staffing target.';
            } else {

                queryStaff("
                    INSERT INTO staffing_plans
                        (starts_at, entry_threshold, busy_target, manual_rush)
                    VALUES (?, ?, ?, ?)
                    ON CONFLICT (starts_at)
                    DO UPDATE SET
                        entry_threshold = excluded.entry_threshold,
                        busy_target = excluded.busy_target,
                        manual_rush = excluded.manual_rush
                ", [
                    $slot,
                    $threshold,
                    $target,
                    isset($_POST['rush']) ? 'true' : 'false'
                ]);
            }

        } elseif ($action === 'assign') {

            $staff = filter_input(
                INPUT_POST,
                'staff',
                FILTER_VALIDATE_INT
            );

            $duty = trim($_POST['duty'] ?? '');
            $startTime = trim($_POST['start_time'] ?? '');
            $endTime = trim($_POST['end_time'] ?? '');

            $assignmentStart = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $date . ' ' . $startTime
            );
            $assignmentEnd = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $date . ' ' . $endTime
            );

            $allowedDuties = [
                'Cashier',
                'Floor assistance',
                'Doorway assistance'
            ];

            if (
                !$staff ||
                !in_array($duty, $allowedDuties, true) ||
                !$assignmentStart ||
                !$assignmentEnd ||
                $assignmentStart->format('Y-m-d H:i') !== $date . ' ' . $startTime ||
                $assignmentEnd->format('Y-m-d H:i') !== $date . ' ' . $endTime ||
                $assignmentEnd <= $assignmentStart
            ) {
                $error = 'Choose a valid staff member, duty, starting hour, and finished time. The finished time must be later than the starting time.';
            } elseif ($assignmentStart <= new DateTimeImmutable()) {
                $error = 'The assignment must start in the future.';
            } else {

                $assignmentStartSql = $assignmentStart->format('Y-m-d H:i:s');
                $assignmentEndSql = $assignmentEnd->format('Y-m-d H:i:s');

                $added = queryStaff("
                    INSERT INTO staff_assignments
                        (starts_at, ends_at, user_id, assigned_by, duty)
                    SELECT ?, ?, user_id, ?, ?
                    FROM users
                    WHERE user_id = ?
                      AND LOWER(role) = 'staff'
                      AND status = 'active'
                      AND NOT EXISTS (
                          SELECT 1
                          FROM staff_assignments existing
                          WHERE existing.user_id = users.user_id
                            AND existing.starts_at < ?
                            AND existing.ends_at > ?
                      )
                    ON CONFLICT DO NOTHING
                    RETURNING user_id
                ", [
                    $assignmentStartSql,
                    $assignmentEndSql,
                    $uid,
                    $duty,
                    $staff,
                    $assignmentEndSql,
                    $assignmentStartSql
                ])->fetchColumn();

                if (!$added) {
                    $error = 'That staff member is unavailable or already has an overlapping assignment during that time.';
                }
            }

        } elseif ($action === 'remove') {

            $removeStaff = filter_input(
                INPUT_POST,
                'staff',
                FILTER_VALIDATE_INT
            );
            $removeStartsAt = trim($_POST['starts_at'] ?? '');

            $removeTime = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i:s',
                $removeStartsAt
            );

            if (
                !$removeStaff ||
                !$removeTime ||
                $removeTime->format('Y-m-d H:i:s') !== $removeStartsAt
            ) {
                $error = 'Invalid assignment.';
            } else {

                queryStaff("
                    DELETE FROM staff_assignments
                    WHERE starts_at = ?
                      AND user_id = ?
                ", [$removeStartsAt, $removeStaff]);
            }

        } else {

            $error = 'Unknown action.';
        }
    }

    if (!$error) {
        redirectStaff($url);
    }
}

// --------------------------------------------------
// ASSIGNMENT QUERY
// --------------------------------------------------

$select = "
    SELECT
        u.full_name,
        a.user_id,
        a.duty,
        a.starts_at,
        a.ends_at,
        COALESCE(a.status, 'Pending') AS status,
        a.completed_at,
        a.completed_by,
        completed_user.full_name AS completed_by_name
    FROM staff_assignments a
    JOIN users u
        ON u.user_id = a.user_id
    LEFT JOIN users completed_user
        ON completed_user.user_id = a.completed_by
";

// --------------------------------------------------
// ADMIN DATA
// --------------------------------------------------

if ($admin) {

    $assigned = queryStaff(
        $select . "
        WHERE a.starts_at < ?
          AND a.ends_at > ?
        ORDER BY a.starts_at, u.full_name
        ",
        [$end->format('Y-m-d H:i:s'), $slot]
    )->fetchAll();

    $available = queryStaff("
        SELECT user_id, full_name
        FROM users
        WHERE status = 'active'
          AND LOWER(role) = 'staff'
        ORDER BY full_name
    ")->fetchAll();

    $plan = queryStaff("
        SELECT
            entry_threshold,
            busy_target,
            manual_rush::integer AS rush
        FROM staffing_plans
        WHERE starts_at = ?
    ", [$slot])->fetch();

    $plan = $plan ?: [
        'entry_threshold' => 20,
        'busy_target' => 3,
        'rush' => 0
    ];

    // Only completed, observed days count.
    $cutoff = min($date, date('Y-m-d'));

    $history = queryStaff("
        SELECT
            COUNT(*) AS days,
            ROUND(AVG(n), 1) AS avg_entries
        FROM (
            SELECT
                recorded_at::date,
                COUNT(*) FILTER (
                    WHERE event_type = 'ENTRY'
                    AND EXTRACT(HOUR FROM recorded_at) = ?
                ) AS n
            FROM traffic_records
            WHERE recorded_at >= CAST(? AS date) - 56
              AND recorded_at < CAST(? AS date)
              AND EXTRACT(ISODOW FROM recorded_at) =
                  EXTRACT(ISODOW FROM CAST(? AS date))
            GROUP BY recorded_at::date
        ) d
    ", [
        $hour,
        $cutoff,
        $cutoff,
        $date
    ])->fetch();

    $busy = $plan['rush'] ||
        (
            $history['days'] >= 3 &&
            $history['avg_entries'] >= $plan['entry_threshold']
        );

    $gap = max(
        0,
        $plan['busy_target'] - count($assigned)
    );

} else {

// --------------------------------------------------
// STAFF DATA
// --------------------------------------------------

    $assigned = queryStaff(
        $select . "
        WHERE a.user_id = ?
          AND a.starts_at >= CAST(? AS date)
          AND a.starts_at < CAST(? AS date) + 1
        ORDER BY a.starts_at
        ",
        [$uid, $date, $date]
    )->fetchAll();
}

// --------------------------------------------------
// COMPLETION COUNTS
// --------------------------------------------------

$completedCount = count(array_filter(
    $assigned,
    fn($row) => $row['status'] === 'Completed'
));

$pendingCount = count($assigned) - $completedCount;

?>

<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">

    <title>Staff deployment · Customer Counter</title>

    <link rel="stylesheet" href="style.css">
</head>

<body>

<?php include __DIR__ . '/nav.php'; ?>

<main id="main" class="wrap">

    <h1>
        <?= $admin ? 'Staff deployment' : 'My assignments' ?>
    </h1>

    <!-- DATE FILTER -->

    <form method="get">

        <label>
            Date (Manila)

            <input
                type="date"
                name="date"
                required
                value="<?= sh($date) ?>"
            >
        </label>

        <?php if ($admin): ?>

            <label>
                Starting hour

                <select name="hour">

                    <?php for ($h = 0; $h < 24; $h++): ?>

                        <option
                            value="<?= $h ?>"
                            <?= $hour === $h ? 'selected' : '' ?>
                        >
                            <?= sprintf('%02d:00', $h) ?>
                        </option>

                    <?php endfor; ?>

                </select>
            </label>

        <?php endif; ?>

        <button class="btn">View</button>

    </form>

    <?php if ($error): ?>

        <p role="alert"><?= sh($error) ?></p>

    <?php endif; ?>

    <!-- ADMIN STAFFING PLAN -->

    <?php if ($admin): ?>

        <section class="box">

            <h2>
                <?= $start->format('M j, H:i') ?>
                –
                <?= $end->format('H:i') ?>
            </h2>

            <p>
                <?= (int)$history['days'] ?>
                comparable days with recorded traffic
                in the last eight weeks.

                <?php if ($history['days']): ?>

                    Average entries this hour:
                    <?= sh($history['avg_entries']) ?>.

                <?php endif; ?>
            </p>

            <?php if ($history['days'] < 3): ?>

                <p>
                    Limited history. Mark an expected rush manually if needed.
                </p>

            <?php endif; ?>

            <p>
                <strong>
                    <?= $busy
                        ? (
                            $gap
                                ? "Busy period expected. Assign $gap more."
                                : 'Busy period covered.'
                        )
                        : 'No rush flagged for this hour.'
                    ?>
                </strong>

                <?= count($assigned) ?> assigned.
            </p>

            <p>
                Completed: <?= $completedCount ?> |
                Pending: <?= $pendingCount ?>
            </p>

            <?php if ($editable): ?>

                <form method="post">

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="plan">

                    <label>
                        Busy at this many entries per hour

                        <input
                            type="number"
                            min="1"
                            max="10000"
                            name="threshold"
                            value="<?= (int)$plan['entry_threshold'] ?>"
                            required
                        >
                    </label>

                    <label>
                        Staff needed when busy

                        <input
                            type="number"
                            min="1"
                            max="1000"
                            name="target"
                            value="<?= (int)$plan['busy_target'] ?>"
                            required
                        >
                    </label>

                    <label>
                        <input
                            type="checkbox"
                            name="rush"
                            <?= $plan['rush'] ? 'checked' : '' ?>
                        >
                        Expect a rush this hour
                    </label>

                    <button class="btn">Save hour plan</button>

                </form>

            <?php endif; ?>

        </section>

        <!-- ASSIGN STAFF -->

        <?php if ($editable && $available): ?>

            <section class="box">

                <h2>Assign staff</h2>

                <form method="post">

                    <?php csrf_field(); ?>

                    <input type="hidden" name="action" value="assign">

                    <label>
                        Staff member

                        <select name="staff" required>

                            <?php foreach ($available as $person): ?>

                                <option value="<?= (int)$person['user_id'] ?>">
                                    <?= sh($person['full_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>
                    </label>

                    <label>
                        Starting hour
                        <input
                            type="time"
                            name="start_time"
                            value="<?= sh($defaultStartTime) ?>"
                            required
                        >
                    </label>

                    <label>
                        Finished time
                        <input
                            type="time"
                            name="end_time"
                            value="<?= sh($defaultEndTime) ?>"
                            required
                        >
                    </label>

                    <label>
                        Duty
                        <select name="duty" required>
                            <option>Cashier</option>
                            <option>Floor assistance</option>
                            <option>Doorway assistance</option>
                        </select>
                    </label>

                    <button class="btn">
                        Assign staff
                    </button>

                </form>

            </section>

        <?php elseif ($editable): ?>

            <p>
                No active staff accounts exist. Check Accounts to add staff.
            </p>

        <?php endif; ?>

    <?php endif; ?>

    <!-- ASSIGNMENT LIST -->

    <section class="box">

        <h2>
            <?= $admin
                ? 'Assigned this hour'
                : 'Your schedule for ' . sh($date)
            ?>
        </h2>

        <p>
            Completed: <?= $completedCount ?> |
            Pending: <?= $pendingCount ?>
        </p>

        <?php if (!$assigned): ?>

            <p>No assignments yet.</p>

        <?php endif; ?>

        <?php foreach ($assigned as $row): ?>

            <div class="box">

                <p>
                    <strong><?= sh($row['full_name']) ?></strong>
                    · <?= sh($row['duty']) ?>
                    · <?= sh((new DateTimeImmutable($row['starts_at']))->format('g:i A')) ?>
                    – <?= sh((new DateTimeImmutable($row['ends_at']))->format('g:i A')) ?>
                </p>

                <!-- COMPLETED -->

                <?php if ($row['status'] === 'Completed'): ?>

                    <p>
                        <strong style="color:green;">
                            Completed
                        </strong>
                    </p>

                    <?php if ($row['completed_at']): ?>

                        <p>
                            Completed on:

                            <?= sh(
                                (new DateTimeImmutable($row['completed_at']))
                                ->format('M j, Y g:i A')
                            ) ?>
                        </p>

                    <?php endif; ?>

                    <?php if ($admin && $row['completed_by_name']): ?>

                        <p>
                            Completed by:
                            <?= sh($row['completed_by_name']) ?>
                        </p>

                    <?php endif; ?>

                <!-- PENDING -->

                <?php else: ?>

                    <p>
                        <strong style="color:#b7791f;">
                            Pending
                        </strong>
                    </p>

                    <!-- ONLY ADMIN/OWNER CAN COMPLETE AN ASSIGNMENT -->

                    <?php if ($admin): ?>

                        <form method="post">

                            <?php csrf_field(); ?>

                            <input type="hidden" name="action" value="complete">
                            <input
                                type="hidden"
                                name="starts_at"
                                value="<?= sh($row['starts_at']) ?>"
                            >
                            <input
                                type="hidden"
                                name="staff"
                                value="<?= (int)$row['user_id'] ?>"
                            >

                            <label>
                                Manual completion date/time (optional)
                                <input
                                    type="datetime-local"
                                    name="completed_at"
                                    title="Leave blank to record the current date and time automatically."
                                >
                            </label>

                            <button class="btn" type="submit">
                                Mark as Completed
                            </button>
                            <p>
                                Leave the field blank to use the automatic current time.
                            </p>

                        </form>

                    <?php else: ?>

                        <p>Awaiting Admin/Owner confirmation.</p>

                    <?php endif; ?>

                <?php endif; ?>

                <!-- ADMIN REMOVE BUTTON -->

                <?php if ($admin && $editable): ?>

                    <form method="post">

                        <?php csrf_field(); ?>

                        <input
                            type="hidden"
                            name="action"
                            value="remove"
                        >

                        <input
                            type="hidden"
                            name="staff"
                            value="<?= (int)$row['user_id'] ?>"
                        >
                        <input
                            type="hidden"
                            name="starts_at"
                            value="<?= sh($row['starts_at']) ?>"
                        >

                        <button class="btn" type="submit">
                            Remove <?= sh($row['full_name']) ?>
                        </button>

                    </form>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    </section>

</main>

</body>
</html>
