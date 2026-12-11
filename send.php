<?php
// Серверный обработчик заявок сайта ШТРИХ ИНТЕРЬЕР для РФ-хостинга (Timeweb, Beget, REG.RU и др.).
// Поддерживает прямую отправку на Яндекс.Почту / Mail.ru (через SMTP или PHP mail), Telegram, ВКонтакте и CRM.
// ВАЖНО: Все пароли и токены хранятся ТОЛЬКО здесь или в config.secret.php (никогда не в index.html).

declare(strict_types=1);

// ============================================================================
// 1. НАСТРОЙКИ ПОЧТЫ И КАНАЛОВ (ЗАПОЛНИТЕ ЗДЕСЬ ИЛИ В config.secret.php)
// ============================================================================
$TO_EMAIL           = 'inovikova.design@yandex.ru'; // Куда доставлять заявки (Яндекс / Mail.ru / любая почта)
$FROM_EMAIL         = '';                           // Обратный адрес (при SMTP обычно равен $SMTP_USER)

// Прямой SMTP для Яндекс.Почты и Mail.ru (надёжнее, чем PHP mail(), письма не попадают в спам):
// - Для Яндекс.Почты: host = 'ssl://smtp.yandex.ru', port = 465, пароль = пароль приложения Яндекса
// - Для Mail.ru:      host = 'ssl://smtp.mail.ru',   port = 465, пароль = пароль для внешнего приложения
$SMTP_HOST          = '';                           // Например: 'ssl://smtp.yandex.ru' или 'ssl://smtp.mail.ru'
$SMTP_PORT          = 465;                          // 465 (SSL) или 587 (STARTTLS)
$SMTP_USER          = '';                           // Полный email отправителя, например: 'inovikova.design@yandex.ru'
$SMTP_PASS          = '';                           // Пароль приложения (НЕ основной пароль от почты!)

$VK_GROUP_TOKEN     = '';                           // Опционально: токен сообщества ВК (право messages)
$VK_PEER_ID         = '';                           // Опционально: числовой ID получателя или беседы ВК
$TG_BOT_TOKEN       = '';                           // Опционально: токен Telegram-бота от @BotFather
$TG_CHAT_ID         = '';                           // Опционально: Chat ID получателя или группы в Telegram
$SERVER_WEBHOOK_URL = '';                           // Опционально: серверная отправка в CRM (Битрикс24, amoCRM, Albato)
$ENABLE_SERVER_LOG  = true;                         // Резервный журнал на сервере в data/leads.jsonl

// Для запросов с других доменов (например, Tilda / Platforma LP -> ваш send.php):
// $ALLOWED_ORIGINS = ['https://ваш-сайт.tilda.ws', 'https://ваш-домен.ru'];
$ALLOWED_ORIGINS = [];

// Подключаем отдельный файл секретов (его удобно сгенерировать в Админке -> «Заявки и Почта»)
$secretConfig = __DIR__ . '/config.secret.php';
if (is_file($secretConfig)) {
    require $secretConfig;
}

// ============================================================================
// 2. ЗАГОЛОВКИ, CORS И ДИАГНОСТИКА (?check=1)
// ============================================================================
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $ALLOWED_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Accept');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function list_configured_channels(
    string $toEmail,
    string $smtpHost,
    string $smtpUser,
    string $smtpPass,
    string $vkToken,
    string $vkPeer,
    string $tgToken,
    string $tgChat,
    string $webhookUrl
): array {
    $list = [];
    if (trim($toEmail) !== '' && filter_var(trim($toEmail), FILTER_VALIDATE_EMAIL)) {
        if (trim($smtpHost) !== '' && trim($smtpUser) !== '' && trim($smtpPass) !== '') {
            $list[] = 'email(smtp)';
        } else {
            $list[] = 'email(mail)';
        }
    }
    if (trim($vkToken) !== '' && trim($vkPeer) !== '') {
        $list[] = 'vk';
    }
    if (trim($tgToken) !== '' && trim($tgChat) !== '') {
        $list[] = 'telegram';
    }
    if (trim($webhookUrl) !== '') {
        $list[] = 'webhook';
    }
    return $list;
}

// Безопасная диагностика сервера без раскрытия паролей, токенов и email
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['check'])) {
    $dataDir = __DIR__ . DIRECTORY_SEPARATOR . 'data';
    if (!is_dir($dataDir)) {
        @mkdir($dataDir, 0750, true);
    }
    $configured = list_configured_channels(
        (string)$TO_EMAIL,
        (string)$SMTP_HOST,
        (string)$SMTP_USER,
        (string)$SMTP_PASS,
        (string)$VK_GROUP_TOKEN,
        (string)$VK_PEER_ID,
        (string)$TG_BOT_TOKEN,
        (string)$TG_CHAT_ID,
        (string)$SERVER_WEBHOOK_URL
    );
    echo json_encode([
        'ok'              => true,
        'php'             => PHP_VERSION,
        'curl'            => function_exists('curl_init'),
        'openssl'         => extension_loaded('openssl'),
        'allow_url_fopen' => (bool)ini_get('allow_url_fopen'),
        'mail'            => function_exists('mail'),
        'data_writable'   => is_dir($dataDir) && is_writable($dataDir),
        'configured'      => $configured,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================================
// 3. ОГРАНИЧЕНИЕ ЧАСТОТЫ ЗАПРОСОВ (RATE LIMITING ПО IP)
// ============================================================================
function get_client_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if (isset($_SERVER['HTTP_X_REAL_IP']) && filter_var($_SERVER['HTTP_X_REAL_IP'], FILTER_VALIDATE_IP)) {
        $ip = $_SERVER['HTTP_X_REAL_IP'];
    }
    return $ip;
}

function check_rate_limit(string $ip, int $windowSec = 600, int $maxHits = 5, int $cooldownSec = 10): array {
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'shtrih_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'rl';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return ['allowed' => true];
    }

    $file = $dir . DIRECTORY_SEPARATOR . hash('sha256', $ip) . '.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return ['allowed' => true];
    }

    $now = time();
    $allowed = true;
    $reason = '';

    if (flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $hits = json_decode($raw ?: '[]', true);
        if (!is_array($hits)) {
            $hits = [];
        }
        $hits = array_values(array_filter($hits, static function ($ts) use ($now, $windowSec) {
            return is_int($ts) && ($now - $ts) < $windowSec;
        }));

        if (!empty($hits)) {
            $last = end($hits);
            if (($now - $last) < $cooldownSec) {
                $allowed = false;
                $reason = 'Слишком частая отправка. Подождите 10 секунд и попробуйте снова.';
            } elseif (count($hits) >= $maxHits) {
                $allowed = false;
                $reason = 'Превышен лимит заявок с одного адреса. Пожалуйста, свяжитесь с нами по телефону.';
            }
        }

        if ($allowed) {
            $hits[] = $now;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($hits));
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);

    return ['allowed' => $allowed, 'reason' => $reason];
}

function safe_substr(string $str, int $maxLen): string {
    if (function_exists('mb_substr')) {
        return mb_substr($str, 0, $maxLen, 'UTF-8');
    }
    return substr($str, 0, $maxLen);
}

// ============================================================================
// 4. ВСТРОЕННЫЙ SMTP-КЛИЕНТ (ДЛЯ ЯНДЕКС.ПОЧТЫ И MAIL.RU БЕЗ БИБЛИОТЕК)
// ============================================================================
function smtp_read_response($fp): string {
    $data = '';
    while ($line = @fgets($fp, 515)) {
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function smtp_command($fp, string $cmd, array $expectedCodes): bool {
    if ($cmd !== '') {
        fwrite($fp, $cmd . "\r\n");
    }
    $resp = smtp_read_response($fp);
    $code = (int)substr($resp, 0, 3);
    return in_array($code, $expectedCodes, true);
}

function send_smtp_mail(
    string $host,
    int $port,
    string $user,
    string $pass,
    string $fromEmail,
    string $toEmail,
    string $subjectUtf8,
    string $bodyText
): bool {
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ],
    ]);
    $fp = @stream_socket_client($host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return false;
    }
    stream_set_timeout($fp, 10);

    $ok = false;
    if (smtp_command($fp, '', [220])) {
        $heloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        if (smtp_command($fp, 'EHLO ' . $heloHost, [250])) {
            if ($port === 587 && stripos($host, 'ssl://') === false && stripos($host, 'tls://') === false) {
                if (smtp_command($fp, 'STARTTLS', [220])) {
                    @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                    smtp_command($fp, 'EHLO ' . $heloHost, [250]);
                }
            }
            if (
                smtp_command($fp, 'AUTH LOGIN', [334]) &&
                smtp_command($fp, base64_encode($user), [334]) &&
                smtp_command($fp, base64_encode($pass), [235]) &&
                smtp_command($fp, 'MAIL FROM:<' . $fromEmail . '>', [250]) &&
                smtp_command($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251]) &&
                smtp_command($fp, 'DATA', [354])
            ) {
                $encodedSubj = '=?UTF-8?B?' . base64_encode($subjectUtf8) . '?=';
                $encodedFromName = '=?UTF-8?B?' . base64_encode('ШТРИХ ИНТЕРЬЕР') . '?=';
                $msgId = '<' . bin2hex(random_bytes(8)) . '@' . $heloHost . '>';
                $headers = [
                    'Date: ' . date('r'),
                    'Message-ID: ' . $msgId,
                    'From: ' . $encodedFromName . ' <' . $fromEmail . '>',
                    'To: <' . $toEmail . '>',
                    'Subject: ' . $encodedSubj,
                    'MIME-Version: 1.0',
                    'Content-Type: text/plain; charset=UTF-8',
                    'Content-Transfer-Encoding: 8bit',
                ];
                // Экранируем ведущую точку согласно RFC 5321
                $safeBody = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $bodyText));
                $safeBody = str_replace("\n", "\r\n", $safeBody);
                $payload = implode("\r\n", $headers) . "\r\n\r\n" . $safeBody . "\r\n.";
                if (smtp_command($fp, $payload, [250])) {
                    $ok = true;
                }
            }
        }
        @fwrite($fp, "QUIT\r\n");
    }
    @fclose($fp);
    return $ok;
}

// Универсальный HTTP POST (cURL с fallback на stream context)
function http_post_request(string $url, string $body, array $headers = [], int $timeout = 8): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
        ]);
        $resp = @curl_exec($ch);
        $err  = curl_errno($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['ok' => ($err === 0 && $resp !== false && $code >= 200 && $code < 300), 'code' => $code, 'body' => $resp];
    }

    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", $headers),
                'content'       => $body,
                'timeout'       => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
        return ['ok' => ($resp !== false && $code >= 200 && $code < 300), 'code' => $code, 'body' => $resp];
    }

    return ['ok' => false, 'code' => 0, 'body' => false];
}

$rl = check_rate_limit(get_client_ip());
if (!$rl['allowed']) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => $rl['reason']], JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================================
// 5. ЧТЕНИЕ, ВАЛИДАЦИЯ ДАННЫХ И АНТИСПАМ
// ============================================================================
$raw = file_get_contents('php://input');
if ($raw !== false && strlen($raw) > 32768) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Слишком большой запрос'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

$honeypot = trim((string)($data['website'] ?? $data['_hp'] ?? ''));
if ($honeypot !== '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Запрос отклонён системой защиты от спама'], JSON_UNESCAPED_UNICODE);
    exit;
}

$renderedAt = isset($data['formRenderedAt']) ? (int)$data['formRenderedAt'] : 0;
if ($renderedAt > 0) {
    $nowMs = (int)round(microtime(true) * 1000);
    if (($nowMs - $renderedAt) < 1500) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Форма отправлена слишком быстро. Попробуйте ещё раз.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$consent = $data['consent'] ?? null;
if ($consent === false || $consent === 'false' || $consent === '0' || $consent === 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Необходимо согласие на обработку персональных данных (152-ФЗ)'], JSON_UNESCAPED_UNICODE);
    exit;
}

$name    = safe_substr(trim(strip_tags((string)($data['name'] ?? ''))), 120);
$phone   = safe_substr(trim(strip_tags((string)($data['phone'] ?? ''))), 40);
$comment = safe_substr(trim(strip_tags((string)($data['comment'] ?? ''))), 1500);
$meta    = safe_substr(trim(strip_tags((string)($data['meta'] ?? ''))), 2000);
$source  = safe_substr(trim(strip_tags((string)($data['source'] ?? 'Форма сайта'))), 200);
$page    = safe_substr(trim(strip_tags((string)($data['page'] ?? ''))), 400);

$phoneDigits = preg_replace('/\D+/', '', $phone);
if ($name === '' || strlen($phoneDigits) < 10) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Укажите имя и корректный номер телефона (минимум 10 цифр)'], JSON_UNESCAPED_UNICODE);
    exit;
}

$text = "Новая заявка: ШТРИХ ИНТЕРЬЕР\n"
      . "-------------------------\n"
      . "Имя: {$name}\n"
      . "Телефон: {$phone}\n"
      . "Источник: {$source}\n"
      . "Комментарий: " . ($comment !== '' ? $comment : '—') . "\n"
      . "Детали расчёта:\n" . ($meta !== '' ? $meta : '—') . "\n"
      . ($page !== '' ? "Страница: {$page}\n" : '')
      . "Дата: " . date('d.m.Y H:i:s') . "\n";

// ============================================================================
// 6. ОТПРАВКА ПО КАНАЛАМ С ПРОВЕРКОЙ ОТВЕТА
// ============================================================================
$configured = list_configured_channels(
    (string)$TO_EMAIL,
    (string)$SMTP_HOST,
    (string)$SMTP_USER,
    (string)$SMTP_PASS,
    (string)$VK_GROUP_TOKEN,
    (string)$VK_PEER_ID,
    (string)$TG_BOT_TOKEN,
    (string)$TG_CHAT_ID,
    (string)$SERVER_WEBHOOK_URL
);
$delivered = [];
$failed    = [];

// 6.1 Email (SMTP Яндекс/Mail.ru приоритетно -> fallback на PHP mail)
$toEmail = trim((string)$TO_EMAIL);
if ($toEmail !== '' && filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
    $safeName = str_replace(["\r", "\n"], ' ', $name);
    $subjPlain = 'Новая заявка ШТРИХ ИНТЕРЬЕР: ' . $safeName;
    $mailDelivered = false;

    $smtpHost = trim((string)$SMTP_HOST);
    $smtpUser = trim((string)$SMTP_USER);
    $smtpPass = (string)$SMTP_PASS;

    if ($smtpHost !== '' && $smtpUser !== '' && $smtpPass !== '') {
        $smtpFrom = (trim((string)$FROM_EMAIL) !== '' && filter_var(trim((string)$FROM_EMAIL), FILTER_VALIDATE_EMAIL))
            ? trim((string)$FROM_EMAIL)
            : $smtpUser;
        $mailDelivered = send_smtp_mail($smtpHost, (int)$SMTP_PORT, $smtpUser, $smtpPass, $smtpFrom, $toEmail, $subjPlain, $text);
    }

    if (!$mailDelivered && function_exists('mail')) {
        $fromAddr = trim((string)$FROM_EMAIL);
        if ($fromAddr === '' || !filter_var($fromAddr, FILTER_VALIDATE_EMAIL)) {
            $serverHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'inovikova.com'));
            if ($serverHost === '' || strpos($serverHost, '.') === false) {
                $serverHost = 'inovikova.com';
            }
            $fromAddr = 'noreply@' . $serverHost;
        }
        $subject = '=?UTF-8?B?' . base64_encode($subjPlain) . '?=';
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . $fromAddr,
        ];
        $mailDelivered = @mail($toEmail, $subject, $text, implode("\r\n", $headers));
    }

    if ($mailDelivered) {
        $delivered[] = 'email';
    } else {
        $failed[] = 'email';
    }
}

// 6.2 ВКонтакте (messages.send)
$vkToken = trim((string)$VK_GROUP_TOKEN);
$vkPeer  = trim((string)$VK_PEER_ID);
if ($vkToken !== '' && $vkPeer !== '') {
    $res = http_post_request(
        'https://api.vk.com/method/messages.send',
        http_build_query([
            'peer_id'      => $vkPeer,
            'random_id'    => random_int(1, 2147483647),
            'message'      => $text,
            'access_token' => $vkToken,
            'v'            => '5.199',
        ]),
        ['Content-Type: application/x-www-form-urlencoded']
    );
    $vkJson = is_string($res['body']) ? json_decode($res['body'], true) : null;
    if ($res['ok'] && is_array($vkJson) && isset($vkJson['response']) && !isset($vkJson['error'])) {
        $delivered[] = 'vk';
    } else {
        $failed[] = 'vk';
    }
}

// 6.3 Telegram (Bot API sendMessage)
$tgToken = trim((string)$TG_BOT_TOKEN);
$tgChat  = trim((string)$TG_CHAT_ID);
if ($tgToken !== '' && $tgChat !== '') {
    $res = http_post_request(
        'https://api.telegram.org/bot' . $tgToken . '/sendMessage',
        (string)json_encode(['chat_id' => $tgChat, 'text' => $text], JSON_UNESCAPED_UNICODE),
        ['Content-Type: application/json']
    );
    $tgJson = is_string($res['body']) ? json_decode($res['body'], true) : null;
    if ($res['ok'] && is_array($tgJson) && !empty($tgJson['ok'])) {
        $delivered[] = 'telegram';
    } else {
        $failed[] = 'telegram';
    }
}

// 6.4 Серверный Webhook (Битрикс24 / amoCRM / Albato)
$whUrl = trim((string)$SERVER_WEBHOOK_URL);
if ($whUrl !== '') {
    if (strpos($whUrl, 'crm.lead.add') !== false) {
        $whBody = http_build_query([
            'fields[TITLE]'                 => 'Заявка с сайта: ' . $name,
            'fields[NAME]'                  => $name,
            'fields[PHONE][0][VALUE]'       => $phone,
            'fields[PHONE][0][VALUE_TYPE]'  => 'WORK',
            'fields[COMMENTS]'              => trim($comment . ' | ' . $meta . ' (' . $source . ')'),
        ]);
        $whRes = http_post_request($whUrl, $whBody, ['Content-Type: application/x-www-form-urlencoded']);
    } else {
        $whBody = (string)json_encode([
            'date'    => date('c'),
            'source'  => $source,
            'name'    => $name,
            'phone'   => $phone,
            'comment' => $comment,
            'meta'    => $meta,
            'page'    => $page,
        ], JSON_UNESCAPED_UNICODE);
        $whRes = http_post_request($whUrl, $whBody, ['Content-Type: application/json']);
    }
    if ($whRes['ok']) {
        $delivered[] = 'webhook';
    } else {
        $failed[] = 'webhook';
    }
}

// 6.5 Резервный журнал на сервере
if ($ENABLE_SERVER_LOG) {
    $dataDir = __DIR__ . DIRECTORY_SEPARATOR . 'data';
    if (!is_dir($dataDir)) {
        @mkdir($dataDir, 0750, true);
    }
    $htaccessPath = $dataDir . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_dir($dataDir) && !is_file($htaccessPath)) {
        @file_put_contents($htaccessPath, "Require all denied\nDeny from all\n");
    }
    if (is_dir($dataDir) && is_writable($dataDir)) {
        $logRow = json_encode([
            'date'      => date('c'),
            'source'    => $source,
            'name'      => $name,
            'phone'     => $phone,
            'comment'   => $comment,
            'meta'      => $meta,
            'page'      => $page,
            'delivered' => $delivered,
            'failed'    => $failed,
        ], JSON_UNESCAPED_UNICODE) . "\n";
        @file_put_contents($dataDir . DIRECTORY_SEPARATOR . 'leads.jsonl', $logRow, FILE_APPEND | LOCK_EX);
    }
}

if (empty($configured)) {
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'На сервере не настроен ни один канал доставки заявок (проверьте send.php или config.secret.php).',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($delivered)) {
    http_response_code(502);
    echo json_encode([
        'ok'     => false,
        'error'  => 'Не удалось доставить заявку. Пожалуйста, позвоните нам или напишите в Telegram.',
        'failed' => $failed,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok'        => true,
    'delivered' => $delivered,
    'failed'    => $failed,
], JSON_UNESCAPED_UNICODE);
