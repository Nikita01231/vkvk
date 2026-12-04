<?php
declare(strict_types=1);

/**
 * vk_callback.php — Приём Callback API от сообщества ВК на PHP
 */

require_once __DIR__ . '/vk_grade_notify.php';

define('VK_CONFIRMATION_CODE', getenv('VK_CONFIRMATION_CODE') ?: 'КОД_ПОДТВЕРЖДЕНИЯ_ВК');
define('VK_CALLBACK_SECRET', getenv('VK_CALLBACK_SECRET') ?: '');

$rawBody = (string)file_get_contents('php://input');
$event = json_decode($rawBody, true);

if (!is_array($event) || empty($event['type'])) {
    http_response_code(400);
    echo 'bad request';
    exit;
}

if (VK_CALLBACK_SECRET !== '' && ($event['secret'] ?? '') !== VK_CALLBACK_SECRET) {
    http_response_code(403);
    echo 'forbidden';
    exit;
}

if ($event['type'] === 'confirmation') {
    header('Content-Type: text/plain; charset=utf-8');
    echo VK_CONFIRMATION_CODE;
    exit;
}

header('Content-Type: text/plain; charset=utf-8');

if ($event['type'] === 'message_new') {
    $msg = $event['object']['message'] ?? $event['object'] ?? [];
    $vkUserId = (int)($msg['from_id'] ?? 0);
    $text = trim((string)($msg['text'] ?? ''));
    $payloadRaw = (string)($msg['payload'] ?? '');

    if ($vkUserId > 0) {
        try {
            $pdo = new PDO(
                'mysql:host=localhost;dbname=ediard_obrazovanie;charset=utf8mb4',
                'ediard_obrazovanie',
                'yfkEsQ3RD',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]
            );
            vk_ensure_subscribers_table($pdo);

            $payload = json_decode($payloadRaw, true);
            if (is_array($payload) && ($payload['cmd'] ?? '') === 'vk_off' && !empty($payload['student_id'])) {
                $sid = (int)$payload['student_id'];
                $upd = $pdo->prepare("UPDATE `vk_grade_subscribers` SET `active` = 0 WHERE `vk_user_id` = ? AND `student_id` = ?");
                $upd->execute([$vkUserId, $sid]);
                vk_send_message($vkUserId, "Уведомления по ученику #{$sid} отключены.");
            } elseif (preg_match('/^(?:\/start|начать|привет|меню)$/iu', $text)) {
                $kb = [
                    'one_time' => false,
                    'buttons' => [
                        [
                            [
                                'action' => ['type' => 'text', 'label' => 'Мой статус'],
                                'color'  => 'primary',
                            ],
                            [
                                'action' => ['type' => 'text', 'label' => 'Включить уведомления'],
                                'color'  => 'positive',
                            ],
                        ],
                        [
                            [
                                'action' => ['type' => 'text', 'label' => 'Отключить уведомления'],
                                'color'  => 'negative',
                            ],
                        ],
                    ],
                ];
                vk_send_message(
                    $vkUserId,
                    "Авторизация в системе оценок АИС ОБРАЗОВАНИЕ через ВК:\n" .
                    "Отправьте числовой ID ученика (например: 12), чтобы получать уведомления о новых оценках.",
                    $kb
                );
            } elseif (preg_match('/^(\d+)$/', $text, $m)) {
                $studentId = (int)$m[1];
                $studentName = 'Ученик #' . $studentId;
                try {
                    $st = $pdo->prepare("SELECT `full_name` FROM `students` WHERE `id` = ? LIMIT 1");
                    $st->execute([$studentId]);
                    if ($row = $st->fetch()) {
                        if (!empty($row['full_name'])) {
                            $studentName = (string)$row['full_name'];
                        }
                    }
                } catch (Throwable $e) {}

                vk_link_student($pdo, $studentId, $vkUserId);
                vk_send_message($vkUserId, "Авторизация выполнена. Подключены уведомления о новых оценках для: {$studentName} (ID #{$studentId}).");
            } elseif (mb_strtolower($text) === 'мой статус' || mb_strtolower($text) === 'статус') {
                $q = $pdo->prepare("SELECT `student_id`, `active` FROM `vk_grade_subscribers` WHERE `vk_user_id` = ?");
                $q->execute([$vkUserId]);
                $rows = $q->fetchAll();
                if (empty($rows)) {
                    vk_send_message($vkUserId, "Вы ещё не привязали ученика. Отправьте ID ученика (например: 12).");
                } else {
                    $out = ["Ваши привязки в ВК:"];
                    foreach ($rows as $r) {
                        $stTxt = ((int)$r['active'] === 1) ? 'активны' : 'отключены';
                        $out[] = "Ученик #" . (int)$r['student_id'] . " — {$stTxt}";
                    }
                    vk_send_message($vkUserId, implode("\n", $out));
                }
            } elseif (mb_strtolower($text) === 'отключить уведомления' || mb_strtolower($text) === 'стоп') {
                $upd = $pdo->prepare("UPDATE `vk_grade_subscribers` SET `active` = 0 WHERE `vk_user_id` = ?");
                $upd->execute([$vkUserId]);
                vk_send_message($vkUserId, "Все уведомления об оценках в ВК отключены.");
            } elseif (mb_strtolower($text) === 'включить уведомления' || mb_strtolower($text) === 'старт') {
                $upd = $pdo->prepare("UPDATE `vk_grade_subscribers` SET `active` = 1 WHERE `vk_user_id` = ?");
                $upd->execute([$vkUserId]);
                vk_send_message($vkUserId, "Уведомления об оценках в ВК снова включены.");
            } else {
                vk_send_message($vkUserId, "Чтобы привязать аккаунт, отправьте числовой ID ученика (например: 12) или нажмите «Мой статус».");
            }
        } catch (Throwable $e) {
        }
    }
}

echo 'ok';
