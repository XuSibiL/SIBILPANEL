<?php
/**
 * v3.19.1 — «فقط کاربران فعال» per-user hourly meter + PDF health card.
 *
 *  ۱) کاربری که در آن ساعت آنلاین دیده نشده هیچ پولی نمی‌دهد (حتی اگر فعال باشد).
 *  ۲) کاربر غیرفعال (disabled/expired) حتی اگر آنلاین دیده شود پول نمی‌دهد.
 *  ۳) کاربری که وسط ساعت لیمیتد می‌شود همان یک ساعت را یک بار می‌دهد.
 *  ۴) برگشت limited → active کسر ساعتی را دوباره شروع می‌کند.
 *  ۵) یک ساعت هرگز دو بار کسر نمی‌شود.
 *  ۶) کارت سلامت به‌صورت PDF واقعی ساخته می‌شود.
 */
declare(strict_types=1);

$home = sys_get_temp_dir() . '/sibil-hourly-active-' . getmypid();
@mkdir($home, 0775, true);
file_put_contents($home . '/.env', "PANEL_BOT_TOKEN=123456:TESTTOKEN\n"
    . "PANEL_HOME=$home\nPANEL_PRIMARY_OWNER_ID=1\n");
putenv('PANEL_HOME=' . $home);
putenv('PANEL_ENV=' . $home . '/.env');
require __DIR__ . '/../sibil.php';
load_env();
db_bootstrap();
settings_bootstrap();
Tg::$dry = true;
Tg::$outbox = [];

$pass = 0;
$fail = 0;
function okha(bool $condition, string $label): void
{
    global $pass, $fail;
    if ($condition) {
        ++$pass;
        echo "  ok   $label\n";
        return;
    }
    ++$fail;
    echo "  FAIL $label\n";
}

function ha_panel(int $uid, string $username, int $rate): int
{
    return DB::exec('INSERT INTO panels(tg_id, product_id, panel_username, panel_password, label, '
        . 'max_users, user_cap, status, created_at, is_unlimited, unlimited_user_price, '
        . 'unlimited_min_users, unlimited_billing_mode, hourly_price) '
        . 'VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$uid, 0, $username, 'Pass#' . $username, 'ساعتی', 100, 100, 'active', now_ts(),
         1, $rate, 1, UNLIMITED_BILLING_HOURLY, 0]);
}

echo "\n== schema ==\n";
$tables = array_column(DB::all("SELECT name FROM sqlite_master WHERE type='table'"), 'name');
$indexes = array_column(DB::all("SELECT name FROM sqlite_master WHERE type='index'"), 'name');
okha(in_array('unlimited_hour_seen', $tables, true), 'seen ledger table exists');
okha(in_array('unlimited_user_hourly', $tables, true), 'per-user hourly snapshot table exists');
okha(in_array('unlimited_hour_settlements', $tables, true), 'one row per panel/hour exists');
okha(in_array('unlimited_hour_seen_uq', $indexes, true), 'seen uniqueness index exists');
okha(in_array('unlimited_hour_settlement_uq', $indexes, true), 'settlement uniqueness index exists');

echo "\n== billing rule: only seen + active ==\n";
$uid = 991001;
user_ensure($uid, 'مالک ساعتی', 'hourlyowner');
add_balance($uid, 10000, 'test', 'seed', 'hourly test wallet');
$panelId = ha_panel($uid, 'hourly991', 750);
$pgId = DB::exec("INSERT INTO pg_panels(name, url, api_key, created_at) VALUES(?,?,?,?)",
    ['fin', 'http://127.0.0.1:1', 'x', now_ts()]);
DB::exec('UPDATE panels SET pg_panel_id=?, panel_admin_id=1 WHERE id=?', [$pgId, $panelId]);
$panel = DB::one('SELECT * FROM panels WHERE id=?', [$panelId]);

$window = hourly_window_start(now_ts()) - 3600;   // ساعتی که تمام شده

/* دیده‌شدن‌ها: A، C، D آنلاین دیده شدند؛ B اصلاً دیده نشد */
hourly_seen_mark($panelId, 11, 'client-a', $window, $window + 60);
hourly_seen_mark($panelId, 13, 'client-c', $window, $window + 120);
hourly_seen_mark($panelId, 14, 'client-d', $window, $window + 180);

$fakeUsers = static fn(string $admin): array => [
    ['id' => 11, 'username' => 'client-a', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 5 * 1024 ** 3, 'hwid_count' => 2],
    ['id' => 12, 'username' => 'client-b', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],          // فعال ولی دیده نشده
    ['id' => 13, 'username' => 'client-c', 'status' => 'limited', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 1 * 1024 ** 3, 'hwid_count' => 3], // وسط ساعت لیمیتد
    ['id' => 14, 'username' => 'client-d', 'status' => 'disabled', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 0],           // غیرفعال
    ['id' => 15, 'username' => 'client-e', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 0],           // ساخته‌شده، هرگز آنلاین نبود
];

$result = hourly_close_window($panel, $window, $window + 3700, $fakeUsers);
okha(($result['state'] ?? '') === 'settled', 'window settled');
okha((int) $result['users'] === 5, 'all five created users snapshotted');
okha((int) $result['online'] === 3, 'three users were seen online');
okha((int) $result['charged_users'] === 2, 'only seen active/limited users are charged');
okha((int) $result['amount'] === 1500, 'amount = 2 users x 750');
okha(balance_of($uid) === 8500, 'wallet was reduced exactly once (10000 -> 8500)');

$chargedNames = array_column(
    DB::all('SELECT username FROM unlimited_user_hourly WHERE panel_id=? AND window_at=? AND charged=1',
        [$panelId, $window]), 'username');
sort($chargedNames);
okha($chargedNames === ['client-a', 'client-c'], 'charged list is exactly A + C');

echo "\n== idempotent: one hour is never billed twice ==\n";
$again = hourly_close_window($panel, $window, $window + 3800, $fakeUsers);
okha(($again['state'] ?? '') === 'already', 'second pass reports already-settled');
okha(balance_of($uid) === 8500, 'wallet untouched by the second pass');

echo "\n== limited -> active re-arms the hourly meter ==\n";
$nextWindow = $window + 3600;
DB::exec('INSERT INTO unlimited_user_hourly(panel_id, client_id, window_at, username, status, created_at) '
    . 'VALUES(?,?,?,?,?,?)', [$panelId, 21, $nextWindow - 3600, 'client-return', 'limited', now_ts()]);
DB::exec('INSERT INTO unlimited_user_hourly(panel_id, client_id, window_at, username, status, created_at) '
    . 'VALUES(?,?,?,?,?,?)', [$panelId, 21, $nextWindow, 'client-return', 'active', now_ts()]);
$react = hourly_reactivate_scan($panel, $nextWindow + 30, static fn(int $id): int => 1);
okha((int) $react['reactivated'] === 1, 'limited -> active detected');
okha((int) $react['seen'] === 1, 'returning online user re-marked as seen in the current hour');
$seenRow = DB::one('SELECT * FROM unlimited_hour_seen WHERE panel_id=? AND client_id=21 AND window_at=?',
    [$panelId, $nextWindow]);
okha($seenRow !== null, 'billing re-armed for the returning user');

echo "\n== PDF health card ==\n";
$card = hourly_card_array($panel, $window);
okha(str_contains((string) $card['title'], 'hourly991'), 'card title carries the panel name');
okha(count($card['rows']) >= 2, 'card carries the user table');
$fontPath = dirname(__DIR__) . '/assets/fonts/Vazirmatn-Regular.ttf';
okha(is_file($fontPath), 'bundled Persian font exists');
$pdf = function_exists('pdf_card') ? pdf_card($card) : null;
okha(is_string($pdf) && str_starts_with($pdf, '%PDF-'), 'card renders as a real PDF');
okha(is_string($pdf) && strlen($pdf) > 5000, 'PDF contains the embedded font');

echo "\n== report topic + no message to the panel owner ==\n";
okha(isset(REPORT_KINDS['panel_health']), 'panel_health report kind registered');
set_put('report_chat', '-1001234567890');
set_put('report_topics', json_encode(['panel_health' => 77, 'general' => 5]));
Tg::$outbox = [];
$send = hourly_card_send($panel, $window, now_ts());
$docs = array_values(array_filter(Tg::$outbox, static fn(array $o): bool => $o[0] === 'sendDocument'));
okha(!empty($send['sent']), 'card was sent');
okha(count($docs) === 1, 'exactly one sendDocument call');
okha((int) ($docs[0][1]['message_thread_id'] ?? 0) === 77, 'card went to the panel-health topic');
$toOwner = array_filter(Tg::$outbox, static fn(array $o): bool => (int) ($o[1]['chat_id'] ?? 0) === $uid);
okha($toOwner === [], 'nothing was sent to the panel owner in the bot');

echo "\n== single switch back to 3.19.0 behaviour ==\n";
set_put('unlimited_hour_mode', 'off');
$off = hourly_engine_tick(true, now_ts());
okha(($off['state'] ?? '') === 'off', 'hourly engine can be switched off');
set_put('unlimited_hour_mode', 'on');
$legacy = panels_unlimited_online_tick(false, now_ts());
okha(($legacy['state'] ?? '') === 'retired:hourly-engine',
    'per-minute meter is retired while the hourly engine is on');
set_put('unlimited_hour_mode', 'off');
$back = panels_unlimited_online_tick(false, now_ts());
okha(($back['state'] ?? '') !== 'retired:hourly-engine',
    'per-minute meter comes back with the single off switch');
set_put('unlimited_hour_mode', 'on');

echo "\n== v3.23.0: prepaid is charged before the wallet ==\n";
$prepaidPanelId = ha_panel($uid, 'prepaid991', 750);
DB::exec('UPDATE panels SET pg_panel_id=?, panel_admin_id=1 WHERE id=?', [$pgId, $prepaidPanelId]);
$prepaidPanel = DB::one('SELECT * FROM panels WHERE id=?', [$prepaidPanelId]);
set_put('report_chat', '-1001234567890');
set_put('report_topics', json_encode(['usage' => 55]));
$pw = hourly_window_start(now_ts()) - 7200;
hourly_seen_mark($prepaidPanelId, 31, 'prepaid-a', $pw, $pw + 60);
hourly_seen_mark($prepaidPanelId, 32, 'prepaid-b', $pw, $pw + 90);
$prepaidUsers = static fn(string $admin): array => [
    ['id' => 31, 'username' => 'prepaid-a', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
    ['id' => 32, 'username' => 'prepaid-b', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
];
DB::exec('UPDATE panels SET prepaid_left=? WHERE id=?', [5000, $prepaidPanelId]);
$balanceBefore = balance_of($uid);
Tg::$outbox = [];
$p1 = hourly_close_window($prepaidPanel, $pw, $pw + 3700, $prepaidUsers);
okha(($p1['state'] ?? '') === 'settled', 'prepaid window settled');
okha((int) $p1['amount'] === 1500, 'prepaid window amount = 2 x 750');
okha((int) $p1['prepaid_amount'] === 1500, 'whole amount drawn from prepaid');
okha((int) $p1['wallet_amount'] === 0, 'wallet untouched while prepaid covers it');
okha(balance_of($uid) === $balanceBefore, 'wallet balance unchanged with prepaid');
okha((int) DB::val('SELECT prepaid_left FROM panels WHERE id=?', [$prepaidPanelId], -1) === 3500,
    'prepaid_left reduced to 3500');
okha((int) DB::val('SELECT prepaid_amount FROM unlimited_hour_settlements WHERE id=?',
    [(int) $p1['settlement_id']], -1) === 1500, 'settlement records the prepaid share');
$prepaidReport = '';
foreach (Tg::$outbox as $o) {
    if (str_contains((string) ($o[1]['text'] ?? ''), 'از پول پیش‌پرداخت کسر شد')) {
        $prepaidReport = (string) $o[1]['text'];
    }
}
okha($prepaidReport !== '', 'prepaid draw is reported to the reports group');
okha(str_contains($prepaidReport, 'باقی‌ماندهٔ پیش‌پرداخت'), 'report shows the remaining prepaid');

echo "\n== v3.23.0: wallet covers only what prepaid cannot ==\n";
$pw2 = $pw + 3600;
hourly_seen_mark($prepaidPanelId, 41, 'prepaid-c', $pw2, $pw2 + 60);
hourly_seen_mark($prepaidPanelId, 42, 'prepaid-d', $pw2, $pw2 + 90);
hourly_seen_mark($prepaidPanelId, 43, 'prepaid-e', $pw2, $pw2 + 120);
$threeUsers = static fn(string $admin): array => [
    ['id' => 41, 'username' => 'prepaid-c', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
    ['id' => 42, 'username' => 'prepaid-d', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
    ['id' => 43, 'username' => 'prepaid-e', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
];
DB::exec('UPDATE panels SET prepaid_left=? WHERE id=?', [1000, $prepaidPanelId]);
$balanceBefore = balance_of($uid);
$p2 = hourly_close_window($prepaidPanel, $pw2, $pw2 + 3700, $threeUsers);
okha(($p2['state'] ?? '') === 'settled', 'split window settled');
okha((int) $p2['amount'] === 2250, 'split window amount = 3 x 750');
okha((int) $p2['prepaid_amount'] === 1000, 'prepaid gave its whole 1000');
okha((int) $p2['wallet_amount'] === 1250, 'wallet paid the remaining 1250');
okha(balance_of($uid) === $balanceBefore - 1250, 'wallet debited exactly the remainder');
okha((int) DB::val('SELECT prepaid_left FROM panels WHERE id=?', [$prepaidPanelId], -1) === 0,
    'prepaid_left is now zero');
$lastTx = DB::one("SELECT * FROM wallet_tx WHERE tg_id=? AND kind='unlimited-hourly' ORDER BY rowid DESC LIMIT 1",
    [$uid]);
okha($lastTx !== null && (int) $lastTx['amount'] === -1250, 'wallet ledger records only the remainder');

echo "\n== v3.23.2: panel rent is billed separately from the per-user rate ==\n";
$rentPanelId = ha_panel($uid, 'rent991', 90);
DB::exec('UPDATE panels SET pg_panel_id=?, panel_admin_id=1, hourly_price=?, prepaid_left=0 WHERE id=?',
    [$pgId, 30, $rentPanelId]);
$rentPanel = DB::one('SELECT * FROM panels WHERE id=?', [$rentPanelId]);
$rw = hourly_window_start(now_ts()) - 10800;
hourly_seen_mark($rentPanelId, 51, 'rent-a', $rw, $rw + 60);
hourly_seen_mark($rentPanelId, 52, 'rent-b', $rw, $rw + 90);
$rentUsers = static fn(string $admin): array => [
    ['id' => 51, 'username' => 'rent-a', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
    ['id' => 52, 'username' => 'rent-b', 'status' => 'active', 'expire' => 0,
        'data_limit' => 0, 'used_traffic' => 0, 'hwid_count' => 1],
];
$balanceBefore = balance_of($uid);
$r1 = hourly_close_window($rentPanel, $rw, $rw + 3700, $rentUsers);
okha(($r1['state'] ?? '') === 'settled', 'rent window settled');
okha((int) $r1['rent_amount'] === 30, 'panel rent of 30 toman is charged once');
okha((int) $r1['amount'] === 210, 'amount = 2 users x 90 + 30 rent');
okha(balance_of($uid) === $balanceBefore - 210, 'wallet paid rate plus rent exactly once');
okha((int) DB::val('SELECT rent_amount FROM unlimited_hour_settlements WHERE id=?',
    [(int) $r1['settlement_id']], -1) === 30, 'settlement records the rent line');

echo "\n== v3.23.2: rent alone still bills an idle panel ==\n";
$rw2 = $rw + 3600;
$idleUsers = static fn(string $admin): array => [];
$balanceBefore = balance_of($uid);
$r2 = hourly_close_window($rentPanel, $rw2, $rw2 + 3700, $idleUsers);
okha((int) $r2['amount'] === 30, 'idle hour charges only the panel rent');
okha(balance_of($uid) === $balanceBefore - 30, 'idle hour debits exactly the rent');
set_put('unlimited_rent_mode', 'online');
$rw3 = $rw + 7200;
$balanceBefore = balance_of($uid);
$r3 = hourly_close_window($rentPanel, $rw3, $rw3 + 3700, $idleUsers);
okha((int) $r3['amount'] === 0, 'rent_mode=online skips rent when nobody was online');
okha(balance_of($uid) === $balanceBefore, 'rent_mode=online leaves the wallet untouched');
set_put('unlimited_rent_mode', 'always');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
