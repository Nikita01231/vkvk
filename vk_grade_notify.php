<?php
declare(strict_types=1);

/**
 * vk_grade_notify.php — Прямая отправка уведомлений о новых оценках в ВК на PHP
 */

define('VK_COMMUNITY_TOKEN', getenv('VK_COMMUNITY_TOKEN') ?: 'vk1.a.BQYSQgo_ac7YK1N2kqfGLVnHz4cnKoyFhQ683KVak3lk693nan3zIot5Ikny5WnwZRVi9VzgI-aIKeBKeU-D4ttHN9fuZjC_4-8YOwsKqTVBtYMlAJm1K9rYrnMvt4-pcQF-LgoDk5X3CuYWbEtYTbE0XDYubcX6P8OpMXNYehA5_o_TIx47CvmdQIbKfdfvCCJ9yezMru8mrBLNhPi9HQ');
define('VK_API_VERSION', '5.199');

function vk_ensure_subscribers_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `vk_grade_subscribers` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `student_id` int(11) NOT NULL,
            `vk_user_id` bigint(20) NOT NULL,
            `active` tinyint(1) NOT NULL DEFAULT 1,
            `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_student_vk` (`student_id`, `vk_user_id`),
            KEY `idx_student_active` (`student_id`, `active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
}

function vk_link_student(PDO $pdo, int $studentId, int $vkUserId): bool
{
    if ($studentId < 1 || $vkUserId < 1) {
        return false;
    }
    vk_ensure_subscribers_table($pdo);
    $stmt = $pdo->prepare("
        INSERT INTO `vk_grade_subscribers` (`student_id`, `vk_user_id`, `active`)
        VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE `active` = 1
    ");
    return $stmt->execute([$studentId, $vkUserId]);
}

function vk_send_message(int $vkUserId, string $message, array $keyboard = []): array
{
    if ($vkUserId < 1 || VK_COMMUNITY_TOKEN === '') {
        return ['ok' => false, 'error' => 'Не задан токен сообщества ВК или vk_user_id'];
    }

    $params = [
        'user_id'      => $vkUserId,
        'random_id'    => random_int(100000, 2147483647),
        'message'      => $message,
        'access_token' => VK_COMMUNITY_TOKEN,
        'v'            => VK_API_VERSION,
    ];

    if (!empty($keyboard)) {
        $params['keyboard'] = json_encode($keyboard, JSON_UNESCAPED_UNICODE);
    }

    $url = 'https://api.vk.com/method/messages.send';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'error' => $err ?: 'Ошибка cURL'];
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($params),
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Ошибка HTTP-запроса к VK API'];
        }
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Некорректный ответ VK API'];
    }
    if (!empty($data['error'])) {
        return ['ok' => false, 'error' => $data['error']['error_msg'] ?? 'Ошибка VK API'];
    }

    return ['ok' => true, 'response' => $data['response'] ?? null];
}

function vk_notify_new_grade(PDO $pdo, array $info): int
{
    $studentId = (int)($info['student_id'] ?? 0);
    if ($studentId < 1) {
        return 0;
    }

    vk_ensure_subscribers_table($pdo);

    $stmt = $pdo->prepare("
        SELECT DISTINCT `vk_user_id`
        FROM `vk_grade_subscribers`
        WHERE `student_id` = ? AND `active` = 1
    ");
    $stmt->execute([$studentId]);
    $vkIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($vkIds)) {
        return 0;
    }

    $studentName = trim((string)($info['student_name'] ?? ('Ученик #' . $studentId)));
    $className   = trim((string)($info['class_name'] ?? ''));
    $subject     = trim((string)($info['subject'] ?? 'Предмет'));
    $gradeVal    = trim((string)($info['grade'] ?? ''));
    $attendance  = trim((string)($info['attendance'] ?? ''));
    $gradeDate   = trim((string)($info['grade_date'] ?? ''));
    $lessonNum   = (int)($info['lesson_number'] ?? 0);
    $weight      = (int)($info['weight'] ?? 1);
    $teacherName = trim((string)($info['teacher_name'] ?? ''));
    $note        = trim((string)($info['note'] ?? ''));

    $badge = $gradeVal !== '' ? $gradeVal : ($attendance !== '' ? $attendance : 'Отметка');

    $lines = [
        'Новая оценка в журнале',
        'Ученик: ' . $studentName . ($className !== '' ? " ({$className})" : ''),
        'Предмет: ' . $subject,
        'Оценка / отметка: ' . $badge,
    ];
    if ($gradeDate !== '') {
        $lines[] = 'Дата: ' . $gradeDate . ($lessonNum > 0 ? " (урок {$lessonNum})" : '');
    }
    if ($weight > 1) {
        $lines[] = 'Вес оценки: ' . $weight;
    }
    if ($teacherName !== '') {
        $lines[] = 'Учитель: ' . $teacherName;
    }
    if ($note !== '') {
        $lines[] = 'Комментарий: ' . $note;
    }

    $text = implode("\n", $lines);
    $keyboard = [
        'inline' => true,
        'buttons' => [
            [
                [
                    'action' => [
                        'type'    => 'text',
                        'label'   => 'Отключить уведомления',
                        'payload' => json_encode(['cmd' => 'vk_off', 'student_id' => $studentId], JSON_UNESCAPED_UNICODE),
                    ],
                    'color' => 'negative',
                ],
            ],
        ],
    ];

    $sent = 0;
    foreach ($vkIds as $uid) {
        $res = vk_send_message((int)$uid, $text, $keyboard);
        if (!empty($res['ok'])) {
            $sent++;
        }
    }

    return $sent;
}
