<?php
// Серверный обработчик заявок сайта ШТРИХ ИНТЕРЬЕР для РФ-хостинга (Email + ВКонтакте + Telegram).
// Загрузите рядом с index.html и укажите "send.php" в поле PHP-обработчика в Админ-панели.

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$name    = trim(strip_tags($data['name'] ?? ''));
$phone   = trim(strip_tags($data['phone'] ?? ''));
$comment = trim(strip_tags($data['comment'] ?? ''));
$meta    = trim(strip_tags($data['meta'] ?? ''));
$source  = trim(strip_tags($data['source'] ?? 'Форма сайта'));

if ($name === '' || $phone === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Укажите имя и телефон']);
    exit;
}

// ============================================================================
// НАСТРОЙКИ КАНАЛОВ (ЗАПОЛНИТЕ НУЖНЫЕ)
// ============================================================================
$TO_EMAIL       = 'inovikova.design@yandex.ru';
$VK_GROUP_TOKEN = ''; // Токен сообщества ВК (Управление -> Работа с API -> Создать ключ с правом messages)
$VK_PEER_ID     = trim((string)($data['vkPeerId'] ?? '')); // ID пользователя или беседы ВК
$TG_BOT_TOKEN   = trim((string)($data['tgToken'] ?? ''));
$TG_CHAT_ID     = trim((string)($data['tgChatId'] ?? ''));

$text = "Новая заявка: ШТРИХ ИНТЕРЬЕР\n"
      . "-------------------------\n"
      . "Имя: {$name}\n"
      . "Телефон: {$phone}\n"
      . "Источник: {$source}\n"
      . "Комментарий: " . ($comment !== '' ? $comment : '—') . "\n"
      . "Детали расчёта:\n" . ($meta !== '' ? $meta : '—') . "\n"
      . "Дата: " . date('d.m.Y H:i:s') . "\n";

// 1. Отправка на Email
$safeName = str_replace(["\r", "\n"], ' ', $name);
$subject = '=?UTF-8?B?' . base64_encode('Новая заявка ШТРИХ ИНТЕРЬЕР: ' . $safeName) . '?=';
$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: noreply@' . ($_SERVER['HTTP_HOST'] ?? 'inovikova.com'),
];
$mailSent = @mail($TO_EMAIL, $subject, $text, implode("\r\n", $headers));
$vkSent = false;
$tgSent = false;

// 2. Отправка в личные сообщения / беседу ВКонтакте (работает в РФ без ограничений)
if ($VK_GROUP_TOKEN !== '' && $VK_PEER_ID !== '' && function_exists('curl_init')) {
    $ch = curl_init('https://api.vk.com/method/messages.send');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_POSTFIELDS => http_build_query([
            'peer_id' => $VK_PEER_ID,
            'random_id' => random_int(1, 2147483647),
            'message' => $text,
            'access_token' => $VK_GROUP_TOKEN,
            'v' => '5.199',
        ]),
    ]);
    $vkResp = @curl_exec($ch);
    $vkCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $vkSent = ($vkResp !== false && $vkCode >= 200 && $vkCode < 300);
}

// 3. Отправка в Telegram с сервера
if ($TG_BOT_TOKEN !== '' && $TG_CHAT_ID !== '' && function_exists('curl_init')) {
    $ch = curl_init('https://api.telegram.org/bot' . $TG_BOT_TOKEN . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['chat_id' => $TG_CHAT_ID, 'text' => $text]),
    ]);
    $tgResp = @curl_exec($ch);
    $tgCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $tgSent = ($tgResp !== false && $tgCode >= 200 && $tgCode < 300);
}

echo json_encode(['ok' => ($mailSent || $vkSent || $tgSent)]);
