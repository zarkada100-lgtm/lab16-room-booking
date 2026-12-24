<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$options = getopt('', ['url::', 'n::', 'explain']);
$base = rtrim((string) ($options['url'] ?? 'http://localhost:8000'), '/');
$n = max(3, (int) ($options['n'] ?? 20));

// ---------------------------------------------------------------------
// Инструменты (ГОТОВО)
// ---------------------------------------------------------------------

// Один запрос. Возвращает ['ms' => время в миллисекундах, 'status' => код, 'headers' => [...], 'body' => тело ответа]
function request(string $method, string $url, ?string $token, ?array $body = null): array
{
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $start = hrtime(true);
    $response = curl_exec($ch);
    $ms = (hrtime(true) - $start) / 1e6;
    if ($response === false) {
        fwrite(STDERR, "Не удалось подключиться к $url. Запущен ли сервер?\n");
        exit(2);
    }
    $head = substr($response, 0, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $parsed = [];
    foreach (explode("\n", $head) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))] = trim($value);
        }
    }
    return ['ms' => $ms, 'status' => $status, 'headers' => $parsed, 'body' => substr($response, strlen($head))];
}

// Статистика по списку времён (миллисекунды): ['avg' => среднее, 'p95' => значение, медленнее которого только 5% запросов, 'max' => самое долгое]
function stats(array $times): array
{
    sort($times);
    $n = count($times);
    return ['avg'=>array_sum($times)/$n,'p95'=>$times[min($n-1,(int)floor(0.95*$n))],'max'=>end($times)];
}

function fmt(float $ms): string
{
    return $ms >= 100 ? number_format($ms, 0, ',', '') : number_format($ms, 1, ',', '');
}

// Время ответа API
// ---------------------------------------------------------------------

$login = request('POST', $base . '/api/auth/login', null, ['email'=>'ilia@example.com','password'=>'123456']);
$token = json_decode($login['body'], true)['token'] ?? null;
if (!$token) throw new RuntimeException('Ошибка входа');
$db = App\Core\Database::connection();
echo "Сервер: $base. Запросов на сценарий: $n. Заявок: " . $db->query('SELECT count(*) FROM bookings')->fetchColumn() . "\n";
$scenarios = [
    'Проверка входа'=>'/api/auth/me',
    'Заявки помещения 1'=>'/api/rooms/1/bookings',
    'Часть названия'=>'/api/bookings?q=Marker19&limit=20',
    'По времени'=>'/api/bookings?sort=starts_at&limit=20',
    'Статус и время'=>'/api/bookings?status=confirmed&sort=starts_at&limit=20',
    'Заявки автора'=>'/api/bookings?user_id=1&limit=20',
    'Помещение и статус'=>'/api/bookings?room_id=1&status=new&sort=starts_at&limit=20',
];
echo "Сценарий | первый, мс | среднее | p95 | максимум | сервер | SQL | байт | кеш\n";

foreach ($scenarios as $label=>$path) {
    $first = request('GET', $base . $path, $token);
    if ($first['status'] !== 200 || !is_array(json_decode($first['body'], true))) throw new RuntimeException("$path: HTTP " . $first['status']);
    $times = [];
    for ($i=0; $i<$n; $i++) {
        $last = request('GET', $base . $path, $token);
        if ($last['status'] !== 200) throw new RuntimeException("Ошибка замера $path");
        $times[] = $last['ms'];
    }
    $s = stats($times);
    $h = $last['headers'];
    echo implode(' | ', [$label,fmt($first['ms']),fmt($s['avg']),fmt($s['p95']),fmt($s['max']),
        $h['x-response-time'] ?? '-', $h['x-db-queries'] ?? '-', strlen($last['body']), $h['x-cache'] ?? '-']) . "\n";
}
if (isset($options['explain'])) {
    $queries = [
        'Название'=>"title COLLATE \"und-x-icu\" ILIKE '%Marker19%' ORDER BY id LIMIT 20",
        'Время'=>'true ORDER BY starts_at,id LIMIT 20',
        'Статус'=>"status='confirmed' ORDER BY starts_at,id LIMIT 20",
        'Автор'=>'user_id=1 ORDER BY id LIMIT 20',
        'Помещение'=>"room_id=1 AND status='new' ORDER BY starts_at,id LIMIT 20",
    ];
    foreach ($queries as $name=>$filter) {
        echo "\n$name\n";
        $plan = $db->query("EXPLAIN (ANALYZE, BUFFERS) SELECT * FROM bookings WHERE $filter");
        echo implode("\n", $plan->fetchAll(PDO::FETCH_COLUMN)) . "\n";
    }
}
