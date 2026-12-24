<?php
// public/index.php - единая точка входа (front controller).
// Веб-сервер отправляет сюда все запросы, кроме файлов клиента из public/client/.

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');

$startedAt = hrtime(true);
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';
if (is_api_request()) {
    header_register_callback(static function () use ($startedAt): void {
        $ms = (hrtime(true) - $startedAt) / 1e6;
        header('X-Response-Time: ' . number_format($ms, 2, '.', '') . ' ms');
        if (config('debug')) header('X-DB-Queries: ' . App\Core\Database::$queries);
    });
    register_shutdown_function(static function () use ($startedAt): void {
        $ms = (hrtime(true) - $startedAt) / 1e6;
        if ($ms > config('slow_ms')) {
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            error_log(sprintf('МЕДЛЕННЫЙ ЗАПРОС %s %s: %.1f мс', $_SERVER['REQUEST_METHOD'], $path, $ms));
            App\Core\Events::log('slow_request', 'Медленный запрос', ['details'=>[
                'method'=>$_SERVER['REQUEST_METHOD'], 'path'=>parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
                'time_ms'=>round($ms, 2), 'queries'=>App\Core\Database::$queries,
            ]]);
        }
    });
}
header('X-Request-Id: ' . App\Core\Events::requestId());

// CORS: для клиента с другого адреса. Браузер перед «сложным» запросом присылает пробный запрос OPTIONS (preflight)
// и спрашивает, можно ли; отвечаем 204 с разрешающими заголовками (ГОТОВО).
if (is_api_request()) {
    send_cors_headers();
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        no_content();
    }
}

$router = new App\Core\Router();
require BASE_PATH . '/routes/web.php';

try {
    // Охранник: весь API, кроме входа, доступен только с действительным токеном.
    // Проверка стоит здесь, в одном месте, чтобы нельзя было забыть защитить новый адрес.
    if (is_api_request() && !is_public_api()) {
        require_auth();                                    // нет токена - ответ 401, дальше код не идёт
    }
    $router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
} catch (Throwable $e) {
    if (is_api_request()) {
        if ($e instanceof PDOException && in_array($e->getCode(), ['23505','23503'], true)) {
            json_error('Конфликт данных: запись уже существует или на неё есть ссылки', 409);
        }
        if ($e->getCode() === 503) {                       // база данных недоступна (см. Database::connection)
            json_error($e->getMessage(), 503);
        }
        try {
            $db = App\Core\Database::connection();
            if ($db->inTransaction()) $db->rollBack();
        } catch (Throwable $ignored) {
            // Основной ответ нужно вернуть даже при недоступной базе.
        }
        json_error(config('debug') ? $e->getMessage() : 'Внутренняя ошибка сервера', 500);
    }
    http_response_code(500);
    echo '<h1>500</h1><p>' . (config('debug') ? e($e->getMessage()) : 'Внутренняя ошибка сервера') . '</p>';
}
