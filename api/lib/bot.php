<?php
declare(strict_types=1);

// Логика бота заявок: карточка заявки с кнопками статусов, заметки ответом на заявку,
// команды /new /leads /lead_N /stats /metrika /export, ежедневный отчёт. Повторяет server/bot.mjs.

const LL_STATUS_MARK = ['new' => '🆕', 'in_progress' => '🔧', 'estimate' => '📐', 'contract' => '✅', 'rejected' => '✖️', 'spam' => '🚫'];

function ll_esc($s): string
{
    return htmlspecialchars((string) $s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Ячейку, которая начинается с = + - @, Excel считает формулой: экранируем апострофом
function ll_csv_cell($value): string
{
    $t = (string) ($value ?? '');
    if (preg_match('/^[=+@\t\r-]/', $t)) $t = "'" . $t;
    return '"' . str_replace('"', '""', $t) . '"';
}

function ll_pct(int $a, int $b): string
{
    return $b ? round($a / $b * 100) . '%' : '0%';
}

function ll_fmt_time(string $iso): string
{
    $tz = new DateTimeZone((string) ll_config()['timezone']);
    return (new DateTimeImmutable($iso))->setTimezone($tz)->format('d.m.Y, H:i');
}

function ll_contact_link(string $contact): string
{
    $digits = preg_replace('/\D/', '', $contact) ?? '';
    if (preg_match('/^[+\d\s()-]+$/u', $contact) && strlen($digits) >= 10) {
        $phone = strlen($digits) === 11 && $digits[0] === '8' ? '7' . substr($digits, 1) : (strlen($digits) === 10 ? '7' . $digits : $digits);
        return '<a href="tel:+' . $phone . '">' . ll_esc($contact) . '</a>';
    }
    $nick = preg_replace(['~^https?://t\.me/~', '/^@/'], '', $contact) ?? '';
    return '<a href="https://t.me/' . ll_esc($nick) . '">@' . ll_esc($nick) . '</a>';
}

function ll_lead_text(array $lead): string
{
    $lines = [
        ($lead['timing'] === 'urgent' ? '🔥 <b>Срочно</b> · ' : '') . (LL_STATUS_MARK[$lead['status']] ?? '') . ' <b>Заявка №' . $lead['id'] . '</b> · ' . ll_esc(LL_STATUSES[$lead['status']] ?? $lead['status']),
        '',
    ];
    if ($lead['name'] !== '') $lines[] = '<b>Имя:</b> ' . ll_esc($lead['name']);
    $lines[] = '<b>Контакт:</b> ' . ll_contact_link($lead['contact']);
    $lines[] = '<b>Объект:</b> ' . ll_esc(LL_SEGMENTS[$lead['segment']] ?? $lead['segment']);
    if ($lead['zones'] !== '') $lines[] = '<b>Что подсветить:</b> ' . ll_esc(implode(', ', array_map(fn($z) => LL_ZONES[$z] ?? $z, explode(',', $lead['zones']))));
    if ($lead['timing'] !== '') $lines[] = '<b>Когда:</b> ' . ll_esc(LL_TIMINGS[$lead['timing']] ?? $lead['timing']);
    if ($lead['comment'] !== '') $lines[] = '<b>Комментарий:</b> ' . ll_esc($lead['comment']);
    $lines[] = '<b>Фото:</b> ' . ($lead['photos'] ? $lead['photos'] . ' шт., ниже' : 'нет');
    $lines[] = '<b>Источник:</b> ' . ll_esc($lead['source']) . ($lead['utm_campaign'] !== '' ? ', кампания ' . ll_esc($lead['utm_campaign']) : '');
    $lines[] = '<b>Время:</b> ' . ll_fmt_time($lead['created_at']);
    if ($lead['manager'] !== '') $lines[] = '<b>Менеджер:</b> ' . ll_esc($lead['manager']);
    if ($lead['ym_client_id'] !== '') $lines[] = '<b>ClientID Метрики:</b> <code>' . ll_esc($lead['ym_client_id']) . '</code>';
    $lines[] = '';
    $lines[] = '<i>Ответьте на это сообщение, чтобы оставить заметку к заявке.</i>';
    return implode("\n", $lines);
}

function ll_keyboard(array $lead): array
{
    $btn = fn(string $status, string $text) => ['text' => $lead['status'] === $status ? "• $text" : $text, 'callback_data' => "st:{$lead['id']}:$status"];
    return ['inline_keyboard' => [
        [$btn('in_progress', 'Взять в работу'), $btn('estimate', 'Смета отправлена')],
        [$btn('contract', 'Договор'), $btn('rejected', 'Отказ'), $btn('spam', 'Спам')],
    ]];
}

// Отправляет заявку всем получателям: каждому админу бота в личку и в чат chat_id, если он задан.
// Кому уже ушло, повторно не шлёт. Кому не ушло, дошлёт плановое задание (в течение суток).
function ll_notify_lead(int $id): bool
{
    $recipients = ll_recipients();
    if (!$recipients) { ll_log("Заявка $id сохранена, но получателей нет: задайте admin_ids или chat_id в config.php"); return false; }
    if (!ll_claim_for_sending($id)) return false;
    $lead = ll_get_lead($id);
    $sent = [];
    foreach (ll_lead_messages($id) as $m) $sent[(string) $m['chat_id']] = true;
    $missing = 0;
    foreach ($recipients as $chatId) {
        if (isset($sent[$chatId])) continue;
        if (!empty($GLOBALS['ll_telegram_down'])) { $missing++; continue; }
        try {
            $message = tg_send_message($chatId, ll_lead_text($lead), ['reply_markup' => ll_keyboard($lead)]);
        } catch (Throwable $e) {
            $code = (int) $e->getCode();
            ll_log("Заявка $id не отправлена в чат $chatId: " . $e->getMessage());
            if ($code === 0) $GLOBALS['ll_telegram_down'] = true; // Telegram не отвечает: остальным попробуем позже
            // Сеть, лимит и сбои Telegram повторяем. 403 (админ не нажал «Запустить» в боте) и прочие отказы не повторяем.
            if ($code === 0 || $code === 429 || $code >= 500) $missing++;
            continue;
        }
        ll_add_lead_message($id, $chatId, (int) $message['message_id']);
        if ($lead['photos']) ll_send_lead_photos($id, $chatId, (int) $message['message_id'], 0);
    }
    $dayOld = strtotime($lead['created_at']) < time() - 86400;
    if ($missing === 0 || $dayOld) {
        ll_query('UPDATE leads SET tg_notified = 1 WHERE id = ?', [$id]);
        if ($missing) ll_log("Заявка $id: $missing получателей так и не получили её за сутки");
    } else {
        ll_release_claim($id);
    }
    return $missing === 0;
}

// Фото идут отдельным сообщением ответом на карточку. Если не ушли, плановое задание повторит (до 12 раз, около часа).
function ll_send_lead_photos(int $id, string $chatId, int $messageId, int $tries): void
{
    $key = "photos_pending:$id:$chatId";
    try {
        tg_send_photos($chatId, ll_photo_files($id), $messageId);
        ll_query('DELETE FROM kv WHERE key = ?', [$key]);
    } catch (Throwable $e) {
        $tries++;
        ll_log("Фото к заявке $id для чата $chatId не отправлены (попытка $tries): " . $e->getMessage());
        if ($tries < 12) ll_kv_set($key, "$chatId|$messageId|$tries");
        else ll_query('DELETE FROM kv WHERE key = ?', [$key]);
    }
}

// Досылает то, что не ушло в Telegram (минута форы, чтобы не пересечься с самой формой)
function ll_flush_pending(): void
{
    if (!ll_recipients()) return;
    $cutoff = (new DateTimeImmutable('-1 minute', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    ll_query("UPDATE leads SET tg_notified = 0 WHERE tg_notified = 2 AND updated_at < ?", [(new DateTimeImmutable('-15 minutes', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z')]);
    $rows = ll_query("SELECT id FROM leads WHERE tg_notified = 0 AND status != 'spam' AND created_at < ? ORDER BY id LIMIT 10", [$cutoff])->fetchAll();
    foreach ($rows as $row) {
        if (!empty($GLOBALS['ll_telegram_down'])) break;
        ll_notify_lead((int) $row['id']);
    }
    foreach (ll_query("SELECT key, value FROM kv WHERE key LIKE 'photos_pending:%' LIMIT 5")->fetchAll() as $row) {
        if (!empty($GLOBALS['ll_telegram_down'])) break;
        [$chatId, $messageId, $tries] = array_pad(explode('|', $row['value']), 3, '0');
        $id = (int) explode(':', substr($row['key'], strlen('photos_pending:')))[0];
        ll_query('DELETE FROM kv WHERE key = ?', [$row['key']]); // старый формат ключа без чата заменяется новым
        ll_send_lead_photos($id, $chatId, (int) $messageId, (int) $tries);
    }
}

function ll_metrika_summary(int $days): array
{
    $config = ll_config();
    $query = function (array $params) use ($config) {
        $url = 'https://api-metrika.yandex.net/stat/v1/data?' . http_build_query(array_merge(['ids' => $config['metrika_counter_id'], 'accuracy' => 'full'], $params));
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . $config['metrika_token']]]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = json_decode((string) $body, true) ?: [];
        if ($status !== 200) throw new RuntimeException('Метрика: ' . ($data['message'] ?? $status));
        return $data;
    };
    $goal = (string) $config['metrika_lead_goal_id'];
    $date1 = ($days - 1) . 'daysAgo';
    $metrics = ['ym:s:visits', 'ym:s:users', 'ym:s:bounceRate', 'ym:s:pageDepth', 'ym:s:avgVisitDurationSeconds'];
    if ($goal !== '') array_push($metrics, "ym:s:goal{$goal}reaches", "ym:s:goal{$goal}conversionRate");
    $totals = $query(['metrics' => implode(',', $metrics), 'date1' => $date1, 'date2' => 'today'])['totals'] ?? [];
    $sources = [];
    try {
        $rows = $query(['metrics' => 'ym:s:visits', 'dimensions' => 'ym:s:lastsignTrafficSource', 'date1' => $date1, 'date2' => 'today', 'sort' => '-ym:s:visits', 'limit' => '5'])['data'] ?? [];
        foreach ($rows as $row) $sources[] = ['name' => $row['dimensions'][0]['name'] ?? 'неизвестно', 'visits' => $row['metrics'][0] ?? 0];
    } catch (Throwable $e) { /* источники необязательны */ }
    return [
        'visits' => $totals[0] ?? 0, 'users' => $totals[1] ?? 0, 'bounceRate' => $totals[2] ?? 0, 'pageDepth' => $totals[3] ?? 0, 'avgDuration' => $totals[4] ?? 0,
        'leads' => $goal !== '' ? ($totals[5] ?? 0) : null, 'conversion' => $goal !== '' ? ($totals[6] ?? 0) : null, 'sources' => $sources,
    ];
}

function ll_metrika_text(): string
{
    $config = ll_config();
    if ($config['metrika_counter_id'] === '' || $config['metrika_token'] === '') return '<i>Метрика не подключена: впишите metrika_counter_id и metrika_token в config.php на хостинге.</i>';
    try {
        $row = function (string $label, array $m): string {
            $parts = ["визиты {$m['visits']}", "посетители {$m['users']}", 'отказы ' . number_format((float) $m['bounceRate'], 1, '.', '') . '%',
                'глубина ' . number_format((float) $m['pageDepth'], 1, '.', ''), 'время ' . intdiv((int) round($m['avgDuration']), 60) . ' мин ' . ((int) round($m['avgDuration']) % 60) . ' с'];
            if ($m['leads'] !== null) array_push($parts, "заявки {$m['leads']}", 'конверсия ' . number_format((float) $m['conversion'], 2, '.', '') . '%');
            return "$label: " . implode(', ', $parts);
        };
        $week = ll_metrika_summary(7);
        $month = ll_metrika_summary(30);
        $lines = ['<b>Яндекс Метрика</b>', $row('7 дней', $week), $row('30 дней', $month)];
        if ($month['sources']) {
            $lines[] = '';
            $lines[] = '<b>Источники трафика, 30 дней</b>';
            foreach ($month['sources'] as $s) $lines[] = ll_esc($s['name']) . ': ' . $s['visits'];
        }
        return implode("\n", $lines);
    } catch (Throwable $e) {
        return '<i>Метрика не ответила: ' . ll_esc($e->getMessage()) . '</i>';
    }
}

function ll_stats_text(): string
{
    $tz = new DateTimeZone((string) ll_config()['timezone']);
    $iso = fn(DateTimeImmutable $d) => $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    $periods = [
        ['Сегодня', $iso(new DateTimeImmutable('today', $tz))],
        ['7 дней', $iso(new DateTimeImmutable('-7 days', $tz))],
        ['30 дней', $iso(new DateTimeImmutable('-30 days', $tz))],
    ];
    $lines = ['<b>Заявки с сайта</b>'];
    foreach ($periods as [$label, $since]) {
        $s = ll_stats($since);
        $contracts = 0;
        foreach ($s['byStatus'] as $r) if ($r['status'] === 'contract') $contracts = (int) $r['n'];
        $lines[] = "$label: <b>{$s['total']}</b>" . ($s['total'] ? ", с фото {$s['withPhotos']}, договоров $contracts (" . ll_pct($contracts, $s['total']) . ')' : '');
    }
    $month = ll_stats($periods[2][1]);
    if ($month['total']) {
        $lines[] = '';
        $lines[] = '<b>За 30 дней по статусам</b>';
        foreach ($month['byStatus'] as $r) $lines[] = (LL_STATUS_MARK[$r['status']] ?? '') . ' ' . ll_esc(LL_STATUSES[$r['status']] ?? $r['status']) . ': ' . $r['n'];
        $lines[] = '';
        $lines[] = '<b>По типу объекта</b>';
        foreach ($month['bySegment'] as $r) $lines[] = ll_esc(LL_SEGMENTS[$r['segment']] ?? $r['segment']) . ': ' . $r['n'];
        if ($month['byTiming']) {
            $lines[] = '';
            $lines[] = '<b>Сроки</b>';
            foreach ($month['byTiming'] as $r) $lines[] = ll_esc(LL_TIMINGS[$r['timing']] ?? $r['timing']) . ': ' . $r['n'];
        }
        $lines[] = '';
        $lines[] = '<b>Источники заявок</b>';
        foreach ($month['bySource'] as $r) $lines[] = ll_esc($r['source']) . ': ' . $r['n'];
    }
    $open = count(ll_list_by_status(['new'], 100));
    if ($open) { $lines[] = ''; $lines[] = "Не разобрано новых: <b>$open</b>. Список: /new"; }
    $lines[] = '';
    $lines[] = ll_metrika_text();
    return implode("\n", $lines);
}

function ll_list_text(array $leads, string $title): string
{
    if (!$leads) return "$title: пусто.";
    $lines = ["<b>$title</b>"];
    foreach ($leads as $l) {
        $leadLabel = $l['name'] !== '' ? ll_esc($l['name']) : ll_contact_link($l['contact']);
        $lines[] = (LL_STATUS_MARK[$l['status']] ?? '') . " №{$l['id']} " . $leadLabel . ', ' . ll_esc(LL_SEGMENTS[$l['segment']] ?? $l['segment']) . ', ' . ll_fmt_time($l['created_at'])
            . ($l['manager'] !== '' ? ', ' . ll_esc($l['manager']) : '') . ". /lead_{$l['id']}";
    }
    return implode("\n", $lines);
}

function ll_csv(): string
{
    $cols = ['id', 'created_at', 'status', 'name', 'contact', 'segment', 'zones', 'timing', 'comment', 'photos', 'manager', 'source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid', 'ym_client_id', 'page', 'referrer'];
    $rows = [implode(';', $cols)];
    foreach (ll_query('SELECT * FROM leads ORDER BY id')->fetchAll() as $lead) $rows[] = implode(';', array_map(fn($c) => ll_csv_cell($lead[$c]), $cols));
    return "\u{FEFF}" . implode("\r\n", $rows);
}

const LL_HELP = "<b>Бот заявок «Жизнь-свет»</b>\n"
    . "Новые заявки с сайта приходят сюда с фото. Кнопки под заявкой меняют статус, ответ на сообщение заявки сохраняет заметку.\n\n"
    . "/new: новые, неразобранные заявки\n/leads: заявки в работе\n/lead_12: карточка и история заявки №12\n"
    . "/stats: статистика заявок и Метрики\n/metrika: показатели Метрики\n/export: все заявки файлом CSV";

function ll_allowed(?array $chat, ?array $user): bool
{
    $config = ll_config();
    $chatId = (string) $config['chat_id'];
    return ($chatId !== '' && (string) ($chat['id'] ?? '') === $chatId) || ($user && in_array((string) ($user['id'] ?? ''), $config['admin_ids'], true));
}

function ll_actor_name(?array $user): string
{
    $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    if ($name !== '') return $name;
    return !empty($user['username']) ? '@' . $user['username'] : 'id' . ($user['id'] ?? '');
}

function ll_handle_message(array $msg): void
{
    $text = trim((string) ($msg['text'] ?? ''));
    $chat = $msg['chat'] ?? [];
    $from = $msg['from'] ?? null;
    if ((string) ll_config()['chat_id'] === '' && $chat) {
        if (!ll_recipients()) ll_log('Бот получил сообщение, ID чата для config.php: ' . ($chat['id'] ?? ''));
        if (!empty($msg['new_chat_members']) || !empty($msg['group_chat_created'])) tg_send_message($chat['id'], 'Бот добавлен. ID этой группы: <code>' . $chat['id'] . '</code>. Чтобы заявки приходили и сюда, впишите его в chat_id в config.php на хостинге.');
    }
    if (!ll_allowed($chat, $from)) {
        if (str_starts_with($text, '/start') || str_starts_with($text, '/id')) tg_send_message($chat['id'], 'Этот бот работает только в чате заявок. ID этого чата: <code>' . $chat['id'] . '</code>, ваш ID: <code>' . ($from['id'] ?? '') . '</code>.');
        return;
    }
    $reply = fn(string $t, array $extra = []) => tg_send_message($chat['id'], $t, $extra);
    $cmd = strtolower(preg_replace('/@\w+$/', '', preg_split('/\s+/', $text)[0] ?? '') ?? '');

    if (!empty($msg['reply_to_message']) && !str_starts_with($text, '/')) {
        $lead = ll_find_by_message((string) $chat['id'], (int) $msg['reply_to_message']['message_id']);
        if ($lead && $text !== '') {
            ll_add_event((int) $lead['id'], ll_actor_name($from), 'note', mb_substr($text, 0, 2000));
            $reply("Заметка сохранена к заявке №{$lead['id']}.", ['reply_parameters' => ['message_id' => $msg['message_id']]]);
        }
        return;
    }
    if ($cmd === '/start' || $cmd === '/help') { $reply(LL_HELP . "\n\nID этого чата: <code>{$chat['id']}</code>"); return; }
    if ($cmd === '/id') { $reply("ID чата: <code>{$chat['id']}</code>, ваш ID: <code>" . ($from['id'] ?? '') . '</code>'); return; }
    if ($cmd === '/new') { $reply(ll_list_text(ll_list_by_status(['new']), 'Новые заявки')); return; }
    if ($cmd === '/leads') { $reply(ll_list_text(ll_list_by_status(LL_OPEN_STATUSES), 'Заявки в работе')); return; }
    if ($cmd === '/stats') { $reply(ll_stats_text()); return; }
    if ($cmd === '/metrika') { $reply(ll_metrika_text()); return; }
    if ($cmd === '/export') { tg_send_document($chat['id'], 'leads-' . gmdate('Y-m-d') . '.csv', ll_csv(), 'Все заявки с сайта. Открывается в Excel.'); return; }
    if (preg_match('/^\/lead_?(\d+)$/', $cmd, $m) || ($cmd === '/lead' && preg_match('/\s(\d+)/', $text, $m))) {
        $lead = ll_get_lead((int) $m[1]);
        if (!$lead) { $reply('Такой заявки нет.'); return; }
        $history = [];
        foreach (ll_events((int) $lead['id']) as $e) {
            $what = $e['action'] === 'status' ? 'статус «' . ll_esc(LL_STATUSES[$e['value']] ?? $e['value']) . '»' : ($e['action'] === 'note' ? 'заметка «' . ll_esc($e['value']) . '»' : 'заявка создана');
            $history[] = ll_fmt_time($e['at']) . ' ' . ll_esc($e['actor']) . ": $what";
        }
        $reply(ll_lead_text($lead) . "\n\n<b>История</b>\n" . implode("\n", $history), ['reply_markup' => ll_keyboard($lead)]);
    }
}

function ll_handle_callback(array $q): void
{
    // Ответ на нажатие кнопки не обязателен: если нажатие пролежало в очереди дольше 15 минут, Telegram его уже не примет
    $answer = function (string $text) use ($q): void {
        try { tg_answer_callback((string) $q['id'], $text); } catch (Throwable $e) { /* статус всё равно меняем */ }
    };
    if (!preg_match('/^st:(\d+):(\w+)$/', (string) ($q['data'] ?? ''), $m)) { $answer(''); return; }
    if (!ll_allowed($q['message']['chat'] ?? null, $q['from'] ?? null)) { $answer('Нет доступа'); return; }
    $lead = ll_set_status((int) $m[1], $m[2], ll_actor_name($q['from'] ?? null));
    if (!$lead) { $answer('Заявка не найдена'); return; }
    $answer('Статус: ' . LL_STATUSES[$lead['status']]);
    $chatId = (string) $q['message']['chat']['id'];
    $messageId = (int) $q['message']['message_id'];
    try { tg_edit_message_text($chatId, $messageId, ll_lead_text($lead), ['reply_markup' => ll_keyboard($lead)]); }
    catch (Throwable $e) { if (!str_contains($e->getMessage(), 'not modified')) ll_log("Карточка заявки {$lead['id']} в чате $chatId не обновлена: " . $e->getMessage()); }
    // У остальных админов карточка этой заявки тоже обновляется, чтобы все видели, кто её взял
    foreach (ll_lead_messages((int) $lead['id']) as $m) {
        if ((string) $m['chat_id'] === $chatId && (int) $m['message_id'] === $messageId) continue;
        try { tg_edit_message_text($m['chat_id'], (int) $m['message_id'], ll_lead_text($lead), ['reply_markup' => ll_keyboard($lead)]); }
        catch (Throwable $e) { if (!str_contains($e->getMessage(), 'not modified')) ll_log("Карточка заявки {$lead['id']} в чате {$m['chat_id']} не обновлена: " . $e->getMessage()); }
    }
}

function ll_handle_update(array $update): void
{
    try {
        if (isset($update['callback_query'])) ll_handle_callback($update['callback_query']);
        elseif (isset($update['message'])) ll_handle_message($update['message']);
    } catch (Throwable $e) {
        ll_log('Ошибка обработки обновления Telegram: ' . $e->getMessage());
    }
}

// Одно и то же обновление Telegram может прийти повторно: true, если оно уже обработано
function ll_update_seen(int $updateId): bool
{
    if (!$updateId) return false;
    $seen = ll_query('INSERT OR IGNORE INTO kv (key, value) VALUES (?, ?)', ['update:' . $updateId, ll_now()])->rowCount() === 0;
    ll_query("DELETE FROM kv WHERE key LIKE 'update:%' AND value < ?", [(new DateTimeImmutable('-2 days', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z')]);
    return $seen;
}

// Обрабатывает пачку обновлений из getUpdates и возвращает offset для следующего запроса.
// Offset сохраняется до обработки: если обработка упадёт, Telegram не будет присылать то же обновление по кругу.
function ll_process_updates(array $updates, int $offset): int
{
    foreach ($updates as $update) {
        $id = (int) ($update['update_id'] ?? 0);
        if ($id >= $offset) {
            $offset = $id + 1;
            ll_kv_set('tg_offset', (string) $offset);
        }
        try {
            if (ll_update_seen($id)) continue;
        } catch (Throwable $e) {
            ll_log('Бот: ' . $e->getMessage());
        }
        ll_handle_update($update);
    }
    return $offset;
}

// Бот сам забирает сообщения из Telegram (long polling). С хостинга reg.ru до Telegram доходят только исходящие
// запросы, входящие (webhook) Telegram доставить не может. Запускается из cron каждую минуту и слушает почти всю минуту,
// поэтому бот отвечает за секунду-две. Второй запуск, пока первый слушает, сразу выходит.
function ll_poll(int $seconds): void
{
    $lock = fopen(ll_data_dir() . '/poll.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    $deadline = time() + $seconds;
    $offset = (int) (ll_kv_get('tg_offset') ?? 0);
    while (($wait = min(25, $deadline - time() - 2)) >= 1) {
        try {
            $updates = tg_call('getUpdates', ['offset' => $offset, 'timeout' => $wait, 'allowed_updates' => ['message', 'callback_query']], false, $wait + 10);
            ll_kv_set('tg_last_poll', ll_now());
            $offset = ll_process_updates($updates, $offset);
        } catch (Throwable $e) {
            if ($e->getCode() === 409) {
                // Кто-то включил webhook: снимаем его, сообщения в очереди Telegram сохраняются
                try {
                    tg_call('deleteWebhook', ['drop_pending_updates' => false]);
                    ll_log('Бот: webhook снят, бот снова сам забирает сообщения');
                } catch (Throwable $e2) {
                    ll_log('Бот: не удалось снять webhook: ' . $e2->getMessage());
                }
                sleep(1);
                continue;
            }
            $logged = ll_kv_get('tg_poll_error_logged');
            if (!$logged || strtotime($logged) < time() - 600) {
                ll_log('Бот не достучался до Telegram (повторяю каждые несколько секунд): ' . $e->getMessage());
                ll_kv_set('tg_poll_error_logged', ll_now());
            }
            sleep(3);
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

// Бот на связи, если в последние 3 минуты успешно получил ответ от Telegram
function ll_bot_alive(): bool
{
    $last = ll_kv_get('tg_last_poll');
    return $last !== null && strtotime($last) > time() - 180;
}

// Ежедневный отчёт всем получателям заявок, один раз в день в заданный час
function ll_daily_report(): void
{
    $config = ll_config();
    $recipients = ll_recipients();
    if ($config['daily_report_hour'] === null || $config['daily_report_hour'] === '' || !$recipients) return;
    $now = new DateTimeImmutable('now', new DateTimeZone((string) $config['timezone']));
    $day = $now->format('Y-m-d');
    if ((int) $now->format('G') !== (int) $config['daily_report_hour'] || ll_kv_get('daily_report_day') === $day) return;
    ll_kv_set('daily_report_day', $day);
    $text = "<b>Ежедневный отчёт</b>\n\n" . ll_stats_text();
    foreach ($recipients as $chatId) {
        try { tg_send_message($chatId, $text); }
        catch (Throwable $e) { ll_log("Отчёт в чат $chatId не отправлен: " . $e->getMessage()); }
    }
}
