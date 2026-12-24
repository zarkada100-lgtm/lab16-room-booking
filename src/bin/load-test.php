<?php
declare(strict_types=1);
// Локальная нагрузка на чтение списка помещений. Запуск из src: php bin/load-test.php
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
if (!in_array(parse_url($base, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
    throw new InvalidArgumentException('Тест только для локального сервера');
}
$login = curl_init($base . '/api/auth/login');
curl_setopt_array($login, [
    CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
    CURLOPT_POSTFIELDS=>json_encode(['email'=>'ilia@example.com','password'=>'123456']),
]);
$token = json_decode(curl_exec($login),true)['token'] ?? throw new RuntimeException('Ошибка входа');
curl_close($login);
echo "GET /api/rooms | одновременных | 200 | ошибок | среднее, мс | p95, мс | запросов/с\n";
foreach ([1,10,50,100,200] as $n) {
    $multi = curl_multi_init();
    $handles = [];
    for ($i=0; $i<$n; $i++) {
        $ch = curl_init($base . '/api/rooms');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],
            CURLOPT_TIMEOUT=>30, CURLOPT_CONNECTTIMEOUT=>15,
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[] = $ch;
    }
    $start = hrtime(true);
    do {
        $result = curl_multi_exec($multi, $running);
        if ($result !== CURLM_OK) throw new RuntimeException('Ошибка curl_multi');
        if ($running) curl_multi_select($multi, 0.05);
    } while ($running);
    $duration = (hrtime(true)-$start)/1e9;
    $times = [];
    foreach ($handles as $ch) {
        if (curl_getinfo($ch,CURLINFO_HTTP_CODE) === 200 && is_array(json_decode(curl_multi_getcontent($ch),true))) {
            $times[] = curl_getinfo($ch,CURLINFO_TOTAL_TIME)*1000;
        }
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
    curl_multi_close($multi);
    sort($times);
    $ok = count($times);
    printf("Помещения | %d | %d | %d | %.1f | %.1f | %.1f\n",$n,$ok,$n-$ok,
        array_sum($times)/max(1,$ok),$times[(int)floor(0.95*$ok)]??0,$ok/$duration);
}

