<?php
declare(strict_types=1);
$args = array_values(array_filter(array_slice($argv, 1), fn(string $a): bool => !str_starts_with($a, '--')));
$skipSearch = in_array('--skip-search', $argv, true);
$skipAnalytics = in_array('--skip-analytics', $argv, true);
$base = rtrim($args[0] ?? 'http://localhost:8000', '/');
$root = dirname(__DIR__);

define('BASE_PATH', $root);
define('APP_PATH', $root . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;

// ---------------------------------------------------------------------
// Инструменты теста (ГОТОВО)
// ---------------------------------------------------------------------

// Отправляет запрос. Возвращает ['status' => 200, 'headers' => [...], 'json' => [...], 'body' => '...'].
// Последний параметр - адрес другого сервера (для проверок «система без Redis»): по умолчанию запрос идёт на основной сервер.
function call(string $method, string $path, ?array $body = null, ?string $token = null, ?string $rawBody = null, array $extraHeaders = [], ?string $baseUrl = null): array
{
    global $base;
    $headers = ['Accept: application/json', ...$extraHeaders];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $content = $rawBody ?? ($body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
    if ($content !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '', 'ignore_errors' => true, 'timeout' => 20,
    ]]);
    $url = ($baseUrl ?? $base) . $path;
    $text = @file_get_contents($url, false, $context);
    for ($attempt = 1; $text === false && $attempt <= 2; $attempt++) {      // встроенный сервер PHP изредка обрывает соединение: пробуем ещё раз
        usleep(300_000);
        $text = @file_get_contents($url, false, $context);
    }
    if ($text === false) {
        fwrite(STDERR, "Не удалось подключиться к $url. Запущен ли сервер (php -S localhost:8000 -t public)?\n");
        exit(2);
    }
    $status = 0;
    $responseHeaders = [];
    foreach ($http_response_header as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'json' => json_decode($text, true), 'body' => $text];
}

function login(string $email, string $password = '123456', ?string $baseUrl = null): string
{
    $r = call('POST', '/api/auth/login', ['email' => $email, 'password' => $password], null, null, [], $baseUrl);
    return $r['json']['token'] ?? '';
}

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m  $name\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m  $name" . ($details !== '' ? "  ($details)" : '') . "\n";
    }
}

function expectStatus(string $name, int $expected, array $r): void
{
    check($name . ' → ' . $expected, $r['status'] === $expected, 'получен код ' . $r['status']);
}

function section(string $title): void
{
    echo "\n$title\n";
}

function rows(array $r): array
{
    return is_array($r['json']) && array_is_list($r['json']) ? $r['json'] : [];
}

// Запускает воркер, который выполняет всё, что есть в очереди, и выходит. Паузы «отправки» и повторов сокращены до нуля.
// $extraEnv - свои переменные окружения воркера (например, CLICKHOUSE_PORT=1: «воркеру недоступен ClickHouse»). Возвращает журнал воркера.
function runWorker(array $extraEnv = []): string
{
    global $root;
    $command = [PHP_BINARY, $root . '/bin/worker.php', '--until-empty'];
    $env = array_merge(getenv(), ['NOTIFY_SECONDS' => '0', 'REPORT_SECONDS' => '0', 'QUEUE_BACKOFF' => '0'], $extraEnv);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return $log;
}

// Запускает второй экземпляр приложения на свободном порту с особыми переменными окружения (ГОТОВО).
// Так проверяют, как система живёт, когда часть её компонентов недоступна: например, REDIS_PORT=1 - «Redis не отвечает» (на порту 1 никого нет).
// База данных остаётся той же, что у основного сервера. Возвращает ['process' => ..., 'base' => адрес] или null, если сервер не запустился.
function startServer(array $env): ?array
{
    global $root;
    $socket = stream_socket_server('tcp://127.0.0.1:0');                // просим систему выдать свободный порт
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public'], [0 => ['pipe', 'r'], 1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']], $pipes, $root, array_merge(getenv(), $env));
    for ($i = 0; $i < 50; $i++) {                                       // ждём до 5 секунд, пока сервер начнёт отвечать
        $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($connection !== false) {
            fclose($connection);
            return ['process' => $process, 'base' => "http://127.0.0.1:$port"];
        }
        usleep(100_000);
    }
    proc_terminate($process);
    return null;
}

function stopServer(?array $server): void
{
    if ($server !== null) {
        proc_terminate($server['process']);
        proc_close($server['process']);
    }
}

// Запускает PHP-скрипт приложения и возвращает [код завершения, вывод без цветовых кодов] (ГОТОВО).
function runScript(string $script, array $arguments = [], array $env = []): array
{
    global $root;
    $command = [PHP_BINARY, $root . '/' . $script, ...$arguments];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, array_merge(getenv(), $env));
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), (string) preg_replace('/\x1b\[[0-9;]*m/', '', $output)];
}

// Сколько задач данного типа ждёт в очереди.
function queued(string $type): int
{
    $count = 0;
    foreach (Queue::redis()->lRange('queue:default', 0, -1) as $raw) {
        if ((json_decode($raw, true)['type'] ?? '') === $type) {
            $count++;
        }
    }
    return $count;
}

// В режиме «без OpenSearch» и «без ClickHouse» запускаемые скрипты получают соответствующие переменные окружения (ГОТОВО)
$scriptEnv = ['SEARCH_ENABLED'=>$skipSearch?'0':'1', 'CLICKHOUSE_ENABLED'=>$skipAnalytics?'0':'1'];
section('33. Проверка запуска');
[$code,$smoke] = runScript('bin/smoke.php', ['--url='.$base], $scriptEnv);
check('Проверка компонентов', $code === 0, $smoke);
$db = Database::connection();
$before = $db->query('SELECT count(*) FROM bookings')->fetchColumn();
[$code,$output] = runScript('bin/init-db.php');
check('Повторная инициализация сохраняет данные', $code === 0 && str_contains($output,'данные не тронуты')
    && $db->query('SELECT count(*) FROM bookings')->fetchColumn() === $before);
[$code,$output] = runScript('bin/reset-db.php', [], $scriptEnv);
if ($code !== 0) throw new RuntimeException($output);
$admin = login('ilia@example.com');
$other = login('vera@example.com');
$organizer = login('anna@example.com');
check('Вход трёх пользователей', $admin && $other && $organizer);
section('34. Бронирование помещения');
$title = 'Репетиция театра Клевер';
$data = ['room_id'=>1,'title'=>$title,'starts_at'=>'2031-02-14T10:00','ends_at'=>'2031-02-14T11:00'];
$created = call('POST','/api/bookings',$data,$organizer);
expectStatus('Организатор создал заявку',201,$created);
$id = $created['json']['id'];
$path = "/api/bookings/$id";
check('Новая заявка принадлежит Анне', $created['json']['user_id'] === 1 && $created['json']['status'] === 'new');
expectStatus('Повторное бронирование занято',409,call('POST','/api/bookings',$data,$organizer));
expectStatus('Организатор не может подтвердить',403,call('PATCH',$path,['status'=>'confirmed'],$organizer));
$update = call('PATCH',$path,['status'=>'confirmed'],$admin);
check('Администратор подтвердил заявку', $update['status']===200 && $update['json']['status']==='confirmed');
check('Уведомление в очереди', isset($update['headers']['x-job-id']) && queued('notification')===1);
check('До запуска воркера уведомления нет', rows(call('GET','/api/notifications',token:$other))===[]);
$report = call('POST','/api/reports',[],$admin);
expectStatus('Отчёт принят',202,$report);
$reportPath = '/api/reports/'.$report['json']['id'];
check('Отчёт ждёт воркера', $report['json']['status']==='queued' && queued('report')===1);
runWorker($scriptEnv);
check('Очередь обработана', Queue::stats()['waiting']===0 && Queue::stats()['dead']===0);
$notice = rows(call('GET','/api/notifications',token:$other));
check('Вера получила уведомление', str_contains($notice[0]['message']??'', $title));
check('Автор правки не получил уведомление', rows(call('GET','/api/notifications',token:$admin))===[]);
$events = rows(call('GET','/api/events?type=booking_updated',token:$admin));
$event = $events[0] ?? [];
check('Журнал: заявка и автор', ($event['entity_id']??0)===$id && ($event['user_id']??0)===2);
check('Журнал: номер запроса', ($event['request_id']??'')===$update['headers']['x-request-id']);
$search = call('GET','/api/search?q='.rawurlencode('Клевер'),token:$admin);
check('Поиск нашёл заявку', ($search['json']['results'][0]['id']??0)===$id);
check('Движок поиска', ($search['headers']['x-search-engine']??'')===($skipSearch?'postgres':'opensearch'));
if (!$skipAnalytics && config('clickhouse')['enabled'] && ClickHouse::ping()) {
    Queue::push('events_export');
    runWorker($scriptEnv);
    $counts = ClickHouse::query("SELECT count() AS n FROM events WHERE entity_type='booking' AND entity_id={id:UInt32}", ['id'=>$id]);
    check('Создание и правка заявки в ClickHouse', (int)$counts[0]['n'] >= 2);
    $types = ClickHouse::query('SELECT type, count() AS n FROM events GROUP BY type');
    check('Аналитика по типам содержит booking_updated', in_array('booking_updated', array_column($types,'type'), true));
} else {
    echo "Проверки ClickHouse пропущены: аналитика отключена или недоступна.\n";
}
$summary = call('POST',$path.'/ai/summary',[],$admin);
check('AI видит название и статус', str_contains($summary['json']['summary']??'', $title)
    && str_contains($summary['json']['summary'],'подтверждена'));
check('Отчёт готов',call('GET',$reportPath,token:$admin)['json']['status']==='done');
$csv = call('GET',$reportPath.'/download',token:$admin);
check('Получен CSV', $csv['status']===200 && strlen($csv['body'])>50);
section('35. Отказы');
$offline = startServer(['REDIS_PORT'=>'1','SEARCH_ENABLED'=>'0','CLICKHOUSE_ENABLED'=>'0']);
if (!$offline) throw new RuntimeException('Нет тестового сервера');
try {
    $url = $offline['base'];
    $token = login('ilia@example.com','123456',$url);
    check('Вход без Redis', $token!=='');
    $r = call('GET','/api/rooms',token:$token,baseUrl:$url);
    check('Чтение без кеша', $r['status']===200 && ($r['headers']['x-cache']??'')==='BYPASS');
    $r = call('PATCH',$path,['status'=>'cancelled'],$token,baseUrl:$url);
    check('Отмена без Redis и без X-Job-Id', $r['status']===200 && !isset($r['headers']['x-job-id']));
    check('Статус сохранился в базе', $db->query('SELECT status FROM bookings WHERE id='.(int)$id)->fetchColumn()==='cancelled');
    expectStatus('Отчёт без Redis',503,call('POST','/api/reports',[],$token,baseUrl:$url));
} finally {
    stopServer($offline);
}
$offline = startServer(['OPENSEARCH_PORT'=>'1','CLICKHOUSE_PORT'=>'1','SEARCH_ENABLED'=>'1','CLICKHOUSE_ENABLED'=>'1']);
if (!$offline) throw new RuntimeException('Нет тестового сервера');
try {
    $r = call('GET','/api/search?q='.rawurlencode('Клевер'),token:$admin,baseUrl:$offline['base']);
    check('Поиск через PostgreSQL при отказе OpenSearch', $r['status']===200 && $r['json']['engine']==='postgres'
        && $r['json']['total']===1);
    $r = call('GET','/api/events',token:$admin,baseUrl:$offline['base']);
    check('Журнал доступен без ClickHouse', $r['status']===200 && count($r['json'])>0);
    [$code,$text] = runScript('bin/export-events.php', ['--all'],['CLICKHOUSE_ENABLED'=>'1','CLICKHOUSE_PORT'=>'1']);
    check('Ошибка выгрузки при отказе ClickHouse', $code!==0);
} finally {
    stopServer($offline);
}
section('36. Оптимизация');
$r = call('GET','/api/auth/me',token:$admin);
check('Вход проверяется одним SQL', ($r['headers']['x-db-queries']??'')==='1');
check('Время ответа в заголовке', preg_match('/^\d+\.\d+ ms$/',$r['headers']['x-response-time']??'')===1);
$page = '/api/rooms/1/bookings?limit=1';
$first = call('GET',$page,token:$admin);
$second = call('GET',$page.'&offset=1',token:$admin);
check('Две разные страницы', count($first['json'])===1 && count($second['json'])===1 && $first['json']!==$second['json']);
check('Общее количество заявок', (int)$first['headers']['x-total-count']===3);
check('Повтор страницы из кеша', call('GET',$page,token:$admin)['headers']['x-cache']==='HIT');
expectStatus('Некорректный лимит',422,call('GET','/api/rooms/1/bookings?limit=201',token:$admin));
expectStatus('Отрицательное смещение',422,call('GET',$page.'&offset=-1',token:$admin));
expectStatus('Помещение с заявками нельзя удалить',409,call('DELETE','/api/rooms/1',token:$admin));
$indexes = $db->query("SELECT indexname FROM pg_indexes WHERE tablename='bookings'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['bookings_title_trgm','bookings_start_id','bookings_status_start','bookings_author_id','bookings_room_status_start'] as $name) {
    check("Индекс $name",in_array($name,$indexes,true));
}
[$code,$profile] = runScript('bin/profile.php',['--url='.$base,'--n=3','--explain']);
check('Профиль и планы запросов', $code===0 && str_contains($profile,'p95') && str_contains($profile,'Execution Time'),$profile);
section('37. Дополнительные сценарии');
$free = '/api/rooms?starts_at='.$data['starts_at'].'&ends_at='.$data['ends_at'];
$r = call('GET',$free,token:$organizer);
check('После отмены помещение снова свободно', in_array(1,array_column($r['json'],'id'),true));
$again = call('POST','/api/bookings',$data,$organizer);
check('Можно забронировать освободившееся время', $again['status']===201);
check('Кеш списка обновился', (int)call('GET',$page,token:$admin)['headers']['x-total-count']===4);
expectStatus('Выход из системы',204,call('POST','/api/auth/logout',[],$organizer));
expectStatus('Старый токен отозван',401,call('GET',$path,token:$organizer));
$fresh = call('POST',$path.'/ai/summary',[],$admin);
$cached = call('POST',$path.'/ai/summary',[],$admin);
check('Резюме после отмены обновилось', str_contains($fresh['json']['summary'],'отменена'));
check('Резюме повторно из кеша', $cached['json']['cached'] && $cached['json']['summary']===$fresh['json']['summary']);
echo "\nИтого: $passed прошло, $failed не прошло\n";
exit($failed===0?0:1);
