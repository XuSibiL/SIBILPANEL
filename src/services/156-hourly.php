<?php
declare(strict_types=1);

/* 18-b) موتور ساعتیِ «فقط کاربران فعال» — v3.19.1
 *
 * قاعدهٔ پول (خواستهٔ مالک):
 *   ۱) هر کاربر در هر ساعت فقط «یک ساعت کامل» حساب می‌شود — نه دقیقه‌ای، نه ۲۴ ساعت ثابت.
 *   ۲) فقط کاربری که در آن ساعت واقعاً آنلاین دیده شده و وضعیتش فعال است پول می‌دهد.
 *      کاربری که ساخته شده ولی هرگز فعال نبوده، هیچ‌وقت کسری ندارد.
 *   ۳) کاربری که وسط ساعت «لیمیتد» می‌شود، همان یک ساعتِ دیده‌شده یک بار حساب می‌شود.
 *   ۴) کاربری که از لیمیتد به فعال برمی‌گردد، دوباره بررسی و از همان ساعت کسر شروع می‌شود.
 *
 * دو حلقهٔ سبک:
 *   حلقهٔ A (هر ۳ دقیقه): GET /api/users?admin=<panel>&online=true → ثبت «دیده‌شدن»
 *   حلقهٔ B (هر ساعت): یک اسنپ‌شات کامل از کاربران پنل + کسر + کارت سلامت PDF
 *   بار سرور: چند ده درخواست در روز به‌جای هزاران درخواست.
 *
 * خروجی کارت سلامت فقط به تاپیک «کارت سلامت پنل‌ها» در گروه گزارشات می‌رود و
 * هرگز برای مالک پنل ارسال نمی‌شود.
 */

const HOURLY_WINDOW_SECONDS = 3600;
const HOURLY_SCAN_SECONDS   = 180;    // فاصلهٔ حلقهٔ «دیده‌شدن»
const HOURLY_FRESH_SECONDS  = 420;    // پنجرهٔ اعتبار online_at (کمی بیشتر از ۳ دقیقه)
const HOURLY_CLOSE_DELAY    = 60;     // بعد از پایان ساعت، کمی صبر تا آخرین دیده‌شدن ثبت شود
const HOURLY_CARD_ROWS      = 24;     // چند کاربر در کارت PDF
const HOURLY_MAX_WINDOWS    = 6;      // حداکثر ساعت‌های عقب‌افتاده در هر اجرا

/** کلید خاموش/روشن — تنها کدِ برگشت به رفتار نسخهٔ قبل */
function hourly_engine_enabled(): bool
{
    return strtolower(trim((string) set_get('unlimited_hour_mode', 'on'))) !== 'off';
}

function hourly_window_start(int $ts): int
{
    return intdiv($ts, HOURLY_WINDOW_SECONDS) * HOURLY_WINDOW_SECONDS;
}

/** نرخ ساعتی هر کاربر برای این پنل (snapshot فروش) */
function hourly_rate(array $panel): int
{
    if (!panel_is_hourly_unlimited($panel)) {
        return 0;
    }
    return max(0, unlimited_online_hourly_rate($panel));
}

/** پنل‌هایی که موتور ساعتی باید روی آن‌ها کار کند */
function hourly_panels(): array
{
    return DB::all("SELECT * FROM panels WHERE is_unlimited=1 AND unlimited_billing_mode='hourly' "
        . "AND status IN ('active','suspended') ORDER BY id");
}

/**
 * v3.23.2 — «قیمت ساعتی خودِ پنل» جدا از «قیمت هر کاربرِ آنلاین».
 * این مبلغ اجارهٔ ساعتیِ خود پنل است و در `panels.hourly_price` ذخیره می‌شود
 * (snapshot همان لحظهٔ فروش). ۰ یعنی این پنل اجارهٔ ساعتی ندارد.
 */
function hourly_rent(array $panel): int
{
    if (!panel_is_hourly_unlimited($panel)) {
        return 0;
    }
    return max(0, (int) ($panel['hourly_price'] ?? 0));
}

/** آیا اجارهٔ پنل در این ساعت گرفته شود؟ always = هر ساعتِ فعال، online = فقط ساعت‌هایی که کسی آنلاین بوده. */
function hourly_rent_applies(int $activeUsers = 1): bool
{
    $mode = strtolower(trim((string) set_get('unlimited_rent_mode', 'always')));
    if ($mode === 'off') {
        return false;
    }
    if ($mode === 'online') {
        return $activeUsers > 0;
    }
    return true;                 // always (پیش‌فرض): اجارهٔ هر ساعتِ فعالِ پنل
}

/** پنل فقط وقتی کسر می‌شود که فعال باشد؛ پنل تعلیق‌شده فقط اسنپ‌شات می‌گیرد. */
function hourly_panel_billable(array $panel): bool
{
    return (string) ($panel['status'] ?? '') === 'active'
        && (hourly_rate($panel) > 0 || hourly_rent($panel) > 0);
}

/* ------------------------------------------------------------------ *
 *  حلقهٔ A — ثبت «آنلاین دیده شد»
 * ------------------------------------------------------------------ */

/**
 * آیا این ردیفِ API واقعاً الان آنلاین است؟
 * اگر سرور پارامتر online را نادیده بگیرد، online_at قدیمی ردیف را رد می‌کند؛
 * بنابراین «کاربر آفلاین» هرگز اشتباهی پول‌ده نمی‌شود.
 */
function hourly_row_is_online(array $user, int $at): bool
{
    $connections = 0;
    foreach (['connections', 'online_connections', 'online_count'] as $key) {
        if (isset($user[$key]) && is_numeric($user[$key])) {
            $connections = max($connections, (int) $user[$key]);
        }
    }
    if ($connections > 0) {
        return true;
    }
    if (array_key_exists('is_online', $user) && !empty($user['is_online'])) {
        return true;                    // فیلد رسمی «الان آنلاین است»
    }
    $ts = panel_datetime_ts($user['online_at'] ?? ($user['last_online'] ?? null));
    if ($ts <= 0) {
        return false;
    }
    return $at - $ts <= HOURLY_FRESH_SECONDS;
}

/** یک کاربر را در پنجرهٔ جاری «دیده‌شده» علامت می‌زند. */
function hourly_seen_mark(int $panelId, int $clientId, string $username, int $window, int $at): bool
{
    if ($panelId <= 0 || $clientId <= 0) {
        return false;
    }
    $inserted = DB::q('INSERT OR IGNORE INTO unlimited_hour_seen(panel_id, client_id, client_username, '
        . 'window_at, first_seen_at, last_seen_at) VALUES(?,?,?,?,?,?)',
        [$panelId, $clientId, mb_substr($username, 0, 191), $window, $at, $at])->rowCount() === 1;
    if (!$inserted) {
        DB::exec('UPDATE unlimited_hour_seen SET last_seen_at=? '
            . 'WHERE panel_id=? AND client_id=? AND window_at=? AND last_seen_at<?',
            [$at, $panelId, $clientId, $window, $at]);
    }
    return $inserted;
}

/** نمونه‌برداری «آنلاین‌ها» از یک پنل و ثبت در پنجرهٔ جاری */
function hourly_scan_panel(array $panel, ?int $at = null, ?callable $fetchOnline = null): array
{
    $at = $at ?? now_ts();
    $panelId = (int) ($panel['id'] ?? 0);
    $adminUsername = trim((string) ($panel['panel_username'] ?? ''));
    $pgRow = panel_pg_row($panel);
    $out = ['panel_id' => $panelId, 'users' => 0, 'seen' => 0, 'new' => 0, 'error' => ''];
    if ($panelId <= 0 || $pgRow === null) {
        $out['error'] = 'panel mapping is incomplete';
        return $out;
    }
    if ($adminUsername === '' && (int) ($panel['panel_admin_id'] ?? 0) > 0) {
        try {
            $adminUsername = (panel_client($pgRow))->admin_username_by_id((int) $panel['panel_admin_id']);
        } catch (Throwable $ex) {
            $out['error'] = 'admin username unknown';
            return $out;
        }
    }
    $window = hourly_window_start($at);
    /* زمانِ مرجع برای سنجش تازگی، ساعتِ خودِ پنل است؛ ربکا زمان را بدون
       تایم‌زون می‌دهد و اختلاف ساعت سرور با پنل نباید «آنلاین» را آفلاین کند. */
    $clockAt = $at;
    try {
        $client = panel_client($pgRow);
        if ($client instanceof RbPanel) {
            $panelNow = $client->panel_now_ts();
            if ($panelNow !== null && $panelNow > 0) {
                $clockAt = $panelNow;
            }
        }
        if ($fetchOnline !== null) {
            $users = $fetchOnline($adminUsername);
        } else {
            $users = $client->online_users_of($adminUsername);
        }
    } catch (Throwable $ex) {
        $out['error'] = $ex->getMessage();
        return $out;
    }
    $out['users'] = count($users);
    foreach ($users as $user) {
        $clientId = (int) ($user['id'] ?? 0);
        if ($clientId <= 0 || !hourly_row_is_online($user, $clockAt)) {
            continue;
        }
        $out['seen']++;
        if (hourly_seen_mark($panelId, $clientId, (string) ($user['username'] ?? ''), $window, $at)) {
            $out['new']++;
        }
    }
    return $out;
}

/** حلقهٔ A روی همهٔ پنل‌ها */
function hourly_seen_tick(bool $verbose = false, ?int $at = null): array
{
    $at = $at ?? now_ts();
    $out = ['panels' => 0, 'online' => 0, 'seen' => 0, 'new' => 0, 'errors' => 0];
    if (!hourly_engine_enabled()) {
        return $out + ['state' => 'off'];
    }
    foreach (hourly_panels() as $panel) {
        if ((string) $panel['status'] !== 'active') {
            continue;   // پنل تعلیق‌شده/غیرفعال دیده نمی‌شود
        }
        $out['panels']++;
        $sample = hourly_scan_panel($panel, $at);
        if ($sample['error'] !== '') {
            $out['errors']++;
            log_line('warning', 'hourly online scan failed: ' . $sample['error'],
                ['panel' => (int) $panel['id']]);
            continue;
        }
        $out['online'] += $sample['users'];
        $out['seen'] += $sample['seen'];
        $out['new'] += $sample['new'];
        if ($verbose) {
            echo '· hourly scan ' . $panel['panel_username'] . ' — online='
                . $sample['seen'] . ' new=' . $sample['new'] . "\n";
        }
    }
    return $out;
}

/* ------------------------------------------------------------------ *
 *  حلقهٔ B — اسنپ‌شات ساعتی + کسر + کارت سلامت
 * ------------------------------------------------------------------ */

function hourly_user_status_fa(string $status): string
{
    return [
        'active'   => 'فعال',
        'limited'  => 'لیمیتد',
        'expired'  => 'منقضی',
        'disabled' => 'غیرفعال',
        'on_hold'  => 'در انتظار',
    ][$status] ?? $status;
}

function hourly_user_devices(array $user): int
{
    if (isset($user['hwid_count']) && is_numeric($user['hwid_count'])) {
        return max(0, (int) $user['hwid_count']);
    }
    if (is_array($user['hwids'] ?? null)) {
        return count($user['hwids']);
    }
    return 0;
}

function hourly_bytes_text(int $bytes): string
{
    if ($bytes <= 0) {
        return '0';
    }
    if ($bytes >= 1024 ** 3) {
        return number_format($bytes / 1024 ** 3, 2) . ' GB';
    }
    return number_format($bytes / 1024 ** 2, 1) . ' MB';
}

/**
 * ساعتِ گذشته را می‌بندد: اسنپ‌شات همهٔ کاربران + کسر فقط برای دیده‌شده‌های فعال.
 * خروجی برای گزارش و کارت سلامت.
 */
function hourly_close_window(array $panel, int $window, ?int $at = null,
                              ?callable $fetchUsers = null): array
{
    $at = $at ?? now_ts();
    $panelId = (int) ($panel['id'] ?? 0);
    $out = ['state' => 'skip', 'panel_id' => $panelId, 'window_at' => $window, 'users' => 0,
        'online' => 0, 'charged_users' => 0, 'amount' => 0, 'hourly_price' => hourly_rate($panel),
        'settlement_id' => 0, 'prepaid_amount' => 0, 'wallet_amount' => 0,
        'rent_amount' => 0, 'error' => ''];

    $existing = DB::one('SELECT * FROM unlimited_hour_settlements WHERE panel_id=? AND window_at=?',
        [$panelId, $window]);
    if ($existing !== null) {
        return array_merge($out, ['state' => 'already',
            'charged_users' => (int) $existing['active_users'],
            'amount' => (int) $existing['amount'],
            'hourly_price' => (int) $existing['hourly_price'],
            'settlement_id' => (int) $existing['id']]);
    }

    $pgRow = panel_pg_row($panel);
    if ($pgRow === null) {
        return array_merge($out, ['state' => 'error', 'error' => 'panel mapping is incomplete']);
    }
    $adminUsername = trim((string) ($panel['panel_username'] ?? ''));
    if ($adminUsername === '') {
        try {
            $adminUsername = (panel_client($pgRow))->admin_username_by_id((int) ($panel['panel_admin_id'] ?? 0));
        } catch (Throwable $ex) {
            return array_merge($out, ['state' => 'error', 'error' => 'admin username unknown']);
        }
    }

    /* ۱) اسنپ‌شات کامل (یک بار در ساعت، صفحه‌بندی‌شده) */
    try {
        if ($fetchUsers !== null) {
            $users = $fetchUsers($adminUsername);
        } else {
            $client = panel_client($pgRow);
            $users = $client->users_of_all($adminUsername);
        }
    } catch (Throwable $ex) {
        log_line('warning', 'hourly snapshot failed: ' . $ex->getMessage(), ['panel' => $panelId]);
        return array_merge($out, ['state' => 'error', 'error' => $ex->getMessage()]);
    }

    $seenMap = [];
    foreach (DB::all('SELECT client_id, first_seen_at, last_seen_at FROM unlimited_hour_seen '
        . 'WHERE panel_id=? AND window_at=?', [$panelId, $window]) as $row) {
        $seenMap[(int) $row['client_id']] = $row;
    }

    $rate = hourly_rate($panel);
    $billable = 0;
    $online = 0;
    $rows = [];

    foreach ($users as $user) {
        $clientId = (int) ($user['id'] ?? 0);
        if ($clientId <= 0) {
            continue;
        }
        $status = strtolower(trim((string) ($user['status'] ?? '')));
        $seen = isset($seenMap[$clientId]);
        if ($seen) {
            $online++;
        }
        /* فقط «دیده‌شده» + «فعال/لیمیتد» پول می‌دهد. */
        $chargeable = $seen && in_array($status, ['active', 'limited'], true) && $rate > 0;
        if ($chargeable) {
            $billable++;
        }
        $rows[] = [
            'panel_id'   => $panelId,
            'client_id'  => $clientId,
            'window_at'  => $window,
            'username'   => mb_substr(trim((string) ($user['username'] ?? '')), 0, 191),
            'status'     => $status,
            'expire_at'  => (int) ($user['expire'] ?? 0),
            'data_limit' => (int) ($user['data_limit'] ?? 0),
            'used'       => max(0, (int) ($user['used_traffic'] ?? 0)),
            'devices'    => hourly_user_devices($user),
            'last_change' => (int) ($user['status_changed_at'] ?? ($user['last_status_change'] ?? 0)),
            'seen'       => $seen ? 1 : 0,
            'charged'    => $chargeable ? 1 : 0,
            'amount'     => $chargeable ? $rate : 0,
            'first_seen_at' => (int) ($seenMap[$clientId]['first_seen_at'] ?? 0),
            'last_seen_at'  => (int) ($seenMap[$clientId]['last_seen_at'] ?? 0),
        ];
    }

    $out['users'] = count($rows);
    $out['online'] = $online;
    $out['charged_users'] = $billable;

    foreach ($rows as $row) {
        DB::exec('INSERT INTO unlimited_user_hourly(panel_id, client_id, window_at, username, status, '
            . 'expire_at, data_limit, used_traffic, devices, last_status_change, seen, charged, amount, '
            . 'first_seen_at, last_seen_at, created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$row['panel_id'], $row['client_id'], $row['window_at'], $row['username'], $row['status'],
             $row['expire_at'], $row['data_limit'], $row['used'], $row['devices'], $row['last_change'],
             $row['seen'], $row['charged'], $row['amount'], $row['first_seen_at'], $row['last_seen_at'], $at]);
    }

    /* ۲) کسر فقط اگر پنل فعال باشد و کاربرِ فعالی وجود داشته باشد.
          ردیف همیشه «pending» ثبت می‌شود و فقط با کسر موفق «settled» می‌شود؛
          پس دو اجرای هم‌زمان هرگز دو بار پول کم نمی‌کنند. */
    /* اجارهٔ خودِ پنل (اگر تنظیم شده باشد) + نرخ هر کاربرِ آنلاین */
    $rent = hourly_rent_applies($billable) ? hourly_rent($panel) : 0;
    $out['rent_amount'] = $rent;
    $amount = ($billable * $rate) + $rent;
    $status = ($amount > 0 && hourly_panel_billable($panel)) ? 'pending' : 'skipped';

    $settlementId = DB::exec('INSERT INTO unlimited_hour_settlements(panel_id, window_at, active_users, '
        . 'hourly_price, rent_amount, amount, status, created_at, settled_at) VALUES(?,?,?,?,?,?,?,?,?)',
        [$panelId, $window, $billable, $rate, $rent, $amount, $status, $at, 0]);
    $out['settlement_id'] = $settlementId;
    $out['amount'] = $amount;
    $out['state'] = $status;

    if ($status !== 'pending') {
        return $out;
    }

    /* ۳) کسر اتمی: اول از پیش‌پرداختِ همین پنل، بعد از کیف پول مالک.
          هر دو حرکت داخل یک تراکنش‌اند؛ یا کامل انجام می‌شود یا هیچ‌کدام.
          اگر پیش‌پرداخت کافی باشد، کیف پول دست نمی‌خورد. */
    $charged = db_tx(static function () use ($panel, $panelId, $settlementId, $amount, $at): array {
        $tgId = (int) $panel['tg_id'];
        $prepaidLeft = max(0, (int) DB::val('SELECT prepaid_left FROM panels WHERE id=?',
            [$panelId], 0));
        $fromPrepaid = min($prepaidLeft, $amount);
        $fromWallet = $amount - $fromPrepaid;
        $balance = balance_of($tgId);
        if ($fromWallet > $balance) {
            return ['ok' => false, 'prepaid' => 0, 'wallet' => 0];   // موجودی ناکافی؛ بعداً تلاش می‌شود
        }
        if ($fromPrepaid > 0) {
            $took = DB::update('UPDATE panels SET prepaid_left=prepaid_left-? '
                . 'WHERE id=? AND prepaid_left>=?', [$fromPrepaid, $panelId, $fromPrepaid]);
            if ($took !== 1) {
                throw new RuntimeException('hourly prepaid draw raced with another settlement');
            }
        }
        if ($fromWallet > 0) {
            $changed = DB::update('UPDATE users SET balance=balance-? WHERE tg_id=? AND balance>=?',
                [$fromWallet, $tgId, $fromWallet]);
            if ($changed !== 1) {
                throw new RuntimeException('hourly wallet debit raced');
            }
            DB::exec('INSERT INTO wallet_tx(tg_id, amount, kind, ref, note, balance, created_at) '
                . 'VALUES(?,?,?,?,?,?,?)',
                [$tgId, -$fromWallet, 'unlimited-hourly', (string) $settlementId,
                 $fromPrepaid > 0
                    ? 'کسر ساعتی — مابه‌التفاوت پس از پیش‌پرداخت'
                    : 'کسر ساعتی کاربران فعال پنل نامحدود',
                 $balance - $fromWallet, $at]);
        }
        $moved = DB::update("UPDATE unlimited_hour_settlements SET status='settled', settled_at=?, "
            . "prepaid_amount=?, wallet_amount=? WHERE id=? AND status<>'settled'",
            [$at, $fromPrepaid, $fromWallet, $settlementId]);
        if ($moved !== 1) {
            throw new RuntimeException('hourly settlement changed during charge');
        }
        DB::exec('INSERT INTO usage_charges(panel_id, tg_id, bytes, hours, amount, kind, created_at) '
            . 'VALUES(?,?,?,?,?,?,?)', [$panelId, $tgId, 0, 0, $amount, 'unlimited-hourly', $at]);
        DB::exec('UPDATE panels SET spent_total=spent_total+?, last_meter_at=? WHERE id=?',
            [$amount, $at, $panelId]);
        return ['ok' => true, 'prepaid' => $fromPrepaid, 'wallet' => $fromWallet];
    });
    if (!is_array($charged) || empty($charged['ok'])) {
        $out['state'] = 'pending';   // موجودی کافی نبود؛ در اجرای بعدی دوباره تلاش می‌شود
        return $out;
    }
    $out['prepaid_amount'] = (int) $charged['prepaid'];
    $out['wallet_amount']  = (int) $charged['wallet'];
    $out['state'] = 'settled';

    /* گزارش کسر از پیش‌پرداخت — خواستهٔ مالک: هر بار که از پول پیش‌پرداخت کم شد،
       یک پیام در گروه گزارشات نوشته شود و مبلغش مشخص باشد. */
    if ($out['prepaid_amount'] > 0) {
        $owner = user_get((int) $panel['tg_id']);
        $leftNow = max(0, (int) DB::val('SELECT prepaid_left FROM panels WHERE id=?',
            [$panelId], 0));
        post_report('💳 <b>از پول پیش‌پرداخت کسر شد</b>' . "\n"
            . '👤 مالک پنل: <code>' . (int) $panel['tg_id'] . '</code>'
            . (isset($owner['name']) && (string) $owner['name'] !== ''
                ? ' — ' . e(mb_substr((string) $owner['name'], 0, 22)) : '') . "\n"
            . '📦 پنل: <code>' . e((string) ($panel['panel_username'] ?? ('#' . $panelId))) . "</code>\n"
            . '🕒 پنجرهٔ ساعت: ' . jdate($window) . "\n"
            . '💵 کسر از پیش‌پرداخت: <b>' . money($out['prepaid_amount']) . "</b>\n"
            . '💰 کسر از کیف پول: ' . ($out['wallet_amount'] > 0
                ? money($out['wallet_amount']) : 'ندارد') . "\n"
            . '🧾 باقی‌ماندهٔ پیش‌پرداخت: <b>' . money($leftNow) . '</b>'
            . ($leftNow <= 0 ? "\n⚠️ پیش‌پرداخت این پنل تمام شد؛ از این پس همهٔ مصرف از کیف پول کسر می‌شود." : ''),
            'usage');
    }

    return $out;
}

/**
 * بررسی برگشت از «لیمیتد» به «فعال»: همان ساعت دوباره بررسی و کسر از سر گرفته می‌شود.
 * برای هر کاربرِ برگشته، اگر همین حالا آنلاین باشد در پنجرهٔ جاری «دیده‌شده» ثبت می‌شود.
 */
function hourly_reactivate_scan(array $panel, ?int $at = null,
                                ?callable $isOnline = null): array
{
    $at = $at ?? now_ts();
    $panelId = (int) ($panel['id'] ?? 0);
    $out = ['panel_id' => $panelId, 'reactivated' => 0, 'seen' => 0, 'error' => ''];
    $prevWindow = hourly_window_start($at) - HOURLY_WINDOW_SECONDS;
    $prev = DB::all('SELECT client_id, username, status FROM unlimited_user_hourly '
        . 'WHERE panel_id=? AND window_at=? ORDER BY client_id', [$panelId, $prevWindow]);
    if ($prev === []) {
        return $out;
    }
    $nowMap = [];
    foreach (DB::all('SELECT client_id, status FROM unlimited_user_hourly '
        . 'WHERE panel_id=? AND window_at=?', [$panelId, hourly_window_start($at)]) as $row) {
        $nowMap[(int) $row['client_id']] = (string) $row['status'];
    }
    $back = [];
    foreach ($prev as $row) {
        $clientId = (int) $row['client_id'];
        $nowStatus = $nowMap[$clientId] ?? null;
        if ($nowStatus === 'active'
            && in_array((string) $row['status'], ['limited', 'expired', 'disabled'], true)) {
            $back[$clientId] = (string) $row['username'];
        }
    }
    if ($back === []) {
        return $out;
    }
    $out['reactivated'] = count($back);
    $pgRow = panel_pg_row($panel);
    if ($pgRow === null) {
        return $out;
    }
    try {
        $client = panel_client($pgRow);
        foreach ($back as $clientId => $username) {
            $connections = $isOnline !== null
                ? (int) $isOnline($clientId)
                : (int) ($client->user_online_connections($clientId)['connections'] ?? 0);
            if ($connections > 0) {
                hourly_seen_mark($panelId, $clientId, $username, hourly_window_start($at), $at);
                $out['seen']++;
            }
        }
    } catch (Throwable $ex) {
        $out['error'] = $ex->getMessage();
    }
    if ($out['reactivated'] > 0) {
        log_line('info', 'hourly reactivated users re-armed', ['panel' => $panelId,
            'count' => $out['reactivated'], 'seen' => $out['seen']]);
        post_report('🔁 <b>برگشت کاربر به حالت فعال</b>' . "\n"
            . '📦 پنل: <code>' . e((string) ($panel['panel_username'] ?? '')) . "</code>\n"
            . '👥 تعداد: ' . fa_digits($out['reactivated']) . ' کاربر' . "\n"
            . '⏱ کسر ساعتی از همین ساعت دوباره شروع شد.', 'panel_health');
    }
    return $out;
}

/* ------------------------------------------------------------------ *
 *  کارت سلامت PDF — فقط برای تاپیک گزارشات (هرگز برای مالک پنل)
 * ------------------------------------------------------------------ */

function hourly_card_array(array $panel, int $window): array
{
    $panelId = (int) $panel['id'];
    $settlement = DB::one('SELECT * FROM unlimited_hour_settlements WHERE panel_id=? AND window_at=?',
        [$panelId, $window]);
    $rows = DB::all('SELECT * FROM unlimited_user_hourly WHERE panel_id=? AND window_at=? '
        . 'ORDER BY charged DESC, seen DESC, used_traffic DESC, username', [$panelId, $window]);
    $online = 0;
    $offline = 0;
    $tableRows = [];
    foreach ($rows as $row) {
        if ((int) $row['seen'] === 1) {
            $online++;
        } else {
            $offline++;
        }
        if (count($tableRows) >= HOURLY_CARD_ROWS) {
            continue;
        }
        $tableRows[] = [
            (string) $row['username'],
            hourly_user_status_fa((string) $row['status']),
            (string) ((int) $row['devices']),
            hourly_bytes_text((int) $row['used_traffic']),
            (int) $row['charged'] === 1 ? '1 ساعت' : '—',
        ];
    }
    $amount = (int) ($settlement['amount'] ?? 0);
    $price = (int) ($settlement['hourly_price'] ?? hourly_rate($panel));
    $billable = (int) ($settlement['active_users'] ?? 0);
    return [
        'title'    => 'کارت سلامت پنل — ' . (string) ($panel['panel_username'] ?? ''),
        'subtitle' => 'بازه ' . jdate($window) . ' تا ' . fa_time_only($window + HOURLY_WINDOW_SECONDS)
            . ' · ' . brand(),
        'meta'     => [
            ['کاربران آنلاین این ساعت', (string) $online],
            ['کاربران غیرفعال', (string) $offline],
            ['کاربران کسرشده', (string) $billable],
            ['مبلغ کسرشده', money($amount)],
            ['موجودی پنل', money(balance_of((int) $panel['tg_id']))],
            ['نرخ هر کاربر / ساعت', money($price)],
            ['اجارهٔ پنل / ساعت', money((int) ($settlement['rent_amount'] ?? hourly_rent($panel)))],
        ],
        'head'     => ['کاربر', 'وضعیت', 'دستگاه', 'مصرف', 'کسر'],
        'weights'  => [0.36, 0.16, 0.12, 0.18, 0.18],
        'rows'     => $tableRows,
        'footer'   => 'SIBILPANEL ' . PANEL_VERSION
            . ' · ساعت ' . jdate($window),
    ];
}

/**
 * ساخت فایل PDF کارت و ارسال به تاپیک «کارت سلامت پنل‌ها».
 * اگر ساخت PDF به هر دلیلی شکست بخورد، گزارش متنی جایگزین می‌شود تا هیچ ساعتی بی‌گزارش نماند.
 */
function hourly_card_send(array $panel, int $window, ?int $at = null): array
{
    $at = $at ?? now_ts();
    $out = ['panel_id' => (int) $panel['id'], 'sent' => false, 'pdf' => false, 'bytes' => 0, 'error' => ''];
    $chat = report_chat_id();
    if ($chat === '') {
        $out['error'] = 'report chat is not set';
        return $out;
    }
    $thread = report_topic_id('panel_health');
    $card = hourly_card_array($panel, $window);
    $path = '';
    if (function_exists('pdf_card')) {
        try {
            $bytes = pdf_card($card);
            if (is_string($bytes) && $bytes !== '') {
                $path = sys_get_temp_dir() . '/sibil-health-' . (int) $panel['id'] . '-' . $window . '.pdf';
                if (file_put_contents($path, $bytes) !== false) {
                    $out['bytes'] = strlen($bytes);
                } else {
                    $path = '';
                }
            }
        } catch (Throwable $ex) {
            $out['error'] = $ex->getMessage();
            $path = '';
        }
    }
    if ($path !== '') {
        $caption = '🩺 کارت سلامت پنل <code>' . e((string) $panel['panel_username']) . '</code>'
            . ' · ' . jdate($window);
        $sent = Tg::document($chat, $path, $caption, $thread);
        @unlink($path);
        if ($sent) {
            $out['sent'] = true;
            $out['pdf'] = true;
            return $out;
        }
        $out['error'] = 'sendDocument failed';
    }
    /* جایگزین متنی — همان محتوا، بدون فایل */
    $lines = '🩺 <b>' . e($card['title']) . "</b>\n"
        . '<i>' . e($card['subtitle']) . "</i>\n\n";
    foreach ($card['meta'] as [$label, $value]) {
        $lines .= '· ' . e($label) . ': <b>' . e($value) . "</b>\n";
    }
    $lines .= "\n<b>کاربران</b>\n";
    $shown = 0;
    foreach ($card['rows'] as $row) {
        if ($shown++ >= 15) {
            $lines .= '… و ' . fa_digits(max(0, count($card['rows']) - 15)) . " کاربر دیگر\n";
            break;
        }
        $lines .= '· ' . e($row[0]) . ' — ' . e($row[1]) . ' · ' . e($row[3]) . ' · ' . e($row[4]) . "\n";
    }
    Tg::sendThread($chat, $lines, $thread);
    $out['sent'] = true;
    return $out;
}

/* ------------------------------------------------------------------ *
 *  هماهنگ‌کننده
 * ------------------------------------------------------------------ */

/**
 * یک تیک کامل موتور: حلقهٔ A (هر ۳ دقیقه) و حلقهٔ B (بستن ساعت‌های تمام‌شده).
 * فراخوانی از حلقهٔ ربات و از CLI. هیچ‌وقت استثنا بیرون نمی‌دهد.
 */
function hourly_engine_tick(bool $verbose = false, ?int $at = null): array
{
    $at = $at ?? now_ts();
    $out = ['state' => 'on', 'scan' => null, 'closed' => 0, 'charged' => 0, 'cards' => 0,
        'settlements' => 0, 'reactivated' => 0, 'errors' => 0];
    if (!hourly_engine_enabled()) {
        return ['state' => 'off'] + $out;
    }
    $lastScan = (int) (DB::val("SELECT value FROM settings WHERE key='unlimited_hour_last_scan'", [], 0));
    if ($at - $lastScan >= HOURLY_SCAN_SECONDS) {
        DB::exec("INSERT INTO settings(key,value) VALUES('unlimited_hour_last_scan',?) "
            . 'ON CONFLICT(key) DO UPDATE SET value=excluded.value', [(string) $at]);
        $out['scan'] = hourly_seen_tick($verbose, $at);
        $out['errors'] += (int) ($out['scan']['errors'] ?? 0);
    }

    $current = hourly_window_start($at);
    foreach (hourly_panels() as $panel) {
        $panelId = (int) $panel['id'];
        try {
            $out['reactivated'] += hourly_reactivate_scan($panel, $at)['reactivated'];
        } catch (Throwable $ex) {
            $out['errors']++;
            log_line('warning', 'hourly reactivate scan failed: ' . $ex->getMessage(),
                ['panel' => $panelId]);
        }
        /* ساعت‌های تمام‌شده که هنوز بسته نشده‌اند (حداکثر چند ساعت عقب) */
        for ($i = 1; $i <= HOURLY_MAX_WINDOWS; $i++) {
            $window = $current - ($i * HOURLY_WINDOW_SECONDS);
            if ($at < $window + HOURLY_WINDOW_SECONDS + HOURLY_CLOSE_DELAY) {
                continue;
            }
            $done = DB::one('SELECT id FROM unlimited_hour_settlements WHERE panel_id=? AND window_at=?',
                [$panelId, $window]);
            if ($done !== null && $i > 1) {
                break;      // ساعت‌های قدیمی‌تر قبلاً بسته شده‌اند
            }
            if ($done !== null) {
                continue;
            }
            $result = hourly_close_window($panel, $window, $at);
            if (($result['state'] ?? '') === 'error') {
                $out['errors']++;
                log_line('warning', 'hourly window close failed: ' . (string) $result['error'],
                    ['panel' => $panelId, 'window' => $window]);
                break;
            }
            if (in_array((string) $result['state'], ['settled', 'pending', 'skipped'], true)) {
                $out['closed']++;
                $out['settlements']++;
                $out['charged'] += (int) $result['amount'];
                $out['rent'] = ($out['rent'] ?? 0) + (int) ($result['rent_amount'] ?? 0);
            }
            $card = hourly_card_send($panel, $window, $at);
            if (!empty($card['sent'])) {
                $out['cards']++;
            } elseif ($card['error'] !== '') {
                $out['errors']++;
                log_line('warning', 'hourly health card failed: ' . $card['error'],
                    ['panel' => $panelId, 'window' => $window]);
            }
            if ($verbose) {
                echo '· hourly close ' . $panel['panel_username'] . ' window=' . $window
                    . ' users=' . (int) $result['users'] . ' online=' . (int) $result['online']
                    . ' amount=' . (int) $result['amount'] . ' state=' . $result['state'] . "\n";
            }
            break;      // در هر اجرا فقط جدیدترین ساعتِ تمام‌شده بسته می‌شود
        }
    }

    /* خلاصهٔ ساعت برای مالک ربات — فقط در تاپیک کارت سلامت */
    if ($out['closed'] > 0) {
        post_report('🧾 <b>خلاصهٔ کسر ساعتی کاربران فعال</b>' . "\n"
            . '🕒 پنجرهٔ قبل تا ' . jdate($current) . "\n"
            . '📦 پنل‌های بسته‌شده: ' . fa_digits($out['closed']) . "\n"
            . '💵 جمع کسر: <b>' . money($out['charged']) . '</b>' . "\n"
            . '🏷 شامل اجارهٔ پنل: ' . money((int) ($out['rent'] ?? 0)) . "\n"
            . '🩺 کارت‌های ارسالی: ' . fa_digits($out['cards']), 'panel_health');
    }
    return $out;
}
