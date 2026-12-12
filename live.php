
<?php
require __DIR__ . '/common.php';
require_user();
session_write_close();
require __DIR__ . '/config.php';

header('Content-Type: application/json');

$sql = "
    SELECT
        d.device_name,
        d.last_sync,
        d.reported_mode,
        d.mode_seen,
        d.alarm_armed,

        FLOOR(EXTRACT(EPOCH FROM
            (LOCALTIMESTAMP - d.mode_seen)
        ))::integer AS age,

        CASE
            WHEN d.exit_until IS NOT NULL
            THEN GREATEST(0, CEIL(EXTRACT(EPOCH FROM
                (d.exit_until - LOCALTIMESTAMP)
            ))::integer)
        END AS remaining,

        d.motion_token,
        d.motion_seen,

        FLOOR(EXTRACT(EPOCH FROM
            (LOCALTIMESTAMP - d.motion_seen)
        ))::integer AS motion_age,

        (
            SELECT inside_count
            FROM public.doorway_occupancy
            ORDER BY device_id
            LIMIT 1
        ) AS inside_count,

        FLOOR(EXTRACT(EPOCH FROM
            (LOCALTIMESTAMP - d.last_sync)
        ))::integer AS sync_age

    FROM devices d
    ORDER BY d.device_id
    LIMIT 1
";

$result = $conn->query($sql);
$data = $result->fetch(PDO::FETCH_ASSOC);

if ($data) {
    $data['online'] =
        $data['sync_age'] !== null &&
        (int)$data['sync_age'] <= 300;
}

echo json_encode($data ?: []);
