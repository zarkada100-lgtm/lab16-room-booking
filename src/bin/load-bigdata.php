<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$db = App\Core\Database::connection();
if ($db->query("SELECT count(*) FROM bookings WHERE title LIKE 'Замер %'")->fetchColumn()) {
    throw new RuntimeException('Данные уже загружены');
}
$n = max(1, (int)($argv[1] ?? 500000));
$db->exec("INSERT INTO bookings(room_id,user_id,title,status,starts_at,ends_at)
    SELECT 1 + (i % 3), CASE WHEN i % 10000 = 0 THEN 1 ELSE 3 END,
        'Замер ' || i || CASE WHEN i % 10000 = 0 THEN ' Marker19' ELSE '' END,
        CASE WHEN i % 12001 = 0 THEN 'new' WHEN i % 10000 = 0 THEN 'confirmed' ELSE 'cancelled' END,
        timestamp '2030-01-01' + i * interval '1 hour', timestamp '2030-01-01' + i * interval '1 hour' + interval '30 minutes'
    FROM generate_series(1,$n) i");
$db->exec('ANALYZE bookings');
App\Core\Cache::bump('bookings:v');
echo "Добавлено заявок: $n\n";
