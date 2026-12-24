<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$db = App\Core\Database::connection();
$db->query('SELECT pg_advisory_lock(16019)');
try {
    $tables = $db->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
    if ($tables) {
        if (!in_array('users', $tables, true)) {
            throw new RuntimeException('В базе уже есть таблицы. Проверьте DB_NAME.');
        }
        echo "база уже создана: данные не тронуты\n";
    } else {
        $schema = file_get_contents(BASE_PATH . '/sql/schema.sql');
        $seed = file_get_contents(BASE_PATH . '/sql/seed.sql');
        if (!$schema || !$seed) throw new RuntimeException('Нет файлов SQL');
        $db->exec($schema);
        $db->exec($seed);
        echo "База создана, тестовые данные загружены.\n";
    }
} finally {
    $db->query('SELECT pg_advisory_unlock(16019)');
}
