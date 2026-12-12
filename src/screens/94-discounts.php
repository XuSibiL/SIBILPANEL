<?php
declare(strict_types=1);

/* 27) کد تخفیف — ساخت پله‌پله، اعمال روی خرید پنل، و تخفیف مصرف گیگ */

function discount_row(string $code): ?array
{
    return DB::one('SELECT * FROM discounts WHERE code=?', [strtoupper(trim($code))]);
}

function discount_user_uses(string $code, int $uid): int
{
    return (int) DB::val('SELECT COUNT(*) FROM discount_uses WHERE code=? AND tg_id=?',
        [strtoupper($code), $uid], 0);
}

function discount_total_uses(string $code): int
{
    return (int) DB::val('SELECT COUNT(*) FROM discount_uses WHERE code=?', [strtoupper($code)], 0);
}

/** آیا کاربر قبلاً پنل خریده است؟ (برای کد «فقط خرید اول») */
function user_has_bought(int $uid): bool
{
    return (int) DB::val("SELECT COUNT(*) FROM orders WHERE tg_id=? AND kind='panel' "
        . "AND status='delivered'", [$uid], 0) > 0
        || (int) DB::val('SELECT COUNT(*) FROM panels WHERE tg_id=?', [$uid], 0) > 0;
}

/** اعتبارسنجی کد: [ok, پیام, ردیف] */
function discount_validate(string $code, int $uid, int $panelId = 0): array
{
    $code = strtoupper(preg_replace('/\s+/', '', $code) ?? '');
    if ($code === '') {
        return [false, 'کد تخفیف را بفرستید.', null];
    }
    if (!set_bool('discount_enabled', true)) {
        return [false, 'کد تخفیف فعلاً غیرفعال است.', null];
    }
    $row = discount_row($code);
    if ($row === null) {
        return [false, 'این کد تخفیف وجود ندارد.', null];
    }
    if ((int) $row['active'] !== 1) {
        return [false, 'این کد تخفیف غیرفعال شده است.', null];
    }
    if (!empty($row['expires_at']) && (int) $row['expires_at'] < now_ts()) {
        return [false, 'مهلت این کد تخفیف تمام شده است.', null];
    }
    $maxUsers = (int) ($row['max_users'] ?? 0) ?: (int) ($row['max_uses'] ?? 0);
    if ($maxUsers > 0 && discount_total_uses($code) >= $maxUsers) {
        return [false, 'ظرفیت این کد پر شده است.', null];
    }
    $perUser = (int) ($row['per_user'] ?? 1);
    if ($perUser > 0 && discount_user_uses($code, $uid) >= $perUser) {
        return [false, 'شما به سقف استفاده از این کد رسیده‌ای.', null];
    }
    if ((int) ($row['first_only'] ?? 0) === 1 && user_has_bought($uid)) {
        return [false, 'این کد فقط برای خرید اول است.', null];
    }
    if ($panelId > 0) {
        $panel = DB::one('SELECT * FROM panels WHERE id=? AND tg_id=?', [$panelId, $uid]);
        if ($panel === null) {
            return [false, 'این پنل مال شما نیست.', null];
        }
        if ((int) ($panel['discount_until'] ?? 0) > now_ts()) {
            return [false, 'روی این پنل یک تخفیف فعال داری؛ بعد از تمام‌شدنش کد جدید بزنید.',
                null];
        }
        if ((int) DB::val('SELECT COUNT(*) FROM discount_uses WHERE code=? AND panel_id=?',
                [$code, $panelId], 0) > 0) {
            return [false, 'این کد قبلاً روی همین پنل استفاده شده است.', null];
        }
    }
    return [true, 'کد معتبر است.', $row];
}

/** درصد و مدت تخفیف مصرفِ یک کد */
function discount_percent(array $row): int
{
    return max(0, min(100, (int) ($row['percent'] ?? 0)));
}

function discount_days(array $row): int
{
    return max(0, (int) ($row['days'] ?? 0));
}

/** ثبت استفاده: روی پنل و در جدول discount_uses */
function discount_grant(array $row, int $uid, ?int $panelId, ?int $orderId,
                        bool $notify = true): void
{
    $code = strtoupper((string) $row['code']);
    $percent = discount_percent($row);
    $days = discount_days($row);
    $until = $days > 0 ? now_ts() + $days * DAY : null;
    DB::exec('INSERT INTO discount_uses(code, tg_id, order_id, panel_id, percent, days, '
        . 'created_at, expires_at) VALUES(?,?,?,?,?,?,?,?)',
        [$code, $uid, $orderId, $panelId, $percent, $days, now_ts(), $until]);
    if ($panelId !== null && $panelId > 0) {
        /* قفل اتمی: تخفیف روی تخفیف فعال سوار نمی‌شود و دو بار اعمال نمی‌گردد */
        DB::update('UPDATE panels SET discount_percent=?, discount_until=? '
            . 'WHERE id=? AND (discount_until IS NULL OR discount_until<=?)',
            [$percent, $until, $panelId, now_ts()]);
    }
    if (!$notify) {
        return;   // پیام کامل‌تر در جای دیگر فرستاده می‌شود
    }
    Tg::send($uid, "🏷 <b>کد تخفیف فعال شد</b>\n\n"
        . 'کد: <code>' . e($code) . "</code>\n"
        . 'تخفیف: <b>' . fa_digits($percent) . "٪</b> روی مصرف هر گیگ\n"
        . ($until === null ? 'مدت: نامحدود' : 'مدت: ' . fa_digits($days) . ' روز (تا '
            . fa_ts($until) . ')'));
}

/** متن تخفیف فعال یک پنل */
function panel_discount_text(array $panel): string
{
    $until = (int) ($panel['discount_until'] ?? 0);
    $percent = (int) ($panel['discount_percent'] ?? 0);
    if ($percent <= 0 || $until <= now_ts()) {
        return '';
    }
    $leftDays = max(1, (int) ceil(($until - now_ts()) / DAY));
    $base = (int) ($panel['per_gb_price'] ?? 0);
    $line = '🏷 تخفیف مصرف: <b>' . fa_digits($percent) . '٪</b> · '
        . fa_digits($leftDays) . ' روز مانده (تا ' . fa_ts($until) . ')';
    if ($base > 0) {
        $line .= "\n" . '   هر گیگ: ' . money($base) . ' ← <b>'
            . money((int) round($base * (100 - $percent) / 100)) . '</b>';
    }
    return $line;
}

/* ── اعمال کد روی سفارش (پیش از پرداخت) ──────────────────────────────── */

function apply_discount_to_order(int $orderId, string $code, int $uid): array
{
    $order = order_get($orderId);
    if ($order === null || (int) $order['tg_id'] !== $uid) {
        return [false, 'سفارش پیدا نشد.'];
    }
    if ($order['status'] !== 'pending') {
        return [false, 'این سفارش دیگر قابل تغییر نیست.'];
    }
    if (!discount_allowed_for((string) $order['kind'])) {
        return [false, 'کد تخفیف فقط برای خرید پنل و محصول است، نه شارژ کیف پول.'];
    }
    if ((int) $order['discount'] > 0) {
        return [false, 'روی این سفارش کد تخفیف اعمال شده است.'];
    }
    [$ok, $message, $row] = discount_validate($code, $uid);
    if (!$ok || $row === null) {
        return [false, $message];
    }
    $price = (int) $order['price'];
    $percent = discount_percent($row);
    $amount = (int) floor($price * $percent / 100) + (int) ($row['amount'] ?? 0);
    $amount = min($amount, $price);
    $payload = json_decode((string) $order['payload'], true) ?: [];
    $payload['discount_code'] = strtoupper((string) $row['code']);
    DB::exec('UPDATE orders SET discount=?, payable=?, payload=? WHERE id=?',
        [$amount, max(0, $price - $amount), json_encode($payload, JSON_UNESCAPED_UNICODE), $orderId]);
    return [true, 'کد تخفیف اعمال شد: ' . money($amount)];
}

/** هنگام تحویل سفارش: اگر کدی روی سفارش بود، برای پنل ثبت شود */
function grant_order_discount(array $order, int $panelId): void
{
    $payload = json_decode((string) ($order['payload'] ?? ''), true) ?: [];
    $code = (string) ($payload['discount_code'] ?? '');
    if ($code === '') {
        return;
    }
    $row = discount_row($code);
    if ($row === null) {
        return;
    }
    // اگر کد بین پرداخت و تحویل منقضی/حذف شد، تخفیف مصرف اعمال نمی‌شود
    [$ok] = discount_validate($code, (int) $order['tg_id'], $panelId);
    if (!$ok) {
        Tg::send((int) $order['tg_id'], '⚠️ کد تخفیف در زمان پرداخت دیگر معتبر نبود، '
            . 'پس تخفیف مصرف اعمال نشد.');
        return;
    }
    discount_grant($row, (int) $order['tg_id'], $panelId, (int) $order['id']);
}

/* ── اعمال کد روی پنلی که قبلاً خریده شده ─────────────────────────────── */

function panel_apply_discount(int $panelId, string $code, int $uid): array
{
    $panel = DB::one('SELECT * FROM panels WHERE id=? AND tg_id=?', [$panelId, $uid]);
    if ($panel === null) {
        return [false, 'این پنل مال شما نیست.'];
    }
    /* تخفیف فعال داری؟ کد جدید سوار نمی‌شود (نه چندباره، نه بی‌پایان) */
    if ((int) ($panel['discount_until'] ?? 0) > now_ts()) {
        return [false, 'روی این پنل تخفیف فعال داری؛ کد جدید بعد از پایان آن قابل ثبت است.'];
    }
    [$ok, $message, $row] = discount_validate($code, $uid, $panelId);
    if (!$ok || $row === null) {
        return [false, $message];
    }
    discount_grant($row, $uid, $panelId, null, false);
    $fresh = DB::one('SELECT * FROM panels WHERE id=?', [$panelId]);
    $until = (int) ($fresh['discount_until'] ?? 0);
    $percent = (int) ($fresh['discount_percent'] ?? 0);
    if ($percent <= 0 || $until <= now_ts()) {
        return [false, 'این تخفیف روی پنل ثبت نشد؛ دوباره تلاش کنید.'];
    }
    $base = (int) ($fresh['per_gb_price'] ?? 0);
    $line = $base > 0
        ? "\n" . 'قیمت هر گیگ: ' . money($base) . ' ← <b>'
            . money((int) round($base * (100 - $percent) / 100)) . '</b>'
        : '';
    return [true, 'کد تخفیف روی پنل فعال شد.' . "\n"
        . '🏷 تخفیف: <b>' . fa_digits($percent) . '٪</b> روی مصرف هر گیگابایت' . "\n"
        . '⏳ اعتبار: تا ' . fa_ts($until) . $line];
}

/**
 * پایان خودکار تخفیف مصرف: بعد از رسیدن discount_until، درصد صفر می‌شود
 * تا نرخ هر گیگ به قیمت پایه برگردد. یک‌بار برای هر پنل اجرا می‌شود.
 * خروجی: تعداد پنل‌هایی که تخفیفشان تمام شد.
 */
function panel_discount_expire(bool $verbose = false): int
{
    $ended = 0;
    $rows = DB::all('SELECT * FROM panels WHERE discount_until IS NOT NULL '
        . 'AND discount_until>0 AND discount_until<=? AND discount_percent>0', [now_ts()]);
    foreach ($rows as $panel) {
        DB::update('UPDATE panels SET discount_percent=0, discount_until=NULL '
            . 'WHERE id=? AND discount_until<=?', [(int) $panel['id'], now_ts()]);
        $ended++;
        log_line('info', 'discount expired on panel ' . $panel['panel_username']);
        $tgId = (int) $panel['tg_id'];
        if ($tgId > 0 && !is_staff($tgId)) {
            Tg::send($tgId, '⌛️ <b>تخفیف مصرف تمام شد</b>' . "\n"
                . 'کانفیگ <code>' . e((string) $panel['panel_username']) . '</code>' . "\n"
                . 'از این لحظه قیمت هر گیگابایت به نرخ عادی برگشت.');
        }
        if ($verbose) {
            echo '· discount expired: ' . $panel['panel_username'] . "\n";
        }
    }
    return $ended;
}

/* ── پنل ادمین: فهرست و ساخت ─────────────────────────────────────────── */

function screen_discounts(int|string $chat, ?int $messageId): void
{
    $rowsDb = DB::all('SELECT * FROM discounts ORDER BY active DESC, created_at DESC, code');
    $text = "🏷 <b>مدیریت کدهای تخفیف</b>\n" . SEP . "\n"
        . 'وضعیت کلی: ' . (set_bool('discount_enabled', true) ? '🟢 فعال' : '🔴 خاموش') . "\n"
        . '<i>کد تخفیف روی خرید و مصرف پنل اعمال می‌شود؛ سیستم دعوت جای دیگری است.</i>'
        . "\n" . SEP . "\n";
    $buttons = [[btn('➕ ساخت کد تخفیف', 'ad:fin:disc:new', null, 'success')]];
    foreach ($rowsDb as $row) {
        $maxUsers = (int) ($row['max_users'] ?? 0);
        $used = discount_total_uses((string) $row['code']);
        $flag = (int) $row['active'] === 1 ? '🟢' : '🔴';
        $dead = (!empty($row['expires_at']) && (int) $row['expires_at'] < now_ts()) ? ' ⌛️' : '';
        $text .= $flag . ' <b>' . e((string) $row['code']) . '</b>' . $dead . "\n"
            . '   تخفیف ' . fa_digits(discount_percent($row)) . '٪'
            . ' · ' . ($maxUsers > 0 ? fa_digits($used) . ' از ' . fa_digits($maxUsers)
                : fa_digits($used) . ' از نامحدود') . "\n"
            . '   هر کاربر ' . fa_digits((int) ($row['per_user'] ?? 1)) . ' بار'
            . ' · ' . ((int) ($row['first_only'] ?? 0) === 1 ? 'فقط خرید اول' : 'همهٔ خریدها')
            . "\n"
            . '   تخفیف مصرف ' . fa_digits(discount_days($row)) . ' روز'
            . (!empty($row['expires_at']) ? ' · مهلت کد تا ' . fa_ts((int) $row['expires_at']) : '')
            . "\n";
        $buttons[] = [
            btn($flag . ' ' . $row['code'], 'ad:fin:disc:toggle:' . $row['code'], null,
                (int) $row['active'] === 1 ? 'primary' : 'danger'),
            btn('📊', 'ad:fin:disc:stats:' . $row['code']),
            btn('🗑', 'ad:fin:disc:del:' . $row['code'], null, 'danger'),
        ];
    }
    if (!$rowsDb) {
        $text .= 'هنوز کدی نساخته‌ای.';
    }
    $buttons[] = [btn('« مالی', 'ad:finance', null, 'danger')];
    Tg::show($chat, $messageId, $text, $buttons);
}

function screen_discount_stats(int|string $chat, ?int $messageId, string $code): void
{
    $row = discount_row($code);
    if ($row === null) {
        screen_discounts($chat, $messageId);
        return;
    }
    $uses = DB::all('SELECT * FROM discount_uses WHERE code=? ORDER BY id DESC LIMIT 15',
        [strtoupper($code)]);
    $total = discount_total_uses((string) $row['code']);
    $maxUsers = (int) ($row['max_users'] ?? 0);
    $text = '📊 <b>آمار کد ' . e((string) $row['code']) . "</b>\n\n"
        . 'استفاده‌شده: <b>' . fa_digits($total) . '</b> از '
        . ($maxUsers > 0 ? fa_digits($maxUsers) : 'نامحدود') . "\n"
        . 'تخفیف: ' . fa_digits(discount_percent($row)) . '٪ · مدت مصرف: '
        . fa_digits(discount_days($row)) . " روز\n"
        . 'هر کاربر: ' . fa_digits((int) ($row['per_user'] ?? 1)) . ' بار · '
        . ((int) ($row['first_only'] ?? 0) === 1 ? 'فقط خرید اول' : 'همهٔ خریدها') . "\n\n";
    if ($uses) {
        $text .= "<b>آخرین استفاده‌ها</b>\n";
        foreach ($uses as $use) {
            $user = user_get((int) $use['tg_id']);
            $text .= '· ' . e(mb_substr((string) ($user['name'] ?? $use['tg_id']), 0, 18))
                . ' <code>' . $use['tg_id'] . '</code>'
                . (!empty($use['panel_id']) ? ' · پنل <code>' . e((string) $use['panel_id'])
                    . '</code>' : '')
                . ' · ' . fa_ts((int) $use['created_at']) . "\n";
        }
    } else {
        $text .= 'هنوز کسی از این کد استفاده نکرده.';
    }
    Tg::show($chat, $messageId, $text,
        [[btn('« کدها', 'ad:fin:disc', null, 'danger')]]);
}

function screen_wallets(int|string $chat, ?int $messageId, string $filter = 'all', int $page = 1): void
{
    purge_ghost_users();
    $perPage = 10;
    $self = bot_self_sql();
    $where = match ($filter) {
        'has'  => ' WHERE balance > 0' . $self,
        'zero' => ' WHERE balance = 0' . $self,
        'neg'  => ' WHERE balance < 0' . $self,
        default => ' WHERE 1=1' . $self,
    };
    $total = (int) DB::val('SELECT COUNT(*) FROM users' . $where, [], 0);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    $rows = DB::all('SELECT * FROM users' . $where . ' ORDER BY balance DESC LIMIT '
        . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
    $sum = (int) DB::val('SELECT COALESCE(SUM(balance),0) FROM users' . $where, [], 0);
    $title = ['all' => 'همهٔ کاربران', 'has' => 'کاربران دارای موجودی',
              'zero' => 'کاربران با موجودی صفر', 'neg' => 'کاربران با موجودی منفی'][$filter] ?? '';
    $text = '👛 <b>' . $title . "</b>\n"
        . 'جمع: <b>' . money($sum) . '</b> · ' . fa_digits($total) . ' کاربر · صفحه '
        . fa_digits($page) . ' از ' . fa_digits($pages) . "\n\n";
    $buttons = [];
    foreach ($rows as $row) {
        $text .= '· ' . e(mb_substr((string) ($row['name'] ?: $row['tg_id']), 0, 22))
            . ' <code>' . $row['tg_id'] . '</code> — ' . money((int) $row['balance']) . "\n";
        $buttons[] = [btn((string) ($row['name'] ?: $row['tg_id']) . ' · '
            . money((int) $row['balance']), 'ad:u:' . $row['tg_id'])];
    }
    if (!$rows) {
        $text .= 'کاربری در این فهرست نیست.';
    }
    $nav = [];
    if ($page > 1) {
        $nav[] = btn('⬅️', "ad:fin:wallets:$filter:" . ($page - 1));
    }
    if ($page < $pages) {
        $nav[] = btn('➡️', 'ad:fin:wallets:' . $filter . ':' . ($page + 1));
    }
    if ($nav) {
        $buttons[] = $nav;
    }
    $buttons[] = [btn('همه', 'ad:fin:wallets:all', null, 'success'),
                  btn('دارای موجودی', 'ad:fin:wallets:has'),
                  btn('صفر', 'ad:fin:wallets:zero')];
    $buttons[] = [btn('منفی', 'ad:fin:wallets:neg'),
                  btn('💳 مالی', 'ad:finance', null, 'danger')];
    Tg::show($chat, $messageId, $text, $buttons);
}

function daily_report_text(): string
{
    $stats = finance_stats(1);
    $newUsers = (int) DB::val('SELECT COUNT(*) FROM users WHERE created_at>=?',
        [period_start(1)], 0);
    $users = (int) DB::val('SELECT COUNT(*) FROM users', [], 0);
    $live = (int) DB::val("SELECT COUNT(*) FROM panels WHERE status='active'", [], 0);
    $text = '📅 <b>گزارش ' . e(brand()) . ' · ' . fa_ts(now_ts()) . "</b>\n\n"
        . '💰 فروش: <b>' . money($stats['sales']) . '</b> (' . fa_digits($stats['count'])
        . " سفارش)\n"
        . '🔋 شارژ کیف پول: ' . money($stats['topups']) . "\n"
        . '⚡️ مصرف: ' . money($stats['usage']) . "\n"
        . '↩️ بازگشت وجه: ' . money($stats['refunds']) . "\n\n"
        . '👥 کاربران: ' . fa_digits($users) . ' (امروز ' . fa_digits($newUsers) . " جدید)\n"
        . '📦 پنل فعال: ' . fa_digits($live);
    $byProduct = sales_by_product(1, 3);
    if ($byProduct) {
        $text .= "\n\n<b>فروش امروز به تفکیک محصول</b>\n";
        foreach ($byProduct as $row) {
            $text .= '· ' . e((string) $row['name']) . ' — ' . fa_digits((int) $row['n'])
                . ' · ' . money((int) $row['total']) . "\n";
        }
    }
    return $text;
}

/** بنر نمونهٔ سطح ۲ (سلفی با کارت ملی و کارت بانکی) — همان تصویری که مالک فرستاد */
const KYC_BANNER2_B64 =
    '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAYEBQYFBAYGBQYHBwYIChAKCgkJChQODwwQFxQYGBcUFhYaHSUfGhsjHBYWICwgIyYnKSopGR8tMC0oMCUoKSj/'
    . '2wBDAQcHBwoIChMKChMoGhYaKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCj/wgARCANVBQADASIAAhEBAxEB/8QA'
    . 'HAAAAQUBAQEAAAAAAAAAAAAAAAEDBAUGAgcI/8QAGgEBAQEBAQEBAAAAAAAAAAAAAAECAwQFBv/aAAwDAQACEAMQAAAB8wA78wFEAAAA7TvsOvNAIAUEVIBU'
    . 'EZEx0UDIApQBBQQUBU5ACUAAAFQAAAAQAAgAAAA7Xg0N/L5+bHHIAWAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAqAoFCKgKAIoIKCCgAABQqK'
    . 'IKgACiAB0cq53rLffSbigaAFACgFoAAoIoVFFPPQCBFBABX+e+mBFNRBTMQUAEgYEx0UCAFEUAAAAA5BAzQClAAAAABIAAAAAAAcb94lyvoliY2igJ88fQ+I'
    . 's8UA3kAQVLK2tAgAQAUtKrdRXZf2zxNQC5AAAAAAABVQeZABAAAA1uS92zrxmv1eUsALAAAAAAAAAAAAAWgAAAAAAAAAoABUBRFEDs4666uee1NZAXUQAUC6'
    . 'ANABQC0AFADnnnJtUXlQEAUDpHtFA3kAkAEAII6pz2AQAACiKAAALyIgSgLCKFAACoAhAAAAAAADqaxbTVabzjGvVVxuPl9hieL1Sew1Hnu6rzCL9Oee15EB'
    . 'rBoc9o5c4BR1z9By+b1dTGl0E/13yWNh4r7X4pYF3uK8sOtgmNXY8r6N4f8ARXg2bULz77Z4R7v5p6pLa/OOl5jfV91Yr87l7Q7wqa2WuH958I9zjzjI+oZt'
    . 'YVB9LeLJn3/Qb1fDra29LTxFj06sMxqPQaSXzak22J1kAsAABQAoAAAAAABUKAAF6TnrssRQuToVEFLAC1AAAtFQtUC0AoBteuBMVQI4AyAADqu+kNlAsURZ'
    . 'AORWA50AgAACFBaAEASE5CaAIFCgABUBFSAAAAAAAAByZX7KWbbek943QXmTwie01Hz/ABq9tY8a2g5F9A8zM4BvBos7opc6BSfTPzN7NnXkPX0isMePajyQ'
    . '9Y8mU1N1p/OvfM35193gXET67z7hbrx30rzTWZH0Z83e+nhHqOsezqx+e/WPLLPVtJUxZfKs6G8evUT/AKPnXzh7lH1g11896g9DufJ88e4xfOszL79VeVWi'
    . 'enL88sanvkn56Cwrw1ABAAFAAKAAAAFEFQA6Oe+1uUULkAE7FsQUQAEFShFS0BRAS1QS3rnhJpRFlAKABtQxQUodRdgBBUBROJFaFxQEhQEAUAUAAAkOBJoA'
    . 'AUAFAAEEgAAAAAAAAAA9g8fvJr6D8L9H8NzRUTebb2Ou3mNVec2/EqZbq9Pm5vfYHeTQ57RJnQKAEtOa0UAQAC7pBd5U5kg2WNDUZhCh9gjYRM0BMhlazLtg'
    . 'AJ3u8CS+mY6kFW/zyVf1ncKNFTxRLeVngVAoAQAAAABRAUCgAAAFQFVyzntUuFQEAFOzplAEAKQVAAVAKEC0RW2uuEJpQFURaAKADgDNOzqhUNBUWEBqF5DA'
    . 'AAAUBBUUURQEIXgSAAAUABQAQRQCAHoZJTKtnXNgCiHfAAIAAiopNke6ZtJtfD/Xs6sk6hR4XnXWumQC5NJm7laYAHE0dmdNAtmf50fJnS641mnSVFxsS6lS'
    . '0M3S3G85LPa1uKW/g3y56m3zjPm7/otWtJSbzAqXlvYx52rmulp2NxntZcoNlVw9jNTllOnrDUqS2cuaYvu86z66BTNJY10oBAAACqItACAKI4dXIqFyogKg'
    . 'Qd8uWKAyAIIqWgAgAgqKgNXS8oTagAqFKqCqgUohXKnc0KhooiyCDUKgYAEAAAUKAKgKAhwqZoAACKAoACCAd8yo89pee6Z6xic+sbpl2ulO5erOmeJkNuMN'
    . 'QbLrpyqCVH3z5t6gs9uy3nSZtr7z4DfntPiefiABrIADjZSoEAAAAAAAAAAtvzVFiW1US7PHclgBCKAS4gt1ShRr8gSaTNhXeizQAEoAgAAAAAAACgXU1V2m'
    . 'jr+Patb5brlvt3WIL9lMWkSbHuYRYxN8mRU1gVHE6AuFEBRAVFBAARUtQGJoRCbUClEUAKFRbQUoApQGgRQRy85enN96lrl682ukWMyaUTNmkFzZpgzJpkM2'
    . 'aNKzqaQjNGoRMwaZYzBpwzJpysumos83GaSwrcediCkfXO9zwzcy7ajfXR1VXNzpl6weIIlZZJjMpvDkmE4ToUixnSh507j15Q0/JmjShmzSBmzSC5s0YZs0'
    . 'qJnDRqubNKqZk1HSZU1iGS51xWRLOs34AC8QAAs5KzvbuZ8mGNqhizaKmKNqpiTbBiTbdJh13IYY3QYU3SmEN2GEN2hhTdFmFN0sYKXue+fvzCPV+fXNWm5s'
    . 'sX6KeXVaxPmqpq+KoO5sTWGuVXWFeZe1lvnRTXjyHe1S+XGLshMabLlcebAMebAMemyKxqbMjDc7sm8IbpDDG5QxBuCsPxvnbPOzaZPfpYA6d1EAAbHo+r5e'
    . 'tzOsROPYQOngFJE1GW3cz7KQtoN4xwL5wCgAAAAAAEUhDqyl6s3qHj1tI9YxrEltl+555cWo6d8I9Mrllu+6WwztmFfwrKpJDW8J02I7JiOLb10xnPprkeZ3'
    . '5wDQAAAAARREUAAAAAAcaWXTR6HSc/qZ0sa/p8tAnOFjbLj8+F5hDXsAFBQAVEFABRBQAVEFBBQQUOTsaavSdy9KMVLWOtlWw3Nc1RF3nlvtEfm1fedaRuif'
    . 'z07hvs758HHOsPdR3SROq7PUitSozHB1ywACCggqUgqKIoIKCHVrnNOaZJxzZbVeu3CoXdvr/Op2fIQvRPPOukETXp7bXlufaN13m+tXAdPmHSaTPqZtheP6'
    . '1BSetBUYqaLaVe/g54VO358BRBQAARUCfBvsasLYqfP3qYr/AB04xmTreO7RtrO0j2McgcSOdYYV1EJcJ6asa+ZWqI2aw60OjXTXaWUiFPz64kPR1ZW8yWd+'
    . 'fgU1BFFQURBQQAAEAABBRFB9gmtbldXmc/RZ2mL3F/OZeGF9AAoqKCoqAKIoICqIKIiiiCggAIvK22sqpPl+gmZfatjxUOvLuyWPnSx7RiWrbmN9OcfvsR2d'
    . 'Xu51LgORKXhH984g8xD1nUWWkyHbQsWBxIb3wbAZQUEFBEUXkUtSxTb8/ExIU5/DQBgjyFbxFX6Xh+n3K0Renu2VMW0+fjxU6/Q5AzvR01xT8PrQhTr8yw01'
    . 'bY8P1071Hyj1C+HCUHtuJlofSZMG/N82rJUbP6zNQNHnOv5MBd+JBQEUEByF2Nc9w6xm5tPD0aTE1ltUZ1h5yC4W61j81010qN8uJYzysW5daUEATpeVVF5V'
    . 'OrCtktXVckWdJbHb2rXo5xrCKAAUgqIACCiIAACIoCKimtzmjznP67G2xG31+YxgF9IKACoCiCgCiogqogoAAJ0giKKWqXXH1RW5Ubl6quu7m9eTXUivV9lg'
    . 'uJ8qqcmpcZ8WPxJauI68RtZ64VGTrlR9npuunGuqnS4S51Jbjztc4SPNXigoiJ0ionSCCzY1c9Dj+ZBUnMBxU1c+239zzGt0NZn5fmiToPf9Ha6DP6B4cUB0'
    . '9/IqTejprmm4/WhiLv5mtkRpPD92kmPeM+hWTTnT8PB8o9j81z9fNqi4/VRsrqcv1/LoC7+QgoqCgl1UXuLYLSz+O6utu4u+djDZ6licvM7y2nfFz12yEtEb'
    . 'mn+3rLHavduJPPtROX7k1j6r07q8/K02mf6+eqVTfFx7mQ0R3WDmZCk6Ee0rXTkCxBQQChFEQBBFEQAAEAF1uc0ma5/WY2+I3GvzGLUL6RQQUEFFQFAFEFFR'
    . 'BQQVARQ5F6mruu7k8PoLSXcAto71bNuQHmN84/D7euayIiLY8x0zp1yVbZ607t89nrmoW17TzY31L04ZvmTH3xO1lWK2nKpJjO2WMCwhXjwA5iKKiKHN1TW+'
    . 'eeudbsuX5+8yvpkHX2fPd7zbqYZaN5hUXPychR3dJ2/T2ugz9/fNiwOn0ERRrSUl7RcPqwgOnzdFa5TVcP1ll6x4ztnl0Pm8WK9PrFr4ztL8vO07jGP0VdQy'
    . 'Y/b8ogprzIoAioPT6u15mb2vkY11XR+U47aY1iVw0WO8AvMixex1r+X9LncWdZ2Hn9dM/cvZ1VTZRk2jvBW099A6TEZ70XE+nwxJENevmfbCuZMaXZY1c+G7'
    . 'sAUgoiAIgqIgpSAIgCACABr8zp8xz+sxuMRuNfmMWBfUoKgqKiqiooCCioigAoiCoCKLySrzHWPKdq+H0HI/DOo1xHa3zm8xuxznnsbesmc9GJEjQY6x50yZ'
    . 'w9Vc7ZdkJ2QJGg2UbUzGP9IzXby5WXEXv45bIUkiO9ZbwJkS8mgJzEUERUVJMdJPRVqrXj+ctN55faX37/EcUt0gpn5IhUu2Viqd/wBNaX9BfvDiwN/Q5VFu'
    . 'tPQ3tFw+rDA6fNLinM9tqZy75fq5Apn6CBFc5NE1C6fn0BenyEUFAA65mx1p41Pw1Z18UuEhdcbwqciKljc47Z6zuLLl2zVhsbfn0y9nfc8ule+/xHCOlrHM'
    . 'jkjtSWFhxZsXSFmNbSdeWEVw9fzWOum7nt5l+pkKXDvZAGkAQRehzraM8vpYcDr8pBUsEURAAANhmNNmef1WNzhtzr8xiwW+kUEUFQUVBRUAEFAAARUAAdtK'
    . 'p/l7BniLOulpWmFXg51hXbK45d85ZX0nHbKXeouOe8xZX/PPpXuvpK1y+hFalM7RWJTG5Dq7iv1jzvixiev50Ze27iU32upK4dYcEUJkRRORUVBUV/a4N3Pm'
    . '9ASlt+XxehUcheKZ2ssOjHX7gim/VaX9BfzwYoDf0EAa09He0XH6sIDp80ADrlZqQ7DWdn2kKUBAUVBQQUEVCS/q7Cr5ZZOHdYa5lOFfKNDjpNsOMNy76Swx'
    . 'i9OO8d864T06z8e7l91c889C8vrF5izctnzrNd/P7K14n1qexx/I3V9Pp6DS56YJt2N6vCNdreY+1J0l11lW3tyBNiKIlzT7bn7J2YuMTn2cgd/hiKiACIAA'
    . 'Br8zpsxz+qzusNutfmMUoX0iioKioKKgoIoCAoIKCC9JwvYLNg2OO1OzNj59cd53sgOmjzu1gsVfPt1PjwunG86yfNm+1XjVzy6+vnK+X2ERfJ+vL0LjzBv0'
    . 'ef1JPLUs9Qj+d7LPTLQ7Cr7eXpvtdY6nRZu45CsIDzoKZygAIqKgqCIqKjjYs5IKTPbapegilIAtpf0N9PBigN/QRUVrVZ7R53j9SEB0+cAKoKoos2KCiorQ'
    . 'AoCwh0q8iiz2HJ3PnULy3eTvcTkk7uDrvL7cPrNAxy6Qa6fxN5it1tZ0znmdhMsr9vGf49OaqxrrfKo+6a9XjxPet6sy67mRm+Z2m3y3TECn0VDrm05wu+Mv'
    . 'hh/Szre23o4Tsm+BS5nbOkjcfq1cNU6/JQ60M3Ss+gUuPblQO3ykAQANdmNPmOf1G9zht1r8xixFvqVUVlVRUFFQUEUAAEFVxOegZROkObGvlZ7Nw59Rj3dH'
    . 'PNkr0Oi9F8XvoNGzXcusqto6/ri7jU03R+z50HLrJakxcq7z/c0fp45tbZd8a524fXNVHosfeMpRazKb4I81105OyoVlYcIPInDqDadczQAIKioioqIqKgqK'
    . 'gqUgCiKFnf0N9PDigNfQRUW61mdvqHj9SEIvT5wqKoos0KDSgrQA0AqnQTQAqCoy7a0k/Ga46bvnESVL6hccyvl/XhUljj+vPmg9n8h9nz6W+q9lTdzUbDxf'
    . 'SenwZHLSZ28zvWU8ObV9+LLU3OdvFfWucvJu5dy2k5emHiPRcD14QOuF7eRyaxM2it9Jj2ADSc9oz00qMJ31sM+hq0rs/wAvq6DLRE6/IQDp40AQANfl9PmO'
    . 'f1G93hN5r8xiFC+lVFQUEXrnpkBUAA6R9EFGEAERRUAVytuI3L6MKJI7t9N01bb/ADfpVWG9Ph6mf869hxvq82S1sq9z0rr5mV4/Y/Ckw9Zo6O/qfRzz9Nuc'
    . 'Z6PCzoK70vWMzcZLV8vW15p6n5T18/T7bnXzvS+mNcUBc8AARt3lWxUmhFRTnpBEVFRFFRFLURRUALS+ob6eDFAa+igF1p6O6peP1oKh0+YoDSqizSqitioq'
    . 'gLKdJ02IoqCoCKiEmLaZzUJ6r5fzwllHtrn1F+I/8z6fcKTyrFDfx+kzUy1mdcUt+7wy24135/Q3R3Ga9XHhuRI6c4VDrXMazl67zZm7+R1nTXn3oeF7+ag7'
    . '647eN+VHL05VFnpAFBUOeXOHPuTCQEVLhBUZQVLlAEADW5fUZfn9Tje4Lfa/MYhUW+lVRUVUVlVRUFBAOhzoHMEUEAEC3lRF21Vb3vzv0XlHewwvfy+2yUXw'
    . 'exeHG1jtS0bgSX3BheuYSHJidNQos/nvzrFsUSu7n9ERx5u5a8k9X8t9XhXp7R6xS8Iu/AoEyAIALxw600IqSiKioiooipagCoAqCoWt7RXs8GKENfREC60l'
    . 'Nb1HD60MDr81QVRUWaVUVsVFUVOproB0AARQRFVnnZY7ec5DtbO583r8XtN7P9nyUlSOeXZG++u/FvtxO3HhqNS9uWhSPMc2novPx/vY7PTo36H4rbbvHblM'
    . 'm0nfLpp5+SOPTeGE68/fY4K5i4uXtZdhy6Q87qc1js2oXQAoBRz0jPCKl5iKiCKMoipciKIgBrcvqMtz+mm9wW+1+ZxALfQqoqHXKoqoqKAg808igMAAgAiK'
    . 'WoKku91OM03zP0WdwPoGR632JplzzHETub4XtETpEOUVhruK9G6bjit9+faqubx0cqM9pvMLzPdZX1fN0sW8o+Hrzyh6vhKAyAAAHHaK0BNoioqIqKIqKgqW'
    . 'oKgIotpe0V7n5+JA39JAGtJTXFPx+tDVF6/NFRZVAaVUVpRHJeO7e3XIr6HbHksn2qfrl45cejprnkbK/wC7xj9ucXm2Ot6yHEXUmlFfKHBL3yiNZWDtKTtm'
    . 'VYVFvnlVZLdeY+T6SOMOfa+ay31ypIOrjpDnWehAGuuZvlEMb7nVpLNIq89vMdJx6wYukk8u2STRtcumfS9Z52nRxuBFRBFS5EVEAI12V1OUx9I3+A3+vzOI'
    . 'VFelQLFVFRVRZBUUV9l64BBlUVARUoAURUiw9Q8e9F8v05tPs2vH9Rl6RHmTttzOlFLEbeVMYzqYm+1ZD7a654vqi33hxRM1OV4rhxmZ25edzizvLqhv8Trg'
    . 'oHb5YAgCiAAANJ23OgioqAKgCoipaIqAiotre0V7nwYoE39FAGtJTXNPx+tCVF6/NFRZpRFaXXZH3BlqzK/fmskoXZ5rpaO41e3mnb1cU5xQXneOa92n1G7K'
    . 'xWyk4vkIMw5ZURJexpW4jdhxrDTqrrB5J6x5Tj0RVjv/AEvOruwk+H0YjrTxenOhRxr2+c54S3peTOkQemmOunBtbCvzoHFsbXk0TlCE5LDGuXKvrGp2ctjx'
    . '96ZBfN3RFLEBZNXldXlOf0TfYHf7/NYgFepVRblVRUFRUAI7dYfuFAZQAEBRFSgEUfYSa9nXx6d4fr+rJn9Dw9PPfHXPp2nNXVsMqncTlq7iN2DPaRHjnpzd'
    . 'ITqPcdNqj7LHfk1Ih0TNbCDv8ZQGQBBUBUAADlp1mdABRAVEVFQC0RUABbO9o73PgxIGvooBdaSnuKbj9aGqL1+aKE0oDR7P4z6tM7Krs4OvM1U3LvH21dhP'
    . 'TXJhzvn0eJ9WHue+eU51nrlDWU6551DposVFjj/Ksava1rTV3EiNRLlw57Dfnfo2J0xr8aT7Z6W6kb8r9lxhtc6y8Hq9/T/FTPehYGzhWe/Vx7XgG3mO8dLG'
    . 'ZQt8t6tcn1nWirqyRVjVz4EtlvqSw8vXN5P0Dz708++ZdTx6RgPH6UARFQk1uU1eU5/RN9gd9v8ANYoB6VVFsUBFVBFEUV5h1nsBgAEAoEFEVFEVFATPXW+g'
    . '+Le0+H6zaieT19QpnVlVE0TerQxb+HrrSs3sfeqSVYSOvmprNzhhW+mt5cw218x9HldUN/NUBgVFABAFEAUBBGXmZsBGgEBFRRFS0RUABbS9orzPgxQGvooB'
    . 'daWmuabj9aEqL1+aoE0oDS+ied6yT2RpWM8EXnOrfp5jCm/XucJutRx3g6edvrjrpkYkNM8Q+ZktI5cuVnpFqmzXfSbQJwHJ3HHnYEKLnKaqjmfMJlfZ+yaB'
    . 'zOJ5eupcyUfnvu9oF+h5d5jO22eV647c+046VESPjffKJN9q2sPryact98x6Rbee2Pg9XWOlxfVwnZ25p/H6EA8/dAERUWNZlNXlOf0F3uC32/zWJFHpFCxQ'
    . 'EURQAkO+AknM1yhgWghQIKFrJz1oEu2G6tJPNMeneaeief26NIsj5n0++2+7OuOyytpNY1u5GXcN9cxOnGdQaG947GV64zVFBc7/ADpJGW8ZJH6R45ds5HWZ'
    . 'hQRFABFQ5a74nQTUS8ebFgm/WoICKKgFIAtpeUd7n5+JA19JBC60tNc0/H60JUXr81QWaAGlt6hyPodrpZ56jz7c+f8APux1fzc9cdtc7edOW1RXO/jaQTc5'
    . 'VF1zERLOk5VeBedWDW37mbSluzbWWfRqNyBAiym5nxTY5Ww7asJ9bzczlj2WLlHmL3086lvRry3nEu4nXnWc2UPUi8zI82310WcgL2qFicnMqoLKnfKotVY1'
    . '3y/eActiBYihGsymrynP6C7/AM/3+/zWKAelRFsFBBUBb6g1uPPm4+9wyJs8TpGaMn1+uogXTmjjtY9ZSyae9JXMfhJHEqQtZ6fgN/x7aWlu4nzfqOvZqx1L'
    . 'fqCtxNiswtJsbiPuPNRTth1pmt6YlvN9anmoddvBwSOrIwcx0/FkrNmQHemG1kxcedQGRAVt+PrMY0FFc+d5+XHBen3EABFQAS0ALS9oryeDFCmvpcCjWlpr'
    . 'ql5fWhgdPnKBKoDSqhL7jc5LXTzRsDvqPn6Mpd3ld5/XUWqWvbhZdN9er5/LffPTKIG8cipYCg2vERqatbKsfgkNZcXqbTEG4cZdj9cWeXQryo73pE59PAc4'
    . '4WR3HEmSKnrlvRrnDGuhHeuLebmZXl9F1Vk3GqFqSenkQdNZcOmFTbZvUrO7Kr7Y6CXrMCB3x8f6QAqAMgEazKavKc/oLvsD6Bv81iAHpFRbBUBRCFVBNNZ4'
    . 'e3z4qnuzp769TnpEW8lQL0vq+XAz7eqC9YWnua6yO4EqEvXo/mXo3Htsee0+b9Gqo9TFvSi64pe/G6Zo+OvO/aqF1LdmDO1hubw9nfbTsTU8+ET0/OckMOWO'
    . 'QpDRzN56lV+O70zOgzYM4KCZwvK8NHpOOt+fz6mjDX0BF0aZzn07GTz0gG/aIqAAtreUd5n52KFN/T4VBrV0V9Q8vrQQOnzlVFmgBRUF9M33lPqeeDLclmK6'
    . 'AzH8n0O9dhqH0eb1dM/f+nx9NdtdMuciXPRz1cd1NkS5+bZJTPXfWo2nTdz0jLKSyldstOIstcg8uK120Vb1G9Xnv65t7j1ic2ltLj2NTmOmeU6464DlM3tO'
    . 'EV1WUle6jqSbGn749riZlVkmxOTtzcmwHoqBU+T9EAEFS5AU1mU1mV5/R59A8/8AQtfmMMgPUoi2CoA+wsa2qZs8+HOJsYN65tVL6Bxrqzs6tZqJxy1PTJcY'
    . '7VqLPZEi9OlZ6PjvRPL7ND1x34fa2y/xK3SXZq4KNu6HvzpJUhzrz47VdTl1O5eaqwqLnI83dT6fAodb58PqAic124wiWHDFhvMJJsLHEbVM3pEFRxN5OEe6'
    . 'pcxj5mqxsZN/TANekAACLW8pL2fOxApv6bait6ug0Of5/WgKGvnioqgKqALee3fPf0Djlx55u6/j0xeisG+XpztH6LN68fPfTITvo8sht5jtwadRNDvikub+'
    . 'HAWWc3IYSHa89awxAtU1mimyl1IMh7gcbZSag+db/Ad9PJ1z7PMCdBz2QNucytJ2TTbb7c02nRjXCdEvCizd3MHPzP7mTdN2nxvn+eUnpnmf6n4Cqc+/hAVF'
    . '8HsEVARSxFCNfk9blMfRb9D899E3+XwSKj1KqAoigCCgAqEdux1Z6lwL1t+G21PRxw5zXDrTcSuozh2y4HOtyM3j6fVnqC6+b9F1pzmRvhUu+Y3dVqRm169H'
    . 'JvtHd5RtyKjFbLpd8oUd1z0+Hjrnm5XhOKVEcE76Dp1hNSyaiS7mEIvPmIqHb8VAAaEVEALQAAIt72jvnzcOBv6bap06a/O6TN8vrwANfOAFUBQlep87lPUE'
    . '58Xp547a49h1vteuFSmWX4baSKyd6fPP7r3/AG/Mcea79Xk7ROMnOU6TjmI9jbrBH5dnUo6eddZHxKY3rYFA3jt0vC9M9sSXPR56/qf36ONcs6H6POJ2d+Ed'
    . 't5u65Okl446n8e1bxsrTx+rzjn1B7j0wdhr2/m/bbsIEH5fNrCIfq/g9xZ9PqqIeT0qgAAgAbLJ63I4+inonnfo+/wAt59z1w9aiKqiCKICgCrutBN+SJ69I'
    . 'rxiX7FJrw9z29+68OX2/mzxd32YTxxz13qPJZfp/Gp52ehd6mF0tr3z7RUlJnUVsqumLOPLeTLR7zP8AzfrrT95/6vzbdqt59vklxOXkVl81iPxKTNg8z28a'
    . 'ZHDOmOJXWUDmx6KubKIiNTkzIJMM2Gk3rKAWVbz0IGQBQAChJcX9FoXzMFz1zv6vHfPTrsM3pc1y+vAA180VLmKfXbu683aHJRPH6euW4eer8ODCvS2Mdz0x'
    . 'tOcY4bHjLTVtp9LKq4rO8l046pjzXv6HyNrWZyNm3NC4k077N5p6B8/6Urnrnzeqsi29fuVlPqW+mMlzbwu3Jh1xdZ5VVOlRBKC3qt8qdXG+/jkSIHXTFrrK'
    . 'r1Tj6KaZNi/P+j2onPTxx3cDbiK1Bkxb0iYn0NfX5fKKj0jzz1eNoUVAAAsAI2eQ1+Qx9A9H839I3+X89565ewAFEBRAWRGdX6CgTWLrOSJFVx3Mt6ex6SZM'
    . 'gSevF1O281OVi7w7X1kvSxOI1jMvieOHBDnIs3T5vY0nXKX1XZ3FNQ3VB8v7MfPWFZ9r5Stqerj06hcCHNLynOddNqmdcgudHfdjlVpYurUo6ljaTGJWLLn0'
    . '7h18hW9z/TFnS2dX56oJ5NKItAEKqKl1os5pL8rz/jvjX1+e+OnXbZbT5fn9SCBfB17p497Z5O3PRz4/WrDfF1EgaV1c25fNpU2HYUuV2lZvWNd0tL25qkap'
    . '6+Wzpjjr517b5uHhtQjyQPSPMrnz+v0xYU75/wBHhmQzUJqwi6MU9jT9ebZ2nblx2dXPLDkOxmrfq+vlRVTr5xUDa+ieEbTye3e8ZaF5/dr42ZjzWu6xyVtn'
    . 'cLJZ2PdNMzuw44W4WFNTefK6j27I+rx+fjzPfiAWCosu0xuyx2Pfz6T5t6Rv8v59z1y9gACAoElY8p1pv6AZdj5cPMw7J/ePuas1b63zlct8x0vKdMd8oid8'
    . '8c2OHK0IiL30wg6w+1YKy7rFD5n6J5X5fZPQ5+p5+7Wt9T8nbztnet+PtgG9JnPq+No1Of2jovPTHXKEr0qvTnu7KIzbxqpLLjip5mt3KzXoHk7ZnCa3J+jn'
    . 'MeiRcR+JNe8u6xVTORQgVFS50uZ09+X57x3xr63HfHU67XLabM8/qwhDXzrv2vBbvxehOeOfN6nkaJXeoq1IbaaV9qPFa7g9c7qsvtbxlqXc5v0eOqb6O3kZ'
    . 'R7gb6OB3pns74ULf0Dyd7h6vXm6DQeH3NN98TpFqraB0zW8y07cmWZFTrn1TR2PR40A6cBBABRFAVU6WZp5Wy8P0ae0mMef1VtPput5zDGwblpbFmO1adV1q'
    . 'nDycpWeTew+f+vx5kD0+YVFt2mO2GP5/Q59I829K3+W89ReXsARTtLmaYbHJ0Y4kcnuhElxR+b3+ez2ZjbGHN6nR+a+l9vK410nTiLyb51nFvxLROXYtB1d8'
    . 'WxneutykftFKpq4Er7Drm4zXkfsXjfn72/D7f0uUn0fzjcfJ9jrEZ75vspn4FL9352vq7LMdMQ+jn1cukQFbEzoAzV646sXleR63oVxp5kXUdiS4nk6EiOcd'
    . '2Ne7JZgqhjCiKW+nzGlvzMBx1zfrcKit7HN6LO8/rQZMadfne5xWWfl/Ve6RzNQ4iEpuulVxAuJFZdNayuba0ed0fWmk9ecuG7EucS/Ha9fy7Ahu0/zypxw9'
    . 'xArSVPj9xzrRZvrOvUXfLNL5PdqI3XfH0tvx8Z14SKflPZ8856Z3hOUVEXpAReRURJZvqMfS+D6LjTzPm9PTTKa1IGurnrg5VU5WhHehtF41ImF3GD9Xlzgi'
    . '+nyCoGxyOryePop6V5r6Zv8ALed89cvYgPra9PwsehpU5sOOkPZLOpsmcnUa1jh7aml0nWOkTZ09t6/A6303284vJvCnKXPfIqtovOrzE76zrqFOYoed4srL'
    . 'kGaXxj2zxfh1t48lj6fDgspON0vGijZtGu2xVJ1pYctJzZllYlnCphbNjGoiWrNkBeZtREfbG16DlU61lyHOgeLsdcdcduTa/uztqzq5zVUMy30ma0d+bg+V'
    . 'S/V4EG9fn72i5/Wg9cmvney2WS2vy/o88vN43z20K8kdLHuWuV7Rnhe6Gxqek5qbhvrzgEd+zP1ttXen50NeutY4c6YWR3FIlt8dWSmnEWI5G7seTlC/vcR3'
    . 'y6uR+W+nPrpmUhFfYrvpvkc55RFRUlRzlV90coHflfatK2q0U1UQtc1qUM6VEH3asLRaucknthCYQ1lPPdvjfZ48igevxioLrsnq8nz96+meZ+nb/Mec89cv'
    . 'YmiqLzPaLF2Or4+jzzn05jh6PIm/ZKXpyn3dTbduHFPIy2eto1XRuff0NcHuPX891rrjtx7TrjWBF6s47WolsuaTq256jc6j/Wfetu1oZMWDlJcazWeM+zeM'
    . '8O1yw/H+j5pk2nSW3WlbzvVZcLNTHznPPpqmsyRd10dN52PWKOO9hOwb0sfS5mb0zrWsl3x6XzdY3ZC7b79PF6BMd8PorO9xfeP0eUd+1Rc9PLG9FTeryVoq'
    . 'Z42uizmgfPw6Br6bYDeqpLuk5fWggdPnbn0byf0z5/scjNL5vY6rTOpK5qodXzVP1U2Mw1qONcVu8XHMZzWK+ubr+/kUDp52WJTVddx3xOXSGOXwV7noq3mp'
    . 'NnPXSHLLnJwL1XE6LNiEy7wIrhXB1yiIoCiL6D1Wa35/1pNvDXz9uuQscTnmzrnjmh5vpTnrkjMvQdGs1fZn2eKlizoXo8aCE1rcprMnj39eoeX+p7/M+bs6'
    . '3Ycfo5rcyk8f0Vb6a4+hxth1pxTq5b57iW5Gv20n1+WiqvQF9Hj8y2F3324OtdJ0w2611QHVwjfXMdt9M2vL21Yitt6zI5jO2L3Fesb8M918L8/qt2X2vped'
    . 'S4s+eso1fx5aM9CpefTL8+g0ZmkU6Y5FSUAAAOuLbl6eS2u/iffoqH1ql83zfNdFe7P6fKpueV+d7VbXmaOCLdHHLvo4+eZ72TJejwZvQ0t11+LhkVNfS4Aa'
    . '1dHeUPL6sNA6fOs/Y/GPZPF6mZcWf4/c227GpHWVskMss0423zRSWNZ1xW9S6nrxiQOT0eHsRWU56QYHW6dG+w565HuuHCtkxnk75VF5VVsQUjidBmkBUK74'
    . '65E5XoDtDgBD2fxj1Xy+y5hwmfF9Kc/Ej6lwUalzzCkI86wVNIXMd1T8ftzbyGtxfq8Ve9Hm9/JWipnpsMjrMnz+gvtvifuGvzU/lU+T+nXiJEnSdWtt3bKd'
    . 'xumZ1hnKxd4zmrOWS9Fl7w5aVsX1eC7cZf8AX85Wlb6Zc5VblustO4orGWiV7kzmmxxNZr4l1xpCjW3FzXWbXVL4f7Z4p5/ZcxpDP0/Hy1I50YXvnOk6QzUe'
    . 'bRWeXeV4OiXg75yROhebaqXh6tReYlz4f3/S5Ddv8/zwu+Yvo1KYqafTSR8xJ3m15ou60TmesKtu4btkrI6bN+v83ggO3pbBW9dndNmuX04DrVvv57vofnOl'
    . '8/bbutNfO+msdlvWpgymsOMR63cso1LF6YuWqtzWJeJt6n0eLl+O9vi6gSioBz1zXCryODfQ+IhBeZeTsVFABEVDmZFlleqFz0iqqdAHPQcHSHNjXkvo+qoL'
    . 'f5f2XUYWac44SyHzPU755QaivVO8iMOd+L2F12H9Hk5daXp5nok6A1rspqsry+n17n4V7vv848vCfH/Tv9MrcucopynXCwsvfwem8fPucz6fLp5/n0qX0CFh'
    . 'HPR5PWV8z47+T07nytnT1nvx9s9k68TbPcF8Iak94Z8KVPcmPFJNesNeR8Hq/Hl4vqDPmpN6jNtOYsl2va7YuEqk3mz5rlLLurWy1WpTUtWq9FnEHpZiRFJK'
    . 'MlOjfR1ynEvrVr4zrfj/AFdXU5mmz0v46eh50xYdnDpDODZuLNY1mJKb71JGd0ef9f57ztFTv3bVFm9lmtDnuX041swa+c4Mx869m5q7T5n1qwRi76r7Os6c'
    . '6+unNduFfGsKDpxnMwX+vncZcbueXGukkHIvRyoogHPSHIqDyCER9l5OhBVQAQSupEd2IfXD1gqEKItCdcgghyqdnqjuEtPn/V1vWPtMdbviK/HfTfI/1Cj0'
    . '5Wccd+J0y1vnXUTrfo8S8ONa5vs9uLoMrqsry+mvuPh3uWvz7T8dPk/p5i0zJfJn27dAzn+bbLmsmdMdVVlH3z85ctqX2/N5b743yd6b6Xo5EQChUBUAQVEJ'
    . 'MaRLH46Q7VFBAB5l04ZdbFVVEUAADlUoQWBFQUCgRYVOuBvrntehOkS2rPROPovLCE5876LzEepu7Xmkc65tGoa6w9y0XNhWSoHq/P8An/PXPb0tqhN6yqsm'
    . 'eP1a44638zk5bS89D8h0fm9mxjNNeb2RYSxe/GSyzV9ObtN3z28qiJcPcCNIoU4vHUiryJ0vKHRyCoA6icqy632nQhXSIAioduNrEZ5p2gUBeVF5VBOVRTrn'
    . 'sO+Gc284qeMdb7RZbQ8PRbcMJz7uRkibz2rPXTl1SS6Dpw564Xt5nm1bO+xo1eT1eU5/U69v8Q9sv5tFicfK/T2DlcVZNweUncQCq6qsI/fLnWfd3iuppkH0'
    . '+HtA3yOuQ7OVBULFEBRFAAR9h4YTrlewEEVAeZdjjjri1xUUQVARUBFEQVAAAARRZVb74OOk7hezlHPSvMNLx9GxhUM/zeuVZ8vY3DZkpqxOZaakCedr3U3V'
    . 'F6vzmF5VO3r4Ab1EeRF4/Vq1556fM65WTOkNZrDoS4JlJZ5UZ4lrUInLVelkRAJ6tV5PCD1NEhE0IRNWoJOIgk4InM0K7ub0kAsVqtLLmK9LAthLNUqnZpJC'
    . 'JwQScVASwCuLHuKxbIKzi3QrOrRVj6vN2vHu7xGam5CRudZmMNRrmEzZJ05VpYt3MM64vJxxru40+S1uS5/S69g8e9a1+arXocr5/wClkLTxLy0LWcgdPPq2'
    . 'somroFp+tJDDC6xHp7tvpwqy1XWaktwqS2VKhbcKgtxKguAqEuQpnbXqqJL4WjW8Eoy9Ch7uwoE0HJSLdIUxcoUxchTF0pSF4pRF6FCXwUPV6pQcaEjOuXoU'
    . 'aXySUd32s33oKaVw72LtO1jVv1SOXVvzD6dpHcUdLilmwe/5/CoqdvbyqK1qoU6v5fUrDm235iIRs+05H75o63MjPszxdV14xgTXmUQFEBUAAKAEAAAAAAQV'
    . 'AQAFEFUQFEEVABAZAAQLABBUAAFQAVAUQVQIFQpRAVUJe+mum5bXD+e8LpE14dXktZk+f0V9d8i9Z1+Yi1U/HeT7k/uRQ+n4fLAmvRylxaZ5ZM11dVEON69A'
    . 'AoCUoIKICiFAIKgKKioCFKICiCioACCiKAAAgogKICiAogKvKiiAq8knSICiEdLyp0vKzPRyovXCySZ1U5M6iRmtDw+rIh2Ff1+LhQOvu5VFutVXWFXy+tXX'
    . 'VLa6zBbUvKVoWb3j+hqj0bznPUN1U3n59W63Lb+Y0KdPmoKIICgLSCoAKiCoAAACCiIKCAAAAoIKCIqMgFIAgAgKCCggqAAAoASZqKT1nSAPsXmDkybgHc0g'
    . 'dcFy4w8xJrcnq8pz9q+p+Wek9PzFNDq53P291siJvy86Ws1+PMqIuPkKqau98VivS8tr25cQ6/VAAAAQtUQFQAAAEpRFAAAARUBUBUAUQpUEhRBVAoAQAlFQ'
    . 'RQQUAAIUCQVA6EWRRFFEE6XkSS9GjTpuWIM2eLDAb+hyBdaiotqjl9eJbVNzrFU+w+zpOuF4fr/SrvPaXp+MgeXem+Xz6zee0GfnqggdvznonnfoeFmNHk/S'
    . 'c5Ga1c62SBj/AEzyIQ9Tw91SFla1mTWQJm1x22qDPG9r1yRtNIeTpZR7Yq3byVG/pdFM+Y8b+qVjOeh0aZZXthWNm2GumcNZyZxhWNzR1QmpoViTL90v/NPU'
    . 'MHJT2NjqKyUTQZWd7Hhqbz+hykvueuhskkXhX2PUKapx1rv8dyNKizOtymqyvP3L6P5x6P0/M+eXdHoJ6IMWTFZ097RaHl8ewqPS4V9kG3d8/vVqBKi4+PgV'
    . 'E7/pervQ083mdnJdXBtbSys85X0+OecJ7ZhzGbGDpFyug5tZcxlNBqLnzdd1WWZgt4ljvpeH9Jxvzmc9ql8X69IyFkbvX1VmT099Mlz1tF7l8/Liy9vkypNX'
    . 'zd4GzoPQcb8q69jxNmT0F/TRl19EpC0veZOdeWWFBcXzctztLjy5BuVIdM+uik25R6yabiMavJ3L8KfA13u7mlungw4F+nyBdaaotanl9eNcU9trFaIl46e7'
    . 'xeg4fo/U/NY/LXoVNmEYTLTa3p81RDfzNppfJtXnnsHcHmz0mw8mLfXvJOFPbMo1EmOrLz9m79i58fE9bh+a66S32nmmdT1OP5GXUv0nyvZGmlYvITPsbXkJ'
    . 'b7PmPPw0+88cvLKr07ylD2HJYsT2I8dD02X5PupLiyy1fCened5ivT5HjZb7Nn/OQ09JDW9LSfnDPr0fOeJ10fGfE0TNGI5yi78TsObDk1mV1WV5+xfSPN/R'
    . '9/mvOdBntA9NfHdaS21/newx87Q7fzznPlnwUWeUz9riN/RZA6/Y1uo8rJr0V/zND06Pmmpr1/HYODZ6jgqtbPVsnDoJfS3/AC4ssd35nem9rsfBmvQ1880h'
    . '6PjMLEs9MzOZLPWvLJdaelPeXpLvTP0kvqeSzBrNlfZc9vk02h8z1vh9nqOMwdaemYymLNdqfKSN3a+erLsl89LCxrlc7CdQrnnp+c0s5aMznRq4VfXxb1Am'
    . 'u0uus6y9Ly5o7x4MOBfp8gXWkqrWq5fXi2tTaa5V6Kl5EmMLeP5sx77+shl4AG/IAAAAAAgogiiAqAKIIogqiAogKICoIiggAWAIioAAIAIAACCiKAigAKIK'
    . 'KhSiAoCgEKvKrKgWFdi63K6vKY9a+keb+j9PzXnt1UW2fTWcdc6oqIXttjDPm2ldmxHGxN+sABULVQAAACgAAAAAAAKAQURQEAABUBUAAAAUAABFEUFQFEIA'
    . 'BQJFAkVUIUQAFAAsKe7pZba/ob14cQBr6SAXWkqbap5fWiWdZY64wkC4ALEAQAAABOkQmzWaUsWiESEVgsWUiElobQfGBxsCWwNgAd8CiAGrr7ikL+hhEW4W'
    . 'mOr2ygNdj2ehxtoC4SnOuRC2rRsvZlmWJcWaAnkA0MBmtAbAAVFUABU6al1tlW4uvyerymPUvpPm3pPT8z5/ZVs/PpgcqmtAAIoqAUIqKF5XVGTS8rmx9gEv'
    . 'iqJdTSEFLjkqQt0qDUZ8jllytct7XVDLPtKknyVpgsIr1evqzaX1XEU1lBUHrTtmbLXgrR9iOk0seqI22YWvLNuSEmll1kEkzZKotquELpEpxFzAAUAAEtKa'
    . '7pJbW9o714sOBr6Qil1o6m1qeX14lnVXG/PXJ3xcgIgAgACAltbZTXOLdrQ1tzZ2+EFvrLII1rJmHW52svNLMavrzpq2+Si0U1o5OR6uH6C4o869Px3Ea5Ho'
    . 'tu1ZsYdK3EPJzy2dzHMu0doaa42VBVTV1FE12kq4rczZ6fhKomtcmRs01jGWhVImVeozdNV42NrO/wC/PheuQz1AFURQAU75kTo5WzoWc63KavKY9a+k+bek'
    . 'dPzOAmQ5OfVGR9jQQFAFQCiVFFv7HHJprmMyE7TYp5dvX5RLNQ5kiNc5jg0M/Nw611BXqaV7KBqJ+LVfQa3G82WWv89eltrjGuGtj5QNbRQBdq1BoU1dfQOG'
    . 'xhZpwtLXHvGyqs2Grz0YNOmZcXVNZhEn63DJGgczTqbGtzggqLiAAKigqOJZ0l9RZlpeUd5fJiAN/SALb+u7ncfr5+xrjfgs4kh2e2Akhu8WzsZ4OwbHAbHB'
    . 'Gx0Gh8VgkixSUVEWSkkdH0ZZHSxocBscUaHVGR9VjklZYpKKikkSMkkSOPIjI8owPgwPqRyQpGJIkYkix0khGWSEYlCxVkKsYkixlkOtRrBuvz0bQevj0+U1'
    . 'WVx7l9J819F1+bwfMuK9VzWczpzrkmtXccdS1odFaHgYH0pkeWmEkKRyUqQ1nKkAnoQUmosMl82xh9BkeVWB9UjknoiJN6IBYKleT0iCTebYiS0WKSgikpSI'
    . 'spUiEtYhkwIZMUhkxEiktYiExZISzFSETRISzFiNYux5zKpS97a1WoeKjBN/SALpdfj5nP2NRtjm50hKia8TwyNPI0iPKwtPI0kPjAPrHVZCxVWWRBZZFQlp'
    . 'FCTywMvoyDyNCPDIrysBJWKLKIoSyIEsiBKIoSUjiSCOEhYwSVihLWGLMIYTCGExYQTVghOSEExIgSyILKZbEURxnjSJxz+pAgB0+UXdIXh6BhtY9j52LHG9'
    . 'fQ7cjg8MCvIzyshI6LJWIpLWKtkpYgkxYQT1rxLBIATkhCzEiCyCOVII4SVihL6hCTuq8ixK4SxSuFnpCQmpEQmERLZqwSJ5BEnLACeteFgVxFkldyWRWi2S'
    . '1ilktb1JPIIk3iMtnRz0pMe2c8nPnFhW3oAuvVyBdAA/oMwY9WuZzDmPVoTPCaIzimhXOKaPrNrWk5zqJozOBpFzQadcuqalMsRpzMIagy4adMyGnTMhpec4'
    . 'LpFzQaRM4GiM4GkM4LozOBozOCaMzgaRM4Lo0zoaIzqGiM6GiM6poUz4aEzwaFM+GgM+hoFz4ugM+GgSgQ0bmW5LOsDfzwC8gANDnic/SG/O3p4tuuKF2pig'
    . '2hi0NqmLK2hiyXaLilTaLikNquKQ2yYpa2i4oTapixdoYsjaGLQ2piitqYoNqYoNqYpY2ZiytoYsNoYsjaGLDaGMQ2iYwNmYwNkY0XZGNDZmME2aY0NiY4XZ'
    . 'LjA2pi0TamKDbGKDbSMC0m6x0M16AC+hQWzgVGwBACBFQAABQULoAABEUQVAgBEVFIRUBUAAUQAUEFBBUVAAAAABQAAAEAAAAABUBRAUABAURQAAAEFAABAU'
    . 'AAEAAAUAABABQAAAAABABQAAVBe5vTMAs06Yq0fZ49EAzoAAAAAAAAAEAAAAAAAAoAgAAAAKAAABQAAAAABTqwAs4QJ0AABIUBARVOgtQAAERRBQAQSRUAVA'
    . 'gFBBQQUEUepkuTfOmLhCoLcKcuApy4Fp1tuCsA57EFEmzr3Ux0vS9phV3zUtBUbWRZ5+q7qaxzPoOOsq+9gzDVXeuFRS6yrKpm8vlxD+tbsxnd5bRibQ1Vef'
    . '2eu6M5Tam3jzhbK2XMa2ya1nIxtnl86rl0FVDrGrWzG963QWYGFvKKs/3b32dYLTXvUmTpd5lliaNyaYN7WtGRVFstE5e9XB+POb78Y1TPgeP08gcegWa9M1'
    . 'ZaFlWWgtWWgVZaiVRarFSOtY2AQAAAAAAAAAAAUAoAAAAAAAotigliiBwBOgAAEAAdBaIAAIAAigIvMKgIACoEKigigAAAAAAAAAAAAAAAAAOtBMhgFtUgSI'
    . '4TZNSVKigPccEJb1ISGuAumKwJUUCTPpw602XKkRwkcsKsWdIqSwAlAAAQAW0epRFQFJkMLaAwB3wGpoIoWsWIAAli9U99+eigVqdMT60Tz9gDFAAAAAAAAA'
    . 'AAFAEAAAAAAAAAAAKUAAAAAAFTqgBACgA4AzsAAAOgtAKQCABAAEVIECQAFABFAAAAAAAABAAAAAAAAAAABQBAAAAAABQBAAAAAAAAAAAAAAAAAAAAAAAAAA'
    . 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAWgAAAAAOrBRLABQAADgDOwAOgUAtAEQBACAARAQAhQAAAAAAAAAAAAQUBAFAEAFAAAAAAAAAAAAAAA'
    . 'AAAAAAAAFAEAAAAAABQBAAAAAAABAAFAEAAAAAAAFAAARUAUAAAABAAAVAABQAAAABQAARQQAAAAKAAAF6CwAQAVAAAP/8QANhAAAQQABAMHBAICAgMBAQEA'
    . 'AgABAwQFERITEBQgBhUhMDEyNCIzNUAjQSRQFmAlQkNwRJD/2gAIAQEAAQUC8ofKd8v++ZLL9gW8p/8ASCJGUODX5lF2XtEr/Z+3Vj/6lksv228PJfw/0cYF'
    . 'IeHdmM2qU69QODtmsZp8jiHSzO/kYdSkvz4jgtihX/WoYFYu1r9Uqdr/AFGSy/Td/JFvJfwT/wCj7O1YIsP6e1dHmKPTh8byzdfZD8n2u/EeacZh5PZj8L2n'
    . '/Nf6bL9XPyRbyX8F6/6IQd1ewNocI7JzbmF8ZLMMSlx3D41N2konHFVnmRCQFxwL5nHJ8uykFWa1jsEDYpNglqCj2R/K9rvxHU2WdfBsPavPG8MyyfKMHkPC'
    . 'cJgowyaCBw5i7T7PU4YsU7OwPB09mPwvahv/ADKHB75RqrWltS3KNmmyqYdathZgkrTALmdnDrdaLAMHr4hWxmo1LEf2Mv1Xf9N/D/RiywyIdcmmxS7Hy7ZX'
    . 'e0NKup+0N6d5RxmyxYbeUWD35Xw3s1HG4iwD2xgj5TjgPzOOFUwiwqzIzXq8rw2JgGzU7JNli3a78QsErNbxPtDhFKtRFnIv+OX8v+N4gm7O4gsPgKvRxd88'
    . 'UWHUIo8JwVoj7R4vWsWqtrCMSpj2TBnxfHgvnBhXM8lj0TRYuuzmHheu9ocLr4cK7Kvng3aDB7drEW7PYg7xxONU+z+ICXZzCLVW72kw2W/X/wCP4iuz1GWj'
    . 'Sx7BrVrEMOwC6F7HqklvDOylSzUi7XZd7frZfq+i9fLbyHfL/SM6GwQLC7eKzwVuy6r4PRgQAIM7synxOlApO0lAV/yamqfaCWLEe0GLNiJ8cC+Zxj+qvPDJ'
    . 'XlrQS2ZYB5er2bnjixXtRerTYcux/wCT7Z6uQoEEd2pi1K0csoRC+JUmWK9oYI4s81D96yxPVryyVbFTtRGSAtwI7L0cTrY/RljgmGeHtAbSYwuxgM1Ttlq5'
    . '5dlGdsHe7WaXnK2XflHmucrKbEqcIUsYp2h5usruM06ow4jTlGbEKkQU8cpWntYpTrx4hZK5c/UZv1s/MbyHfL/TdnMMG/OAMA5q92gqVlc7R25lLYml44Dg'
    . 'veAydm6BBjGFy4bJxwL5nHs1iwT1pYIpkEccI9o8YjGDjgtxqOIE0VmB+z+HO9OhWpt2uxATYsCr9y28Fqx4KmWCXwv1LOE0rMlXDqlV8fxaOpXwOtFbxGvg'
    . '1CB8cxMKFd/F12OtiEt+lDdii7NUhIiiq1783NXf+N2e77nZ6evSwvD5MRst2an7wxSgeH2sEwY8RUXZmy4SxlHJ+tksv1s/1Hf/AE/YyRnoyGwBjOMzXj4Y'
    . 'dRlv2aOB0qwzUKkwkMmBtGYyB2nhKbCWAn44F8zojv242nvWpx6aOKW6Tf8AJ7mmzjl+wnWAXIhnxu1FJZ4QzSQSR9osQAbON350+bvUsHVsz4/iErGZGXAC'
    . 'cCqdprMQydqiyxDE7N/h3vc5Kzi1yxVq2Jas3fN3nbU8lqfDr8+HyhjN4I/1mb9Z385ut3/1GEYjJh1m1iNW/hPHsjW0YdwkFjDB5QgCezBAOP401njgXy/9'
    . 'FyljL9nLyG89385ut3/1tWrLbn7Ky/4PB12i8ca6MB+Zx0GtBrbNbZrQS0ktL9MMZzGAcpbxHa5ZTU54Y8Lb/wAVTCkccujcUsUkSnw8oqfCDDjno8Gwy09f'
    . 'D6b3ZsCiePEIY4Hq3DkfBOGTrS60utJLQS0Gts07O3n5eQ3nu/6r+P7wxmS5eVaCZOztxyd1pdvIoUZ7smGYfFh9afFCr47h9uO7WVywFWtKZSy9GEy7VngL'
    . '6S77trvm2u+ra76uJ8Ztuu87C7xnU85zcKQ0ih0YZlhMtWKzfpRWIMZmi5bA4hkDAjNsUCWBrtGGnh8teHD6dlo6AQ4idSxaDlqFVbYP2dpR1KByuxS4lDDT'
    . 'V0O8IsPqV3iC7WPGcCHOGzLG+AKGUoS7wmXeM6bE7DLve0u+ba76trvq2rluW2X+kd/9llkmh22dpFqNkxCmGF35WKRQ4bPr7sRUa8algidFWTi7Pxw+1DWK'
    . 'vj+HbOP44ch0Kct+fDKbUaVixFWjxzFyxGTpA3B/Ow6zFVe/dO4Sw69LRlPHS0kTmXTVkGGxiOISXX4V8bca9vFjliQuzFcxV5YP0GFmeOvJkyJhJPEtGa0p'
    . 'gd1tEniL9R075/qP+5pfhXikkevHDVZ5xFG5E7iRO1Q3WmtEueJlzEpoZ8k9pbnjrzTuztIGlO3TTuT0zPtDiBjYsS2T/wBxSpyTII4a7TVmzJ2X1Os8k0os'
    . 'o5s3eXwMlrWepO3jxbznfP8AW0ktBLQS0ktJLQS0EtBLQS0EtBLQS0EtBLQS0EtBLQS0EtBLQS0EtBLQS0kooCJQUS0TQwAv4XeS2EcRSEbgagiAmc442Obc'
    . 'd4pjcKi24AbXXZEUKLSvFeLMzo43Z9BLQS0EtBLQS0EtBLQS0EtBLQS0EtBLQS0EtBLQS0EtBLQS0EtBLS/lsLuts1tkts1tmts1tmts1tmts1tmts1tmts1'
    . 'tmto1tGto1tGts1tmts1tGto1tGnAkNd01SVHHEyiCoymu5vzTugleRNE2Uzitkk7sKzJNITJzfgyzzTs7s8ZJgJaCW2a0GtBrQS0EtBLQS0EtBLQS0GtBJw'
    . 'N1tmts1tmts1tmts1tmts1l5YCRlFQZk5V4lzsS56Jc9EueiXPRLnYVzsK56Fc9CueiXPRLnYlzsS52Jc9EuehXPQrnolz0S56Fc9EufiXPwprkTvHkTbg52'
    . 'bRMWbmR5LJOo/BSWXdA+tCbMgczTxtlI8ad3WfEZCFMfjBL9b2gT2o2bnYlzsS52Jc7EudiXOxLnYlzsS52Jc7EudiXOxLnYlzsS52Jc7EuehXPQLn4F3hCu'
    . 'bhNFXgmaxUKPrq0znUdGvCz3K8a7xgXeUC7xgXeUC7ygXeVdd5V13lXXeUC7yrrvKuu8667zrrvOuu8667zrrvOuu8667yrrvOuu8667zrrvSumxOB3ksZyH'
    . 'NsDPdI3LdJSM6f6l46mlaJt6SdQAAJ42kd4xiEsk/DNalHKQPWuCyDEYgDvGFh70rrvSuu9K670rrvSuu9K670rrvSuu8667zrrvSuu9Ky70rLvSuu9Ky70r'
    . 'rvSuu9K670rrvSuu9Ky7zrOtypYU+FgTTRHCfXDGUx/x1IrFs5f2aUetHNrWsM5JxZOWazWpZrNMmQmzLffLcHKSZk55rPhnxAvGRvEM9P6oGQPWt61crZdN'
    . 'CnuK3cGBSynKX7FGDMXuBEGvUxTCKKRyWazTv4MhfJRugmyRys6kkTyLUs1nwAsnkHMGf+N/16l6WB/4b8FquVeXp9VXBq9exM8x9EcJmhpOuSRUyRxGH6FS'
    . 'lLZU4RQQGbLU+XivF00f8e2tCduGa1JtRIKwp4IBRsCdmWlZZcR8Hz/jFsjyyj/WpT62txbZ8KkO/NdscvE/67Nm+Sgw6VTzQbcmnUUid81Gz56HWlaVlks1'
    . 'rWt3W3MSes7J41p4s/CF84tGlF6v5zM7vHQmJNhifDFJQmFELi/GnOVeW3EN2o7ZPxdUg3LGKyZdAtm8FXLqsVc0/h5kYu0VHDoyVmfQJmLO7ESfJuAjmjfN'
    . 'OTii1OsuGSyyTO6jJhWpnYnbj6p2yTcARe2UE6y/ViLRJbHcrvwwqPTXtybs/wCvFAZDh1WOAb5sSyZ0WTJ3QRvIshhJxZxd0+fDSmFkJEg1I2TvxduDKu/8'
    . 'ZaiYo2ZP5tWqU7wQBC3RNAEzXKhQdGBzeGKxbVvowsVefOxxqQaB67cGpvLpicrk4VIDE5QFm35TzToB8XdhBl4ZHGtC0ZdAEpPESJZrPh6twZ8mrmzo2BF6'
    . 'kzJ2y/Vq/XVNvFE+1hn7FMNUlm5qV3NzOX6SfU+l1F/FDHmc7jpIoiTgyyWSyTEmcnRZcNSzZ07cGUb5CORjIAsiFll5dSu88giwD1OLEN6ty8nDCS03cdHp'
    . 'wv22/kcKUeuRU65Wp4akUUGKUCqmsNoncN6kT179V6kytx6JPJBVzOvXlInV8yFox/iNZM7O7MtSEskKJ07unZZJxWSzYURuXS3HPN4EcjMnPxy1L0T/AKlD'
    . '7EvuZW/xv69SkU6mkERoEO9akbP3KCNtR+BFJmwlket8xmRuz8XbhrYURO/R/b+q1KInRJsnT+CfyqUWzB0gLmXdjcuYlGd2Leg4YX87HftdGF+238jhRHKF'
    . 'QynBJh90LURgMglgn+VFEMQXrgVIrE52JVeHOLyAFzeGJoImicneQRksy7klX6hNkLImTLNCbst13WtZu/Ez626AzZE58I38Tbxf0/TofYl9zK1+N/Wrx7rG'
    . 'ROMdcHeyQxi/8hBE4IpMmM81n4cG1Mtx1qZ0RLJGfU3FmQinJ1qQ+KJsvJphrsdIA5lQptXEiYWxCwNiZXQ27Kwz52O/b6MK9tv5HCDwi4V5TgkoWWtV1dsc'
    . 'tXsznYl4WfseRRr78tizqN2PamfLhAIbcoeL+D58M+DDmssuDegC8j8sKaqy5UU9UXR03RAQ9LIWZ14sxcIyRDk/6eH/AGJfcytfjf1on0if1FzLtHMbu8EQ'
    . 'DXM2RGiZllwZ02hZolmyGMpU1RlyaKmjrEKdulkGWT8IiyeUc28jCm/yFEBSG+GDy8kZRGLORUKjQATsLYhded+GLN/kLDPnY79vowr22/kcK/jFwwygVs4g'
    . 'GMEQsQ4rh71n4WvsdYtmUT6IBkyKSU5A5MtgAWrJO6dOyyTssuAA5Im8dGajjQxpo1tpokNfNSUhMZsNBnsVCj4g6fJO+SLhGnbwdsn/AEsP+zL7mVr8b+qL'
    . '5EP2YgeV5qzi8MecWptpOnZeKdlkvFCzuhDUTR5uEWSYEwLbW0rFEZFJh7KWIo3TJvQhyWfAPX1EvAuvC3ysKjZ5eQCYxuVRsBRpNXZ3YWxC6878cWf/ACFh'
    . 'nzsd+30YV7bfyOFAs41h9drNmIBjC/cCpE92Z7WH3gtxmLGOKVRq2VfL6euF8pHf+GLLNzzj5hiB21MXgmLw4Plxjid1KWga0REUcGTDEmjdNGgiQxrLhKOa'
    . 'lBXK/ASTF4PxFeon+nh32Jfeytfjf1jrGMLfwRRSu8hkzLcyWpalksm4gDupHYRrRO4xw5MMa0JgTRrSnZSArcOpTRvGSEuDpvXLw9QLyK57c3CjbeuQGxiT'
    . '6WxC7vP0WT3J1hnzcd+30YT7LnyeFaTbkbxYScCgxkWrWZzsSqGU4ZHxoeWlkKWR3yaY9w/IijM68ECnDKST6XYkTOs8lnxbN1BWJWDCBoK7yvDGzKMGQRsm'
    . 'gTRsyy4upEbKYM1cj25Oj+4/UXT+z9LDvsS+5la/G/qNCZBUqbT72srLsUtcDFTer+K9Fms1mgFycK6lkFVaroI1GDJo00bLLiSJTD4XodQ8GfixeAvlFJ5O'
    . 'HzbkPClbeuV688/TiM+1Fwwz5uO/b6MJ9lz5PGpYy8izPq8hxdmqQbpyk2iaV9JmSN8+GfQIOo5YYm3LEyrURFR1HdBVdNCLJhZZMsllxd0SdGyvxZt0Om9A'
    . '9P8A16oojleaCSHy8O+xL7mVv8b+pG7s8ll2Rykai0NNPOQGbs7uzp3XgmbNoxQkeWzNK9eqwKOu6jruhiZlpZZLJO3B06NTD4TDplbiDZofTPMT93kQyPFJ'
    . 'XmGYOqxMMATSlLJwwz5uO/b6MJ9lz5HRBZcFHMEnRJMAKad5PJrTHG5WD2v5WczfUZ5p3WbJ8kPiTRM7wwCDNUY1Fhyhw8WQQAK0rJPxyWSyTp0SJOytCnb6'
    . '0TcP6DxYfCLqZs3rRNDFfZnq+Vh/2JfcytfjP1IvCTPON3RSLW5jkSzder14/AIUMCCqRvDh6CvGCy6ck6dOnZEpVaH+VvcXogQN9ReXHIUZQXwJC7E3AiYW'
    . 'nxABUshSlxwz5uO/b6MJ9lz5PSyGU2XMSJ5Tfy88lJ6GTtwY05cMlWFykpVSN7UlaimxebUOM2k2OmKHtCKbtDCo8VqyMBMY8fDNyBZiiyTp0StI/A3X9JlH'
    . '7n+2/r04bFqlWKT6n8rD/sS+9la/GfqB9JAG4JJvFOmEslEGo6VXWNvEBF2lncgvTRLvq2ybHLmcGOmSq347XRNMETd5VV3hUdc7Vdc1XzaQJGP22X/lz4j6'
    . 'C2Zze7zBMhTW5mT25nRGRdWGfNx37fRhP27nyP1AfW8vgScdIxhm5DknWF13N8Qvcoz+rSZLcTus1mtSwOyXDNWJdqK9iRb08ryunJ1qd00xsqmJHGj0yR2f'
    . 'CXiyb1/+b+vTTi2oLc+xE75v5WH/AGJfeytfjP0cuiH7c7ZOA+Hgz5/T6vhVV5ZMUu77xQTmz4ddR17Ap1mm8VhjlzTOs1OemGzZOdzJalms1GZRnUttZG+O'
    . 'mXiDZND7rHiX6uGfNx37fRhP2bnyP1K6ZtQxN9Zvm7epFmo2eWSQ+78PpYXNO8OD1o25CozSYbUJT4XEnw1d2zJ6UwvgdUglWav5lVkF9WTutJJopSTVLDp6'
    . 'dhkYGCoWtl8QD+TgzphzYX+psnjJmbppR7lgiYRtTPNLxjhkkRi4P1Yf9iT3MrX439WmrQ6SZ8oWRnmqYOcr1pI6GH4XDXF3UkgsjsRoyjNbMRLkIHVHDxhl'
    . 'Turf1wHQkd+QNd3umwxd1KTDJBb+SvLd/libgGWeps4n+tyz4ZfqYZ83Hft9GEfYufJ/UqfeMWEHfhn4P64TWYikrhLO3gxnpbXJIijlZGx5Oel2JRv4xeid'
    . 'TFkxMKdO7ISFRGKzRRgbXcPZlH/JWNtJJl4oBzcXfLpwoW0YjY1PwZs1VooW0tizNt9WH/Yk9zK3+N87LrgfJ7f1TcCfw7Pwa3yTvkil1KXEKYE+OyLvMJnA'
    . 'vCNQ+mnwkZTvkxOnk8dWSjd3W5pdnU8AzAELjXfwJf0zfVpy/Xwz5uO/b6MI+zc+T+pGWgp/EiT+jeDj9RYfHpiyRlpa1ajri9zELierZOJndnr2JtuF2dVv'
    . 'Eo/XwTq4SJ0Tu7lajifvOVBiepQzhIgk1M/ipI8ms+EyZf8AtE31n4P0iZC3ABcyqVhiZT2o4lYnKYurD/sSe5lb/G+azeTN7n8OOAR6MPdWCcY9i3idnEqg'
    . 'UMLxCfemjZnju1HqnWDWArPwkdTv4yOicyhliIA2yEJHtVRrSiYsrDeEn3P6HxYRzc3/AF8M+bj32+jCftXPkfq6s45Pd6u6qjnYiHSDt4W45ZI69F3vWqzd'
    . '2FPYejV1jJgUGcZxNUnCIWBvVE6s+rg60PMRhDWuzEBzQiI3MRw7bKnZeQxRNmN9srDL/wBvR/6d8364weQ69cYRntRxKe5JJ5OH/Yk9zK3+N/WCE7Kv1jqy'
    . 'erbb6cNHKiskcQudrVPWbCSygw/bmnd51XiGEGT+kilFWYdxTRidI67qGHWpQjigirm0wCWUzfwv6v7Gf6WyaF/Hqf8ARwz52Pfb6MJ+3c+T+rG+cbL0IfXD'
    . 'Rd77LNOjFnTOQDPShc+TjQ5RRRRand+DolL4p/SJtsrlUrMkmGmCoRM1izZ1JqTSSRhkslijZWm9f/Z/qKX08gDcCltSyeXQ+wfuZW/xvmN5WEf49DENduu0'
    . 'Dgc7tlXbTA3B04unAltIQ4v6S+hIgzbSTLUgjjF3jF0I5cJvjovAWfJvaHW/6GGfNx77fRhPtufJ/Vw2s9q3arVJoJgIDgDNsIbViTOhT8HFFG7pqZOgqMK2'
    . 'xFaW4Zo3yaS3BqaWEkwMa23ZfW3DJ0MbpxyTe7GW/wAxmQs7uIEErvm/6lD7B+rK3+N8tvLh/DVa47eMw7cI/wAkotkzcH45dDqThkslktLLSyy4XvCgzZoY'
    . '3leERep+xhnzce+30YV7bfyP1ezreAxb0ktTdR5xLAy/8gyYTdaFkK+hanWZp81knZP4uQeGMTO8vBvBBanBDiUzKPFEGIQEmljNGLoPdjfzvUa8e0r+R1/1'
    . 'aHxz9WVv8b5Y+XS/kwnPbHEZ3nj9gi+oOt+BIl6dT8MWLRhkP3K9baiF9ELeS/n4Z83Hvt9GF+238jy28nLNYBDKMNCpJGUkLGxYRTKSCpVrlqJeLrStLLLJ'
    . 'ZLfA7FJ9qpXl3OBybYvYzVstdpm4PwFs1/WlZMyaQxQXbAtOUM5NBVYijGRp6thqBAQfq0PjF6srf439bAJNQWM3gENT4tXetcoFqoP69Lui0i274lJmiNkW'
    . 'RMPS6H17QnlWotpkF9Q2MgpfsYZ83Hvt9GFe238jz44ZZFFhN2RR9npXUeAVRaHC6MaAWBFqdaVk3RknyX9eid0bSQW99mevEQTLEW/wo531u+osvofg3i/B'
    . 'vUuL8QJwTXLDLcAnYKToqdd13fM6krzR/oUfjF6srf43ym9fLw+fl7hZLZMHxOsV6rQEgov6t0y/THatSs1W0ZuUr5zWBiavcGVxfV0uoljUjy4iMYxjF4Q4'
    . 'kf8AN5T+dhnzse+30YV7bfyPJEXJRYXdkUWAWiUfZ0FHg1GNRV68TNrTitOaYW4k7CykIYxAxkGwUglhz5yZ8fVvVifSuTgC6VvRIpg1wu+kWWrwdeqbwbjn'
    . 'xfpHjkyjnljYrchsTwE716hJ6DEpMNtgxCQ+VR+K/qyufjfKH18zA7LT1xHJn8EPsL16pII3eSAWR5s/uQQZuAsLdMS5MzuDX0KaZoYvLLzsM+dj32+jCvbb'
    . '+R14LhPOMFGnGgfQ3islks06F/F1p8Mn4ZrENvlixNzVk5wkBrc5xxtZkhrBEfTJDqMK8bKMWjFD9y0+lhfw4D6cc+DrPg/Vn1t9LtbnyawLsUNWwjFwPqpf'
    . 'FdMrn43yh9fMrylBPFZjsRm/hXfOB+h3WfGfwGMdRHDk7NkmdZ9JPpiFlIzONud7Enll52GfNx77fRhXtufI68PFhwt1LY2i5qY3e1MSavZlUQ7YOo3+nxTk'
    . '61PkrQvJDsS2Lvleqy4usabRiIP4LC6UB1ZsPrZlh0eRYaTNIBRmvHhk6ydl6oWyWXjGDyFBUKYnUsbxTSRvH1R0pjT5iXDE2+rqpfFdMrn43ym9fNhlkhef'
    . 'ErTN2ameXD34urFkYlGTEJSAK5oUVhnTTRCjnB1mJLJO+Ti/FlemCGIZByxC60o+Y/nYZ83Hvt9GFe258jrwc9zB9LaXhCQzuxRJrWmUZ7M6r7op0CzT+nDw'
    . '6c+knYWbhzAqxOMTgbSRku0YZXo1/VaJgrv4SSSeDl43z1WtJEocNfdbpf1ryvDKdrJnslHE0kItO1Al3ZZF+Tn39nfsTaGmpV2dNRsu2MCTis/DEfC11Uvi'
    . 'Om9bn439mb2dlJmGUvXg6OvHInoAyel4vSLIq07LanRBYWUzOMllNDNusyfgPrj027cZsm81/Owz52Pfb6MK9tv5HX2XPXhr/UE0bnHHXEE9YXcQFl9Kyz4f'
    . '3ms+rPg/gt2NzWv+WeyLQR848rwbUzVMxhq14+BenaQfpBRDuSrx1m61MrBap2cg7O5l33Pk02pZ8cvH0TrPjknmm0DcnOawZTTRsUYlczt4o72iZVg3LFkt'
    . 'yz1UviOm9bn43yx87+6k3KYk/U6N8k8rLcRPmmHg/QRtDGD65fOf083DPm499vowr22/kdfY8v5Gb6ZCyQn4uSORhEJBLo/p/dnwsTBXieYdT2HIxsSyVYTk'
    . 'mtx0224a+UEcYxi6irQxyLNO6Hg6x9s8PF/ECcSDFHQ4gBO1uFyOzGIqrYjllhmLP1WlZdDvkndZrNZ8P6TrCpRjm7opVzxOfVwplom66XxEyufjfLH184x1'
    . 'NgkhFhnS6mHNjDx0oWdM3B1ms16rG7Op9Ky85/TzcM+bj32+jCvZc+R19mJNGLCXgXuV+68ac5DW64HTxQ2mjIZQb2sWQeOfCQAkZqY5NEzSaA20/VkpH0jJ'
    . 'OEJ0JtfDGA1YWCijKQp4pIJMnFOn8Ez8HmOQOGaz4O+SfpbooThpjlCGrZnKeVe2v10viJlc/G+YykryBH0t4uFGRNWqinaoyI4E8rMt51uksByPCdTgXRkt'
    . 'KIRRAKyZOydPwzQvms1ukt01vGt4lvLcFM4OtD+Q/DDaYkGI1o3r+Vhnzce+30YV7LnyOvCT28Tb1dYjK8VWSTxkyUdWWZpYigLs7NqiTe3yWVi1HDI12SdA'
    . 'V0p5gsa+W3GdmkZ42eV/DhN/JAKw2SKtQtRbFzEpS5a5sd3RU66INEkURzHPBLXLVwyWSz62dOn6rHhV66XxE3rc/G+TBh7yQzwlCaF1G/MUeiMClkFhrDIX'
    . 'gZ+OpZrNZrNdmfxsjMQ7pQGJZs3F3REnfwd05J+BEzLXuPnor5Osn6o/FxfS7s0o9T+teJ5pQZhHFp2GLysM+bj32+jCvZc+R1gWgwfNF4rF49dMAKY69HJT'
    . 'SxVxsyDaDswH8CBf31PxyZPmvTgy/sPV/F8kPhJMG3PXsSQKvckC3Mdc1dOsdWnaapC+eeFZA9iIZnxAyOCBoHwuu9ZhuxcvaCMpjsV5qxdGSZP69Vv066Xx'
    . 'U3rc/GeTh9oXC3A1iOQCjJYXJkV6PRY40W2oCdWXyHNZrNRwOtMQrULLs740VNGxiznA4Tsba1rTyIjTmiNOSZ1LKws+ZuDZNY8KazWa0s6JnZ+ELZkSjfJ7'
    . 'A5H1YRDkM0jRRTyPLL5WG/Nx37fRhXsufI8jDJXlw3NO2bV4GjtR19VqzDmcEMgNgv0CyZ/qJvHqdN0tKJOMw6juA0Y2BetJJK5I/XFh04mHDPgz8I5TgIrU'
    . 'xzy2WOLcp8hRGNoDz3A1q5G8kVxhr4RHk2HUaoyxTbW6LORWK01df1n1XvlddL4iZXPxnlUryvV+YjfweKR45MSZiDjK+iPNE2oCZxdVo9KN0T+Oa7NfDTqW'
    . 'PUpAcSa1kuaZcynmzTzreWvNPKmZA3C14UuLIvFk3ih+lkKn8Y+h0DORxjthiVnek45eRhvzcd+30YV9u38jyOzR68If6WThosspiciP0pQ7Ua/uR/5Op38G'
    . 'cVPcghGG3HPNNqaOabbMK85wT0xONq0LMcYvHnwNY+OWIbZgnZxdPwzWfVFKcJzTyzSSXpjqQz1q6qy6sOvyhPcoSvBdsxww4YUn+Rh9fOuI1o5sRrDXm4Vx'
    . 'Z5yJzLrpfFTK5+M8updKBYi8JuuYJ6/Gy+fGaPWwDk7OnRpnXZh/8fgbI42kaxWRA4JyJaiWp19SYHdAGTM3G4/+Lwbg7r1Qtp4ii8Y+h1hQM9nEre0PGphu'
    . 'pDGANisYx2OrDPm479vown7Nz5HkdkDzjH2/2YMbeKlAkZsCZx4f0f1F/b9N0JJGfD2KflotofpHhnwd1nxP0xqIZZhKK5YqhP3rYk3ZqFIJ68lUI6MsGisd'
    . 'aYJjhljPhmtS1LNZ9EcpxSTzyTyWMQOYKtqGtDhuy0NvU1hMon0h5FH4r8Ln4zrhDclLDY1LQmFOzi/XK+Rr14SBmhLJ1K3hmuzHx+Dr+3ydWauaOPJaUwoQ'
    . 'TN0OrL/SQuLtx9UzZdDPkoi8TBw6WfJP48AApCpUhhZWb8USsTFPJ1YZ83HftdGE/YufI8jsoenEgzzdvGQxjjhtc4dgp82HwFnrSwYpGab1yX955p+r+8ll'
    . 'wJ8mA2IHkcoILgHBNJnFU9pLHA1YfF4OFiaMjJzOKycbWJwnhlOodoJ457VFporubk/ktw2z6ifKp5FD4xJlc/GeRHenBBia5qrMM9WAg4shAjKOIIXlfWQu'
    . 'mWazzRizrxFerVKrSzYa7JuD9E0IyKWs4phWXSbqV1IzOA8GHPpz4CozUkPh0xg8h1awVQnvxRtPcmm8nDPm499rowr49z5HkYJJtYr6FYNoort07B0bHLk0'
    . '8Jq3ZGNBnI40bRuLZCXp/S/pNwaUDkaTOtJMTtXnlem6HPMoZinmqO8hwNywBKcgjpNZrEA14dH1ZICKPoy62VePSKipRSmdGqQ4lS5V+Fh/4PIw/wCOfuZX'
    . 'fxvmMs+FaJ5jImASdP6utSz4usslDM8cmHS5OPF+DrNSOwsXi/BuDupCUimLN2bNMOXVlwzTEozyVgW6RJxKaxLL5eGfMx37PRhXxrnyPIhLRLJ9ywDSg1Ks'
    . 'LcnWdFh9UkFOEFk7Nn47jOh8WfxcVnm7KYZSjlryiQVSQgIvFAMZCLC3EvXh4LUy9z4zMNejH6eRlxdupuEbZn/axAGOnwueEnkYf9iT3Cr347z432qjl0Oy'
    . '9Fms1nwcVTl2TqWGTPwfg6JWD8VkskzJ0To3ViZaF6J36WbpZ0ZsUH6GGfMxz7HRhXxLnyPIw3A5Z39o/wBl0PwzTSuCCXMmIVk6Zk3R6cM1myeRZu6+pkU0'
    . 'Qrna7I74I8QmU0byyDGLIgHJwdenU/k5qvOxMz6XraZBWM2GCBC2orBap/Iw37EnuFX/AMe/nZpz+jWyY81pJ1tyJq87rkrLpsNuOu6r6HCMQdDgt1NgdpPg'
    . 'M2dfCJYXrwODaWWQrTGsgWkHR143UsTxmXgmyUl9mJ7zuntKSViYRBloFPEy2VsuiiJbRLbJaCTiS8Vms0yZmcXAm/Qwz5mN/H4ssL+Fc+R1V4JLMuGYRFTT'
    . '8HROmWfEvR060ML6WQyPwzZk5JyXqibJis1hJiFOakc8jllUsTutGSzJOa1rUs3TDwZlpZbYqSSKI9yImyzTs7cGZOndlDSszKLBXQ4PUZdz002FUl3XTRYZ'
    . 'TdRYfDCrkd0QJy1qu+mXycN+xL7xWIfj38rC8DaWLubD2XdFBDhlJNQpsmrwMzRxpgyXim1LTxYWWlk4ssk2SyWSy4WZRgjOSV7wzM8xel7xA38cRd2hboFu'
    . 'DdD8c1mvFZrUtS1OnLNfSvoX8aZoEVcXh8nDPmY18d+LLDPhXPv9OHYHPZatXhqR8HdEWSKVmXMLmGXMMuYZbrOnNE6E83V0sgC7XaI8XpgpcfyR47YJHiVw'
    . 'lKZkVWInNnT8J40ylh1IxyfJZJhTN0k6sjuHl4oZpBZrUia0zqthJzNBSjroXfqdP6P62K0NoLmHS1kOTQeThv2JPcCxH8e/k1/Gd/fM+TDcsyCNqzGPMXZF'
    . 'ExtG6YXy0/U4rLg7Ogtx7ckuR7mkpJTkKnltZrPNeCJXYykGW1tXKcUu8r75QB9Z4t6Mi4C36WaalPk+bOqRabPk4Z8zGvivxZYZ8K59/jhmHy35aWGVKacn'
    . 'fi5I5EciclNcGMxuAS5yPPmgUdkSQyoTzQpj0rGLWroIUydZs8cT5hwJs2IcnRxibS13FZLLqN/An+qQtT8ezkDS28l4JuGazWfB3Rv0YhhjWAkjOI/Iw77E'
    . 'nuFYh+PfyYXynbxORvHnjdSTyjM1i9K1cpdCD0Tp/FWBI67tYtOGG1hVitFYcKgQs1KF4RFgDjkppBjeZq0x8w5GyxVsqcUoQxW53sN0v5AC5kFMnjgpyGFa'
    . 'rqCSKSJHGYA1fOGaN4Xpw60FG0Y4rFIJKt97ycM+ZjXxX4ssM+Bc+RwFnJ6sA1KzcSJSysy/klQ05Xbu+J0FKtG7CzK3EEimpumFD4ICNm50haXEJCRPqTP0'
    . 'OydQHpLD5NUbPwdO2aJsuDup8tXSTonU5dPZmdgnKVlm7pyyRTJ7C5hc0uZZNNms803RcqQ3Av0ZaZdeHfYk9wq/+OfyG8UEeS0qRmUYjltCiFmTMKdvHNN6'
    . 'On4eHDNZt05rPgwCHHHH/wDHSyZvn/DwGja0ctO7bMqIXF+PgsuDqCXakKySK0TWSv6VJiDzG81VDcERxGRjWCMGocTY3unuxMq/hJ/HIpYXDyMM+ZjfxH4s'
    . 'sM+Bc+Rwwn8m/jwdGBoa5uhhjDhlw/v+5mTt4zQjKxxFE80iJ80/D1Xp06Vh9p4zgkaRuD8DFGn45cHdE6ml09Qk4HXxwmZ8YhJFikSG00olNIuZkZNdRYgA'
    . 'qtcCaRpHQSZpn6PVr2CialiOGTpw/wCOfuZXvxr9YxLNhRvmMRfxzfU7eCsXIa676DOvchsCmTPkKdZ+S75Mz6hFCTGLELyeix78W7ofsKH7xn9bfUxGwvip'
    . 'sUekiapRiE543hm6s+rDJzB3noSyYvYeQlG+SzUUjsjiGVZZdWF/Mxv4j8WWGfAuff4YKOrFWHIenPg6d05KUs+JMrlXSs+rPi/CpeKAq84Tgi4OjFlJG2bt'
    . 'xJGSlnz8upNtSRwHM9WhEDOAspateRFg8OZQWgWtxeKRCWabgy9Vfqx24pQKKToofHP1ZXvxj9IC5kwjGz+KyRe2F84SWKWuXgzdES3Miwm89uNkPt43ppYH'
    . 'ayUku/YkErMjzjzTxZWClhMyRM7yFYndVobIG8MkJnUk3Yq0oG6x38Vmm+OqvyiP6gL+Ny+rE3Z4+zuvnxdu5Mf/AC/mQyFDIVyLOaQppUPt4CWScRlb0fow'
    . 'v5uN/Dfiywv4Vz5HDs5hulEndmWtalms1mtSckUiKVO+fF06vV9LdGXBnTP0QTSQHRxSKdPxJGnFNGi8HszMDyERv5Qs5FhuCsycWZhbwJO3jlwIWJiqAijm'
    . 'BRGboRLLJeimLwx8Wa50Yf8AHP1ZX/xj9As5E8e2L+vB1h5Z0i9cfzG6ASStWw9hbEqo7PZtne6y/wDn/Sz4MzMm4P5D+PDG2/8AFOhb/GVU2is8zA7jJ9IE'
    . 'zrFTF0Mhg1e1BPYszPPY/Qb7fFnUw6g6ML+bjnxH6MK+Hc+Qq0e7Y1MLOWfHNZrUnNHMjsMy3ta/mdPushmZNIyd06m+2xJiWfQ7cM+Awu8btkslSxSWBDPH'
    . 'MGrUxJ0I5qTTFHPad+GfB/IrQSWZcNw+OmK/vV4Z+PXqWrhJ64/8jow/4x+rK/8AjH6KUeQSOv6/rhhHjhZrtBE0gWxeFzGRqlSFyLs9E0QMv/TyGRGIk9yB'
    . 'lHPHIb3oGGtYjsMUogMdrXKsX8cL/vPKHPrz/S/+PRASlHQfHDPm458Z+jCvi3PkKie3clfxQssk4OjGZaLhIKcjtyUKGGIE6/s/bYjY1mUbsa1o3zRMvRMS'
    . '1LPjkvRZp9Upv9KZ+AGUZVr7O4mxL1Vi1HVGzZOcndM7JzT+Tg9XlqjcCTutSYln0snBaE4KRnWO/L6KHxi9WWIfjH4wR7skr5I+L8MF8cJPPVfjc48hkGc/'
    . 'pd/pw+LRGg9Or+uEleGQhqV2YYY42GtC0jNk0oNJHwxP8b/Zt9GSoV+at4iOiW9tlh9uOBsOLD4Fl4UaEUsFSkMpUq4WrgQA9q5WaBRRvJJapFXjKrKNOWjJ'
    . 'FBDTnmhVarNZeOGWSR4zaUwKMiEhfg/x+gfUm3YuOGfNx34/RhXxbnyEyrScxWAFk3Rms1ms1n4t6n7ZETMQmLxEzpvdaHTOTcc1mtXF2VZ/5JUPRQxDYK7i'
    . 'UbCR5u78I21FJwZlms+kfWP2akUrMpLDIt1b7io52JNMmPPi3BiWpOnyz7RDpudFH4xJliH4x+NQNuAnzd/F4sKuSNJhVxmOM40ywA2fCJH4StokNiQfXIv7'
    . 'H0b06f66DkEG/vNk3qZCxq/8D+z9qqzPXnlswOsRnr2XtS1SpR32r0lQuQxQVrIcrFLDYxwa8MuJ4o5vPBC9iW6AjUxQ4JMLlCWSkEMU8Kw845qt02aSSwEV'
    . 'zEHOKbFZXeFMj+N0N6xHpKcdJ8MN+bjv2OjCvsXPkcOzp66ArJPks2WazWazWazWpSH4F48JGYhb6XH1uFqsOnZCnFO2S8VmtSzVf70vDNZp0A5InzWazWar'
    . '+pvwz8ijZ3KskqcyM6sDRAXojhjNHSBctKK3JIkFsCQnnx1JjUprtD9djopfFdMsQ/GFwrxbkh6jKtgpEq9aCsi4ZZtYwmpM2GxNSqO7EN20NaKtNLaGR52e'
    . 'UCaHC8QkAwJjDrt2dtc5NmVqZpoHN4ScxIz5qSXmcxG0ccTTV6p1Z3ZXWzqD6ydD9D+Q5E7DPKMSgtz1wrWJa0jWZeaG7M16zZ3+MhfwV6Nm0oOz5KDCacSC'
    . 'MI2tVobA28IkjTDuR8MN+bj32OjCvs3PkcOy5/XnkjNas+GazWa1IjRSp5k8maz4OrZCCOz4J0/BuGS8FoWl1W+9Nw1cBTus+iD7Z+VSbTQfMnghavH/AESb'
    . '16NAu+rLg6dO6kLMsXLK7MPRS+I6ZX/xhcMMw6SWGtXiqjwd+nPJXapxKrJKBROcoThalQ0rTvgsEkMOWSJM6y45rSOr0WTZ+RK30D6ye5Mzu+T5OBMKz81m'
    . 'zcavg1OUpO55tM8JwSKhhctpq2HVa/SftzU1eGwsUoSVjWG/Nx/7PRhP2bvyeHZ0tOJm+Tum4EWlHaEU96N31zSLZtOnqzuuTkR1pAWshITWpYgWqXodk3Rk'
    . 'vFQ/dm4eCzXivHjky8EH2DTeThdoSgpw6XJMSz4Z8M1nxydOyJ8lK6Dxkxl/80fFO2T8KXxEyxBv/G1cHsTKrhNSB8+JEtaY1nwdG6d1DYdkxsRPwF/D1T+3'
    . 'JPmsll4O7COsXWbagnhN05Nnm2qKUZI93+EDYhll0Gz/AEv6j6yt9awxwimtxb8VhpRwbCiYLRMSeOZsKnqQDZgfcHyaY8IG0Rt6YtX36mGYSIJk/B1mtSMs'
    . '+DOvVXcH1vSikhxDH/s9GE/Zu/J4YdJtX7DIFpWTJ1tASEQBZpyTuv7k9sgs7yM8T6lf+50OnZN0ZqF/5ZU3k/8AxL1Hpy6azZQO6IslvMmkWpZrPhmmdMSz'
    . 'UikUfvxj57OpmzDhS+Gm9YBE0Xi/B3RnkjmRS5IbObBZQzst1kTo00eSiPafNnZAh9z+ufB8nHk2ksPXnIGjdpChLSMLBZiDbjdszmgeSU6j7kkOVaKH+UKz'
    . 'EGlgD/3j98vv4OLcWd2Ws8hIxdrE7P5NIuEH1x55IAdaXZ0RsnlZFMnsIp00qY1qTOs0Ra27QfY6MJ+xc+RwiDTHGW7AzeLIk7rUtSd07rNaslIad/E2zB5Q'
    . 'BSyPLL159ELfyy8G63RewvVvKw+yMtGWZQhJOnpGnr2BWc4rmMkMrOmJn45rUjPxN/oD3YkWrEFF9Q+nCl8RMoODo5hF3lIk8Ng1yc7osMI2HBIwUtKeJDaf'
    . 'OCwxsJrUmLN/VRAByAIihTpnTLw4Mn8et07r+vRtXhmwsHjIfi+XDLpyWSy8lvB2tGor80R4d/NWfwRmiNTTIrDM722ctu4TbVwS3CFDMyA0JLNMu0HxujCP'
    . 'iXPkKMdZWn0jg0m5hf8AeeSMlnxd07pyRSIjWamPRDwby4vuS8B8g/R/VvKpWXrnXDfQNpAiWfB2Z2kpwmo6oAmEGZ2RInRks/pj91h9ydAWT2G8VT+GmQNk'
    . 's0yyZZ9Mz+FmJpUwFGYTuyikYkHgnPSNUtczfS2brVms19WeRJhJZGsi4O7MtYJ5okdquKe9UT4hSZPilJNitJPi1Jd8U2WJ4sVuKP3DNpW8C3AW5GtYLUKZ'
    . 'xXhwyWSdvKdYHaGTDpZU76WmnR3GJ4IDsyVKYVxdvB1kihjJPVjTwSMgidl/faD4vRg3xbvyVAGkLrZl2Zn+hSv4kSZ1qTkyOVSTo7LMnsZppHTGrU24n4D5'
    . 'cX3JODeRIn9W8uoGxTY/DPxWazWfHxRupD8V/Usm3GD/AFP4Oy90apfEdNwd1ms+l38JnWSliY2sSNXfnhQYnILHicpIcYnFNj91Pjt10WL3Xd8WvrvS6nxC'
    . '26e7Zdc1YW9KnM+Hhwj9h9cfuPys1ms1qdanWolrJa3Wt1uOt1a1VsnXkjxmLK1iryLUVl6dR5XrwjBGyNOs1mnJakxofqXaH4fRgz/4t35MQ6jZ/qkfUsNm'
    . '5e+zqTxT+qIlLInJF9TkOSM9tc2nmI06fgPlxfck4N1t7jT+reXWJpKbEmdln06slqUpI+GaxCT6Q9ZfeyB8nlHSdL4jpkfgDOmdZrUtS1p5WRSsifPg6twt'
    . 'NHIDxSf0/BvND2H1x+p/pv1UK7ynWjaMFmjNa1qTkndO6zURePaD4b9GD/Yu/JhHTGJfWyPwfC5t+o6P1zdZeFghZP8AUibxP0mfM0PQ3lxe8/JH3Gv78plR'
    . 'u7InM7oLRCo7TEhkZ1nwzTmikRn4u6zUp6WnLUYqT0bgf1BS+I6ZSeIZLxR2ND82CecnWuZ07zLVIgmF31LNGsWFkz5i/BvNH7ZdcaL9N+hkzZvRiYGF1qUk'
    . 'rMpJk0q3FuLUs+EXvx9/8V+jCPtThqtyu5KEMhderYVb5Wdy8CT+ClMs81mnUsnj/aHz4/U03kB7z84JjjQ2hdisAqs8rqCWQm3HZbickb8c1al4+o5LLJCS'
    . 'p/FTJ/TNZrIXTZCtS1LWiJW4xN2MoyaVOSxM9Tj6eePsLrjRJv0n6RfIoSbb3clLZyaEDnXKwMnqwJ6cKeonryMhCbMQQN9ePfHfowj7c/hKZIfCN+HuVPEX'
    . 'jZphNiNmUhrUikEWmsak/jwfqbyg9STeQPuJN5r8HVL2QjpbbWTonyTks1mrEmTE+p+DL0QunZUviIVn4FIy3M1rWpalqTmnNSlm8jNIGohLX4XM9bfoD7S6'
    . 'wRfs1ZyaI53VWHWhLxck5LUtS1LUmQD44/8AZ6MI9tzwmNZ9DFkgPS/NyJ7BOnlJ0759D/oB6km8gPUk3nMiZUiyJ3ybcyTzOnJZrNSSMLGWp+j+hXqqXxUK'
    . 'lf8Ax9SF1qWpa2TzCnmFFOy15rNTpnzWIZJv0B9pdYJ/1G6MkH2YGY5GNAaKTw1rUs1ms0xqE83x/wC10YOsQ+UXEYCdPFGycI1pFaRWkVpBaI1oiWiJaIVo'
    . 'hW3CtEK0QrRCtEK0QrRCtEK0QrRCtEK0wrRCtEK0QrTCtMK0QLRAtuutuutuutEC0QLRAmCBaYFogWiBaIFogWiBaIFpgWiBaK626y26y0Vlt1VtVU0dVaKy'
    . 'aOqhngYSlgdbkK3IluRLciTtC60QLbgW3CnhZELjxZU/iumVh/8ADBs1kp7G0hsnMpNxk5CncExsyayzLmQRSgSHaZiCuT7VZbdZbVZbVZbVZbVZbVVbVVbV'
    . 'VbVVbVVbVVbVVbVRbVRbNRbVRbNNbNNbNNbNNbNJbNJbFJbNNbFJbFNbNNbVRbVRbVRbVRbVNbVNbVNbNNbNNbNNbNNbNJbNJbNJbNJbNJbFJbFNbNNbNNbN'
    . 'NbVNMFVlC9WNb1ZPPXTzwLmImTWgTSs61LNZqB/5sf8AtdGD+mJeF5CLkWkYGM3dO/8A0DNZoSUsenjT+ImR+NbLJXbO01ePmFPY8CLNP/0BkJOyGTUohbLS'
    . 'yhbKfH/tdGDemJ/OVdtuI34xxFIhpsuWjRVGUkJR/wC9Z0JImydU/iJvWR8qryZDkVmxaJgY34w0TkYcPiZPQhUuHEyMXAv95mhkIVDI0gRZb3aD7XRg/pin'
    . 'zlN9LPwrxbjiLC3HwdWoNH+9ZS8KXxHTes7/AOFbPKvg7/zzlm78KNXS3RYgCYJQeM/94HpTl0HXf/I7Qfa6MH9MR+YPrY96bxUQaAw2ALNnEMLjmiKMwkwv'
    . 'CtLY1WigmJmJpB0n/sYI907MLRKtC0rzBokUY6jswNE0eWq00fGThT+I6b1vfipZXOPC1I6dUIt2bop4czhbrcvLisWcf+8j9yqS67uP/a6MJ9t35Q+6z73V'
    . 'ds5ULuJYTiDWGKvEU2IXAqRTyHNIrjZTcMbw+rXwlYVhkdylwxTCeTar2akdsQgGtd6W8V/x615VWA7M9bsy+RtpJYNhrYib+Dpmd3eM2HDqzW7uLVGo3sHw'
    . '4bbTRHBJ0Va8lqep2ZFlI2k1h8DWrmMUxoXKX3sQWH+p13kmKn4RNlNf9lWvuI60eXCX0VL4ib1vfinWE+Lyeqwof4vVS0ZQgZYbS0q3YGvHLKU0lrxr8Wwq'
    . '8TKphVWaCUWGTqho1/8AjgYaZYZhWAjYr4/FRhfpw+q923HhWGYa2HQ0J7GBUK1uLPhTqTXJLNGzVBdnqkNzEMMwdr9rGaeHUcO6cdowVKfF8HvsK/rFcKi3'
    . 'IsDoUxuMHN4SzPNiTM1uvUknGtV3gtQbBcYgeU5YiiNRe5YX8zH/ALXRhPtufJD3Wfc6r/eTeuD4ftMUoDJiVIbccoFFIrnjNwxy1DNg8kEsYdmPHDcCw7n5'
    . 'sXw6pyHaM3hCY4seoO2Sr4NRGEqBNiuIVCpWpsPCPBTxsjUmHaMJwGo12HDsOK9FgmHVTp4/hw0bH/H7HMRVcGeXEa/KXZIJYwrYbNYpjhchVjB8BxXHQ7wo'
    . '4BUqvUxmxUsLsh9/BacF2/Yj2p79VsIVrGLFiB6Verex6J58fr1bsdk68d3C6tXZmHC+cOoIHbxqgFfFHilwHEMWrBi1LC6RYhZhww5akeHw1Ze1f5eA9Elk'
    . 'nkKpGUalM1BuZPET2bcZSDALjC9eR3lHRIpvRUviJvW9+KWDqX1WFP8AwwHtS15Qni7vi5mxMEEdiYp5FZfKDhXw5puzTS4wxVcEd8I7P4bJzNPD4LOPdnqM'
    . 'Qvj1BrVUOzrSUxKKgfauuEN7A8NDEDpRnP2So4OUmGYDPdFY5SGliGBwwV8K7VU44JMSw6OrQoYfPfVerNYkrVMRp2blNsYw3AaFiDE6MeWI9msNkjnigA8Y'
    . 'xOtaoYjXjxGzPjlGB8YwqoFHtFULEcMxHtTRjBsNjYjnFpq9WvJasTVZorZ4fcFdoqliajUqV8Ko9pKcdO93Y0nZw58YJBQ0dmSw+L/j2Ox2nieLvnDlh0u1'
    . 'OGVrExz1RVJOZtUv5Doi0sFYAmo1wmeuE8cl8dyoofeywv5mP/a6MJ9tz5Ae6173TeDxlrDDJYorV7EI60UkxyTYViW6scmhlmJ9LSFqLhitvD5cNx2lNbpY'
    . 'DXkw2k/aCgKxfFKb4fTx6odaXHqMMTu7vh1uO4NqGWz2m7WOz4nhGNQR1O8MGFDj9EytY7Tjr9l680MfZ+9Hy967WpDF2hpGRY1hldrcxWrPaKlPYr9m609S'
    . 'sOOYahxrDJ2ftBRjl79w0FjeMwXamBXxoWzxnDIhnkeWWnjtSWt3ngwrEca5i735hjp8ew9hxXF6Z0+1EEstbsrBZiI8UwnVellxjE79ynWMsfoQO+O4dGix'
    . 'zDc8QxeCe92gsxW8RrEIS2pBc+ZjXMRLmo83tRsgtg65qNFbZGWo1P6Kl8RN63vxSwhHww2XROq1gq8g24ir2p3sScMVlyHhg+MyYcH/ACmJN2nPmJ+1A5dn'
    . 'cOtNdwexaa9iWIDh9ce1D7snakMr1uW/Y7PYbNQWFYw9E37UfyF2ojyv2zu2uzUl4K/aSCW/Jj4tUwTsnlJTwahiGG2cWxQMNaXtRJuy9qGePDsWlq3pMbsS'
    . 'UWkNpq/afIZe1IZVYbuM38YuvV7R/wDKI9OMYseJKk8jS2Ddq3ZXLvmXCrsOOX73I0w7UfVF2o+vFrxYhawjHJaEb9qYcrmKWsXa5B3d2Xo9pNqvc7SPJCqU'
    . '7QSy2HK0OIyZviTZDiTZd4/SV7UFKuVZobzRhbubwKv71hfzcf8AtdGFe238gPda9/CtNtuzs7cX9LU2vpo45aqw4hjFq7H0ydpJtmpj89epNIc0vGM9EmI4'
    . '/Paiw/HTpUr1ya7NxoY/Yqw38es2o+oMRMMM68P7RS1oL3aKaeKpjJ1q9THpK6t2Zbc/6Fj0VL4ib1vfilhHofGjZaUeizOMASG8h9U+MXZ69DE7FCO3bmuS'
    . '8bmLXLcXRTxa1Tr1sTtV7FqzNalqWpqkz9o7+VmzNak4hesDU41cVt1axO5FwgmKEpZjlUZlHIPaO+zXb1i6fTTtS07Fy5Pdk8kXyee3LM3Gr4yM6wt/87H/'
    . 'ALXRhXtt/ID3W/ucYpSjQ2hdcxGitAylnKT/AHzKz6Kl8RN63fxTssL8Gfiz5KDECFDegJPcgZS4ijMjL/e0vGVYV87H/tdGFe2398Pda+5/0a16Kl8R0yuf'
    . 'i3WHej/9Gw/76wv52P8A2+jCvbb+QPutfc/6Na9FS+ImVv8AGOqHt81/D/Ru2X62HffWF/Ox/wC10YV7bfyB9bP3PLZnd7FWeuODRxzYlSB+dOPbuWGEZ4Y3'
    . 'mls1JII6owkVkYxmACN1DFJMRgUZoK8xwiJE3BxIW4061eOhvQWsQigB8KyfSzO7FQIartkooIywWavWoQogIH4SwgOFaS0t4qpRKyLi7LBowmu0KcD0rRxS'
    . 'TcKNfm7V8adcIqNmWDyWVv0VL4jplb/GOqfo/lYdQ5kmhJ5LWd1sVbcazEVeds3ehUm5iaifPX6FmQ62YLEBOU4cPnmqqfD5oa1TDAnq2Ijry7AwyFCMhR5y'
    . 'YbDWmmO5SlqnXoTSldqnUlgw6eat/cdQ5AiAiVn/AC4sQZyU8JQ2HwdiE60wSw4fPJSljIsJuUJqg0aclwpojgldY22qd6M1SaN4u9Lsss1jYCCfl3MMIjML'
    . 'eGkDUGY7E92jLTaWozURZzKhTCwF/D5qXk4d99YZ87H/ALXRhXtt/Ib1s+/yuVj0MUFHH8Zjk2H2YrtWtDOVyGnenxmeOe60da7RjoVYDmp1bU7Sx2O0eEyx'
    . 'g1itSr4npgjhxizHYsWa8cWF3v8AKq4LIBV8MiB8aj0BYxRxnw/bAsAp1gkp4ZQC61KKvhpx1KcdkZ69wr21Ww3DXgOt3VEynlhkxFmgkCVoamFYUcUd/GWc'
    . 'sPhrieHUcOG3FJXqvVCeqFfDZwr35cOryHaKvWwrXFXs068VKcmGSziEQ18Qmq0gmswVJxthSutY5TIstXkMrfCl8R03rc/Fuqvo/k1iiCWpiZV42xSoLyYr'
    . 'C8dOyEonJu37eF2ZsRvYlUklfEKUghigs7YlVEHxOvImxeJhwOIZbnetcm7yqK7O1iYb9Y4gxCpE72Ip485q81yWrVimxatO121zJ4b9NbCSBsUr4ZahxB8S'
    . 'pi82KQlHTshYaxJzdy3csUrY4nVjklxKq8kNuUli2QYfgrGQ42YyYhiGHz2Jrd2CtLYvxFCd+mcliUp5yxCrOuZGYJ5iokN+rCqBSBcxIoIas12B6uC15Rsj'
    . 'itSMcRxALMXkYf8AeWGfOx/7fRhXpb+Qi+uN/LHGycO9COxdtHcn6oMRevWqX2qxTSHNLwpYoVevbxSSeGPE9iuOJvFUhNo5rGKPKrt57I0bh05HxYQbjYsP'
    . 'O3CliHKQk7u6pzBBNeunbeheOmjxb6eihZarNbsyWpuDYzLlZmOzN5kY5vbLOVU/humV38W6qP8AyyDkXnbh6OqrYkrSdIGQEMhibk5PwKQyFPIbtwZ8nUeM'
    . '3IwkN5DUZlGZkRkEsgAhlkBumMyjN3zdARARO5OtZaPJZkH8VVYZ87H/ALfRhbq62VhVTZSBpd/+hiy+zG/jwg+iimVj+TCXTeCf+eMm/wChsygi1lemY+GF'
    . 'Nnex9/DooHosYpH48I5/pePUnjJaCWh1pdaXWl1pdaXWgloJaCW2S2jW0a2TWya2TWya2TW0a2jW2S2yWgloJaCWgloJbZLbJbRrZNbJrZNbMi2JFsyLZkWz'
    . 'Itk1tGts1tmto1tGto1tGtmRbMi2ZFsyLYkWzKtmVbMi2JFsSLYlWxKtiRbMi2TWya2TW0SGElrjiUhuZKIHOS6W3V4YSbTULETxTKM3jLVHKngNbRrbJaCW'
    . '2S2zW2a2zW0a2jW0a2pFsyLZkWxKuXlXKzLlZlysy5WZctMuWmXLzLYlW0a2zW2a2jWzItmRbEq5eZctMuVnXKTrlJ1yk65SdcrMuWmXLzLYlWxKtiZcvMuX'
    . 'mXLzLl5ly0y5adctOuWnXLTrlp1ys65adctMuWmXLTLlply0y5aZctMuWlXLypoDQwsDT2WceGCRLF5t230M+TxkNqtNG8R8M3W6a3TW4S3CW4S3CW4S3CW4'
    . 'S3CW6a3jW9It6Rb8i35FzEi35FvyLfkW8a3TW6a3CW4S3CW4S3CW6a3TW8a35FvyLfkXMSLmJVzEi5iRb8i35FvyLeNbxreNbxreNb8i35FzEq5iVczKuZmX'
    . 'MzLmZVzMy5mZczMuamXNTLmplzMq5iVcxIt+Rb0icyfoow6GuS7knDCrPL2MWq7g8WImW8a3TW6a3TW6a3pFvSLekW9It6Rb8i35FzEq5mVc1MubnXOTrnJ1'
    . 'zc65qdc1MuZmXMSrekW7It2Rb0i35FvyrmJVzMy5udc5YXOWFzthc7YXOWFzc65qZczMuYmXMzLmZlzMy5qZc1OuanXNzrm51zlhc5YXOWFzthc7YXO2Fz1h'
    . 'c7YXO2Fzthc5YXOTrm51zU65mZPNI6zz414SnknMKNMnzfprTPCZjHbinrnE/wD0URcnrU9KuWenCr/hfw3WjBxf/otWnLYeMIcPgvWitS9cMpRFFdjNPXgl'
    . 'Xd8a7vjXd8a7vjXd8a7vjXd8a7ujXdsa7tjXd0a7ujXd0a7tjXdsa7siXdca7rjXdca7sjXdkS7siXdka7sjXdka7sjXdka7tjXd0a7ujXd0a7ujXd0a7vjX'
    . 'd8a7vjXd0a7ujXd8a7ujXd0a7ujXd0a7ujXd0a7vjXd8a7vjXd8a7vjXd8a7vjXd8a7vjXd8a7vjXd8a5CNchGuQjXIRrkI1yEa5CNchGuQjXIRpqcQp5IIG'
    . 'ntlJ10sSOFDPUuCeGVzXc8K7ohXc8K7nhXc8K7nhXc8K7ngXc8K7nhXc8K7nhXc8K7nhXc8K7mhXc0K7mhXc0K7mhXc0K7nhXc8K7nhXc8K7nhXc8K7nhXc8'
    . 'K7nhXc8K7nhXc8K7nhXc8K7nhXc8K7nhXc8K7nhXc8K7nhXc8K7nhXc8K7nhXdEK7ohXdEK7ohXdEK7ohXdEK7ohXc8K7nhXc8K7nhXc8K7nhXc8C7nhXdEK'
    . '7ohXdEK7ohXdMKapVgU+KRRNZsSWD8rPJbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbprdkW7It01umt01uyLdNbhrdNbprdNbhrcNbhrcNbhrcNb'
    . 'hrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNbhrcNayWp/LaU2W/Kt+Vb8q35FvyrelW9Kt+Vb8q35Vvyr'
    . 'flW/Kt+Vb8q35VvyrflW/Kt+Vb8q3pVvSrelW9Kt6Vb0q3pVvyrflW/Kt+Vb8q35VvyrelW9Kt6Vb0q3pVvyrflW9Kt6Vb0q3pVvSrekW9It6Rb0i3pFvSre'
    . 'lW9It6Rb0i3pFvSLekW9It6Rb0i3pFvSrelW9InJ3/7nksv/AMdEc0MBav8AHRQ6hIXb/stmudcohEpbcUMXB2dnwqu8822WtCzk8UYtZmHRK7OyYCJsQhqx'
    . 'zS14t23DGGGGBAUUJyszO7yAUZS15IoNL6QjI+BYdbGNV4N2sEEfchxmA8RrVKdaCvLbkkAoz4V6pzvPEUMuT5bZ7dSjPaCWI4jhjKWWeE4JlgdcJLVeKmcK'
    . 'hhknkwujliX9vGYhwrfSB/WuTyWnZkkfVA//AFKIhE+YrrmK65iuuYrrmIFvwLfgW/At+ut+ut+BFNC48W9Rr1HsyjSnrTxUZoZRoSyl3eYiUVzHIOTqxsVO'
    . 'PEH+oyOKviN6GCR8UmCfELI0r8g8pRilapeCI47WORcrao41OFi/icG0ckgxYhim1MhGnyeIlCNPA5QGG3HnibXIaNtiotbOxDGb3oHr4nKM+GVYBkrYXDFJ'
    . 'UJ8PUPJwQQtTiqX9t7IYjpaWTcntQ0rs0IUIY35WpQqnBPBWkpVRxeWMgoQVZY7Y0L8t+PD7svP1RxSuFLD1hcI2MQwucYJxPk8Ww+tDLhWKlBHh/CH7FF2a'
    . 'xYgkKxiWWr/+Xi00OW/Ct+Fb0K3oVvQrehW/Ct+Bb8C34FvwKV2I/wDqkRlFJYsyWOLX5WpoZjGGnZOpLFflCxYnksSqGQoZZCeSRNflGnBMUExk5nXxO1Xi'
    . 'iuzBZszyWZFNMUxQYhPXgEyGQ7dGw8zgUqjLbkuXprTVLMtSS3iE1ofIsXp5wnxGaWDjVsyVjfEJ3OeUp5kBEBvjdp2ecisXr0tx7E52C4VnZxauSzsMxQG7'
    . 'y/RD/wDjmazWf/8AgS3lf//EADQRAAIBAgMGBAYBBAMBAAAAAAABAgMRBBASExQgITFRMjM0UwUiMEFScUAjJFBhFUJggf/aAAgBAwEBPwH6SVv4Vi3+KuX+'
    . 'o+FL+CvpIf00P+Jcv/CSt/IXCyxYsMtw2EWLFixbJ/Uv/hlnfJ5LJFuJi+ncv9Nyzv8A4VD4lnfguXzvwXL5XL/UuXzb41/JsaWW4lm8llzOZzLz7ZuVmLoN'
    . 'mo1C5l8r8i/3ENv7F5djmc/oN8D40v5MYXNKysvuJRHpHFDVsr5X/mKNxUho0oVMdNDjbJ8aX0qOFqVvCbjSj45m50PcNzoe4bnQ9w3Oh7hudD3Dc6HuG50P'
    . 'cNzoe4bpQ/M3Oh7hudD3DcqNuUx04RHYbEzVc0j5Fy5CMZO0hYKj95m50PcNzoe4bnh/cNzw/uG54f3DcsP7huWH9w3Oh7hudD8zc6H5j+HqXlyuVaMqTtJZ'
    . 'ykoq7HjL+CNzeKv4G8VfwN4q/gbxV/A3mr+BvNb8Deav4G81fwN5q+2bzV9s3mr7ZvNb2zDqdRXkrGlIvYUu51NA+WTKlSa6RHiK3tm3re2bet+Btq34G2rf'
    . 'gbat+Bt63tm81vbN5re2bxW9s3mt7Zvc4+OBSxEKvh4MHh9tL5uiMTi9XyU+SyjCU+USPw6u+ekqYSrT8S+glc8I5cCZqY0+DxRH9JSa6FGtHFR2NXqVqTpS'
    . '0slJRV2Qg8Q9c+gkl0+muZTp25s1jlfNSNY78D+hKpGHiZvlLuRnGfheVfDKXzw5SMNW2sefXNf0sJdffLCYWWJnpRQwtPDxsspaf+x8Q+GK20pcSVzwoeS5'
    . 'DRbJDfBRkrWZOnfmhq30oy0u58SjqUavcxfhUV9xKyt9NFKCSuSZ1ErDiNFhEnwSiPixeK2KsupOpKbu8oVJQd4mExe2+V9cvLxXL751vSQy+F0NnR1dz4xG'
    . 'tfV/1MF8WShpqlfFVcXU+Uw8Z7JKr1MfR2VZrhirDY+mVy/0Imto5S+njfTwMT4ofv6lKlfm8vEPkXNQ/oSQ+CUtKuVZucnJ5JOTsjDYGMY3qF1Rq3gRd1cq'
    . '+pjnW9JARhvKjYxVSnCm9p0JtOT0nwirShO0+uXxjzuBIuNF+CxGnc2SNkiWGuSoyjwJlvpY308DFeKH7+miHQd+h0Q8r5RpXNih0ESoND5cE+Cv5bKKjKaU'
    . 'ivgYzjemYTBql80+pjcbq+SGWH8tFX1Mc63pY5fCcTtKeh9UfFsNWqSTjzRgvhkKUP6nVmL+Fzpz/pdCgpUqS2jMZV21Vy4UOXAoW5shTc3dijwNFenbmXzX'
    . 'T6WN8iBivHD9/Tp03JiSii5qLiVzRbqQpX5sUbZsq078+CfA1dWK1N052Zg8bo+WZjMdq+WGVCm6k0kJWVir6mOdb0scqFeVCWqJhfiFOsufJl0VK0KfOTMd'
    . '8R2vyQ6cPQcs40WyNFoUF9zUX4aiuhrOPTO1x/D7UtbfPix3kQMV44fv6dB8hscso0bio2IwSL8LJLnnLrw4jDKsv9lTDzp9UWKWHnU6Iw2GVFf7yqepjnW9'
    . 'LHNEa1RfccnLrxSysU6d2Tq6eUTayNoxVWQd1k61jeTehVFPoS65w6Z4KjtKnM+I4iy2UeLHeRAxXjh+/pXKD+bKxThqZOo+kT5zXIp1JXyqVNJvLN5ZCspd'
    . 'Sp1zlx7OPbgq+pjkir6aP0bFiSyuU6T0kaCHCCHSgzdoigo8hrkOgbujdkOk4c0VF984x5FsqE1h6Gr7snJyd2UcPOs7RMR8O2VPVfgx3kUzFeOH7+g3nSdp'
    . 'Z0YfIKCiOvBClCZs49cpwUupsoIVKDJ0bdCovvk+Q2X+lV9THOt6aP0LZyyj1OhVm1yiSuynqRTndcySGTlYlUkRqyRGWsrrlkuYsmhsw2GdZ/6JYmjhY6Ym'
    . 'Ixk6/J9ODHeRTMX44fvjb4ER5xuWI8oomtaHQkynQaeSRIqKVxJog21zK2VR5p/Rq+qhnW9LDNcCXAypRcUU1zQ0IcIfcbpRN4pXOpVqwh1ZtKc/ubGDNghQ'
    . '0mI6ZU48+BoU5JWXFjvIpmL8cP39SjRjsFclHS7ZIuOWS6ZWNKNJW6kabauSfPgX0KvqoZ1vSw4lwxktSuV8RS6G2UZXJfEOyHjJslWk+rHJsu7mHk3C5Wm5'
    . 'zbYmKrOPRix1Rfcj8Tl90SxcahQlB9WXV+XA+PH+TTMX44fvilxYaWumkYuCXNFPgV30OduCQ1qnYn8lNj4F9Cr6qGdb0sOJTSHWSHiB4hjqtmp5W4WUKlqb'
    . 'Pvk3msrsVWSFipCxfcWIizaRZfhx/k0zF+OH74pcWBraXpZOW0VmQHlcvd3JyzuVJcijDnqZjavLTxLjq+qhnW9LDgkydaxvFyEpT+xbuWQ8rl8lk7jKUvla'
    . 'H1FhZSVyWFqItbk87nU0stmrmqSKc2+DH+VTMX44fvilxRdnco4qLXMpy1c8rFhRY4jLlyTKtZQROWp3fEuOp6mOdb0sOCRpTdmQqUYclEq19XJKxZi5jHnY'
    . 'sWykQLXkRVllJa5sqwsuRbJOwqjNZdDsyKsVChwY/wAqmYvxw/fFLjpS0sw7+2cZNEWxks68iTvxx46vqoZ1vSw4JDIwNmhoQ8uRcvwWF1J8nyFiZx6ixjas'
    . 'ammVJ3zS4VLkTdyguXBj/KpmL8cP3xt2zSFSZsWbIw/KWTyvkxsk7E/mNmbI2bGrcCHi4Kps+Kr6qGdb0sOB9B9SAodyasfclxXL5fcuk7sc0K1xLVIlSNmf'
    . 'ex046StHgx3lUzGeOn++HEynGF6ZhsQqy/2YuHy6l9iL1K+VONlwUfEIebHLKfThkrjWdersqbkYCg6k9rLiq+qhnV9LHhkUVdmmyKlkiXUlx8jVY1XJq5Y6'
    . 'iujWzaCfM1o5MteRs0bMasLqR6cGP8qmYzx0/wB8VXDNS2lLqR+aPMpw0LSLho+LLqNNFxvJIn0zWc1kjGRlWmqUSnTVOOlFSrCkryMPjY15aUuCr6qGdT00'
    . 'eGZBkZXiVeZUOpbNt5N5WLcxy0olJNEXGwoxZNJCLFix0IxnLwou11HzIL5uHHL+lTMZ46f74bYmH+yNf7SVsmRhfhw1Nv5sllKBbORONuGSuNCyxFdUV/s3'
    . 'WtiXqqcihhYUPDwVfVQyRP0seGSKdGTFCUSdOb6FSlNdUMudSyLobyuXErlTpnc1XLiecVd2MPRhSpJIr0YN3sYyiqUuRR8XDjvJgYzx0/3x2IRvxUKul2Z1'
    . 'Fkx5MnKxJ3fFJZ2XXiq+qjkifplwJN9CFJLmIeSKtCEyth5U+eTLEaU5dELA1ZC+HS+7I4KK6ioQRPDwmPAL7EsBL7E8LUiaJIWUKcpdCOCqMWCkihiqkIaJ'
    . 'Eq8urRiKjqSuyguHHeTAxnmU/wB8WzNImkazaG0NobU2pDEzQ8TU7m9VO4sTU7lKprhcxeIlGWlG8VO5KtL7m1kbaQqrNozam1NqakXRdcVX1UckT9Ms40m+'
    . 'pGKQo3NNhzgaol1lXSUGaDShIw8Elm4XHHgnzGaUyhhov5mQSXRZWyRWw0ahsnS5cOO8mBjPMp/vhj1KiZT+HTfWRLCbLxSE1cduK50LmEl/TMU9VR5PnlYW'
    . 'Wls0M0mgjAlGxDhreqiIRP06yoq7yukbTsXuWQ0joVK7T5Eqjl14MPVtyfBIeTKk/tnh6sVykKrDua19jUjaQ6DWUoqXJk6Lj04Md5MDG+On++CwkSRpkzZk'
    . 'oaeeT4bjypSekn1KNBVDcolSlolYcdOeo1M1M1ESZAtwVvVREIqemWVFMsWLFhIYytS+64qWIceTIzUumUixJ2J1b9OHqYeEkuYrDhFi5F88RC3PPG+TAxvj'
    . 'p/vOMc31IocORUzuJ8FxlHoTfMwskkakVn/UuTfLjvlDJrOt6qAhFT00cqcElndGouMuPoPijNx6FLEp8mXKlZQJTcuKhRUVqYi3FiHyzx3kwMb46f7ySOmf'
    . '3KcbocSsfb6DKXQl1FG6uaWNWNBpLGk0lixbKHTN5VvVQzqeljlTneAsrZvOfX6CqytYvxwV0dC7L8OKXLPHv+lTMb46f7ygiNJyFhkSwzXQlBoovmTfIn0y'
    . 'eSLcDKfQl1FNo1jdxTNRfmazUJ8zUNjKcW0RoSY8I7E4OPXKqv7qGdT00csNzVi1uGWVSo72/g0ZXjyNPFcxLuhPLHeVTMb46f7KdCUinRURI02yspdSrQcf'
    . 'mgSrS6EpZdfoU+hLqRhdGjmaDRw4Wht6igVPhdFR5FbBRS+Uo4T7yFBLpnOKl1KuHtzRW5YqGdT00csM+YxDzkOVibu/4ODfzZcuGbK+eO8qmYxXqU/2LoKJ'
    . 'qiiU+fI1LKRiaa8SGXLikORqLmo1CuyK5EuopFzUay5fPCYjYVFMqfFaUlyHV1dBXZyRqRqysY5Wxsc6npo5UHafBccxsqyu/wCFFtPkR5q5bgbsSZXeSMd5'
    . 'VMxK+en+xLkWzZNypu5HExfUxFXXyibM0Gg2ZskbJGyRsomyiaUspU0zYxNkjYmxNkbM2ZoZoYosoVYW+YniY9Ikby68FzHesjnU9NHKDsyLvlIbJysObf8A'
    . 'EpVU4mq+dychlR3eSMd5VMxHjp/sRYsjkNj58icdLt/JoQ1O4mXyeWOl/eRX+s6q/to50K1uTNSJSJTSJy1ZWLcdvpWOhtZWKTbWTYypPgx3lUzFP+pT/YmX'
    . 'LmocjUVHd/yaErCkai+eP9bDOr6WOUKUp9B0JIUZo0yNkzYM2DNgzYs2DNgzYM2DNgzYvubFmxZsWbBmwZsWbB9zYvubF9zYs2RsjZFJaeTP/pp/2OJsGx4e'
    . 'Q42yx3lUzGeZT/ZcnVjDm2b5B9De0byh4lEqqZrRrRrRrRrRrRtEbRG0RtEbRG0RtEbQ2htDWbQ2iNojao2qNojaEK+kWLivsb3EWLiRqxn0EzHO+NhnU9PE'
    . 'w9HaSsVJqPyxEnN2RH4bXkr2KuEq0vEv5Ny5cuXFNnKorMaMd5VMxvmU/wBlWrojc1uvLUxKxPFU4cmyOLpS+/8AP5xd0Ua20RjPXRzqemiYT5YSY+bMPRhh'
    . 'KO1l1MLj6eIXYj8Qp1auxR8RwuxlddH/ACYxcnZGwlr0fccXF2ZGlKUdSFC8dQmVPEY7yqZjfHT/AGYt3pspRsjG4jR8kcqOHnWdomFqunPZT/n0npZiXfGR'
    . 'zq+liYVXpyKfmIdtPPoYrQqr2PQ+DbLn+R8W8tDIsUhyIs1jkahSNSNRc1DkahvmXLly5cuJjZh5aZplO9TE6kbtSlNxsQoSjRnGwqGzpJaLsas7FTxGO8qm'
    . 'Yzx0/wBlfy2U+hilev8AMT+HqdnTKtWGEhoh1KcnKqnkoljSaTSJFi1zSWFk0WEsp11GWksJDiaTTlXT0NIqV3Rio/c20VLnI3iH2HUXNFGptI3IlT1cc6vp'
    . 'YmG8uR0ZQqxxdHZt8zCfDoYdc+ZD4dTpVdsmfEcVtpaV0WWk03NAo2NLNJpNJpNA12NJoNI0WLFi2VixYhLQ7kMbOEnJH/J1T/kq1yXxGtIvd3K3iMf5VMxn'
    . 'jp/sr+WyPQx+HcvniYfGzoqxObm9TMDh3faSy1Go1DkarlzUJmoTNRqGzUORcqUdc7iZqNRqNRqJLUrMlShLqjdaXY3WmuiFR1XcyEFBWiRKi/u451fSxMP5'
    . 'byjNwd4kPilaKK2Nq1uUn/PRX8ZjvKpmN8dP9k+cRZVMHSn9iGCpR/wEepV9VHOr6WJR8D43L7mo1GpGo1LK5cuXNYp3NQ5ClfJuxcuOVsr2NXCiv4zHeVTM'
    . 'd4ofsl4eNFs7Z24LZW47Z2LcMepU9VHOr6WJh/mTiNW4ZJii2bNmjkbMcWbNjTS5GliTEmS1fY0M0cxxNJpshJpFpSFCxpZoHcUGaOGnG7K7vNmO8qmY3x0/'
    . '2PoJ34eX0rcNl9G/Cym73ZU9VDPzMJ+inUdOV0PTV5xHBosyzNLNLNLNnLsbKXY2UuxspdjRLsaWaWaWaGbOXY2UuxspdjZy7Gzl2NEuxol2NEuxol2NEuxo'
    . 'l2NEuxol2NnLsbOXY2UuxspdhUZDnGkuXUinJ2PiLtpp9jHqyjPsyLuiziakXLly6LoujUjXHua49zUi6Lly6NSNSNce5rj3NSLoui6LoujUu5qXc1Lual3N'
    . 'Ue5rj3NaNaHefJEVpVkW2mK/WeDxGzemXRmJwrh88OhzRtJdzXLua5GuXc2ku5tJdzaz7m1n3NrPubWfc2ku5rl3NcjXI2ku5tZ9zaz7m1n3NrPubWfc2ku5'
    . 'tJdzay7m0l3NrPubWfc2ku5tJdzaS7m0l3NrPubWfcdST+4k30KFFYZbaqVajqy1MnBTjpZSqOg9lV/+ZWRZFkaUaUWRpRpRoj2NEexpRpRZFkaUaUaI9jRH'
    . 'saI9jRHsaUaUaEaEaUaI9jRHsbOPY2cexs49jRHsaI9jSsq+JUPljzkYWhso3l1fBRxc6XJdDfaMvFA3rD/gb1h/wN6w/wCBvOH/AAN5w/4G84f8DecP+BvN'
    . 'D8DeaH4G80PwN5w/4G84f8DecP8Agbzh/wADesP+BvWH/A3rD/gb1h/wN6w/4G84f8DecP8Agb1h/wADesP+BvWH/A3rDfgb1hvwN6w34G9Yb8DesN+BvWG/'
    . 'A3rDfgb1hvwN6w34H/IQh5cCrXnVd5Z1KcaitI3KUPLnY3ev7hu+I9w3fEe4bviPcNhiPcN3xHuG74j3Dd8R7hu+I9w3fEe4bviPcN3xHuG74j3Dd8R7hu+I'
    . '9w3fEe4bviPcN3xHuG74j3Dd8R7hu+I9w3fEe4bDEe4bviPcN3r+4bCv+ZsMR7hsMR7hsMR7hsMR7hu+I9w3fEe4bvX9w3WrLxTKOGhS6df8w5WNYn/itb7G'
    . 't9jW+xrfY1Psan2zbsai5qOgncuXyuJjeWobGXE75XNRe+V+GXK7ITcna5DLU+xqfY1Psan2NT7Gp9v/AA8oip26EVb/ANWv/Hf/xAAuEQACAgEDAwMEAgIC'
    . 'AwAAAAAAAQIREgMQIBMhMQQwQRQyQFEFIkJQFWEjYHD/2gAIAQIBAT8B4eTxxbv8Ky/9ViJe4lxb/Bb3XNi9tsX4le05cEuLf417MQ3tYiyyxFjfCxliZZZZ'
    . 'Yvcr2mxv2W7/AAnvRQtnsyyiuCHyfHEx/GvklvY3f4bEtnuh71woretq2oraiivzUt2/fsvm3uuPY7FRHso2hiRiYj7FCGihkVH5Kgdjt+HfOt2/flKi9u/w'
    . 'PIVibL2xKEvbv8FujqWWZGYpMT/DlqJHUZmzNmbM2dRmbM2ZszZmzNj1GhzchCQ0Y0ZC7lbXRmzNmbMmZMyZmzNmTM2ZszE73syLZbLZbLZbLLLLLLHqFtlD'
    . 'ieDLhdGRkZGRkZGRkZGRkZilw1J0KO1maMl7DdH3GPCihcV7VDWIne3n3LJT/RiJbtGIt17NozRa28EXs2PvLaTou94y5SdHli3vdi4SFL22QH7s232IqtrE'
    . 'y9mhboT5ylwjLZb/AOW0mRHESraL4zdi4V7KXuQ8j9ycvhCPB5KK9lcXwS2XD/LdbPaHCZQuTkZmYtYU0/fh5Je4/Iq2XByMzqCmnwXGXjZoSG9o+OH+W0lR'
    . 'FjYntFcJDEuGRKeI5mRe0WQluvbh5Je3KVHkoorayU6HIvZEJcHweyY3uuH+WzVjjW8Y8GP+wlu9RIeqh6v6L4og90Phn35Q8kvbkihLZ6lD1B6he6EIXjd8'
    . 'ZRsraiMa4/PDFFezOVIjp5d5HTidKI9JEo4vaOjZ0DoGDiLxsh7zZBcoeR+3LecqRGPzI/qzCJPTjtDTyFoo6SHp0R8bIfPHn8+2/O+pqLIlqtilIU5I6zJS'
    . 'yZE6h1TqsU8iO73fdiVDlRGd8ID9uXgW2tqf2MnMjoyMZRHNiIujJmciM7F+D/l7clsyXdmlFPyRolRqKhECKsUUOCY1RHZLhRKVGLkRhXCHkfufNbT7yZpy'
    . 'xFqolqok+4iJGjsxqmL8Ffd7ciGopE323jNizkP0+p5o8Gjozn4Q9OcPgzkjqjnZDa+NcoeR+5PUqZGWSsfnjDazIsiOVP8AAX3e3q/aR05/B0XJUR9D+2R9'
    . 'JpoWnBeEKO3qIf8AkPT6ahBIaQ9GEvKJeg0n8Ev4tf4s+jnA1NKf6Iprz7cB+5rKpGg/gn54x4RR4Vi7y/AX3c6ZizAxRXB7J7akMtRC8c8Ux+ngx+jj8D9J'
    . 'L4HoTRi155Q8j9z1GnfcjLFkvPBNeCKHvponI0o/P4C+7jikZxFIb7HcQltZe3cTLK/umLwS/kYQliyP8hoy+RPJWuHgU4mS3bXydOD+DX0lDuuEPI/casn6'
    . 'Z2akcXxi9qER7IjGyq/AX3cb7Di38kEX2JdhCKKO29FC8l1CybuTYkRl0tKKR6fUcn33asekjo/9mOp+yKkn3NWUm+xovseqfxwj5H7rPUL53yLExPZIivwl'
    . '93BiGyxD2Z3KFEWyGeCPePcfodGXg/42Kd2OCkqNHSw3fBk9N5djTjij1L/twj5HzvhZZZr/AG8E6ExCRFC9nL2V93KRl+iJ8C4uxRKrfFzjSFCVqx5Y9iUs'
    . 'IWQ132R1fJkqtCafPWdy4R8j4yExi2fDX+wTKKEiKFE8EOK7j7bsS9lfdy1OyFK2QF4I8LPImXskaUqL2dS8nTiPR7UmSTxpHSl2P7RsyqFi12LXuyEslY/F'
    . 'j88I+R8mjyLlr/ZsnRGmYiW8XuxCJbsSGxS5/PJjVSIEBb0JI8bUVtHTyI6bUrY46mVnUmiEnJ997LH3JKC8j04vwLt2NWVQfGHkfK974+on2rdOiOpZe6Iu'
    . '+PkardsqxKufzxZLWih6kWQ1YohqRfyR2Zey46D770Y1s1u+xr6rlJyZrer1U+0j+I9XL1Ol/byj1L/rxh5H72tp5IareKFvFWJVybte588J6iiT1XLjp6ko'
    . 'mlrKXbe6JasY+T6zTQ/Wr4H6mT8HVkyHqJw8Ef5CXyR/kI/KI+s0pHVg/ktbT1YQ8sn/ACGmvA/5GJqvTm7RP0HUn/Vn8f6WPptPFHqn8cYeR+xiYGBgYHTO'
    . 'miWhpy8n02l+hem0/wBH08P0akcZUei9LGUcpH02n+hemh+j6WB9JAfpYn0yPpj6U+lY/TM+nkdCQ4uPnit/nZuifqP0Sk352SOmzpsx203/AGOozJjPUO9k'
    . 'yMhPghCnJGr6vUX9UzUk354I0fUz0x63V78YD5RHqEJ34JWKxcovb1K/sejVaS2W1j2ckjqIsyNTVxIytWep88Vu/O3qZbUUWWyLYnZHTXyKKXDX07XY8bIh'
    . 'wjHfW023aOlJnTOmdJ7xlRDWvzwgPkmWjIjKyu4ltW1GIttSP9jR+xHrPVy0GqF/KS/R6fX6sMmR1FJ1u4J92YI6aMEu5qLuaS7HqBr9cFv87a7TfJCIT+OW'
    . 'poKXglBx87RLF3Iw43RraivsWxTaMr4aEr7bw8+ypkPIltRQoiQ0YiRqeTR+w/koSclR05fo9NB9DE0ovLdvZbON7eo87Pvut/kl4JO3vW1ke5QucoqXknoV'
    . '4PBDTchRrjZra1ulzRpKt4exOVMjI0xce5331PJp/aiU1liZp/BCSl4OqjNCkmrOojNF13MkXtr/AHbIarZb/O2oqlXKO8fY6absrnJdyi1y0N4ed2S1lEfq'
    . 'GR9Qn5FNM1F2Ioh5FvZlx1fJp/aiWmpOzpJEYKI9FHTEqjR0h6TJq1R02Rh3Qmeoksh68UL1KsUlJcf8tvUqpb0UKhbRh+Dqf1ZfJI0EPaHnaWrGJPWciy9l'
    . '2NPVvtIjBLuRXGxPhq+SH2ktSpUZ/wBbOsdW+OtqdOORq/yOpp9z0n8xN6mOoa3rviA5uT77IjKiOpfkW/8Alt6lcaIiQvH4Pql2KKK3ogjT3j5JeHvQlH5M'
    . 'P0VRE05fBESKGiihbs1H3IfahooxRgiiiijX0+pDE1/47Ukuxo+j6f3eR9mKNmBjtZo947/IzXVx2S2URRKIKvwpK0S873tFWRRp7Mj5J+Hxj2I1Mei14NKG'
    . 'PdmQpnUMzMzZ1GdRnUZm9oa8o9j6mR9VI+qZ9V/0fVf9H1KPqUfUI68R6saNbSd2iOg/LJyUeyLsQijQ+3f52krQ1TraIkRQor8Sek7MN6IoRBbw8k/D2oox'
    . 'EhdiLtfk608UMSK30ft3+d9XSvujFkUJEY1+Kzpo1EihLaK4R8k/DKKKKIooh4/J1o5GFcdH7d/nexxTKRZZZZZZZZZZZZZZZZZZZZZZZZONigYmJZe8fJLw'
    . '9lCxaJ0jAxF2LLLLLLLLLLL2ssve+Vku5KFnTMGVW2ku2/yPbwZoUl+fW0fJLwzThYltkjJfntEo0afjf5HtdscaMSD/ACX2MtrL3j52iq2k906/PasiqW68'
    . 'jJeN5EfOyLLEWWWJlmRZZZZZZZZZZYmNj8HwZMy7l994+dns/JR43vayyxssujIsZYmWN7Q9O5Qy2bFIbL2fgyLMjITsXBfcPZ9mOVmXwQW1GJiUUUYlFGI0'
    . 'UYmI0UYmJVFFGJiUdM6Z0zprePkeyJIvaK2oxKKKKMRoxKMTESMTESNPXUIYkl3FExMSihlGJiYiXFfdu1ZgKP8AoER8jHviY/6ReT5/0iI+Rj5UVtX41eyv'
    . 'uH7mXKy9r2fk7Issvay+LER8j52XtZZZZZZZkJ7XtZZffayyyy9svZ8SGr2vlZZZZZe9llllllllllllllllllnkfZEB+3ZZfvWWXtZZZZey4TjZGX72rhRR'
    . 'RRRRXCiiiiiiiiiiiiiiiiiii6G8hKh+3RRX4dFFFbpcHGzBmDMWYMwZgzBmDMWYsxZizFmLMWYsxZizFmLMWYsxZizFmLMWYsxZizFmLMWYswEq3ooor8ei'
    . 'tqKKKKKKK/3Cg2dIar/VYL9mC/Zgv2YL9mC/Zgv3vRiUYiVjVFFFUV3HESKMShGI1W2IolVzh3pE4qKs1Htgv2YL9mC/Zgv2YL9mC/f/AKPHU/ZLWTJSv/5z'
    . '/8QAThAAAQMBAwkFBQYDBgYABAcAAQACAxESITEEECAiMkFRcZETMDNhgSNAQnKSFDRSYqGxBXOCQ1BgwdHhJFNjg6LwFSVw8URUgJCTo9L/2gAIAQEABj8C'
    . '/wDquGsBceAQs5M8D81y9pLEz9UZAWysGNnH/wCjYZG0uccAEH5c8j/ps/1QbBE1nnv0JIfgxby0ru47KItBpW9dtK5hbWl3u7Z43xhruKfA8gubvH+M4pYm'
    . '68jauccdLtmD2kN/9O/Sc1uNhx7h38sr/uN77XY5vMU7mD1/dT+n7f4xuUUzbpY22pfNWK3xuLdD2krG83I/8QHfKKpzLMzgRTZVYYZHt4hqo8EHgdB/8l/7'
    . 'aFaXcU77RrTNvY04J0eQa1cWDc7yT8pmDWhvwb07+WV/3Bp34L2cIdbbtOvT43YsNnNWlyDGCriaAJuoHT01nlG3ZLd9U5mTNrbfqBDtmdtJvJTn5E0slF9m'
    . 'tztKD1/dTch+2YPGTuskVrXN2cDLb8aJhymOxawzF+Twl7QaVRinbZeNyDWirjcAu0ngcxnFdtLJJqusloUsLNjFvL+7rv73Dnbk+l7XsKyprnAMoHXqjHGZ'
    . '35MOqpk0QYPyttFVc3K3DoquyWboqDJnj5rkH5a7tD+AYINaKAbgo5ru0Dqc9B/8mT9tCCF7Q7Vq6o3lSvyX2TQ82LO5Ryg3tdaTmbpGJ44Rlf8AcGaGJwqz'
    . 'Fw8k/KImujfdQA3INbiTRYR/UtmL614bPrUELyC5jaGiysjDtDmhgnjY4WauqE3sm0jDnFoquyyaYREnWJ4J0gJewYljk0n4WEhRj+Hki/XoaFMGWj2wuPms'
    . 'pa3C1Xrmd2zbUTG3qN0MjyXnZdmi8iU6bJ2h7HAb8F4QHnaTYq3hlmvoiBEHeYcu3yhoY0NIpXFR/Z6W4zWh3rwR9Scyeltzq0CdNk7GuY4D4qKF8rGtja4O'
    . 'JtKSKK+S4gcVlAymMxtcRZBV3/LH+APP+5bl9nyNgsVPtHBf8VlB5RrVydhPF16oxoaPK5Xr2mUxg8K1VxkdyatmXopZZauyeR2x+HkmsiaRCzCuJ0H/AMmT'
    . '9tAU3tTo5m2Xt3FCOFhc48FG1x8Nl5T3yvDGlpvK7OGZj32waA5n/wAsqGmz2l/RQPmr2bXgmiDIpgXnAG5WpHBreJX3qH6k5uSHtZDv3BVKj+YKQM2rBomy'
    . 'R6sjCg3KIHB35L011CA4VoUZsnpRrzQcQgXSdm7e16EjK2XYVFFlJbgDTNO/eX0UNdmxdmjrvJKfG6aMPbiCV48X1IQ9r/X8K8eL6laflEfoVqyhh/C+4rx4'
    . 'vqQJkEh/Cy9AsyiPqi5+UR05ogSdmRufdVFz52HyaalSzuutHDgP7ru/vpz5vBj3fiKDWABo3DMWxkzP4Mw6qkNmBvleV7SWR3N2cyzEtgBoKYuVGte08Q5C'
    . 'ptxO2X6D/wCTJ+2gzJp3BszBQV+IL2sbH/MKr2bGsHkKJ+TZM61K65xHwjQjldsbLuSo6zJE8ehXgkf1L/h4mt896bkcTq0Np/8AomzMlaJbNvtCdU+S7bth'
    . '2jW2u1rc7yzVTTX2rRR7UXzQNLzvFyrBAxruOJT4o3WspcKAD4fNMhn2HAqrcnaT+a9EMI+0OGo3h5qpzS5M64v1mqxO20Nx3hVd2r/IuVTSOJg6Kab8bqhd'
    . 'td22PZeX+qEzXh7g2sjOHJdnHRrRe53ALsi7/h6Wu08v9UYpLxi13EIvLwyEXVxNVPbe1rmnU/OnMkFHtNCP8BXf3PLH8TX1TnONGgVKcyMlmTbm8eefsoub'
    . 'ncAhWISv/E+9UkyeM/0q1Fal/h9dZh2o/MeSDmGrTeCpBG0ucCHUCNGuuxuzv/kyfto0ZlEoHzKzLPI4cK6VIJdT8BvC8OCvGhRDprDTuYKZmRZc93ZN8IE6'
    . 'rXeafFkbj9mrUgHVLuIzh8L3MeN4VDIx/wAzVfOWDgwUVTimTxUtswqqdqGD8jUXPJc44k5w5pIcMCEGzsbN54FamSgHzch279UYNbhm+y9rqcfipwqm5PJL'
    . '7MdXc0JYHWXhfae118LPw04UTpZnWnuRfARfi04FTNE5Pa3kndy/xV2jNZjrnt4rKOwlFsxnUJo7QMxGtK79M5a4VaRQhSZFJI0PgeWtqby3crU0rGDzcjBk'
    . 'ngnaf+LPJ/Jk/b+469hLT5T/AIzEUDbTynZO66SB5aRoZTzH7aMv8iT9tDYd0Wyei2HdFsO6LZPRYFYaIZEwudwCZ9shNBeWHeoTHkjobRJDicRmhe9t0uzR'
    . 'fxCovomCbtu1tX2eCd2VbFbq5m9o0ttC0K8EzKWvbKw42fhzvyiJ4cWm9m/OZuz1KVvxRja9rTZrfvU8UraOEZFCpXyS2ZRSwymKgnM0xfI6y7XNDjuz4LBY'
    . 'LArZPRbLui2HdFeKf4ZuY7ovDcsFeM9wWB7izAwkb3bgrEe18T+KnynJ6GMuskfiCbNFsnjmfNIdVoqnyP2nGp0XOpWsbh+mcEYhfB9KxZ9KxZ9KxZ9KxZ9K'
    . 'xb0Xw9ELe7NMcrke2T4KLJayS/8AV6f6rK44pbDXikcjlk5nytoLRTtD8aybJ45e2MeLllrnRtkcyLVBFVBTW3cgv4jk0z+zEpucu0OXMfUWaBGf7Yx1cBwq'
    . 'psn+1s9ubW65ZNAZvZxtoZApm/a+1DxsDMxzwGe12qIyty9rmEbPFPc0XE3L+HDsxZs2nn8SklyPLTRrb48Aoso+3CKQGpHBSSh4DOys2jvKy0vbqdniVk0Y'
    . 'eDIHnV3781plKrd0Xw9FdZ6LFv0rFv0rFn0rFn0ppmpddd/he+88EDO+xwjbtFakLY2/ieb1fKDyC1nOPNXOLT5K54DvL/RXdn8xXtcqc7kF48oKvcT5o2Hg'
    . '+RuVCL9A9vkkeUD8yabXZH8FnBOyfJHt7Ei97cSuygArvJwCjgBtWcTxRfPI1jOJVllW5O03Dj56VRy7+QywCUnZruQtANY3ZYN2Yvioa3Fp3o9hk0cch+JF'
    . 'zjUnHSZI+MSNb8J3oAgMjbgwZ2xZTAydrbhVGKGJkMZxDcwJFfJdjBE2CM4hvuOvj+EK05kcLOL1tW+QWDgVqmvNYWXfuta5asbyr2OCuv8A8C1oacs3s21P'
    . 'HcEb7Uv4/wDReybQnfiSrgqK8ho81rWpXdAqRNYweQV73K5tTzVLxzV1xV6suvCvvHHSL8nkLCcfNU7RjfMNVqeR0jvzH++dXVG953Kxk1O0OMrrz6IucXPP'
    . 'FyuVwKxV9XeSuaGq5x0OB/ujArZK2StkrZK2SsCsD0WyVsnotk9FgVgVslbJWyVslbJWyVslbJWyei2T0WyVslXh1OSr7OHzOs5a0sj3dFsKxENXcBgryrla'
    . 'lc4jzwWoGtWq2vNUYxe0k9GrZLubl4LP1V0bepVwI9c1+HHNqglqwPRbJWyVslbJWyVslbJWyVslbJWyVslbJWyVslbJWyVslbJWyVslYd3cCtl3RbJ6LZPR'
    . 'bLui2XdFsu6LZPRbJ6LZd0Ww7otl3RbDui2XdFsu6LZd0Ww7oth3RbDui2HdFsu6LZd0Ww7oth3RbDui2T0Q7QOqfgaL14LIRxfivazF58mq3Qmzx3o19GDA'
    . 'K+4eSpSrf0WsacrgqV9FV2qOCoFsrZaVhTQtAGm9XNPRbJ6LZPRbLui2XdFsu6LZd0Wyei2XdFsu6LZPRbJ6LZPRbJ6LZd0Ww7oth3RbLui2XdFsu6LZd0Wy'
    . '7otk9FsO6d5ZYKlVlNTwCpqrf0W/ot/Rb+i39FvW/ot/Rb+i39Fv6Let639Fv6Lf0W/ot/Rb+i39FvW/ot/RXWuitE3KjL1ZAatYgeauz1N53DNerv8AZUvP'
    . 'K4L2slPJv+q1I/U6OKtYHiFw4gKt9Rdggb6HyW/ot/Rb1vW/ot/Rb+i3ret639Fv6Lf0W9b+i39Fv6Lf0W/ot/Rf6hVbT+lVGs3T4N4q0+/zcqWugXxdF8XR'
    . 'fF0XxdF8XRfF0XxfSvi6L4ui+Lovi6L4ui+Lovi6L4ui+Lovi6L4ui+L6V8XRfF0XxdF8XRUFsk/lViFnaP38Gr2j22vK5aqvW0FrUqqLGpXBqxq7iqWq8lq'
    . 'gV46VWlEWdQ4t4Kht0+FAurf5L4vpXxdF8XRfF0XxdF8XRfF0XxdF8XRfF0XxdF8XRfF0XxdF8XRfF0XxdF8XRfF0XxdF8XRfF9KxY7mqwmyeBVmQUPcWWr/'
    . 'ANvV1zeHvN+yNo/5Kg2RuCpWvLBUjA071gqXAKpPW8q6p59xX8WKez192q00VmTFW4/UaNuTZ3DirEdC79lV7q+8262RvdwCsQtuQc+y0HqvZhrVffpXk04B'
    . 'UFAPLNjplHyv94pW0zgVxH6hWHeh07TscSqnRuCvIC2lqkFaw9w1ALO9xwTIi41GNN61cFwz2vOmbDRuXtZPQLZd6q5oWGlyUjuAXM+72HYq7ZOem7erLLnn'
    . 'Dy94uVMT5IPmpG38yEdpxaNzRRauCwrm9FfpXCqvu5q94WOk5S8AFy7+5XizzV8n6K6TqFcLXJUIodAOb6hVZjSrdJtcEIwdCgVZMeGlWPp3oLRV8hstVZTb'
    . 'pjTBdnAAAOGAWJkf+iq6gzs81TAH9CqEHNjo7XQImkh86rfp34Itb8S/9Cvb7sHBVHPPa/EnO94ayMa7xac78LVba2r/AMTkS52qLuaNgf1OV2bV40RpecFb'
    . 'GCuGjqi5Y9LljplUbh+62lce94M4rUF/HRo8V81XFnHQfEeYTqYOv0XlO0LR2j3FpuPeRCIXhpFeCbHWp4BF0hsRtVQDRt96u35uaAauKpfRav69/eqUVwb0'
    . 'VwHoqi73YA8s934PeXOcdVdnDyQYTe0UuVMGjAK5Xr51HzWqdXcr3aX+q3uOmF/usG+ma/u6fCMUGtFANMhwqCvyHDOzzuUTuei9P556nAZhG003krsg0Wd/'
    . 'mrbL4T+mbhEMSuysizSism9pwOa7A91WlTgFru1zu3NVoDHBQx/hb+u9V+I4krivNUGfcVsHT8uHc3VKvZTNdivy/t7q1HMflHvFp2pHx4rs4rmBF7q0AxVk'
    . 'D/fMLVR5o57lSpC2ldnuXE9z/vm8+8A3m86Qa0VJVCfaY1Ra8UIRG/EZ4uai0Xp/PPXjmD4zRwVRc4YhFrhUFXO9h+vJBjBQBVdjuHFGSQ35q8O5oEH7bzsq'
    . 'r+nDmrR1gy9F243p34qVCvxVNC4q+yt2bHNQd9eufurUcx+Ue7tc4bN3NWGYb3G5XutfsEWNJXNYV5IjQvWqVewrByuCvwVG91joOHA9yweekGtFSVV17zvV'
    . 'StQXDfxzPHnmi5qL10Xp/PO3OHxmhCEgFNxzOkIJpwRkkN/7Z3dzZN0LL3niqMb5AKhN/wCypWvE5o3k0fSiuOhfnuCvcFXHmtbBb1vW/NctYU0cFjRX356F'
    . 'HgfdGo5j8o93IGzH+rlU1ViMWR5ZhabgAfVD9Cr89yvV4K1GUWsf1V161jRYlYq4o8NPHQqN/cnlmDGCpKpX2nFFrxQoNaKkqpvkOKqcFYZ4f75xyzRc1F66'
    . 'L0/nnbnq66Ib+KDWCgGahFy7SPwv2zu7gUxRphgP8yq8eCsxR2W8UZXnkr8eCose4uQbw0sFrLgrrx3N/ujUcx+Ue7AoDiaqjR1QY1xc87qUTrewT6qg4DPd'
    . 'oXLeqBUGlUi9apPJUcNC7Qoce55jNUjVOKBaagrg7cVadfJxV6sM8P8AfQ5DNFzUXrovT+eenDMI3GjcSg1go0KrtrcOK7e3rfpyV1zxiFRwqCrLDqm+nDMG'
    . '9wEwflRLsFU1DB+qpgFfjo4k5/JWBjvVrd3VCq5r9GoR4qvubUcx+Ue7toKvAvQ3HeU8jgnAb79DEZuGa5WG3kqtMe6odK5Aodw13A56G+M/og5pqCqlWI/D'
    . '/fRe7ic0XNReujIn889d2YOaaOG9HtR7UfqjJIb/ANswfGaOCqB7Xgi+Q1cVUonubdNVuJVTWz+5TT8GzyVkqh0qBX4qy2+T9lafc391cFetW9XnubtMI8/c'
    . '2o5j8o91a6NpduNNy7TKKWtzeCowau87kGsNXG4VRc8G+o07lVysxXnyVqS88M1/c3Y6QTeaHc2TtNz0N8fBWWXR/vo2RtOzxc1F66MnNP56Fh/cWW4dwDuK'
    . '1tkLs6WIxu3oCOPDetY1Bz36GtUDktRhJWp7Nqrtv4lYVW4Lirh3VdOvqqadGCq9o2ndtRzH5R7rVpvVk7lim9rUit9NydUhzHLHNfn1mOK9lFTmvaOuVw9V'
    . 'gr+7cPPSHdBzVab6jTq70CLnZ4uai9dGRP56NDeFcdC83qmA7mjbJH4XCoTbIYCRg25VIQtFGmGgKKgF6vFStmiujWsrm9+dKunRBo9U+vdtRzH5R7q1AlYZ'
    . '8NG5vVXAla5osO9do0XK/u7TDQqkmqeKq01z1cQFSPWKtPNToRc1FoyJ/PTucVtK9x7xu8C5XOKqVhcsM9yo0Ky72s34RuWoxjRwovBiotfJ2ej1rZMfRyvg'
    . 'k9CENYtGBruV3LQottvVbTeqx0Xc9Gid107ZwbmEbd2PdtRzH5R7qCrDcR+yNFU5tbMFafqsG9dnkTf+4VV0z+q1ZpFc/wCq9VrGfKyrMrWA7nDD1WrceGhV'
    . 'xV8oHNeO1XZQzqqdsyvNezeHctKqCPy97quIXiFbZWsSdKLmotGTmn8/dZG+ddO7Er7LkfiDbfwV61dJsRq4udXO5/BShhxNn+kKrjU8s2KvW07qrM2uzjvC'
    . 'q01ad6do8k8cNMDebyvzHDvGo5j8o92lA/ArPDHnn1sFVX+q7GG7J2/+S9lC8jjReA5a0Mg9NABpvNwzvcMQCmguNkNAKuu0LUZoVZN0g3cdHyVCrsPdouai'
    . '9dGXmE/n7qeOysML6qpXkM16AVpl00lzfJVfWNv4jiVrjtDxK8Bi8IDktUlXSfori0q9q7R24UzyBuNESVgVslXMPReGV4ZWu2isOPsz+iJ0OGZ14F1FQGvn'
    . 'otG7FEuwRO7doajSVRwodNqOY/KPdn+n7o8M9wwVeCLIR7WW4ngEDI1skn4iM15W2Oq+FyvjZ0WFnku0rXO9oxIRNWq97VtheJ+i8X9Fqva5A4OamSt33571'
    . '5Ly93i5qLRl5hSc/dRwxVk81zz3plR5lMfJeGCgaqDN7NhI4m4LXkiarnsctcU89OlkZrzmuObWaCqwA8k2uI1SiM9Mxrw0nO31ouzYbhjoWpuioE0/FptRz'
    . 'H5R7t0Rpzz0Vo4DO7WDI24vOC9jG/KpOLldBGAvbQDmEHxOtR/tp0F5Ws9jeZWq+J3IqjxTMWnqjG/FriERoDr7vFzUWjLzCfz91qnZ68M1eOftMo1idiJF7'
    . 'CYohfdcEcoEcjosbaqCrTvaRjHiEDHsHToPUrVbbdxVzWL2sIdyVYXf0OzupvvR0SNIhriK56NFSqm9+bGruAVXdNNqOY/KPdwfxDNXMw73X5i4NLqcF2b/Z'
    . 'xtvDeAXsm4uAd5o0jbG3cAonMBtg3+a7WIXfE3imubsoaB3J72akbd/FMe4tNu8UdVMkOweBvQJPbQEb0HR7BuofhOd3PO1Dl7vFzUWjJzT+fuwdwuRphnjH'
    . 'mmjhmpDQO/Mv+ONuu/d6qeOIXmM0QhbK/sfwKoHkahZQSNUmi/6LsR+HzQeKX6Vhnh7/ADR7eHtI2M2a0RcxnZsJ2a1ooTFWwX0FUXwapG5Udc8Y+ec5wVVE'
    . '9wGtxKux3lY1PAKg1W+XctRzH5R7uyGEWnoxyUJxBG9BV8lk9PwDOH/EMCMU+GUBzXLXcw82pkkjmvDbw2zcgHHorLMNEXau8cVJE0EO3Lh5FCGPWkeg19LI'
    . 'FL1aybYOIKvRz0CPOnvEXNReujIn8/dnt8s5UNdC8L2Uhb+oRcG2SfwmivMn1Ls2Vs8KoWxcqDDRLShYIAwvCbI0xh1KHzVTDaHk9MmygWWx7LGiqNiMnmi9'
    . '2JNc50GgdyHNxCoXXeXdtRzH5R7vLlFKvcbIWu32jLwfLgqO4XFADko28GgaGKxCvJPcXKjmqrGhpP4VeK55DwacwVU1vqfeIuai9dF6fz92ZFWgO0fJfZ4L'
    . 'LC3ABODhQg3qpQ8qnSucr7R9FgBzK2ugWqeuck3BXPJ5C5XSNV1DyVyvaVsq4K/P6ZrsVYkFnn7s1HMflHu8PmVRwrcmupsGlfJAcXe44aE5/IcwpgFJFZ+A'
    . 'mvvMXNReui9P5+7ZVJwbRct6c2Tac3a4oxnEXLm0q5YFXuC2irmrVGbHNchm7Cuq28+ZzXq65XSO9VeGO/Ra8R9CryW8wtWRh9c55DNadS1wUUu8avuzUcx+'
    . 'Ue7w/lNP1RKdHTVKad4dVB3G/wB0l87s1hw1qKd35Ke8xc1F66L0/n7rdfyWUWoni1SlRinmRobwvV7vUBOfIJHuP5qKsEDGu40vzYq/Qdk+tWl5WUEbcT3A'
    . '1vuT2uAEjDQ0/fM0+axUzvzI6eC1HuHqr3h3zBWp4Nfix1ECJJm0NaObVUilicedCrPZOJtVuvWu0t5j3UZ3fKPd5YD8wzub8L9ZqgJ/AO9odONn4nVQfTBe'
    . 'iPF5A95i5qL10Xp/P3DUje7k1eAW/PcvaTxN5Xr2ksrj5XK7Jw4/nNV7NjGcm0V57ueSyXNDhLzbShU9lrqZWPZ88FIXC6jWDzoMc01N1/6pqJO9V73VJbyK'
    . '8Un5r0e0yaF/IWStaOdnyvBXs8rA/msIXsjFL/LeCteGRv8AT7gM7vlHu8cm6tDyVPhKJaKhDsxWaH9lA1+0GCumSFWKO2rM0RY7cd2arzfwC1bXr3FjczVC'
    . 'p1R87kI24Rinr7zFzUXrovT+fdaoJ5LVyaSnF1y13RM9a/sva5Uf6Gq9jpD+dy9nk8Y/pV1wz4Z6k0GYueQ1oxKtMIcOKj7IsvNLLt9yf29o5XS+uFPy+WkK'
    . 'ldsXEO3Am6qvLC2hN2PLNK38TT+yr5Zqe5YBUjlkbycvaCOT52Ba+St/7by1XSzxfM21+y9llUDvImz+6r2JcOLNZazSOY7oZ3fKPeOxkdWRmHJXoocu4rZ6'
    . 'KrbnBXhFbV3kqDTfMSNZxIVqQrtCMNkefvUXNReui9P59x285LYK0uxchYyWO7iKqjGtYPy3LFYnub09ssjWVF1SmOydhkqNYBpuPBWoou2ZZ2bVKFMM7GQs'
    . 'aQ651XKWSxJG2rS2txqN6tguL7NmrjpEue4trUN4K9rTwVllwzNTmcHU0Lvdqi7kqdq5w4O1v3VJcmyeT+myf0VmJpyeU4VNWf7IteKOFxGmM7vlHvEcrMWm'
    . 'qEkR1TmHd3dw93AIeStOwbeq4NGyPeouai9dF6fz7jIw3Dswc2sLqVVWN1eACoyE16r2jiB5lNZStM1EVQK/M4NpXEVTMomhZFY/NaLu/CnbutWuudss0dtz'
    . 'uO5Atjs7iA5Vb2vlvC1ZWH9EWPFHDuQ1uKbZc2wXWbScYw4x1oCnxE2nNNLlHaprttaVXMLRuqrLgWu4HPk8nxPiBd+2mM7vlHvNYnlqpabzonWzVwedHWNA'
    . 'qhXlXBazblcVgVcdOMPNLblW0KcUI4TqfEePvcXNReui9P59xk35RZ6FXlN7TAXqjBXlgi9oPIuWpQBES3+dc9O+JNwGeUv1Qx1m9QuMzWMJvr8QTXtwcK5m'
    . 'O/HGP9M8TaUIaMEASXACtCiStkp3kA1C7VJs2t1VlOTzXZQxluOmB0w9oDt1DgQqQRNgZvANa+qa+Nsf2fYEJdWzQ1qVDlByn2jIz7MNvLzX/VPkM/aPdqMF'
    . 'KWOCDuzZOwY9nJigHZPNHGXYkbI5p8dgRNj1RZF9a3VTxFWwDQVTJnVx1WhNcRCHD4b0KssujN44D/TOY/8AltDOg0xnd8o96CmgOLtYaPtGhw817Jz4/Jrr'
    . 'l40n6LVmcttruYWy3qsGdVsj0KoIweZVqR4I4AaIjbhGKevvsXNReui9P59xIz8D8zmjFXCp4rXa1eSuCwp3l9ysh4Lr7uWYtqMK03qMhj39vc2yo62GRClR'
    . 'WpUs7TI8u/sxRRiV2F7hxPNGxCwV8sxWTP5tzMYPiNFQOKfaNcE3fet6kPEqTttmR47IL+H12zBr/qpKYWj3F2hY7aWwd1pQmWckRuuruTnPdaJNLVE6SCjn'
    . 'wMtAJ2WRgOs5M3VrvJVWiyZIh+uaJvFwUr/xOJ7o/KPe45TgHX8lUYaeKxGe/SfK7BgqjI7EmvvsXNReui9P59xlMdcWg0Q0NdwaPNUY9ruR7i3JWlaXKMA2'
    . 'u02aIxsi9qGF9lyyZ4pG6R17n4KN9sthLLdjzF3S9TCUFx1mR2jg3ELJRQMdFQ/perLa0rW85rbIwHcdNruDxmDm3EL2kQPm00RtBzanchr0+YIm208jmiH8'
    . 'Qe4wwjVAH6LKf4pMLNRYhb/7/wC4+4MvHZPbZqpZpPCxDTg1SybBfc0UzWz8DXO/TuBnPyj3tx3qG2a4tHuIyaM3C9/NXNWHvkXNReui9P59wwfjaW/+9EVX'
    . 'M5kVK/iVqVznH8ytMJBG8KuUvrG7HyQfGbTTgdKkrGvHApgL3UYwxjkUJDUyBli1xViyLHDuSaVomMeb33BAaxowVrXHNlA/DR365gyNpc44AKxMxzHcCrxQ'
    . '+ei1j3ktZsjh7h2MxaxoFzk57pO3ZWoocPRFzq03DhmnPkG/r/t3Azn5R3we4XHSoLyvalsQ88ei15nuPlctk+ritWMK4DO1v53Ky/0PHTwC2RpvHBpJK81i'
    . 'sVjm2Wq9ixcFq63ddrKK8AnPa0Nc3h3cXNReui9P59xkzjhbCcMznNNHYKgwVGi8quHNUfepYz8JqMx7sNkPBFsETmOH42E1UZMTY4qa4JUro5AGkYNFXL28'
    . 'sr/y1wRDxUHEISbwKZ5mU2oz+2bKcola5xJEIsmhHqoTk5c+2A+MOvPJRRZS8SZUHFzqfAOChfDFYrIRUmpIosljygy9tlN7bODf9U5hxaSEGRNtOO5DtW0r'
    . 'gcQfdG/mfXp3Azu+Ud0Hl9CcEWvz030potjjFXOwViE1f8Un+nkr9N/80/sFQ4KzJe3c7vdXZ4qc8GHNh3FRt/v3DWDeg0YBdkNp3dxc1F66L0/n3DXjFpqm'
    . 'niMxd+DWVlmNKoSTXO3DggHupwCssDw7EVGKmk4upmPd4BY9wKqRn4XEI9mbnYgioK+0yUleRTWTOzgMV+tR1aqJkDpax1o1wxr5prjlTZQ0asNi8HnwVXYl'
    . 'TZTIT2cTdZo+Kt1F/DYMn1clk2a7WN6kED4jkrHWbDW3s4LKH9j7VlB2hO8ncnHKe1Lq0DWfupIgbQbvQZG0uecAEBOwtrh599C3g2vcDOflHdNifc4XDzVD'
    . 'tbii1woRmczjeE7gb9B0v9o/VHkMwOhWQ2R+q2K81qsZ0Un80/sM92zwVx7q/pmyj5DnvXBX6VRg6/TMp33BF7sAi92J7uLmovXRen8+5yWQm+zQnNQ4FZXF'
    . 'V1G4FuJCHsKDHarm9o6qkjbsA19fcH0qAzFxwRBuNqwBxTnWg1ti0K4+dydOwOLW1uTvYyl1gtFgXeRzCiyj5q6ZdE6lbj5pkrn67KWfJSMjibF2jrT6GtVJ'
    . 'AySdpc63rNruwQfFNAMsr/a/ByTrZtGt54oujD9S8lu4LIIMkBMUlXMt7VrfVPhZGadqG2yL3EYnkoTHk2TZRRhdIHHWF6knmEnYtNLMYvcU7sC4x7reKDWi'
    . 'pNwAQM0ZaDvVaGnHTe38Or07gZz8o7uxP6OVpu2MPNX4prhuUcrcDoMaOGYtO9UOap2tCX+Z/ln81UXOVHY6dGYquJzz/J3FBnYdINGJTWDcFYbsN/XvIuai'
    . '9dGTmn8+5LfwPI/zV2auYahHPNU0q6/MFTTvWIwr6ImSQYVoL06OLWAFbW5GxWvkKogh1C3VIbW9ESyhva3vbYQYygFalxJqOSA7NmrhUVVgjUO4Z6oO/GwF'
    . 'MtMItirfNEOFCO7txOLHcQg+V5c4YHgmZOXGyK1NqtpGSCOXtyyzrEWRXEqGKLKm5M6J5L6mlocVNJEKMc65RShhfZNbIVmF8jvtMoLbYpSiy3I//wAJDARZ'
    . '8xvWR9nk0c0cx9u927y8lP2wke1riGNaaV9U0R2rL2B9HYt8s8dcK1Rc7EmvcDOflHeWXazE2SI3uxGbsThXQbn/ADK/HRn+fQ81eFvzblgFuV5OjKPy92Rw'
    . '0rR+EVXZsOucfLQD5rh+FUa0AIWLrQrTTi5qL10ZOYT+fc5XHycqoqhVMHK+0fOqDVRpBpw7otaztI3NpS0G0NcU2SQg6ll1Ki1d+ycxrAwOFNXFBrbgMB3A'
    . 'RWR23BrTVrnHcMVkT4i4hsxbRwpQYhML2PaXPLjUbk95oKm6gpci+Rj6W7NsGlgUxUcz+2tPFRRuqo52yNcxxs8CCmRGM9o8Ataix8bw4X0p3YfE4teMCF2k'
    . 'zy5/Ep47ONjpKdo9uL1aZG85VxLtQedOKc4Twx5YTcZhc0eXmpLcgldW94Na55X8GH/T/PuRnPyjuGMrSpotVzgfNXUdyVHCncWTu0PNUdoTebtG9VZf5d04'
    . 'eSv7q9X4cdG7OGsFSVak1pP2zEDXd5Ivdpxc1F66MvMJ/PuXM3PjKPDMXv2QpHsbYDDZB4r4acVfiiY33g3UQEoLDx3ZgVXvCeCa4fEKhGRrb6YEq24gEXFM'
    . 'de2RtmSlKpxsuGF7hSpzB34XhXK0yV4dhWqLnmrjeSmtuLQHCh32lG0tkaWhrbn6tB5KA2n/AGeP+zLcB/uocoBrIIn6j331rhX1WUSsjkjEcZ1QS6+lwRc4'
    . '1JvJ7zZd00pD+Ihv+fctzu+UdztV5r2kfRUk/wDIIugkF26ujZaKlWibT/0Crv0qHDNebhuUgbgDTTvF/FXXjudbdnv7ih2VajvHDSDW4lee9y1Dbd5K91G8'
    . 'B3MXNReujL8wT+fc5M789OqcF2jsAji1v4U4Eajjf5KyHtKsNOtv8lqBzuQqqdkWji65DfReqv0nMa4Wm4rtWNLrqgcVD9nDXGS8V4ITyx2i43NiF4zP2sd6'
    . 'MjZGR3WaWbVQsnslwEeLq0ToY9WvqrUwjbdQWL055cXOO87hwzXrKBwbX9e41HOb8pp3gcdo5munFfJWexb6IFpLozv4Z4m83f8AvTuWo5nfKPcKC4C8ngrE'
    . 'Qo39+5uQe3ci8bJPcX9zZGHeXIPbgdEObiFrvJ7uLmouejL8wT+fcsf+FwKB4hGN2yeCuhb63rwGLw/1K1Y2fSFuWCphzzEUoVfnc0SuLmS4j8J/0UX2dx9k'
    . 'w0tGtTdd+6ys1p2uzfs/+lMcK1a2zimlhNG2qDhVUaKDuMczo/7SXVHurRnlDuFc7W8GjuWI5n/KPcGgYvvPea2wf0Vkm7ce/sMxV/e+dfcY1Fz0ZfnH7J/P'
    . 'ubWV2oYv/Iqjdwpf3OqaKpHRXInusFguC15mdaraLuQWpF1K1LLOQRkkkc553uzbXVceSv8AcLLriqoSAgjN2IOu/HyGYAbzRSHdXuWI5n/KPcG1OCxCuVzX'
    . 'dF4b/pKuhl+gr7tN9CuyWXovur+oXgU5vC2Yh/3FrPycf1H/AEX3iEdV95aW8LCoZLXotpYlYuXxLBy+IKycxJNAMSV7NtW8SthbKprNVxd0W3+i2x0W21Yt'
    . '6rd1WH6rZWyVslYHQABWHuEfNR89GX5x+yfz0xHC0ueUHyUkn47m8u75qlAt4Ksu/wDuvLNcsDm1jTncrLp47R/NVXArBatOioXlVvKuuzYLArDNffo2XWv3'
    . 'V0jfVXUPIq8EaOpEacXXL2s1PlCvEjubl4bvrK8AdV4DV4P/AJFEwdpGTwciYJ7flZAKNutrfXMHfg1undMR55pOQ7ts2WucA68RjH1XgP8A/wCQr7t/5lXZ'
    . 'JGvukP0qjYIgPlXhx/SvhHorqK8rErE58O4LyC7gBvWTDtC2OUF1igTo6EOF/MZozmY0YOPueA6Ld0V7Wn0XhjqV4Y6lbB+pXtl+of6IyQOJptNdiO6jTOej'
    . 'L84/ZO56Vub2Mf5heVYyZlkbzvOnisdMc1WaZjD5lapfJ8rVqZMf6nLVZEz0qr8peB+W5Vc5x5lMfgLQ0K5qtx7s8c+q9wWtZPMKhi+koPmrEPw717JjAeJF'
    . 'Stbufatv3OGIRcPaRfiG7mpn+Vgcz/t3TEc0nId1EDhbH7opx4Bexh9QFSTJnOdxC1cnpzQ7Ui35ZsdG7FRdo8Bz/JGOMWpaVsqNkosyPryR+yyNNqKrOFaq'
    . '0DIS7G2amue/NGWitl4NPJZJ9pqHRFwcaYjig+VtKWr642szPmzRDn7uS5hbdUA/EqG45md1Go+ejL84/ZP56FlmqwbTzgECxnaSj439xZcSeSut/SqG1X5V'
    . '8XRY0PnnuK1guy3m86F2dhbvQOleFXEd855FezF3PPXu/Ymw4YN+EoskaWuG49zGjmfyHdR/MP3RRFLlZyaAuAXaugsycytVjQOJC9uNeua/Qkaw0cWkBQss'
    . 'ZRk7GeJfSqGo40O91VWVt43g0KLsmY0S/ifUpkcrBJZ3lBrAGtGA0Wg2iTwFUx8kPaGla/hQ7NrnR+TccwP51bkOOA4oOpS8jvqBOke5tihIsnGiL3MeB8NB'
    . 'tFOkmB7Ls3OaQcaBDtGObUVFQmPcNV+ymuta76lrANwxTQ43lodyqi8gkC4c1G97omyj4SETN4rTR2Yd1Go+ejL/ADB+yfzzgDEpkDBSyL/M6OK9mxxHHBaz'
    . '2t5Xr2j5HetFqws/dXAD0Ws0H0VYr/yq9XEqpNyvatUBqqcdNoOzVWeHcXdxQaMkRxeKhYry72ktzhg4Yha4qzc8YHuI0cz/AJR3NyDnXUvVVVBjRQZvNYLy'
    . '9xNloFcaZ6j8YV5qU3mc9rsJKFXQyH0XhP6KjgQfPuKloe0iyWneFSNrWR2bFjG5NygPoCadmPhCs5PGxsfmMea9vDE9mNnC/ivuX/8AcUKZMy02tm+4A7qK'
    . 'GkcTKsB1DVQWW2qAuI4kKN7y8ZTGx7LNMScFEcoDhJ2VJLWPPN6FawoeIVRrN4juI1H82jL/ADB+yfzz5L/MGhqGi9rL6NC1WjROe/Hita8cVQd1cg047lVv'
    . 'fUG1pBzTQhUnbU8Qto9Fi7orTATzVxosGq9o9Cr2O6qjajnpkEAjgUX5IbB/5Zw9EWStLXDcdKJHM/5R3Gsrk7kmV/CEM3tZL+G9eA+nNWmPocKHv70CLxmq'
    . '01GCdGNpoqRmf87czPXNH8w/db+iqSaHAKlaKO+ptJ1lpdZFTTcsm+0ESQ5U2jXN+ByfE/Fhp3rTHS1Ga0rimTyBvbt3fFVSPftyXWeAzOP5TnrHc7hxV+lG'
    . 'o/m0Zv5g/ZP558lH56rz78vi2d7eHeX4K0w935LU693fsnFezF34tyq8W3eaua3oqPhYfSitQvfGeqvDZfNpoVR1WngdOxJj8L/w/wCydG8Uc00OjEjmf8o0'
    . 'qBefHOeSiP8A0xmo0a77geCqVersU4P8RmJ45qqueNzW1irRyyhkYvHhOIudTFZO5gp2ribF1w81PG2zqtdQb203rJ2umsvkqbQFaatVlPtnUYKNbTHVTbTK'
    . 'CwDarv4UTCKUFarsmRe1tUJc02acapnaSxljW2bLQVNJE97nSkUH4fNNMOUGOy4nZ4oOflJkFa0s0zTc2/vmi9f3zQ/OF8XRNTuajv3px/srB7Tksls//m/Z'
    . 'rKKcR+3eh7MV2jYPa8SUXuxOZ/LQuuf+6odGPmo/m0ZfnCfzzty2bH+zb/n7j2seHxDvLURog2T2cnnge54u4K/p3Ya0EuO4ISZXefwf6qy0UHlpUcAR5rUq'
    . 'w+Suo8eSvaRzuV9NBrvxsBOjGjmd8o0QBiVqn/fRyV3GMILHFtVRjSVWW9yL2t1m3pxGAZfp3ADvcp8qfvmh9f3zRvdg1yumj+pNpQinFOod6YwOqReU4NcQ'
    . 'HChocVAX2cnyXJG2mx1vc5SSuxea+4yctEPHroxc1H82jL84T+eaOP8AE4BUGAuHc6zgFqB7vlaroX+tyvidokeXd2yQ0HCu/OGy+0j/AFCEkLq6Jc4gAcUe'
    . 'zu/N3gjiFT+yu1pDi73CH+Xoszv+UaPaHfgidHI/5aChd8QdQ8lUSTAVAAjAACsmR1s/FvTq9uKGlXOrVTjfa/TMe6DXGlQSm6xLXUo4C69Pa117MUS94bSv'
    . '6KsRJHGikc+5seKbc9naWbLXN65sr5ZoR+X/AD96k9NGipoRc1H82jJ8wT+eaF/B4VNC5atkq6NrfNzl7WUf0hawLvmK1I2DkNDg7iqP/wDv3xG4Lyz2mGju'
    . 'KAk1Xfoc9+tJuaFWU8gMBmvwWzd3QPxyXnv7jmb8mi3O/wCUaAb1VkYaWR/Kr1Vu5C0AVSy6teGYkilrMe6tSQxudxLU4CCKjsdVERxsaDjRuKtiNtaUwFyo'
    . 'BcnMO9X5sr/l5ovkzRxbib+Sid9mjjg3dm6tr1Uc3YMgke/UDd7PNQTQNcHFzmkuONEIBDJb7HtftFbq0zQulbM/tnllY8I/MrKDIXuhhu9kKl58kIu17JpN'
    . 'xcL1JHJMI42E67hw8lG6OTtIpG2mupRNYC0V3uNAmSdpHLG42bUZ3puUuFInGg80JXyQ3tt2betTkjLG0WBxIFcxEEbn0xouzZG50n4QL12ZY7tK0s0vVl7S'
    . '13AhUcCD553/ADDS/M3Qi5qPnoyfME/nnhl/E3uzno4VC4t3HNyT+BvHdEeSOjZmbbi/UKzkgbU/HZwVcSd5z07oJvLPTf5K6F69oyRnNq1XA91Q4JnyaIzv'
    . '+UaFo7Ts3mcAvDEY/O6iqGMd5NcqSscz5hTNk3qP1XlmLcN4WJomR1vJzv7yr3BowvzY45qFwBpXNlf8ooKL5BmbIBWmI4hZPEyFwyWN1tzS69yMjBOJSfjI'
    . 'oAo4oO3tRknXAoap0Uc08hc2yGuFzM2Tgzuh7NxMkdmvaqWKOf7ITN2gN+zwuRyjtGRRB4fr3VUglnh7K+SofSvlVNtGGyG0Y2J1Q0cEImloLvxGgWRw5dZg'
    . 'c2ShbHfq/ipxVY57bRLRjQygApgpft2TNj7KIdlLS8ncPNZDk7oHOY6E+2BOoc32MvfFIZg9rmttV8l/GZIDQ1YKjnesmfM8tkfkga6Te1x3r+H9m/tp2x1D'
    . 'qVrfdioIZ5O1yphcXuxs1+Guc/OP207sDni5qLnoyfMn887m/wDLf+/f0OCsnMfK7ugjo1doko91G7yzWWazlXF5xOfXY0+i1HPZyK1XtdzuWux37q4hXA6U'
    . 'ZG6PRGd/yjP5C8oMYCXHcFXKn2B+FuKpBGG+e/rno4VHmtjs3cY7kyAutBribVFcU7Ay/CxOdO6prduoqW7uSeWOIk/FVWMrkqwjaO5WmEOHEI6diMtthzQQ'
    . '7geA3qRoyftXNfT2ZuomM+z7TSaVFf35JpmaGybwFI6hLQ2oHmm9iLVijg6pbQozERizWyK1oCOSjkNjtLrifJPtOtv+Gl6+8AuvBcRuzZWP+k79kE35R7gA'
    . 'XEgbkYmyvEbsWg3ZnNhlcwOxoi+F1CRQ1Far7Q4h8uOsKr7WSHTfmFyHsYY6f8ttK5/617GJxH4jcF7acA8GCqvj7Q8ZDVUjjY3kFSeMHz3hF2THtW/h+L/d'
    . 'FhucM8XNRc9F/NP558pj4tDv19wYSvZ1rx7tqOhXSce7ydw3goBt7jcAqYvdtO4oadbIrpUTfkVpuB0Bnf8AKM4I1Gm8vP8AkqRNv3uOJ7iuCdIHOlYbyTtK'
    . '1HG9wOIsG9WjBKwjcQvu8gHCi8B6lMos2zc1XqukHFoLhgVcq0v49zK3iw/sghyGYACpKNxuuQcWusnA0u7+5Xuog2MWqrxI68FYlbR2YPd7OPicShZjDnfi'
    . 'ffpBVkbr/jGKMlA6Enabu55ouai5nRfzT+edo/E0jRwK1rua1Xg8lqQyH0otho5uW0weivmPoFdITzVH3Z2jcB3jUfdRk8jqObsVXaHHAd+F/SFZO9U0n/KE'
    . 'C+kbOJQdZ7V/F/8Ap3lHk2ePBOAN40DnxuzkkgAbym0cNbDzRFRUJtmRpLsPPNSt5Vmt5TXC61uK7SyaUrRAtIoVZs11LSB4p3JBegzOnkeG9k2rd+tuWVNy'
    . 'YtdbmbJtAXWVkoNbFtxN/ROc42Q2NxqMQsqMQktEso6NoJcLOJUMboqmZwsEM2RXjxKifHGx7GMe0tbfac0fusue/JIrQYCBYwPdF2YHfjmdQa7L2oSZULUm'
    . '5m4d15bwreR3H/ln/JRNlY5jq4FQ8zoyc0/nnyd5wDwuSv0NZoKuaB6aVDeF+U5mfL3jUe6HeRfIP29wfyGYPHI6UYeARTA9xVpryzY6GJqr9kqoNdNw4iij'
    . 'fNe1kYAFd6nY8NpJrY4Oqq1uEdhpVWvrJYsEnf5q20CyIwwIMtOd5uN6aeCD+2e0t2ablBZc8Nj+O1emxsFsNN7SdoIFkRiY11ujjv5JvaPdaFdh1MdyDWig'
    . 'GGf0Glc4j1VLb6c0C17gQa3FPImfr7V+PdFvrmbTkgF5/sr+8o4A0wruUPM6MvzBP55zIfRRyfjaD3rkC4ouPeNR7od5ERiBZOa0KNZxO9XTn6VcY3/otaJ3'
    . 'peta7n3U/wA1MzmcdKLl/lno40K9m1zvRbNOZXiRt9CVrZSf6WrVmlBVY5RJTc8Kj2Oa4K4565jHJUt3X0CNjea45ir/AHC9OkebLG3nNzA9zqFeAVaZTkmT'
    . 'vbR0grTy0LlrOAVlge93ALViYPmctdlpvkVrsc3mFjow/MdGX5gn881EGj8Kg/Lq9653fNTu6HefkOKtHw/3Q0LxVbFPNty+I+qu05T+YkZw4b9GLlnwGn58'
    . 'UQbnLWzcQqlVVGtoFgsCsFgsNC8raCvlZ1XjM+pfeYvrX3qL6l95YvH/APErxHn+grak+hYSn+ldjEzs4t/F2ahvat6xPRbX6LaW0FtBYjv42/FHqHNVyxoO'
    . 'KIiv81RvqVcKu3nQ1mNPotWrORWo9p5rWvzQ/MdGb5gn883mUVLAfmHc4rVHVX1zBo2R3wR93iZ5VPfOd5IIjMRv0YuXd3oW2ErUY4eq2f1V7WlarIR/Sv7H'
    . '6FtsH9C8b/xC+8O6BfeZF95l6r7xL9S8eX6yvEf9RV73dVesMx92xWKxWObcsGrZCwVuL1HFXscHL2Y6r2knog1ou4oNb3UHzHRl+YKTmgEAnJjt2B08Sq30'
    . 'zVWwtbDv/RHuR30LhvaO+sjMfO/P5IZ4+XeFrkWuxHuJ/uK0dkfqqDu8n+Y6MvMJ/NVOJzCqqmHeLjo7lfcPdPTuh33Zu2N3lm3kd3XODn8whni5Z9a7mtoL'
    . 'VY8/0rwpOi8CVG1DI30VK36DHb8PcT3B95AQ4DRx0gofmOjJzUlcAVdgpHHGlM9l+w67uK+5Hkj3I7/VN3Ba7SD5K6qcbSup1V57ojQ654+WfWAKuoOWjfju'
    . 'Ksvx48c7R7ie4PvIKBGeriWs/Urwwed68JvRXAjk4rVkeFc8eoWtZ9CrygouZ0ZFIfPNzz0QjnvaMHKrHAjQxVGq/wDu53NX4HFXGq3aVdG/RZyzXdxQ9VZd'
    . 'jmBPD3E9wfem1zCSXDc3uaqLmdGRPGnVri0+SvIKwWP942TvzXXd91z18u7rwzM4+4nuD70ym4K/Ad1RRczovUnPQqdUeavk/RbR6LFYrFbRW0ei2z0W2ei2'
    . 'z0W2ei2z0W2ei2z0W27ots9Ftnots9FtnovEPRbbui23dFtu6LbPReIei8Q9F4h6LxD0XiHovEd0Xiu+leK76V4rvpXiO6LxHdF4h6LxD0XiO6LxHdF4jui8'
    . 'R3ReI7ovEd0XiO6LxHdF4jui8V3ReM76V4zvpXjO+leM76V4zvpXjO+leM76V4zvpVDMXf0rxD9K8Q9Ftnots9Ftnor5XdF4h6Lbd0W2ei1Xgq8aHXP6DPgq'
    . 'QsJXtJWt8gvFcvEK8QrHNef0XjO+lVdM8nkvFd9K8V3ReK/ovGd9K8Z30rxnfSvGd9K8Z30rxn/SvGf9K8Z/0rxn/SvGf9K8d/0rx3/SvHf9K8d/0rx3/SvH'
    . 'f9K8d/0rx3/SvvD/AKV94f8ASvvD/pX3h/0r7w/6V47/AKV47/pXjv8ApXjv+leO/wCleO/6V47/AKV47/pX3h/0r7w/6V94f9K+8P8ApX3h/wBK+8P+lfeH'
    . '/SvvD/pX3h/0r7w/6V94f9K+8O+lfeHfSvvDvpX3h30r7w76VdlD/pR9u41/KvFd9K8V3ReI7oto9FirtBqi9dF/NTc81BiuL+P+BL7wrTdnP1zgeQzUG0jJ'
    . 'MaRD9VYiFiMbh/gO5UJoeK2q5mKL10X81NzzW/iOGhcFrOzapV4/v6hwKpm656+QVSgBi8oRM2GXaFTqjzWsXFfEF7N1ryKo4UP9/B7fVBwTFF66L1LzzBvA'
    . 'Z/JUGherTcP7+Gj6BOT3H4WaAkftbhw0aOx3FFrsR/frh5Km4pnNReui9S89EBBkjqDGnFexAa9uCMbmkP4IS5Te7c3gg6M0tYtRBRH95UqhQ1qjU0RaMwHE'
    . 'oEFC1gh2eduYZ3fKFQqf5M9+Db9G1PiRs8FZ3bkJOFx/v30zQDcFF66L1JzQztzAtNCF2cvij9UJSwWxgVfe84BF8hq45jnhmhiDZHFt9fLNlEznuaYq3Dln'
    . 'ybsnukdMaUoq5VKGflbeVNCx1prDQHTvfDs2se6bDEKvdgq5VPTyZ/qnDgc0odIWWBW4Y5wAKkouLHAA2SaYFRQOcWh+8J0DXFwABqVI/KBK2OlGOaLi5GOV'
    . 'rmvG46LYYRV7kHZZP/Sy79U4cDmigLrIeaVXYscXCyDUoJidyTjgFquvTR5pvNWn7KwpnbyzDO75Rmn+TO93mrl2nUcMwll2tw4K0cdwRe/EqQeWhUZO6hbb'
    . 'zZO9+Xta59aj/JPa1we0GgcN+nLljmVnwBrhenZb2kdhvw70zKMqlsxuFQ1vDmoG5A5hpW3ZNdJmTtdZLt6tZZI17/8AqH/JZR9qm7OMH2e6qy10wL+y2d3H'
    . 'OWZOy0QKnyTH5REWNfhXN2eUNtMDK0WU6/ZxRPs3CqkjhLTlNRtOq7HSyJ8LKOkGsa43aBP2c0DbWf8Ah8WSMEbpsSu0yyW3T8ZoFN2JBjtGzTgn1AN29OoN'
    . 'yJbSg4p7rYaW3UQFsOroBrcSrL8c3pmi5qL10XqTmhnbnE0w9puHBBhcA44BcJBg5Fkgo4ZjnySOKVjnizaaDhqpj5I3tY/ZJGKy5vH/APyndrUQx7VN6OV/'
    . 'w46rTR1DUL+HygbDq/oE/wCzvfHMy+zX/wBrmhiygk5TK2oNf2X2K2AbVkOKdC8hxF9RvUOWAvtuN4OCfXJoNaPs8MEzLe0raNLFFlLpJJbUbbLaOwU72vDe'
    . 'yGHFOyvLyOzrZAJoEww17KQXeShZbbYe2054+FfYmgPmwrfXqpYK1DTcUx8kbmtfskjFS5SwtEcdccTRZLP2jLM77A8lEbXa6tTdRNy3I5HuYBrR1/yU+WZU'
    . 'ztOzOzStFGcjycxU2jZpVZV8ikiyguwJaBvUkf4XFqyLKMntdrjrYYKaF4jDJHWjQL+Fy5M0ttmhrvuXZMuLw0X8l/8AD4ssssA7YEBZTlc0jn5ZHtHh5KCT'
    . '+JRSNyV+9ZS/+Hu/4ePZt4lQsl2HOAdyTMnyYUEgFKneoJX2ZAQcP1Qy3IiS8Yt4+XNdixwYaVqQsqn7RoEBpQ71/CcohLvauFa8kf5bUDimiyQU60FSNp5r'
    . '2itUuqhZQabitu5EcMzeWiflGbKPkzvHmmvpWiDm4Ltf/Hci5ytP9BwzScs/aQwdplLnVrvxQstymoZ2exuU0ksMn2u+w0p327IzYsapkF1VlWTyVbG0ustb'
    . 'zWV5RLH2xhcWNbSqiyrJMne2Y3Flmhp5hZM6r45z4to4BNybJMgmkptOaz/NRujaG9o2pA4qYSPc2w2tG71NHG0uktG4c1lb58nkGUf2YNybkmWZJIcnIsgl'
    . 'mzz8k6OPw3C00cE/LZIO3ktUpStAocogaGiS4gDeskyiF7niXElSdhZ1BfaNEWQxl7m40TJosmktt8qoOkhMGU/DaF4P+iacpyR9mh1iLmniv4zHGNqzQcwV'
    . 'L9tyXVs3GRqEBHs+2s08qoyfwyKRkRb/AGYqFk8eURZRLCx4NHi5ZJGKQsmucWhSwxlxaIq6ympksz4XvJcA3HzCjyyFtjtDRzaUvTnEVonOsWXBNhh23cV9'
    . 'mc2s1aUbeqHJZvoWQtihe9zBrBowuURnycyPf4jrFqz/ALIdiLLJW2rPBQyQQ28pOtVuKsu+1bNilncpu3gsTCr6kXpuWst9rXW4Y0X8PnyJj3Piv1RWlwT/'
    . 'ALZkzoMpZskil/lmvrQ3XIlw1eBRFkBu5a7DYrem9izV3qMC1Y3p4sVbuJUgfW7grcTCQLsFbLbLhm9M0fNReui9P5oaAKa6YXceCqNZx2Qu0e7XXZTmkm48'
    . 'UBHe5uLkSUTnhZkrAJhStGUosj+yttCMbPoFlMmWNsDapiaBCx2l+NGUon5PkVD2mNGUATGZXVrwKHVqCnfZgS7cAyyESccVCXZNI2Vrdp0dw5FW4Y3FjHtq'
    . '6l1ybTERiqbk+WA0aKA0qCFUdjX+T/snMcHtZuJZcU8ZLVzyKABlAsqfNGWMc24uFKp2SzQPey0S2kdoFRnKPi2RZqnh9tjdxLcUTk0dp/5I7KkmftPNVkn2'
    . 'RhkYwbI9FlH2thZGbw136ql4DcPZ/sg6a53546pscbH9lvc1tKei1Xm/8Ma7CFj9oG065OdKCY3iyabk6SEAv/LFT9U+R2LiXJseXMo4Chqy0CqtbHXyg/2W'
    . 'TyQsIjgdaFcXLtTXtP5et1QlFoym4ixf1T4MkvMtziG2QFkphY58bcbIruU5lY5kLh8QperWoX/yb0HZLE+6jR5eZTGZaW2iKirLSazJ43Flb7DbICHZ1NTf'
    . 'ZjpRdnjG7aPZ3LIxFdBC+0XEIyZO60yyBWiBdgm2b6LFYresVrXLetUIuzM5aLvlGbKP5eehwddmtNw3jiu1rqq0cNwziIYm85zGWdrDjTAhfdpOqqcmHYcK'
    . '3r2OSmv53J2XZXqVqb8TVZa7JIPtGTOlJ2qUTJJmVc40sNKNrJfZ7qOvXs8mfX8zl2s21gANymynKqRgspZqpRYtwvdapwQpkx7PfrXq7Jn183J00tATgBuC'
    . 'AjydsmTF1zrdKcVk+TZM21I2r3X4BZHkbjakBH6LLIgaSE/5J/sIpGPutW6KO2wvL8AEwxZOBGMQTivZZO4O8ypMoeO07XbCfPk2RPsD+0dgP9UJQ72lq1Xz'
    . 'X/EZPrcWFeyyZ9fzOUOVStsQMNQd3ojPDRxY0NcP8l92krzCY2xYjaa0rW9HsxW68JxfcaUTK72GiOWQsbMy3bvdRdvM2/CwDvT7eTGnw0cj2uT6u6y69dq4'
    . 'WWgUa3gF2L2drEML6EK7Jpa8wvsmSZPZtXkVvKOT5Q5vaONwHGqZHlEJcWilppxTmZNCWE3WnHDNaIqMEZmaqFprSFdGa81rMv8AJeHfzVGNNsp75rkWlhN6'
    . 'sNbRuY8jmi5qL10Xp/NDQodlXaNluGiIqMkYMLW5dm6yyM4tZv0gyKFrHUparVdiGNe8YPcnSSOtPcak6DXjFpqnRsYImOxvqU2BsDXWfitLtJzU7gMBoNie'
    . 'xsrG3CtxRjaGxMONnE6bsiEcdlx2qX9wIpYu1DbgbVCiyGMQh1xNalQxNyeF3ZutVIvWUnsWOdK+3wARlndV5/T3FnLRd8ozZT/L0A13iD9dGpx3BFzsTp9i'
    . '6QBlKGyKVT2ZPYo41vC7TKH2ju8tDspZPZ/haKV0exgLA2tdm9PnZJWR9zi6+q7Sd5e5dpk77Ll/Zc7K7TKJC9/noOyVsp7E7tDsIHhrKk4XolxqTic5LN61'
    . 'ymvjcWvbeCFjEfMtQdlElqmA3DSE0NLYuvVvKH2iMOA7oEblRxu4DQPynNFzUXrovT+aGjdgrxRbSuqV5f3+zlou+UZsp/l6FypKLXmtqnMLb6BUib6lVcan'
    . '+/j8js0XNReui9P5of4Ij+XRPyjNlP8AL/wOfkdmi5qL10Xp/ND/AARH8uiflGbKPk768f3Hfmv90PyOzRc1F66L0/n3wAvKa6eJzA7CqijlaHMNbvRRta1j'
    . 'jawfgUY8oFkB1HWf8k9sduxutihTI2bTjQISOLC20W6rt6P2iQxtpcQKpwhLjHuLhQqjGlx8hmswsc8+QRa8FrhuOZ0rYnmNuLqXIkNJAxoM4LmkA4XaH2yZ'
    . 'rsov2G4N5q3NEY4jdZixWVvLPaMeACcQq0NOKJANBiu2MsOzbs2r1eppi32rZAA5Me9j53vbc74MM1HtLT5jPk8oGu6RwJVqhs8aZqtkiZfSj3UR4VpXcrEr'
    . 'Q5th37J2V5QXyAf2cf8Ami6CPs49za1zshDg21vKdBEyV04N733U9EZmRExjf3cfy5hnPyjNP8ndtMr+ziJpXe4+SkDG2hHUnkmtZEWEM7QF7vh4Bfw8DfEA'
    . 'nxPpVppcqAXoucGRiI6xmwCDDJCGya4fg1PnHYyNA/sTgOSExi7SOtn1Uk5i7Ojgx4rfaRnZZpuFbzmbM+zZ3gG9vNB7soEcpvDTwTo5RR7U0ZZaDXMtixeU'
    . '77LbLGMtOt3KUiCKkYsl3xc1GxrD7TZqmNdR1vZLd6eHUiEe2X3UQa8hwIqHN3ozMs03Nre7lmZYIMjnlnZ70SGFwZrO5Jojh7LsmF4tOvLeAWQNG+BoToX0'
    . 'ttNPJexyuJ8o2m7uqljsa0V7qbkG2oWF5tta7bcskjDdftnNomuksFpuq01vThFZAbiXJ0cgo5ubJaXkwtWTulDbJeBqmtFlrCGfaHP9mZBqr24Ae3VsgUon'
    . 'xZaXtLf+Xep5Yb4oz8W1RBz2lodE4t80TkjYjlbNZ4kF5HkrtaSR36ppkskO3tNVHlMT7bcJB+EoNaCTwCe+absmtIaLt6BfRzDg4dyfkdmi5qL10Xp/Pvcm'
    . 'IyhjnSmjmDFqdVvZxMNkeV2Kil+1nKYHG6u4r+FzasVY9bduT5RlscLhJUB37rt2ZdHG7B1RvG9WonWwGhpdxKyZoyiOCaIUIdvQkyjLoXtbfZbvRyhmXRMD'
    . 'r7NMEwsAlZsm67DFSxRTMgm7beNpvBSZRlE0dMexTWZDl0WTxYuPxOTOzJfYbZMh+JZLNQ9pKXVPknSZDllIY474RdRZKyCeNtPFiIvcnxOYHM1xfuTbewH3'
    . '8llb+1jlhuMVkbCt2AHsmpa4rLJX1rE0WacUf+IaySuxRPlfl0b2UoY2jaQyiHL42sBtBp3LL4TKIhM+01zkMlZlDJ3mS3q7llGTTS9iZKEP3XblV2X5PZWQ'
    . 'RxkTtjowmm0styMzNh9taaTgp4HZUycvpYa34VG6egbxO4qCSSZk8gfTtG7wspyg1tMIAQIyqJshPhnFR5Kcuja6JxJPGqDWZVEcljYWPYRe48VFLINQFOe3'
    . '+IQWSa3p2Sxztne59rVFwX8PlkaIrUNl6Eo/iEJj3gfEERFc1z9VPjY3VaRQHenmR0MTpYw0MPwnioRHlsTDCLBNMfNMa/LW9vGLLpCNtRf/ADCz2bLHs96N'
    . 'mtmt1e6j+XRd8ozS/L3VZ4zIymFUxhhjeGGrScQn2chuk278V7PJA2UNsNdXAKGGXJe3kj2CHUXaTi4vq4J00VnsnOtCStwT45MnMzGuxDqVKYJsh2LmgOuo'
    . 'nM+zMGTkUsMu/Vdm3IB2W1Qu+JOE+RA29Y2XYlCmSBr2AtZQ3AI22h1GEgHin9tkdXSCklHYr7l8Nja+FWmtstADQCa3KNuV5L2jmCyHAqkOR0Y4UfV2KdBk'
    . 'GRFsklxv3LIIms7WZjDaYOCgbLkxqDaEdq9i9tkhdfXaxTTYDGMFlrRuUMuU5O5ghabMpN1FC6SgbXomzPs2GvtF5diFI1mR6jzr37SNjJbMtjs2mtwaocnk'
    . 'yRksrRZa4upci9ws23AXbl9nyeOzBGbmhm0i9mQ0e659Xbl2seRnt9znuwWTRxRl8zJTJ8yDTD2DnyWrBdU81LH9ndNBIRaIuopLF4FGpkuSt7WFzAGkblG3'
    . 'sWy5RC0APrcCrGTwlhMgkdadW9dq7Iqym+trenyu2nGqDsqyO1LS9wdinZN/D8ksOlxvqSFkTX0fJEwh7fI7kXZNkdmWlA4uwUToWW3g3N4rJ2yZPZ9pbMNq'
    . '9SQ5Nk3ZdptXqPKdiFl5eU5seR3E2jfiVYihMdp1t5JrU9y4/kdmi5qL10Xp/PM1/p3dy9vk0Msn4yg/KYY5WNFGx4Bq7SSg3ADADT7OCGNkhuMu8qjcmiMw'
    . 'wlOKdJIbT3YnP2EsTJohgHbkYY42QRHEM3oMybJoo5aUMu9dlBCyOQijpd5THuYHhprZO9NjbBGzJwamIfFzTI2xtihbgxqJaGua4Ucx2BR+yZHDA8/FjoR1'
    . 'ZGyw2zqClc5EUEfbf804hEm8nNbkhbMKbLk2oayNuyxuATwGtfG/aY5EZNk8UJPxDHRtuhZLdQB25GWU3n9M4MkMMkgweRenSymrj31BuuzDOflGah+K5U7+'
    . 'zbdZ4Vu0y+KlSKXjSDmOLXDeFba9wdxqquJJ4nOGue4tGAJzUL3Ec89RdmDRI003ubenPeaucak5g6Nxa4bwqvJceJRax7mtOIBzUa9wHAHStMcWu4hVJJOa'
    . '0wlruIVXEk8TmsWjZ4d3LJxFkZouai9dF4T8xY7A/wCBrR2jhn9K5zT8Az2xtDaH+BQEI4/DZ+uaPyvUI56I4G5NeOWezJeOKqwgrArBYLBYLBYLBYLBYFbJ'
    . 'WyVslbJWyVslbJWyVslbJWyVslYFYLArArArZK2StkrZK2StkrZK2StgrYK2CtgrZK2StkrZK2StkrYK2Cth3RbDui2HdF4bui2HdFsO6LYd0Ww7oth3ReG7'
    . 'oth3RbDui2D0WyVslbJWyVeKc1dru/RVOYNCsjfdnsHdqlOYd2arV+B36K6/ktkrZK2StkrZK2StkrZK2Sthy2HLYd0Ww7ovDd0Xhu6Lw39F4b+i8J/ReE/o'
    . 'vCf0XhP6Lw39F4bui2HLZK2StgrYd0Xhu6Lw3dF4Tui8J/ReE/ovCf0XhP6Lwn9F4T+i8J/ReE/ovDf0Xhv6Lw39F4b+i8J/ReE/ovCf0XhP6Lwn9F4L+i8F'
    . '/ReDJ0XgydF4L+i8J/ReE/ovCf0XhP6Lwn9F4T+i8J/ReE/ovDd0Xhu6LYd0WwVWVwaFYhFlm88c75fQIgYNu0aqh9UWuz3LaK2isSsSsSsSsSsSsSsStora'
    . 'K2itorbPVbZW27qts9Vtu6raPVbRW0VtFYlYlYlYlbRW0VtFbRW0VtFbbltu6rbd1W27qtt3Vbbltnqts9VtHqto9VtHqto9VtHqts9Vtnqtt3Vbbuq8R3Ve'
    . 'I7qvEd1XiO6rxHdV4juq8R3VeI7qvEd1XiO6rbd1W2eq2ytsraKvJ0LbsVdsjPQ7Driu1j2hj56FxK2itoraK2itsrbK2ytty23Lbd1W25bbltu6rxHdV4j+'
    . 'q8V/VeK/qvFf1Xiv6rxX9V4r+q8R3VeI7qtsrbK2ytt3Vbbuq8R3VeI7qvEd1Xiv6rxX9V4z+q8Z/VeM/qvFf1Xiv6rxHdV4juq8R3VeI7qvEd1XiO6rxXdV'
    . '4r+q8V/VeK/qvFf1XjP6rxn9V4r+q8Z/VeM/qvGf1XjP6rxX9V4z+q8Z/VeK/qvFf1Xiv6rxXdV4jltu6q/OGsVBjg1V0qjDeFd14K8Xcf8AA1AFakx4KxH6'
    . 'nREMx+UovyfH8Ko4UPn/AIG1RRv4iiSfXirRubuHcVYVSTVWrT+lbTltOWLli5YuWLli5bTltOW05YuWLli5YvW09bT1tPW09bT1tPW09bT1tPW09bT1tPW0'
    . '5bTltOW05bTltOW05YuW05bTltOWLli5YuW05bTltOW05bTltOW05YuWLli5YuW05bTltOWLli5YuWLli5YuWLli5YuWLli5YuWLlfUq6noqNubphr9di1rN'
    . 'eDsVdabyK2nrakW1ItqRbUi2pFtSLakW09bT1tSLakW1ItqRbci2pFtyLbkW3ItqRbUi25FtyLakW1ItqRbUi2pFtyLakW1ItqRbT1tPW3ItuRbUi25FtSLa'
    . 'kW1ItqRbUi2nraett62nrakW09bT1tPW09bT1tSLakW1ItqRbUi2pFtSLakW1ItqRbUi2pFtyLGRVcG/1lUi1z+itSH07zaK2itoraK2itoraK2ito9VtO6r'
    . 'aPVbRW0VtFbZ6rbd1W27qtt3Vbbuq23dVtu6rbd1W2eq2z1W2VtuW25bZW0VtFbRW0VtFbRW0VtFbRW0VtFbRW0VtFbRW0VtFbRW0VtFbRW0VtFbRW0VtFbR'
    . 'W0VtFbRW0VtFbRW0VtFbRW0VtFbRWPd3OK8R3VeI7qvEd1XiO6rxHdV4juq8R3VeI7qvEd1XiO6rxHdV4juq8R3VeI7qvEd1XiO6rxHdV4juq8R3VeI7qvEd'
    . '1XiO6rxHdV4juq8R3VeI7qvEd1XiO6rxHdV4juq8R3VeI7qvEd1XiO6rxHdV4juq8R3Vbbuq8R3VeI7qvEd1XiO6rxHdV4juq8R3VeI7qvEd1XiO6rxHdV4j'
    . 'uq23dVtu6rbd1XiO6rbd1W27qtt3Vbbuq23dVtu6rbd1W27qvEd1W27qvEd1XiO6rbd1V5//AEI3LXFkcV8atRVLVeKf4lYJKazbQomCR1hhN7uCZ2M4lrjd'
    . 'hmvFE7/h3TtDcAaUViybQ3ZqNFSmMykSNbXWoL09t9x+IUKvFE4hpNnHyWThwMbDDaNjeU8RyWLLLVJbjXgsika2kj7Vo8VZeCDwKf2ba2G2neQQFDUqy9pa'
    . 'eBUUzqWJdlBxBocCjYaXU4DNbMD7Oad3ZSueKWS0XedVJMW+1EtK+Sa57HBrsCRjoRzZUHzPkFoAbPVOGTxF2+g3IskaWuGIOdwaWNLbzbdZTo30tN4GqJoa'
    . 'BdpYdY40uT3wttBvmrMrS13ApsbNpxoE+KS5zTQ5pWZTHUdkXUcqyPnEgBLrLagcMwjhYXv4BGHLYf7NzrLszXuaQx2B455HDEBNDHOcTjVUdIA7grMpIHkq'
    . '1rR1AT/hMF7bQ4L7q3qvuzeq+7NX3Zq+7NX3Zq+7NX3ZvVfdm9V93C+7hGkAB0BU0Ccw5VRlNV9neosndlgtQ/GW4jgoY/tgZ2QpWzionnK2gRAClnaop/8A'
    . 'imjt3WtjZReKPhEd5p5LsjltbTw8OjGFOKfloywHE2A1aox3JhdSAuycCoGy5ZPJJlrWSBtbThe7zU0kd7XHqhN9r7JxaBYcFP2eVds6RliyAoHuysQuYwNL'
    . 'XBOc0dpCWEEkeWKyZkmUiF8NReMU58ZtCgFrioRCwhjom3j4lkj8o1H/AGcCtNk33rIu2yi002qzUTskOWAittriNlZPk0M3bWCXWt16DBL2UvaVN22OCkji'
    . '/wCZRqsSPmmlwkktXD0Uk82VMl7TVs2MEzs8vEcEezHEFJ+bKbdjyWUvE4mZaaWClLCyqQ1JjaKAc1lX2mjI7vaUwKlP2loL2CM0b+qfA/Le1ikwFNnzUsH2'
    . '655rUBHspHSigq928oD7Lkxp+VGSy1tTWy3BOnGWhhffZcMFNAcrqZRtWbgspjZlPbGUDVorLco9gIaOiph5qKNuWkhr7Vwx5qFkc3bubWr/APJWpcr7CUO4'
    . 'LtvtnZuAo6rcab01/wBuayjQ2llMFusbYOxMlMVM9uWiUOYW9mBioIpNkm9ZWyYHJ3yXCy3ZVcpym2OwNlzv2Uv2lzYbUmpK4LJslhnE7mOLrQ3Z5vRNqqgY'
    . '70wbwL1/XoeAOq8AL7uF4AXgBeAF4AX3cL7uF93C+7tX3cIlrbI4f4Va9m028JvaEauF2f7OwNa3eQLzmkiB1H0qu0jDS6lLwnzODJHv/GKoySmrszZGbTTU'
    . 'Jz3YuNTm+zMstbvIF5TJGbTbxVOc7FxqUI45NUYVFaIzupJIbjbFVblNT+2YF9LhS4LsobLfzUvQeDrA1qu0ynJ5O239m64pxiZYZubWuZr6A2TWhQa+yGD4'
    . 'WigVuEi+413oMfZDBfZaKdzYkII+VdiBHGzfYbSugXREAkWTUblI+rLUlK6vBPkk2nGpzB7DRwvBV4itfis3rtpPaOrXW3pvaUDW4NbgmmSmqLIoKZ5GE0tC'
    . '5Yt6qnaDqqlzeqsVBdard/8AtZf/xAAsEAEAAgECBAYCAwEBAQEAAAABABEhMUEQUWFxIIGRofDxMLFAwdHhUGBw/9oACAEBAAE/IfxCi/xUIv5Fr/64hID+'
    . 'RZ+JURbc/k0/juBug2zvwTP3h19iv/MN9t7A51/8mJhzwx/JC2oKV+FUi25/Jp/GXQdAtYl8udw7/wCIIOCqGXd341M5JRF7vr0/zy8SNFWrx+B+I55wF3V5'
    . 't/j2mWoteGUckvQyX/5JzQg/hAfhoOr+FUt8orbfyr/GP/Q1I8u3iornqtj+/FTx7IH4PnOc+J3/ACmUDfSDWFzf8SXtv1f+ORX8Na1Y30x+Gxzp+FAzrtFV'
    . 'b+Vf4hNBK8iHFhDr/wAlQ7eTNT98bvSe0XEJso2aLJRPAsYByERHBXqFPg+N54aHbjVnZ1hiY5A3cbvVlmFlFs5EVdEW11WvKfIdJ8Pv48DLLNcoQQsDXyak'
    . 'P+mry4IBK2BiSKobsRVbAW306TGIjQEi50YPJce0K8RltX0ITIaZOh0Y4aSnwE+b1SrrLCxgahoyVfCzZBoawRWJaXdahLORAQzG065Mu3HqGLgVBdaxxYLR'
    . 'htv5y7itXcxdf1/JOaBX8T/q/EGYG34Fv1iq2/lX+Lcyqg2GLEBHqQApXlRqktOSP9idTBJ609WYD0InJ9VsKD+eOAG7ae/OHSNQFEZWB77hHHt4PjueGnlx'
    . 'GjJIm8j+4fWqCqdIvKtbziuBcepOnB958PvGZUfe3EBAEZYryYalkBzZfby5wQLdHqiAya2iFWbV13lOxMARO7LllImdJQDU3eoDPJiFZhu3G9k/cwTT+46c'
    . 'vsjbPLWK8i9FumzAQp4TouVCC5E3WXBFABCpxzuWTss+82Qo0UYlVeuGiK4UqvJAQg4BTKS5GVTMmrbVUesP+BlMdN26O81dgQQkoPrI4IDpYpyOkSAFqbpt'
    . '/UxN2fvb/HOeBX8RTV6RXV+M0dfwVef6Rbc/lX+NVDc4byEcQHa2Y1VepUPmynrBVF/edDiGAbVd2OoQ2Xe0Q87p/ct2ZGCxNsjQ9HrENOq1PPwfOc85duDt'
    . 'BUVV0+UZoymCinoB+4FjgCdCZdlLRrAetEWMwhM2uL1IXkV0dsqmm0TW0M0RZpTMjeq2iar6OU9kgfVveWSlrlZmD8GAPaDvqJNlizR5MsL2LdPTWCKAUaS+'
    . 'ZLTw+xa49Jjz2Bp57zBKreQc4vwhx6FcP8CYEvpP7V5iStqU3a4yV6rUiFkDsmMFE87lc+uxxQnVYuQrlPMn1GOxrVlu8RtHnVg4o72WDVRonMj4A5w7EFO2'
    . 'LyAen8ZCvBUP4D+SO/4Ntr+vzL/IM9a72ci5g4oBQRIZoObGgXjYfpMM/BLYvffZg1yJh3mAdBqP8lQC6j3mUJUBXk8nwfOc82ODMkE1qjSuso8PpTSPDoaE'
    . 'BKW/xuZ5+C4u90c28Vh38MUJY2HKaq66l5wpDwuyafHSVGm3UUUZoStfs6cpVTBA0mSVm1t0PPszWShcn0nZ0D3GB7sgvLdLj3QGshcJnuj/AKx8qoGe50iU'
    . 'S1yvBm9SXqmpMO5kGk5jMH06L2jB+1gEWpcgdNvaoWm8lM+f9JgDalf6VDVY2z5M6zwT0VDVCkUO8tiCdkxIGO3V0Jc9hGz/ABxMAeIPzrUU/kC38G3q5/mW'
    . 'v5JS3Lsh/kDskjsEsO+gwnn/AIl8DVZRY0505qD13lpK3+q0D6kO9cJbub9EE4EBojAy6Btw5/cTKkXTQdePw3PNjt4D41oZTqB9j4jTC10+zt5TSfCtLhOi'
    . 'J/e6+8yjxWbJTcfq9IQSO+lDYjw0ggLTO9ADftUw3wC7xIRU2rvH5tXRZpUpDpQfu5kIii18+KQktFIw4eYz9eLfKjefqPgtYVF5y4HUtvK/QiKkaax3G8f7'
    . 'vTfo8yHTTQgLOVa8uh0lYMKzfIl8Qagp16IqtuV/jc3xhX56PzCjx34NPzOP5VCPIF/sAX9ABymxwuFULG+jB/fEZSSNyGGMj3T9H2nWBxEMfWhlPT24m53Y'
    . '/wDBuUtmC7xV/KLQK8Y/PyPzDx2dvzOPxv8AEaX6AOa7Et+SDe/HqjFmgHsm/hh2OP3Dgb7BPsERm+inVRE1K43FofZtiGS/JEGrz4TcTGBbKtfKFWFNxkxN'
    . 'yME2M9bbn1tfDRCdLVbw4dHWPyuDiN0sclzl8MVYwoEc6gamj+qWcWg0cRXqwVuuMQJZUbNmxwyzrp1U6r0n1fFVD/oIrTLr+c5/wD89n5g8SxfnP4nwGdNY'
    . 'tTGKdR8oopp3ZlUDnxNQMRWkdvHUH31SHrso1ay2r/yYVYPQv76y0XkjI8uFErzTpFRt7dXw/wClDwHBdRFkw1cvrE+scKaz6CL6+hi2rFFVvAo4GIRidYaw'
    . 'k0mno9m0YyDhU1vPn7ROksb+0q3tI8qolrUGCLcFRqc82bnKGJVE0gZx5w7XUddmmF9C5z9UulduXrMzM6RdYz5e8FNvmJFrpp3ly8EReulueuP1M79Br2Xf'
    . 'tKgDUdIyDAFM5EPNGDdPJ+M2wfEezMA72sB0vm0AIbRDemIdiQ4F7PM4bZCslzlyB3hr704H/mgXHI1a1TSlflBgV+AL/M41ln5g8S0Zjn87+YLKq6H+46Nf'
    . '4TTziCzXNL1/ogDNdyGfK6Ro+k0QA55MfHSXzQGi2eRMy1uX/eN+4h/UAbvapfqa+ctLedR/kXIBs6+B0XN5onbb2mpNAbL9OKlQtOYdS4dx28AebLsKzTVn'
    . 'WHUW5+uc1rGfV83iQ03Tl+cSuGjlH85rQ8AMAdli86m6/nnGtLtO74lNJbpRl1FpO7xLONuD56zHufUJ34EZIirfpPMf4dP4G/WBrL5mdhAbXyYgGh5Sat3a'
    . 'bg9AqNVP6MFH2J7fR/zgcMU/28RDH5VWv5wHiVRb/O/ieGHzS0MxlfofuXKG5qmnT/UaodX7kx0/2e8rCldhnm3nDVoxHAjSs6XBxTpmE4PQltaAGgXzJ2En'
    . 'SPn+2JR1OfhBkVbqSgegNyqeb2V/7OR9JjyObDovEH0kSBOq/wBQjXsJUBZafKA6zyEpKvmkvqrzlTm66yo7kQcJf7mcV0Iia8RX5VDWWP4i1Mrzn1U+kn0M'
    . '+pn1E+hn0XA30PEQvo59FPoZ9LPrZ9bPrZ9DPoZ9Dx0r6WfWzJi0YsvQmjR+TyitoubSbwVebW4ACjOmd45YNem91jHmhh5CYWFa1mEpZ57owQ80MRdSHvPr'
    . 'NU65v6mirhmz7ED/ALxDzQApbw1Vr/ksDjYNIlo8fSz6WfSz6WfQz6WfQz6WfSz6WfST6WfST6GfWz6WfSz6GfQz6GfSRHVHc/Hqy7HgI432SfZOBPs0+zcC'
    . 'fcJ98n3ifdOPGfaJ9o8CMc++eBCEB1OCdBLD/wAgaertzjuVMEETY2mXQVKk9MYPcm+nINQPyC680yAdA/6M0ztEE/1H/JzI6Rosr3gVUu0bu88t5RVnUjRW'
    . 'taPKdEkVNSk7pb/vQWb7JPuk+6fh57nNe9ZjHs+on3ifdOBPsnAn3TgZIzAo1K/GKQnKEEAC0rXLL4kZmb5ThRK60uvDqw+cnznDjm8KmV1eN1fOQGSkhRYs'
    . 'aaYopq6f7MgY1puo/G5ygW6jrcLmuecHrziPkDeI0LRvEytR1o82YQj7f9QegJqKA7UuXp5oYpk5qxmlekeapY7kztMYIvWHg+RtKAhZ6Z6ko6a6tnWEG+k8'
    . 'Td8ZPnPB3d85PhJ8B4IgPlOOYceonZJGEoENbDnAfnp40r8//UwVru49JigfB6+9SPVj1vAwanOj1o9SPU4pn1uHfUj1uIP9afVmWNCgIpHeQTqzcdzWL/Wa'
    . 'MB2yx5LV1ZRp5mGOmS5t4bC3afPntBdX25YUE1jPRcoWAucW+UPd3jdqj3gjRjhkg8GOZBboF6lunSED7LNcvKa5IvE9WXXn159Xw5mZ9ePXj1Y9afWn159a'
    . 'fV8Sv79mufPFOnojTLs9hLHzihJfgI+Y8pX77uogi6SX/IF3YzaC8hMh9nQJYbOlUYQgHOpvmJ3Z3RUawXOVY5cKGCgd4+fsIt9cri7JlLhF3BqVBvSG0aCo'
    . 'asbU7ky5/i34LpDrQc+zCsVGxt4cU5GJQ+kKnPrt/IWLdsD+kOr7S1YO91C8eQGUOe8ascX3I339eFdDBeWLgX5R184IIwLsgOvntBH+0sZ5ISReJUsBmOfn'
    . 'Lh3dIc9y/wCNbBS+CxPlLY2ynqHG+K2oi7YQa6Oxy8ATU+ucTMp9YY/pJrr+YzAXaL4g1FCZU4w0PnzmiB0xuggfeLGSLdirRyhTmvSYGad4UycPRL9GNrVi'
    . 'bvdcNppyzyjyRWogwYoG9vJyaX3jRv8AjAppM22dOpNHbhxYK457IAVAqmznFbbr/HWgK8iNHc7ZTBGro2vlCL24BMrLouLVPoTfEc3kmpQ508plznfL8jMe'
    . 'kOqFER9pt1eqoBfkbYJu9Is3iJrB4G0yzYuCDrQHm4mIOSoNE3/NWir0lakZw7vSORw0WPVLAuQ+DRY9QgXPkv6mIfArYYNDLNhTlPAusMKuaAUUYPAglJZB'
    . 'DiYCqSvyYSCBrW/9EtMloLF5XvGpz1s82Ol+Q85d9lce0Oh+osZHZWytVw6doJICTce8VDXWFp5k0g0dIpdh7z6x7mJjGrVPOK7N95cSkRYil6MyE1AuYFLu'
    . 'qUVdKFVdCCtjtMtP4r60GC2asZg8Bt1b16E5LXR2/js1HCWDat6wLaNCy9jYmsxa3L6Eu6E2v0TnS9ZZGsLw9UGi3FbErde7nNmR3TMswLnM01HohRds8tPW'
    . 'VFo/cK9Yi6MTEogxZe0q7L+oBaBtebnF619auAaNDnGxpPyX7Q1mj17lq+HyozUidM+n+/Aqhp/2nbC+fFbenDNyaj9G1xC2oQj/AEcKw4ceD9cCYsdesSvx'
    . '+bAFu8NtQrSXvygP+W0OgbsoudXl5e8ANFclcs7W4ib0whyYN4kXANzmQUfILkl2bPWF8/SO5Krh3lCHtUQV3g0W4F4l+C0cRqw4G0HI1xFkCnm1DDf9fvCF'
    . 'qe5/iaEeyN2O/wDF6yDFUGsS7FB7/cf47NoyFbaETEbdRv0I7mAQsG8tBKtBFoHlCjuqWxmq73KmBOc25aXjujt0mwA5XDaW+U9Etsecw1lHIlJT5wxheoYp'
    . 'ukKOsOgZqdIlM3QrnKJILbroPaKUF5psse8Vp5H8ZPRkU0qAA8ZZBUjEpM5HxbunqmLtPD+r4IHqjwMp6AS4tSrftHQKMf1ZcsrbO70I05aEftrOccCd5j8Q'
    . 'o3ijrKAm9QOhRvArSutystjRmr1mHpeiJQxAlmrTPthNXvNI5Nk2jdcPemAag9WbDB6TmQttidgJnLHNmOccjTwEcdYY1ioVvBfSYtX1/wBlnRNyvTWsSm9s'
    . 'JzQUp/E99PfzVPgen8eq88wu/wB12Qhtu+cpJc1XTrEumGvNc2ZWizCGXClamjrKO9HTozLbmkqatdneJXqM2Ax1w85XVZzJWcJSzceinI4jLsdSa0MS+JbK'
    . 'TzpLjuedxDnHRA2TbU2YKpNH8NS0vFGnyQEE/UTt2jpNUTlH9SOGnivvHw/q+COrFw9o4HpOUhPqMIkCkd4rhizWz43hGzUBLp28HqpdYW2wcjh1Yvw01t9i'
    . 'CO9UDB1P9mbrXPjuSw52IvajlBO1sHZlCuRQ/czUKi4d2pEmqoc0TzneaC2dBfpHKQ82LX+IF5qjmz/Y41xOB14EaYxFa35RcwehDVAwfL+J7ye/mqfP9P4z'
    . 'DsE0rx/wS7xsZR7dIyBpq39kNmrY37y1t51ResDv/iLtvUl23WGcrEG94MNLPtc0MzmE3HmEEKAmeXUF/ZKlcSYZ43OsOoHi2EOouuzznmUPw35pk+JIWiCY'
    . 'rark6EQoAZWCHZzfwUvpkcb9/wCF+jxggp9OPsl0nJjoFoPPgXIFRZiWhsORxPox18YWgbzMH/IU2hGFvMI9zbjtJWS2toRvrB1gXR8zCtqQP9hFbxYB0TGz'
    . 'FyrHSC/ZY9B2lBka76Jkh7OC3tiF1jaWlWXMfG6zHaTuPAQ5ypgxdk0mHmf5Fc3mhlNmKV0LH+J7ie/mqfM9P41KgFrpCzsKXn6+RLaClUEdN3eMRe8TbqFv'
    . 'VXftUtKskL9FR2T2ihsqaZw6QdkG49oAK7rWW19SkwWGvkS4WHIIsxIFc/Qm5m5TSGG8U24LjpwJTebCseczezWMAOvOA2qMeW34bE5Pi8FQHHnv5do1YYvB'
    . 'VATGvUOXQihAHOIcJ3+dOOY5njXv/C/R45vFbOXGgarP6CC0FQEsut4yvIpGOxV/PlxVQfGgNRometffgIK/cCH6RzasRthoDdlNtaeiDA3TEWqw6bS+/Atz'
    . '4kJjC+sBqehBo/8Aj/soKCdCc6ArSWOI0FQB7xhQ9jF8XnREdOCCW+ukC1Mk1Wp+pm3CZtOjrOrmjLA/h+6nv5qnx3T+N0ubjrnBMpwxvoJpApFUTZBpo6kW'
    . 'X1BrHOGICtDppOYI9Us3uY7wLapTAp7zAt24m/Qb/wB/5CAVx0kvtCqINzEpNNNxLiCYjLgMqvrLNuo27zWZVd5aOg3hsPwYHmHAK24FuQ+mQJK04fJmGDGe'
    . 'ToRgqgiHCXX508ApDZ4x73wvfk984218q+HqGQTkQehKAlm7WD1UyyNpsOjlLlzT2i0gKRlAKdN3Rwp5vL+Cx8p2Vb3gxinTWUmwh/SOCWuDlygBbGxZ1CEw'
    . '9EmeZANxHoSojkSC0v2IQzDgTVek2Cp0JyUZ2vtF3gmxO2JLjBbGa4Mm8cPWUaLIGjJtzI5+oYZhWxr2mywP3BpsdP4Y9We9mqfNdP41S4kahtcZpKNa1YbC'
    . 'N9X9wkNKezeaVcqnPKO9RDCndfKI8qRLiuE6yUx8M8BZitXd4BTaMuk50KcHVCLq3xwCDTDrGn6jByiwi6urU7wo/eZ36V+Dknkl3SacM3dUfsQuArEgogBG'
    . 'ZqGr86eBQ7TlPxF954Xvie5ca/cwx0I2MakiwbS4CmqJu5LQ2HI4fufjpM874vs/5H06xYLJQax1dNDt+DSUtS8T+paJo47m0tDRkQHaDRl47m8o6XLLpKss'
    . '2ThYotdiXhGWwXHiHN1+8GX9fWKXtTdqidFuc3C7E2KYSpU0TIZfylNqrlqaIQal8QocnEzU3/qZ9LH55fw/dz37NU+e6fxQa7dG7dZVEBm6+5iLzVy6f9ll'
    . 'SbIJXqLq7PKLIdeczWa7kuAspznRKUV7SstA6sIdrpiWtQ+L/wAmwQBzS7SA1plTlKlTCDKwHzS0RwFmZhlxMXEodn1lE+MzUO/7/CJNteXHPhNeTtNb9zn4'
    . 'Vi22dDwL7zwvbJ7n4MVMbPKGTHCvA0FukJ29/P8AAzuiwrrXZrV6SpoxA5XltLBg3nBLShqoYzT1jjRhf+xKvkk8mC7Sx59lO6TpMAAm5j3lUz0Alc+ZCaoT'
    . 'XfVA6BHlSvKI5SpknS4LrwroVpTK1JV5hiXNjEgeTEHKIvzm/G+XzRAsto/j9zPfs1T4/p/E3jNBoAauURGFDpFdVzVY5FXQwE1A7zGl5zYJA231lWsuKqVf'
    . 'KAJ2g0iaUueEqsfIQ4rvm1YnRV0ILknUJ0CdseASHhFkNRU6EQMzSXAtelTkS+w5RWuRj8Ovke8sbnzDx33z5jGTy+3gz3/he+J7t4rXQO+TDjupyExzs/hy'
    . 'XeooVe/iFZpSd9IRkq9CZjWcXOvOpU6kFTdLsXul1FekZwg7CxrwHeUKvSaeecAaREGJXgKQQwQS4l9DplZRyLlUMzWb8NYGHnMhHRiVjxVQ1YB2dVzZgjjJ'
    . '3/H72e/ZqJ8n0/iq1sN+0xCJmukcOXpG0AqPUtyVaqbcpAWDqNZcZKiVn7xRPIMSikOgmkFebA1giYlSpUfCtpgxc88YKXaDLowyR0JFPQgbRxQB+MukIKD0'
    . 'WkpQDucUgHq1A0evtFqU8Oe/fD7onvXiSaT+3EOen9yIt/iFkSt1UrHUjDgTW0wesqa8iBWMucR3lpSeSeawzPKG97naBNd2295rPNWQHOl/RLGGNztRcGMh'
    . 'q/J/2OHYq7kqVCLQktzUPhF5Ji3K7JsU9SU5h5yvMgqaR2yMFLkpphmE4RXU0nlK8ax5/vCArxn3fj97Pes1T5Pp/EqUQLpiUgrrt1S5l0dZdajpmHNl4i7g'
    . 'rXMV2A7RBeseyMhUfWqwhfpFQjFd7ogkz9hAMWi8tfeOQ5dZVFq7t5XAlTeHQ5aC5cKBtufKbYu+J/aNI4t+Qh80etrmtGPLOabsSnpLr5ILDeEG6fy+zg1B'
    . 'sRKpmx6o3409++EZ+ie7fxdJ8ZekzJ5ZZnHVg5cG0Ncz9w6rDAP6yGqBgHdyOsYJSrl68CU7+UV1lhgzSFrrlVTLyEZ5AZl8Ascn7icIzOWx5uYeF2BENomr'
    . 'TWmdI6wvRYEAQaFooO818GYmFsG8NbeXBpiQ1nlNCtVNeuV21jvwquXESCsOQP7jIur+P3U9zNRPl+n8Iiq43u7Wz1twTCXHrRdaehm7uW9YtmiCNJr0EtH0'
    . 'mN/N6QNe2qOoC7SuSSxxHNy45E78FlDKAHztZijD69I71CDOvG77zLRpLVHlnkh5p7kTiEtGnUTziyGkubRmXKZWjwruaDJ0lV/GT3/gHDXu38OpUet1UGJo'
    . '2z2usu2YXL/sEfNglpcCAMxeYuIyL3Pl/ctgvKPoE9rAxZA/KXFWeZgMk7MLcHrDmw+mdYNVBalUqKXnFje52XcLeU5my9KW3SeU1ixoskP0RXJ3TVU+R384'
    . '1U71wZmhXOg1ms9Ys1HJHTqvNK8FwaMoiVAtYiegcjwCWJzqLXBsnj91PfzUT5/p/AC4FeHBeuDFZNDc75dS9ZdWAKZI3Gj/AEiUv885qMFsPKAHSaIBOtYf'
    . '1Y5gx1z8pLdjXViVEddYm3Aav0BmVwlzSy7TPIuF/wDXLJjZ3Yj0l5c6yMJUCxy58G8WvqDMMbekpA52MewAHB/Afyp798BD8bZnvH8GvBkDoH2RNgMLrjSK'
    . 'L0RaJfAgcNU0wAmfWcRgXeUMKCEjcSZhve5NSTll/wAjlX9D7j6W8xNKphGsAmiJG1Lq5oVHaMg9AnNezElCvKVY+L7mQPOGW1kN43Z5Wk6azeDWCMllUbx9'
    . '26pxrjo5eB5prObxRUFswAdT/cAAANCLqmVX08fu57yaifG9PzloFHivzZfYxcgjYI3p5QivXfvDrslxilGvOhO6EZFIt0vnlNNy3bKg9WsPIfCLmXaMFZRg'
    . 'lSwN5Xqy6r/RMdzwoTWKiQ3R2fOX6Q+S0xTSfpyBBebNRIF2mB1mBaB/TwMT+Gvv3wEfztme9fxa/pSVF0o9I8dZ+jgjAObNO5/WYS1VwQtv4n3YkGzbEO+r'
    . 'M7kpmpzl2Qm4weUyrwOReicuBwBEpCTMh2lEvTVQ9eQ/uV6M7P8AsYIVz2eTLHPMsC3BMI7MW6C8UO3eqhhHnN2jMpKzN1yuAM8CcDxGoHWPAdcNoLq5vLtw'
    . 'NqI28Gg28fvp7qaifGdPzXP4DXWV5UahuPWJS+aU3mYhyvkuaJWpl1qhkfRmjmBv3ldEV243t8pgzHD0ggVBrqvEPVlo6Dea63kekFQ3isYq7mKzQyvKMqiv'
    . 'mcOeHALz5Qq3ahTo6bTkpS3jrGuyZGeR2jxDb1Mu4mS0WoUBmOw21l1OQ8LE/hP7t8BPYp7t+Y/AJPOpAPlEGk5Sy1OrQgk7Km2i1tujENq9RduUU2gFJu1h'
    . 'DibAKeQQsLEeRmNmy7uIc3Bqb9YcIuJQTPzR1pORhyN/+Q9YijqO80baHA7ssDiDWl1UoS51N+0GLorYr/sVyxJRJqIHujnO0ulpsr1nWRvwvEQLSpVs35kB'
    . '0c8hL2DdHP4PdM9xNRPjun5QtgUfhUyY46a32i9gDSBLow7imU7RZAlOURwmuqHnKMxrknJidDaML8Z0K3rEUcN0Yjvu3S3UGZhGhjLiesgMMSRYTVIVEL74'
    . 'aj1tysbRqQPqYiTyGGukpd+9TIciK0z9ksG45hy2f6IlW6+IX/CP3fhe8J71+Y/A1BjKLM3drgLWVm3v0IdOBYiTuSgJ1gf0M1heXOe2kXcg6g/RCBQdDF2t'
    . '5agUBQ0IcGhgswWDY48pj4ShAALzrozyOB1+okJHPGyso9/qoq/kEp5RY5VKF0OFzRauhGoWAz38bwbimsYLhcmEv8Xvme8monx3TgfjNH4ke0iT/soWtEe+'
    . '6G2UyDRhNngzMfrIr4C5tRGml5QFyDDGCVylUR8AZoE1KvvG46rXEYa5HCZKxzWAKCjhUZuPaVMX5xqmu0TmJ6j+A/wX934S9cnvX5T8I8d55B1mFFc5fXnF'
    . 'r0HQyh0DM6CMqDEGMwRzhILopMKPpFcg6U4IqhIpuvIVN6cRwhqAC1Wgg6ddi3l8nE/bFf6lKn5MH/qJZzekU1fImrFRNGZlGh6ZQ3KEFWgQShbxcvP8D+X3'
    . 'TPfTUQfO5fkNv4zR8x95iWHIlb5WeZaf5Gi6lP0sxjwLwIrEYzTMiVZKRLO2HJTkEYTg4wgmHIFKyqfFlrZm4Khf4XX+A3u/C/RnvX5D8VO6EvdlyFirpqQg'
    . 'fEp4ub94t76pmLzEu6F7TZI64jjg+8Tcp2xB5jvmBbPlUU3PW4Ny9JXe2AC4JDZ54ZXjCw0Q8z/JXKVZF3kro1MZW5ZET9o/pDcd3fGqXkV6QZQumu0Ayq6U'
    . 'jJXaZa/oSr9Rfar/AAv5fcM91NRHXz9PyDH4zhb6gKmkpPTq+UBD5hyzKE0J6pvLjmV4FmpWIKhxFtT4K49WFzJD5ssgBXYOcNBatnOdAX6qP7mg/Cf4De78'
    . 'L9ee4fxFQToq5C4RhbBi+cOqBxRWTII/Zbbo9CUijGZ90T0sOmJXIRy1M5QQq5kaRDMFBwDV1fOpYJsJNg4fSOKpSsN5B0SBipdvT7f8lCLk3cxKhxXgbjSV'
    . 'sgu05Z5xK+1qegBWP3KAu+xhIHAJ9o7UdB9swV6drymCS6h+Bj+T3LNfvNU+Y6fkNPx2Mz9kqU85a2aZhRydzuP/AGNrZv8ASphBxeCViag5lDVC1StUYKlj'
    . 'wDFBc/SQD/pLatq7S9eqvSdBs7GX+vxbR/O3v/C/Xnv35DjZEae6zFqr80fvKrtJXAHPWE5UNuk6UnSizq98zDnUOVKpsqazQrELaSja5jQJcumZYdIb7zA1'
    . 'KJ1JdWXjWd4eUqGW3kb+03iKaq+kRuXCl9pzhFlMF3eY4sOCaaEvPSJizppNiOJnLjnXM9y6IJVHkA+8ul1qp6xPZfk9YjjeXuJiakHqnpPdoUcNOHi/k/dm'
    . 'vNU+Y6fj0vyWc4+ZawWXnKMqw6TmXgIwOLW00EQHGHgaCusyxp95f3sbjp0lkS/jkC2YjCbCBZNocVjhtjol1gc9WCBrXmYW5qKd2Avax+3+eX49f5w934X6'
    . 'c9+/EtSvIXKOgtivvAr7/IPUvL+1n65j6EEY/kf23FSl0Lj3rnpCzeAwCcgjFIg1VqaXNUuRoTazNJmFIkrU07VcvyQWvB6QVtpMzbMXuR7LKlItrPOAesIt'
    . 'fjaDTj4vVKqnAz9RedonQ/tiMjSjgC2JtIR1qHBevBeIsrEUco9ZTAclr0lML6p9Spdh/ApuJtw6Bj1V+01D3RChMjdwHtHab7H4v2JqTVPmOn49D8jGe0R1'
    . 'f+YlcE7kyXogghwqGOCzAvZAc+gZerXK1DXWJnRyCE9A4sYypURFoPlnHtMSzEHKOfzTdVVc2/yhe78L9ee/fgWtug1JrXI6yuI5v7TE6KQP0jbLl2neecDs'
    . 'QG1R5GX2C4G9GK0ZrUJg0l1EVaA6xV9ZhGTJCD3LC3Sx5yrtKYlZrnWUTJrNW3KJ9Fk4JKjoZDymChMxg5Rl4l6za5ZuyyO6MGFay5wmGlodb3xrDNge/ABy'
    . 'Fl0YV9FzWcLjOtFxNCLmMXHXfgG+IgcL4GXBi3Ljpzm4VzVQt+m4T+0ohud/UUbEZWTPJde6LNao1Hx/tTVNRPkOn49D8rte/G5Bkvt9GBktEso3qe81whwo'
    . 'haXGNdmKTEu6eUt8GvBjKtlF6vXeVehDqUSu0ts0XJP9/Jo/Onu/C/Vnu34AGpeacsw7TBqthNbvSBeAbUN92YCO1g/sP+om0hq4zRK6S3BpL1MUlROwdIWj'
    . 'JecubPTsFG5Yw4bZyrQPeVWkCBiJLly01g3iXLuJuJ0SpVOZcYp3dPujUhCoX3NodouvFsAd49r1CvcrEzx+SMb/AAkcZlpgK6TFpEWSW4azdSgqlVduegbr'
    . '0mPHaXnea7C5htFDSelvOoRCy133gNlhJuDpf74XLMy4tQIQzZFditcwMGNQpOBnWWIbfuaXb0Dx/tTVNRPgOn48R+a1wda0fKaVXJnAZbsreoP+wcCOohi3'
    . 'lghLHeaTnSO6sw3qIfeTkHByhd0YxkyRcRZqnP77tmbfWco1d1aHZ2/Lp/Onu/C/Vnu34Lbui8wiTMEotq8g95mPXsi8Hd5CRR7gFHrNjbkFs8pkrMIXGaGG'
    . 's1G2Y5xYxWJedoOIuYwvBhHboWvAJeukAoZo7sYmINEBs5O2o3L1KhvkzJF5widx6L/SYEuk8prQiUj7SvdANuprE9OcQQ/t/Uu2hmCuv9yqxAwiuhcU45U/'
    . 'PlNGIS8cLj9Upwwo7UUjKDOlkrlZXRa7yyGZYHQDdau/KBab9WvLdDPsg9YiyAoF5ar7Q12sBK9HWDjlihsazSp6+9pQc7qwKzWuprEQu9s1TT3mZMF3zXWN'
    . 'Ye3FdlbFD5PWXME8pe0v1sB978f7E1TQnwHT8g4Py7QWGuLuIZgOpWvs+01OBMiIty2E07/gDGc/i7QVkd6/yI4F2I/H/wBQ/wDs/wAhaZIXO5aZbpHKBMhw'
    . 'MypLT36q1/qHVRdZ/Nofzl7vwv0579+CwHKUdEH/AGJ9yFJbKJh+vC4SbXbMqQ0bVRF0IsXsQFMGp1cpkvBc40m02i1DgoLQNM4hYaUo3nV6WR1zK27SsbN4'
    . 'wqCYLtOsCBEGjApvGvnK15zStStflTPwUEtjddhfnNFwp1Y5Z2lBiCs3WXfJYf7m6LqAYcYcMbMwcVRwVtM4pscHTM3kPcv9TPNi0wHtRJ0bU6azpKez+0o3'
    . 'Ku1winOXFuN9UCkRG0C75l2Smph6RSsal9QdUFEeS3nDO7ALLxgl3klGMUf9jAaowmy9mLRJwdkLU5p0H/lczlf7Tx6HnNU0J8b0/IsfmvCdt282H2jGktFi'
    . 'b8bhLlXWCf7T/rpWsMXRM2VwwVwXUWOvALpqLkJd/wA0T3fhfrz378A2tB9ij/UKyiFgOWbocRVGtJkBd3VxdTGoTG92dpzeVMWxWm/AtUMMvBgEFqsyXLur'
    . 'YF32i6Mk6cNB5y0BBQMRfRSucwPyDIpcvfU60RZbagLsHtnpMnnWs5sDzvWMhsWsyzBs15xdn/svWuUJa5QzXcxkjxWs+N5H/OCcRXYmzKeY+BcpS7Mb7FzP'
    . 'UApzJpdmCxZnX1mw7LrW70mV9Ytc4P1GjMcMQBznaorN8SpmKy3Nl4C8a8GFmnfyiMvQPltfnDMvXdf7dpvPsg0rpiGIVNjzgVe9fg/YjqzWT43p+RfkXLlT'
    . 'DOJcQ9cp6Onp+uIwl8CS3xCjjhqJcUeAZVBInOG+w8oocgdpY3en82T3fhfqz3b8F96e13FYOzM5VK/g4b3T0neSsohLazBAzd+PWEOyOwg1NXVTIeUbpxTw'
    . 'WoDuG6bIRQpTGSzOyRLMoHIw564gQw28xEo6TRwYwJTNGNpYao0NWVaGwlyma4noBRM7zWc9Knl/1BkmKxwbWLKbumoVLE5KxBipdVLTM0ZgsYrjs4XGCMcA'
    . 'rb8BMybR4KtGOn5POOH8ymtWjHwy59n+yoPU/Otv0vwfsR1monxvT8hMif0OLxBAFMAFrHU8kO/QjT0ACW8PATQ9av8AcQwvKO3UWwvlFsQJ9mUm78XWDfAl'
    . 'cFNy5uvSn/GTFVVKuBRjRlUGqA2xoQpm7WVnVzqYBPNp8oLdPKDaHkz9mcxqtA6a+n4oCkdfTuwYh3Yqz8je78L9We7fgLSwvXH9yrzlMyratoHNkD35QloG'
    . 'rGsRpHOvMoIBzgx2SaRVmB6Y/UvGYbLk3L0N46xd4vC50n6l8B4TG7JbWka/ymzoHnMAog1vdN+0OZkGlNKvAxdxDWZDdtrkh3NaaMuMrAbZ3hsW6ztUPLh8'
    . '7TbBTZFcS3ouLVU7rvRG8u/KqNvPz6R574NNqXvGYUWVpui4V4KWtGmopzRCE9s2CA6JAS7jbrLRrjeLzeFw41EU1ca4EVHdl2BX7fwfsR1mhPien4iQFsVf'
    . 'rAqpPfhXiB95Eca+C/jqEbC0d96ckV5LXrO4Zas7xxjLwcpasO1Lm/4lwATJFBl8A+cstK5ZrFekYJllqbm7/MwHGH6QQ0nWTTXhcuDTFh2mgLEAUeXznxuN'
    . '9lnoTC6FE1WZXofkb3fhe5J7t+B9MA+WZaGapdec5zP/AKjsbuwjFBzX4uHqxwFr5Sok3hyGXXZ17F/3K1IdPOGMpdxycFrisE7cBMqdULiWq9YsOs0TSFql'
    . 'xhRmJ5syzNfcJZTAK7uBjMEjtWHGK0mASclulweFwHqZYdimrK7W0hpaxa9ZTSrhyfadYEChbLC6v9QnX8NStr3vdj+xCt3tG2JgAzC4eb+oNijC10vPWOIG'
    . 'tQxWqbtk7GGbxp0lnS49ZUtBjgLLg58GP2Er/n4P2o6s0p8L0/FWwCzaNGR8qOSwkhrM6/3JVzkPAXOl/V9f6gXE5DiF24zZaNZ6JhmKWB1O4wA1NBsBFlad'
    . 'dmOTLd/mWTuG8MKiTeVQF84AVCmXg1Qc8pyaMAQTQuELnC+i5t8pSuKp6ZYs4lamIWnB6t/Fqytmf+iae569Jq6GnL8me/8AC9yT3b8Nx2jqDDKJRVwGCwpO'
    . 'kFFELdXoMqtKSy/hhji2jO8vrYaMIXrUOr69JqlVekrceG3gtUWkrnwuML0nRav0YjU/qFheI8wAoyzQ6hqBcZczU1n4nzsbvmkdRwO5HbRTNmnzzFipgI3O'
    . 'GCXGgMUag5JOUM0oroByhoQlXBoF6Fq1KCibjZKGG0a4mZ0DZOi9WPeqy3bncD0o3fSuZyohkmugdoIqW08p5qghf1vUTNGaCM0UtrW0cgN4RzDxXmiA3UFq'
    . 'wthKLCXyxvKeeKwxfePNUXgS4pWjcNdN9Kv6/B+xHWaifC9PxGHErBMaf6QSpqy5OUugK5I1dKuaThXFZyiH9cBaQhXiSXA+acNYIeH5wjrw5kWRqh4KGPU4'
    . 'Lmso0Y2Z1o/M5tiZ7Wm7KDrAj8y4XDhrW+UcQKAzAb46s1Zyx82FOF8XRBVyUQ9E1Tnj+rn4BOg/hz3/AIQ9JPevw86vXP8AqURy6y5oTFUPR/7KWoFsqFGi'
    . 'qKLBlttiGsf65RZpUZXB6ys4nOoRdgG7Nk/V9XaYMAa0i1ipZRgnVLAq6cSc6UynPnn28TSchFq9azi4Q6DoEVdN8QnMbBT1jc+hoHtF7Q57zT0OYu0ejY/q'
    . 'bbdeaXRIxDCRMkM6QVLg51kvMvPCpiYexXQ5dYSWqsqnStJd16RK2g3yg9xhGKKs1e03xyrlUOdcpYdxFV5+esaV3NVKbrymJtHfGF13dY+gAFcFHqveINEU'
    . 'Lc6y6IXb+ljVhPKg37dA4VdwK7GWMdbl3fwfvR1monw/T8dxzJydztN3lcKpATYdzjWstI0r+peZmUdaNH+poXDblKszMmHAwHQ+3Bm5KA42MQsk3rAdz0nT'
    . '9c+8lrkjWQcpsEyQ4W8y48RMEpVGsMdXV4rJF0Zfh1xtRdDvAXGcuT/YvClcRglbINWdEuBHgGQGz+BPf+Ebje7fhtHb+8/qLFGKl3gq26laezymYtow9Juw'
    . 'dmABlf1EPTxXUZdhNsytpuXLyLycDjgJvwePgBh2MtT/ACBCsG4qH6aRyucSFOVwAmnQaBFhZuwzwQzENYc2k2ojpzHBMF6YoBt7MR/YIhxFOk76bz29dpRq'
    . '4oILYwRHxrDisq9S6mR40B10C3i4KAqgIBaU6nWVyvTKjpDotZ5hzl7RljeW4KSkKZpLIhxb1RPY5125QjgwRwfrymthKziR1tC48xhVue0oGUqV13L4Cos1'
    . '+7Db8H7E1Q1J8P0/BsAVpS8kLlikev8AqXgLk+EccBvBrF6WPaXiDASvfqiaVwzk4LCIgFekOBxKqCFCyVnA9UR5J2RYUE4BCLEv5xEqBpgzCXAdMIY4XLmo'
    . '9IWC1wxnctBoy+DwRWkekyWrfBiOmCCgPY7JcsTTto9ZrE6AbH4E974BPguX4mzpgK5pT/s1rSwihGWobWW0kWLe+HI5dBHGq3zm7wXBOkupeN1v6mFXSKot'
    . 'tWaNbwODLXgZbcrM7rNCGYFRqiIswJaLxrNMumdXEoo2IbbmkeuGjTOznZlX6QFUcY56zNgGyl15afKC2uZMCZd6if1E2qnZJjp2pccsy/ZeoZUTa/UU3NeL'
    . '9VqOOusE9dWPRmtcq1es0/TaK6vU10IvF2qG4b63FQF2N3gkfFbMpUwXJvmFSppBY3wF/wAH4f2JqZqJ8vzI+MabMSgMfLOHp5jmllcv7JZMi9WVylPC9whb'
    . 'JgStOZLwRtuGOckYA59YPoplEGZvTzQ5SAA7EXEnEL0iLL3EphXiE2lBLrjemBrygqMXoSqxtwWXGBzNWkoNdbMyeo7iXHwalzRGOjXN80jg6Bo9ZhPKEnf8'
    . 'Ke58AnzHJ/EHI/L7P7mNxjbR81Ayx6Bx5xrEvU1XOK5BoXmHI9q+NYMndho9hmEqK4At3lKVpDinJDUqW7IaBdu83TniMqLR5S0O8vZuKfJoa2555PWDg1hA'
    . '0zbtFFScMhpXl0ixz+5GTMobChKq7xuPaWQoGlvLm85hu2Wpe+TblNOD/YHSLYjq5mGdk6TB8hN/hSNo/brzf041HCOHxOAI/olzsHxq+8sYzng+sR2OhGVy'
    . 'eBKN2r+wft+H3M95NZMfk5I/kVTTFJY6l0adWAd+plPWb0A9Oswc4Zogwzq1AR7PlA4zgnM5S9FrvtHYJpLjMeChbDLzDteJlSrgZS/TBz1iKgh5OWLFixZf'
    . 'KEBCkKI/0gnA1zk+F0KzDEfKNvT8iZ9x4CH5Wz+ILa/wWI8lTE/q7vWUBHW695uvIJqle3+0bszzUfWoUBhyqKyfQxJq7EpVVmIrwWY6zFN0LptpH5yvoRDX'
    . 'nhW59JrYI2y8mdynnA1XnWnIzZ3TRYLlVdtJqtE9LRx6Sp6xaObljKrMCKM6mWA6ssZuN3NLxbS3FjTe15ZiuF8AlQjE8LpleAZ4WJosNFc+GkZrcqlO8J2J'
    . '/Uv+/wAJ9Se5monzHMj+ZhaqLpbpFjws1heD6wgHBrL3Mtx3rdXOAAV+IZcKMFRHpmXh1VKJiSuZ5mcmhTaHa6TAoMcBixZS8EONxRwyg8j+D7mH1EeJrBk/'
    . 'CIMtGsAFRuv0m3nCguoAq2ibu0VENA4XFG6Y80XSp7TBZecaqt95mQlHDzeUraLTpL5I71KVlJizbDXCimEqXB8ppr+W02XdP91N8LzpjPdWvvc1GWJcOpXy'
    . 'hrBOxmzruRFYJ3hwIkqDizTi8GkIrTou8pOXMsXWlN08FwnSfDWLUc9kBKlbtrtt+Eer/c9+zXPkOZ+ZcYvIKwJV/tA1L7TcDs5ZovaWsr4coaBPNNmvWn9w'
    . 'YsHuH9zWT2P+4zXu/wDiMfcKKi+wFKo7zd7ZmBtty+8r3ek5/pR3oN+sOngfT34i7o8yYIgDAvQBziEqtMN+UAyPJlmvuisZNzMx3wO8fg/7Eaesltvc/wAj'
    . '/wBd/kHz9oB1D5IV6vUn18B/jEGvoS3JjKvVqV6K57zmA5mfznAB6iPHV+EaNu+ht1eUxfW8ydH9xWxziKqZZFvKSyNRBLwwXRzB7wYGDEyWPMDAIpnRi99Y'
    . 'xqSdRwQXlO8y1DnA+ulAZHyuUsryqI6HzYBrLKlB7NS4L3G5lv0pVrT7ROaWhd3S3Sj3m81dZRPTjVp7QbU9Jc0tXdQap+4YvV7Sz3SConAoMNWZkT9t94v2'
    . 'l3uwcH+an6hzbv8A6QW73UPt4ZWHYP7loN0d9nEx8nSPRiN1dW+F75yr2X/X4vc/3Pcprh+FuTX+IYDaKjmv6iirO/8AvAtL93/uBD1ds2X8rOQpAME0B5Ie'
    . 'gCX6kC2OxOqSbe7Krd9ZSjJsCUgpkgeRMdqiLzEK0qORLrVPkQS6miKNFjZD0vTmEyZNAZuvaXUm+0Hy+4LjjjQXvEilt8HiuW5stzYPMwfOX6ek+USrQl+3'
    . 'EPyn9wfiv3MtvtCv0ZD3+YsXMTU/CT3kPr5q46vwTMG1PoXQ/wBi4r9Tusvic9FIiEDxArJydTMGznLHSV7RAwwUYTUfKakXl+rKOf1/zn7eH7QtEG3+MQW3'
    . 'dGKTDk55IDxFdJgaQ9jyRWERjwrIHCoHCkgrugFRRRwwxpKkJ3lLDrjcosl5sdx+b0v/ACfGxDLHWahqGZWTvxYI6h4EFhpKwvOmlA2c9iK27E+HN+L3P9z3'
    . '81T4LmTX+EAi0KO+Ey6ekrrcYGytZuf8nlRw9iWMx6P9l0RZaYOkxlRYzDS17SnSvWYYeDBO13h68aMst15ZmEXzmirrLNDBQGcC3PaFFhXVgIvvBW3NuDCc'
    . 'vSYaQlcMsEvlWefQ/udDps2RMX8vUzCV0qaw09nszRkqE1H+kpvFfDJbLjrDEWXGPEIYl8Lly7ixi5pK5noOsCBQwiUkGOwcLk5y/wABPeT3n9TVx1QZPnbw'
    . '4ip+EOr0hPdBPkaE1ljGVSuwZfoznsuwPZNErtaJXDyMJaR0RcjCcxgamaaE7xdQecKgy5XsbQrkS46Tcxi2dZgjQlw0qIqV1uXCOJiokAlQ86YN3jjVwDgu'
    . 'OCyGZM0OJMdZNuZwyxNWWAb5m4IStwMpLIGGWzm7uIYAI+8JZ+uijr2Y746Qyfh95/c9xNcz+Nkmv8Nh5frQlvpDxFtZl4Z3oQSJM3gal4b/AAXGKsGo3I2s'
    . 'VA0RsauCtY1Wy84w5NRzUDIjHZMrG0Mst+qu1wQhupgeZNJpRY5DVQKytvuwZI0GAlTRhrKKQ+bNDbQFNtkuhs/5G5+HOq6PLh5lA/uIK2w17IwyQB5HEy1w'
    . 'GauDLlxgXKqGq7q1WgDVZQBXbMV2dInCnOIWeUcXLUQR/qZDukVnOVmRVWZqJkQWhdll20YYlehyLD0ltMsG8g/m7Db16z9Rc9u8GNv5X+oH4Ce8nvv6mvjq'
    . '8PUZS0oIMIZPqvrwWRYRNYBKbvgU956K9aVPI8PtLwZ5paJ12ykITv0Ct0brXymVBk1HaB0SIA0yqTNeVcxxHPVjNZXm2ZOsGXwNJc105x3G92gWnP68DWCF'
    . 'qliONZQTv29eAIyuMsEXW3leBfwEvU2neOUR6JzPBAas5ExhBAdLwq3NowgsH4M6nSU+70/0eMn7f7nuJqnwnMmv8AVQt6RWmiwIG89QgLWIetJglK6+srgu'
    . 'Nzn3mwxBTEdneKmos1rO+CaLihtAVpMmkU5ReFzViE5dNJYbHdGrLxDLKVsHHtwHpBvVb9QeFZjGMQvTOZJemU15Z0qUKjiOZXOBuiOK4SNSrOu0vNtRkBNu'
    . 'XVecpFpqUStNOdRrmWmV+C4l2zqm6rUOt4jDa9I2qXvXZN87VLljtBtWlA8qDSKtFRnZe8uDtGte6JbfiKsRkTIeTe0az0/gX9Ad/wAHvJ7h+pr46ovBoBYu'
    . 'n9sFl5yoLitxzWZ2w6D3m9rm5Y5jCSse0phgblEYJradSUXJ0OkANo92I4JkjUXbMvi5juhcaGp36Q+2NzlwYIgmZTpLhiamBEhxXXmRl/SVvv4XlKsTaHU/'
    . 'DxANLouO3u0qQg1lUfonoTeKekQ97BSu8AxneBfVD7we6Wy+FZuGVHqVj5RMJc25d23ZmsFYKfCT9r9z301z5jmTX4qtiauukAUaj90gc5d7TnAQuQty2pDm'
    . 'uYt9TrcOgRy6b5SpkVuTXJc7Mxtw1jidZrHiCKoC1h5GFjNFc5rTbbqRwMShoOk0RInL90tnuf2hORvb54TKuud1L38y20VE47IzTQrO9VBYVgF05sV200nL'
    . '89vWavlbzrfgsuakAJceZl8L4s8KRbu37l6S49pW7EFQ666uvzPEBfaK4UgGLf2QpIKTUfCT3U90/XgavDknaR6IgXD5Tz4XL4LIpSzVeE1ZWJcVRKo1H/Qd'
    . 'IWI5iRJfPSaduAeFIlmYV16V/wBhgDe18TMojWAVSiGsqKoAKtDWZpoh/AcN2aY/uUe86rRDAufp8iHVS5VgL2V/RKsHyIwLgvoDCpeTaYu8AdZlwwhQzKhg'
    . 'e8otNIHXwE/e/c99Nc+Q5k1eEDr/AKmEZ5kTGMProO0v6IrRIlkpQNd0UtTtz6s+tA8gcMKMwUe+ppXdjCyXmxcG4dZjX1Qty0H/AGCGBfUBjcoLNETAns3K'
    . 'RWFmYCLo3R2l2R0CtAPnHAdphSRnyZnOqGLuZ3JzjkXea0lSospbn/RGK0jIdc7ys0EmMspekeNhzIpXpeYXuNo26XenThN9NvbHKaznwCNgvJ11glqOeeH5'
    . 'UEtU7JWG6+0xS6Z+mGL84DI9yrjPNnekzK4rUXiPFlIFeZHd5+v+5WPyDY5cPdeBL2ZtDc4RQETU8Re9fqauOqP4uz4IfOCH/Z/Utu3wSmxLPE74wMAhc+HI'
    . 'uOHVAYq9L1JfBJUw0jxC+OVVubMsHZivYMMuMesy4VsFhyiY8hLY8eiP4nxJQFrCQ7pfB8bQCAcUKCZbyhmFCKnSgAsiW+5cekyJ6hT7zCK8pKt7kxl8AMev'
    . 'VDp4f2v3PdTXPjeZNfgEO0olLrBkqM9UQrEYMJPjjqZtpcWqUA6Q9Y3YgMOhyhK7qDlNVaepIsSr1bzkmkIWCAQaAVUwg7xYjy4BEl1Ls7Q1tijO8t7x7Zqn'
    . 'oUKJoDRe01NGuiAeVzF6N3svJF7poDdTTF4ynJmekUt0XPMD6k15dIsuXLi+EYvi1vzmPAZU3b5TUWmOzxJ7l+pq4ms+E5M9w4IV/wBmOhuOORiPul2zSEMM'
    . 'CSjSe9kz+wRhdp+dP2hGynTP6imr02jOJz5tntKcMsmUsmIg8C64LhTu6I5yzpMoTa06X0mCRO5udEgbCK4Iq0h1JIw4MTu18ovfO8aRZSPjvIu+w5sunME9'
    . 'jkQMRjYmVuU3vgx4MYUndFuK4VhyH78K9RmpNc+R5k1+A01cek5x3J2lX1kMwy8zUOQ9oMXh20NGt4fTLNDpfOWD8WIQBGwVV3nKMAzwelQmOsEe7DR8Ay8R'
    . '5ztwHxQF6Uay96pO5qMywUmsoP8ASZ8MJd6qe8VAoN2D2Y4hkIb9o+/RlKt/zGDyf9kZR3R7oxfBTkRrkTRxLhyS48b8R4qgZuz3jwISm3SPvLTbqPTw4vXf'
    . 'qavA/nbT37hZ2jPeZYdFgrxbdVQ/sbqDaG7H2uYAnl/e/wCQ/fL+tJ7aKcIXTpNaP32DqShOnZ27J1pSo2nLVVFlq4Jwb4NoiuAPFqujlCuuyYpcIrLZK0NG'
    . '/hUOw55MC1YhY0WV7vIm1b/iP9mWZDoS80EPONIsC5XgWGYaQYn6bEPpwpBHWB4hYxYQSyMof2QDmK+iPCvcmtNZPgeZNfFTMGq5EpGEYrkRbQae+INKbcFZ'
    . 'mS7ZQDRtMJL5uUse4FwL4PCpqvpiM6LY/OsNYLJ5zTTiueFxhnaL2KrEuIDJkNaYEzaBB3SlrUaqByxAqByGIpFBqzWPNNR0lHvmJNHb/wB8ArqXmagyyxLz'
    . 'ayORK5gsyJf7nNneW6NlNWtaGYwC4Vq8lJpW0oh5xpgIhg6H+YjnZzzohTyWKHBrhZoKN5bFxsLasDVeUoI15+tImzcRgusA7sLrsGIDUzUDLa658nKHohCu'
    . 'yhFK/OEZaFz5Qia03RpMj0TkGuI+MGpZcqjU31rJ5TcTVCngENIcnhvDEuKM6cw/sh4E93/UfB8Nynv3BUiawwNpe5h/XBQikIPCywwwrl6RA48zIobTV1vc'
    . '7MtJpvdK8FJ5Txy4SSRZNeG1jdkMPwVW09L7P+QOsGX7A7xUSotS1eAsqXprNTHNHApGFl8fdRDWVR/UQTcIRoqtAWvlG8pPL/ZayhzP3PZkZzocDxXUolN4'
    . 'BMQqzS35Sh9P78P781M1k+R5k18SbHk8tpaNxUhnAGV8pY1ksbnpllvnyN+9RkU8khF6yw3R9NRFDmlG8DTDCvnqrP8AJTLsrtvwLBLGSLQ7cLjKqbcDtGEG'
    . 'FlRoqsxoApboc4kggdAusGHKbagF2urgm8yL51CXpuAIfMLoxSQtONiZ1L5QecDK5UAxH/pHINV0yi08xdq656TaUFCpgvtpjMRk3jVTFssSorY6Uq/N1inW'
    . 'kwu4K0f1LW1AR/7TBb4feIRipM6qF+aaywiCrr6ZveIR5xpzBdWGPtTKixXpqZuEArgvbVWrfclElu9UO73JXm4NiYflXXMX64Q7V6MnU1hETycGjmV7cWHU'
    . '/c4EZfAqOsO8754MXrP1HjvF6D9T3rjzG9sf8gsIyBqzlxl4hhhpOYitDSIMiiV1TfnHnUro4J/uGUMdNOkB0xFUwhWEE+xYaRC9oPeZRQNw7HBPVGLQeSl3'
    . 'dBjF+Ih7wke+k6sIErof29JfnuH/AJHVprrF8rzYTlnvHoxfiei8QY5zCntNWXaB/UTMvwAtmyF+vh/emua4Pg7k1cKMSRtfqdr5Q/OuW+d0PeAW/fW+6zFc'
    . 'rKxLkbUFjG1PnH6aSgJBg1b0hJsB2ixdTUyv+ShT1IU7ZiC9WUq46wURgFnOlcGbEJZL/vBqsZY6S5qwqc8S9Q60HMsIFVpFF869Zf8A3RUOtPIbu+sXQDkI'
    . 'BtCXnLBvyjGGukF2Rsz2hsp1zRDbJsuPVRYcVoXTDvUOQM3MuefWUi0FW7I4zsnvHW4hm/APZ5fq4X4A8V8K5zEeDmaBak2E1vXaLy4aE971miAAAOo6w+dF'
    . 'kw4rTSHhZu+QrTtKufSr69CDAr8aSotP2DKA/DEsyK/ODSV1JsZOgwnHYZcgOq0QmaPR1HlK4gvVR8Ht09846w0Dy/6lbSmKUGuIyyJvBN5y+Grzl8Cq61IO'
    . 'hyVtPXgPB2SsRp2lQh0alUsXdYC6QgOUKdBgrIbjcmPNL4gGbsWPPhUqV4SJtDPrFmJ9Qyu258HKFQ29+BmLLlx81CoIVFGDholIInKAgldSOT4P2JqmufBc'
    . 'yDM01mw4x/Tf9TVmc133huwklZ8A8TaWuBqA784n5Lg9kRakNf2mA9zu8RLodP8AY0KitqUa/OUBZea0mjDSLZWY204XLc4tqCAyTAoB2mbUMppmoErh2jHM'
    . 'burjhEgOyLDi/I/VwVEigC1iSNCs1o8oVVrLF5xqI5kx4cy3nLl+CqBaxGxdFXASLdoHeaz1r9xEj2k6RajdC7HoExBPUf8AOCxYaysFbm2JgCbMJ89/OFPA'
    . 'Qext+ACe1T3Ljy29rjOPeWWBjccZTsTVj2pSmeQWBL63g95uT9ya126Za+0IJ6KI0/0JoyzfgTmA94cGJfCVQbhEnQzDrE5jnFmDXSFNvadAxYXkjmUQhUih'
    . '1mrgrpKOD4b+WbaE5Q9zlPIhsGYdZkwTgWPAGVfCQ1m80mDEPmZouUkF0IZlqcdHzjrNcRA+KTKr9/yJbifXD9IrnNeAErcJgWawXM9SjeZsNnw0i9WleWdM'
    . 'xVvB1vDKqEDA8oApd1v0hds2lAVA2Q1NpqZ2SghkBrY35IPgmKch+oAaex5L/UITENA3Zg0GkXlmMJakziIdN7C0j9Gm3rLK1C10Yar3loKwHDZ6xepPaG/h'
    . 'tKPg0IEGUrisrFDepghxNQtu85fRWtQNP7x59DRoal7wprz7Q7V7z1A+gjzmK5TCkEDirObKnSa45lC4MHa2Gh+Ekq0wQlZaoyDzg5RmDXtBzNRPd5vAM8Ec'
    . 'CCaK4MpigbpWEyJyYCUNlXHm/qbLYWvFj22e58ScVadrmt11K3AGMiRVfcIJ6WCIqHL7hnyyvdGQibME0rpLs8mCqIB31evhHAVQjF4NDhzwrxFjwqVKjNB6'
    . 'cc8HgRXHaAIbP6UKoG6FlLCdEhDLFwingMM0mkmlF5R+0ofB2NLzjrNCCNsLoNFxORg8KIIcy7BHzuYgHquc2OizeWaRQKWHTEUG41+4VQHMlcyDDiOkxayi'
    . 'GBVEMK7VUK3RvUSrLp26v+RbJcnyitqrzJQhpUMjeWvImvWZVfVn1lIkjDJT/lSqK/PRQKarxrBHnoJT59YksjNFnXBs26wG0RyFmS50J8FrsNCZMhZQV7hA'
    . 'hBgDlMJ6wYDtZD8HI4IM5AlbbRJZZrGFAyKjYXolLZBop5wEF1P3yscKlcK8AVv6ODoaoaQFdAN5qWn2wZJY7zSC4QTedadWW6w3eHDOioQqcmNXTxC1Xwqe'
    . '/cWBZPlm6lp3rPBHaOuAQ80WuA8FcS6SM5xCAys1vMAV6HIhwXgxIkOKp7hNEk08a4s0TAZq+GHB4ukYTDDknwlWjD1eSrewlTUds/u6co4/eTo5duodr6Zm'
    . 'kPC5jGboJPeaEumx7EJVTt7xLI6nDT846zVMOCPaUo8hl6dkjIV8nHX9lAkC3rSTPc+FTypIL5kCtWhcsSdR2ls5uUulvMCkg/1bGt/3EFWm5qzGXTwAuhjn'
    . 'FnIVyi0KupVuNImsTqQL4Xz4G8CZRNiaogYJSgtJjkN/IIrEwNsVCbg9JlE24E41wMMVxqV4EklMEUlzg9K7swxOnkDdbJQQXBzlEQsUdCnVhxa2Zm/USZnC'
    . 'aFrFtQhuh7cG3hyR2g+Bt4Tfx8M924OOzV7Sj2Ke8sV2hXk/9gRmZlxMtWEXgHDIHOGykJ7Yx32jCKzxJEgwb4fvT9ENJo8bwmt4FQxwfBmKun/uDdLG5v5Q'
    . 'gBQYmaiFo1K0Q5OYFdXzGGdR65zGEDaYSvVljNiaN84J+6EuZAg7Vr78NLzjrw/JcoxlOanlHgSJKy9IBDztsG0vdLRNyM1j1NJgGWqEARKxvCvli2CctIaK'
    . 'BsFRosSwqpB6x73nAoCp3m3Adq8oo4CuzDSs9JSYD2l5Y90gWg8sL/nmQR7ibqbVPKtgdz2aDu5Lb+tjdToykzgbd2+50n62IA6NOZC3X0Rvg+FR2h6TlerP'
    . '+pl7H84dz1j8XHHSdCJAlcElcagg+QOjtp7QA1vtGTEu3KUjgOqZp7tXp5Smdu7tNahq6sK0pfSUnvBRqb0FsH5WZp29omEPzto+AX8rDPc+GRYoo2o9pkTR'
    . 'C9n+uFHfOtOfCBGUgAxCJZz5EUutzihwDPO7fN49MPFXAalxeix+yEOPGaneLSanBUr8G0EbUPccs0EytBojwSbmYxSZ4AbZunOAUzXNzD0BmuGf0ZOGj5zV'
    . 'NUH5dIM6YRcvhozIlqytkq4zs8oaWW5pAH2JFPphLEbCtSnxmmX+xRofnrNC7Iy2VHpLko6B/UvG/XP8mvR6k/nimqQUZSNR3ctdV952PSUcj0g061izDWXx'
    . 'vh+vgJfgJXaY5cLG7Lc31lubOq9Z1c6yH1J2/SdP0x/5U6opdvrNHF4TQTOb63IllqLTZzFFpar9w4Q5vOP9zdNM1R4bBi84tV5NoPjbR18GJ+VM9xnJjVhu'
    . '0sg3825dDTfIZYwyGLCAGstxdku0DzmQmzS2VLmEKb2l6wL7zW3YaTRxPPF8Lx0u6fohNHj95Nc1IPwMZVkXIQXmFP6gmFnNSksjCXCCamzNdwajjMtO8GE1'
    . '3A1MsK1ZJ+5NXA7vR+o7rMEONrOYiBplrXj8rB5MCGkjxlLlx8dcfdzVDxa/bgOFfwT4Qdl226Hgzuy8TBhxt4RhOCR/K2mrwP5W09zgSEEhlLYgsLIEa6Zh'
    . '2l/8724b3SWOZTUDMFXkIE4dHnAjGnOXgaEDgY8FmDLly5fi/YmlhtDx+/iy8Bp+B42fXNrm/wAnbYuD1laTepusIuMhKzEVjT4BfdMN6zAuZeS4Bgr7k/Ym'
    . 'rhwXT+phGhguHReV2iPSCegJjA+afI/2YUEc7fqbOW28LGGMc8uFzR+o4nwv8fvOE8WrtmmEPznEaw14CUpu1BsDROBjwW5ygQXT3w64BiWZS57uWDy/RNXg'
    . 'fpoCP72YLzpdDYefAuprMxI9unJhMUi2S5wnZmu6zMtZruFa2Jql3mkVMWPE08d+BNP4gambzb8DwI6SqO6ZJ7vAIbce1Q3IDQcwS2jzilgWOMvlJFVlxrMt'
    . 'HY4DifsJdyIy2olTUpoh1m+L0v64SX37FxlRDoqU3YiUgJmYto6OpPL02DnL9WAl3KE2tipcSX+T3k1w8bp/giPAcA4dOm5eTCXEDWCma6yge9K+BK2Vc83v'
    . 'E4fJpPhMecA94bgGewPQk52TDqQivnHh+VTV4F6hAOF50f3HpbitHVXFLi6nrLWcQdQ6w+57jDHnAu+DOBF5DnE5LPFfh0fiefaPDNX4NKLWavxEIzVBzNfD'
    . 'BtK+k6ylXW6yr/E58lzDgDWOZkXlxVMcsaS4rIiDTrBh5x1ZqiRXQP6lraF0W4XrjOCJTLyaUnUGzFrCd+fWWjkY4fwXuuA8foh/AODCBCMudIkRduJhnmf9'
    . 's1PEWWLzLWZbkrNuBHwaTtL9cmkmRF4XmXJ5tomDzPSbI9ZrQO0tZVesvwjwH4tTtNL4ly+H6fwV+A4M3hzwSTeWShqXXsbR+uO0t4lzWLe6RzxI54KVzqTE'
    . 'kOs1So9HgrIcJ50Jqx28oIMbJplUN0EAiSTm9Jq/kBqjTD+Cx4DwUXQEdWWUE1xgboB04rwapSrgx8GjuIpsiE1wTRmTUB7RtJOv9J1PpOv9Ib3ofxWS1e6r'
    . 'Da+5zra3r1rA0jX1jPDPrOc5fG1mBnX/AA2JWvenbTehPEp/7mGY60NbHfSmNO4Ibwad2DlC0PWbODI7E6PeMR7gEeaZpRqmsmogkWCbi3Zl0j35HnH+yCXs'
    . 'p5TqntELPNIVTbymDX2hqLkhgxeWOEjd/g7XbrWpSgABGRisOe3x/wC945iDjUOBbyP4V73Oa1iFKUxjGta8nwe5x0R6AzlAFbS8xVwhKNJdo0N/2Qu1cq78'
    . 'bG9Z73wjfaSojThBnahhK3+SI2txP/AvwX/AvhctlsuXLly5cthByMx0TkMwsi9pcNZpQ6s1EA5pI2IG9PaO3dW7rkRcRoIWM+NfjuXLly5cvwWy5cuXLlst'
    . 'lsuX14XLly5cuXwzLZbLly5cuWy2XLly2XLgsuXwuKI2qlfoOEWZcpnSVz3vgE9g4fcNHyegl7F4MV503lfSYtH1jdUes5Ucz/3BlEJvl0R1tCaUOs0pS/Bi'
    . 'CmkFs5WJ2Ji3CnXrLWLDMvmP5vSawvpGGO5csEB2GLHFqP8A7ZBhFqMmDzmhD+pdzhnufAJ7gimMpUdNoEfBc+DqwuFB4EFAJOoPt/7qmtcyE0POappSi7j/'
    . 'AJzB3UqFzqSWLzjmsAzbykHCoExID5MHOv8A3AYrRvCCme8x7nwlXcI7adGa3YjBYCGT594aATqdMJINSNHowmQagSm7s/8AUMUsh/c0ymdCX/0s5pi7nssJ'
    . 'ctQ2gNGh4WfgoiWG3lN355qBby9w046eyXP3pqmhPO/2kMtkZr+OszRXBwrK0ria0Smy43w1jom1lcyCGZ9J/wCqfgeXdBpE2le6lvVnvfC96R33PCDLscHm'
    . 'Lg4RFibQSgB94qqdciXr3Dn6TglTvIvjYyBudbO/DAvoRTVuG0LCfETNFfuBi+4+5pNZ0ouzw08nnAoDVxKrpaXXy/7pEpr8Nur0LqYzdH/aZU1D34FNT1sC'
    . '05NcGbKoDVZbquMOQ9YzFEqtML/UrhPmnJcekF6pH9bzXMoNPhN1ohamglvgeqCLohwV1g0tMRSXblzHQc4vYxfNziMcusHVPIkZ7lnvkIaA2N410qmzHwV+'
    . '1HVmlPg+kyIfN5rxhHNAhkGS4IKWXU9RFMdfGvvHeXRuLHpv2IeuPwGV6J5n+9I2WI2YqP0XR4Qul7nWJzHoRvWLz4nrMcLiLFGGAwQfkjnqpqbIVIe5aSgm'
    . 'gLF4pX1l83wlZu5l0BcO1Rd1HlLrfCLxK58sYm6k23Csk8iGBcxHx3hoDqzUI8/R5PSdo6YhmrMBbu0sOWg8iL1qmRKX28Lo9olp5uOg/wBy4FypaFBil07d'
    . '+ksuOuAEWjq7Db7zn/7T6cySrPTlipfUGNLhcQUwEqTYLVS1HGT+4ZVdeNvAd+aMyocBl3S+Ge98L3hPcJ7qa/YmqOu5wyAGXlBIL/D1mpLscstxh/8AJ6R5'
    . 'uInB9hjhsx5LqwaUz5zN1SkO2FO1sHqhuQBsKdCUAtbTkb6V/cvsPY4wSkybNGeTsHnExTJipmzCkdLaaYl+q7SbyQMoA0gzGMc10tz7TtVjLV7Z0iVEdA6m'
    . 'vlNTnPlEX06TL7qxdquukuyGKza3rc14WK3blfKF1SsDQ5d+U3KYsk+y5Tyqk1RLIHGrpDshNYwWgtqY6KHNpvL6QtjyocJ7TC/YlVbvUbxuhq2ita3ZV1XK'
    . 'R5DE0/T+4fFkGrXn2zEby3HZqFCSbpvQx7sLgLV9sexnWAd3BN6ovXMPsCboIo/287y56xWyOaijRSqqoKC21LxjrUr8v1HRuj31lwuKGmzMKjPEJTWOzulL'
    . 'NB3zC4rruBrTYe8ymjcOm3vBkpPcks7cqu7tfSGBQ5htKwlimOWiyoXIPRFbu2lMMz3AYWjAAQuMP2Sk27eAtDzjrNCfO9IzVFZxltjS8cEX3TFRtanLpAaC'
    . 'gz1OcdvTQ3Y6/qOAnPDdRETEGkNnltBANIW/rr11l1d2JNKx6wTj5ArGzLvvEVpSr84oLLuWaobsV6AO6vcJexI+YqOcPmUMN5vVmOMeUUauYJ9YBjAtZaDC'
    . 'JAW6sGxB7vn8OXNGk7OUO3qMbuyqLBrA+sPC7TChY1tNqrtAssx6x2vCeYbSy9yM62g4z2aTzGAbpeFyV80ptoH9IIRIUQc/7TA+tCpQR2vvM5I17CHill7t'
    . '7MxEFBpS82wjwqEaOMaSsqEq3MUmSIgvCc4rTKeoLutnnD1U4GLbYeeIag31ajBcVUQWsl0qLV64MmOecWGhHruUix58hGkqSNFvUbp6Pa3nvLgM7gy/Rr11'
    . 'mqKjTxquvSotjRWdHI9IOFMrltj1iCAcv0FO3Mgu+ukAUILUtgaIM1bE09eo3j+rbao1LWMuTLaSM7mgOGp7kycdFpY8jbIZWOptOp04ZrumDM5vc+F+lPdp'
    . '7qPLscDoYYO+ss77ebzhVQeHeNmKbs27QwAD4esEYwg/UPRREd3eNw2qs1M21n3lfGZCCjQl66TLS9YAM6RqhD/YOss8tCqXa6GYHAIXHbks546uddJqtGMS'
    . 'qm0terBhxhw4W3AilJ6mGPUr0wkML7GUFRe5eQaQol2RSVbCT+6kLRylCiYa46JMVOgrCum0QM2tNexpCq0YMrzQlYeQDQ6RWoO6ulGt8EWVU1jA2rtUpl83'
    . 't30bQYAsVfPOmdEEI7N0EdabT+pUF0IDHSXwRublYzkN3dXk0JRePK5rcrtNoC3jlyNNSMTpDWb9sEpA0mBuOn2hskAaE69HeF6JwEXlcFs6UMcaUwkvK1h3'
    . 'L6XFtBnXNPepR4aToG7No8ArZml6YjrHlHqAxbLXaLYXN0uU+Vx/YlZvtFVRa76HIJv3ehk7zzDnKLq5jBd53J8pH+0qBanoEsKfvEd12IfVe8Rg1bhxDR84'
    . '6s0p830jP2os8Au6H1QhTLCpCoM8x5R/hPlHG3H6DbhrDDK0vZ6P9RT/ADzblVXX53p5QT0rCAD2ID7SBqdTWxL7RFG62kXpFPBaxdZz0nzFPpUsbXQBMNLV'
    . 'pw5ESS0tshrbH6mgGl9J6nDJ2lpf6AgZYDRciJmsoW/jlBhVnQGoF94SfKDoz5Zh3v1uDQYPFCddAdTfyqZwUs0lbxaCN78+0VHNJ0TAvKFrtXaGHY7TuVCo'
    . 'qU967lIO7tX5M1cdMHtcH0IHAB05m5bwAXDjMH+IUGU13IeZZ/WnEJwXAPOIWch7vq44HsgvOzfeAuy5G1sMHyN1+cTKnWh3uLdaEv8A6QDZVn4JNWHVDAg3'
    . 'qB1xRFWFZG4NHYjn/qzA5jvDwG5byBwsTQ0akvJW3/ZhANQxPfoipt7kDa+jsmG7GW4GPMYaXczUC2MXWFbnLw+C5QLYKg974X6E96nupr9iPBNwe0IOQ7xb'
    . '1zWOBECXEtbH38NKi1W2OVkULpQfUufCNMea5twY1D7lvEKh3bybtsU1YLd8DFBCR6NwU2VWz0uMdU0qGelf3FZaKwB5B4DCZakDlcJ/tZkOV+PLIR+TPWPj'
    . 'DUTZrk4bhrQ2P6aVCeFTNf49YclVKbFVpvtPaGQcjp/AIOB0fOOrNKfP9I2ReoizwMR6qwQ8SLVH1sWO/FJcMb1oDqyvFe526qXR11hQOhHgKNmpmUpm71B4'
    . 'Uj2rNrMqUehgzecF4A5BATDKcWJySWYJeTP9xijYvZ0DbwBwree24dHjU1M4MxfWIEVaOV40BWKyTdkNDaLkCyyMBimuZ9mMi2crsHicUA4LEYReKhoHQ/Eu'
    . 'ulZKH+krwD4TSUS+D3vhfoz3jgtTsR4u7uRmvUFOiDf5JrDXIf8AvjXB6HnHWaU+T6Qp62mviiFUkAKDk1hGW4Gb+5Cp+B5Rg5N3/wB4U/hUOD+98L9Ce+cB'
    . 'rdiP/wAKT2zho+c1TUQ33H9TXFXeTVxf/gxfxscY934X6M964TU7Ef8A4UntnDT846zWT47pwqoXX8iJWHmYgaWF5LNfBfCo4aSv4NMRKsS8lnhrF01z8KaC'
    . 'dyp21jhSwmtxxWvEOU5Tf82XxsQNOB+58L9Ge9TTmv2P1+QAFMAbzCwJbpnRDWmqJIOp79AaKN2lwfADyD1JTRqhoisdqRBA/nwZgZ9X6IiQMLpmXznQYN0x'
    . 'BwQpOGjGAwTVpQRDvx1wEFFy5fDHfUXqHkqNXaqPOYDxhg5TGzrWGFiAQWg0hLPdK3XrEpRLLLKxNaYA2dpd93izf6Q5TEBLqrj3r+oKqZGGxsesCqBWXY2O'
    . 'w0u5nRYwd3eXwtKedotI6dQhTLVZg4un6rYIW1h5oqMlfOrt+N7Fw/amqayfH9Jrjr5tZq/FR5T7dhD+9edrLTTWxSehiK1BNvTWorSvHQwBYtoN5paymbkm'
    . '7FCxRuH5tNamFFAQHrXGtZmPOB8tBdU1g0UirhmqE2gZWVkLNKdYXA3TS9Wy0+KT+4KQ3g5NLmt1FRFay6eOzubw5y001MBN3tKmcZdkC4xS6Pl3loSWYE3W'
    . 'hbCNaQtACrsbxI27EoXbFyWpMVbM35l3W/QMwyrYF9WU/wCzR/blKiiBoB6Q5Ukirobxj6I9g58olJeMzfKWNroY5GL4BaqC9CXF9SSwcsRBGgAGrMl47IWY'
    . 'esahozFuXdj8wroMtImQRWGTDDlrtVm9RVY87K1g9UbCD/MwZlsbpj3vIUg8pyA8af8AOPDegWsveYsrekda7XM8nl+H57lx73Phfoz3qacGfUPx4Ox5g7wm'
    . 'ZazOwerMyXCPD4ZirZXtw5V9WIYcJtdkYJMBrYKTS+GaqNY29Rtd0VAVjV6Y+ui6nZUWzwbU0MX35dbNgQQ/Tpbaap7x0Gx207xirUyl84J9SjFNCWCxQbRu'
    . 'PeFwQmc3eadjAs6oqLfphmIviyLlc5B0TJZoNgLc7wXqqCspzjs07w9FShfVM9EMkzTGoOkgKagnFtHmJpH5i5boUscoty5hA6RYrLdOfSMIG6CyjC+cbsE7'
    . 'p9S0BT+heq+0XawAWE7TcaWw7TsNgCpG0a/dDnAbFCjeYAdF4Lc2VBVYoWDVGL3YqC1ji7C4jb8w70H7gZ4E2o0eX6vyVAM8MgP7qV1rNmde06/HMrb8JzNP'
    . 'Y4aPnNU0ph8PTh0Jv+KyiAVpnZj8G6KuxMBWDdPKZAI0F49cSaQ1pgsQ6NF5JjhARAl4IBUVUsdwp0Ptc5qLH7u6a2VTI6oOQI2R3jyp3ne0CK/zikvyGtir'
    . 'pRFwt677eSWO3rAHNlSP6GoRalrOI5EIYthZRmYJfvvPb0l91Becf8iEvO6c3rGM5GolGSqtSvbdliSdXom694v/AFghmGzVCK0vFRFG50sadpj8vUoXmObX'
    . 'AWjSLAkFxTnfWL6U7ktSYRCswV0wcoLgim52qPtl/BtcoxjCnKdYroDYboZhIFMlEKzEDpXoGTyhlOFQpyiFSL6EUnFvW00hoUWEV2wngGZk7JG57qhTjqwF'
    . 'iOIuh6M+0tSWwtSm7fMmmqrZ4MzWK3DFBkJpC+JrYYt9sYx+AhrkP1Q4N7vwv0571w8rW8oafxCiKpM3BVTxRS94OZjVbmVvGmlU/ZEfBppO9Si5keS/qHV4'
    . 'uT6IodFpPIjAieuVpip2e5g4AWZ7u8whh2b9XzlsBjT6IMRvSO5M/BdHfNlI92WMZNguR2m7xAf7QI8PKZJBazh2is2LV3ZcyFEWUXzhdjENQYFTkGMEcqix'
    . '25R8DfvELnLXWIDQcjgKIjSaVFC5qO3YTxR2/IRDA1gJoHg/Ympmonz/AEmuDyQZVkZI/kMc74B+q/2cHw5UNeTD4tJsCUk6XR5esYsOqWvHVwaCE2hMk2Wn'
    . 'FrFXMa4FcTQBHnO5QQPDRyEmSKm3VLZtr5AZpGL/AKpDxBDDRKYiIGVW1lwWcaJmLWPVLYS7cd54vt+K6G0P7ri/u/CP0GP1zfDKdabyY6iZg/8AgglrCtrM'
    . 'f7itbwxF54dWaiZDO2/U1xKsYD5sayn/AODvigebyiz9i+bnwWh1IfM5eHOIsBYcuBAQKGm4lKm+8H/lOp9J1U66ddOunXTrp1M6n0n10+kn0E+gn0M+jn18'
    . '+jj/AMefXz6GfST6SfVTqfSfRT6qfXT6SfST6KfTw/48+vn1c+jn1M+pn0M+ln08+rn1c+nn08+nn1s+h/MDnFUpxjAE5L6efRz6OfSReaHPCINHsI+e14ay'
    . 'iwOgBxJZ8+wzWXdcBj0ze17qE0AhP/KP/En1k+ln1M+rn1c+nn08+kn1HAF8hJE0J4ZSGIfbeFENYvrJ9fPr59L4CKEJF94l3++fd+Ne/bY/9RwA/iJzlAR/'
    . '94/uc+4z7jPuc+zz7vPv8+3z794+4xYVP+NnR2G7LjNw14lyGPum0Br4aAYYw1UroecOik4hOVT7CfYT77gn30++n30++n30++n2E+0n3c+74S+98KNYN9vP'
    . 'uJ9hPvp9tPtp9tPvJ9hAv9If9+fZz7+feeFAEI+8/kCF53veEonESkiUpGcJlvtZ97Pu5rM8+Osxvlp2l+LYONYteS9Zj6zxNnOPHTd2Z9vPvp9tPtp97PsZ'
    . '9zPuIf8Ac4Y+2n33EjgdJA+MY77r4IpMrrFZ/rPuZ9z4SMhquYDxA8xjupr/ACg4VjGsqEA9CO6EYR3CKMxJ/wCjNWkUrSvXidWXV2CC6aFXN5xHWV38Wrz1'
    . 'EAKztujWVtGj/wDDBFLCpl1f9w6W7HhHE6wv6YKEGt5+0TuLYSv/AGHwnjJ3mugTu1nq4hwGOWfgwadOcAqs88jB7Hco/gQC/wBvUXwu/wD/AMYhM+QT4hPm'
    . 'ER/4T5hPkE+QT5hPiE+IT4hPikR4Mn/i7ur+6r+6qqruu7mqqzN1Vdd30ws8u4ykK/LNhj/fPjHw3S3JDBf2o85lD5lPhk+cT4xPjE+MT4xPnE+UT55Pnk+M'
    . 'T5xPnE+cT5hPjE+IT4hPgEPpp8YnzCfIJ8o483xifOJ8wnyifKJ84nzyfPJ8wnzCfGJ8wnzifKJ8InxifGJ8cnxyfFJ8snyjhfwzgfyyfLJ8gnxifGJ8Ynxi'
    . 'fGIfXT4Z/k+MT5xPnE+USv8A4Sn/AGIVlDeLU6dKwJlz5bD8YtCk+wn2E+xn2E+zn2c+yn2fgtT338+3n2/49YQQiEIEr72faT7Sfaz7+ffz7+ffz7efZz7O'
    . 'fZz7efbz7OfZz7Offz7+ffz7+fbz7Ofbz7ufYz7CfZT7OfZT7CfYz7GfYT7CfYT7CfYT7GfYT7CfYz7yK6r8Q1NL/Z/+EAICBSkIQhCEIQhCEIUJSlKUhCEI'
    . 'QhSlaUhClKUpa1pnLS5znOe5zXJSZqA9/wCGf/P1xq/88/NX/rX/AOQRGAt6QAv11G0er2yhJWNMjHaZcn/3K/8AJy5yuXhlQQCi6c5vzWNIZQmXJxMgjXkz'
    . 'o3BWHuEluNYwShtALuYmTDF7Er0I5+wIhSLkkIkC0GiChnQt246lSWe3mDb6k5YjIL1CkjbRbNobwapoFZYsFdmmGLlWG9OfKIgWNDDNLMtyUSswmey7C42K'
    . 'OGOBq1Rz+iLwXm/JpDwJdQdnEplFuL0enVKaV2LvGcHQMjL4H+EoP2lqlKcT1IMBNRDBL0KLX+yDzwEwXtExfqFMHwcgahMmGG4lalQXJGCqdmE6OS8EchNA'
    . 'jVa+kMM3HWXkYvMdnAi6OjytlNnQ5oACJBdo6x3wstZ1Cq/+TExPVuvHFPsp9hPtJ95PvOOIfdz7+FDww3p4CJWDl5Ssel0TyMsoijWGztA/eCq69Y+n77Z3'
    . 'izJAuqualtohcMVuDFF4JESyorNlVFdZlYJzeTVt654hvlDEbxGsuo/tKXWHQ0ViKzHcOZ3e03GtUCBJxL2KxdOFFmTdysWtpVwywXsLK2S1ZX86ORgRNgiA'
    . 'zTbHeLS7FotzzlqBXChhgmPHdXyoqLSujbMq3Te7qt1SrP2jQfmsSNTHbOvNY2oUWPLPUoyV09Jc7bzjS2cpJvK7aMo5xnNvpFU4Vo1+kHQpYZEj6gwFWZpJ'
    . 'lW64dXQoUO0TwlsvDSGdJE6VvDK6QgK5HDDhuT7HLecSwG+HCq6Jmm/TsuIAadhwrZILdEKx/wBMbz6VqreLDtDrc4Crt0NmYDHc6LqFmmxrzcHzaWDKzDQT'
    . 'EV3IvQNO2sW460w7cCe0/aeUPzl0CLHJELtyF+XSPEIPWj7efaz7+ffz7+ffz7WfYz7mfdT7eDCfQbf/ACqhUmQuZJssAa8QektMfJZmGytRTc0jNQeqqBMK'
    . 'lwu0sR2OxyOCimoC5XjcoKzwq4m8IfJZVHfgWTO0zuM5UCekRTiVINEkoAoHIOGbYZwYl5Ateo6xAmJ6pXvesBeceorkwHfhW1Eo2Nc47KlmcRwEigWDqRuV'
    . 'tDX+HD3QwDTSCUgA6Tzl8U7jyAqUWAFT2VyiRDjBWeDuX0NRmUelRBa6aNFNpysdqEzhRoxRwIABBZ0u5sfQwqXoojUXdkhpjVXRUf8A8buHAYv/AMs//Hw/'
    . 'MH43/wDBg/Mf/iOr8X//2gAMAwEAAgADAAAAEPOPPPwfOFsPB/QsvoQGPLPoHcwwxCCwwwww0ww0wwww1/8A/uMMMO9PcPf+9BSF3PEzyrb47rFZb/8A++zo'
    . 'wCS85wzwH+H6i2OJf9s88Hz/AKwyQLCUo1AgwmwAwww04hCwwxgw0wwww8/+WDPvvvPriuq9uf0scvPWe6BMEAAyQkg3+7vtLW6PNC8yww8OYN/SAwwQKGcy'
    . 'D3Eh2c4r0L/OWN/eQw8+6PvvvrPNTLS8wPsrkncZrwx3TsC3EQQX0BQbV7PNMwwwww06r/ttiwwOJmsqSzP0evdmwbfSTp9UYAz5/DPutupvirPCpVOz1yix'
    . 'aZsIA5G+RBeSQExvcOAAwwwwww0IhfYBAkwOcQwwNVyA04SJw4FPs0wgww9z5fPtrNXdKTjd6q3FjsmpeQd7qvvvPAeCCh/eUQUAiwiRRQx1L0IogxRFlUNB'
    . 'T7BRB+aAmjQ7IDWScRz/AIDlSmUlM37dyn2ekza0Z81qxtQD57yCzFJz0A7zDusHYTJmpkcUOMMEMMMMMMLGbGOOLCOHEIMcMMMBivgVTbbENU45KoS+90v2'
    . 'jY0snOG78b5YQbErMDtYaPD+2GFJprfIc4rcIM8ekY8+54JFgx2aJIIJX9dvaN1Qm9Gpm+Y65D+oPMSRJQz7Ury2AgoAEc0lfJbG7W6eNMhVuc8AAARGEEEB'
    . 't/zuIH/JtcrItb6iigD+jqsLim5/gcPMXRGEvMnzI2VCPzQqAU8QjU1WTzuXiIfNKnWh/U7vVjHAwkMcgBmsk+utq/D2gAxTLOwUPiGOCH4nQU/utviBGklE'
    . 'rfcovC5DCfgZnFGusjZIc0t8eC4ppZ63eYzUjGwGHm44fZ/eSnlUxBgLPHxtFx/CccfSOfv9ZdK0cuIJwKPYl+zUk8hmtKrw9P8Ag1QlASohbjDDUjPysQMZ'
    . 'uDAgugjn/UVBAEZ+IbpH1UenAP7W/qyS9eLmQ+v1pxsAQP8ALl5J1287351FrkVfZAyLz6Pkoc2zoz48KD4wb4VmijjIZMdWMRUiSAJDGqMqkobWyhGDp6lk'
    . 'MWseAqNgF9Ajme7TzDilBGBoDl4Bd8yqsVnzb0LyoGSgFZ/Z38YXbTHaai7sCzGgQgkENuPOcYE75AX5Lh0DfliwBbs5BEMcbw+KPtrqPY2JVijmOUifGSrK'
    . 'VabgIJwIiMNDMMITHRp9/LXLsu9a3x9sIU/lp1+P5kfIPB+wVGcg6DO02iYSVZXahmOU/t8Gg5gWuAZORyPgAEWPwcdQATYw6qILqCUQDsC/9Q1fhc1rZivp'
    . 'oaUYPkgybcp2XPDfIaBaZ8qTUz7TJ5KWPLOVDp3IQ7PBCApctKeRWOj2oqcHJcFiWx1v6JeiOxlNFkz22WaSK3tIVPqqO2Ed1miLbWpjLehMLKEXbb6PNk1Z'
    . 'JtfCFLx7HaYfIyniIPc0qIeAK/ePi7mlAvznVX/waSNVDXG1Ee6KbQAUOYREd2kdLvSn3nbRoiwvvQ3XElUQDUuQbaVZJiq8Jgar1o8jXPO7cH91A/8A88v7'
    . '5aTVH/358CteEtXy1hjKu2L0exUutr7Wt3LixPQKJRbVUYS2NX2vqh5bXjNA2zvR9iMW/wBYHeCf7/7n3qqUVVSF0bhqeR6Xj1kAirT/AIyD5DsxawjY5tVO'
    . 'yGVKK2mG4uegSbfnAumlBFLUAaMw8Gn4xjXVv724zqyvvFRc/wBScmZaJpCgJ+sawTNUvcmKyA0GEoUmMwyY9EAHy+Oke1WVlXKOkxRTMjZOVmomW/w5fr/v'
    . '4bIa5YRXiT/QO1bRSDV/zb2YGrAB646IK4q6bYi7R7TExekmmoIRLQFz/crKi2LhwxPFCzX4fRNd/wBGEiFKW2G6Jsb/ADOuU/pQg8ftbGQQ9y5msCi3geKR'
    . 'hgd0MRbK9KyYgjkmYRQtMxvmyb0g/v0Qy9pnNkAylJsWE0ev9xfTMdHVF1BoZfV+sXfOSvr+gUOnhJSxnefQvN5KdqPajkgqZBhwGAEUXvtAJdxZQC78haBX'
    . 'qN9eOGlMNFfDcJivSvrDWyV1FMiQuqIC49P8WafpM/VvQp9Kd6teSF1/baiTf7et1Zq84KzU8ycXmaCnN1GWzfXBSBRv8otYuu/DRVQCDhvRPsf7YfQlHBrQ'
    . 'rC2/PFxkqxkIkaXQOJFLiqdOAvjopv1G/wC1+IstL7YFKtcQ5fxxZgnl0L5TMDPsgXmump1Y8pfVg8/6Zh7Jz1qLiw94teQD3g0/EekvHQnYRhHCRXOufHJc'
    . 'mCO2Ywxuh7DQfBGDwMFRsKvvs44Q05AM54J52b7nBG8q5sJpObPoFfnTj8O9UHdrdVfYXE2GJLeNgEG8+6NkFEyoQ9l4olWRsK54AHMttifEef5fiTDOI2C9'
    . 'e8MRvQXBcbawEbtTTt77w3m1vniZKVod0bER5NO70e4sVyxguWWbphW5Q9z1+hzM74QKaaIsy+D7Ro3tPu/LG5ROLiikPjJsS6+/MZKVZl3BXKq+33t7IBC2'
    . 'FlA75O+nqVe4pR7tS2zvOd3a5GaVgQ5jDJtUp2G3df5YMl05pjhEsPfuD0rZZ5zeQ0QlsVm2V7FlaV/RH2ZUYOb3EQzW9wp2Ce+IgnFMure83TYEBXlrSlJS'
    . 'WaRxpGDbuSL9WxXMjTh0vx52AtOKRm9lKGivcWHA5OPF1zLeQJ49f4My3hQu2bnlMUWtjxoLv0Fohkcw9XYAKcP2Czp7470BdrRfkW2wq0UN5KT9yWIAmtLr'
    . 'ffkFimHr56zs+5byxwpjBKVSAl1KbBQxnc6EvWZR6g8kuspOwU6rkJcNvc0qqHOLTZXJU5OzbOPZy3cRmAdDpzq8eP8Ad4Orwy55COzUoCx7WmEKcxu2K+4t'
    . 'AM5wxiAoiUz2UOHo9iG+71VV5kWbo8Lhtec76c7P3+a+E5EEFOZOXuGoohz0L2hTIYabUYqyyBzKe8G4rN1JlGwRxlhqFD2zwhDAsq7SdErAkQNr5qbnTuvz'
    . 'daWAeh4ESEwcpUtAgoW9JfN40Sik7HnO7mH9d1nt5JZYRHqzy4Yw0CEgpbEy8KM8qmClNcgB0V1fEg0UZFBpyI3HH5lYN+czcfZyUanO5ha+nvIyievpTQRn'
    . '3JxrflLocvVWXKGBO5HWuuQ9sAdm3zXJw0oFHtF/6qCuwp8v2c7eEFh08VgvithEOOe8x5gAkd9MsNcbiZRt9ZlczhV3YCBIGzf9PcFCEEOFnerNtgi2ay3P'
    . 'DP8A6kJ3fwE2PyWEq/FoDQbzwsu3uNCRDDOcffccD6PPc8dPMj+Q/wBL/gJAOn54SU3HMgZr7zjaJOds1/6B3KsZD6OF8h1WWENBAH104xxQA4w/rlu2oJOn'
    . 'yMTyyyn+ZaEpOCh/UE5lYiZoWMwqqo54yyes9MIZX5JOvRCN9ujWW07tYAPKxYjsScw764w/xIGjTiDNz9E83w/5kQ7uHGW+Nn+qVdGcNxwYst4bLNcJGCWm'
    . 'LSJ6GnRffIHFvEGfDUPw17flmPHzCAQ05oMY445fbiVjrPPfvv8AOsNAXNPyg2QNw9N/oaiQ88e6AFJN9td5449JgG8VVmO7CW3DeB2eh9AANJE40563636D'
    . '4Lf3PzHH766S72/qTQWqUVc/StU2bGWGP3zipFMxp3wl17BifVZTZf8Awh5Mw0hCXRIQHcuQ3OOwm3Kz03DEy2auZmyv7W9/iw8+07Z7GwvaLA5ALw0aYRTL'
    . 'mmiOlI8/r8Jutfe/qgIl/QXC9Xywso1xxqKm+fLGccua2TOEOus8lp1611dEYFumzjfstyXRbRX9NeGcWOBzEMMKe/ujWgqOZ0NtDUk+Qvl6Vz+PHZHEQk0t'
    . 'Pf7z6N0IbSHLLLDHRHC8oQT4aahizxTXcWXDrEAJYkXJ19Hk44Hh4cIpiSKF+rwsKo6qqFfXOTtrvXeBYfUIMcWFBbScQURYEBCMwgsvcQtzTq59mMUAhzDP'
    . 'OvPB/tvw8sxz3PNfhgvP1Z4Q1/21OBZHvUrn+vxhlv8A/wCCCG/7xvOCLCCCaCOCDDCCDCAASjGCTJt/CCCCSCDDb7DBH/8A/ffZfvvoQT0BgygPLZQH3Hss'
    . 'soCDy/8Aq0p60f5FiAtcYw4MAxaj4zd5ggBfnoj0rH+/b1gRXuneMNtf/wD95N+++lFNBBDmie/DTWc8eSiCCCCCCCCCCCCSiwQiiSCiCgTSRCSzSjSSyySS'
    . 'fpw+DbTX/DTCXzrjP7/9F8++o+48DLDDBqjDSf8Agkgggggxywwwwwgwwwwgywwwzzyxwwzzywx353y3z088wzx73/y3/wAM9v8A/v8A+QdPvTfPIP8A2KKL'
    . '3/8A9+CCABc88/j+/wDPPIvPvvPvvvvPPgvvvvonvvvv/wCN/wD/AP8A7798MMN/9/7776IKMN/33z6ML/8A/8QAKhEBAQEAAQMDBAIDAQEBAQAAAQARIRAx'
    . 'YSBBUXGRofAw0UCBwbHxYFD/2gAIAQMBAT8Q9C5zLrvoDeLB6g3+MtTj/wDk9pJ2lPQ6H8D3iyToG8Fh6g/jG2Z0TZ9QhnqzZM9AuH+HuTVPQYehHXPQ9rJJ'
    . 'LN4PWD+M67HMnUwbadrOns6DoGoMs6JnUeU/COEfLozLu/jUJ+NstvQhjoWbBnXLtNklmwB6HoRx/GN6b0C2s6mViXJdjt6C6b0eW9oMht656Xn+Hb2C3ej0'
    . 'bb0GIgjrnoyzbLOuWdAz0nreSyeYM6pnQ9+muo5ajEuxatl3oYuUadujVrP8Tideg30kNg9WWdM6J0yzpkHpyyE9rwSixsepD56ros5mX2W/GX4z8T7xqcxx'
    . 'Bgy3TcWFgYC9p8rt4lI5m0avF2cxXhsfG+8PvLfjfXrlnoMssl6i0gzoW9Qss/gyPRkFjNysO1j7TIftfASu0sHOkQn+Nhu3eAO3UsztIPDAHaze8+rGZ4WB'
    . 'rD2yWhffpH7JMlk+pmzD1b1c4cfLZMEbxo+FeNeNeNeNeNeFeLeFcvZKJ0uyuy9hK8RnfoZeZHZMICTCY9iT9l4V4l4l4l4F4En7Lw7wYbjUuzddc4WnGnn3'
    . 'm3n3nyPvvJvLvPvOvOvOhvd0IyLDm+Il90J2y/aDF+ZucXuZaO68i8m828282PkR2NXkXmSHuu+UIvlz8e/oDXhzMns38yr3nMFYfE5NS+vrVcQ5zo6tze9j'
    . 'CcBN5WRLYYMEhj/Ejqy/1hMh9uQdov8AUeQGDj0bbbbb02D2SxUd5VxO3PvYW0wmpeibH5676SNAuXKdoPT21Pj3+suHAcPRY/OPoR7HvZZPqxncijMcxEX1'
    . 'JM4sssst2QGB3uXe7wIkzJdJd6DCXuQxWZZZZZZ6GE9yEb2TX3IERD29G22229eTa5Cs8oRI9pbhPOg9A24dh02G2Ifc34kS622iMjHZP56Bwdh6F+ZeIyRz'
    . 'yjEvD49nzJl5Oz8xnn34CByWObOezzZZZZ7S87i79QgcnmSXJ19CRiijpZZZZZ0ep3vxb9z6dG23pttttsRyTDXtIrYA4misMkvxO+8TEPHN7pcLbYgV+17r'
    . 'E8d7vgZGfL+J2TQYSPvfjvQvzLus/QEyf6pIGHtZs59m4TSwj6WWWXNrG+Z3vYTJJhlBtu1hvaPig5HTM+YJsmeG2WWWdHqd78W/U+nR6LbbLbbbd0NIW0cA'
    . 'LnJCLlm7oP2kSfEFYwWzDnqNrh+JQcNi/An5iachOPe3WKb98vx3oT+/0AUj6LZ8WwGhz/UHRqePELaIcsvsHtZZJA5xFDbThly3YNeLFPsAhCA67XZIxLsT'
    . '2ZZZ6/x79D6dWei+ghWdrgErNZVzk7Iy2M4ESSQ2IYu09Fz02IGXvIPavGrLvx8y73hSiIe1+G9C/J6EXhwvAwnIwWIlDx/L56ZZZKHC0lGHXOi9lhuvWz2L'
    . 'nbCdGFLBz0WSQlhH7Yb6vw79j6dHoz6lMF8siS+0w1snDcu8sH2t6ZMdMsl1c3oMXxcdmbz/AHWpPK+Trp+O9Dvfk9UjpAYP73fqxBZ0bhcxuy97HTHyM/PE'
    . 'k2nc2PthntY9yPnFelbNew5j0Pr0fR+HftfSeq+nc6X4ScxyvoNs9uUfNg92QBssPE/DeG4CcGdGXPUjog8Md3H2gDg6/hvTun9/qEQQdMi4LQu3QDh3Yvcu'
    . '4ZdjL44nFqiFd2Ge95Z+9A+c9O+bxkkz8Ej77YP/ANwe/E9X9if6vHRmZ64S7bZrLzsvEZy94LXtcbduLAwRjIR7i7BDyqcLo8bbOxB6ER6V9t6HeHP56BEE'
    . 'EEGxjo3ZPeGkhAEVhfOkmjZHutkjhZeIr3u9cwjSw49BoIcZ035kTFuVuDu3dinxe1HwvE9PxL9L6dHo9cvQsdLZGdXGTZF3SCW8YxYwc4lTtTYie2bhz1BE'
    . 'R1/AehfkdCERF73Rm+EGUtOlAlOjLnVIbG3sS4yiBLo2TsfYdEN4tuUdcpEmDPPeSZ6fidCZnquS71I5it7o80cGHQIvZIdhkbPvPtE4n2S72FsvQt6ERHX8'
    . 'B6/ndCIiG2dGYJLizchuOdiZ4jtTl3IgtghsPD2vnAkOzcol8+u0ojMyWXkl+SM6jSZmZ6fhX7X0mZ6rD0ERNe0yQtOZ4tmAaIBy6HR4WVM/TXJ9CzodCOv4'
    . 'D1/O6ERaF3J6Nj2n9rvzKc7KtpZAeYRl0lIo6z4mXU3FrYQXDoF2bszE7xezo3sGw9pnp7y4PF+19JmZ6d3pI4ggIcdGxh2OIcPi9gYeOYbhe0s1GWL6uzqd'
    . 'DoPsPX8qIiwiOt9Sa5QXF5SFj2jLPtO+xOveBGEYH3sPm3DEDDdkNlP3Iw7wlgh7C+a3HQrtHuJzHoxfhf1ftfSZ6PQ8+pclxNyQaExqVvF3+TPtBGHMLTbZ'
    . 'jzK3qO3qdDp+O9fzoiI7Z/Yu7yyJhOmtwRLHtblu2o6KHvdmEscniWAS4MKmAJotu6Og+OR8cw4jEMdhrs9fwP6v2vpM+gaek6cR83dmT2y4iV3sPdsrhJks'
    . 'PaVOvr7Op6Ow8PX8qIiHEBctOCQ7xhDlI5GDzbAHYtM2zdkKEfdfQkmxzGhMwIVuS272WdDh2KarDczF+B/V+19J9KaQLH3sske0uPeYZ7zQFshaE67Ttw6G'
    . 'BZrnylfMlL3eg8R33tnp/Cf+9fyoiIbOIuzC1NhdnaTpJMaxaHt0OreI0DNZhce8OZvoEfL8ShAe8CaSPsttti3J5sCZ6fif1fofTo9Mstan/l8BHctPeLYR'
    . 'Pv0PRlts2PGEMkgyWdDdhinpnQJk5ZBEx3/7Mu2f++r8J/70O89+vERe0edi5JKDHDcemkw+0CzwwGc9GZiIOLj3sxadIGMcpHzbfY4hs4TtOO1sy5AhgJnp'
    . '+B/V+h9PV2Xe49mWSM32l1e0OY7FkRHTDk4JjiXKli9I8pOZlLNg2Qic47sA7ZbnySsOh0X2n/vQ7350RHQd5DkshYPKOIyRZMOcyOzIsntO5Ce9wxHyFiCW'
    . 'R7ynDC6dGIF4Qd0eqMvwXNtqOjMWzeL9D6ehFELbohnXWvxLDZ+ftHHHUlNdpMZWaXwTmyZcZbfUkGHTU5q7Ea9j99orhz89WX2n/vTuuf1OhHRFQjOSOye0'
    . 'XJQE5YecwdBhE9rUlsudb0iYZa7uj2mG2AF7wI+0nQ1viphvQ9fwb9T6et3Cubsceli7FxyLu6LCC82SiPMu3pfQLOjn1L7b/wB6d0Pv9CGZyci7xgwWExu6'
    . 'nMIjkuejTydFu0GdBd0bcCFwiXuV3qhdS94QTvbzxL4IDUuQWxxuWR+26fe49Hr+DfsfSOmWWQk1snd6KF7T8J8b6ZRa2HwbFs1mrmMb72o8yKL5UZd4CX3L'
    . 'xWvi8yS8ZbQ0fJYdz0M8+jHa7yZl56eLm+BC4TwEE4sN2bTtYNoFkvFBuW6OiXtJCyzoQYxBwnuCCwuPwsfaVGnaHEH2xhm+j1/BuP6PaPQNEjguS5PrEl0f'
    . 'rFwdr2Mk54kDvGTntCkaMt908ocawoO0GEoHEQZcRyTpa3LQbGnNoyGDB1b8f+7su+/I6Hq3DHLYfsl97EOOJG4x3e3oN33NPVKPs6i0E1EKbN+8I8uegmQk'
    . 'c1yJ6F+DfufSO3UTZuzLxd4vNv3lE0CXMu2wbEYitzvNwpHnEOtwd7gc42NYMeYQYXB0hvDdl3Q3Zj0Y/Zuy7rh9S25kPOufw0Icne6R+vpyncZ5n4Rd9APA'
    . 'viG0UucTm1wsMmdByehfi36n0jt005gyyU2OJTTHiXAnvYIfi0suAuFz6PJmGsfPCyLO/ayDOiQQztKveOD6TtvF2XdfmWcwFl9oCz97PsQ2fEzvXBfSyWq9'
    . 'hWwx2HLMaz6AhHc6ONnoy0u9OH0b9T6R2tHIMZ1exj1G394guTGY6CXE5cu1wqNzYIDs3fNpC0XBxtWi5cQ5Uw6GHQ/a/uO0d78zpkMpNswdHhLLxAHnp9um'
    . 'wOSUusekeSI2U7Oh5yjZ0CACW9OC8X7n0jte/c9POXpDl0kCEmsi6jkhlmw9i1dmy4kHS7sThCZe6TMsfE610ZstWIU4hAAL2eDoeZTB02+gxHef3rYDKwOL'
    . 'NkDhuJZfMxkZd9Pt0zqHqMxdp0S5xHQ6OLjLi6fiX7H0hu3EIbe2WhxcneOIOkjjRKmMOGznKSNjZbVlZE7xqxRbbIAF9dw97t6PJkVBj8zl7zop+CCITBKp'
    . 'CJ+Hod5/e6ZMnahrzZLKLvtdPWdM/gxQ2haoCToWXafBDjDt+J/V+hfEQARe7HYSdji2cSEzi1CK5zwy7LC0tTNFskuWWZY9kO1t5t/MP5jUQbehAXlt3cIc'
    . 'yBzPsQE7XDNHD8Nsd5cHnpiRy8zxMkgteW44j1n8ORpgRXvMyOOma1btHR341+08XAm5ka2ExsBeIP2T/Gte70hkXkvJb9ID2jsCJPU6BaH3k/MM95Xza+bD'
    . 'oBdjE4JC9xiW044m7dPNPgYiP3JsdhAkssJpjxcMt3g/wTRhB7wZttwgXJZy9eWN+N/UftP+XYdJRjtc1k6tkdN9G9Bvb+LfQ9A1diw6FlcnSA7R6SfoaNyQ'
    . 'Fog6iWWWWWdGWWWWWWWWdAvIsMRlbU6K2wMnmCO9+N/VgH67SYSrj0c3E7mV9O22xe3Ujt022230EttqS17R7GzLCQ+0x2iXBBdi7d1y4Qbfu2/ufe8h97yn'
    . '3vKfe8x97yH3vIfe8h97yH3vIfe8T73mPveY+95j73kPveQ+95j73gfe8T73ifew9z72/k+9r5PvazlLBoSb7J8E/sn3l26feB2xkeJPe/G/qWfu9o4kJwry'
    . 'EL7dML2ZXcfteJ+14n7X1vtfW+14n7XifteB+14H7XifteJ+14n7XiftcXZ+1j4ftY+H7WPh+1n4ftY+H7XgfteJ+14H7R8D9pb2ftY+H7RLkfte4PteNl99'
    . 'u8bC/wBCYjpmNdveN7JYR1u0CB3g6a2+jem29dttmV6L6NtbVq1ahkSfmntKON+N/U8X9doNE+yPsRxPuJ3DH1hE09OerP4cLLCws6Mlkmw+4IuXuXL6L0O8'
    . 'YWB3m5EgHcazh7j2bPmj7+0GP0Dn+TOj0fWa7zeyxh7EgLgtjXacdLuX4n9R393tcO+LAkGnL3l16YNpfTrlnXLLOoWWdAs656M6ZPXNm4bT+HoS+7fYFnn+'
    . 'SDz7Ug9/r/yL/wCn/Ink27LI5sF217SrrAYM3oy7xtkkgSC0eIC5YRq54Rxszfkhtb+bgfi1lq+8IF34hE0d34kVR5X4n9dM/d9YcIEFxxHK4icEz3279rDv'
    . 'GbkzUBZ8wCQpm4gQFy2bG4LRj/f1hPNxXBpGO98oyb3WzNuDdnJDE3OP/Zx1bcAeS5D3OG72X2Xr+fPP9EroTnFjGSdx95XgD2h1YeZR2hcmxkA4uSAnNmcQ'
    . 'lgTwb3sQB22dnXXcWNrpzMJ9oajm+PJYOkRm5a0d24O/A6YPwf8AsMFwF27yDvJvyrMIcHa2GEfOxYvErgyTgtXNrIhyfjKb4YdgcS2U3mH3gzJx2lJlsjhr'
    . 'bgTsMIG2cXFlOVyF74r8fFhLC72wV+P79DWfVJ7xRsSwjj9YDsPHo30bb/jd9xX+rl9C/Q+k9T6f+w4u8jrh8Tu5v1gAw65/Fn82ehcv9f8Ab8N9BWfXJ9Gy'
    . '5DmIMBNuLYCbIGw6aWejL0c3IIgiOYeRCPJBAMB4hg6SBrBTYfR3l3/9X4F+t9IaiPSQGVcdrv26Mu/boyz3sjVl4Rj2uOgWFm9GSSp6t6Ll/r/t+L1V+bd5'
    . 'lltvXbxDA8Tp3lYBld9sGENmsKIqXM3pwHId7YYJd0Yay06FGauWZFkjvtpOWA7XumH8wZ1JDyDFD7F+59I64hp6ByRcpAFz7QBxYFhId4w7Xi7wCTi1gB2H'
    . 'O0pAFnGR2ywttluO9q3pvRAWmH9h/wC9Ryzu4hTLfn4u5F4rxXgvBeOFm/RkPdIe68d4bxx8ML7rX3XlT86flXmXkXmXmXmXmXmXmR8i868qPnTHklI9gMd1'
    . 'gyeyYX2ICTs2zTtCe9j5sWPm8l5LzSfvPxLxIf3tvex82Pm815Lzl4l4kP7l5rzXmvMXmLwvveFeN95+FeJ97wLyz8sn9n5hCjCnY8/76ZA/wTe7D+LU4vK6'
    . 'TzeiDHyLyLyLzrfonkvNYQL3XmXmXmeiZeV03kXkXnejbeReZcEqVwa3ZK+x5nPuTrtt7Tvd7ZCJpbcpeKPij4J+CfivBL+14l4kfHYe14rxXgvHeBeJ9rxL'
    . 'wLx3hvDeG8d4F4kfAvCn4X2n4l4Fn7SZe8Z2P7m7hzPoP034Pa7o96t61/ziaUkLKy2/22STbfUHEPzbP3ptj/S0cw+Hm/UX6C/QX6C/YX6C/QX6C/QX6i/U'
    . 'R/8ABfoL9BHufhfoJ/8Agv0F+gv0F+gv0Ef/ACX6C/UX7y/YX7C/QX7Cf/gv0F+oniPni5c78nv031hnXOm/4uWf4gQ28lp/h76F656AzpvXfU8G3l/j+7y/'
    . 'xeX+Ly/x/d5/4tPd+PQMRTlLiz70EHWcFw7YGyocXLjLFNJZc7RNntODghKW8LvDzlozdh7kAWtPtHN6Ie78Xkfi8j8Xk/i8v8Xm/iOTf4t9C+sM/wALbem2'
    . '9BnHvdoct3vbcdO/eeenm4XW3rvXbenFvRVUZ32H+rB/Bv8AK+sPTtv/AOC23+A+h/8Awb6f/8QAJxEBAQEAAwADAQEBAAIBBQAAAQARECExIEFhUTBAcaFg'
    . 'UIGRweH/2gAIAQIBAT8Qz4BrIAZPK58wv+a5ZgP/ANKNewHBb/gFkcPDafJ/zwtXhY8nvfwU9+T1bvxl1/x5H9QZDDDbEPG2HnOXdrzk9e2j/wALe2QWBHDx'
    . 'eLCx9nXF+tj7kZepRaW2w7esjGC/rPef54urz/ocC2GGGGGICR5yDXI665UDX55n/NZbAvFFjePEeRteRqMT0y7ZG37ewdcHluMtkz2w9sjOQM/yC852GGGG'
    . 'G3J+p8M4y5cSL5vf+h0uzha8rbzHk2OUH2DOoMLNs2Rjh1GZx9s3Sx/nkGf4bDKFu8Hw+x5wlX5Mvx22QWf7baWnPl/CTgdcIvkGQH3ZM+7H9YG9TLoQ7y7t'
    . 'bSezk9gT3w7cLLgXrqQdp+hk/uz+5z6+G8nwPlt0t2LYeTljLvzX4rlo3iLb7aEMJX9WF7GpNvUpv68jn+GsyJV9+Grankq9sOefPSMdzpChEslWtvB8ly3Y'
    . 'jgizhcupJb6vzvzvzvzvxvzn+d+N+N+d+d6hLdQfGE9tvODR1BhiS14n+V+N+N+d+d+d+N+N+d+N+MM9IeSCV9fOqrdu1bty5zojvN29YPqx9QYdiLU1b47t'
    . 'Wrdq1DtQiJjnBhb9sGSD2YEj5iJdROjl1IPZHBw9N4/yQ+yLSybPVkAP80RvUD7YxnGljdsHBdiG6+aXvANYWfS16ttJ9XGKVGFsXPlmtdnyGecPcTTgbC3g'
    . 'v64h/wAhpkvriGH+jmLNHXs6ggZbtpHIy8ZZdkfLDol3jct+njq8nDRsZn3dmlgl76tj4KHba8jr5D3wnAhtj4JvB5b/AIt6XuP81IW9fcIMhV3wTHUPAcLb'
    . 'J8iwn3kc7vHqWmx7wxHyfYO9cFzr5V1k4kZhY7sPDaMZKl/2A6edYsj/ABb0vUef5MwVl3Arrw2Tgy3CPeEEY5PXxAN7hfLD2+g4OQ9t4OGqCVeoU7nt6sj4'
    . 'e5C5Y+QWW5OnCAYe8DqVEg2/T8Cf5el6j4PyAxr7gbhY4KHt36IOhaPHZX0RwdfENJMb6G+k4DYYZffJwzSTss217fgkNLS1sYLziUezZnSW/A4YMdnHqHcc'
    . 'LhsaxHwb0vUef5EsTGyJZC+k70S22GXBZd+AfJ9CUWQmwa8ffJzTZgB8XyDvOFuykh+F+Evwuog1yT1Z/t+GUdz0cC985mSrrHJN6XuP8vOx5LBR1nR1afVi'
    . 'U5mCP7TeeQ3v5IPtiAPOfvk/z9Z7JdA+F43U3xvWkfZdGXexk8lZ5flAMZZ1BDLeQ5WDIzKs4J8vTe44f8BsHVkhg+rVI7kHbZ82c56t/LCTozxyI23bP8nk'
    . '/wA3ZvHQWWjds7LwgjuLxwOtq4YmkrnrHthrPIN2YdQjWDvy+Xpe44f8EtCDCeyN9wO2aWk7pfqQLPSDoj3BJhzn+Lyv82A1tDLBt9wpD6LxAzSA8N2FesrZ'
    . '2Qwvsx6vDu7nxS+xn18fS9P+iKnFH2khePu9TaIcaYQ4W78E/wAHhvT5PxCoJaYu1fcJ3Xbpt5pAfUwmD7gYfUj0uunzcXpjJ13B6gmDgf8AH03uJ/xZXgxg'
    . 'xkchnt7kw4y2S0pomPg/4f3/AANLFhvqPugfbYwDwhjudOoJHXcady7BM4C9giZmfUX18z1C9X18+Zb8G9L1HxPllzOSTXUNtn9sWiK/HAXdbmF9j/X+8PxM'
    . '1ywawEKzdghdr7tLQut3l4fUzDcFupKHl7mIw7Bn8nbNkOzKcGGzH3jYsS7DPrjh4Pcf5gMbsR6kweAXyx8YO9lIRmCOjMuyMM+T835m5C1d84gHfYLiW5Nr'
    . '7u044BPkUw93hOz+CajTJvUSE/m0byx4+XXz6veikHxxLmYjlvKHDxeo+J8zt3gthzsv6jUkGWq8HRlnzfm+/EePEXdYt2H9SguR37B+oJt9YYZKWGG2xifW'
    . 'Z37WEOkRvYX7nC9llvH1dup6VliFtnl84vcefBiQfBJzE0yZDzNbtwaMMLeUzlm958s+I8MXvWWdRr7DP74CzgL7t/YHi73JNGaQRnw9LrGt1k0e3YD2CiR6'
    . 'chN3ULoxlnDYN5aLHDxeo+CTy3j9y04SsFls+19DfmPgC6Eu+MnrjqxhrOXlo/L7+I8ZBPwl6JK7HYeuC2SQg0kJHt7YMQBbt5blkyLI55apHcKGePoZyxpr'
    . '7C63eWM0gQzyABdVHqeXzi9fHNsXSOmMcJiHJd49r3nAMJDku2TDHV+YcT3vOlsCEtH4ff8AhPbL1amRzq8ZPqJnUb208Q77HacMPdv6cvyhkRp6X6vuH9//'
    . 'AJPD6Ta2uHTmTZ1IVVmxyD5A9r1HnLdkf3y4+GQbpw62Loxq2G9/CFuWZk9cYWHlr4kc58LIPbrDuR3Lpm8aL+S99TSETrHPYf5eWree2y/k3s6sdizgSySN'
    . 'mxjqhfZP2WGfg3pwPjhwrHx0EkeNu8aMg6liVdWDneBSDs5w+LH3y/CD3dT9WHId9QvTI/Rnsgk+r0l9t2X0OMPqb30Hxs76r7yPDFOxv27jKTztP6CZ9A38'
    . 'xf7E11+7VPi9OB8G3+QLDZx7H7sX/lA/t+l5iC4Mj0TXHlhfdm43qP8AGU/sLxn+0n6bT4wH3D8ZORmMHwb7cpxAaxHUR2b/ACRhu8sPS2W5IhJ8L9JL3Lys'
    . 'YW3edk328BnIL6oyEtIEr06RP4W9PA+D5PqE8m8IY2X9Q32zON2QvO7b0s+76MhGbBLMW2XTrIm7Ze9grn3G82IheXx+/wARAAi0wCEeSvrG9giDZ5p8O2iK'
    . 'xhlCLYLbtg5ZqvLW42vqRNyBIZHpB1g72cN6eB8F6sp+i/kvFaeARw7XaWdXT5A6brBgfbT3AHqnw4XZCNePRi22kx3kCWnfwfbldzzjbbbYjw+98XuJ3oye'
    . 'Qllki+L7H4o7N+9tO77aT6v/ABbCydkTek97HChbbB1LkG5nB2LHlqX9PBjacMp0dJGGwHapn9GN3+v/AN25bacKWBawZ0S0kOQ9HI5z3a1Ii/AYWCU6R7I8'
    . '+JC4Ju8x9TevkRj4OJm8uB4zjbLbIm9M/cS5eu8j1J4cCXNvUdQQZwwMXf3BDjiaGsY/6t065ZqfydksB8hQd9uvdsjUs5sBg3iJWzjxztTbfmR8DHC6LPge'
    . 'xM9IgE87wnTKMknsfwumyTOWvDek/fDy6qG9F0gmum9MWkOkMvZcnMQdLb2CGXpWs+wAD6tlPu7nftodH6y6bGe9+5Z0z5vbLqQ0+othPW+/mYy61wePJw7A'
    . 'iIb2Ef1CEfOAzX5HJwzB8CqpG3eSWG0sYX1ek/d9pIdeTO3sSVowGlsQLpHtvfVp92lgtHgvYdWPSfqdW1fxGu0j6C9J0t41YMiHdozxtnvA7m8MHSLTrk4b'
    . 'A2xCkGxDlp5HMfIkjn74PgqUj7scjw29jHfU+Xtdf/BLrtjH92Ptd+1b9RPuydyy+zgbBLtCCCGPUSJ7hA/Vk6n+d+E15GtHf2IksHoJvF09unliRFo8lV2t'
    . 'nBkzwmOrN3Pxz5ffyDBurCC7tPTHCw4+N/V7X/pT7Dxhb7Fkx9lp+pgnhY/Ur+W7TBeRebx/vLsHh50+8h/cxPytPq/HibNPtJ3DKJa8NWGGLhhraBxgibEW'
    . 'jA7ibLPgc5/g+QHKLM6sjdmQsp9ns4Hn/inthQoXB3aXcPJ8n34J3/i89SexV1n2GQcHtwxfrhrAONiTvAf8A/0A+yHcBgcYWrHUtt6x3/xWuHaHdGMUZ/if'
    . 'Y5ff8XnMMga331Gxs77PtyHFQsXoEF9QDw4sP+OAAD2npKtOEcYYwdcRGId7/wBCQl8SMZtQpY/x/wDtybPI23httstvAA6kVri36ssHyXoQf2U7Mwr55zll'
    . 'nGc4WHOcZZYWFhZZJOHSGXeH/wCC26wl0SENCNllllllnGWWFlllhYWWWWWWFllhZxlkLL2lzL6nolZTTQbamP8A0rGtjNh00kjk984OB70/LPF9HAbbMfgH'
    . 'xOVy23ned+K5e/HBl0HKvrgzvY1O7ecT5OMPc78lrG5wbw/pZkRqxPaPpdGeN6RxvW+xv43bvLmYDxnWrTqHSPL2n7vEcD/MoI1Y8n+Jec23dKjCNWJuz/F0'
    . 'x97fyFWxxlxy77sy7euOvFoMh7ZnpxPU/A9SaZB2k8WkmPtko8jXbYjFu7mPBze7En1DfeBi+yd8MS/Ep7hvDMnMkNmzEZhkeXtemfLxfZCCe7RssszcUJG3'
    . 'WxaGQtl7H9QCH7kR27hJmPWR1f0sSb3xHWSbEmJhHs/AfeAHcmE7/wC98vDe16ZdRJslgwZ/0s/E9n7+CzP8tt+O2T1DBs9cHGwL/g+Xi9r7XiPiKURa9ssb'
    . 'GTOcdyxt4epEsbHyerGTOMsfZJWb8T2/vwOj8i0h6ttP5CDeui3Xu0HZwlGAsfy7XUTdZDP4Trk6+7P8s/z4rC8XtfafIeud4Hbh/sttWoR1KbUYlXZaey7V'
    . 'tnkpvsl3u3OoU6hBbvbKTPidvGWTGCHOmxaW22lpYsWLFixaWlixYsWLFmzZg2bNmzZs2bMmXViBrt6jsuy23nbbS0sWLFpbztpbbbbbaWlixYtLEixY4Krk'
    . 'MI95waX0zpsWFhYWLFixYsWLCwsLFizYsWLFixYsWLFixYsWLEibsLJkNtxtGwsss5ywsWOGfHLCws+GFhYWFlhYsWLF0S71fc/A5h43637363636X6X6X7c'
    . 'X6X7X7X7X7X7X7X7X7X7X737373737363737373736373737wn1h5OpcL+X/AIWfln5Z+WP8s/LPyx/lj/LH+WP8sf5Y/wAv/tZ+Wfln5Z+Wfln5Y/yx/lj/'
    . 'AC1/LX8sf5a/lr+WrX8tfy1/Lb9Rn3gON+Of82/9UPTpnXxz/iznPhnxfkGt+C/Bflvy34Jw8cm+VwcDfkR78AmYOEq4wPu/vbudQWMe2CLUrJFll5J1YkSP'
    . '0y4GZ/7tkeBTxfnvz35789+eTHD/AGPnnxbf+E68nuFPJd948vfbXjWHODSFDPhkc5xryAAPIHE/92355/yh8X/4Jn+j/wDAz4//xAAqEAEAAgEDAwIHAQEB'
    . 'AQAAAAABABEhMUFREGFxgZEgobHB0fDx4TBAUP/aAAgBAQABPxCVLjL630Cd0MvqTeV0YQrNV0Ii256X1I/CShjWOt8/Edb+BhH/AMl9CX8BCXHrcvqw/wCD'
    . '8Vy/ieh1vqdHqR+J0+C5t8Fy+j1CuNY7lamkZf8Ak/Ax/wCNi9jX4D4L6Bc+kdnVDXpXW/iWlxbej/0f+GshJX8BmOJRtA7tr+UsC7wNvXAiOnPcFqnqeFe0'
    . 'vGOpN5XW/huX0fgv/qy/gvqy+l/C9DpcPgqPQh1qBK+E6adHpfwaRpCNF9oDQVHqf8ah0f8AjVDLMA0mpGPW+lQbXXY5js6up1PgqVFpFt/4VKj0X4H4b+GD'
    . 'r4AjTAWQ7B9YHrLUwlnurld1lHKwgIAQRHcYtlJHFXlHes26K6+I+ClQWgavW+p0Ue5KhRjbfMUZm4cinJpiOvS+jL+Cof8AGumozMZMabBsDtNfv82oGvn4'
    . 'WbfGfGf9dvh06o5whHeCvhIdb+G+tTVMvBGHwPSpdv8ACHSvh3gVl3o5islr1OhN/hqOCXMP+BGPQ+B6bdD66XKffoHeW2DdBGHW5rSp0Zb3Ko9DzEp0x8Hz'
    . 'lUYIvkr8ia1S1Q/DcZo/2p0o69al9c69Ll9AkLVQMq9obaWgA+qESF7dbl9Xd+g/Uhuidp8G3/I+A6H/AC26bTboRhliuVogT8wIGPhJfS5crqfAHA45jYYv'
    . 'mxj8VTIaHzjp8N9KzBSLWj7sYKq9K/4EZ3l3U/7bdQukLeNhl8Rul6LUsUOG+OTxL8M0aj+30NBnSBys+IX7uT6Xcsrart6YpjmJjgCnV4YgtBvAh30uprAc'
    . 'MvI/AYd8g+nTeUvcwzNS9L7RfIQsTaJsYxsZ8D82RbOa9e5s2aEMMblS4WsUUxmPR/dhfp4h6ONfgYXSHe5V6S7hpYTWHTW8Sm4tu8qoQAFFIgpqDosCQY+1'
    . 'GgITODzlS+g0xxcprsQSK1b0mAOL0Wadgp4CLMUJpUyA0B78xnVrMhtH0E3xCogGkTI8S4RgyQe/AT3/ABn4gDrByFwlaHXiDzCJChLUW58kpC2Gqpenkguj'
    . 'mLM0RDVWWDBUTGhLGyMeLBqjQe8ROVKBNBh5gzl06oRypIMwIFKghZ1pW3b4D4X/AInWuoXprFc4doAxr0C2BR0rpv8ADcIzb4AzZQGq6E2cu77R/e/Rj1ro'
    . 'EsoaygBt8BHpsjrDI0aWH5jJLXodD4CPQ16VY+A+DSXFj1I/FRXoyptrXekZZjJTRFIv6YUESq9giAiwVUe+Ca00BQ4yKPSW13YPQURXvFZ8414YqB72spYf'
    . 'F2i1a7sYJXBogA2AlSa2oJinVpD2zK6mzhYDw+nRGlNYK2ogDPZzTwEf20L0lBW1mfWHWigttWc9y/eZfxExtvuj6S8HKPdCfaHD9cQIYomw0O0a50jD3upg'
    . 'rYKtw7SjjRbjQSoCrwDc+2KfiVZOOzy7uPVkKxexpLMlmVngzKCKtVyyjCIca7nI0ntLQyTRihfF+sBmUiCRpci2r7S9gEyVcluqvmByLZuw+hSzUYEtDFcs'
    . 'q7SzZzxE6pqpXqQjFRKgox94WmQY77Ykrvb6SsxYCEtGrFhmAMon69+8NdClULCO2BvvAd1a9XJeIWDFmQ7XmPZ4U95LzFdZLKwaGgBCOiYNWDSxZRHtV92d'
    . 'jkmjqAHQsOhhQAUlMfVMM1ugMq1UvxmgLEoeauu8UDLRYBVsZhq8I8H8GvjOj8G3xbdQXSM5VdoAxiPQFwQKKOu/V6MPhJU5y8NZ2xsbEfjrrlHV9JdfEG0C'
    . 'oTYPuiIq11+I6nwUFR+A+AjH/kSyMpNPcalRGzLdvRUK1VsIuFzorvOpntLxmQyd3R8oOIMBQehUrDPJH1mEYT8g2ioo9wPolf58v3mpekg8vBAWaeUxKWpW'
    . 'VY2A0Nct/BsZRp4Pp0VNHFlxKeCN0vFjjamVpuO5wkFppghe60A3WOR3rxnfkwzl4GxuFx9DyooWfnMNYxdD1EEMuytCot2t96lM9jxwdN9JhKwqVXQJGx+E'
    . 'UFwFvMvK1a3ClO60ZK7wuwN9YsQpQ5VysRpBv9sqNNjVtCIfL2Awg+okPcbCN4fyZmLD1OF0mjTkgGp7c8r1s4XthmojCArgGB3IaecmtoDmnUeJeiCqxTVe'
    . 'owcwr1VTWTBPduVald9n+OKeSKIj13oL9x9oDEwZ6CYeyREX71/eXaUkMb6+ffTabj6v5YH8d0DdgMr2jcWA1V4F4RM4mDNB+usDmcDEvKrAB7wUu2Ah2RyP'
    . 'aDkVWinYDK9oVpWle1ZinjUgyBsMnYDWZSZ33QFregHxn/Wl0iOXEHR0YwtiCjv1qVKldH4iXWdCVcO/Sow6MOldCWttD4LhCaZ+UPGjWr2/1G1Vcuv/AAOt'
    . 'RlBRrHWbQ+ElTSL8T0r4PWP2vDRej2AZazkgZVpA+AMEZLAWpQEb49kLO6+QtjzyB82FfKIVKq0WdaLoijD4ALjYCB4YqfDFgq6XQaXm2+GAj9h/uoj8pfE5'
    . 'qxx/4O0fgFHyD6dBYkKT6sBqSdQUJrgeZfa1n6OUaiILlHXmgi+5WR2imL6VsXcCyqwcwxpjxGWNiySg0g3rD6QUoWmmcifJs0hnZXSh2M6RNssXzHb6FS0H'
    . 'pdhEu5yqbQw8SngBc9A0HW/OBbpG51KLk0Izeu9CGY1zUIbOzELliYJWOuCx5uNFy3I8tgfNXDI/SXA9kU9Ki4a34BSpohaGq1tcL+hS0tGfRmoeNq9lXyms'
    . '/wDE2U7Da9UDS4lp6htV1uXLYRHYCryJn0hY6Ppqk+4w+iwhjxaC+5LtM3TTQH23jgAcS0vQe9ICoHEiqXXzPZd4i4RKwAttwXY04xcQApeCytN1oEISowO5'
    . 'V2lWmm9xtyCaKoNbJVJyRFDKgbAbTS1rtEqhnLq3O8YMa64mFCDFBpL3gBoF8hHOufMoNAPB8D1P+b0ZxpMwZefhzeJWW6ypXwV1rq9DvB3XPEdCEerCHWoN'
    . 't4FFGnwXCftwTJe77CZ+IJUqHwAO8bvP/Jf+B8Q7Ujv0z8x6TS7OcC1fALL2YJ0W6a3rsO+sG+O0K8d4AvdJ1K5c0G7K8oFXJumkdqfLHWupRHBQnoxx8vqg'
    . 'zyBytPdiJMhsSxOyMwKWwNCAy0L0uNDUSWWrhgnD1JfQfToQsRNSYVoige9zLGcuF5Cr9Z4wdDqWK4Ey60s+oTGHMwH9OYxEtCD8xhWVyuVd4xp27MZ3Hdgl'
    . 'cXZzimMXLF7YW0C4umKKi9XHc7OIaaDrXuQ+UFXkpAPfPzRT6kLU6q7veFoo3eSE3wu8dIwiMvrYeiRF9Wd/KssroJ0bQLREyMHjYEm7oEX0IMNXIh6GXvDo'
    . 'X9CQtV7q1tC2EKmR/oU0NVtf1bXWJfaFmiaZtBja97cxzZY0BuG5uMA6ll64t6ml5u77xi4UXQ2DYbEtzmQ8NQmTUdfSEolB3YfMxRg2pzHSqrVbV5f+DD/g'
    . 'R6guDMpzj2hjTTrv0B2la3WV02+FjHq9BwMsW24dD4jowLxvPIfCRQ10mQr6tYVXXfodCV1OiBe8VW34D4l/7eIwooS0G4R2FtPdN5STlESWS+XR0sdmHNtG'
    . 'CGyZNjGrcYdrjUjpA/KDYxSJwjUIQdYnFHUqMRwtG0+LcwNyC5fxunPVcvjXpQuG+eHyD6dGX8J8GZcqEvqNwm1bdfWMvpXSowc0Wz3xcErZAFqtaVm4ZLI6'
    . '9b+N+I+E6s84OYeJr8DLhKcvpE6VK6V8D0ejNi3Q+E6vVlOXXpcvqoGWjmOqMfXPTpv8J0PgQL3iq5+E+Ff8T/g95cr1mYLiaC10XcYo0ywWCqPuD2g3Liw2'
    . 'xF9v1IG/Mjmzl5ldDWL9DdB9g+nTMDLaEwtX0n9t+OqzWpD5U/tp2/0mEZdzpmMaFTWIbuNu8A2kGlRpM0l51pqoPGScI4DNut01RpZCC2E2xY9sjNx1b/I2'
    . 'WszLmJfhcgKUXe/pMEOKtfYxdRUvGDtKDp4TaDzUvx2btAoeaW2iO2RlS+RD5TIaEtDzWa40dobIImZbBVqIbpe9M8zNPc9IrCvNrsWys0sSmqz8mo94uuQu'
    . 'XUugUc476S2TUwNHJQ7XPMvEBKBfE/ls/hyzR/VDuXnBvzpwN6vxEsJrxIUZiPU+LbqZm8swwVUuX0uL0zWnwvR6V1ei1naaA0+I+C49CXtunxAF3LWdD4zo'
    . 'QhN4xaMxLD4HqdFL6hQBeBrPCAlEPOZZzFd6D7w6wdEWPrpG7z0c9gGb8ctdR7addptPM7Ljf4UhyOj6asPEKC1VyrsNjYh5OsPUCre4UHBtKUtxgC1XcmIe'
    . 'p9W0vYcq0Byxzt8mqW/X4dChcuqvL+cQC+DpXuCZLLGzEs0HTR+Yk4jEe/kYAlftB20y+1pGeQNCYXPmXK2Q1kVOcCLdFNFX6XvdaZ2cbDA1eqN/csJWooGw'
    . 'l1dNGFwWYtq3atIuF1YJ39BQoBTF0aC0BmLREBwSwd6LvXEeFajekb7DnaFJ08C6PYc3mvMSpRgJlrkh3YhYDq7G9zF1dEO7W0pasCYa7jtUymDwVUFAmptC'
    . 'uzY4ZWHSLBNtBsaboQRs1xKmLwGP91LeYoyNJY6lhJNijnUl8rM2SpBIB1HURd6vSFqsUwF0YRe5w0jMTF4twWCqZukzUJpgVUVeFuEDFujaURMRQsUPgX0I'
    . 'fq7LunUdznolqJYeD50gAC9uKY9jNGUtEiaFT4Ti9nAm/kD7xkm4ngt9T4bOT3h26aS4pxC0a8y5fW+t69oGnW+rHpv0YkYeEbfRxL6HUhD4s3aaaY6PTeH8'
    . 'hGq2HW/hOh1Worehr8R0WXfQa0LuECvWrt0KfQzFpYE93cmnnZ7Q6QNhuV3+AlZbOT5Jsi8E4fkctRu80uC8jh8REfXed5D9niMcfBwO9OXyRLojeJ9V9JaK'
    . 'TVf0PWNKMqn9SV6DLBtB2+HPuSa8Niryrf0jrx1AAYNBmmqnlQLaAvEVhYcntK7u77QsVobYB7xIgX+h3KfFarA7C1MVqtuPBACDsr7DVdi2Fz4Y0rz1obDz'
    . 'mXfw5sRlLKSmP2/6GNOh8vgEAq6jV3qZxEvYFQ3VzqtGexVEo4qGW8I1DZkREdEhLk9eV8gBb6iMEa1ajasKNpQaBKOCbVCjSXxiwGBrUTCjkdIoUthOlm7W'
    . 'ODYJjgua4N9YUYCQIFGQFDFgPMB46JbtRoAO9BCsWE0kzwEdXmJAlVRQ6igAazRbzUo4Om1f8Hv8JaAFTQEEGjRR6FyD2pfEANVj0ytb9CHuYw1j2ZhOXGPs'
    . '3Khfmp176S/QGQfa7Py8SiLLgZgHu4j7fdEvc7H5NSuDM1VA8b+ixsaSnviby5cuC0IDA+G+lfA9AFr/AGMm9NjodTqdKlSpUswwwUaS/gE8sRWuZt/wPguL'
    . 'F0Jv03h8CqWb6cyvxLA96gphLlIkSzFu7RfzjMdNHYvqLv7vGkf7Ag7pNCAiXfde6qELywFfaHDrRo16EdKlx9HV9YJK8ANkfNSKks3LGoPK6saXejz+TEJU'
    . 'N6sX5NGKATbhgIR3Jwrs7PyidKuhPciERF0GnR0rbol/5AtOYAA2COsMoaptnvp6SqHKGUcBof8Az9uu3wXXFSxvI9hubKGIKULo/wAReNOSKujATmjB8jzM'
    . 'qer4HsMHrELrWAL5RsNI3SiOljxZg+uhQf6QKB9hYeXMOrjqUzFRvXCj3gRb4HEd29t6eUyllmxrHKFG299AlLv0PhNY/CTeiNY6bdD4iMJXQjKrpfUxjXiY'
    . 'zSnaOt89D/Rz+pn9zP7uf1M/r5/fT+5n9RMP3EP9bP6/8T+pjf8Acz+vn9PP6Of3M/uZ/czg9xMX30/uYn+TEa9aDr4Pu4IvERovm4fiPn1kNO+MwxCDIpHZ'
    . '5mGiY4H3LEK2rdYA7ECypY0Yd+fE5AAfbMr7xAZAwgPBv5ikdSy3y2DtDY5kIHroe8FVubNXlg+csTNUCr6UIlXU0Wz9dYk2the+ssntpX88xjGjh1iheMZj'
    . 'wsAmJDJV3yr6xLlusf1xGqEqxtoz+1n9LP6Gf0Mz/cz+xn9zP7Gf2M/sZ/dz+hn9HP7mf0M/tZ/az+5n9bP7mf08Js7uEbDJ8b0IPZfdfpP6D8T+q/E/ovxP'
    . '3r7T9I+0xfefifpn2n6J9p/SThhfpX2g36Xyn7x9p/afif0n4n6l9ph/S9p/Q/if2H4h/tPxP2r7T+p/E/qPxENfcfiC+5KX2gC0Z0XFHzntDOFQt3LtHxUX'
    . 'ADgj1S5VTa2sXAnNsukdC1+OTA9g6DM9vERtjl1bu1XxH6dWBI5fuRYkRaBr4DLLyzYLn5hykptm+8TQDkS9EtnL3jdgHULD6TfVXiHWivarlK+8a8G5aKtV'
    . 'ih5GqmEm6P1sQ9nRxf4JhhfVD9I+kP2j6T9o+0/uPxP6r8Qf8j8SvPzH4n9dP6r8T+6/E/pvxKT9Z+JZKPH+U/RPt0Y/uOnH9JP1D7T+ylkocr/ETplwlSmH'
    . 'w30OozYkHUUoPLFSpqBChrZABrDvwZhzw70TmgAq4MBwxMk3ax70e9AOsQRrJDrImu7LuS7sRqWG6SVLBAXZjcOhWb3B0UjzNxp9VghZ0KSns4iKjcqw+O6K'
    . 'UhoNF6xWxpkDUe1caIujAaswu67HEOGkdz44OCKtzNTQgAcJQo8b+qGs6hAe7oHzidq6DAd/sRQGYPn1j6YR2gLy9M2gess6r9ZeE9AcPk0hAoLdGPX8IJvi'
    . 'IwuThYGw3AB4D3mSiaLZNTyRPdQwKt49yPch3IdyHci88e/M5JPLI5pHLE3mROJrE5ok2jUHPMbYIgKw1q9yPsI6WTyRw1VQh130ahMmXI49G8N3GSA/JKYc'
    . 'aFxE3WLyR70ysj5+jH3JPNHvzoA9Ps6bn3o9+JTG8vqkWNmq93PcEkywI2OW5V0Agk6LvXCFuOxBFFmEA9g9xigV/CGz1lHms2QRGQXhoMrOweEQIC/u0rmY'
    . '6+wfIaB3Zgk7VMv1WKrBtFo+XbxLdts/5feMluGqHZt5lhUXy/2pYTDwZlr2TQyWVoDc2ip2wBPCcSx+QUFpbbV7m0AApklA3O6t+IV17jiX8vEr0o7UnZel'
    . 'KxC8se7HuxV3gdJToj/hZk+x6NYF/wA3O97c7vsT9JhzxOT2ZTAjmFW6dCyasZfoi1H0nN/gwnI79bly4y824II9W2ug5hcqF4CZKt2Fr3d4pcvwVCP/AIXT'
    . 'vEukCaG42vVeIQQwHCHd0CGC6K+ZV3m8F2s+Ll9SvlLZyB5MMwzo0jtGyJo43i5uCUoTTZMHSubt95WvoLqg8BvFZkUUUc0cEfVS7ynyxHrR6xeqvQnexjfH'
    . 'aV1ZY6sWniPfuztvD4j6oDDEUqsZt/hcaLeL/wCNY6Mtl/E87y03gk93VRO1sGnssA11fmB2jZeM6Z6bwhWULk+bx9YFoTQ9tN3tHpVstjwNorzMyvhz1qV0'
    . 'zMyutdE4mehBmEFLra1i3tNuzzHWMVaH7r3YAmStT7+h3YTFZK0/lYwIA1EM5R7aokyW+Yazca5riLm3cMyMaQffGz3ePE3K2ioeV+sXJvu/0O/0mlKbbvaA'
    . 'lN93Hyitbp2g3ePJiK3T6MLWNspKosIGjIrWwM+5ftG21eNwnzJQKwADi+tvPSur8ddKlTaLLlW7EJX5S6O7aDS1N6P1+zAc3A02klsWPRZviMNlPzlT4rG/'
    . 'Yj9IcX4HwI6FzKMGqKCBW5xrMX5oIfI/lHGgchiUmv8AwqVKj0DgCvaaImI1nrwQvd7EdpNG921LlsGNAlNM1ZP6zeDYMeqIbvECgahfYnYz1jFqspab6lEF'
    . 'ZQOUZiy+0EaMkBozE1Sve3veD1h90WgX83HtMJXZvd9oKhZu5jXQg99PDKpwbPMx0ywRccxh5Gki4rP1X4YJJbHccD6y54KocgV9Y/DXXb/jXwM2qmDwaTnm'
    . 'GG/0F5I1Kgz3fwPzp6wRKECgsfge8d2VNqyjX4ahK6hKlSoHSpUqVKlQM16akIQrKDtfHf0iae7Z/p9amH1IZvfmZhnYiteYe4VVbaWlG47MhOq6OPLMdvTr'
    . 'Y7Q65ib2MdEgbDBaj2RAwzxGODbY9iNSpNKfrje13An0g2GYYaH0jFhmfgm5esG1WoX7SxXVfJC/zGog+DcEeaH2gydovzWfnAwKBdcc/HUfh3h5q0BbAkLu'
    . 'qfbWEi43aPzjl+4PtLJ2I3PtrGpJqFJ1qOEt6RxvErG75Xu/p5iISI0m8vo0OdI9F+IZlr6R/tRQEFW9gfr6x16nwUaAleRsmw8wjADQCgjK6KxJqJYwtt12'
    . 'vj8RyhDVPx1Km3SoqxU+wKsHKodljbSweDqRlmilHdguyJUBw6Dvux51bcUXy5+SIAG9Ap9UXTPvF61bvKa6wOL3lkLVKgYL7JiBn7TZ8RaJixb7Ib0WfMFt'
    . 'AeYbBbvpEvc2g94VG6vzJj2jwJuKh5i0snB+04yOEC6gPbJAQ17DFFrr6SkRzie6D5YlWjZ9kCsFaIVL3g11MERcA5fM4odFMQFahlHUlSoEqV1qV/0eygP+'
    . 'QC8J4d/kwNEGUeDW21x9bYhK3QuwwHXfodK6EqV0qBKlSpXWuiqFe5oqg2MFd8BvCaC1zv8A+140ilBuBwQdDdmdd1OAPAbxXBpZa3/kzVg3IaHe1fSOkIpR'
    . 'dA2d7JUuqpXDunEXidiXMa7YjZothqKPnDT6bpD4nmr8ssGAHYHuMsepExdr/EIiz8pcN/ZliNOcRm4pnMwTgLSp1an9H3gX1Ypbo4GUNDvmNFQ6jFvF3Ag0'
    . '4KuFFBhKlSpXSokqVKlX2ymMeDlg4iG69bb0iRvoFsooRpg8T+ZqHtEaduDKTXoMsZmO7bA+T6QkCtH93zvq9A1DhWAtBaB95c6uL6Y6oAysxYizGn8wK0gl'
    . 'BDUhghmVKzLaGvLaBesMHRZNnPmIkSnofE9DxFlpjYzW7VeGVV79QFbF9Y4VjAzOgW1OfWDqTXt2pNtGIsYDcR3zFbqRUiri3uS+QwtMmKZQVJl02ppw9Enh'
    . 'ePMXe+qH5mjQ9spgaPWIFJptG0wR9RxAUAPJ8t/WNAdF4LyFBLvC+2Y3XC2oekCnVHuo2+scKR2F2h/QAjwf7DAUy6TukujtwQ9zHTy3BZ3ixVF1yB4TaUjh'
    . '0BoyvgqVKlRlSvhZcOhhs1j1RaXx+sBzcaZpneVgpV96j9UV69DqdQlSpUCB0qVKlSuuZpzcR8oNtULn0MX3YtpkTb2QHktQnVi+b1YlIAg2n7lZf0q0DKsN'
    . 'i1y608SnoEe8kPH+xgA4zTjL8plkqQNlyz6R4rbNHp4CN4dwQfOY3oO28WabyIF4K+Yt6pDX/ZhUDiq8djWE094D02hFo9jNTRQnCTW8JvvCAVYrPHEsTvFm'
    . '+lVCMqosGsrf0CGlUFPROpJfsDmiPe4LLwNdH5IAoxVlkfDx8SSuiSpeV0D0OPLDFC2AOl9ElYh2Zt9gAkyTsp3OHudTsyXfRUOgF0r7PR6MfufdPn/160Ns'
    . 'LDu7HvBSBiasF1oLW7mH1DAC21eSzJjEMrdzjh9HOtjKwzjdVn7zl2labEIKOfO9ymqs/Pc7kUaHSCBWBjSV8B026VMODFZYret/Et2ZaIbAC/o9ImuRHyX4'
    . '7sbuWjUtTuLKgWrJwM7DvzEiVHNw2a2rWysnmBCKKKVmUOQtC4CBbb1H64jsCpt7qNHdlx9YtQXbLSIFpX2PnL9UFxvKC1Bwy2iw5SOQsNr18sJsA0wD0+88'
    . '9NJZK9YpeY4YL3SwXWcdpQLi01geuJjqSmmHvRZfI9o59pisIMqgeEgJRZt68ERzaVDpUr4qldWB0uGsXuYPe/WaPkgoj9mGEOlQh8AQJUqBKlQj1YqliUpf'
    . 'EG0XKyw7dzvp50gsIbJt71g7L0FWNA21QOJhZ9HA1OczbA7aesFvQuFJtdYdKjPQLYrF74ljQYkaBh9GMV0zU5iCKAvSH5hwsDFLPRpj1qt2x+0CpovcXBW2'
    . 'jsWxXRRxeZlQFN+Ip2Rqae/H1iOa4iiMuNWumSB7xGLFGaizVOZfqWuI2oXikt6x2kesmD0YKBxO6O4rlphzW0HUcx+HpUrHWo9CzUM0B3726HoRz0ZVzzEH'
    . 'P3ZmOt+E1s/rftFONSH7Z3gVgjdWzb1PtCoFJtxPE+RTET9Q6MqMPufdPmf16BjvKRmQ+hpCOHTi9DdG4wmhSS/1Dsxz/j7A7S85SpfE7e76wuBg6AjvM6Hg'
    . 'H3dppomDwuxLgCTldmJK6102m0qPotVAN1XAd2HeyiIjqLl4FXY3lcx14O99kzKuAq8+j3HvUqlvktTWjyQKiw8wmi9MfOMJG9TZCWqjg35mflb5KYmy+ZFc'
    . 'CzzmAns4xA9oG6pKWL9lrX5TFJACCPAr5zT/AFt7Q21V31MyuZTxLm0qVNDOUoqLA2VtAC1PeGaxVWrvzeZVlh3sqCFrWO5KWbrS1V8PkauWbgy/f3SVKlfA'
    . '/FXwkNZn5M+a/WaPkmSfpcVCBKlQJUDoEqBKlSpXQlRJvMCaeY1RdS+w59oEyWg9hw4BEwaAPkt3ZlKD2UZbW28Ee4xU4zvBCbrttPOEZF0dHr5y3s5P3lb7'
    . 'Bt7jAImRpyQmhaaU0nhgtLurfn9IEDtCT6feJ2vzoShyeWvkSxzbTGXwTOEDcQTFROJUOFYsnoGItqu7LxiUkKt7LH5Q0aBuae0Wx1OQ0lX7JhyHc8ytsB6n'
    . '+QJXSpUqJKlBL9oMy7bNLhrK9ohKicWrKX95gAR9LR9DvvC/tYaAgBAVh/A4l1tK7U1fw5hPkE/cdo9WfM/dPm/16aiAJxhLZ/r8yDcl3n0Og1p3O5/kxA2Q'
    . 'oK1XS+Du6TTYYfADj6wIEsN4fWanw1EjALVQQEtg0CzTzdA2LZjhdT6NPbGkJrtfU3AasKjoSLexxAsIi8scGOvqae6eGsvtI+fpp7SyKVskaZD9YS512xMM'
    . 'Q8xBnB5lUg9gVhFOO6U+9xF3yIlflAQTZUHxuxUgBToDsQYDH1jdXcBfvUIKI4aH3xmBCkMgFDycRYrghF5rRrllyNxUxEaqiLWDoLQqHgw8XMkE5fZhYq1Q'
    . 'rTz+ENUom3+S0saQ0uK9wePMyEqHyZrzt6yq+Gv+D8XzH7R+9+s0fJA+9e/QQ6kqBKgSoEr43ooMqgaqtBHWNv2sX0JUIk2t7cFxdM7Go8nmNALyBvPnedoy'
    . 'tFW9j0i7ADdwcMzbNl3fzjKAbxahdnRIlrRGqY6ir6e8YWdwj6w4DvC/nC8GjYqemsQTTLA+7qxhQYP1YmsDtYMfmgb6nkZpgCFoofxL40W7aVCBUDopDJVU'
    . 'Syho6asmJW6z0mXcqwjd+jE2r5DDEIB8srDRfDxfMuqAIeVld5rKlSpUSJ0DmofKF7S10KDju9purF5h5CNaKI6JyO5N4MBlgRRTh+w+sC0qqqA5YqyjOho6'
    . '/h+nQjf2uny2fuOCMepzd/unzP6whogqLxJjeVxzMXjiws1b6u3nQRvhqANprCdkCU0BYjzEsrk1W7P3bTeEv66gfODLKlSpXXSjHkltUuI3mp3dDtE7Kq4H'
    . 'Y2L5jZ1021yXuwNl9lbdWe1sDMybXkabsr4AshhNmOFtzCLXhhBXuCItlj2i/L0mwrbtLmuDjeKqfSIU03cED7gCtZgCDkPevd8oIAA0qXmItxBgEUG7xMjg'
    . 'dyAGE2XKHzuVLvTdBoxkNEaR1gt4hkBeisnztLyvesyd738zKC7LvCVLrqGnmNfEC6XgBs7MTIVFpr5O5LlbTRN+8qJKm3wv/I+/+0+a/WaPkmX7OYroHQhA'
    . 'gSpUIQlSpUSVK6VA4f8ACCF79ZlL2upQd917E0WycFZVVuo472wVFHuGicMsOKEBw0APaPFMphN4oV+s9m0C7R4ah3AOLlihStZXg2moB4al6oy3gHLHFGJb'
    . 'eU2NDUoXfwNPUw6VAoOIIGKguoHeWFAJ4mOJTuQ3oCXLs1CKJZE+zGQPZTWFNlhsDT3m1B2H2iCZOcOGahK3EOFwgpWkeZQS0s0Z2fUg0VZx8DN4x7wVbVJ5'
    . 'xBDDrGtIwFnycnJDjFYWJMfbqRlcPI7kOYWbB+h33ghD2q0ARl3Jbkb/AKzNq6eYzVoXs6x1mCds036Y+E3Rp+Sftuel1DX+jGBBY1alC17j9LhrxFUAR7mV'
    . 'L0Hbl2mKlcK5P6NbzrNGCBWVycneMsIBYjskzZqzu6uTiFQztfbbR161K66F2l9aYu0Aw3VXEJharJ4BDRngQCt6GhtiHSXU9BZh7RlyPcb/ANiWCibmZQHA'
    . '7akxcI8pFbXr2tSi7o6HoRGld+8W6+1wM8idXxFoimRtdvL8iKiwpPC7++0rqK3DNdo5QVhDDflUrgs/WsRsXgh9oPvAFGyUZqHawJBbjtFu2C6lPrz5gWGw'
    . 'Q3Vhr38kRVAOa5ePEsbPUmmN2kVgRrVjAnLeAmWyThp+95lMo/Ryen4+BldHo9XSZl/CDZz+pBj7/rNHySxXvb7xfU6BCEOlQJUNPiYyygCq0AZWGG0Bkro2'
    . 'sxcrMz43HUPpLAiwyWtWpSloDe1h7VL4e/0O000BN+bnKLe7Jp/plsyMgihkJ7+0tACw+CG66B3lmXBMy/5ErJaUBvTzzWh3hHqKwa/g7TMWQMAeWCqtKi6X'
    . 'xAOICUl+YTU008QApoUJYpmOgw6fiObuQiMbXW6/EQjp42ma8Db8RxtEbiAEDb7qmLxUx5PzDk6t3dGpUqV0YxnAQfDeUOQixNxjVVL9tWOV/pZL8YAsSDSK'
    . '1Wg7xqaKPCv16yqeoCuNS8Ee8yU8aHT5ZH+px1xCHJwf1hof2vrYWcD2gkwLE3IYXStKigyoPC2TjvxERYQv4B9YLESM1NBujclQcFixyXCZDv6A4IQAVrgj'
    . '8roXYaErpUqVGVC0I0mktI0ixNQ5O0ItkaNOgJ9e0ujYWMWrONsuIg7AO3aWQzlR1dmIwoM2ZmyXuKgK3DwwbVPrDHdeZVqwgMsyzcwHjvEKApD6j9m0aFbY'
    . 'D5ffdhIHBR4ODg8SkV8sQEB5TREdw2MQQya5gdFBwdDhjMrg68SoD+RNToyhLHRRMllQ7IrVeeYLrvGu+iQVre0w6xsLrAC6djsxyxg03yqiP1ZG/om0qPSu'
    . 'iR+B6V8Jyd/1hz/tc0fMP6O8V1OhCHQ6BK6VKldWJQYKMXADIJTemZXBNkjuzFmxEDuxfcpy4+g8EIdMaFsTaIPVGFbmZm6ibNa+8ClPB28RusUe28NtD0gP'
    . 'CKSkhv3hFg7C5bgWXD/IDzTQwHsbsYTdW3Hr+z1lKCYK0oDgNiDAPoxK+gNlqH5J3m19kCcSudIkDQ5gqG7KqCmtAygVGMc7RG3sxLTWD4OfEbXL6CPUUuvu'
    . 'agWuWnghUDYXv8J6JNIRimw6u1+0qBLKK2Or5/DeMXVsnC9+3aWp8BAVCB6r9uvy6fpO3wEx/d1jy/pfUxBABfP8j2ioVtcvHZmiVKicxKehlXARk6jn9NOt'
    . 'fAkEfEu000nkjJqYBtXQfd2gkDBwCa1oDy5l7llGFd+73lGCYho7/mbaugNYS6nbGkwrIG5mKyHkbyqKohXAIgJqXRW8RwATIBfK/aVz+q3TwrL6QFNc7nyD'
    . 'q92ZN8kVKaocFsqqr5WPaDhTcEVtiMbYRff3i7KxnVHpM1bhRekputKgVo/4GDDcMkwgMuJZUwhvk+sNQutXfaVPbZ4YyTHzL0P9hp8SkULpoHdgCB3g+vSu'
    . 'm8r4lRd/1j/e3mj5mH6GeghCEIQ6HUldX4FfGie1aBpyGtQBAmApjejWVS7YX9tCJdUi0PYd0cx4YVjpvvzr5joucaqgFdRvhiqBXCCWYUGjRDmLjfBD2rHG'
    . 'IUou1rx2DEo6LXJ6kphvKBggPfLAyy/fSAVTekRWAek7J7TkCa8bTWAqpa2YiatZEo8N7QFlaQXDa5hSaypjJJ7LMg7HP2YogQq23bmKaAPSHwMqbxjLZ9HQ'
    . 'bjB1AYVy9+3fpdQKm83msS3GYdX8d5cgbQ0Gwdo9Pk8tZ+1HTPVft8z99z8A02YZX38a5PDCgA+0kyMN+JZvFAtaJfFFv2y/w7gb+Zev/BJqiiWtadHuVElK'
    . 'gcmxWsSq1bRkHCENl43ohPCesVjt+Ig6EePxLN0C15wwSqrE7YGyruw8PqVtXYId141T0jBVu/8AqOBCbH7wUzecmAFCcaC2CCLrSVG2keZHggbQgYexGpmr'
    . 'y8UtQ5A/LNBYfdLr4t9mEDSEGW28MunqcedpsAaDy0xkrZr4Ho4m0A8wYAQpZXX8Rm0Ar3YqPR6sqPX5z9Z++5nz01v6XD1CB0IQIHQh8DK63OWinhP2jZot'
    . 'qZV5zxK+Zc07GWQ45pPpKELWrIj0xviNlG3jWJMK/Kb62w1tAsAPBAhocSHpDnYJQRiBbnb7wArHdYClBxDFUoukarRLaQIC0CUgziaiQVSWocTIc6d6KgYs'
    . 'A0aoweScqpXvHCxr6NoU7sILMz6vUiRInTeM3VSDr2eZjn9IW/xBgOsWyba5m/MAidXEjutAZR/M3gALp2OCadR7efu+DpfU/v8AMwH9r+EwxW2jNBJxASiu'
    . 'XNgdrRFa5lwOtSpXVFSmn6RrEvfyACj6wBuXArgjWs7W8uxL40ZjVnmWN3eftK90V3mjhp0laWxZ4gfGNXQOX8RxHxYgW32mvaKGShd/KbfQiqDQBhd6KnyS'
    . 'AukbKPrD1DdKg+ce5exTYOw01osqIkYheiI/SACsytyhtcEBEhOUNXx3itsl0H3lc2LRM3zgtYF0P9o89Jug+8NkHXa5RVu+IVq6PVH+S69xENTeaF1JkshE'
    . 'p1uMvBcALgtUd/7C3XfPV6tU3MXu9PzNHMsotaaPD0+8ej1Y/B80+s0f7XNPzD+pvCQgQhKhCEOgfEwO0G7VHR5YnJo/K4nedNI1re0R2KY22c+saxNM5VGA'
    . 'NNDEFANHQ5ZVKR0prHJeKVFAWtwAO7tBl35AfF27sfAOPsiFGBofcJhDGoY+gE4Aa1B+c3cdM4EaLSmnELC5YNiUHkVPBcKrIiUQIetiLTKrsAKrpG9baCDy'
    . 'aq4XWF+yeL9kHhZ/ZmNXABb8MDFbHT0gNG6yRi3omuMsyRb4+UXW3mfLggNdniYYCg+1kN/G+YZv4WMejGMYtvvwEEBzT9o6okrFH0JZl+99UclM3uiPX5XP'
    . '3fB8BPBB+TM2/a/gOhDzDodCV1261K3TBr4lRFabcYA/mYG9GpYFF+1pHBF3zaCFh4tm2XxLXH62gF67x2qLjVyp+n+wZIYZd769201yOO5RbU6qurLRQNm3'
    . 'LLaq3iHdVwwDT8nzEFVMTaKlbT/IpLBFZyi4AXuhDlKl3Bqs0vIPvBSK1anAC7CWrXSKYJrgdgDSUAye+PYgO3oU+jOPSYIfko+lzAjIGDwXiJ4jWp4nZ2fe'
    . 'MVsqYHMRvVh8mJvNgqWPeWuN5uncfeEUFWPJGnbsWexAWtse2IR6VBYGrMMReBdD2jipvdzv4ERNUVXeB/yfuvrFad/1nz0A/qZ6SBDoQhKhDrUrpSxXXEDh'
    . 'XS7xC6sQ8qQdtpbJwjrze2kXKoHfeAmgdhWn+wukQ8hexHUEXQG3+yg+e5xRFtf69UfwHr4Hi0M5eVIVWNdgfHMuxupEHyhyq4FJLXa1XEFIBVpgeB45dL0M'
    . '32ica28Q42oNbsEnznKUOnizm/oOIbQJrWr3XdlVNDtLf0wW5TxU0z/pr2eTtNsQxDf7htMybE94hMbJtUacywitAB30lBAote2zD9OCCD8xayY+Fj0Y9GMY'
    . '9X4Plc/dcHwja8fQZj+1n4CVAhDoTfpvGHUIYSnEfUAmcZX5EUAxBtJw7LgKiod4zofOY0/UefrHaYa0KlHQBwbR4Tm8CGbDva4WPgldxxKO9uDZ+TVSOBW1'
    . 'sT6DUvUWqt+rj0iCb4I9rj6D9n3uIvhBf8xhBtaAzxyYmVGBqXfJjPMyrZaaqtr21lTh1gCjo1Lr5J7qR+0APIvXLFis3oUHd1U5QmW5VGAL3QD5zMk7ofow'
    . 'iJOlMMa0dyht7c/5AFNrfVFoxpvFTcu0CymSMiyTCyTZud/EX7DtydvrLoIMQgu15olrlSugFBWnkM1DuNWNJaGGEenBF4dqMPeatHqSfA9X6r+sy836z54j'
    . 'oj9GGEOhCECEISpXVlg9YPlGJEjG1mg9lw+8ZeZBXKq1K9cNC986xJKDrfeFNAK6HfywshOVVq7EJ5eNaGG66hV4bxdEOpHYJQO9XBZZQwcEJUJltmUVdguW'
    . 'N3on840tzY19JUqstUK+VNxsywDVL44xc01f5GBWyuY7oZRTPn3hDS23fGCNB3iCCJoVc3isy71/qIAAO9n6yjLZRF/SVqBLPonDMSNzuyD0flFqbXFSDbGZ'
    . 'sW/aEYktUuneVDMxVVY0GEoNpreGkBGsMRMMrpUqJGCMYx6JHrUZ8pn7vg+GCszAv2v4A6HQhKhDpv0qAqUHRmRWxByOB8G09SWp2mwbocZupmHZWUCzX3Yd'
    . 'BQwnHaAGoytbyH0lty8oi3vdDtUriNQBpFCQMq4CPHQYHorL6DMh+qlrDpwxj5jDUS6qOXu7eoS4sxLkAHZzcaQENDaNWJYUSn0bNOYEw9ukO97xStUwkQO7'
    . 'U1y/Rj5ECdxWfbWCqAVhjEVcHVXWbHi8323iU8burqt6JMsWLEAAO+sFo7NRBoHCXNQAtiNJxBPKAeWvVhpNY4SswC4YdjdwG0ylLFoGx2I4lQKpMAGsG9W4'
    . 'LVfraBbegKAiTA1jVpb7feMfh+cwZ+/6z56D9LeGEIQhCEDodXUqN4QKDSVK6JKmV0Ufd+8MC0L9XEVq6C16sKx0MCGtM3TeFFu5vdND3uBuaadoWZqNowmK'
    . 'ncS31o0y4gFwglNa0JQHJ64biQ0HbFHyjaIXNAeLB+csyTkTfWuzk7xPSpWG6NkhBKORhRkwZHb1YPJlg8iPvUdytBQ/K/nGM5SZbgGL7OZTy11mBXile8gO'
    . '3jeiqR8ZnOY9jHq+OIuDpi+ZVjwIDXwAYq83CJAOsQej0eiR6MY9H4fkkNfs4PhiE7tDJf2uHQhCEIEIQ+AFe0AOjHo4v+gqBq8LkQ/WPVdTcxy3D6x0Yjo8'
    . 'wOTUw7rKsZGHswfeLQpCq4LuPhWo6KeU9XBtbHuCbyzK/e+0zm4HQOXea5c+ZrTfhJFAbo3ndyub02ms1G2+Dt22hpUuiPZLhBrcaNQxnektJbFtflga7F/X'
    . 'aKBiavQv5n0ol+iG10FwWVXDnJ9SNs6gU12VU+Z4j5LWmzwMIJkV7wZINXYT60SmeGWtZcMRaGw0cQNUFJEKj/L+TaKS/bodLomYLDqTDyjVt1m8e8mgELlB'
    . 'bt7fylcfONKNthry6H7iXNDtT/Xf4GPQHq/rNL3/AFh96D9feEh0OhCEOh1TxQKwR6vW1EpUVm+1H+zXJp2Qg9KfXtLmai1uXPSxdiD6MGuBgEWurYlGa+xY'
    . 'UE0p5f5AgJfYlUBnKD1mydylKCrDJi6gT93Qo4cYaYs0pWrVAOTMa1BDctPx6TFJpGCLkbREyAjKgO3oOZQNWZmIFcXeusfzMANO0bXmZajDBuu19lkcIE8y'
    . 'DW4+ZFIlxc511Vs/oLbSGjqLU3Y7Bo/UYWbLSEU8jKhANanfKfSX6ykPlJtDpUAlRBz8LpEjGMejK6PT3Qi/Z2Ol9TwbK/Jh/a36nQhCB1OouBR006PRF4mt'
    . 'SXutGkt7qXwZiHQX6QCGtrGqLtVzTf2hPFD7CM4rl4n5lf8AvemW45dUnMTBxoQJBOHBdHtEGberKVrV7aQLzeYBRVUwuSnphU+494RgGg6+g7ckZATXKdp7'
    . 'yvtx2GTMNVZDUwMlq1BcnAx0NQeHMR3VVErHjOZU5xS0Vhkd9ZUcqRZCQYzkZkGOzQjs0flACC2Ae3B+8fPaXEXBCNiZk6EYBuboABTVPO7KNuGXa1n5XO9h'
    . '83SulQ2RxKtiTKQceYRANlM9hwRKPe97uh9e0dO7CzY7v20iVazzH4lIWfv+s+eJ+l5jWEISoQhCV0qNUQqjo9U6M4GNpri1Ask7DdlrQgrhqX7RZ2+vpGJV'
    . 'WR3xCBV82LfmsGslxp0QuqokW7QGzWTRjUsGmmbCsWIPy3gQRsIrXoxDGwVV0XdWtQ1EwCX6tsJEsFInLU9FDQENtzEaMpAsKBKUs2b27QmSavYGrMZr6S8R'
    . 'FgX7osOCk3Xd7AasznyKsKab3xC7KEfW2ab4xTszAZicA1mV7h2XbqtwhbOSFcVKrKk48aQNNAPOr6xXrNeldd5Q7xKerHoxjGVGMqPT5BB+5sdK6GIsP70z'
    . 'Q8fW6nQhCEOpAtgo6bx6MYzJMEezcTOlrEKvOFGA0A3ghgXTyMJFMQMS3VAo2lLukSHgGUZ/ao6ZNjKaq718EGIrUAfaZdPe+AvW917sMhtFdh8m8pZLQlAe'
    . 'IK88xYPEr3qYd0vtL2TqppV3gAMYZo2LKfWVwj4yVl5aTJiKJAbVPYhg4FNwfEAGk5TbMAlE0kHsWvvN49lIW9ANPWLX2hBHqEllFaUyBvBFrk0g3aA/ktRX'
    . '6Zy/B9Zm/gvod49A9AuofU6PmtYpbc+Yyox6seiqB89+s+fn7XnqEIQhD4C5q2rPPSujGMdYNRvlLYTXPWEf1T2PreNT2lHSrMA1k94hZSpXcP31gK0COKJ9'
    . 'pQIqMr6o8kSuB3I6rxG/eMsj7EFAo0qJGrAQsVrMC4vmjoREBk25gppNjKIANKtYYHtqGNOFIqI5UrAYQMAQx64j0YtfCYJzziBXyq+G0ABxw07wa5Tvd/xF'
    . 'HXbpXRlmSOOj0Y9GMejHqb8SfuODpfS5R3/uzU/tfUhCEIQ6kG/wsejKnzLqS2d6x6xRg08KNHcl1Y70hVoTGuq986H5iBM+FWV9yIJCVdbLtJUUk4mrfxrM'
    . 'fTxmzxxTD3jFtTcb9i5hUXw782pfUjpkPW4KIVGEdpwLxFQ2px5WJLi5e+hUX2igg1Cr+Z95cKsNT+swKs1pjYJTCuKQyKVt1eo/Rb2QlrUdrzM2qTH8QSjd'
    . 'pWcdfaGVrQLViW7kisVdxQ7BWeNvlHSHSpXR0ToqPR6PR6PwQybunz89D+r0ECEIdCV1oL0I7R56X0Y9EiZHaVNomG9uPIw2d9Yp2JIUa697BeCVSIJxa6Rz'
    . 'HY9hELMq5ImIsS4XF+ZhlBliv0loCvaIyQLa5e7MAOTUW59qV0gMP1lSSwmKD3K+8RCu5jmLQr19YcjdZkZRxk+cYEqm+YdNvhqGl8DGMYx+B6fLZ+47fC6L'
    . 'v90dtz9bodCEIdDoQWwK+F6MGpgzxMyNehGZOLqJ2eY29RCLEacMXzUbrlF8j9I5sMttkftBSUPFYQUzvQfOIYHuCr5T2IAHzzBuRm6f8w4KfYRr5dlRYcrc'
    . 'KQVSxrlhI6hrc3+Uoq7N3Kb+yRStocRuVYjgVl80rHNwXK5VDKK6T3b6JVpjc+UwwAG2ZjCHyAHuXPLmMPcuFlt/RdQCD8ix7kEZPSUjhe5FY3APMscADKIa'
    . 'FundVH0i5xC+ty+jDfVjHoxjrHrgkMvInz0TC1B942gQIQh0Idam85+Cuix6MNZTCKJ8RRUArwBFszhGVqJ6zEyR0pRSoOnS1wL+8utUMdYuiFENpShBsMpG'
    . 'oXV2jYTKdoGiXpHVlSsZmDiDWYrp0i4Rlye4yP2uFQIQFqiivVIiDY8w0t/HpBQLovL+6hoHY+C49WWFnVjGMSPwvT5bP3Hb4bWHP3dbEIQhDodCD4t8ypkX'
    . 'tA7vuH8oGhG0xXdXUBbm07TwQayRYF5LxKey7P8AghgNUNE6lqHUPBejEaale7L75nerhirXuRqLE4gHZPpMiSq2WDq1HGkRxMeAFBcvzVCSASJC1c6jtk2g'
    . 'rTqI+0vdQFoaWvvAvV1METGKIdholTSqA7PPmIgWV94C7iw2Oi57zChOwaVHK2A2G2NRLxtRmOPFd8tIkw2l77lMUroxQwYK0hRwBA9XcC9Gp3aj7xp1dAKg'
    . 'c2nEc7AfWSY1G/EM/C/AMY9H4hkhn5E0/JP2fMbQgwhDodTXENA4IdXo9alQeDG8OKepc8GaPtDF2I1Ul+gGU1NeSx7QnEMsU2H7JmeZ3wqVBLDWXIqVoiwF'
    . '1Qwos0mVQP1jQEK35hU8mtRW5E0e0CVHEy5mrtmoR8QLstaXqr7wQYa1eQeurDPpB16og1KjdWz9HMBzx02+NLZMHqx6MYxj0ZcXtZ+k4Ph+b+6Yh+l9CEIQ'
    . 'hCHS8kxJcLTBG6rL4uXnrb7BKuorrvzQtc57yBUWgWis/VI0IDC/zWD5RYKRQvnqFywGHc/VE0yt1FQQUsctwFAO1RtX8oJYaPcuoSCwd9pXMl32hpIDzUSr'
    . 'aqoxrGxpuMQDNPVQxuTdTkE57RHK7ifEcNpB9TT0jmhjeIG1km2R8lg0t1rsbfkMYbbqvLCzYNBWA5lrYes5I9YQ3eIAAoDQjZCYEpU0rMImJy3gdg0Iim+d'
    . 'JuZsLGaaMkqaIOEuIZ7n5KJDdHxf3tY8s1CcipfpNfZ5E9IxMt9Gh7kItWkEB5ozSy5qe4VMizgcMpdCOYU2jGMYx+LFu8K07zR8k/Z8xcGHQ6EOovzX0vq9'
    . 'H4FmPyp3rh+x9JYU7NZim70wA8RYXIO2vz3EE8VD2RwajWj3LCPKK+i4wLSIARsHG8KqN2NAPqw0paVq8uXylAKVipaXRainNbHdi0y408edJtbw9Zc1ixZR'
    . 'pERzHVdiPWJvBAnlUPSG1aCuyX+JQhKN6H0th5m8Gi8+3EAr/izBy+jH4GPRjGZ+HM/2MEr4Pnvu6SDEOhCEJZ3gm6Hlhd1aFp9o6tNPmSkpwbqnfyMqXfQQ'
    . '90+kpnkSq9E+sGG9Ft+aiO2gqexiEStGsDkt5Ym2Du5iAUDsQZo2m3GxhmtYKAmeKgXBtdBysILKhbFFH5kt262pQsbqw3B7QscgY1dBjLV1urmDj4EdtoMV'
    . 'LWXQ7xgxg4lGAqzndhoJIWoVg95YFqUKw0c5s5NxMmqVGKoUqN+s3cwhbDmtqj51A+lUHv8AgWIMRrjGrW7PHzEEFveAAtXffvAIN4mSGtwbOm7zNWdJXJ2x'
    . 'UFU510jWOKGaNbS4syylXbrpM3PYgtbRxBSQ0QMNBOK33mvlO45PbQpludX1kAyjIlFbx8wikAzJt4oBc1wDe9LYiFtm+qWN0j4ieI9GPUJgveNZ3mj5Jl+n'
    . 'noOp0Ot9E/A9HpcWMFmYKLNwdmnOxgnI21fEvwAnLzURjs6HiZMdRQhaA1SxxtHxbW2y9NJQXKM2epLWVrUyMG1S61awlzIBfrDDQsXq+Y5i1Mo6lVpagSmW'
    . '7ljiIKlVn2SyCzSzHpyzmcNqw0uxq+K3lqiJSWq7vxV8DDkejGPVj0Yx6OvBi/S2JfwC/P8AdDCIdCXCGlxCiy9aQWxo0c2G9AbNENeVa/aGNHAKehICRq3L'
    . 'PuwC29hhMtyvfSWqAK1N4tHFaZjgnZQSp1mykhXgvyEquoB1cRK0+UIucFQRbTTkiwDq2B6wTKHiHFRb9Fy7ZroUG2gJjGT1l7brxGXWhtG/a49rfzuMkhQQ'
    . 'u0Ru161qwNC0trVirdtiBKpwQbkUBiamxpAysFbER/zki2aLTcMUxnc0GMyk3i0bQfu5ZXKlW95V1iFjkQ+LJRK3TzD9YLkyGIq6uYgy4rW42mprLgbEGi4l'
    . 'k1mAA0iDct9psPVLuNCZhr9GGm77VF1rWWXEC+e+0EFCnvB1RXghhdKd5lseILSU3RHpenEd28ehw4cxIJbsUzwlTDOcuj4PyQWOFNi9AX3qDdwt9aIq5owQ'
    . '3ozAmfHQmkTm/hro69TNXzPnpgX73DCEJUPhXwz0ejFlxicgxD1DslkNolheXuGyaS2MGbZoyG7wvtUWb36MpgIOmpQvQjVw3LrguIAa2qMy1lwUVEOC4SEt'
    . 'Osz1cUTDF04OYpBUCbooPdmOXQeVFQK7TTAC19iCKld5zvK3fBtBx8Vy+l9MvGb9Lj0Y9WaxlT5PP1HB8Om7/dP0XPQh1I5KgfE6txv9VYmrVDBx4hiow7Rp'
    . 'hx3hMfbCVH0CXKli8bwURoojVZ/beZZG7Sh3v5yshsaogUBam/ky+ltOaZG4NmDC6l7sIk7jUEXQDmrztCCdy3CwGtBqrgUZWobBizHXVAYCh1DBNjftEKJp'
    . 'zMCqPziKrKd454My5ou+Ii3eWKoNtIFgmTFDAFEGhUveyrg0411mE04gRGhuogyl4An3xBE1fWLZ8MStABPduOUwho7LWk9qhtN4Sx8j1LgzG8jr4Gn51FBU'
    . 'KKIjoiYR5h1i675inRg0OJhiXvHTB2wy0rXaGJHsI+WS77RAis1mC+rVVQi1bAtXgmun2GxWCLDRhghtmCXCtQKtRqMhiqInQXlps9IhOE62yZN0DwSBaRBr'
    . 'l4jcBt16DtrGgbVYxiaZKLqszG2l5fCOSCGmsJagjqPEJ7aDVQLuqXdbm/WulQZu06vmfPTNv3uGEIQ6awl9FY79b6MY9GPRnNx/pOMfIsMSO6CE1HdT5QN9'
    . 'tkoDPmMySs9NAAveF9Ei6D1gCAWWsTmH5DXc+0Ip3pogupcWl2itxcXyPdCNMnxuTJhlbcb2vMehmn5TidNaoIoUWaKOrtdTJmK9NVzekRC2qIY4HIq13a4j'
    . 'nrt/xycdY9GMY9X4B7efuO3w4eT7ov2t+hCEIRZnFULig+QRfSDL9yOaKZEwNOzeGN51VfS/kZ1Gg7vtv9pWkbSQ/VbfiXmHo+ndn7TOBBm0bxVNix8bTBIp'
    . 'vzExEfeAXNg4JkNODTmXUj1uLtQDxGhQ3nzGTXDNGzKx5vJLrrbAotPpBNKL0A3lFEqkEb1uKGGVvaXVH5a6FAZzdekNHumCAWJQ4DS4JXKlQJ9YnQQPS8Qh'
    . 'KsHl+kCPuVMApotRLIIgmrtUXrvLxC4CGA6W803FEKdA5WgEFArVAHzRC7qhE0ZIwKmgK1u03u9swWsAvHV1LbxspXiIDlblZiUXnvAGAcZywQbBViwzp5hj'
    . '+aW2IuQhuEUuIn+z/K2y4KAos5YooFGCEUXC02VWBeRSgJbAoTy7DmHYBm3uaWEsYoQtmGJdZqvsDZwMCKrPBTQwHVrNQC7BXEuY2sCXmuCJIbsSWTWMovio'
    . 'wStsgik7o4AcOYD6ECKKIeRRejrrLvtH1gG4CKro0by11L7kFqFRX2kpD0L1+K4vQnU8zSd5h3vrwwIQh0OpDWWJydXo/AxlS4pB2eZovFbZld8PdFcB3yRs'
    . 'OmroBzVC4SyaprgeLA9I89/G3C7HXyRh2gj9xfpL9CpuOLSxPNF0U91H6RwTOE4O6h9prC36IltvllQF4mLGDlirGVhoGmcjmr8nowOb9FUCiiHS4fE/BnWP'
    . 'R6PRm8fg+Qz9Rwdb6azv93TRCEIQmsoc8eWj3YJheQFmrKm5A4zZr2qABMF3y9r0I3imshhVQYggPSBHkYagA0NzW41al9mOGNmFgpluGI0eES8QLS7reoSg'
    . '0vnAYSliPp0ly2LL2WLIQAuluAzu2FSx6AtrANmLyDUuKqBHlIHThcbCxJVVZRUUSBdYVagPfaLWrISg0zSCIA7wVkQkALWpQoS3cnENyKJDAqo0Mew2xHBq'
    . 'cZbXuaqa0gABVOKMSsNPwlyA0s9sX1S4hl1TR+yl/K4V1RqpRRRqdotYGWkFmqt3mC3AoFmTVOIAi3e2nzQwxSzcGj5BHaqXlgHdle15mJTRDdtm/RHSyRJj'
    . 'B1AdROazUu0BxNOp6RBsR7L47Qko8soW4Ddlix6pCF+xMrb0hbQ33apiSIUl+shV1qD6QTVdTeKsg3bYpl9AIoVAaZmVFKjdQGtW+U5nOCpb28mJQqNNLENX'
    . 'uZisNjmVCDanhv5XOUB+bb/wPV8zW95kn7XDCEOp0Ot3h8LL6bR6MY9pbLkswyyGNTdiT1MogKSsDkTskXMuZQEsQaL1idCBChqyQHQrvdxFwp5YZZfGMEAH'
    . 'aLELmat5itXKdLDHdNDytStwmoxaqv1iFYV24hDqfG9NaOvV6PRj0rr8vmH7GCPwfN/f00dCHwKN5E3sHz+SVcBWlQVIMXRkIaio8BovMEqe5mTHYAV2XWZ4'
    . 'Zop6DcScqd2IGRTskzerTUiZZ1Uy1FYyDxxLlYN79o1HQ0mXZ2gIAsvdexLqAYIXtu1N+UIFk9zQbxjVd3ipXdxjsOZQEKu7duDpTdUdelKFrUFE1ykKhrxb'
    . 'eSzxDOLGSzRO97O5CD8NhHbbS7W6bSwgUKwzGM/AW9gcW3qrgvOuJgHDtNkqzMVESwod6Zk6ibwqqtdwHfomnAIDdu3GjCho+ch3oJEVYMB0FZBWL0ICqoEM'
    . 'sUoO1wKNFRIrABn3lamV5YXeNHhVKUSktEBe9BYLLNG9faiuCmd8jFRrWLuut8ypLHfTMG0T3lgZibhPXBFvJb8pqi3iaJQdiKuUfMozd+YgbmpzHUzEeesw'
    . 'VUpa6DV6mt8R6SgcKqycGFJtDLsRojN74q4V1dEC84vZDAJ3BXtNAMFaRMxwVrAfMgznnMfhroPz0+bJh+lmGHQ6nW+lQHeXnSMuX0eiy5cUzmMU9ZZqo71A'
    . 'acIaxNgBTTSbvkV6OIPrFzMkUcJkRQUkK9BDCq+sdVjUU5ZomGUMyhAF2uxcUuJoHI/N38SuBAKHmpuh8qaa48y+5101gkvpcv4FVOZvN6pjFl9WJ8Py+frO'
    . 'D4dT3+6fouYdCHQ6A5pN8mDykc02cn1hLGqb8kEhg4Ca4YUDeBunLDQpWmuHAbSyX5LD5NovEKdlqwLQvU7s2BEBSAOgmr1x/JmlN4PeC0bg5hVVACiesMpT'
    . 'iR0vzTrAP5jGWQGQ0CbGZcNl1RRBhSG+7zCi+MKku9PKsDBRhQGPScnpHCAeYqKyHLKOmkwO/EAwXntHUHcwSSsXPAWh7saiqWs2XcL3p1mDsNQ8AAtY2a1n'
    . 'aXcSiiOQLRvAPycC6IzHJT2PvpDQAZxTubJAgU3Sp5A6neWpZJZ2HhrWYhPmN2VUAzCjReEKL2OSNcGPEEW/apa4sO0yLu4ZtLdriolVl3GzUl8kSaRampiI'
    . 'vYTDKRbYRsCFzu0KbOzK2kjgpoLlsdHELWvUanOyt2FsktRqrey/a3i23jqx65w6/mfPQ4+PrQkPhOtS48xUMrWmIjeWl8RKj0XMWJrm3I4AyviWTUtwPyY9'
    . 'Ue0FB+0vmL840xfKv2SXYfsl9aKA7aiSlgI6gRKVokSNpveRsk4SzMGBYqro7Hj6tuJSGGGZwTFJWI64eUcUseRDKgvaDCWTJjrHQK7zeobHahShonPLtFI1'
    . 'Ta23rG7A+sP9ubsfMN8XcsufTsrvc5N6HAB9o5lJfF5/C4Vz0v4XgJWZbh/MB7nYlIjEQ3hD5Rer0Y/B8ln7jt8FzQ9/u+AR1JrHhpK8XkUmQUujt9o7BMiK'
    . '1jYiNqWz5VDQDIFr/ZdS0AoGWXXN6QL6Vzn+x+zijQt5829YWxWSzx1kp3ExoebmiBQxERsz3hpbhuN9YOuqDRSLs7TLPEsl36Qc+opazKjNFWvcj5hwI8MK'
    . 'nKnsShgCb54Jhpq01jTHNco3vxap11hY2K04iFJjqPLCI0gLB2jOwkNn6gWerCIV5IbMXJodoa1q81uwfMJYRkTF95lXjFnj0VmUJ3Wz5iuodOTMtg2ddIxj'
    . 'd2RawGrJX5TBoVEVl5y/BJk6vBHVyWoZJ2xLKm4uxaq4ANVirmDImlUjmIpb1+e+YjKntUTlhE9M9qmSBNGdo7bZmLe8KOa94BNw7zeXUBLFzF204iV2k03l'
    . 'F5LvmIW6zUNt/MabQRD2cL5uux6k+UnX8z5yP9LeGHW+ty5pc0ep0V37TY7pNBsjxNICtCGq5HGlLpAiOToxjHhStW7q7ACrsCxDFMWl3v0vd1YLKK3srK07'
    . 'mK3ijvaszAL95qVF/kAOWu7GXExVXeQjz0jBFbxyht3nf3i52AiNjBpVoh7QveZQakFrSmWVsOksWawBlmCso8LeneKkCtZeIDQ3OPyjTlKQ0P0wJTSiojr7'
    . 'MyqCPCS5o7xwmciknLUjg4mlSjELNHcP0O8GwcwZcvouJdTgmKpyODV9oMNMdbEZFRPJ/eEqX0Y/BifJYr/Y0+HW/rnqIhL6EJ86UhH2QtGE15BPqwn2dKZ8'
    . 'TV9IAzZph4Zi44MGg+seUDKcK1cxYxaKeEMs1qOfUMg8pccaq9lZ372mSi4h2qWLbi1AFIMUGqGJw0G7NrKPrNJll6m8F1vOs0ApS4BplZpBoorTMRsXJU4u'
    . 'pa2R2YShZHfq5hFcHMpZNIDwFw2hsaayoC3tUIIQwHa8/Jj2L5FRGR4KV8miU2ZaZbYAamwYK0jV+Lds7bT3ZTX0eqqhqwADeX7wtTHMsS2o5l2iitqm19VZ'
    . 'jTOxvNTRb7MR5U64kXuMVowxr9uogKi1VodcTIq0C0DQIfLcHBauX1E9UcG6PxDAUhABsLpOZQV99pEGoRADCgo06x0RYpaaL0viFlGDaXdGI8GvMs3PeYAO'
    . 'bzFdCAr0WCO3S3Ixr+G0d/pnwHpUJ8tPz01Hean9rjX/AIrMKU4NjsxnRdaNXD2Yt4LBpBQhJ6FTw1+UohSnjf8AbixZVwvYDuBmd0VfC5iEn1hFWmv10+kS'
    . 'y3fyl5EAFWAM2zEUxp2fY9Y1rHJT6bRNAVvWZ0J2kHEQqtxwBTPA8eIBSTS7d3t40ge1WNAeSGC2dm4xWOKjir7S9LVUgFPpLFi1dS617wW61eWDgrcDKvYh'
    . 'xzymvmM3GKWp/ImTRohXC94YoPOUsHtZPaUKp17PiXDM1NjI4IJWsRuqzMIDoQ0NA96fWDLlxZfM1WYrtTNt32jaGUG62HmJvquA2DxKj8D0evy+fqO0r4D+'
    . '3z0FUIdCEJuDo4ZYi93Nl3eyNBWXtipZex+iikik9EFduJbhrOIYlY0QrkbdGqQpRSYGO4LpFbWwoNtqJxisRP7VNV8m+5DKmq0zQxndzca2l3p2lhvtmLZx'
    . 'ZM0rMRS3FbrFFxmto5qj0gRrTWAUN5h5RQxEOYB1PBM7qcLcJrV5l0AOsGaHI4l4DHmS22aCu8wyUAL9NbVi74j67G1NG6JVu1pehg2H2gAkbTG8rcy/ET7p'
    . 'YVlg5TniBjQ9IqOGWAthy04ilskBHVFiY0YiRRIbewcFtt7Zdfg9UocDoG8KSIRL4qwnNwulgfQ0CzrsbTMBeYzPJbvBVlVwKbJNNamSV2Kw1sBitGrHPJlD'
    . 'LrMUdid55lPkaGgK7QRsnbRldwV2h3bBB0ywHDZe8F5+xE0Ac3FxivUdWpAcOZl5PVfFsuAJgdrdYrqj6QcxY0v1gXZ95cAnC4By5+qD+a+PTpBz8z56fruY'
    . '0+C/guNBSVnEyGjI1OD8pbDtBp3n0ZZICitRlBg/yJW9Zsd8n3I4lwAWtI7rR36F+axtevvGkxVfDqML23X+wS4zcGRGmOD2795qgYgLKuJaU78TXlgmvP44'
    . 'soLKqEaCHR57MTsx+z2eSUpuybL2d5n5d7R8q8ws9KdZllnfWKWcb5lTjCJuvSXn8kQS6lrfyZVgLJ5WfukWl6bxUGZzcZXeBVOGGXZaCKUv1p48QXI5moGr'
    . 'pAQ+5D/JsQi5ctN2N2Sh3WBRRB6axrJEAj5fDiUbxanELVQa0XHWpcuMeuc/7jg+AIl/H0WZ/BR1OhGuHXsUEUZLBy/SaV1R1Ib61biy68fIxAG3g1gcUEIJ'
    . 'Thre47WsTHgCThCw85z6TJBw67x05WmHvFsHCDVZ1jL78RRXtDY3h13aXG+JDaogNig5WKzMqlAd2LHOaR/VzEKN8NAjVkfZicCbY6eDfczo01pEDLAGQLCA'
    . '2exmZ1ia93M3BSG8cprJCKDcgBeGK1KUcOgZgMtXmXLSb4ltbs2urvExAHpXGijt5hqAVpWxEtJW+Fla5CNL+cEIAbui/wA4q2LXQquRbiNUxpyGomzBhYb4'
    . 'lC6l7s0lTIJ3JREwdoC3ygPGswBMTLUHtABWK4hIdVkytUNg7JDZ60iaGKniZmcFSHJYpgGL/U6QsGytIxKi+dbBKNoTniIUbbIYMNrDTvFFrMuveYS+kU69'
    . '13K5tsTnTG3Buiurpu7eTDZaDpxG1oyEysDUAisZaGqDAFsKoq/pLo6pWHcYBzAEMafODOpa6p9AZYYI8pa/P4HqzIp1vM+aIP3N4Ydb6XLuVYtyqIZj8oYB'
    . 'LrcvK+0xPdFs7KbPb1g5gI1H+wdouZmZHhCVXRXsj6G83JpzBuQHtJylooPSorI1SJyasyC7TAS1uh7r/MdYcS/DWPhoNHTsxruBuPcigCDvZ85pj+dU0hQ8'
    . 'oLr72DMFnFrMiF4EAjANMQjkkLUGAE5keZxBWsTUQVQqy1pMPz/II+kLGJdek09aR5Mwb6LBzFdSXslguugfS4CJqE3d90VtlwKMlxiU6i0i78HzhErxR09d'
    . 'fWGlKQosRQ2uvr8D0IJ/3XB0xBhmXvgPkw0Bt9boQh1IQ7FSLjIv0RaBSqeIXuwKaSutfAvkYZEu0pUb131iPVofIEaS0GtpbKviLtDKNB4li3RMk36VbtEl'
    . 'LoF+IlLbGvMGMhcVgcMdntpCUh99ImUrXTiAAEjgGJpKBKexuFCmRiWKIGoDHYj3+LyLkIUu33d8w9omIEUAdiaHeUbAayEARsaRNHSuGIWscQ0cbllxRGrx'
    . '3hcGptFYVmrcbiTUEOgAXzZXLUC1WewCSzVDBcswujQJYKuKYghkKlAXVd2L2+DVwxWArGsStC3CNWFUvRlSJYYlAKLCll4mIYCRq4G+Gzam4eOqizojh5hg'
    . 'oR3uZBWKjolNtp9JZwntOa480aUN3GrX9I60uWCGk/dmJEcAQsGgDAHYJT1UQtI20FLTUw0e4SqECMoFC8Xm49APKy1k2beiDUHiug03fpBM1EUioFwNfmH0'
    . 'mzo9H4BffYFPzH7xDX7mYXNQl9b6XZReNrauWONagFh5L8j6sxvwK0wMXzK2WyAX2g6Qm28slihVgrdiZHBL5AQCFX0mAODY2IFUViYxQdOXZjQlHP7pDIJL'
    . 'cg6sKH2gcQaTUsYitiQGCBGdNkiH3UdjxzHApXJTGq5RyUY7wWpmaQSmqmeHEAUWuxgN8S7+oc7kuPBBREkcwxuyn79Xdi7RggabvqjUPFs3uDCgOMfZ7QDp'
    . 'GKhZfMP8vKmWRRZVbuUEYFlDtiwZyX9894q8r3WGKoraPf8ACVsCDQi2PhqENzmk/ajpUOjFv2tPePoQ+J8F7vIPlAQ0sAOre0ABSFNRpFWi2uK5jreT0BVG'
    . 'mOM66zuQg58jFOJtcllFoDlBzka1o87y1cShO6vUXySwFSHPMdRAPBTNuZXjeMAJeneDPkaJGoOPrLalY4xUNpelmAKukNuHdllJVOsCXxEFfnCWuLNQBa+U'
    . 'VTCSDWUHJvKvHiKdiE22YMmeWVNBqLDLo2bQxl8NLboawWO0Sobg3jWwxTQ1iUsKQKgkHgY+iEkHqKTwmSCtNIzKzI4vNaRYCaAtNVrECtOEgBhOdCuJi517'
    . 'cAGeWurCD6DFXCiq9j0BBwDVWQagFj0MBxGlJFgN3O1jw4xGNN1BG1e93ExMkGYmYxlxUcMuNWWVXLtVl4iNTFXYpkRcrUdbiwqsbS10aQVTlQUFWzyZXz97'
    . '/iLDv9UNVbMN+aHNA1DLlw63HNFGRNSBhX2cvXX5xgBNn7d/MKQ2LdngaejLCbOoJxyRy4TFoynoFobYwByuwcsMUbaDyDdTnHrhnPxrz5j5rDZl5nDL7sbz'
    . 'cY2lbLjQakplt6P3jrTUNRaE1C/SEkKAoCj6sNqOkEJGjMfE2jes8B/2Gh2xn2g4cQoo2gXM8cRYy4L1uDxLMNfCCFpzNGIwNjhuwAAUNiX7dBijTWM2buXT'
    . 'cWBmIhZCEkC7LHtyfP6wCXtHbKz0WG9ZCcZZUa22FZ24jb4Ww8/hLl2x843fWKquU16V8BNbI/a2lfBxhnzfoQOlSuuUqQ8AZAuaCJ9IaqKdVeA7rKJwC98u'
    . 'T39o5Iwuw0NzkljNrqW4p3jLmspX5/RKaKMsW7tDLrRAVAHdHL4CZoCGLA19YEjMh7wiA5tpDRJWsMdYl0bTDBSELadoEthY5bWTaDXdng3ulPDS04YydWXG'
    . 'BQL0UMeSKI8vjDgaKkWy8tId9t+i4GhVqjptHDTy8TOvqqQl1XNNM5uaHSpA2xvgOlGnMf6IOJSDShatBWGAUKk2Nuxbs62xDk2JpDZIpFlHLrKGbFQUOBAA'
    . 'KvK67VYr7yVAnlOZgXCj6LCKl2G4t4ibzaAQtSDawTvGGqxQfNi4gGlR1mTLsD1mQO0c6ROjFgiqNQsSNl7ePMxbzES2wOqdLmX0TzAx0UXn3o2+txXGhXgG'
    . 'vZ+kXszOa8+SBfZfM6VKjr0rqLHlfWYdhfWfPQUXi6I6DL6V1qGApblvMtRDVICUrXCLOXuugRYwatbc3N/GhKyurQuWsSs5hIuRoNoJTA43gUNzdlDg8ooR'
    . 'pHZNZkZPI6eJY4S3i7VQb4PbWzZZyQXIosTcgILIcEjTklEG4Z2YpovYgIAK6EajLBZiLKFXEbLickaYww6Ru49IsUu/BMs9zaFpA6yXjN+ZTtKhNxvB6sd0'
    . 'JiygFH+uvoxcy+rcWANklmG76HoxHXz8W/UgzcCCybfRiddVShO3I15fUlw6sC0BgOBftFCLLlVrYO3mO8horSN3bB85ZjmVEeqYZAFzaH0ZlMpvCjhSnqQr'
    . 'PvADDiQfWENnN0enqEsix1KPnp84G0I6HUlehQR2bPeNFRVgGUh1uShdSFecBz3hSJsxqhZshTO1YCs1JRhW1Ei2Aq2i4z4TE7QwIjZqR2a0QK6znlgzVwvM'
    . 'AobFOAYBsSjbh0bLPVWZ644OJiVrELu+8QVLV5gjFYUJpA1lzanEuqOLo7zX9S7DeCxU1tarDpixyKl+2KOVeINjsZjXgiKx0saiDBBzBWkNN4gbq4UaBccs'
    . 'S1K5iRkfaLC32gWxC4kCt1W8oorQCoecBv6zMNSD5xICRWhbshhtIKgBHbOGye7+B+AlxnP6w0Xf9YLkaLjqtgy+ly4dL6GJcF7zDhzE6geA+srUvWI4zG3E'
    . 'vglTD2isXG0OIMxE1leMw7MQRRnZ3jCiaYeCnHPvE9CskQva+IK40g4howaUlCmUbHHaEjKSvWFt0yyZl0jeUAjwTNdUlmW8pbv+zTvGri2a+8HAA2irvUVF'
    . '566NzKM7ygxrLd4oS94KhjA3Hl8GDhpz7XDSEf8AqQS2J+9TDoTSlCP3U+f9TodQgCrATF8YwLdkuvcX2iXrNRAotczzXFzdw2zXEKI1l5RrMjnLXtGuvVFI'
    . 'WWmvsZlks8LzV384wbVsGFcjKcNTDRVsYg1TmorQ0V2gWIVaOQsHaWBqgA/dHQDh1YiAT3ZW3ANiUVrveINajobzPl1C0Pdl/kDQK9rvygpsjjEBr2cvcB95'
    . 'gfRq9XDNAu5vB2DYIJH75X6RCM5EfIYHJPkX5a/KU5/gVLaksYMlFy3ao11ll1FqCXrELEpuxS8mJWGaoprtCRhfSBbHWCHzzFK3lnSDbnT5A8JxHFXK7gBO'
    . 'ddvvor1lTJHmJhyrUK+g2cGvkDo9GV10ZZ5EGj/a2Uk0bBwaly+ly5cuX0sxnWBFnq9oAVzKfwLKVjb5wZSh4TFh2ZQ3C8j6EGUt3H2lBTPEwSW+tU/MgVrX'
    . 'Cj3j9K4tZ0D+fpyYFRWuP7KYcNbNh6cgfbyBF5uxDutMpzHCsPZFGmQszuKgzdjaq/EAqU9PxKgbzmVpV0vYeRit2gD0bRJS5fEsIcqhart83QyxgaKtLvBo'
    . 'ecyrDeVlttp1/ZHR0DSq4OJhVXWyr5hxmnmGQvcJfmV5SvIfuibD2yE6Mm/5JnkHc/JN6vCfeUNexaat7mZsXlTBZ7EetGb78JrNddVne/Qgir8C+UXKbk2Y'
    . 'Soz1Oi/FXQLmuTj6c11HpoQ0v7WmaHL4TpoQxPRumg7sQoMJ3Es1e7PFR3VV3YEPZLe6YYeOHMC7ekOSLGsWqyVk1tmc5jIVG14ul/ONBXyrLMU20Tj00fWE'
    . 'mOJ4EbVs/WWs8itu8EIR5g1QRd4GK03Ol1Uorv4VsVi7aA92BhgVSNBzTRC2X7kqwJu3fIqDQ2oB+tx+cYqr8pVw3bYiNi1utMPkmlHjWB6+jTG7U9vzPyKo'
    . 'Jq67t0iUbEbDwaRYyDBt5bEfQFcUYA4R3SP4lkrABFPqcTH8tA/RJ84AotYUvYbj+AeYfOXaZviZbpXk0lRTedYoEiuB3homVWB77n0GFlOebo/TiPwLrz2q'
    . 'QranhpFC+sP3gRT3rfWKaBr+IjdRwc8WivUZWeWXvtQAvbE0quGwe4c+8y6yj1B31lYMB8DLmvXW90K1P0YbmqF6suXB6X1ubLoGtw7iFbks1BZoM1q7S3vA'
    . 'n0gNzrlDJSH9qxIsWz9wQUO7BPSoYtu4X2l1XNikOjZxKOAdiXW6fAkUtMecdJXHOIy+bcw0FzUAVriGgh6xlhbwYl8Lh7SroPkRQK+DWNtThKCQHl3SzfD7'
    . 'QhkQEpokVtc1UoGAgZQKmtKCakQuDZGU4Db2bfaVdrItCL7oSjxdvQiuj3YLUxY3eGVy1/KFuTDVBXEUsywyx4b3izUuskvssA2PDCn70Jmj1hW7PmYci8hm'
    . 'BhTe/wAU1oPTE99ZPeLf5wIDqvcOHe8j+4yk878yDEGhgOuILfAnD0el9RldAjuf9KmpL6CFR8/WT51HodDUNVaDmKsuS05i+nndtNaoG2uXy+NJnLMX6ygw'
    . '1D1BlIDPFwC5o8xDoPWA1+aLOG4a1zAdWVKqXkB6Iyx29eIHtEqhyDdV3uOzHPHkCzMTWbLfchXtAuONj9BZ7y5okwiT3pNXpjgfZHg71Z82ERZRGra/MMs0'
    . 'qctouJgXXR+0BUi9KjDV7FgRhqJGuGekBZCGrE3gFLlRwQaZYVCah1tHXEbGhqMTqI8kTKGoOo4GzfUBmVKqAUVew3mZRtqm2tCre/iBaPpsHm5ioLd2YhEb'
    . 'r26UAEKiw1HaOWpaKYj1FRtfEwiwB4G7w4mVZrcQ908lniCcU7QUyexwyTbq9CEJou6F7n6zPpFPPpUJcubS5cLEFSwII9qlabkgK08Rs+RV0sLzA3BBQryX'
    . 'AWxbqom12V8p6nhSvKoV4jAOAc1zLhRPVjq5TFZ2hCa0L2RUlAuLyjxiRBK+cwHMRa0jDW+ajPU0oobaBpSraLxHphzQsBoaL7MXmcz2MAq2XpzHMNBhCRTW'
    . 'kZKELJbmS1oHAwpE2RdSlccyxa6cygDlthma8sMEYSeSCw1vIWPEwRbl4FVtRKvhJZodo20gbCXe8UFmjDVvRA0pgypxC02lXaoraVQFjQ6WbAjZjh0ek2sI'
    . 'sRcy7LlyyI1TLxFqZEteuIilMAJ5HsR5jrfM1SfI1HfzbkcI5GV6azKCg5YEbE4YC8FG3bpcvrXV+j2gyRa3Q6Tu0lYXcuubxGtok6g6FbmwhLcoAJ/YqWV6'
    . 'O0s66xVqwhqQQBcZJYvEYGy3M3sjhdO8xnn/AOiFGnFwfZYFabwf6mMKbdmK04HSBFBM/BAw/iNOCNaI+sIXwAHo8r8oFmh8ZgjDnvcpqmVYW5WGNw8GVRCC'
    . 'jo1tBpMGDSs16JHYWH8kyAZe3EuV6RwVD312laV7HUl8PZMnklbyVAm0rtHpEqghZzCvuEM+JhSsA8wuBzAN3xDPA2LCp6GWBKXHLrKArrVmYMt82IRAs9CO'
    . '/sENSo36wyGosrJdbylFNgcEG4gixhTRcoEQx1ZQ30M6MwEeOT936V8RmFG5Ua/v+sVYwYPNPXhNPjzBhHtCl+aRDoQ6DkRMzmRW0VjQoJrq+RDkDTCWcAAH'
    . '6vlD9xUIDGEqDLGq9pnG0rx3IaJKgLpZBZa62GKFyx+9+dWIM7cXtcokMQuURDcCnBuwChAyw0VudStLzBmuCUcpZddoyhGLIubbvTia/ryLzgaCmOK4hxAB'
    . '0DYitXLsEFBUexGNt7tg8bw2JByymKhatYDbzDlth0Vg3rfyRJLi2UVViBTk2mm3EuNTLeQzNl6BdXD7wxHTbQFy85l2PJF+UNYgAUaGJRpvFFrFmNFjFE1z'
    . 'HVbTNl8Q686pOtGwQyIPDdKw34XDe0qQBA2QS3CpzCCQyHzgGWutSu5IB2T94gqrlKqpwNmeYTmpQn5DVMZvUKpvSJBF6thxzGDVDpTJZvVmN1JSDRcVasa2'
    . 'XRiBaBk5Wx0Bs8SimdsC+aWAmfESjqfCcYpJtToMZALP2vHdfKPQX0Mm6tECUajVDO7uR4CUvBMGWFV2VOFgrQ1vvM1or6h/CAGw1FL1cRwWuo+Ug+s4zjys'
    . 'DCwvF9BAzfIWPnWUoNpePludtYglEoFPkREsezK1PeBeIDUuwrXeWvLD+BFcgprV7xCjo2lvmUvOsUdMTOtYMYuGEioNk4vxDPAu6gbMrJ2iHiEVr2j5DDvF'
    . 'aD80GnCnYuOWiONYFswwUSglxwZqOXmU+DiFngmNK6GsSEgt33dzaDUw3IbIxpDXBZ2ikL02lqAesIbsnMGNG5yXHUKkAq58xKLbisbtimAR1MNrIGeqGeL7'
    . 'j0j+1cgl53dmXL+HZDTcsfm/1mEvL8Pz0uXAbOIXBKhULWkcwDCTTHa4A9sVW7tFaYIceXliSzUrNioEGvRXFTCEdWYzgFml6E1YxVDHZwq/WZOquMQxAaPM'
    . 'C8gDlgW2a85mQV77zbL5YIAA/KC2MyS71yG0XeNI6irGlSwLx6xLm3GmornAqO88wKF0Nv8AJTBpvKxF0T5SLFYV7Dg4I7Lb9CfboKarjeU0xl1tNmruGG1T'
    . 'QY1lMOtATbvUQGxd9ezMFxKxK8pyiTYXUsNNIkzDT8XCjZTKwImlRFN3kRK5FBcMIcECOt8TPqTFnYDGCOqqTAxmJWxICeILkoO1QdhyUPapW5OpTE0GjLNP'
    . 'M2eDgqNuwn+ogkREJFA6LdDwQnNBIhGnQOybRyGsKKhTvimYF61cfI+0Q6yoqy19zRjx6tQz4NpY5ETofATT/vEEVqdCaU/bN8eXuj0CsquGLEyphXaCELvz'
    . 'F1FuUe0RteZfVmUDyB3erMg02cyy5tEvo7n5y7DdBAG1WSxp4sl6rTY/mOzBI6IWXZ4YNe3teD7H1jhVyxS5aRADh54g6F68w5wWC3MBYEK1KeNRmjqDsHl9'
    . 'pe00bj4YaTPEy9yMwD9pUXI4jerJmFWdVzAuBcTWo4O8oG3E1gUrLE1b/dxsqVTds+s36LzCD+epRokNsisYvdWnpLTcDRGItE7kvpZpUavIZjuCbXfNgPiV'
    . 'oxsNurP3IFpEsNPtCXq+wPMDtKnUd5XChAC7uUd5ZDIPaYTfRQuFYZZO5ZRei/owxJH1XH7zErrU2TBDn6s+d/WaPmZrNWcro9NYKgFeCKqp46/5KfxuH3d4'
    . 'MLRs+GEF0nr4RJhy2o6AaLhBA93XoATMosw/koVrLEbNm/kjysZVhjKXvLoDlaItUu1d5QpyJrcbWtcQ0TfzEADd6xpoS5mjQ+JaBatlHzFQZmnDiEMWRsBa'
    . '+xGgBh6I6Msqq2qo/BhAxZSejEEqMWrtem0KReJznDUusfOZM7qfrxN3MzzNcS+BUIUs6sDMtx5xAnF1lYKdAK4q9NIkBIWVycW7XFJzdwPsEZwNxsKXvb3d'
    . 'kYwS4UWUDslPrHHiZJqiYFogGPeKC5ZToQC4gkOUXMSrrF6y2DJQlph3sepAqKGiToxuOF8wqesAI+gA72lm039ZoeIErodoAcpkvWXwVnQbtw/KM2dQKR4Y'
    . 'HQ6lU+ti1vQ6WQH6KFC3t0uA5oVvdEXNFpPS9bl/olprc82GesBHJeFg2PG8GzgqENmpULdiWM8w1GA6QdRNYmYCK1P6k2lJSJWvMwK9KzSNCjcchv6IU5ll'
    . 'VmFoCDCqCxDN89u0OjLvxGd4qItnA38mZWrGRaobQVpN6aQIlyDLuRkSneWHiG4rpDTmC/yE6EtWzQsz6EVtt35m3VZmV7wmjeLvDoar4XHkfS4/tbKre138'
    . 'EUutjH7Pm5SxGKU+1QSqi2K83TM0OPAR9aYTD599VW+IZ5sXzoqhZrXmCNCMFwMSysmHGY5BVOdsLunUdNTujJpdg0/C+f8AqzXd31mj5mHSyvo9BBFZV0HL'
    . 'Mc4M6j44jNGCe5E0dj5MR2VWt8JdSxFlynBgd7c8QCjXdrVG46sK6QDuoIEl6iqTT1hZ43NUb8DZT5lfbDFOsXT6xZqjPERYcQB3Qg2UTJgLsM3S84i7Em78'
    . 'RsadIYpAi1VdUKIzoEbgLEuxRrsORzHuNhYNAFAuhrW0dgIKJRertVwuWtocbw5gLNCrcu8OHFXUgpQw6b+kTTp+aUBhs0GW4K11VEyYClu8FTX5C5hUiVkY'
    . 'DHeCtUC0iwG4b2dop/5K0QqWN2U9Y9BMXLtsJ7H3gAdp4AV90HMNR7kKoA4DXSNLBvkt5qBvO3fLCtLJpVVcwVRcRvmQJHLS3mDTZMsPDoKSvS/WUYoGF5cu'
    . '25DC1jYYg57z10sdYjC5Rh0hpFzFFAzSrhHU+jeyEFoVQ7SY1GVUdmsqNLgMFoOwQ1mr4+dNGYN3FASGrWszcDosoOF2eGPpekMj1YTQ7w6s3m1uhFDpml0l'
    . 'fndNrxD3og4acfXp6xpv1jgmpNsua96bhqO+45uYS70PdpMNZMkBDNDBnP8AYGEWLhTWj2hy2bAwl9IvU9YXKvFxbaDEtLqPPSKVyXQK7fiYOK2YPMyzLJQj'
    . 'b4gFZNqX5z7yhxQEy+xfZqJTjMwUdi468TFAtUucGGMjDDE3VEStGNf14iLtgwIHcfXoxZbtAuV1GBzEoQ7BCMtQ/cDV7PV2gltATsAMHpBp4MAiIG61E92b'
    . 'CRDqCRTxWPYYkZmdR+X9klsPeD8fYsZPJo+cIUN6LS+pjYyxHLUA4H4NG0vdqHS4Remw+cTT8wdWRYzGsQlKXRAL7q6+Ja1SbQQcLglnMEjqaLfbGDaCQSrB'
    . 'qY2NQVTUaXm4eS6+PZAVtKFLuvnEW8RmuWgfP6Sp+ZbBSuHdhkAtNYu7xiJqVWmZZqFGmJc9OgFtaDSDKgKzglKjVCOjLervcbeT5ua6LLxXMERzWxFY3WIN'
    . 'FbdBA5GVmkWjaIsKw0ZVw/CWDIg3oZX5o+KXWNBl1kL6XfpEFStGjHvBpZRQ3V0LzMQbYnQNSAw1UBKB4e0qyaUF+exN68rYt7uqtavnFzw611XFuxR6dHXM'
    . 'pQlzB+DFLI9DoR0jge4IssunMZc7ynofNAQIRXV2Ppp7fARQPGza0ubzG00kYUPSNsXKYwi/lcqgCMIGIHoRxv0RWtDpDNYY64hGsFUmCPpuQqsTZDfUKgHl'
    . 'Nv5CGLxzVr8qWIAVVKwnkmroXBTWLCmWsQjOnzhHrjTF8wAakDDZlndrMQ5mk36msus+8ISmHMOPlmyHIGh3ZU0W6qI8OGFmPDAfmHZ9yGi7Wk/qhl5Dubko'
    . 'aXL3Aw+CqBOK1UEHZU2OXht5faZFyclNq8vMJVYsJMwahihawJU3lxYurJU1uE2CWkDVWL2f9HfiU4aSo73Ygz0aRPC0eZWoZ0DgnpGeWNlyl1tA1aWcay4V'
    . 'hgXWCC3Li9Npemp/m+AnoP1Irr5ZpwVdJ1vgMsLrDR19Wni4omA0IXuX5a/mLU2iSWh2rW+2pFHdo1coorIZKC3wP1hwEqOqKcp5hZALoGe2L2uB6q13vaUo'
    . '376xnI9fN5A11v5RgcMtekzNgX1jCzVYqN4rSa7V2m28BMMDhtMk2BmN/Y8xCtukTc54qly2Qb8Dwyzg+wcKSi3mY+7X8hLFxYJZjDG2hbKqkKUV1QWozLec'
    . 'AtkKU3DSDEoCOqvIyOhTzDBPf4RC2KKyW9Jg3eOZUguk9nlDIxCEXT9yy7YPE1RR/GIk+2QNfcolGgo7VG74iWNsRFFb5imudpVRUpYHiFVLixBrFIsuHQtv'
    . 'BL2Vq8mIuLeN2a4pYDsToHUlHW4q3WnwYTXF8CCKHz9fP0XPQc2ReKH3iGEEO+WYAcxNXWKebgeq2zLvB7i+kV3RgovQL5ESLDjV6jfsmErcoPYnyTPum6nu'
    . 'FzPFudrlurot+Icu2aYCTxbJw8naVDPo/OfZzOMS1K5jqlsA6uGUlp1ccZ0mnOOGWb09IDq5lHeLAnGskbCN06+ITEOxg0ATOSvIdpdydI21gVco+i8nZgsI'
    . '0NT7u3z2mEhuTMAQi97mWotkHhNO467DMw7kKvA57rYbka61vM5rsGLfxKg4ugPlKLYLSIsfZCsSosWASyq6JWadLkrdvAZ8vaVkKVNRWZgffWHaE/EBMOIa'
    . 'syyKUR3DfMoWVAdSqiWTxoh5HkiBdme71Hog3D9U+Z6YVOdXqg6vhOv4lcQgBoGhMps1lHxk+0K9hglaQaK5gGxazBwpLyY6KwwECJE0Nh+0CdAAA0/2ZgD0'
    . 'Sk7Old4Q6mT2xGagIFNWtptb8neaAcwwLVxqNClYbxdb9IZzGaVjiaVzULW7wUjnEVKBpvDGF/kphUUWzKbRuggbU0sqsZlBEjsqqAZKxmJqvgSClDBzrD2q'
    . 'YID0METHfBKZG/OI7spOg5ZwIlaQAGR+l/EJB3T5MMabvuwjYjmuaGTR3Qr1mXkTZmsKhTolzHrSBI0F7Bjct0yZAuDBZoNtWU//ANQA1fRI3UAQRA1xZcJJ'
    . 'ZYFNVXrdNKLceanKQSllIh2K01mS+Z75Hgve6BTmHVUQBQPEVuc4jbarRASNaA7sFPcj79MBjWazHtbbRX30jZN5jmqeDWN6bQaQipfS4N0M614YamWjUF5H'
    . 'DmF/tpxdLXFtNGrtNU4iodB1FVm9JZBxXtZd9oh+QYc6WiyYX+W9To05lQNbgKrM1K5ftHWavtMEIM1JfymLhDuJ+jEOnQ6OqMi19Lg+8RRvf88/Rc9ExAIj'
    . 'wylsTPGI97esJbYXhILS4rzCCOdVjmYdZku77MPdzCQr2jPIPuhFnNw705FjMWqX1OHvCgtNLofqd94+ZlsynC99oI7QhoDf1uEChiIXpACxa4imuI9S7WDb'
    . 'xoVVwdTWGTsMfGahUDQurhUbQiks30lFSuoC5Tqd3okudDqKJoQXuSja9R1TFCG6urL36x0YuWBWc1CBpkGLA0CHqsQKgMojbSKsqE07wxzmFYANeibiVDmw'
    . 'esE4CueIMsHszdqvo2+UEhErT+QCfOawhqCp5JsOU9OZbrEXSdkCMsdAtkGMCBlw3YFY5Wz+e0dgq7ThETEvoRUzzCvzdcxpGscFukrxDe8JtfeAgFcsUcqo'
    . 'FOwDK+IHqwMztiB6hDG4DxOaFvRjYbpbPClPpBGxYkOKEezWlFUVoPMWsyNKYVSnjKKdQ8MUlS3hXpFqIC15Ble0u1iQNtY6CiLXmM6BwO5zKxnJMCO3WaFa'
    . 'StXEaamUpuXUOSrZqwYipb9I4W4hVxgwrQL3eIxYubC6a0RB0IQKC0OcQrvLzDmyvHB6FoQBWs2jF8Zc9kzNuX7R2HD+SwaYMjs9Ey0yWLnZqGV1NtcFFAA3'
    . 'L5gnQAFsVhAUBpzA6gkaJdWFVRR5izwv/GJE1zTAXEAG1VUGdJcya02wxxLsjJrAq2ilbYtNDzLCxAWkIATE0a11ig0sE7KRatOGg1eJS/Ve4hY5Wt63e8YS'
    . 'yNupQVouh3gReDCwulE4ytvTFRSfA0wBaythksdmEgqtaFGDTtC1ESWEA2huJUOCke5o+JoCm+hkhA5NNbqrmrqTilqNBIYRgLJ1CaqVKaIMC3ONTVoUUvRx'
    . 'K5QBCBXcVqGLVBWCVEa+yIKax6cObiKrcgbqy+IyxeTU3I7NtXaOKnp7uQz0xeSq65cHVMeaq/NP1XPQjq3Zr131nWiCQwzR5heAgmpaluDBFvWL5xHHMPmH'
    . 'bmIFvaZZo2iq94gEEejSTJ/o8GzBT1IOeIg0mK5C/mmFx6TTdIG6JbotMs05lbNkVZKiO9zYXMY1a1/KWkbxCt0FoSAEwYgxzK7d2JbOKlHdB4uKaaTI20BM'
    . 'xyhBFSjEe7MyymV0CBETU0Y7dILugW+l+swu6HnGx0Dk2G79XEsxVFtVwccD11hoNQmEHqg128JfeHfo65z2JcOMt7hZ8iXAn/v7vuRHKmERZ6aypud71Lpk'
    . 'TzFHmWDLKmV2XrcOnuu7nmZ63FUeT8y1ZZXJFOAsZGxrwG3rFqwzewBmvkQa3Ov9W34A8oCZTj/kL3qLbxvvDvLiB6qhvMGOCrONvvn8t94rAr9BsrKJdWXA'
    . 'vagt+O0JJWZmtFDJuXHaXhwJADQGlubyu8E7REMO+1yzgbwDJSaRGQEV1EFq6dN6a7xZd0JPUhVF6/YzAKUV8EysaOkcqDMMimm0CoS27uaZC3kiEohDKdYL'
    . 'FY85qoosEhApb7NlatYl8G8ZTKwNgd6mEaEDaMoNW1ZTVtXVtXBgVE0MaAZPLtUMSiDyDfoNHqkKlNutA3goFN3UxCwxFfPCmCioYjtBxVLVtcNCoBxOrhWI'
    . 'pTW3CZsti55IQV0x9b+Zts2/aOhsUfli5lKmuLhDSJmYaWKMF5uo4JA4lXRedIUMUdpVM5IAON++Ycs442mooG/BHBLZCZM9bDTcutMZmS1VEoKsdRrFkCG4'
    . 'aPyhkFg53IwZWmZVFmFNBWKKqo/NpsagAUAKgNIWt+EX826+8TKzJGEFUF98OVJNFJzgH0uUbrVtPUD5ShoFH5Aa+WDsBqL8iVSZp/TOfTR3mr/IivkqgeKe'
    . 'zAQbYFBbhyXpTLGpXR+3n6DsfAJn+vh+C1mnGOUh+SjUFAAHpNFeYitYYeZXvGusy6yopYFke8Oa6I184gmyGEdkIm10bXR+8xAzgdHcG/aGM2lbVcrzKeYa'
    . 'KRw8SsvWIaYTiLWgeEWcmeGb1O85F/OCmYrR4hPG+kVN8MSZEFj6Ilt4AJdd5ev5Edco8YBzHFTGApXoTII8QbriYw4RIwMwlL1IjOkTZHTAIS7Wpt45eJRc'
    . 'A1ZXBwNA+6xVrxz6TNGyJatGhLFmLmYtuIid2owfDJv3hC1laJE70fEt0hQah6XMRheQgktA16sr0CUH6Uxl9b1fM0Yavm51SwWqIe2C6yOhqMN8dzMeBV/l'
    . 'B2KCKIhUbscOCAAMhCwawfWGNcRLIupkqKWk3MKd4m0Epa5Wujue28qrjb2ZEwe5B1Xad8bUX8oALbwL4LvPjSWRWxCBD2FQFFCgsFWMjgN8sxKcStTYiLlu'
    . '+IqvCuY3rY+GFHFviXlClpsQVv4dSBQBdoAFdWYiZkFhkF4y4lxj1jka2Rc674qK3VsQl0rW8FqFDmHCwusRXCww1uRNF1Hyohd+4ZeHD+Wa6wilHyHQAysD'
    . 'Kup1yHZ7OZ8knpSin0YQZSFykbN6wU0JfF5ihHX8dHGksaNTkTLd5bli+ZfmDnMVERQBL8nhi85j4loDgb20+ccYrLcJ4/iHORZeeUtz9xDFqV3jgXw1Dnj7'
    . 'uOzEVmfe+S8egII0GlUGxOb2Jc6aw2jkuYDWuYyZmyeeIJUhRDj9jtYllgigJ21L+p3NIuZfv1mFe/0CMejB+tsz9Nz0uLrCY5bp8yX7AtL4Y9RbNdTKNBY8'
    . 'RPJF0otbQnchufYIoBOBH3EfSe41e9ghV3nMHuyoLTsCXqqyipRyl+y+/aCRFKOqPeOJRB7rT6BNI1HSKjS2UMyvJLF3DAxCaXDcIJEmoeZWCiKiplC+IOPJ'
    . 'j6TPci0Mu0C/ClLR94LVPrG6hPJBNT3m5qVGgyzBVl92Kh3Zk4H0g6zSckX26NWB0bIEBogHa32bur1tjIbQg8z5arwd5tADLyIxAsqWYIIxQuZTn0ntQI5a'
    . '9IegzOI+cCaVG0PKV5CNokylj2B9y5pmVW7OzMRrowm8OedfzNGMlakXG42TrVHvvlqNmsoojkGD3iW3AwGgS92sWjEsbSX1am9Ym7Es0QsL1y+IjVglNdmJ'
    . 'gIcb3a1r9ENctW6VWmhwOmkNlodgiVS8C7bRKAu9eJWYtoXfm4SJ+sdpm0DVbK0LSu/rGLqVd4it2Bhdj1h7psnyVwesOYYaUAWqNSjWDNrD5sUvZt7MtWAW'
    . '7SyjWtV6RBjSoPYJXdDWvGIGQQrigS0N9YBSVEDbWBeUraMmLSLEds185Rs0ItuBGl7EZsUWqU7DW65WhHO0Xjcd4Sbm6HrlBrNL80ZSqhEuY/0UdYK01lqz'
    . 'Qi0FsVRJoKpImacRGxoolgQbDCMS3rmBDS4I1CZZgNOwLgPKKpKgtsNHRUDK6J0dyYNNpFrKrR1ChrFJ9oIwr6WnN0HSciyuiSsxJk2l9ulRQZIT0zBzDwGt'
    . 'P0lKkwGNGhsttgnmzbtMCUZjgr8jQipCpQWuzCjXoaHBCCkw3csUwmXsaRsvlDMAoIlqDqRKHmmvzaeXokAq6W01w6J4WYL+lEfg+Rfkxfqb9XGo0cqP1lLQ'
    . 'yreQZZRF94UNFcQWoVF4wk9Mm3AVdyx7hLxVe63AWBpCssxmD0WnuRGyYXc1pMQUnanZ/Ypjm2wKhkfUq+8MYJcTFu8SiWEq0IqqPF3HjEYlzWK2NF+kybpj'
    . 'Mxp3uDQ3OJiXXM00IQcojiaHAVKN7pNDglLcR51xFzFNWpguIIwqJSZQ+K1bXIvusMhRJlzGaYPJA7R6w0ykHklsvGJvmEmpcwN1NcrMFJZT2lR7wXFTu/oG'
    . 'OFQDWcU87P261n1vMfuQjhYXQCzyD6RU6nylCG0U5nI6MMz3ZZV4zUXmHcDzWkNouesJ7uWBeWkF2rZdRscQGwi22Dskyoig4Hh9yWBQGywvvFlrC7JL9FmZ'
    . 'WxWntBseVK+0vxKs0by79GR3Y3Som6ch94E3ckV+aHOBrqxGBHXN1qOU3sEpjViWQvotU9WDSTWLVEXCrBwiJ8XRkq3xgfRg5A7kVq5e10RyNQBKhrR2yRcX'
    . 'D7RpyNRs4gFVThacA1CxisTE2bkkqt1bzhqoAsJjMAGNvLedoGVRC6W8vLNL4twCgPSAFZgCekpC/CGEpqEgNEFyXUQuaFdT2W17QE08SzUS1azjDp2gDQh3'
    . 'BohdFbRuVHqXUd3neV0KSV0KO7GIgAFSuhVSuiiUcT0uLWmfkKp+hKgJRqLskBidZZ8ISjbo5fHy95ahLYCvSCK3aEJV7XCaJ7zaFwBxFt6K7wGKw7w7R7yz'
    . 'RILvneYknG0W8BYENFakGbav5EfgLgaB80/Xcy+ncOHQTP0YltIF3cfquLigZlZXNFwRrmarcW8MR1ekZg1Uf1nKlTIJsJ6QEL1mZ2g9UWl8mT5kAkIZbXYI'
    . 'Y1mGwWhAprUvBCoL0l30XEoYwwRMMSN57h9E0F7EOIrhIk1QOrUjNwDT0nyk0xjHLM8ACMiZgTJG6QOpZbOHXqWhhCzrHxi6TyHg7sQqfc59ZaNLz/gmnEap'
    . 'HnErQUdk+vEPOY7oHymjPrBqKit0U1WUFriZMbukdV6qyt8oHgUTGaPgWuNkYAiUnCdFU+v5hweMw08UBesQLv1TD3sbniedCevdqYwR2GnoZmnXwwe+IAzx'
    . 'sFcCtxaynZX6QuqWspO295j7woQ0+NfWUmEawlcJMOl95mipsPtFcCq4WEI63FY7kQtEKu1jPMqlHMIq1rLWmkqbS2DIFsKvTeUOYyJ+TK02fj84ysDqMRYA'
    . 'GKIaot5YnARTKDdWaVAxtcQl7INCm800lTkYVUbLWNZY0FwsbANo4NL3WYMjibteIkyivbW/SKbaEOw3+YenlXIn/T0mStCAYbR1MKMriaYdk7PSaOJpKxO+'
    . 'KvSVzKzE4lENbE1GY2dqKflDQeUn3/MMzWqC7Ae+r57QXaAIHixY+8qLcEAOW4KoFpkrxMicj7ljk6lmX2GIlCqXQHIDU7SwAOWvlGTL7qYbQ54YQuwnaktT'
    . 'apnt64T4BS61QNA/s9NAJLeBrDpUg+cn5VA84HCz9BKCvMRbazWZlRnsCIDDcCsvmGFa1BuYc5g3R7xGiZsIx1gFO5YHvCC99WKtJWsGMGMTECUNyuBujMNY'
    . 'v7Is2dRV9ZqJpK6Mcw3XkhTBM56YscsPfBCwXK6MT2SA7cHufSFYq2mEyF4qle9bweRAgVQH0mCmrATdUbxt2Yk4EQPvHyT3aezXygi+9TGad91Ul2bpqFdI'
    . 'ajqll4IOqdGIV2iUiLphvpCGJKSMIxX4Nejn1/MRztCK0xkzRIt4MHBSHcssoD1YssmGjVj4QoiC3MxrWYmezudpZ8QpxzHJCaCujWfiVyA+ZVAo4TU7Mx8u'
    . 'DhXeXo5hx+TVmug6MC8vzWWFCaG8tN6LBELBbMDSIQrotiDFPKlZaqLa5OJQGV1JVrM8apTQX0feWA3XC+8Aag5P7wm2s5GHUU1/AnNRw37Shs1z+kS3npuj'
    . 'bVBwCKdssJQeHb3ZaMAI0mwRgDmjVBdIjLH8oiZCo3XIdrzUaLPzL7Faa3mPCvvLeK+URT6qkQT2hcdjAYy+iI6A+BGLWYnKLekXhijZrxKz0GCJc1aSgWXq'
    . 'YtybnhpENtOhl7R4TRN09+7BfxYj3jIBGNh4b+ZZ0jeSd3diwKnUtfMMGLPlETpbHiK4rWG+Vov3Mw9p5MezPQzyXtZKEHCOEwOmdJStaxauhCWjad+856Co'
    . '4rexsRUMnA8Allrsb9d/ZLLvFzL5oj6y7AI15Ygxqk8sox+ccowcxiE+SwYfLgr0iwi+7UNLVK5xCDyyrY078B9WZsNYsg16LnPeGhHMcxwiU9ASmLNL8oDY'
    . 'YWJRF4izXqw2fZ9Zob0uL3ZohaE1RNWV0qJHEdVZmuWsb/lq9IybR8ALO6bsbUnoluFJV0IZ43hGcSyzIy7XiJes18kzcCh5rEa3l1W94frFYKWKgyn+pebQ'
    . 'Z8pOr5mt4hAnBWeCe0OLpHhCbi0NwTKWqxM7GkURNS49xOd5ckKNlLQSOmd+3eHBHYEPZg02d2EvJNywd6NYPYFkonrAHZa2WAm37T6ss3mAV8o7EziYpOoD'
    . 'AtO8V+hBn1KBtFeL7y5Krqv5IqrfcfeOankWFiLIfTSisPE4J3JE7k9YOorzBeZYjBljfMV9Y8xdV0p2lLqwJKO3smGz2l8UTbegx1T30o5vLAyg/VC/Puyr'
    . 'SQP8Jfi/NMNxPP8AuEC/Rf5mmkeLJnEDs/xAzGu68RPvtCGu9Bm7Jn5RYC2OIehlmVg4GNVyGkakq9QnKVQwCjK5gYOMowUaJNOv3MdaNEzmORb5GG5eYItu'
    . 'DlAt5i1pUqEA7pl+45nch6BE1r9odPlHFQFJ2uXVKUvafzKD5VLSXmsQSHZiVipqesC1PBcoNIeghXkmGxz6zAzA5gIC4WdSOAXYrftMGIjB16uYo3QZQoMu'
    . 'LEuLttHE2gzEhiP0/owato0E0YRzMQrozMeybrrTKepLCBRCMCVHpomqCQNXSNCK8gC91GQZtrKOLPMeRi2kcUKmY61sjGuMQG7FnygGjfoKUDrNkHzTRtsw'
    . '0XQnuI8y3bQ/wPvSdXzDr4fpF4f6WawIcU6yhxK3VkT1dIY0kEskO61XF+eImDtSljqWjMPRnhNk7RX6LjjmMhUF0OyXmXB6pcYLIMf7OCO/ZNfrDb4aW7n3'
    . 'Edq9IQipXVjGV8D0JtHFnErQhgCIQWGOKYauDxzCy44ueIBwibr12gjDmBkp4InamWb1O50UlmdlhURanUmD5b5pjb+jFRYrXg2JgdC1sBFQMFjxDVRWBxEL'
    . 'V5nONXyezHbfEQEvNwAMDvA0lPJDaG7AXPKAJT5du0pQKK0lB36rlgrwk05XPYqPEcuUdksCMaIYTyiy4xjN3j7cd37EzIwlzeEZcWZQW9ojlcXDQJtLhCMd'
    . 'YsUYMkXFs821vuo8PmLXaUxThOSAn2Z/UpLPjf2g2M/MuMJUKyty1Cbw2ttMOWrgJltHOKStgRchQb8oqt7PHrf1Iq0h1p6zFM4Hjcnyk6vmfY/SD9QwgtEd'
    . '51xeYkxvge8r1xpW/KJkr97ENsYdin1qWWooDikXe80nEXgbjwPJDBBPMv3zHbTXSUCBWvIZLjibmXXRL6FjNpvLi/BuR4e76R5PSa4aS5cWDmHIa0jvxhuo'
    . 'JXR6EWLHrv1ejSLWZRqMuWmYmsyD5alThA8u77wxq/EQG0qFOS4qPdTUfwJ2gufvN0m4QGVxh7jFybv4ATF935M1WgvdeCJ0ru0EQgRUHS2flHioL30Z9NJQ'
    . 'GYi4/AfksEU6zWghc3iBqH7krdI5OsKlVG0ZZbQ6qDBmI6yVsADFy7zFrF0NSPCXLgwYsvoWXHXmx34poIMvoMWLGH3X6TY8BDV5hohEgZ6OkY9WmLKWb1dE'
    . '9h09IENzuQ862fOFr2uGZxleh2vX5wNiM4KeKmI3jRQR2i3FqXjtFoF7xQ3HTC1YJYlsPUZoZbXKzEHQhmEswfECe7qioGL0vSZM0d5ibLp4mt5h+R+kZN2g'
    . 'SNOsZ1qC+zf1SkMbB9EWLX1YfSogXiIXBSVbtkP2fs4llzCyPCcdzaFUCMlgbwF2EHjSMDvcckqKoWiy+hH4Wcx1+zQg+iavgeiq/Y+8Vqaibw6Mej1rqdHq'
    . 'bpuhL6YYxOxP7GDEIRXeLHDzK0IBtOCOZLAKPnOjvq9oOW4yVnraLUY5KPolr2sB6YTJVmxH5l/OMcC3jPkftMhK1A+gwALrtiXsuPVBC+BUf65hCkomnlzL'
    . 'oXBEuVVehNXxGqVzCZQW2raVbMZHZB3DnXzNLKF49eHzHJeFXGrUubuNm1KipxO8tBRa6CLWmLzFgPWGQ94vSoRVFy5cuXL63KF/eZ6zDhDDFly+jHEftsxc'
    . 'oLHmBCpZLgy4sWLNXRoi2TEm1vvBWbKD5QnnIC7fHfzEqSuwbp5NY4ADyl6kHzGbN9F74oCIz2IqWhs4ItuMS5We0slnKWed528RFoMjyRnPlHPno8zkSVBZ'
    . 'CLJaTAx3pbli1C1rGvntFAmObljvRxHVoUpnmP3tBvMkGh2EXusLJoae15iRe/R6DDptD4np+52msmqHR6/QPvNfx0jiHRi9WVHrt1EdOk56QoiloSWrHO9Y'
    . 'sgSqEdcFHXj7Z6sstStJXVpEozkYlzgWVZvHeV4nmYcQua6MX7Wx0j1zZuj6y5nJLvtRYA6Z95mZenvFDRl5ebcxrW9WgfJLat8iz7Yl1QvMaYHZLJ5ko4US'
    . '4awZOmg+BQety4MuLFi/dzNhNRN4suX1Fmu8KUtZrl/BddCxY5mLBilQFR8wG0MxLAosdXciXVUYl+O15eV44gSWHdB4lwvvAckYlzoEzDyuvzGaNJiLFMjz'
    . 'MIdKrQeJk2sa/mLCKS0lfsQTlbmc3ncI82oLX5poLMJjm4RkriNiuoZswvSs49t4E93PiGAALfR0B+A6XB+F6XHXkmTAh1ZpFYrWLlnnia4aQZcX4qlSokqB'
    . 'cMEEOYMw1HSUsEkbSaNfUlKAQx0Xa/rBoGCLgRlEsXmy94W0j0J3RI1XK4j/AGNj4R/d5mH4r8pido69MMygFdghArDV0vprB6U/feAu7+u8R0f995fMbs69'
    . 'Eev7w3P3+Ybn6fMP0v3hufo8yz9X1n6f8wH9f1n778z9h+Z+y/M7P+u8r/d9Z+u/M/ZfmH7T7z9J+Z+8/Ms+/wD6hufq8x/VfePqVSv1cA1P65m4Px/qG7+/'
    . 'zBv1fWfpvzKD93zj99/7j+o+8f0/3lyD8f7hjd7+94cN++8o/T9Ybn7/ADP1v5n638ynT9/mXa/t8y/9f1lnBO3+4rUP33lf6PrP2H5lmv7PMo/T9YNuvH71'
    . 'miFO5/MDUxsT/cGsjBVa75zH1/e8x20hhiYF1D9cxglpv/cN+wx847x/XefofzEafz/qZrtBVBQxei7+su8G3TWtwnzUDPzPmowBuf0lFrDI16wXi5sEAC5V'
    . 'XlWCe8Mr+Ub5BnFXXdW/MPp1tYTJA5sS7VHzgyYhhYhsY3InrNXpUAOYibG+CiEIoz0TsP2k/lIf538z+Z/M5v3+YJ+r6wfX9XmFGf0eYVVQ8/6ijMhGUSG7'
    . '7aX/AIEugYG/S56IanTpBE/2fWd1/XefrvzP1/5n7P8AMwfs+cG/R9YRXL0Wi/IdRLEtgkXiXzNX9TBMteFksiARCVYbaalmQCRKrYhppl5Ee0uZJJoZ70mD'
    . 'KeQlBI7ZhoYA6Ql21rWL9rYj1CfuXeHAw+0jmOYTQEIHMGTtO8VrXdiNWX0GL0vMuXLly5cuXLly5cuXLly5cuLLgy5cvouXL6Fly5cuLGXLgy4suXL6LZad'
    . 'zoXlvgAodIU1IjaHWBWb71cMIeLMk7x89Pnp+qIIeme0ueOwbIgKaLH6q2CGDuPjvyxUVa7rHxHofAuXLlstl/CDFpaWy2W7M7ktv8Bvt0O5O5LbstylvLLc'
    . 'y0t8IW7S+U7k7ktzLS3TfadyHNL8y3MtzO5BcwVYnKl5aX1Jha5GMGR4DD5IJQt0KqLahFKZX2z99wRfhFfz/wAiMCdlb/UYqdJZdUm6wEJSjVR0mmz8xePF'
    . 'BZMxd5xHH/A6PxHwbf8AR+Bj/wAa638dwl9DAmsQLHHea7iq+Y4/eg5+Z89KM2mbyleAlkVot/4E2yUN267rLDpC1ELZaFG0DmDZtBfpH4V2F/rGv1wG0eVF'
    . 'AplbSpXQ6PWuj/yfhYfC/Ht0uD0OhGHUhCEuDLi6NUFtUuuDtcTjLUdVxEnaUfOJ+27Rj1OP6j9swkBoZj2tl9xlpsj/AAghzYOZdRzDWOWBSOSWddtOXET/'
    . 'AJv/AIq+Cuj/AMK/4X0Iwem8NYMpis+o33in1eavmfNQnQH3oNIWBzywNbaZ2XAxWtyzV6AxhoMDZrl+UXMTo5IwMB5nt5O0s8qvPc7Tz0Zt1uXL6P8AyqVE'
    . 'lfAfA/Ak0h/yOldDoaQ6HQehtyb3MxKllJeB2YjZqE/bcHwE/R+87oKL34/0NiPMfVSzUA1XO6X02A1Rs+8oEtWhNPyS4AbW1dq5uBBTKz3Xn6JfK/YO3jxB'
    . 'ZEsv3jOGWIdKj8O3/AjNvgehDofExh1OldGbQldSV9TZUvSXlQHWlUwqopKDeajgFYXV6GlQEmwsRnsNgqg/MFZYHNUacU3V7Hz0HM9/0nDq+Z8+Rql0HO0F'
    . 'LJF4a3mr7volD6AQ4k+eD3jNTbEagFXFGbZjiQmAu/6xP9K+4cy004hutH0Y9XSGkY9GHUhNosNepp8DjK0QIHQhHpXTjllfDXQM9KgSpUqahA4lZm/wrhNI'
    . 'JP2jaPvIZit8VTg+0f7mx1eizfpmXHmHzU/aNoNZV3JWDAqMSpU8TRgDZ35I89SzIf30lIAaG5fPY5YrlNrsNg4CHdcNhtP1J5m2GoKHIlIuBRlzLLzrDfha'
    . '2F2udcQLzVXKpPGZeaihNgFLq7oWXt1EcLQPhYtJVYVA5TF5+FBpDGx058QSSwGayysqRsuka6cV/tHZIoo02a8yonVOh0G2ggDAqq4ABg2SBTC03p34GUiE'
    . 'sb4R9pWbw+IxH5Q7NVlKmY7s9ikYbKB9oaAN1l8k2DJbtsHHaNEWhqYgpez1ggYBETWDG8fhlxBdiBtMVuKXiNiXLmbNPJn4KljnasgCqrgAFlGLc+pMvsRj'
    . 'RDo3gUM9LzeYsk2CnEG5eIEnODadnCfKWHZ9SexPonZX5a4NCWvCBF/OHSiA35g/U2I4ZRRgVG+6W7NC83AWg4h8GD88z5qP1vqdFcHDfM6EayhuTXsH5lxS'
    . 'oAMrDTCKC+R378Qd8DLQdi0NHL9V50y8mG+EfmWDFgNDsBxMCCfJUwYZlb45mef3FbId+OeTEsgEUtbNSDy8EDqIFYLcEcbWLdUEAgI7Jn1gGUEEXDcCakBR'
    . 'qBdS4MlHtFAM18AEMXTvczakBqBZ0HODeP3x15DnE0XgcQi0upBVm5cKxVQAXR5gjkbPgVxKtBhNGrRiFIdA/ITn1uKPInQ0FG0YVtvtAGldepAG7pbQ8zXv'
    . 'BpEjAsapVmC0oN2GcjCMP+5amAbiUG0BlCGUzKGnW4cForUcxldgBCUDRQ6BC9NYiaieZUY6bcSe0XOwLg0TgytJXdDzGFlJyQ2mXYMrDusQzIwNzVoyYuJU'
    . 'vPErYa1CTGZlHAroKxCw2Lvadtzyy7i0VNaB2qZlU1AZzhlxTKIFrLRLJu3M1dBFU82eN1sd4LZtOvy+0IEcS0rSL0O74jefXibI7kQn7ZtMmp8tuL9zj4f1'
    . 'veP9LefKIf0Nulb3RJCWUlgAWrFRgttqfpfSHPJRATWjeYjMVH9F8tYsE7H1HceZfMMRsF5nmN4uINim41VDSqHmGTG3mq7SZM34gNrRDlA+0SCxZlVK6GFX'
    . 'iuYa0r+C7JqSryDSWjUA3ZRZ2updEEo2LrHBIah9og0WVwRqveLSiRtABbCa3cbHYK1C1DdEPNwn4YIBY05M2ekqH6QtCcgx1u72mOTGcBQu60aMQoziL8zq'
    . 'VhfUakqs6waxFJKBvaTOBrzDuahKNaGijXmCUtcPHIEVKgGB6nPK6WdyETtKuEVMqtDqrDl2qFUMaOJkrp1oYxVQtmTiSzvSD4Yb7z8dWK0cZj3MFDSAAQw7'
    . '1BgD9baDBSZWC7SoV1G1dJlp1D7xKc8EDjIw2BmzMpEKlAAtOpe+AhVuEAHYVKa25iwa15qAd9ZYlp0tTtFYbOGW+3yuPusK12xs3TTdVuXMYJ4iGi3nLWvu'
    . 'jKyIAqE6Z7qjTEw9b2RGXsR+a6QyWUqgq0ut+0QqaJoaiLLNlRfOgRNZY7C1lNJkckREzYr2ogxW8fLZYAHO2GKeyR0ba0LB9Y6jRBaFSzAoj4jDP2YLaNrZ'
    . 'Vo5xBYcowCDA3/KXVs0EAtOhqVerGkj8MqQKNyVnaYu7/AxnELI37SlcO5VxHJWgumv+Q3lnIHj8xWtTwv5S+8ZWBL1lgo2rrWvxKIyF3L3JVAXq3z6QGXEt'
    . 'KuBD1T6/mfPQ/v79Cl/D+ssgsy9Mi9CRXFwJ/D3gJgUuq3RzB23CGrs+2m8rbAoNXYDmLfRoDYcH5lTTrEe8SpSrKoVu0RM80HuuVQ8XHwp4DwGYusKQnMhv'
    . 'V3dsQxRXKqvWUutdI22R7KAENAWqtiCb9ZQbRwogXpn0pDpPA6G4a8OuJXAeBSDWnRgC98yuJQiL3q61uaI14UTsAMC3nvE4teFpsFXQGsVntDG+jtNAbtbS'
    . '7RwUbR3VcWj2lfDxQvIUmmdO5MW6GbWI+kB2qUZJnM7Ybp1yExjtXQoMJGkNyZw2goEAaZ3LpNaNKgugOl4vNEDX1HoGzelXibcyQCVQ2TEZKMKh30t+5dWQ'
    . '6W06EsDq0oc62SujKaLp9095drbnEpQlp8kCbTRoQ/YhUN+8qFaCU1tL5shs3GjWIF13dMRVeyDaiBQUouH5II0SigXXiIocO5oIgB5p0YAzO0LAa4EHNPMQ'
    . 'MHUstda8EYEFblepWSrmBLjQiJXYoZW/5JWCEa4SP7NYErgBDMX3gBqumtMiekApqyl2ItgKDXW5pH6iBqjYcNbTNU1DewAaADG2sxbAY3cr9DMWlndGOxao'
    . 'INlax4Euhc1BTGLXfMQEVWBQvcNB294lWhoosBa0rLXsy8mIVVzEHq3s3DeXNHwSjgSML1rj5DQlDv2pYru8WUHBVLMqst+1eLU4xi5ZitToFcHP0io2wIFC'
    . 'ouniaxMUBuQOLjAWn3UwZ+x7RCMUc/ubHwr3/un77mfLJUH7VFbHF1G8xZNGHDvKmdhsmwj77S8/ZPuXY7wt5A1Y6HANoKYMuA/bs324Lxrr4D6/tEwK7fxN'
    . 'dxHo5iZ2ooUmtm8NtYHEmpArAKHlkjTKquA2ROXQNfeA4tEYFahrhpbLGjBKqJGxoaXvEI11aKKB1DRCoJ52Cq0KTD0WMQW0hi1t9Llaa7GECkoKY3Y8m9tB'
    . 'TVrF1WuI+aDTUVwe9J7k1mrLvZlol1ojRpDkcZp7yVYQG7XMgxVkrm5okBEMF3gVqoD6xDANTg66QFyyc2phpHI1Vbkf2qQ9BmgYGkSIICNWXK+DrLAlAFnD'
    . 'UHNX4ZRa2KOAHYAPSLBGqORHsWGLq4RTAChaODRnWotdGNVKbBkZLxrCTkmur2AU61cVwY0r9sIjlo8MUeYbe+FszxzRAboFVe9SnpVMIBN8mTiVZigh7Ngi'
    . '3XPvBYDnQIQdi4trPA4oJSimomM5ZuMK0B7KPrDtzoghLtWWoDO72n0qxAKUfJMuMULZEKTVQu0AsxGiW1YVWL3zBnaoRIDBmqxcRKWETNDKjI6TFOKEA4TV'
    . 'eG45eerqlFjNXLgNbgAoJaampk+9dpcTQIrqkWhijztCKeFxJlZMHBaykdZiBwl9mt7aZjacAG6rCWA4NdJj6SqUGwAPymmC9zmbrvDzpmZqg7LceX74AAs4'
    . 'CpdBfk/OBhHeKwqaV+x3g2f5dHsQwA4hoRZIfa/V6v8APT5qL9TeFF8x85nxiTWIdDUQdo2CuGcD7PDGBcFfUDntvHxbJb+y7sTMqYiqa9ho9dZ5lGDECjzI'
    . 'atCI1q9Egzq7GNi6IqrZ8AXGB5g2l+aAQbPUvtLprzDLrsM650xiEzydNRRTdLK0r1Gr0CixoqswtrciaEejCeW7PGPLBBS8Up9BjGyANL+Cc6urllF7oAGz'
    . 'jRppd81D1/zcXNikSrGtDMbSQce7bAoPV9JTqrgGvyD9IO4jMC0HO6u6stKS+9WGVLHFH0jHJUush5Sm7WkURE6VJYvlQviBc0rqch2blgkLyA0lc21S+CyK'
    . 'DUr2tCPxA3pVVAKrrebjhCUe4AW+0rcMybTaea2A7e8zboLZqQcgdaoN2CEm3v5jaV8YwgPna92YzbyA9kMyQPIyV2gy6eI7uucFXOzSZ2Zo2FopbzZftEr8'
    . '0NkKAYFoOdYYFfKaGxm9sxUOhczhV86+0PC9hQ49EBilCAo7SrUgmDxA4liIkbQui260JviSiKb3SvYmVrbYE4ABe4niUOIzoM5d05YBNQGTyg0jbNNeZ6GQ'
    . 'R739o7EDAphpVLKvVdLgKyWIe5ShV0w9oaO4MgodBQLzntKoPwoJS6p4VxwwAA4zbvG6lq9W7kO8aZ0qBV7MwbMWKpPNtTUzTFAHymhDMog++ky8MsPQuVxw'
    . 'uCxjEZttUGgZVTEeAIwhS3UvgYI3Q09IYzDfUEAfrO3VlR+/90P6W8+QR/tbTX0sba5OXJE6MoGRIzLKFLbo46Cy+JQgDKsyC2ZeUXqg4d+I6Bo6k0CFhoDd'
    . 'aR3yCAqNgxRYYwY0630oE1G8xlWlVwDDA0xdCA0h9JckNwbs10Y672pp9DYDAAS5cuaTAWFAD2xLuvdi7ioA9i6xcUsSwwrpNmuaQI5p248I75XdZa6xnrAI'
    . 'qFm0osQ0LL2uNdcSS6p6CYaDi6hp1uXLpmcTczl3nZwxqCK+ly5fS9mFe+FCdEooYGh5uLuq9WDIqHlS8VHsX5M793TmqIzKz3XYILFG4bFvLKXVDBQNC2F/'
    . 'W7Wby5cuby/iv4NRPWR1X56fNw+T7sCyZP8AS5k9EqxpG7NoLMFh28nfk6E/M0ijHSd5cvB3jGW2vU603jSU0jAxyqDOd6oYtRXDwGDZigh0HpU4YMH1d7gh'
    . 'CS0gHuNkQIoBZoaLVO112gBp0vpRbR4tRFx7kQV6eyxtW1aaQEBWA4IYDxGGsaiWqMJEP0VZp3zT3IDQNEB4AA7BHPRd4PjyCsytbM2hqndu7lXO6YzkKUO2'
    . 'l8sRd3rkrKruzSXNbrZcVd/YjJfmAUPQhos0oW5Cz6igXdAL9Ie5sAX9aMW8tuDMu+oQmk3GaKRMfJlHZHBrUDBe7q4vSJNpcJfWpcoYqWG43HwjbaB87vrB'
    . 'lypSu/7QEU/as/ecHwj3vugjfOEX7W3RXTPVmukwSm+TJE2T7U39IyopoVT3j9Bfe1FvPxPTb4z/AJvxX1fiP+bK+E66jzLXyfrL6fr+Z83Fg/S4pQUv2uLL'
    . 'oxK2UJhJR2tyvXs/WWTiDfa49aM2QvuEvLvQbT0fdiLVtS/hI9H4r6MIax/4vSutf8DrcGPwXDqfEdPOV7ScHiH2k/ecHw/O/dP33M+ai/Y2mp/9Fy/+L0em'
    . '/R67/BvKlTb4T/jfw6zpQ6Xq+Z8/PCfnOg8y+pFF/AZcv4a6E2hHWX1v/lcvo/8AgPgPjIS5cuXDrQYwweJ8ni/c2OtdPnPun7LmfPEf7G3wK6V8N/DXwX/4'
    . 'CL1fjehH4Nuu0JXxX1Jc1k/acsIZ9fzPm5+n56NB5f1I+plR6MdOqEviQliizkvUhzLOSKcl6neeei0XAMKciJ2ha6z2gWQjUSkl/E4lnrLXXqzT4EKsSyyy'
    . 'r7kPRhyBZyckrq61vxLUyGLGL4v4UgtiyyxznaFqAVNAFqwpBSgaR73pAiwLLLEs5OTvL6IoBV0AthTQbXAG725iIhsRpHUe/Q0+A63L6HQU+Z8HgQ+0h/Y2'
    . 'IfB8590/Zcxe9H+hsj0f+LN5B7U6AGrFis0OQXWHGOYKhBlpHL8IPpEr8apC8duPeo2m4duoy1K07THqH7A4GFFUIVjuroEQC8Qa02a06jLWuvbKJsd5rO8H'
    . 'WC3szpLUWCEOUDSILMEapxU35Yuod+PWPvvLh3IHEEE1u0ed/S4I/bEHuCj1l3naHLpCkLYQeRTPpHYRpL5gpOguitO7a9KpIBnnVwYnKctbwBxSr33Zd5Ig'
    . 'kGFrEtB0vtBtKQIb1Xb1gWAIAs6Ct+yNnXyLLcvU7wM+fnDA04yx2CrI2Y3VN849i43LVcwu6gMaO9O0SuhJi+uQ0eDMuKzWKS/JAChgAtXxMhqFXSyjoUa8'
    . 'xt2MxVC8Gh0vxGosx2AYfI6R8Tti2rWoOtmKzANILVQpb7ttdD0iUfaugvTd4JjlcPY4BqO0F1TTQg1RqhLuqMdLly/h1E/dcvRy6/mfNkf72/RXvlnyfCMe'
    . 'rLiWwvA4m6vLoRXn6No1Xv2hvv2OnQMWVGuIm8UwDSzGNvW7lnokMRII2XQDviJrLsvTCNjIHZgjLCJdujakSDZOpOCLo2YLecww1mo8ilZpYm1wQjcLFrc3'
    . 'WaxHDybnm/CWBXTaZo50qNvY/KGj2oqUW5pRyOINSqTY7gdxMjPCBYY7YMXfpGMnScEGBqWlRMokoGibsgXSmCBGuP27wptmWjl17pDvcK967poueyEtnaH7'
    . 'krj1LzVW4HzphUSABanQCWqOpy2B0NTyQBxlKACztrWM5lk2ylUgwaii9pScdMAVC3i2Uxl1yap9TXiITeBVNgsv6wHeAhqrbmSBskqZAK1CMg6w88Ai9Q9V'
    . '4jWLa8otY0dfZgxH7byzlz7TXHLrORHcRsYE2KbllWVrG75PpFA8rH+EAdTceUImHqUyzbYYsyKsEpQO+8o/UjbQtrwPvFaaoCwwzqG9aQ8BnmpKeszAWW2R'
    . 'TiijXI8wpY7QBmnsFq9pQJ8qNWu+frG7LTittjXZfjmYQXto1wHaBAVG/Sng+cYHJtqmaHKr4D4CDFGaHg6X+o4OldKnzn3dJOl4ZYnK+RE6MfgejiWHlpQW'
    . 'lr9ykyca023N5cspfBtPQLpi7Adq7x1sAFAA7hQveI4LfdaB8p7MzFsIOIDYQElRAxUVCPpfaPyK3atpTW3NzHMBBs0N7hhhh8YeCqgbtSFBBODX0j+mhxCn'
    . 'zZXciWkWnhjuDUHLBolUKji+AYrtK9ajlq4nn9Ki8L2nrQmg1n3iPczSkKBV5a8QAhp1Zu3GStql+bjUFNU2rZlxh1TN5PnBDUAPAVZd3Hoxr+xCIFLvV/Ii'
    . 'bt+oMO+RQ+9wHqyKvGvJlMaVGI2s4CWFv77TLezAl1+BTmFDy6jVN92rrvM8AQYVEeLX5R2S3lKdHQtuI0e1uNdiYXaSBWitwPSNB7BrMBXCVUJBtKguTejd'
    . '8VvN1IdnVtwpLEgrUJaV1RHYgcAKqsYm+EStnJQmBo51mO7alV+iqZ1oRGNYMq1TE6HNSysKbpMJK6kS098zHBMSmrReQrnM2xVRWlGl3a9+0s6AElDXobiM'
    . '1CNvt4Ehs5iFIlu6ZacyjUNdTRNrx7QR21Jm2bg7wMIkdFhHdouJ08bJZbrQLbADaIMUruXeq6kPhwJie596HT9XzPmyL9VrAyx1vBjwkEerLj1F2yLW5qdm'
    . 'GNmtvLU57xoMzh2G3hV5jzXzwBKDfVxDUqJdXFcIUwSS9QUfJRj0jGHGWHTjRKwb0SgqrwAQb6Ve4EajE0WgKcuW2W3bbW2nIVYrTM0ZDd6ChvFUS90ko4Ar'
    . '0K4jT62gKWHLq3zD+d6FSxTtAJDIBUyNKQztBQ6UQtBK98ue7BFK5iaOR1zONOK0hv8AbWBpGgV0TSr1uBn7Y4XovsS4Mr5C0t2cMwW4/roNmmX0VMh8QAKK'
    . 'OemJaqwdht6urKt8zvkBrRUIpiWmAWroUjMOUocrIXKpeNrhljeq0rhnOeZqCnmoockT2uO7+5uQPAH1jj+5QsNbrRvMcCGDDOtrk3tEVaFvAuXvH72qlAGa'
    . 'BQoMYhma+optBk3uYAzwvoTZaAd5Q3gqeouwBV8RU7R7KGjvTZfaFyBEG04G99+0UA3cYKBrZdN2b9WwH0dQVg3avzalri4db4NCxVexFkcZvRQo+IIMecAD'
    . 'g1tdCFAQq4YSdh7KJoa89AWvDpG09BtFqdtWdpeUgbgiDS3B2SUkTK0KaDmw+cDmQiKgsasVHfSCuU27cSgxJhAUYaEPg36iWbo9eP2zQeJ8jn6jg+FVwf6i'
    . '/S3l0j3uGqzfrf8AHRH/AIXE6OAMImRlUqgPQ3FNsTKERWTFqwq3ZgCJWqA0D3zusFucwDcH0i7xp1B8wdgPBLLsJ7kQACBU1q8KsYhlEVQvd0KbaTd9ghfx'
    . 'VFdoI5bPEVkcKgLLVUHOLX3Ziw0CCOlBjTHaFJQsHapN6LnaHV6Sc5QujbL7QkNVGs1VcwHZ0o43QUpFpevLfuOrxxma0YCjunh4Ydakb7eqHTzNzVW1qJbd'
    . 'F81KUZWZMoIjeHVi4mOHtESLgFzYWMbPeKvWzijave4UKADsVKtYFALTDc+8Derlg1e64zDhOA6OiOzn9qP9Ri+lNkyzrM8ubzbmVWeiF6D6R0pdJpEo4clV'
    . '4WHUEA0XQNgz7sauwDwRmShSpE0YSq2w2i8v7iEVfooAUA2AoCBpYY7RbJdaY63CPwCWHFAEzoEHp0PtT81Pn5+l5hwXSPF2Ux8yUoERg/4MZU2itYjkNRBK'
    . 'JU57gVPVUXtUy6ueiCjEV3sWZgUBGXL6Nwq9MHM1bPbh3re6NJW0PIXMcyjeAbABQNKNCLeWkGGVBgcUs06Bg3RSPUmkCKA6hp6I35hwFmriDHuZddg2Zrfz'
    . 'JPViqJtfyQmj7TVP+Q9BjlWHVLlyr8MWU58Rdw2ZHKuvRfpnBCynPhSazsQT1Z8kRcBTbm32TR/4B0zsA8HbqfYm8MS/U2PhsX5QPnCBNl4YzGXUHpsqjD6c'
    . 'ymJHofFv1qVKldEldXo/DVdLl/FU06nU1+F67/DUrqdKldQEyoYb53R1uVbgW4gQ9VSfWe+WfPQbDOeLP3hgCwRETaFRK6DV7JQiV/xfg3m//Ej0fifgetSo'
    . '9/iPi26EIfAfAEVEPsN00BqvaahrHu/x7RMR9NiewBmC4NDtg6VK6CXSL9dPnUYIUXnJp8oxU2YZjDMX7p2gvweNDyTXZEn7qU6+2z+HP48/jz+fP58/gyzH'
    . 'zUG0kP8AdQTJX5Ta+agv5s/uI6nzM/qZsPcxLX3MT195E9ffQ/0ERw9ZrAsHF7yWflQfRfVB/wAqH+hi9Pcz+tg2jeuP+vn93EPy5/ZxHX3cS/Oj/uYP+TP7'
    . 'Wf28/v4Lp7uWH3cNtvVP6aDYt9Ur/In9vP7aH++n9dP66H+yh/tpSW0+U/opXr7+W/nSn8iB4fcQTA9UoerAnga/pETq326EhhEeK33Oj/D59NGKSKuHOsPs'
    . '0eIVNN7E2Yxcp+z2Tc7RzGrUdTtxHL5Urmqe6n+vT+26M/pp/Xz+/n9PP6+f3Ms/NgunvIaT3UV+RFOH9U0BvXP72P8AqYgX8zH/AFse0wQ197NGXriOEHu5'
    . 'V+fOL38t0X1wXRfCnGnqg+j+qaIvrgm/I0kgWAf7qIflSqIPWdT+XAa+9n97P72f2s/oYLo/hTi95D/eS38iDae667JfsH2g0SkuRkkcsw6SZf3Uq19/Da9R'
    . 'zm93EdfeRDUPKlkEPMFdn034COtKvmPg7QqOkNhqXu66j6esKz1s12mr7/TrnolhBETUZVgULc9IeCjXZNk7dFlyVEBxo98f9BFdfcT+kwGD+k6I/rJ/WdOB'
    . 'flQDT38A0A84f7WAmPdQ2/fx/wBZP6Kf0H5iv50X197FXPv4pu+uK6+9j/tJ/QSva9Ur/In9FNC9/B6e5lf58/p4F+TAdPeR/wBpP6if1EW19zH/AHUd33UX'
    . '199P76f135n99+ZXp778w2R9U/toBoPqn9tAc/Nz+gin5E/v5/Sz+8n97P6mP+jipT7+f20U3fVD/Xxb8mL/AJ8+apaXnoDgGZp8HF23L5mbP1Xl6sN07nHD'
    . '0PyWNpk8inQdz6eIso4izPM0VeFI0xMM/wCyjLP+5n9HEfy5/cz/AFWH+0gf5cB/NgOnvoDoPqmjI85hAfXFfz5/WxXVYP8AtIvr7qLflzVH645z6rn9nAvz'
    . '4Hp6CgOnvoBoPqgGnvIaQ/XNC97AtC9UD/In9xFNfcSz8yas/XFNX9cW/Pn9nKPy5/ZwPT38D/Lh/tZ/ayvT30D0H1Q/0Ur/ACJx+8n9HKvz4/7eYfu5j++h'
    . '/q5/bwfVvXP7mXfmRTVfVFat5nVb6iPEjVVsIS14l+qllYLllzK+r6RZbCqcqzeVM9ROYxsD895hnigMnCfb2lNRHdep9olalR6vU+M610qJ1OrCMIf8Ll9T'
    . 'Xow6Gv8Axvv/ANKjsE0AWswm0Ww/W0JfbK+kO3wDTYyutZHiuTbs+kVZuEd3f2icbpqI9yKGL1YxiR16EISpXWvg2+Nh0Or/ANSPxvwCE1QhDodAu0EXE4lF'
    . '25exKkA5KcQD7Qi0O4Pzcvw1HoIst9QO5K2wU0/V7xpcuofpkPaLyAeT8R2/kQ/j/iH8L8R/0D8R/l/iCf5fiDH4PxP8B/EQ/wAfxE/8/wAT9c/EP5/4n634'
    . 'RP8Ah+IJ+z6QV/d8oMWU/riKfq+U/W/Cfp/hHa/d4n634T9z8I7H6PEF1/R4iP7vpP8AEfxG38H4m6+R+J+4fiI/4fiP8D8T9o/E/QPxB/8AD8T9Q/E/SPxH'
    . '+X+IJr8v8T9w/EP5n4jt/I/E/cPxEf8AD8R/kfiJf4fiftH4n7R+J+kfif3j8TJ+D8T9A/Ewfg/Ef4f4h/D/ABP0z8T9s/Ef4v4n6p+I/wAb8T9c/E/TPxD+'
    . 'H+J+0fifrn4gf8PxKg0cQRyIDQE8v5YVzvA+4xVbW3rXQUyYh8oKFHjfszHh6oO0F9mY7z2XzGZM/u8TH9z8J/Q/CP8Av/hP3/wn9z8I/qvtH9h9p+7+Ep/d'
    . '9If7n4QX8/4Q2Pf/AAn7X4Q/2PwmH9nyj+i+0P0H2nD+jxG6r6/hH/T/AAn7H4R2/wBHiHLfrtOT5X4n7R+I/wCR+Es1L9dpxfo8Q/efafrfhDkv12n9H8J2'
    . 'P9do/oPtKP0fSftfhP0Pwn6X4T9b8IH+z6Tm/Z4nbv12hzf67R/2/wAJRu/rtP3/AMJ+5+ER/wAfxP3fwn7p+J+r+Ex/d/CG/V5/Cf1fwj/q/hMv6PlMmf2e'
    . 'If7v4SyX7v4T+5Cv8v4T+z+E/pfhP734Q1H6PEM5b9OIN1IqPyaH2lEQUx77V8FeYhW9jA8BtM9KgdGPW60ny7GoBpX5R/20/vJ/bT+4n9xD/Vz+7lP50/rJ'
    . '/ZSz8+f28/t5R+VP7CUmPfT+yj/sI7nuJR+RLfyJR+dOX304/dzl9zP6mf1c/t5/Qz+ln9NOb3E5/cT+wn9xP7Gf2M/uZ/USvT3E/oYf6Gf0ss/Jn9jP7mf2'
    . 'HRH95P7af1U/qJ/ZT+2n9JP6Sf00/pp/TT+m6G/pOtjf0kX1X1TXl5Y51z/xRWKPaAUP3SVae6j/AKGf2U/qp/Qz+xn97P62f0M/oJ/Qz+wm58xP6Cf0E/oZ'
    . '/QT+gn9bD/Wz+hn9lP7Gf2M/sZ/YQ/2E/sIBp7if0k4PeT+tn9DP6Cf0E/sJ/YR/0kP9BP7CH+hn9bP7Cf2E/sJ/YT+gn9RP6iK/kT++n9dP6Sf2E/rp/XT+'
    . 'in9dP66f3k/vp/fT+4n99P6CH+gi2r+qN233X8IQ6v8AyE065melYm3V+A+LMIwj0eu3/F/67/G/8n47f+GOtfEQLheWqLI0idah8W3wHxP/ADetSulQ6HwH'
    . 'QXK6PWur8Il7fAw6PwMubQ+Nlwlw638RN/gv4b6XCbxfgcOegfierL+Pf/t46Z6GfgFxOiNALWGgUcOBr69oBgXuwadqhsbZD6x2S6ijEpj/ANz/AKP/ABrq'
    . 'fCF/EdH4hL2hgxHq9Dqx+BhHozbrUrhuVKlT5ypUqVK6V8DO/EHEVdl07ecZI8FNKkaab1D76c3jaNdbMymyXHWNcKi+zLRoHVFVzC3obxJlIIu4GcU3BVax'
    . 'DlgslwBrHjI2MnSzVuoJBJKAHHA1qTGpRsDTo5mWtXRoC8FzKRDATVeluFiBBbtIdy5wupLFMCVopaUqeUrAJY9kfWLsXdApXl5MStmVabNKN7h42uzVzmU0'
    . 'cx1lSDdnSPoZSimtO9TJqyd3jWkVgW5qgzNaMTQdwzCIoNI4qEWhK8gfJUJ0pxCUXT1ZaZUAHK3lvENa3gRzirxmCICusaMa8h9IwsSswzgU+mYkx1cFsk8j'
    . '3g2d2F8CMQoY3akQqzpO0OMCZJV3a8bMFuh6wUFYFUdK2RSJ2AirobtJ7zXe64fvMNcYqivLtGCmChfZ3IyybslRcJj1QI3W2j3jU5xTNdmaWhususG9cMLk'
    . 'q2zRqvB3ZX6CcpYEfMaBcgI03RVqa23qVNcxkCm9QFO9SjjC0XjNGSOrM12IH0PiaWHRk7U+3zgz1r4K+CvgemnRh1P+tf8AALhjSPVj/wAAV7Qxp8T1uMv4'
    . 'D4zSJebQD1R2QPKf10X0D1x2Pez+pn9zD/cz+8naPVFvz47Pu4/wALy5j0qUIAKbpeWpkEqjSWHbOksAgronlRAHEtkHllS6fMFfB6ZLsBmCsxiAXQlYtmo6'
    . 'pfmVfc8Ri0tFhaE7N+kvx92B6Wt7jX0qDbS3VEa8OGxvSoi+8ren9A2oMUiZ4lm9qytAPqRfWXjwrVlSniUxL7K6EfJjh+cqbo73NL0BBaz0yWMJPfMopAnB'
    . 'TDxKe79IiqeQOKGrbVcBKb3ntTm4V4xC5xh0BLO4yL8sB3hiPgHejpzmWoDll3DXIseq1k8cBa5vHe4hYMHhOPsw2ArIfAPnE0rSCMC2iijHulB+BADW75j3'
    . 'lyvd4Gla0zT6sYkgusJXGtko2GA20LqNcgF+/aOopm/YsPvgTvLY+EQwYaxequYb/XK1Zf0aRyN2nTvkdyINbtEKI7aB4gpVC/uhVudWppupASsDbSAd9X0o'
    . 'egqG91JpTuO5Chh8suWVpv6Q4ZiCCaCwHPdItonStqY0GprrLdtsVl691rPi4+W7y40o5uWeBF0PAMUzxPBuUptjCxo9iVg0I4Kq+/aZE/siYH1pvaDQaz0F'
    . 'Mneq9ZYNz4hYeXcq8eyMoIA1CDZu/NzneEIaDqrUQ/OUIOY33NOCaTXBdf7GLrKVC7Io+cQHY7XlxUEQpUfK/m+szdZ62OsOY+lQBUVeZ/Xz+rh/v4/7+P8A'
    . 'v5/fwHd9cP8AbT+nn9TLjNu2c1c4JTqIw6bQ6v8AwP8AiFwK0/4Y+EMwxKj8W/V+DaXCP/I+E+APg00gkRUACaYcMv1SGG2t01zLdmF94uBCZQb3FRaQ+kCq'
    . 'q3R1Icyji2rIc4lJWjxmVTaqDxKyrLVQWgbBxLh/JkICcjrFmTEAs20GkCpiK8eg3uajJkKDd3HWNuMIKtLceWGiVxvqnSA9aEUStNtNpXOYMCaAwBxNdYQt'
    . 'QyINMG8q4VcUuqlpCpiobat2+srIS+YeHmWqtXCrR3c+sV5jKELYauhuRMRTILdDV7x3DbPmaTWVWcBPTVDV1lu6wx0VdYy451hNAmpKimQWa7QmrAGNAzUx'
    . 'pzFbLFXWDKLxAawEYpkKnNFhWWM1rHqUcgrg2jCUbfoTYnrK+DyTbvevzi6iDbuag2xpAJDpkbq0aume0GwkALSwb946xUw4viaotS7XCp3EBtSFCunrMkGk'
    . 'KvmOekihgZeXMWX4NTodNJfw31uHV6H/AIzMMGOj8L8Rd1Kr4nqRxH4X/jf/AHf+b8dy/i36X/4d/wDgYMfAdBG8oOmyOXXb4jo/GfA/CS5fwnw7dSCb9c/D'
    . 'fwGcECiuj8DNvgX4KlRh/wDWx1P+lda618N9Llxf+BGHV+B+DXqR/wC51oMzT/jXWr0lGnw18FTb4W//AIKlSv8Az1/wqVKlR618VSpXR+CpUr4z/qypX/E6'
    . 'V0eh00l/CyvgqHQ+AlFLr0fiPgehKv4H4mLiX/0JUqV0JXQ/5sOlf8K+OpXxV0CJ8FdSV8FSonxnSviqVKlSvh2hKj8df8agTeV8G0P+Ivw6PSox6/mf/9k=';

/** بنر نمونهٔ سطح ۱ (کارت فیزیکی ✅ / اسکرین‌شات ❌) — همان تصویری که مالک فرستاد */
const KYC_BANNER_B64 =
    '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAYEBAUEBAYFBQUGBgYHCQ4JCQgICRINDQoOFRIWFhUSFBQXGiEcFxgfGRQUHScdHyIjJSUlFhwpLCgkKyEkJST/'
    . '2wBDAQYGBgkICREJCREkGBQYJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCT/wgARCANHBXgDASIAAhEBAxEB/8QA'
    . 'HAABAAEFAQEAAAAAAAAAAAAAAAECAwQFBgcI/8QAGwEBAQEBAQEBAQAAAAAAAAAAAAECAwQFBgf/2gAMAwEAAhADEAAAAfMR6OcgAAACkpaSm6Sm6bKqzfoM'
    . 'elvgpmJhBMhMgJiUmYoW1SnnwBEpRMRVEGdJiYCSJQsoEhETAJIVytASAoIAAAABKBKAmAABMAAAAAAmAAAmBMSImBIAQSAoICgAgkgUAAACgJQC5ZTdmd85'
    . 'J1hVE2TKblXFeuc1s7XG5Yu4vTiomjHaKKqM9IpmnO1M0zaETSJLCYFNqjO6lLG4mDUgEEgCkipTdJXbunaVYl+lVhwvllBzmIkESTBICTMSMaujPMTMJiRJ'
    . 'ZNqqiUM0CUTJABILi29n6J6Nm+Z9h0DNtU3x89aL2nxbWQ1AADIxwAAASQ988lmudFyAAAAAAAAAAOrjlXu3hKkTYAAACSFAAABBJCYoAAAFTEhVd1mKjfNK'
    . 'bEpuUpuZqiu4m5F7fK7lzgdfKoUc+6lGekUzTNRCJuImJqEpaVOPN3LRz6hKBExNpEgAAWyLZmM52t7KMK/SqxIi+GUJiUElAlABExKTRNmZDPNIJipBQRBn'
    . 'QAQCAJgOxztLnXvs0ziikqabSV2Hzr6HxlnON7odQLAN5o+j5wAAT22dm+dOv5uvf/G/ZfGs3mUxvIACek9TzfBxYM4xth7ttJr5hjfdtZ5W+gPI45sagDsu'
    . 'N7GX1f54+h/njNiY2m86xs9YDojnVyghsLpqzJMZt8CMdtOiriXo3nIACBUwAAlUSqLldW+YawSJTNymZuUqrma4ua5VbPHdfNatTRnoomnPSIRnalE1ETE0'
    . 'KVmxbjHaBjoAEAQLUgAFoLNy7mX103qMG+yuxB4ZQYlCJgQCYElAmYtpEGeYJISZgi3MTQSgBIAAB61peS6TGvVOTxekl81030LePnK99A6fU899P1PKy+of'
    . 'PvpHkKY43kDpea6TmwC57/4n79jXzxYsNT6A826zS5133jvsfjyazt8HszxHJxPovU8Bn6TjN8F9xyOMXxTouc9Fuen5Dq/Pc69Q8g9/vnzj9BeI+31wHQ9V'
    . 'pY+exvPY6v1/zrN4nr+O6/U9d+efpag+afXu5rPOvKPpixZ88fSFuuXwDT/S1CcBsuuivmztPXLxznBeu2LNRxPqluXm/FPWPJ4CgQAKASqqLxvnI1kkJTYq'
    . 'TcTVFWszUrvNk2th04U4VVuRRNGeqmac7Uom0E0MaaqsHPuE1EwAAggBbIABeu7eZNzXumLeI3VTCeOUCUCUSEECQETCxbM4CQCSbFE0yhKAEgAACqnq5e87'
    . 'tgY1sNH5Vx1np3K81Nlyz6Fu18p7/I9PPDeU+oPATnhrIHS810vNAGZ9H/Mvd5u0xu8qlzPG+g8yroNPjtZ7n0vwT3jGvGt77NTVjyvqOCi1ovYuerzTv/P8'
    . 'iz3/AMh9P6fN8d9Yt+anI5Go+kjnNNs/Gaw0Ln6A4PK9LX5o9H9IvXOl4fD4hfQ9B3jOuQ2fP51mdz3oWGYFPnHpUaSO05/UuYXEwdln+fjqd154TJxhQAQK'
    . 'ATFwi8deUJWJiRKbEqrlVFVwrirWKrlOx3xrwr+LrlTSp591E052iIm0TEqIxc9JoTjtAlAEKAIgALZRKqq7uuyuJvqrsW7c51KU4ShEoLKFVIgqgQETEi2i'
    . 'YCRMEkElCBNAABIkIAA22pS/Tfjmoxs3Toak+qeV/QMvQTSzaeR7Dh67TkNNqNZ0fPVU0CdLzXSc2AEiAAAJgbPGxUShXqPmVEShYvWZEEL9hQAE9Ry6O60G'
    . 'kikxJtLevFVywjYsBVOfhQZtOICQAACEiExQAuIuo6c5FhKkpsSm5mVVwqiq5Vxlb5XMq/qenkpomjl6opmnPSIRNQJqKGLnogx3CABCkwBCBQgm5vdN2mb2'
    . 'qqptOl7HiM8aogxKEsoEoEhZQJQskE0KZiYJExNAklIEoAAExMSJiSAAAAJnvZcHsO1+d836Ojl+l3m5593nhkvNiwADo+c6HnrAlK+j3jmXTxrHMumk5h00'
    . 'HNxVTy7FdZZbfd6zr9Hs9WWp2GVLpejs7TeNZo93pM6obbIl0Ne36LWeEjLxsapr2WZZzzeaZaWw6/U8/qq7qNPpOt0Wplavf8zGPDcRqHSOnPm3SDm3Ro5x'
    . '0kVzk7XVc+gSgImsXYdOcixIiU2JibJlNzNUVazNUXtc6tvQ7eDGwlPP1KVPPpETTNqZiaUMXPVBjsiYlAAQlYIgFAAujfolRbkqphnnKBKBKEszATBZQqUS'
    . 'Sgk0oQiZkACSAAICgiYAETBQAQFTA9B7Hw2Y32Hq9oe0bTyLQaz2nnMJQAANpqyggFABABJ0N/lms9P1vAbDtz3vBUU8unb8bldRcxkcdhHfU8HNeivOidBv'
    . 'OCZ1m4kdHLsL3Oaned9h62rGum6PWW+3HA3HC0c+nUY+g7OnJWoxYSzoAATYAJISITUkXTeAskmwSJTcpTZMp1ma4quK9nRe7+GvX5GsmqqUcvVEIzpCJVur'
    . 'Ez1iDHcCBKAIBEsokgKEAXLdK9CEzKBKCygJAFSAkiRVKGQEgSIkIEAEwAAABAAkhIgUEAgUAASIJWEiEiEiEiEiJABEkgMgCSCSCSAJAASkJEJESkhJISIk'
    . 'ABJCREpSJlUKiUzMlNxOsxMrmJmbKZmbIVLImZsiZmxMzczn27/TzV12rO+FrHOPtESxExNRE4udxRMY7wmJpEwCFmJRCYWEwAoQCEClBuUSJvdVz+hpdjRp'
    . 'MfR6Gjl15dTPKq6pys11Dlx1Dl1vUU8zCdNHNDpJ5odNPMK6eeXL08c0jpHNo6WObHSuaL008wXp3Mjpp5hb07mJOncxEdTHLjqHLq6hzEHUOYizqKeZiunn'
    . 'lydRPLK6qnlx1LlorqnKjqXLpOonlldS5YdTHLjqXLDqHLk6ieWHU0czfa2Gr3mdN8myMefn4SYAZW37Tn8nndrodFnz9488Xp6G88HoU+eD0N56s9CeezHo'
    . 'Lz5XoLz4egz57KehPPR6FHn5PQZ89k9BefrPQJ8/HoEefj0CfPlnoLz4egz57NehPPlnoLz4egz57B6HHno9DeeD0N54X0N52PRXnJPRnnML6K86S+jPOB6N'
    . 'HnJfRnnA9HecF9Hebj0h5vJ6O84Ho8+bD0mfNYPSp80vJ1vIdP015+VNnrL91A2BQJtVG4no3el2XJ8fth2/Pyr3mfVoHW3sfX4112BfNoF230+VEDIAAkgm'
    . 'oSaJLCUQksSAkhN1bM7O86aaNzfa590tLWgy87AL7X1Jl4bKMCNrq3OA5wmLAQEhIhJAAQAAAKBBA22pmd+z4/psPP2tFJr8022p9L5/OyfO8/SziJ6fTBAB'
    . 'JEiJBIgEJmoSkSlImZSmZkpmSUqoISWEqhMCQIkhIhIhIhIiJERJYTBCYWAsRJYBCYUCSUKt3OWhegbHn8zy2PUdY1wUbLW9PqxudOs9U8r7jXPi8pExf0QJ'
    . 'QJueq5XsOX2tFq83C14V6z1c65NU9J5/2fMzsNe9KcnfXhyvKdbh6+Zy8VR6PyMBAWUSqVTVM1S3QnpU5l6Nat4fZbnTmRXq7VnQ1cfaXsbHKXjaYtqq84s1'
    . 'X9c8GDOXR6HtfqeTF2NNf2PPToeinj24LaXsD899TAZFjhYTCQkkJgBAQAAEABAoBEkgG13XO9Ry/RcWOn5nI9T8z9C4/n/NYl1+5EgCCQkkSkEoSSJkkKlQ'
    . 'qSJmWYVSlM1Sltcupix0+0eLh73eRPNwlHeTXn1PoVh04SOxw76OabfWPXbDZIAAhIpTEsQhUIupiJUBEyQlZETKxU3ueO06SI8n4+Exngldas8P6Hjb9nk0'
    . 'Z2B6v1+66fju3fF81GvvgUCbdjx3Ycvuc3h5mHr5mT1vO9Fy/UvWPKMnHs9X849B2nT8trZnyx2xYpnl+05PH2Wt9X8/gXyiVVVXna3VVDtTE5e+PUU3eF1x'
    . 'vXt9e+38nSXNrHv82v53sdR4++kbC78r2aqvc3/Tz52rp7vo48zf370c9Pk7CfRzoy7V30crldqubu1W5zvG4j0Dgvi+zaavZa35H1SWLESSExYCQmESrNk2'
    . '/Nz7+ML+eBBt3o1DY61iReIJCRmdPzHT8f0PGDr+az/QvPfQuX5/zUdPtxIEhMSiSwSJSymUkTM2UzJImZEzMymqqYpnI6aeXWb2YfFQpvKqKYuqqYpWqKYu'
    . 'ppihuquxTd29dtKXp5e31uunu0a/YewiFmISojKtxI6CrXPnKuhp3cPL1uJtvLOqq3b+Ll14uCqcLSqDv+B9N4fHrm70/D5XJMi3PNPYze7fqsbjb2Nz+FzH'
    . 'G+h+e9/t53c8P3HTz+aDX3gi2G57Dj+w4/d5vDzMPfy9p0XJdZy/Uzl4vrWPXXsdd5t0/Mem+Vem3HXyBXTy/ac5rb9j1fz4L519lPVTTVS9NNNVDjVv+e2v'
    . 'p+bjRYzPR594iP1XxlK5ZZjeafFtkdIFATOdc4a1tW0wbKK9nl8OmjubLfcd8fV1XI7zc5Hree83ajVbPX/n/uUxM8u1KSUpJEVQkJWRt9V02fqYuhuW9eWE'
    . 'njhOc3dyLmjn16aS/DC5RMRKCZvT8x03H9Dxo7fms/0Pzz0Pl+f81HT7YISBICSTZMpZmUsxNVTNubkpbmupKKruVOWJsNnsJ8+K6YfLqimFmmKbqVEN1RRF'
    . 'tdNNLVVNFF6V0W6NdLlNql0uxRkatvWbHHvo0+yv617NnGii731jURq1U0xO9UIEwqVIq2OsvazVGZh+fmTGT03zLveHyNz2nC5PH5/ZWL93r+qo42rC5/mg'
    . 'x8jUee9dyPp/W53ccR2+/N5qN/eCW2Jp2PHdjy+7zeHmYe/lul5u49HY9BymT5v2ufhQejK3XOQ4tbf5np8qgd/yKunPd6oqpfTpoqtuEUTQ805WHR18Wzo3'
    . 'PO+nz9XCP13w8zs+H3Pzu+3t6u/5unO41VP2vMlOkbLAvcm422i13h7dLq9dd3na5HPrN3r8avWbd2uvpmjXbvpfnerxbY6rdfA+3qZirj61FUFO1jec/txg'
    . '58c/vchFUen8FF+yWmd7t5OLZmHc3dvp4e2bRrwwGAkRMICZvT8x1HH9FxY7fmc/0Pzz0Pl+f82iXT7QDKxenefT4PqPmE81KV96qK0X8vd78WuzL1WvnUxd'
    . 'qcrNOTMmPduznMXrczlWoZzXFMFVNMXVVEUt1U0Ut1xRTdV0XKN9Ldtj9PTlXtDga9HS42ii+jaa62noImbQkAX+09Q578v6jtHHflHnn0v8/dcamDrmAJhZ'
    . 't9fl4XPjcQ4m500Tn6lHM9P5PyN65jUzAlzi3Xwm/brMaY9X7DO7fie3nxvNExr7wLbE27Hjuy5fc5rDzcPfyw1xq22nZ9PU3OSY+v1Gt1E3zTB0+USW7sMe'
    . '9Pqxbqt3S3stpj1ctRv9HfnUUVOvzOx43quY68eqqx7/AOx+C6fmeh8+02cbhu1rsmz7+VNdddUVZ2y8+9C67P8AN04Sr0jO83XzLY+iPL14rP6PXcOtvK1W'
    . 'Pi9XNm/5e/zdn7LW76auZnj7qM+nf4+xKZ4/qI093R9Pz0VUu35x0fP+0Z1majJ13D7lrzP07QdOXDk9vhIkRF281iMjHYhJzgGZ0/MdPx/Q8aO35nP9D889'
    . 'D5/n/Nolv7QkXLZn1Dkaeuz+a8yqmrX6NtLO534q5onp825NFTNdVuqYrmhJcUEuTanEuxbjKuLdd0ouYe+16dfi79W+x+Yo16eixNPGvRlY1KeiYiJpASgI'
    . 'FgJMwKvQuX6Dnr1yaXn61NbyNd9wXKY3TPLPbvL+mNBE07kzA2WHGZnljzTV58wqgp2+qpmO4z/N45/O9H1fFxdZuCjr9VEw3n9vxHbz4nmsGvvAWxNuy43s'
    . 'eX3ecwszD6fLkXiAACpiVEtbCYifYiibd4dDk6Xc+f8AVzhZjPp5C31vPen8X0HObrV+r4fSU7j0n2+bx2r1zM9XHyXZ+j1eXrw+x3uq4dcrYchqcb9JjyPV'
    . 'ae06vx2O2fUNXwLrOr1Wpds5EWJ6c8i5iTcd93/jnsXyPV5hxHrXi/m9F/Jytjx/RV1HD9awLmj6fHW66Ov523TcyZ5+t7Wdfx+m2FXXM+YLuNPt8TqPR/O+'
    . '/wCcp6Pm2s9BjaiHbMwh85EnGAZnT8z0/H9Dxg6/ms/0Pzz0Ln+e83J6faiREySn0Tz3Nni2mmv5uplV0T28Nc25ZuVWqmbs20lybq7tKMa9s2/pNffR0uPz'
    . 'i99xg4ka71RFM6VUolIEQKiUREiImCYSQBEhMD0bH4/t+W+o43vd/wAt+R7jf8Tudb0XgtNnqnnm84owx1xEwJ2Wt2N54tdFzyYJXNMV0rTTXS1TFVN1BCom'
    . 'Fz+44fuJ8XzSDX3iRaE3PYcf2PL7vNYebhdPlyLxABQWQqqmprOpmmfTpoqpvCnPwKY62eb3/D9ZdouM+/Wtnj+v8hV7Z88fRU/P0cd1vhfs59Dqcaj6XKKV'
    . 'PSIiEQgIhJiBM0zUqTNU0wX/AHjwH2Lwdc/58+j/ABr5P2sim7a4/umLOk38+mmXf83FFVLnR6JyPpfHrTgUUcv0G97bz/vd/n/L7VuM/qcjnN3V083nTMxO'
    . '35GImGITDISAmZ0/MdPx/Q8YOv5rP9D889D5/nvN4l0+zHZ8ddnm9G5KrosfF4CrrOT39jL2uHf7eaudjG7gX7mLrpsqNFTe26taem9sjGg3NMUrMIIREImF'
    . 'RAmCAIiYUQImIAAgBMEJHq3ofOWfL2ueUaSjtiN3h/QJ5rsPQ7HHd/hdlurPnSjteK74giqtjrcjWFy7Z8nKqYmYVT308nntvqeXvemmqL6aYqpuoC53ccR2'
    . '8+L5nJr7wFoTc9hx3Y8vu85h5mH0+YF4AA0kUFAz6Uz6duiui8aSpypylOfTv7/L7rl+hz8zCycfT0/tvkPVb+F3nhvtXkv1vxunpoj6nnqpgiEKhAhCSgSd'
    . 'Di8+6PP5Xk8fpuc3KfSfOOl830Oj5vPxfgfvMbHuc3vjEW6/V+YrKru3Rc3WJ096cDzfobq1M9eZ6J5jttfK5+q1F+7dmw0o4zu+Y6fmtUmNfBiJJAmQTM6f'
    . 'mOm4/oeNHX81n+h+eeh8/wA95uOn2ZJRVBKsnF2t45G711fo44NmaenuUIJpiBTNIiaZZomkUqYqikswiCJACAIJgVEwIIEkSgFJVCDpNzwTGoiqrU6X3Dyj'
    . 'tuPToJs05eZ8B1HIdsoNZgKmJNriZONy89yaeh4+fZ5ORwE+Lat1U7/QxTVDVMTF1EVQud2/EdtPi+axMa+/KBbE27Hjux5fd5zDy8Pp8uReIWiVCaEkAv3s'
    . 'PLnsiiq43ayb1u+m3brhyt03Leeew6bhNxPXuthrMzz/AKfdaPa4vf4/HxnY/wCj/G2Z6Wznz6jJytnm8btNXPfG2jTxm7enUonqeVG/w9bXGyxaNtx91vZW'
    . 'nw/3+bZu9hy8vi2Vqtx7PyOtuWq3S9NFd9NXbcR2XL3V2pt8f0d2LcS9L6D4vn7+Lj41DX3akLurXZ+l18zTxMa/FwEgMhM5nT8x0/D9Dxg7fmc/0Pzz0Pn+'
    . 'f82mJ6fZmUoqipmvZWr+vHs9bcvdu+BSjr6KYQKZpIRETEQqiYiIRKiYCAmC1RBCYAURCJEAmEEwBESygSgbT1Hyfd89dPwGv7SvWdLxfCpbtmyJgQkEmzsx'
    . 'sJ5cDZ6+fNzuWZvmM6roZ8/i95t9FPFy2Hfsb/RxExemd23E9tn43mpG/vAWxNz1/Idfy+7zuHl4m/lhriFshoFkiVAyv2Ni715dVF+/at3bbjRTXaeei3Xa'
    . 'z5Ld/Hu7+ftdviaG+30ixutP4f1Wsxr70erHs39N9n8LdxUe75MwgQQIiZpmWuqjccPbczaZ+F+/Uzo9+b0/r+Y6bX4z53v7jT6zq67dWPRduWq9emvYa+M9'
    . '+0s8je5fX6WnmaW+njmKGOqcnTc9dTyMXn0GhpnfyETF8cRMMomGSJkzOo5fp+H6DjB2/M5/oXnvofP8/wCbSnp9mZipmblvauOVav2t/Pxd5pN1r26Kmqn0'
    . 'eumIgmlERE0qghTucTlvXodMrlHSZt7k/RNBnXMzDeU0yTACCUAQACAhKiYCJBBIImABAWABCYmp6Xmug15LOJtMfy+fD7fiWM9Vo9fBRFVOvbTFVLVKYus7'
    . 'teK7XPxfNYmN/fJFoTc9fyHYcvuc3iZmH0+YF4kroJZTDSJhIqjevTayq6dfo6aLlCWrV61fJZtXbU8NuiqnPlou2q9+PouZ6HRduH0Dpcne+T6Hk0VWH6+9'
    . 'SnHt5/H6bT/Z/GYNMx7vz4QZe0570LtLfD2abZ5tz4v7jW3Nj2GMcduezr9n4yuDlw8w4D2HxHer9rY66ei5XRXPTXNNbvTTdiXGi9anmpiqLzhJIkoLECRE'
    . 'mIiTMCTM6jmOn4foOLHb8zn+h+eeh8/z/m8m/sVTFVlfR67a35lqzkWbwwtvq9nfZo6Ltn1fQiCIyqPa/F38zzfRMD5Xr1G5vR4+9eAx+PXxyjY679d8bqtp'
    . 'iY8OvpwM681nIxevOUTRAkAiJhACiABACCYmCQQmSlXBS3V1efdR1Ob5dO90eomJ1lvNHs98dldt5Hk+Pr8HpqMb5qMrGnvt03Kb0oprobpiqGs3teK7WfG8'
    . '0TG/vyC0Juex47sOX3Ocw8zD6fMC8ZDSYru0TE3EVGdjt5qv7C1Tci9bVF224WbN61fDYtXrT59miuieKmFM4b/VZ1n0+X0n0DyP17y9fO+A+guS9rgMjs9b'
    . '8/8AZaGcyeP1NX1Ot3/p/N5W12NW/wA9ZmrlsemjnbVPm/Y3qrG71jd7PS3Pb+L29vXTvzbPO0m85a13zn9O/N/PeTrNlrOne7ds3XpuXLVd9V+q1dz7Js5N'
    . 'zPbTW99q587FSeETbSmLlTVDMRMMAzAkzen5fp+H6DjB2/NZ/oXnvoXP895yT0+xNVNcz0l+7Tfz9i1kWddMSi7hPbtNN0HP+n30wi7n2jxf1r5HszsfNw/h'
    . '/Rz8GbeOmTja+8vD8x2/Efpvkb/b8nV6uPo2Dgb3nrzfCie/MAITTIgUQJgCCYASRF3fxzapUZ+F6fm8dg93q5drzzpc27RzfY5vk3Z836pueW6br+Q3kRqV'
    . 'XLSzq68TI5/Ey7uPe4+Orn+hpzvlKMiw+zbprpvWmmqlrO7Ti+0nx/NYlv74FoTc9fyHX8vu85iZeH0+XIvGQ0uW7jogajKxdi77+i5D91aou2757du7bvls'
    . 'Wb9m+CzZu2b823buW54qImJwyNroul9Xke8/NX0n4+yKsO5yMLCxOm9Vpui1HH9LhRanz/oNp1PB19vk7vRq8e2iLvX5mq3XQVez8Tpb2xpvmxL62ZdWFl4t'
    . 'fh3uPledcVrcuz26U3bNyem7Xbua9Vy5buZ9d27Zu59tyui5n16fD6Pn58Km5bqeJRftLTExrhETDIhkmJnM6fmOn4foOMHb8zn+h+e+h8/z3m46fZnLxM6c'
    . '+qou235uxZv2N+jGxMzFvs23PdBz3f3RTVGu9Pc8L03g9PfY2Tj/AJf7NU661nee5/W+nltfPM/A/QfLIe3zT0XOJYFkoEwAQIJiYCrvJeBns+SMnF928Nxr'
    . 'vuU9B0+bZuV6leVseh+c9MV9HzWyrv8AnM3h8a9W0vn8puNzx8akxEaBCYUmJN7majcT5t+/jV8fmZE2a888bQdVzk9+LRXTfo001Q1mdpxnZz4/mo3+gAtC'
    . 'bnsOP7Dl9zm8PNwunzJF4pGl21cdVNVKxsNfddOuiU/oFui7RrhZt3bLyWrF+xfnWLN+zfm2rd228VETTOE9Bz/Qevx6D6M+dfbvJ26rU7eGefb6rpnn6Ogt'
    . 'zpyvN+gcj5v02ptxHH9HXkYtTPX9ByvRez8NXRNzr820yKzEqy7mWHmV1Y04vtNPnXz3sNds+u9fct1z0Xblq5r03btq49l27auz23Llu5j216va4uc6GaZf'
    . 'k8ihW9OPTVTryImGETDISZnS8103D9Bxo7/ms/0Pzz0Pl+d84RPT7M5eJXM9zauUPzFixkWN+jGxsvGvrzNXc2Xf06K3eo6eu1dmia6rB52Pm+zYYdp6uKKn'
    . 'bnbV0SwRKAMkxl/NjVvROJltY/s/jUvW7HjPQs3zKlT15zuNP0uN9pzu/wDNca9b4zlcqt10nmNuzK7bz+NTMwpiwgECUCYJUXN7x6c87LX+btzqqn3+UiDJ'
    . '9Y8g9L8vq2HN9psPndPNK+l5X6X5W9rcuzrOmpqpz9WmJi6zez4ztJ8fzQb/AEAJaE6T2PHdhy+5zmHmYfT5ga4pGldEt3KLlE6xEw59Jn8t1E/Yzbrpv07V'
    . 'jIoePEs5OPfm2LV61fm2bV228VFFdM87f6DberxYHqHm3Xcd+wRVa5XCtq+/O3GVoc+jE5jJeL9xiszc5683O51TUdBz8ufqtfmvYen8ht7WJV2+bfptxZVX'
    . 'bvRkoct/NWZsdb11gV268ei5ds3Nem/dsXtey9ds3Z7rty1cz7rtq5bx15uaZv4uvIxsmenGou29eekOSBkJnM6fmOn4foeMHb8zn+h+e+hc/wA/5uOn2app'
    . 'qZ63L0G/n5+zYyLWs4tjLxtenE2ur2XX06SmaO/ui3NOOkJplTFwojIJjO44fOrlPpV/G/KFUdMV+s+Rep8ulmjP5zGszmer1Oo1+0uWWt751imdrU6i/Yiy'
    . '9agASpgqUwVRSWUJZmmpJ2mRsfm/qcSjOyfD9jJ3eBmfE+bWPPjT+e+tcL9/5XOD9J8l2XGb7N9L2em235z9DlazPvdPH5lhet8B9H87xFNVHfUUzF3ndpxf'
    . 'Zz43mo3+gBLQnSev5DsOX3ObxMzD38wNcZF0E1dim47W4ysZI3Gml07KNbsp+2s27tq87di9aeHHsZFm/NsW71p4LdFdM8sX7L0ebdZEaTXH6VRV5OsRj8xr'
    . 'vlclaeX9pcWt81T0l2r3fisbnuqZ35pV3HJeP9hjZVic+jt9x5p2Hf8ALbuqt1+KhAIs8m4v1HyS6qjJxZ3uXLdx6bt2zd16716xde+/ctXM+67j39dhqJid'
    . 'fkZyMbJnot2rlvXKlNLgEyRKZnT8x0/D9Dxg7fmdh6F556Jz/PebTDp9qZiUr7DjNjPH0tvItX4mNjZuLr04OywszXp5+jJxvT9OmK4mqOs5r1Xl1833t3k7'
    . 'n0vzLsOGzr0jzT07Uy1dZ5xsZrkbSevOO24pL2nFSlv48rEISUFIExAlELKBMAQgFAXrOZjt0cp/P/0ac3ByufPZXrVfzPn5iY83ict1PD/S8fN01R+x+BGb'
    . 'hSnrG75XpPgffz7uPd5r1zHrc+X809213r+f4pTttN7vBn9txHbPjebDp94EtoTpPYcf2HL7nOYeXidPmBeKYm0GpycZOnY8pu8jn+k5Zct9PzcbbUw6dbRz'
    . 'eyn3821XRfRYs37L59i3etPBaouUPLCJ6+XfaDf6Pt5/ofZcje8Pus8tfo4/sbc1dLnVPWVU+r8ZVVj2+nkzGvorO1N+7O3AWPQ+S8n6vVTRVz+r0nXeX7Xr'
    . '8LvIxnp/MX6bF3WND4R9H/OOd5uJlYuu1dy3cz6rl21deu7esXnuvXLV3PvuaTc81PnxMTr4M5ONkPRaomLyUXLbkiYnMEzen5jp+H6LjB2/M5/ofnnoXP8A'
    . 'P+bzDp9mZiUmYJ0G54ffT5ezsZtnXg1+PmYOvdl6feaP2eqimqmeqPT/AC+rn09H5fm4xrt+Y1yszCU1MIskiWVIqiIlqiBMQJgAAlgAAEJBIiQmqgvVXOf6'
    . 'D4f72alPn9+2zuRjh8Pt3OYHm8HQ+b1WP0nyBHv8yYk7XsuD7P5P19xcxb3j9ORVZqYu1Wpsq839Gnp5/Ee52mr+j+R81Hf7IJaJnR2HH9hy+5zmFm4e/mBr'
    . 'iCyGgWev4+c+rp+b6HOx9vjI2es6fn0TF4Tm4KdN3bxbl+utV0PPbt3KHkolPTy7vVZWy6b2+x1+b8z9tVbnd3F3fxV7/wAVRN25rzY05dyXBqz6s3Byb0Zt'
    . 'OPk25rj9B3vLvu6ucaPJ+l2XW8Bd7fN9JucZ1vt/F1+C+9eRcrzWJlY97zct3OfsuXbVx67t2zdnsv3LVWfdh6qunX5lKbxquUHagm81u5bcxE5gmb0/MdRw'
    . '/Q8WO35rP9C899C5/n/Nx0+1KJSZiUmYlNpueSqePpMbHydebL5zoub9XpUTRfYgmoQlmIplmISzACCURLMSIZ+XLpW21IAgoIE1CURJQQltM61kepdF5PV4'
    . 'Y9k5azhbuZrO3PYW8Oc94iY7eOCLEAiSxcq20u46bQ7j4f39rf1l3j02Veuz7i/NE3FURERyPV8r7/yHmw93vhItCdHY8d2PL7nN4Wbhb+ZI1xBQWSWoSWNn'
    . 'rE119vk8/H2q9bstbv5kJi+OvLw8x6qaZpdIoqocaa6d9OlW4x7/AJ/2lGw1nf543ugqr9X4azcwNZ6fD0bjsDvx9Ao8zxPTw9IwOGn0efqcLRvRwz8Ol34T'
    . 'TMbtqm7R8/8AUUzEfmv6Hd6bk7+ePpPn+wnv+P8AKMjDz9+fFuW7nL2XK7dx67l6zdnsvYF7VvOJ18lu9f1HL7XJ2qqOvy0lxTTMOITMSJmdPzHT8P0PGDt+'
    . 'az/QvPfQuf5/zdDp9qZpkmYlmqaZSpEpNNyizZ2MHb+nnqqEa9ClE0IgQpkY8IdpnXF7PoOqzfO9loOrXH1nQX83e+WdvyZteR67kd5DUCISIkACRCUuf7Dy'
    . 'XafI+tmLdXPdSFmNpOks535vyfu1Po8vgb1LkPX5ear2Fy61l3aXefXW3NhTy7s/AzfN6s3K11XLts8jC6LFvV2U536rFyy6oXLlum5n3fkPNkvf7gLIz1dj'
    . 'x3Y8vuc3hZmHv5koa4SFBqaoXYSomGYTCAAV5eNlPZbouW7aIr3mOkbA8/7JfsYW/NrfafBvZO/4bstFvud9Xz+Iimf1f5yUQtSBNVFUTMIkAv5uPG1zePfn'
    . 'LXXXfn/f4q/0nO/nP6FMUzjvxF7otT6/zGnuWrj51y5bqeq8tYs0pL89LaO2zxtpyPL7dA7/AJ+aZoZCcgATM6bmen4foeMHb81n+hee+hc/z/mxHT7czBKk'
    . 'SkzEpNVMs3FNdxZ22q2vaaiJjp6KExLHR877Zz35tzfcaM6rznuuPlw+74TJ1O/xOEpzrodxw0WbLXxFhMWCYhKoJliYEiUTLCQprozfV97y3QfD+9sasW5r'
    . 'GRVZu7xdsVUYTJizVSTA5Hu2r5Rc7zj70xIyIbw7OfY1mxtMLps6y7+NVx6ZFVitMi7jSzfm3euKOb6TnPofj/N00+/2hLZGerseO7Dl9zm8PMw9/MmJjXCU'
    . 'SqYlqRdhCJgBICAXMzX7B7KKLu3z7ozjh+rUzz886vU7H6H4HH9E4ToXn9j1+bFx5Y2WN+q/PYzb5vLfNz2Od5+/AZPo17z9uCzuvjzduezdnHDtbu0U8e00'
    . '00VNEUajV7KjHr4a32nKeP8AY6wjn9fUarrMHp8TRIt9vzs0jiRfW501rT8v0trCO35wRecQOQIEAmZ0/MdPw/Q8YO35rP8AQvPvQef5/wA1HT7cglEpM0yl'
    . 'U01XNVy1UzO01mRvnhUZ2D6O9MTGd3N3oIzrd4eAITFgSwkQmSEiEoRVBCoUr95MJl5eN6qdzc4+nSVb+9y76C/t449tZVl1c+m07Dzvr/N6dvVZvZt67j1a'
    . '53rlivMvTam4uUQVTRdlqsXJs4vV+k8zvXL26retZ251Wy59LtVlm5VzGRk37O0uKaZovKOe6Dn/AH/kfN4mPf7giyM9XYcf2PL7nNYeZh7+ZMGuCYlUwalE'
    . 'rKCzAImAEQIzMTo8fQu5cuP7aDn752rqp7/iJronv4tzTe0e+f0es187cW1lxaFyLcF1Zir0WYLsWabL1NqmrluijUuUUU2VrU21ULee3GYnPXPn/qd8ieP6'
    . 'izznVUb+XyK9a9H49vNJE9GdgF4phrlNKGEoZABAkzOn5npuH6HjB3/NZ/oXnvoXL8/5qOn2wJRJM0ylU0zc1TTKTNMG30231Hs5xExn0REzERKISWExArKJ'
    . 'zrl5a1soy1+TdxssqMKczMjGZlzHv7HG7fU72/8AK/Sc7O/xufo09rY4duJYyMfecVTka5Y93IoXrb/F9Vw6bC9hVZudVh3GcqcaUyLmLVZeuW5uahcpga3l'
    . 'e7acDm7HWTvUpomsq7h9FJfoilyqpU6y0G90fu/IebRL3++BFkZ6ux47sOX3Ocws3C6fMmC8EwWUSpEqmCzACEAIJvdxq9p5v3aI51q7rqJ9H4xCL55mi724'
    . '7fT7XV9OXt254vrsL0Wo1LsWoLsWosuxairkW6bLkWoLtNrXmzp5nWS9tHm2tzr1rC8gx831XjecnGpvVU6uR0fG5Hl+710a6nl+mwsBHp/GkL55AguQREkB'
    . 'IEAmZ0/M9Nw/Q8YO35rP9C899C5/n/NYmOn3AExKSiSZpmyqaZZmJpNvq6N16eOljKs3tanPusattIy1+ZOFhnxq5zdlRhVYRRdnG7U3CUVTKKoqZTEpX6hy'
    . 'nceD7ORbpteT6lGFdw50sYV7E1bONev7528rKpzcbHysazDtXrPTn0e5882WNdbVZvcetdeNJmXcO6xl14tzWMiqxXcXYomypSK8a9C83re3wnTX5tOPjV+q'
    . 'zc1mqhbvOvS7XVe/8j5umPd7oEtkZ6uw4/sOX3Obw8zD6fMJXhAUAFlEgNCSmK6UgTNzaadPTmYibiExecRVEzF6zc6Y2OLY2Pp453r3gXU8N+ptHHbnvXGa'
    . 'zN9EjyfVy+z6vx2M69O1fE3I32swy2qMmFsTdpKFSIqopW+sIrpTjczEtzNM3UwWAgASBQIgQJAM3puY6jh+h4sdvzWf6D596Dz/AD/mpHT7kokTAlEpM0yk'
    . 'zTNVQJFFymXJu6+nUvWE46RUqSaqamaqqJYrQSYASRKpImZSJRJ0vY+V958/7m2tWrPj+xVizgazewtb0PTlj7fIuY1h4edr1wbU4/TMWa7W+diq81m1u9XG'
    . 'b2t3g87l06yq3PLpk3sK7cZdeLXrGRVYm4vrM3N2LYuU0UtV480TVum7aWmIoua9bn4Pu/IebxMe73wktgY6z13I9dy+5zmJl4nT5iJXhABcmrbJOmMyS47J'
    . 'LjTkmsZlQYjLhMVlExZyZXFZRcSMymZxGVExjZKN5vY9+53xr52ky4F27QkqILkWkRbus7sxfjNsU5TNxWXMuGzC4bNGGza6wJ2Err2etwGdXZrmyhNfOfBg'
    . 'MyGsRkpcZkQliL8MWReQICZvT8x0/D9FxY7fms/0Hz70Hn+f81g6fcTAlEhfyJjBZ0s4LPJgzmzWDGek19Oypa1zYJcCc6bMGc6ZMKc2bnCnOmZwWdJgTnSm'
    . 'BOdKYLOSYLNhcGjY0N3buBa5eu/g5Gz1N9va7nzfuV2JxM23rsjD1cHB2LryxL2cjAtbGwlqMutddb2Vq5s9fyWRHSyp49r1zFrZyqsau4vzYp1nKYkVl28V'
    . 'NXbdNvPe9GPFl2ii3cX8W7a9v5PzeD2/QAsJY7Ow4/r+X3Ocw8vE6fLRK8YzrtWfo3LeNE9F2LNN45EY91KootXGRFgxfWFl5ZF5YF9YJfWBeWSXVqJLyyq+'
    . 'sC8sovTYVfWJL0WRfWBfWReWReWRfWYL6xK35xxkTjDJjHW5FWMMljDIY8zV9Ylq9NhNX5sS1kV4lU6ZtqzedNfG11WvmBfPm9Py/UcP0XFjt+az/QPP/Qef'
    . '5/zQjp92UdBOVjY4GFnx7LHw6L1z418XWwa8ufGBC7CMAudGCM5glzmCM5gqzmCM5gjOYIzowhmsIZsYYzGGMujHLeWS3otC6tFv14xnLqwiZjDGbOCTOYQz'
    . 'WEM1hSmcwRmMQZlWETNYUpmRipcqvDmdM29rq5ek3PC5PJ19NFny/UvU2aZ3y5x8j1flfOCfZ9KAWBjs6/kOv5fb5zDzMPp8xlYu2dYxZonrUKL5QvPL6TF2'
    . 'HP8AYYnL9jpb59KN/lQoAIABDdaURIhMIKillYwAAAZGOBRVTAVKBIAaASKJWJFCUAXlsixN2zNV100t5UWs7Pp06J38bM6jl+n4fouMHf8ANZ/oPn3oPL8/'
    . '5mOn3dhsKcDHhUTa32iiDq6PZ9Fx+Fpp27h8nmOW9Rx+nu8vZON6f0oKFAEwAAABAULkW1y2ABRO+l0E52DYTCDKXFdPzESibABsTXNjEYE7zREi5TEwmJRE'
    . 'wJiSUSXL2NczrP6Pkuh586qbdHm+3mbDU7b0fl/OEx6/pgY6J593X8h1/L7fOYmXh9PmttqdpPRiUqdZpRLi2GD1Ofq3/RvOfQs/Z1fIdXyzvyeP0nN9Py4X'
    . 'wzEh2nT9ZjHgG+v9seOXPofztLnmvvnlpyeT6jtl8p03vHidbS/g9JJtfK/VfMSy32HrWtdhmScJ7TyeymbXnfW9oeOWfQuA1r1nyT2DAzPL0+h61xWB2mZJ'
    . 'kebeveeSdXyu63K+Zxu9prfIN/uY4ns9J062uF6+hOTyel6BdPxPpHns3b3mp3OftaO3vce8szn99j59NjXbvS78FWfrs+41USvyszp+Z6bj+g4wdvzWf6D5'
    . '/wCgc/z/AJkR0+9u8LKxM+SLNy1rs2+o7HHl6imdh5PyWuXNzdRidhxfT7XJ8P6h5h07Ql2+uv5vc53b4Cjva0ez1PZy+U0ehX7nzh63w81sOK9b4Y52N1u7'
    . 'nmMT2zk5rhuh9V8eNjx/snjyUz6DoLOcqrvp3PTeUey56eI05vrVnnmlz8655Hsunxpq55V9C+BRHT9v5Pc9BzT2RfFe2q3SWO3806bPThOd6bnN8Nzrs3qe'
    . 'fytBc1Vq9MSrv+YXUU9ZlzHK4fonNJoOlxbV3j4vc8It3daLc3vetLXl+zmb3neh7/mvOIh6PrkFszE46uw4/sOX2+bw8zD6fMbPWbJ3w6Zi86S4zst7buY/'
    . 'dT3HDdC5zzuz1js5np8S+flkxv8AFSE67svH2c+967xUnrfR+AD3TL8BHtmx8BR7N47bvW7/ALToPH5Oo0nM5dvd8d7JXnOw0/lnPW+5z4WPatp4Er1Tyor2'
    . 'ez5N0mZyXq/lNWte4YXjaTuu18RW+4Y/i0x675psu4jquP5fIOqz+I4dfZr/AImuva+V8+HbcniHbb53Ns/R6Fzyb6K7zENdFoKJ14mx12frGsIfOzen5jp+'
    . 'P6DjB2/NbDv/AD/0Dn+f8yHT7+4w83CnjptXbV7Ox4/oceTve34HM8/w9/tbfMdPu06s4fkqPK+/4H0foIk7/ZvexeLpfetZ4vM37nj+KE9ueIwe4cj57J7n'
    . '5FqYs9K1mi9VzvN8/wB/zC+rYfPeTJ2nDVRrn6vf8h6ibwPa8LXZ1udB5La1j3Pm+azprF9S1XAr3ufwvBs+reVUNc+29D8HiX3nheB3zXS2ur8dj26z4jFm'
    . 'y1dcXHVY3PxnxekPN2PH397zqbfQaeAL1VOr7KcNVteExb36bmk7907nS7iybK15vr5nS8t1XX855qR3+yQltzDPSev5Dr+X2+cw8zD6fMbHXbF3wxrnTttX'
    . 'lz1dJNE4/cV9Vya8N5pYhuqKbbfP4d21v8ADiCAAQmAIAACggKAEgAAAExMLKJUJQWUFkEAlEgKACBTOwc6d9bEw8Gd0/MdNx/QcYO35rP8AQPP/AEDn+f8A'
    . 'MoOn393g7DX58a3ca6WZmlv0Pa+Wdf5vzfTUWp5fJro13IdPdTrj1fqiV1AAAAESVEiJQJIRKgQFiSAoETAkAEhAAAAAEiAoJIEiBDcafcOGNaW+H087rOP7'
    . 'Dr8DzWDp9oFtyTbr+Q6/j9vnMPMw+nzGy1uzejBS1yRIhJISITCIkkRVCQkQkkAAAgAAkhIhIhIiQATEkJgASEJhRICgoEolYBKJUICggBn4GxejVRMPn5vT'
    . '8x0/H9Bxg7/mth3/AAHf8vz/AJiOn399rtlrc+IlrpEVC2rW0K0W1cW0qhSktKqCApIiJEJEKoISISISISISISiEqiZgJEJJEgAAAASIkAQACSUCApudNuZ5'
    . '9Zam3z+ln9lxfa7+D5oN/cAoE26/kOu4/b53Dy8Tp8xtNXtZ6MGK6dSBeYICImALEx0zGmwdrtbnlY7alnjMzcXreTmvNzvK0vX5+uPA7fJ2cui1HYaFrXOh'
    . '1bVi1uM9MLR9nl3nwM9ZhzWm2+5u6xwbZ3MddTldLorMrRdouOLn0PAa4qd1k51qsLbZ9YWZscfXLnsG9tMdtL01ew1z0FeXnnFOo6Jrj9H09EvOZXe4NnFU'
    . 'eleazoGeoAmVscDPevUwl8rM6jl+o4/oeMHf81sO+4Dv+X5/zEdPv7/W7DX58UjXQmAKAiKtyaSdp0urwmdt6zn8XqNo1wboMhOYyM6mNdb6KLcevY4tlOHt'
    . 'rtvL5tvcZctHS2zQR0WvivU9DdrRYvcXreVtdlokxcDaXI0FPomls5bcWtjLqtd0OsjDdBgJrszZ69dfd3+XXI5fX6yzmY7Lk5LG36bBt53F6HVRgx1msNPn'
    . '7uk0Fjp7tnOXNvky8kMQlY3On308/PW6Yn0dh3HC91fheZjX3QikluOv5Hq+X2+fw8/X7+ZOx102ZlvYYOfpWldO/JBDEwJMCTBYzMOE3FjXLnPq10SdNq9b'
    . 'KO04qDqc/iGs723pk1dtwzsDP23NLjY9HxizrL3GRZ0ujx01c6DnEd1gcmudnf0szedc1ovXMSWtve0RnZV6pavWWdbFrlmzw7Em1s4BdtseYhnaxq5az8Am'
    . 'gaJmaiqa3SMm/pp0pmJ18vN6fnOh4/oeOHX83sO+899G5fn/AC6Jjr9/dYeNuc+TXk6sABQHYcc06DZcZFuyjWzLm9TxUWdPRzVctva6xGwa6a2F7UwbC3hz'
    . 'F7L1spl5WpNdXg6JqZGZrEm4o1JdjYxRldBy16zYZODrJrqtLgSmXiEkJS3dppmpl1YaO15/UzpOx1t3LZYFqisyjGR1vM2Vm8jSDZTrINnZwpImZypqmpmn'
    . 'czo5xw0Tr6Of3fEdpPg+bJjX3gimRtvtDfz69toe15LH0ccdfh3NnqGfXsceq7PXjRlmMNmxc4bMkwmbFmHGaTCZowozhgs4mCzhgs4YLOGCzhgs4YLOGCzh'
    . 'gs4YLPGCzoMKM8YE50rgM+TXtgNfOdJgM+TXNkTXNjNa1tKV1rYRLr5z5Nez4XBnNLhTmFxJy4at5eDhzF21LXzxmNbmndcTz+9aRPT83HrXk3W8/kc5id9w'
    . 'V9UZmI16+h1uFsc+WyyZsxWVBjMmVxGXKYTOGBOcMBnwuCz5TXtiNc2A107Ea5spNY2dSamdrJqW2k07cQaiduNQ3EJp23qXTTuSaZuVaadwNO3EyaduBp24'
    . 'GnbiDUNvJp525NRG4GnbildS26tRO3SahtxqatmMHd67SGw1ade2JZTXSXul8zn57BGv0QS0i6SGx6Djsrl9ivB6it35OOli8Obno4s5yehHPOiHOT0MnOT0'
    . 'Y5uejheddETnHRq5x0aOcnoxzjpBzTpYObdIObdIObdLNcy6Uc06WDm56ODnXRyvNukhOcdGXnHSDm3SDm3SDm3RjnHSTXNOlg5t0g5t0g5t0g5t0g5t0knN'
    . 'OlHNOlHNT0cnNulu3pqN7rtO75GET8+DkqpJ6NicN1fD4XM2PUcG787d2124WO6heHdyrho7qU4R3ZeEd1KcI7tXCO7HCO7HCO7HCO8HBz3Y4R3Y4R3Y4R3a'
    . 'uEd2OEd2OEjvBwc92OEd2OEd2rhHeQcI7wcG7yE4R3heDd4ODd5JwTvYTg3eScE70cE70cE70cE70cHHejgnejg472Tgnf7BjhPQMfjs+TM5iY39xEneEiiR'
    . 'oSRJSYla5tm7k2pauRRSVxSmKlImaJKlIlSkqUipAlAlEFSBKBKBKBKBMIKlMkogqiJRMCUCUCYCUCUCUCUCUCUCUFlAlAlAlAmCwGQgAASMzCTG0axOezay'
    . 'K2bWwbSNYNm1sGynWF2bWk2U6wbNq5Nm1g2bWDZtYNm1o2TWq2TWwbNrBs41smxa0bJrhsWuGxjXjYTrhsIwC57Ais+cAZzBGcwRnMEZ0YQzmCM6MIZrCGcw'
    . 'RmsIZrCLnMEmbj2jQNhUJEJRQlaSESImVQkQmFiCBMBQkgRCSIkAIkAAAAAAAAAIkRIAAAAAABAESAAAAAESUJISiAATCQEEKAAAAZfp8eTPo7jl8hkuQoAA'
    . 'AAmAkQSQkRIAAAAAAAAgKFkghMBIiUkJgAAEkRVBEyIABCoUE3USISoSQqhIomnOiUoWJAQRJKCAAAEiAEiEgKRMQTASIAAAAARIEBQBmowkxRf3cvOk2Qub'
    . 'aNKmAdCc8y4rFdDzssmyTXNnrapJiHT8yQCQIq2hqV+wS2GIWZnpzlyo9I9U8t3mNdTzuos159rfZPHLAuQoCYBMSAAAAgAAKAAFCSEkiQRIAJEJVCQACEwA'
    . 'EqhIhIhIhKISKCWolNRKbImZsi1NGNSJSRCQkqIMgAUEAEgUAAACAAoCJRkbPRpx3c6MxvGjG7aRLu2kG7nRk3mkhejoeeuXrnbDa2c6xslUMjntvHS+V9lx'
    . 'h1/O7naWYdd/Fl6fQ9hxhXOJtDVa/CzLN7r91m5vMXeavaljrd1ycu1wcfYi3crOj5C1zdnW8/T2JrsLZdBLyeXn4JvdLa0hq+s5TY6z7f5Vhc/Lvt73/Qrz'
    . 'Xhvq3DJoBrOfmaROO7nRmd5OilN3OjG7aQu7aQm7x9YaC9wAAAoSQkhEgAkhKgAQkBQABIhICwABEhEiEooJaE0lNi0pzoMWRQCSkTREiAAAAJIqQAEwhIAA'
    . 'hIgAKEAAAkJEJgSKIAAEoJABKEZOMGXiFQmDLxJREhVRMCYAEhAVctiYECgLvo3ml7OvQvRfG8XU12CSBUgAAAABAEwtJgAkIiYEgASqJAAALExIJIkAsEkJ'
    . 'EJAAAUAiUQkUBqZLJtKMaE5oVIEpshNJAzQBJBIFAAJEACgQkIkQBEpYSIAAEoWBAgBQEwExIAAACAoAAAQCIksAkAAAAWEwAoAlIkAAAAAAAApMSEEkAAUB'
    . 'IACYsJEJAmgBKQlQBIhIgkAAARIhJLck3NsigY0kAqRZIFBKESACQBQIkEBIoEAkAEAACWAAAAAKTNkAUAESKAAAQEgACAQACAqRAUEACkhECyEAmAkAAAAA'
    . 'UEBQIAkAqQQBIiSkCyEAkUCSKAkAAAUEBQQACf/EADUQAAAGAQIFAwIFBAMBAQEAAAABAgMEBREQEwYSFCA0FSEwMUAWIiM1UCQyM2AlQXBCNoD/2gAIAQEA'
    . 'AQUC+zaa5Q67zfMo8n/tpFkEWPiIMo5CWrmMH8xmRA1H9kRZDLPKHXc/Ms/gP7EkmoKQpP8AqhJ+MiDDXMHXOY/mPCQajP7NKTUbbZIDr2fmM8F9tCrZVgqH'
    . 'wYI9DXRgltDYdZbfRc1/ps//AFD6gix8ZBps3FOrIgfzGv7RDZrNCCSTrufnUeT7z+Vttby6rhNCAhtLaeziuv6mD3tMqe+KthRlV3ECEt2/2/DLLb9ra18R'
    . 'ut/gyLI+nyJTk1YYQZ/KayIGeftG2eYEWCde5vnUf23CjpIt+5aSWmyhnAnd1WnmPuxjWr/beI/3n5G21uqXVTm0/Dwp+73H7V/BEn5SINlsoUeT+P6BS8/a'
    . 'ts40de5/nM8fCfy8MVUaegmVU92WqlEknreBHDvFtc2HONWxPlvXsp2ismW+2l+vbwqxDem8XsxEOwuGJ0opMdUV+s/beI/3nu4eZjyLO4gNKp9YcRc2TArW'
    . 'K1kXbyX7Sj4YaUy7RVzqLqnVVSO3hT94t/2vSHWy55S62XALQuHrQw4hTTgiwJM45VZMhIEeM7KceqJ8dtiO7JcerJsZvh6oi2hcTVEeFF+ck4+ZlAccNR/G'
    . 'pRJBnn7RKDWEIJA+hOOGv7A/f4D+bg+Y0cfjJrknJsWGYUzjFhAf4ms5IUixlAq6aEU1g6cHhCQ4cOFHgNewvWkM23ZSdiEmtRU8M4kg225bji310Mjqqri1'
    . 'jas6w81vEf7zWROunWvCrUZgIivuJ6KUOhlCpgTfUJOOnHD0XqrbiCug9Dwg0R2PEB2KoqnLGAuC31M6a8uNDpOIZcifxPHKRU6UtB6rHs6h+qUOFfa4sUqe'
    . 'rzSoj5THCUV2PC4xaWuOI8d2S6jBC2YWzY4HB8dxCeLGVOVuBwpHcVY8QZ9H4TbNdpxG2blNweaimcUe9P8AKRZBFj5mmzcU6svkU59qhoEDMkktZrP5zP7e'
    . 'tnqrZbke34jWxwdzCPw3WRw2wyzotxLROXtY0PxJVC74mSGeLISokh9Ul/speyoTz2kszKLpweavTeM/89V+2cR/vPCDZKseKnTbp8isj9LX68S2iIkQcGJI'
    . '5XF6zKr4fskV09l9mSlxpDiLFgqm4iTGprAu1EVTpw60TNPxe8a7QcLF/wAxgYIERaGNtASkiGAZEY5UEMjI22xj2Mg2020WQ0000OLpSURPkIsj6fMRZB/o'
    . 'oP41L5vtCSaglBJ0UskAzNR/OZ/CfzJSa1U3DLMNOk25gwBK40EjiKykBxxbphppx5xjg2QtFlw3Mrk9tL2RHumlEtLqJ3B6lus8FvmqJFagscSzUy7Nu9sW'
    . 'W5EhyS7wg8SLK3r/AFOC7SWDKoEG/JTBOpYtrqwbtZVrcJXKYkR3Rwe8lE60gJsobnDFo2uFwpPUthrpmLiUU2zr4Vtz1cGcyXFs0moWlMslVXFVe91WBwtV'
    . 'vtv3M9dfALjJ3H4ydFhxDNnoh8VS47f4wcDnGEkybvJyJZcZuYPjFYmcSzZaIHEcuE3+MXBI4smOoruJpMJuTxc8tFfxDKghzi9w0yZLst74yTn5yDaCaSo8'
    . 'n8JnyhSub7RLYIEFO8v2P0+E/n4YaS7cCZNZgMWfE8qcehJNRweEJDyV8Fx+WHCXw1MQ4lxB+4voaIVp2UvbR8SHAQ1dVzxLuq9krfiwnUax31xnqq6jWbZm'
    . 'M4K24kjQ0cP2LESwkTYzkziqxhvtiO+5FfrL+JYI+pPTI8UrvicpLcc+SQZ8oseJIcJMyW7OkacK2aEp+g5UEfMOJbZE50UVLBOvqqKAy/fV7FfO4aro06Va'
    . 'UMF+dxHUw0QhwrWxXkt0Fci24oro0Vf2JJ+wYaDznOfwqVygzz9mScgixqpzP8VVTOgsELS4ji2Ut6y14Sq08mi0JcTXZq7DmFxQNWjttXx61WtL8pewRZzW'
    . 'ydlPv6wOJo8ercVzr1J1wgfvqt91zui8SWEZJ8XSxMup04tIllKhIiTpEB1S1LU084w5LnSJz8ywkz9Ic1+A8Ux9MmVKdmPfYEX2DLXMHl8qfhUrlH1+zJOp'
    . 'nyhSjV9kZ5+6rbyXWla2BWUnWhx6PrxO4qGlHGEflm8WyHkqUaj1pf58i+wab5z9kktXMr4FK5fs+XsNeBnP2Rnn7+o4ddsmeFpv9PkZGRxm8XSd1N9fsWqd'
    . 'x5DqNpzT/u4hMwlIo5rgUk0K15FcupJUou0yMhUwGZjEeI9LXWJS4c1xK3vsiL7BtvnNJEkn1+/wKVy/ZY7TX9mZ/fJSazpOGnH1uutQ4/Vuol0VsdpG0v7D'
    . 'r5/dT/XVJcyvSWR6SyPSWR6SyPSWR6SyPSmQfsYNCiLaWSoMBUuVLqYio1TERNlOo2no0F6WlbsI62dW9E3xH/fXxn5aRNrlQku1fSyrSIiHLrZDFhFksKjP'
    . 'iTXOxY9RPRFXbQChSEJNalwnmpC41RACzLcLavYdB+WNVFIck0zSmbiV5QiwUSG/SWh6S0PSWh6S0PSmh6S0PSWh6S0JUJEdvuIvsEJNRpSSSWvkTn4FK5ft'
    . 'jPAM8/yJex1XEjMY08TVil2lzJsXIEB+xdrK1FZFNZIK84jJ1HfAfSyfyvXK3mHbxbstq4xZQzg7JWFTDC1866YjdrdlzntiNmrKzrpjCbauhgnqLKraslA7'
    . 'atkhc5mTaomU8VUqQcqQLJKm6VLlGabaemc5WEXqFs8ti4Zfr7lyMUGNMKyrICauaywzRJUdiiWzGvpCiW/9gRfYJTzGhPIQfXzK71K5ftjV/LwLGRWrPiux'
    . 'MpdjKm/c170dh2fcqktaQ5rsF38SniXLdmu/BVzo0NFhYuWDuiVGhSbuLIQ7ettNmedV3jLLRmZn9gRfYEWTbTyEHF8ie8zwDPP2mcDOf/DSCE8gzo6rmV3q'
    . 'PP8A5G2nlGdHFcqe9R5+7L3DVc4sJrmUjp4qRtRBtRBtRBsxBtRBtRBtxBtxRtxBtxRtxRtxRyRRyRRyRRyRRyRRyRRyRRyxRyxRyxRyxRyxRyxRiKP6Uf0o'
    . '/pR/Sj+lGYozFGYo5oo5oo5oo5oo54o54o54o54o54o3Io3Io3Io3Io3Io3Io3Io3Yw3ow3ow3ow3ow3ow3ow3ow3ow3ow34w34w34w34w34w6iOOojDqIw6'
    . 'iON+ON+MOaOsKhsrDletINJpPvYjOyVMcPgqeG0XTVxDYrRs1o2a0bNYNqsG1WDarBt1g5KwclYOSsHLWDlrBy1gxWDFYP8AjB/xg/4wZrBmsHNWjmrRzVo5'
    . 'q0c9aOetHPWjcrRu1o3q0b1cN6uG/XDfrh1FeOorx1FeOprx1VeOqrx1UAdVAHVwB1cAdZAHWwR1sEdZBHXQh10EdbAHWwB1sAdbAHXQR1sAddAHXQB1sAdb'
    . 'AHWwB1sAddAHXQB1sAddAHXQB10AddAHXwB1sFYODDklI4fSH47sZfwssqeWxFbjk/YpQHJLrv8ApTby2wzPJQdZQ+TzCmFdtbVnKC1MQGZF28sOPuOn/pLb'
    . 'q2jjXq0hbbM9mdBXCd7yI1HGYKO3Nmbh/wAQSFKCYUhQ9PdHREDgqC2ltH9/DlbZvNFIbUk0K1rYXWPyH24TEiS5Kc/02unHDcksNzY7jamnO6ta5nbB/aZ1'
    . 'ShSzarQUdlI5UhTDKw5WkYWg0K+4S0tYRWTFj0p5I6JggUWIQ5YyB1SEBVkoLl8w3xvrG8oNyjIKjpeL7+A7utWbWFa1cbp4lrK6iT/o0WpekE1VRWgTTSQq'
    . 'OwsPU8Z0S4L0Q9aOTuNX8fld7q5OI9ivmkaNNKeW0wiMjteaRJQ62ppf2CIzzgRS2Cx6E+kFWQ0goEEhyRGR17bYVbqMLnkoHLHVvBTq1djVc3tohMEENtoD'
    . 'jTbhSKz2bcU2qQgpDX31cvlkWCeaNoyjcdkL2I/8ASFGOneMdM8Nlwhgy/gq2tJJGee0yJRWVb0utQ5tzr1HNC7oPizPJ0hM7DIg0jkpuZCchOiNGcluy6Jy'
    . 'OyJjO818WBjSBRvSkNs1cdKrZtoOXyjDlolY9RUQVZSjCnnF6pZUotgbbRBzbCHUE1o2g3FpLCey0jkQhP7bj7RsPfew/KmeLpB8yz8D71thx42qpJBEdhsc'
    . 'xjmMcxjnUOcwaGlBUKKoLq2zC6uQkLbW2f3dXF33jPtbaU8p6Mtg1JStMyMcV8QPNuf2/uheLM8kR0bj2lbNblsy4rcxpVTITLhQW4TU6a3CZUrmUH0bbvfy'
    . '9lNWs7VlamtTz78taILygVcCgNkFw2tvs5jwCQZgozqgUJ0FAMJgNhtlDQLtlI3I6frM/Oj5YbBKE5tCfnh+TM8XSD5lp4H3eMiPXBJEhPxZG6oLjRnQusUF'
    . 'tqbP5EpUsN1Ux0elE2DZrkA2Iag7GW0XdXNbUPsbaU6uNGTGROU2TAvG8oEDzbn9v7oXiy/JFeX62keQ5GdgTm5zQmTG4bUuS5Md0n/5u1KcjGOxhk3XbmSl'
    . 'lX533WGEMI7H4fOronQUAwUFAKK0QJtCe4u9xPI4ZmuD8iEmtSUk2mQ7uudrDPIUvHwQ/JmeLpB8y08D7nAaZW6qPFRH+fIyDcyTkRpYcYW13tRJD4TSyB0t'
    . 'ayOsgsBVzJDkp50Z0yGn1NG82k09qC5UNNm6sqxrbeZUwttJuLixUx0vOpZRIfVIWLUswRA825/b+6F4szyRXn+tpFjOSnYUNuE0JcRuW1MiuQ3tJx/rdiEZ'
    . '7Uijx6nYObjtcjLn2P00SlSuywTyyYf6kf5IDfvNe5U9sdjAdc20mZqPvh+TM8XSD5lp4H22BgEQjxFPBCEtJ7c92RkZGRkZGRkc3s6ylQ21czdXLdHpiWx/'
    . 'xjIKyQ0HbSW6RqNQz8ERWVmWD7EHlDThtLjyEyESI6ZCIsNMZLrqWESJCpC9LZXLAEDzbnwO6F4svyBHXtvaV8RqKxNmNwmlWchUqBPbnNTYjUtkywf/AE8v'
    . 'cc1bRnu/+adWJ0r++t+urbS3luVTqCWhTZ90WG7LUuMjedjoTDWhSDOC8xHmsKkWcOElwokF6I9bISbedLRHvVqxJWnkX3Y7MZBEUdlxZuL7I7PMHHCQS1mt'
    . 'XwQ/JmeLpB8y08D7HA5RyjlHKCQG2FLNqEhHw5GRnTIyMjIyMjILKh07oV06B1kZA9XfIOy33vmQrkXMTyyOytd3YgZdUyuPIS+hx1LSJUlUlet49pA825/b'
    . '+6D4szyNIb242INy7DblS3JjojyHIzsu7ektCa9yI1SnmP6d3/zAXtzZ6OR+ArD2kaIuScdhuOgiQy45JjrS+bZu9kOL1J1/VNuLqDbmLOI+mxebdd9RTtRT'
    . '6p5+4kuOuyn3hygi0sWjcisq5F2KeWZ2xY3MMEJMVK06rfW4XY03uKNSW0uOG4r4YfkzPF0g+ZaeB2sR3JK5MJ6J3ttLdNMEiCY7KRttjYaHTtDpmx0rYKMy'
    . 'CaaSM+3xZGRkZGRkJQtYOMpINyGgKsGkhdlIUFLUs+9mO7JXE4SlOhrhKAgX3DzUSP3yfzx+yrldO9o06plT8lyR2OOJZbkPHIeEDzbn9v7oXizPJ0bWptTL'
    . '6Xk9r8hLJLWa1atp5U93/RHgWcYkKjq5X9G33GisGuRkkJcra39SKZY7W1raWuymOFnR1xb68DlHKCSOUYDcdx411XLVp/um/nZ7Isbn1M8FrgQKWXPJzhlx'
    . 'JSYb0RQQs0GtZrP4ofkzPF0g+ZaeB20bqUPzI5So5lg+yPE5wWEl9hkZGRnUmXVBSUICpURAOzMg5OkOAzz8dVww7JEaIxDb0cQlxFnCOum9zX54fbXWRY7V'
    . 'LS2mxsDlq0gebc/t/dC8WX5OqVGk2p5hMppQ3mwqWykOzzMGZmeraeZXwyT3aw/yrL3LR092sguI6WvJ1gS4y2j0wMDA5RgYGAiO64EVUpYRRvGEUaCCamKk'
    . 'Ihx0AvYhMa2Jedyu1jR9w9ZcjspK31GU657LWHkJkNPtKju/JD8mZ4ukHzLTwO1CzQqJIKWxcxdl/QiEePn5sjIyMjIyCI1DYWQNyM2FWEdIO0fDkh135+FI'
    . 'DDx9vFkHeh90E/1vp3RbJ6MG7aM4ClMGFTI6A9dMoEmY7KPWB5tz4HdB8WZ5Pysl7A9I7O4NtAfhkolFjTH5op71M7/kjnzMAsZ66K2FW6wqykKC33XRgYBE'
    . 'ERH3AinlqCKFwwiiZIJqoaAiO03qpaGwu1hNhfEEIgjiCOpTbiXUDihjZt4X52RgR2N1RERFpKfx2JI1HAiprYTqwYyLaLvtdhIUoFGcMOMqb7ofkzPF0g+Z'
    . 'Z+B3VEvp35zHVR8Y0js85/FkZGRkZGQlC1hTfIFSYqAdiRBdjJWFKNR5+xq6t21Vwq6bFjpJsYsMpPF8ZAf4qsHhEi2F66zwxXNt3VcVbO7Gl7bktPLJ+aB5'
    . 'tz+390HxZnk/Kn2TrH/w6PxyeJxCm1H9aT8zT5YVVxVyK7RKFKCK2W4G6CYoI4cMIoIqQishthLaEarfaaDl3AbDnE8RIc4pWYc4inLDllLdBrNQyOYEscOS'
    . 'z3sjjJn89cvlkrRyOMs7pkkklpIkcmh68NQOdx1XulC33F1L5J9y0sofTPAsZImUkp1sHIbIPPk4XbD8mZ4ukHzLPwe+rldSxbMEzJbSa1Jwku7OudCyY2HQ'
    . 'a46AqdGSFWbgclvu/b8IuspVbf8AH8R2HEUSAHJ93bhnhKY4EcHNhjheuZM1sRW67iaNLO+sEWFh2vnzo+aB5tz+390HxZfk/YxZHJ2OMpdJ9hTB1Ctuzlpw'
    . 'rgtz9V2HGeCIEVsEkk6uSmGg5eV7Yc4njkHOKHzDl/YLDk2S8MjOme3IyKd7asyHFbO5Utq5Vy2DXNQgm06SHtsj0PSLGXLfJCIrK1ipP+oEtX9VkSWClMqQ'
    . 'aFfFD8mZ4ukHzLTwOzGsaSuK5JkuS1sNcifgRHeWFNJbBvxEA7AkhVlJUFLNf3cSQuJJTT2N25Do4EMexFNv4EISuL5Kw9aTJJxIj9i8fBsnklRXoT3aj88T'
    . '5oHm3P7f3QvFl+T8hfXtYlbYIyMtFJJZJaONNuEckrhZ3bt9LHiDYccup7gckvu/YoXyKQsnE2LHUQG0KWvGG9H3dojMzPQ9KCJ0zDjgNWRVH/WB08u5GRbx'
    . '8/HD8mZ4ukHzLPwdaJtvkkwI8gSah5ocplowjmVkZ0yEMuODo3CB9I2DmR0BVm+HH3Hf4DhiqbSwLS7jVgn3c2wGRX1EqzH4Mc5atKuHT5iHFsYnYHKZ9sL3'
    . 'X2pQpZqQaD74Hm3P7f3QfFmeT8hfXuZkKZNtxLhaH9LNpTx1bvT2Jh3O3of2VK9u1q3ktIQwhlX1bDrxNJNRrPsrYXXSnVkFrzpXqxNWeE5yMjI9lFKjnGe+'
    . 'GH5MzxdIPmWfgaocU2bFy+gMWsZ0XC460houVITC5E7kFseococmyHAZg9M/wNC6T1TfWh1sNSzWoQYhzZjLKI7WQ62h5usUthTjiW0Xtu1ILsjr23pCNt/V'
    . 'KTUqDDKI3dqQbnfA825/b+6D4szyfs8BozaNp5LpaK92n4xOCO5vsCQnakZ+wQw64nThqQXRTZRylPJwsg68lpK1m4rtro/QxFr0yIy+STLXyRSMZGQRicx1'
    . 'LHww/JmeLpB8y08DtyMhhHMvAbSVey44p1X8PUXTtUu/s4dpE04aWSbjTI4uPamOPOO98n83ZWQdpM+cURClGs++B5tz+390LxZfk/Kn3T2EWQRY0JRpNiQS'
    . '9E+7Irpa46GpLchF4jbtM/K9XsJU2xH3IZEaYinWpSvdZFk4bZsIyHvcKUSBJUo3y7DFTF333XOYzVkZ0SlTin4FgTGRkZGQlWDsGCae+CH5MzxdIPmWfgd7'
    . 'JcqIaN+VYP8AUSv4tKDWp+i9Lq6y4ZsmsgzHE8knrPvL88ItKuGTypkxMRDrinV/BA825/b+6F4szyflbPsJJqBFykYMY0jzPeOeSUIqvytuKbVeKN97X3IO'
    . 'R3WifrnWECvgrsHocRt2aTUdiwkuxSnWMtE2QI9ibcePPaQTEvYNifKjpdWt9bDO2En7h72bdkKddnJ/W7YKCagKUC0yKNSetEo0nK7LH3Y+CH5MzxdIPmWn'
    . 'gdyE8yjFN+4q+v8AFRKyZOFJQJrVcUWzSma9t52bzC3tW6yOtalq74X5xy40iz3YqXHVvL0IjM2amQ8EUkckymOmf1g+Zc/t/dC8WX5PykeDzohs1jBEDBjA'
    . 'MGPouukKbkc5LEY/zCT7pej4DDe8/YRlJJ2U8uAtx2RWk6So4StSAZmo+8gyxyFoglOqTWEmD9Dkfmi9sJzchqGRkZHOZG5ZS3W+2e5n4YfkzPF0g+ZZ+B3M'
    . 'I9jEV3YlWDe1O/imJkiKbnEtmsZFNbwq1iVxYoyefdkufBEXtyHE/mxjVqO8+bFMGY7TAdlsMB68SQdcU6vWD5lz+390LxZfk/MgNtc2h6YBg9FCO5yyZXNE'
    . 'lwpKXVh4soDjJGciwJQXaPLQUqQTXxEGGeTVWElQttriF7CzZ6ewR+pX9sOV0y9xDpH8GSIPTUoBmaj+CH5UzxdIPmWfgdqE86sYIwoWv5lfO0g3nLbh92uR'
    . '/DkHcKNaOYtGbCI3HduyD0+Q93wfMufA7oXiy/I+ZmPqehnqYUD92rRPOcRe3JlwjZNRZTo4wTpLbNs/jjscmpngn3zdPhxhTdXgcVM7VtX/AJu4wlakDq3h'
    . '1bw6p4dS8N90brg3FjmUMn8cPyZni6QfMs/B7YqMJMGFBz9an+EvzG1UTnxKgyYfZN4fkw4nD90ajvav02V/DYDX54hB5OPjg+Zc/t/dC8WX5HyERmbMcm+w'
    . 'wYMHqYR7tOfnrD9jinvxJdeFeytFpS4TrRtn8MZjl0wYS0tRnQy3xC4Yjtr+mnGbAgr25L6Np/ux9nD8mZ4ukHzLPwexCTWok4IwYUIP6kHtYjPSTb4emuCP'
    . 'w6gw1TwWwwwhjSW0mQxgy0RQSHK3h23Nty+rPTpaleu8Pff41wMdkBXM0WByEYciKL4oPmXP7f3QfFl+T8jDG0XYYMGD7GhFPcrHfZfDb27TuJFwao1mhRLL'
    . 'Q0kon45t9rcSQ6G6GwcDXDD6gdZHYcJpBDBDlMzgQSYIkdnFTO5ToPCrHye8y+yh+TM8XSD5ln4PZCb9wYMKFMr+vUk0q1Za3nmmW47WQS+R0iwFLJBHKQoG'
    . '48YsGzamDhmxXGmcRxSh2dwop/DnB73vJRtSfu8DAg1MuwE2nl15UdWiykxpVJJlXVeVdO7IC+WSXsCBBxlDwdZUyffB8y5/b+6D4szyfjhs5PsMGDBg+wjw'
    . 'qqPJPl78GvZiDieGoyQ4bRtuk6QwY21BFWl51rhWOQa4fgNhuCy0CbG2QsZ+dS9zhRURy6hpI6tAOWYakc5ixZ6mAX1k/nigtS15CCmApJp+wh+TM8XSD5ln'
    . '4PZGRyMAwYUGHNiTaN7U89SWaFFMaMjddMJNwpIlY2VLyDMXzWJIomFSbTix5K7Gd/S8KcHIy9NXuy/uIsN+YuVSTobcKIqbKcRQ18i9qiq37U3I3D3DqnLK'
    . 'uUTkdzhuuy5bTvUZ3YhXIpz/ACpBaKSS0vsGyfdB8y5/b+6F4svye4u1De2jsMGDBgwepipVibLTgcHO8s0KSSif4chOLRRQ2TkwzjakINmbASolkOdJCxsy'
    . 'UDUOcZMxGi7YIhgYGA0X6gwJzPTzE/ngAuwgWhA0konWDb+eH5MzxdIPmWfg6pLJ4xqYUFi0/OnsqX92tyJB4BmY5UmGnlG3+qYvWVdOIst6E6l1L83iS1am'
    . 'isR6Rw99olClqPh6zJvGsJaofC3C8+RKegslX8T8TsbVtZH1vC1XxC/DapLN+zlPkmVbWMaIuHOYpGIumRkZDaudggQLRaScQ4g21dsHzLn9v7oXiy/I7v8A'
    . 'rWKnmf7TBgwYMH2R17b1knD/AA49s3GplkONCXDS0OYhzjmEWe7FCHyfTNmEM6YESLthKTMFHWYKKsFFBR0ECQlOvE7O1cQvz6F2kCBavs7Z6n8UPyZni6Qf'
    . 'Ms/B1jFl/QwYUFBX61N2UEnEbmdMPtuONc3MWQn2BqFstPQ9lheP2ET7BFdLdZjtbz7lJUVx2qq418KNJSGi4kkh9p1h0ZFVdvVhVl0cydfyeW8klB4ljXUy'
    . 'NErKq0VVvzeKJMpr6BX5j7oasxyMEYIxkZEprcR2wfMuf2/uheLL8nu/61gf5u0wYMGD7p/5xFc2ZOc6PvchqdcMKyYUQfj57EuLbBe45ByitrSQCQgYwOdJ'
    . 'DeQN8hvKG6sJPmIcaMYcgr25LqeR0FqQIEC1UnnSpJpUC+OH5MzxdIPmWfg6w/JBgwYMKED9SL2cPu8k1SxzhLvKhRmRrsm2XHLshJluSvs26CLFZtqJuLEZ'
    . 'aU+6wtndURx37k6l0SKeBPreDnS55VnZtXHGJI3tIMropL3FKuQzNR4GPjgq/W2nGwQyMjIyH0cjnZB8y5/b+6F4svye4vprCPD/AGmDBgwYPtWfPXq9lV7u'
    . '/BEhJk4NszHSuGDgLD9Xzkps0KM9MhKsiBEJAN4zHOsZPuQnBDi1ncq0nhU4v6gF2FoQLWajB6EFfDE8mZ4ukHzLPwdYx4kGDBgwYUKpfLPcRtrPVta2llef'
    . 'lcunlBU+QYU4pfzojuuJFfTMqiPUUKVB1iNOW0qbDX6FwpGS9Ywa5+Pb8SxIsd+Hw05Oho2eG6qLJdhvfi5ZlMlvT3/sWVcjrCiNt2vZdEiM9GUQyMiYXbB8'
    . 'y5/b+6D4szye5P0PVtXI5qYMGDBgwfb/ANxf1K9z+/hh3dpwZAkJLTnSQN1AcWLCSlw9ciFY82pNmY2VDZGyQ20jGNbZnqKwSPzRwWpAgQLQgQllljRIP4Yn'
    . 'kzPF0g+ZZ+DqR4PPMRgwYMKCFbbtqhKJp40yDV8zMZ6QbrTjKq6vdspK6mjQmKlhUmqnRJxLTyKcmSXmIn/AUWdYXD8mwh00JVC11biX2ZLjMmxsDspCVKQP'
    . 'r8pJNRs0r7g9BRh+lfbIyNJ9la7uRUDlStMyoNANQyH/AHa7IPmXP7f3QfFmeT3J7Ybu41oYMGDBgwYPtqzyT5YVwa7mMDPCTWo+ydO5RgYGBgco5RBn7AQp'
    . 'K05G4kbpDdG4ocxmEqMjGCUUhvZf/uhakCBAgWhaP/4NE/UH8EPyZni6QfMs/A7IS9yMYMGDBgxPPcj5+RDS3VOMuMnoWBcSXqeHeL6mi4Rb5mm6mmbdtq1d'
    . 'XJ4Vd27W7imza8MVyZcy1p5NhLsYrUSTo1Iejm684+fy/UNQsgorQVDaMV0NEUtbCvTLQZYPWld/SZPISCMTatqaH4jsRbv+Psg+Zc/t/dB8WX5Pxx3dlzOe'
    . 'w/cGQMGDB9n/AFVq5ZsosK4Od5Z4X+ZPuCQZjZUJ8vbHKQwWkOv3ilwTY05hzCLNcjGw8iQjtSk9eImdm4i/mRqQIECBAtX/APB2K+vfD8mZ4ukDzLTwOyud'
    . '5XDBgwYMKBfq1Qz3JQazcYdZDEd2U7K4b6OsM8CU+qhp2DPiSm0yG5TtJw/WSkcSscPTkV1k/wALvLsOJpzUybX2VVXsSuK3X0sS34qVrW6f2URnlTowWVhC'
    . 'uYtbpjbk61C+V+OYSYIEYcbbkN2lO5Gb7IPmXPgd0LxZfk95A+yFI0MHoYMGDB9rC9t6zRh/h17Zt9MaWNnyDmHMMiFCNwYBpEuF2NOrZXDkoljaG2Q5S7eM'
    . 'WeWXDVyvrTyL1IECBAtZR4Y7FfXvh+TM8XSB5lp4HYRmk2nSebBgyCgohXlzo7YdIS41hGYjSIVnHq6yvmnd1kaS9FXw2tUyBgQryIuBRz4zwWeV6QeIG24T'
    . '3ESWmPqN97k+n2zSedzWNo3/AHa33+PWIvbksKCDBakYs+H25IdbWy5pB8y58DuheLL8n4CI1G5Hca7Isrn0MHoYMGDB6lpP/OmM5syC99HFnmfN5eyDC59O'
    . 'UzG0odNkSqxDwcbNlWiTNJwrQnO/i9rngJPCpX+fUgQIECBaTlfl1L6L+vfD8mZ4ukHzLTwO2FI2XAYMKBkK9zbmSEbb+BjRtHO5ewYzqp1GwiCxHXKft5DV'
    . 'XDyOGIMuLIs6NuOVXMhxDm3zfSfexvZ7WOrCwj+7W7e5pHZFd50NH7F2EYnV0exbsa5+uWIPmXHgd0HxZnk/BHcJt11BLS4g216sTcDJGRgwYMGDB6l9Qr89'
    . 'ef8AdWO79cLOfhWmBXVm4NpI5SLsUpIlR25CX4646tYNmbQIyUXZetb1T/29+ZGpAgQIEC0lr5nuxX174fkzPF0g+ZaeB3QZWQYMGQUQzyKtUl1eucCwZPiG'
    . 'tMvQ6Ginx619ziGGlc6auwfcnS3E/wAAR8poWS06tuc5MlrNmJhtrWa1dlY5mMwr2IwR65GQ4hD7dpQLjCCeZtwX/H90HxZfk/DAkbiZEfeSpJpPVDq2zRNI'
    . 'xzpXoYMGD7D+sX89e5/dws9uVFhYg9a6uyNwiG6gG+QN4wbihkxgIIOsJWUuCqP2Q5y4ptyEPINZhJ/mDqN1pRcp/wB0YFoQIECBAgauRJnk9C0P698PyZni'
    . '6QfMtPA74s3IMgoKCyE0ueL2NuuMmo1OK/hYz+0aTIy0ekEyUe7cbL1yOHrxRh11by+2r9mY5+xGCMZ7ciVTsOP3J/0HdB8WZ5Pwl7HFlFLTJjk8FoU2rszg'
    . 'NyTGcgwYPsMVZ8wfL3p3nosPOmRBhYBnkY7eUzBNqCE8owFJEyu5dchl9xhbEtuQlvBjIyLdnYs2PzN6kCBAgWkxzsT8UPyZni6QfMtPA+CPNUyCcQ6SgYM+'
    . 'esyMg/4b27EuKbHWuhUt1XxISa1RU8qGfYiMEocw5u1R/kufA7oPizPJ+IjMjjzkvh2MSifhrb7ml+2Rnt/+a1fLMbjcq2T/ADaQYPKeRgbahsmNghtJIYIu'
    . '1SkpDkyKgTnoroNwcxjIS4aTjy8mk+ZORxU1yWUQ/wBUywZaECBAgQNXKS1GtWpA/hh+TM8XSD5lp4Hwpyk0SxzJUUM+f7RqBKfKuqnrI7GEmA/9hCrn564l'
    . 'BFbCa+Ikn6OA8JPDJkJFbMi/ITSjEdkNEEGCWOcJUajSWBnsV/bcft/dB8SZ5PyRp7jBNvNSA7EbcEiGbJaoPCu4vcokbbDv1R/dkV1dyhSEqBIIu1S0oC7G'
    . 'IgLu45Bd6oKuJSguZIcBnnQwZdhGIVkRJ+o4tZ/SaVyrklh8uwgQISXM9jMDmbUnlPU+6H5UzxdIPmWngfH7iA+aJclvafGfkZrZkgRKx2W/No0RK/h6JEkC'
    . 'XGVUWlvHtJMiI708zihjatvngxFTZEdhDLfsRaH7hRGkSKqHNErhh9AeYdjK1JCjG2CaIwTIJsw2ykgkgn2BLG4GUqeNCSQWRkZ1V9Ln9v7oPiTPJ+Zuc8gP'
    . 'TVOo1L69uMiNF29Fe6c4FZALGjs+Kya7uOkLvlBdxKUFzJDgP3+I+xAiTlRhfmmVUF9ZPufYQIOu8idYzW66te2hSsn8MPyZni6QfMtPA+TPKdl+Z/4G47z2'
    . 'tPEhuV9lEiPVUzrZ0KS2aJN/iHFoUNel2RR7erlFCtK9aYDE2zvGp7fz8OR+WO0M9qk4UHG0PJlcMxXRJpJkQEyZgmEgkEQ5RyjlBGaAhZKGRzBhg3QjCE5G'
    . 'dcjIP6XHgd0HxZnk/Zo/u7PqI0bb1z+lKlcwpXd6rFxIUzGz9ieifbRWTaejqYU57xgXYauUjPJ6w2Npuxd7D74fkzPF0g+ZaeB8RAwYf/PB7ZdK/DhVsFmZ'
    . 'EDFnLm0enCTv9ZJV69WxlQ5tC6ddDlyeJW3HinvpZyf2Rin9q9o/yZ7CBnzHrkSK6LKEumdYBEOUco5QZAyG4ohFaNwI9iyMjILTOh/S4/b+6D4szyfs2/7t'
    . 'cZEeNtdm7vtrIcJOc9ULtPNE+VLLiwmulKCah0ekNgqyOkSK1ODLGqyJQeZ5GOw1YBnnshMc6nHSYbUo1q+KH5MzxdIPmWngfEWrP56/sxkHFedfomlQ7o6a'
    . 'elPDyWm2ZjLLD4YkOxXDWpSvtlCke54BK5TJQyMhIWoF2moZEytbkhxlbK8DAMgZBtvccSWAQyCGQRg1BJZ0P6XHgd0HxZfk/Zt/3aYyI8fb1+glS+cVx5ce'
    . 'LB8HPDInt7kPvQw64EVctQTSumE0rRBFZFQEstNjPaYlREyA42tpQX/ckPw9eYGfYwybyk8raZUjfX8cPyZni6QfMtPA+MjBit93T9uxsyJdtZ9dOk20iRMe'
    . 'sJcj7YiMxyGQJGQTKjBRjHTpBMoIVbpNOpURjBkCWOYEvBEfaZj6BJ5GQ8w3JRLhrijIM9IafzDIyCMZHNgNN82pi48Dug+LM8n7MvbTGQxH29foJUrc0r1c'
    . 'suUWD4Ud5LMH7lKgvRlojPOBNVLUEUbhhFIyQRVxEBDLTfZkZGRkZGRkZGdHWUPJkxlxzX9U/UPxidCkmg+xlpTym20tplSdz5YfkzPF0g+ZaeB8sVzalTUb'
    . 'cr7dLLih0rg2m0hMX26cx02QmOghyDkHKDIEQwIcgpDZKwOYjGC1yMjIM8BIWeQXsWnsZTKoK9gX5zj+2uQRg1CO3udtx4HdB8WX5P2jR8wZY29foJUrc0L6'
    . 'IVyrmp/Vp3dmz78jIyMjIyMjIyMjIyMjIzoZEsrAmosrV5lLxOsqaPWO42hqRKNz5ofkzPF0g+ZaeB8uRZ/mc+xxkJivLHRmkbcZI3GEjqlhTzqgYgQzkLNj'
    . 'mPpR0+Btg0gyBhZglA8mGVrYcYeTIRnAJQJQyMjIyD9wavZAPtmVzUwKhLiBB4URjOhBpveX9C7LjwO6D4szyfsyLJxo2yWh+wkydzUtJH5m0mbbiF7iBkZG'
    . 'RkZGRkZGRkZGRkZGRnTIyM6KUSCsZfWS40syH11WgnEut7a/sYfkzPF0geZaeB8zv54HyEk1BMJ9Q6MkjENA6hhIOc6FOuODAwMDAIhEhqluoiJaRskQNAUQ'
    . 'UQUFAx/caWxtg0ht1bK48lEpP0HMCUOYZGQRj6jPeZEopFUMcumQjK1NoJtOe248Dug+JM8n7OA0XLoZ4KRJ3exP1H90Ff8AdTvb1ZkZGRkZGRkZGRkZGRkZ'
    . 'GRnTIzo5LYZDl7CbFjcuziwEexR5SmQhaXE6TDy99jD8mZ4ukHzLXwPmhKJxCiNJ9xINQTAkKBwkoH9EgdU0kHPfMKcWsYGBgYGO1LanFwIiILOAYUFmFmFG'
    . 'FBXuENDkBkFBQyaTi2SXAZacw5hkEYIxnTPdkPMofJ6G40DEZnbTzDOuRkXHgd0HxZnk/ZwHCNsGZJKTKN4xkZ1V9Y55iOfXhh7mr8jIyMjIyMjIyMjIyMhS'
    . 'ySHLKG0HOIIKA5xOgOcRyVBdzOcC5DrnYhPOHVkrRp1TSkTWzDs1JEZ5P7GH5MzxdIHmWvgfNk0nlueTkd1o+UzCIT6x0XIP6FsdawgKspBhTrjgwMDAwMDH'
    . 'w0KCVIIcwUoKUFGFmDCjDTQJGAfsDCgoGDMRp7jAYfakkZaZBGCMZGRkZGe7IXFaWteUjmBFpkZBfW48Dug+LM8n7NCzbUVirD0lb3eYhHlThCksOhl5GRkZ'
    . '0yM5C3UNhy3gtBziSIkOcUGHOIpqw5aTXQpal6YMYMYGBgcowQykgpZq+4h+TM8XSD5lr4H2CJshojspIXIec78fLRucsjmHODWFKClA/cLUGWQlvAMgsKPB'
    . 'mYMGeB9RygspNi1cSGpDUgY0IwRgjGRkZGRkZ0yMjIyDQQyfYX1uPA7oPiy/J+8/+UqNCnsGai5RWXy4iWrqA6TlxAbDnEsVIc4pWHOIZyw5Yy3QZmehNLMb'
    . 'ChtpIYQPbXKRzEOcxzH95D8mZ4ukHzLXwP4ZDimlxJ7c1Jg8g8mH5DUcFLcmutMkENYBkFBZhwZBqHLkcumBy6M2DzSkKS6gEYyMjIyMjIyMjIyMgzHMMg9U'
    . '/wB1x4HdC8WX5P3haNOcoUnANs9PcEw4odKobDRDlYIc6CG+oG5kcw5hk/4OH5UzxdIHmWvgfw/0CLSW2R3MkOT5LwwKyv2mUN+/0CjCzDhhw/YjMwSBygyH'
    . '/ehkDSI0lcVbbqJDZgjGRkZGRkZGRkZBmDMZHMMjIyEn+a48Dug+LL8nuJtah07o6d0dO6OndHTujpnR0zo6d0dO6OndHTujp3R0zo6Z0dM6OmdHTOjpnR0z'
    . 'o6Z0dM6OmdHTujp3Qlp9I2Vgm3xyPg2nTGw6Nl4bD46Z0dM6OmeHTPDpnh0zo6Z0dM6OldHSvDpXh0rw6V4dI8OkfHRSB0MkdBJHQyB0UgdFIHQSR0EodBJH'
    . 'RSB0b46R4dM8OndHTujYcGy4NlwG04XfD8mZ4ukHzLXwO5DDrg6GUOhlDoJQ6CUOhkjoZI6GSOhkjoZI6CSOgkjoJQ6CUOglDoJQ6CUOglDoZQ6GSOhkjoZI'
    . '6GSOhkjoZI6GSOikjoZI6KSOikjopA6OQOkfBxXgcV0dM8OndFdE5pHUtAn2QbzYU4QXkwptww4w6YTFdBR3BsOA47o6Z/JRnh0zo6d0HGeHSPhhEqOsj504'
    . 'Me499MjI3CIbzY32gchsc+dDMZHMOYcwQf57jwO6D4svyexmMpwsstA5LhjecG84N5wbzg3nBvuDfcG+4N9wb7g3nBvuDecG84N90b7o33BvODecG84N1wbr'
    . 'g3XBvODecG84N5wbzg3nBvODecG84N5wbzg3nBvODecG84N5wbzg3nBvODecG84N5wb7g33B1Do6l4dS8OpeHUOjqHR1Lw6l4dS8OodG+6N5wbqxurG4obih'
    . 'zqHOoE8shuksLi+3ZD8mZ4ukDzLXwOyJXLfTvRIwXZyjHXSR1skddJHWyR1skddJHXSR10kddJHXSR10kddKHXSR10kddJHXSR10kddJHXSR10kddJHXSR10'
    . 'kddJHWyR1skdbJHWyR1kkdZIHWSB1b46h4bzg3nBurG4obihuLG84OodHVPDrJA6yQOskDrJI62SOukjrZI62SOtkjrJA6yQOtkDrZA6uQOrkDrJA6yQOskD'
    . 'q5A6t8dQ6Y3VjcMc5hD60Bq0UQQtLycjI5hkNn+pceB3QfFl+TrHYIkuum4euRkIbWsKSaD/AJvOqVmk3GyfTrD8qZ4ukHzLXwNYUVCW5MlySrXIyMjP85kc'
    . 'w5hkMuqaW28mU3kZGQ0f6tx4HdB8WX5Okdrdcec5z0M9Y7O84SeUnGidStJoV/OZ0bWaFSmyI9IflTPF0g+Za/t+kGP1MiZI33NDVrFpXXSKoiIB1cQw/SJM'
    . 'nmHGF/zhGCMMvKZcdwosjIZP9a48Dug+LL8nRv8ATi6GfZFb2W0pUsGWBOZz8r9PMjw+5KTUbsZ+P8Gw7ta4Mvt0tLUWhMrNIWhTYLQv1I2kPyZni6QfMtf2'
    . '/SOezB0UetXXk0nskx25LchhUZ37RLa1kbayR3Q6OdOE+Iqvl9kVtt2RfQokGT3QYL1i7MguwHo0GRMVY1D9W38xGCEFW5GyMhg/17jwO6D4svydHvZvths7'
    . 'jg4fSjouIkpS+ZEonmtpztL3OHwtKkx2mFvOucN2baFJUhTTK33JVdeu1h+xiPFfluSaedDbFFBjTp7kdiHfcZ/4+6DQV0Bi84ghyobbLjynWXWDIcWlis16'
    . 'CVzjhusiTIH0HD1e40zbVzlbLx21HDi7Fq8jVcKLpGbJcnimDGgOkRqNTakHEL+nJtah9A34ac80g3nE6RfdekPyZni6QfMtf2/Rz2j9lZG6iV2QoG4UyJ06'
    . 'riLuMdjLW7I/C8T1CQyTD9DMhw5R2dQdZjRCFuKNJkqTwxIYr9W4Up1Blg1R3UIqrr0yPYXLsmq7eEY7Tjt5duVQmTHZ8hMd82uHkQHZc1McpRkOHqRFiLHh'
    . '2FIiEQJpRoqadiwjWFOxErtpe3gcJJ/5Gxbbe4nmSPTodpcPWuh1TqYxR3VIrW4hpNEDoOxcN9prSurm5DMqKuK5pVK/qzGRHP8AqLfwO6D4kvydJGh6kWTZ'
    . 'b2mxw6r+l4hPMsTGdxvt4VgNNQq+W7OaqJ7VRYROIpEyRMgw5aOFWm/U40mwXZ3Ebnvrjhxnbcfg8MQ6i09YanNExNpoiJ1hPrGq254z/wAbDKpD1pTyKo66'
    . 'MibNv6VFSdvRMV8G8oo9dC4bvFOL4ipegep9qt4furtNrAHFhZqqWshzKTPtZ08aFT/iyfz0NdHuRwoRog1dYq1kwqiTIk09cxYvx6qXKbfnw5VZaUz9WTNL'
    . 'He4fiVMuY1w5dbJ8Q0vpzzNKldI7SpapbCrixmONC/XaWbS33zdVEP8AQOYhKpyCw2X9LAR7KlGD0h/5tIfkzPF0geZbft+j3+MH9NKMv0/qFQXkNiDE3Apa'
    . 'W0y5SpK3i52daltLtpxe04sfqc3DFcl87iudbsbapZRT8OU7UtuppWJEmjjnEsbuI4q34ZtH5COIYaYdnVVrlo/W0/8AzU7iBiuepW2ra8ROjTn5MF6HZcVt'
    . 'kuqwGKuLEpaymetW3WVtPqhS0CN1sV5pJXVZMqpUSQwhTnDdFBYsJt5VnDmRqdpVFw5LbZiQIUSG1JLEjhZJJqHm5CXUtPrFskneH+G6+JYOVjCInEnFMZ9V'
    . 'jw5YSpCL+I3CsgudJOLU+C4y6lRMOKDcXECtjLOVOjZlWkZOxOTmvqWW3HrVnEyG49DftUkuHpU+co/fIjH/AFFx4HdB8WZ5Okjtgs5PTh0/y3isz9JTO052'
    . 'U3EK6pDHGMZx47qpMSuK4DCa3i1p0fiCrIJ4orFOHxBVpJjiuueWq2qVifxVDjtKWa1cPtOO23EjiGp3FFhFnI4aQSrrjMl9TVIcVYzJsOIE8SVTykcTVT6l'
    . 'XtPHKLxTAkj16qbK54igSIORXcSQX4tnxJCZiip4minF9TohK4or4zXDt03AWriCoipXxLVNJkcS1rDNClb3DzVdMW/LlxIiLniCKcLhZpyNB9cpGhH4qgyD'
    . 'Piar3PxNVqXdXzMx/iaxjWDzK0ocN5pUnfZG+wQKS0odW0SupZIKmNEFHzKEP/Kf1EPyZni6QPMtv2/R7/ED+mlH/hYXtONOJeQuuQt78raZkrqFBxRJb1Zc'
    . 'Uw7D4ogvI9erBI4qr2QXElYaWuKa5x17ieuaN/iitZS7xNWobpbmO3Nd4jrG0WdgdjM4MxzvTXqfiGBZNWqETmaK/hzo85Dt3Xx18Q3iLEjMR+JYSazhDHpy'
    . 'P6KzgWLVi29dQIzkziyM0G+JKxabviNl2NwvGdXaSLeFDd/FVf1Hr9YLHiuOhrORQ3ia0k31Ysjv6xIv+IW5jHB7Dm5YWHQcSt8Q1q0v8SVrSbKauxlh2yYX'
    . 'ArrEoxFZRTB2UUgVxGNxdjFSluxirQ3axlCys0Ot0qFG/OdQ3Z+oxTKysEPI0qfOUfvkRfJuPA7oPiy/J0k9iEGtSEkhOlUxLWqwZfakaSWt1v52OXfVYVNS'
    . '1a2S7OWIklcOSxaVlswcipqk3dodrL72FNoe4gmQZj3wU927UrVxlG5fxC8qzVxKbgtuJnJ7X2EP/NpD8mZ4ukHzLb9v0f8A8XZTv7cgRpKo60OoWidNN89L'
    . 'V7aifLnSpsVVcpPEVU8idxZGaRw9JjdZYcURmGlLNR60dz6W8m5qnyncUQ46HXFPOChsIcE3LOschSeIK2E3XWrPqxW9T0ue6jNn1ObxDBhNPOrfd+SsQhUt'
    . '2ZHiokPqkO9lT5yj9xF8m48Dug+LL8nSR2V6SM9am1biN2s8pz2stJJf/nIf+bSH5UzxdIPmW37fpI/xaGWhGaTgTCltjmPGi1khM6Wct7+eqfOUfvkRPKuP'
    . 'A7oPiy/J0k9kV7ZWSkmMjJDJDJDIyFuobJ1zdc/nIf8Am0h+TM8XSD5lt+36Sf8AFrjRt1bK4ty2sJeaWXOkg9ZxmBMnuSz/AJ+p85R++RD8u58Dug+LL8nS'
    . 'T3e49x7j3HuPf+fhf5j0h+TM8XSB5lt+36Sf8PZgcowMDBjAwMDH89U+cr+4QvLuf2/ug+LL8nST/pUL/NpD8mZ4ukDzLb9v0lf4f9KqfOX/AHCF5lz+390H'
    . 'xZfk6SPp8qUmtT0KRHR2MstON6SIzbdZpWocdctErRK1aZceUIMVt6Lqy0t5y3jPsv6xoy5b0KKhxrsL3N2DJYSK6O28iLAilCmLZde0YgRWohpiS5TMVpdU'
    . 'PcPRm01WkeM7KWtCm1fBC/y6Q/JmeLpA822/b9JX+H5obKXnpTPTv9jcd15LjamViVA2WaqJ1DtlJjutpjs9fLQTUqTHbbhdkGO2+gR0srCMc0luMlLjTaE2'
    . 'sZuNMYS2by+XnGA5GaTWvx2mk9nRyOULbW3pGQyt4y1isNuwTZQUfHZBaS9MfSSH8CMzvvTGSYd7akv61Z/nEHzLj9v7oPiy/I0V+eP8smvW5BTAsHRYU7jT'
    . 'qqM930RXJX1Lrsqrr3kTjIszIqoTptk/XS4aX2a+qeel18V2Od+hDaYjcVR7NSJKWEuQUTmjs2G/U2GiiJixmCYgQ0totorcWYmIqstLNtpmpr4xS5XQ5ahN'
    . 'HGgEtMmwixdp+EmwjMy4DDsaFAVEi28duPMKAp+rONYOiyZaTNixdmXVRZrTrpEh0of/AB1pVuFKqoslTcarlR7HZ3InRqRTrikoPn/wS6hxbJV7DaqyDKjs'
    . 'WSOpb+Bj8jekPypni6QfMtv2/Rw+eF8Trfpkg4iOhegtLI6tfp506+VyAliMVcziNUurjx4ik19ehtyc/CmNOwat6QuLVOrZTTKwqLNhTrOsd5um2lzk/wBc'
    . '/HdfrbGPtQ6uOhYtWEIEuKlmPToU4UWoddi7bkBTsAvVpzMx6E9HNqqvP3Grck4cZjyo1fBWSYUVMoGy7IpHohtVMZDKnNqrElMVIiRikV/TzjEiEZQkoefr'
    . 'W4DOIZS4iZrUUmUEbimYCYjLUXlabjKbrILRSZc2O27DqoxPzLNBPxmYyIsxFW8/ZSYqZMU6Z3aXXJjp7av8h50g+Zcft/dB8WX5OkRXMRlj5WJkiKF205ZN'
    . '2EtlPXyyT6lMMIkOSmnrCW4RHgSGYtsqYbLhSZyoEZqbIkj1edhbinVasTpMUocdt0SJrrz8BXp0etQ44p/Zt5ku4fXIefdkKbcWyuveafYjMJqxHZYkPSJi'
    . '3JpWMp5W8uHIKzmE468t5xiU9GNVtOUUKM24JE5bs1dnMdSN5zaZsJcdL1hKkJ9SmbbL7sdU55bqFT5KmYjT08S7I4wRaTW21Wc1SXp8p9vvIsiUe23pD8qZ'
    . '4ukHzLb9v0g/rNfFIjM2qpmyzFVKcrI3qk3m9Qlh6XIfQy+urYVMdNE1Tjsb3CLSaglz5ThqsZileozAm1mpS3PktKOU+p5binFx5r8cTlqXJrG31uSz9VkW'
    . 'TrPK06tha7KWtZ280y9WnESbKagOyXpBvPLkLjtLfp2GrCObspb8dttFUzHmPxQ/Keknq06thXq03CpLxuvz5UhMV1VWwu0luA/c60v+QemyY8tuQ60t6W/J'
    . 'KMyp5+wl8kRDimlt79q5YvtLU5Yy1pO1mmCsphG7NkPN9sn+jrdIPm3H7f3V55jTixJ0I+UzxIR/oxEEkUZClGtWkBPNKn/li6RFckqyRuQdG3FNOSEpeT9j'
    . 'zrNPx4+Jt5xlTthLfTj5m3FNLWo3FfLgYEOOkky5Kpb+lYjnn3SsQO6tcFk12IcU2otuQFtmj/RG21OHlqKHHFOq1q2cJtHdfoI7iZMaUycd/SNIXGXsIkkZ'
    . 'cp/6IhClmmG3FTOnLmHrQR8r4ge/L3MubTh8j7TzKmV9iJTiS6hsxuxxuxxuxxuxxuxhuxhuxhuxxuxxuxxuxxuxxuxhuxhuxhuxxuxhuxhuxhuxhuxhuxxu'
    . 'xxuxxuxxuxxuxxuxxuxxuxxuxxuxxvRxvRhvRxvRxvRhvRhvRxvRhvRhvxhvxhvxhvxhvxhvxhvxR1EUdRFHURR1EUdTEHURRvxhvxhvxhvxhvxhvxxvxxvx'
    . 'xvxxvxx1DA6pBBcp1fbGjm+s1oYaecN5zWkmYO3rzkI1JRpMp6lFuxFDmiDmiDmiDmiDmhjmhjMIZhDMIZhDMEZgjMEZgjMEZgDMAc0AZgDMAZrxzV4zXjNe'
    . 'OatHNWjmrRzVo56wc9YOesG5WDcrBuVg3KwblYNysG5WDdrBu1g3awbtYN2sG9WDerBvVg36wb9YN+sG/WDfrBvVg36wb9YN+sG/WDfrBv1g360b9YN+sG/W'
    . 'DfrBv1o36wb9aOrr0hVu4RLcU4rWPHXKdabbhx5kk5UjviStk3Gm5Lb8Nxn/AExiEpY/Iw3Jkm+fYkzSddZplIn1BSDdZcYV/pcSvflnEhtQm7az3/iZkrYD'
    . 'c9pYU0w8DgNGPTmh6c0PTmh6e2PT2x6e2PT2h6e0PT2h6c0PT2h6e0PT2h6e0PT2h6e0PT2h6e0PT2h6e0PTmh6c0PTmh6c0PT2h6e0PT2h6c0PT2h6c0PTm'
    . 'h6e0PT2h6e0PT2h6e0PT2h6e0PT2R6eyOgZHQMjoGR6eyPT2R0DI6BkdAyOgZHQMjoGR0DI6BkdAyOgZHQMjoGR0DI6BkdAyOgZHQMjoGR0DI6BkdAyOgZHQ'
    . 'MjoGR0DI6BkFCZIf07IcnJIOOrdPuIzI4d4aATsWcldJFWPQGB6AwPQGR6AyPQGB6AyPQGB6AwPQGB6AwPQGB+H2B6AwPQGB6AwPw+wPw+wPQGB6AwPQGB6A'
    . 'wPw+wPQGB6AwPQGB6AwPQGB6AwPQGB6AwPQGB+H2B+H2B+H2B+H2B+H2B+H2B+H2B+H2B+H2B6AwPQGB+H2B+H2B6AwPQGB6AwPQGB6AwPQGB+H2B+H2B+H2'
    . 'B+H2B6AwPQI49AYHoEcegMD0BgegRx6AwPQGB6BHHoEcegMD0COPQGB6BHHoEcegRx6BHBUMYN1sRgP2cWMU21el/NzKHOoc6hzGOYxzqHMY5jHMY5jHMY5j'
    . 'HMY5jHMY5jHMY5jHMYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyYyY'
    . 'yYyYyfyomyED1KWPUpY9Slj1KWPUpY9Slj1KWPUpY9Slj1KWPUpY9Slj1KWPUpY9Slj1KWPUpg9Slj1KWPUZY9Slj1KWPUpY9Rlj1GWPUZY9Rlj1GWPUZY9R'
    . 'lj1GWPUZY9Rlj1GWPUZY9Rlj1GWPUZY9Qlj1CWPUJY9QlD1CWPUJQ9QlDr5Q6+UOvlDrpQ66UOulDrpI66SOukjrpI62SOtkjrZI62SOukjrZI62SOtkjrZI'
    . '62SOtkjrZI62SOtkjrZI62SOtkjrZIU6tf8A/Z0WI9NegcIsNkzDjRi4rriei/8AldDFdq7rAfksRxJ4hqiQuC/yf+BMQ35SZUN+E5owRKev4zUO00QhTi3q'
    . 'edHb1oIzUu0kIJEhhJKfv4zUSz0hxW5KJsRuKvWVEZRR9uAxVy5LL7LkZ4V8JVhKcbNpzAkRGEcP5CVGlRSJtpOVV2kwO8NVjAYa4aiLVxNBdj/6WZ/w8dg5'
    . 'C/Slj0pY9KWPSlj0pY9KWPSlj0pY9KWPSlj0pY9KWD9jFDGZl2khl+K/WwHrObHp1O3ESj31Ow2Wq7iCC/KvvTaopK/yqt69LEbMh059KqLXvQkfhtFbWsu0'
    . 'EN5i9ro8ZR2USOhfE/7zX1vVtVkaHGq7iq6SdxDGZiTquC3LqzaWR1MBDsCY2tzhpdOaaSRRbSpUBqtuYsj1dd7AhV7tBDaml/UNFT1C7ORXVa5Vg1VL9X9D'
    . 'cXcSYdbJblf/AJYcNQmplhZWrFUxM4knyzgVMy3WfDDsJx+jrpcVRGlWkaIckvSlj0pY9KWPSlj0pY9KWPSlj0pY9KWPSlj0pY9KWHoCmW/5kz/l21qaW3xb'
    . 'PQmRxTYvJXxXZLbVxZYmdlbSbRbfFNi2yXFc/pxX38yvbVxhNxX8QWz0m6etJDVa9ZRWJnFM2QmgRaE5xLP/ADTprlhJr7aTWo4eVbE3a8VOsSpMl2Y9CnSK'
    . '92NxBaSo8/iCdYN117MrWy4rsSdTxXYpJri2wQiXxDYSyEWW9CeTxhNw9xTYuqbtbydFlcT2bBq4rslNSeJ5kqI5YOOQBAnO18m5sStJAoSQ3U8wO9Zp37Sz'
    . 'RYOf6QZ/6GRmkzUZk7Jef0blPso1KU+lnUlqSXxE4siM8n2tMuPuVlE3XDhy0Ucp1xDLc6T1kz/SDPP+xqecWVTcNVbdldSbL/STP/y4z/8ALjP/AMs//8QA'
    . 'PBEAAQIDBAcGBAYCAgMBAAAAAQACAwQRBRASExUgITFBUVIUMzRhcfAiMDKRI0BCU2KhY4FgsQYkUEP/2gAIAQMBAT8B+QAocIQhjfvT3lxqdatEf/rVROoS'
    . 'nvoKpor8RQQQ1QzmqfIa0uNAmQmwBidvT4heanXca6g16Xn5NPm0/JF2oUSnFfWa8EAqIagbVAU+TChOediAZAb5p7y81Ou4/POpxvprUvoqKl4R/Il2qSiU'
    . '84jhQCGoE1lPlQZYu2uTojYQoE5xcanXJ+fS46o1aKlw1xfVVuxXVVfkE11CiiVEdwCY2iAQva2qAp8lrC7coUENUSPh2NRNfkE6g+TVVVFTWFx1hr11qfKJ'
    . 'rrFRH4RVMB3lAIXtZX5TIXNN2J8bg35JPzxrcfk1/LVROsU51BUpv4jqlAIXsbXf8kNqmgBYgN6c8u+ST8+mvxNznhu9Z7FnsWey/EEN9FVVqRRVWILFsrdX'
    . 'ZUIGoqsSc6irvQ+pOcGipXaGLtDF2hi7QxNcHCo1CdYolRHmIaBMbhFEBexvH5ZfTcq/JP5Ct1NWmvhCeyu5NbRfEDsQZs2rLCygiwLduQbs2qmyioTsosNd'
    . '6cOXFAU+STrlRYldgUCH+rUY2vyy751FRUVFRUVFRUVFRUVFRUVFRUVFQrCsKwrCsKwqn5Wqqib6qqrfEfXYEG1NEBTZe1tUPmyVnvmdu4JzpCW+ENxlaUZw'
    . 'hBaVb+0FpVv7QWlW/tBaVb+0FpVv7QWlW/tBaVH7TVpYftNWlh+0FpYftNWlR+01aVH7TVpb/E1aW/xtWlv8bVpb/GFpb/GFpU/thaWP7YWlj+2FpY9AWlj0'
    . 'BaXd+2Fph3QFph3QFph3QFpl3QFpl/QFpl/QFpp/QFpp/QFpp/QFpp/QFpqJ0Baaf0BC1YT9kaEE+zYEy3HKHbyT2Fhwu33zdpiG7KhCrkJedi7YkTD6LRh/'
    . 'dK0Yf3XLRh/dctGH9xy0Yf3HLRn+Ry0Z/kctGf5HLRf+Ry0X/kctF/5HLRY/cctFj9wrRY/cK0WOsrRTesrRTesrRTesrRTesrRLesrRLOsrRLOsrRLOsrRD'
    . 'OorQ8PqK0PD6itEM6itDw+orQ8PqK0OzrK0QzrK0OzrK0QzrK0QzrK0OzrK0PD6yjZJb3UQgps5MyhpM7W81DiNiNxN3aktBMaIIYVpzOSBKwtl0vKRY5/DC'
    . 'b/4/Eptco9jR4QqNqIprUVFRUVLqIQ3HghAcVkcyqQm7ysyDyX4Tt2xPhlvz5eYfAfjYrUhNmIAmmXWlNZEGo3lWbJiEzG76j8yv5eJGZDGJ5on2zCH0iqZb'
    . 'ME/UKKG9rxiaVFhtiNLHblZrnS0w6Vdu4alhtrHr5KcdijuJ5qQlDMxMPBOfAk4fxbAocRsRuJm5RZyDDeIb3bSrVs4RG5sPfqgLDdhXwjeVjhhZ7RuC7U7g'
    . 'jHeeKMRx3m6YiltAEIhTYpCgRg4YT+Qs/wCKSe03Wt8UeEw/Jqq3VVVVFwG0qJaMNu7ajah4NWlHdKFp82ptoQjv2JkVj/pPzo0UQ2F7lMTDo78TrmtLjQKX'
    . 'mIknEof9hMcHDEFOik9CcNSwe+PopnvXeqsCEBBL+atKQ7UzZvCl56PIl0NSEi+diZkTcqbKKch4IzmjneyGSsICixMCMSgUWdNfhRmoh4qWmeDyjMQxxRnI'
    . 'YRnuQRnX8EZmIeKxEmpQKxKUfWoVa7dYCpoFOQoctKiGR8Rvl5d0Z1Ao8LKeWalm+Eie+F1p+Lhe+PzaqPNNheqix3xT8V1FRUQCwqHHiN3FQ5sH6kCDtCpd'
    . 'sG9Z7OG1ZjzuasMQ8VlHqKqRsN9sPpDDealZCLMAliMJ4dgptVnyDZZmbF3/APStKbExEq3crIfil6clP+Mg6lg98fRTPeu9VYEQGCWclac/2VmzeVLWfGna'
    . 'xFIzsSSiZcTcq7KqbiZkZzhdAg1+IopyjGrqqYP4RvLSN+pgNKpzSFgNEyE4qIMBopR34iYVRUupdZUAOi5jtzVOzJmIpfdChGI7C1RojJSHlw96O3Us3wkT'
    . '3wutPxUL3x+TVYliTogCjTvBiNSalUQCoqIBBqDUGqihNeNrQgIx5BZJ/U5CXYNtFTUeKhA1FbrYZWGHclZ1oGWdQ/SsEBx7R/atK0THOBn03WTDwy4rxU/4'
    . 'yDqWF3x9FMd671VnzhlouLgiyDOQ9u0JkNrG4W7lElIMR4iPbtCte0QxuTD33QIWNyKcU4p42p4xQyLoZAFVXheCK7VmMApvTouIIRXV2pz3u3lUUtDcXgqH'
    . 'vQRVl2Zi/Fi7lMS8OJDLXBEIOcBQFNaXbkRTeoEy2DDNB8Sc4uNTq2Z4SJ74XWp4uF743zUR0OE57d4VnzvaWbd4uKjTQbsanx3u4rMdzWa/mjFfzRJO9UVF'
    . 'RAINQamtTJaIeCbJO4lNk2DftTYbW7hqBqoE4agFNl0WGIjCxymJd0B2FyEeIGYK7LpKTdMP8k0BooFP+Mg6lhd8fRTPeu9bpeciwDWGU3/yCKN7Qo9szEUU'
    . 'Gy+WZhZVPKgWbEjNx1opuUiQDR6ib03iE8UdRQ1iCJ5KiEJx3BCVeUJM8UJNvFdnhhfhhBN3oBWbZ2acyJuVFato/wD4w/8AdzGlxoFLQg0KelsTcbd4vbBe'
    . '76Qnscw0dfZnhInvhdanioXvjeVTsM3/ABKJUzGp8LbjdRUVFhQYmQHO3BNkYhTbPH6imykIcEGgbtdt1VVEXn6r4kNsQYXhPseEfpNFDsiC36tqY0NFG3T/'
    . 'AIyDqWF3x9FM967119wonFWfHZFhDDwUaCyK3A8K0rLfL/E3a1D6lHk8ZxNQkTxKbJs4oS8McEMIWMLMWMoko3QvpQVlyZj/ABO+lAACgVoz+D8OHvTiiFJw'
    . 'OKnJ2JBiYGJnxMBU7L5T9m4qVm8ivw1T7ViHcFFiuiOxOvszwkT3wutTxUL3x1J+V7RDw8UwugwQH70dqoqLChAcdwTZJ5TbPHEpslDCbCY3cPmA1F2xYkb3'
    . '8Cjrz/jIOpYXfH0Uz3rvXWG9OKcoUd8F2JikbRZMCm5ycA4UKtSxSx2ZA3ckQnGir8iihKzbPdNP/ioMMQ24G8FaE+If4bN9zlLQMbqqHCwhWsz8ceia2gop'
    . 'uVzoZCc0tNDq2Z4SJ74XWp4qF743TcExoZYDRNE7KfyCl4xjMx0oovxOTYDihKc0JVgTYTRuH5EbAi5AXE3vFRfNzjZdtTvUtFzYYeRSupP+Mg6lg98fRTPe'
    . 'u9dfeKpypUpjMs4uKkbTET4Im9P4FWtZbXjMh71HYWbDrgVWBEKzpF8y/ZuUrCEIBjdytG0BLjC36isRcalBYC44QpaWwNWFT8tDiRWFzwFhWFWvJ4Tmt1bM'
    . '8JE98LrU8VC98dSM6jVAh13/AJWtwVUdTyUeKITC9yloDpuJnxtyGpPeLg6lg98fRTPeu9deA+oosJcaBNg5fqnbU7YpO2Cz8GPu5p5D4dQpqz2TQod6m5OL'
    . 'LPwRAsKwhBVVUDRVKkJF82/CNyl5ZkBmXDU9OCWb/JGK6I4ufvTSmqTAMRNGxYVP2Q+Yi5jSmMwtDbrWIEua6tm+Eie+F1qeKhe+OpFfV1FBP5YUVdaIcLlE'
    . 'a14o4VC+Fo5BRrVhM2M2rtE7Md2KBMrhGLfdPeLg6lg98fRTPeu9dWt0tDc9/wAKZCEMJ6dRPKi71ZtpvgDCdrVAjNiAOapmVhzDMEQK0rNiyhrvbq0UjIvm'
    . 'omBqlZVkuzLYrQtBsoyvFRph8Y43703emlNKa8sOIKFazAPjC03C6SjbsPpK083oRt/kxTU5EmXVfq2b4SJ74XWp4qF743xX4W1QKgnWwnfcERxH5Sa3AqHE'
    . '/SpmWbHAD1Bk4ML6W6k94uDqWD3x9FM96711pWVdHdQJkBsJuFqcFET04qKmbyFLTT4LqtUlaMOZFBv5J7A8YXblalimD+JB2tvDCpWRiR34QpaBDlmYGBTc'
    . '+2XbXipiKYz8b99wTU1BFic2iN1LjqWb4SJ74XWp4qF743zcSrsKaVDN8KFjQlmhNhALZuThQ0XmFx/I0vjtqwp5omTdNj01wO0IIXT3i4OpYPfH0Uz3rvW9'
    . 't1FJyuTCA4otTwoiiJyev1oppc1+Nh2qQtLNbhifUi5WhZTT+JBH+luUrLxJh+Fql5VsFmFqnJpkuyrt6mJl0V2JyxFNuaUwphTDVZDH71MyTofxN2i6lx1L'
    . 'N8JE98LrU8VC98binPxOJTSoSYdl0odtFhKwoEKaFIhXCi4/NAqsKpebqKK2honBQIxhnyTTVC6e8XB1LB74+ime9d63sulW4ozR5pwTgnhRVET05P8AqF7I'
    . 'xaVZ9qYvgiqgU/ZLJj4mbCpWWhyzMDVNzjJdmIqZmHx343qgWxAoJiYUxMUMpitCVynYm7imlPajqWb4SJ74XWp4qF743RfoKBTVDUE7xdLOpECwc7jFY3eV'
    . 'NRREdsurrjaqIiiIuIQRKqq6szCOIlOCLVJv/SULp3xcHUsLvj6KZ713rfD3oqA/BFa5bwnBRFFUQJ6cou6qG5ELCmHCrKm3vOXvCATm1VpiOIxzrqKiAuam'
    . 'phTFDTFPQscu7yQX1NR1LN8JE98LrU8VC98bnioogmphTHUegUHGq7ZFTojnbyq6xCIohRUTUUSsSrrQ4Ton0hOk4zRWl8mfxqHipyy4UTa3YVGlnw3UcFB+'
    . 'F4QunfFwdSwu+PopnvXet7TQp11kTebCwHeE5RG1UVqiBPRUUfCUw1bfLyz478DVJy7JZmFijTTYTcT1CmGxW4mFTEu2O3C8Kes98sa7wqqt4TUxQ1DTFF7p'
    . '3pdBKfv1LN8JE98LrU8VC98b5qHgilNKYVxaUEBqEUWG5i4py4IH5Vm2M3AIsf7J8nAw7WBGA2GPg3XT8AUzBc12BwdyT1GgNiCjlMWc6G7E3dfO+Lg6lg98'
    . 'fRTPeu9dRu0UT4bmGjgpaYdAiB7VAmWR4eNiiKJtUUJ4Tk8bVA+m6Wl3x34GKVk2S7MLVMzDJdmN6m5x8w/E5Sk4+A6rVKz7JgbN6e0OFHKfsrL+OFuVNRqY'
    . 'mKGmKciYJdxQUHeon1I32Z4SJ74XWp4uF743zkDMbUbwgUwpx+DYmnZVVTBVbino7QgdlwKJ+ZLgGK0G6J9KduunXUhG4ioooL8cJrkQi1RpTi1YSN6nvFwd'
    . 'Swe+PopnvXeuox5a4OCmIbZ+CIsP6gnNooEy+A7EwqDa0OJsfsKcQdoUUJ4TlE3qFsJCl5Z8d+FqlJZkuzC1TM0yAzG5Tc26YdieqhYlBjuhuq1SVptjfC/e'
    . 'qKfsoP8Ajhb08FpoVVNTExMUNQ1a8ajRDugp29PvszwkT3wutTxcL3x1JuU/WxNcoalj8AuY6iLkXKv5AGhqpCebMw68eN07NwYTsFU6chDipmZMY+V8h3KK'
    . 'oqKLLh6tSGWTsEalhd8fRTPeu9dWUmny78TVFl4M+3MgmjlHgPguwvF0KM+GatKEcPbVPTlEUlJPmI+FihSjJcYGKZmYcuzG9TU0+YfjcqKiwqiD8Kkrcht+'
    . 'CM5No4VCtCzmzDaj6k9kSE8w4goU1Q0xMUNNIAqVMxs6IX3DY2599meEie+F1p+Lhe+OrFlGvOIbCstzN6lv1BD5NPktaXGgXZCN67M7ghihnZsTp6YIoXlH'
    . 'UY0vOFqgwxDYGhURF9u+Ng++OpYXfH0Uz3rvXWhxHQziYVCtdsQYJptVOZGZ/wCvuul9xRTlLST5p+Fql5Zku0MYp+aZLtxOUzMOjvxPTo8Nu8p0/CCdaQ4B'
    . 'OtGIdydNRTxRcTvKa6ise3XyvwP2s/6UCPDjsxwzUKakoccUeFN2fElnbd3NM3piYoanpnZlNusyUY9rosXcnkV2XON9meEie+F1p+Khe+OsFhpErz1gFhQu'
    . 'KPyJeFgZi4ql2x2wp8sOCdBeEJWIU2S5lCUhhQwBsCrq2742B746lhd8fRTPeu9dQa0uPhT1Kyb5l+Fql5dkBmBitCeZKw8bt6mZl8w7G9TNcs01w0ncmQYv'
    . 'AKy5mZlX1bu5KWm2TDatT4YeMLtytGyTAObC2tTEwqJHwjYjtUCC6M8MarRitgQhLQ7nHUszwkT3wutPxcL3x137KG9oqiEdqBosSr8iipcwVhhEIhNHG8Ah'
    . 'NNVRUTBfRFW742D746lhd8fRTHeu9bxryx2EKBKOmHUaoEBkFmBinp5kqyp3qcmHzBL3phq1OFRRGG4GlE2WiHghIRDvTbO5lNkIYTZeGOCAA3Xy8y6E7E0q'
    . 'RtJkx8Ltjrp6ygfxIP2RcRsRTGl5wtTGss6Did9ZUR5e7E5V1bM8JE98LrT8XC98dYhRBVhCY7EAbqqvycbeaZV30hNlYp4JsieJTZJg3oQWjcEzkiFhRCoq'
    . 'cVwVEH87m7r3G63fGwPfHUsLvj6KZ713r8qzpWJHifDu4qDBbCbhap2eZLMqd6mI74z8b0VB3U1q3VvqmRSFZ1tf/nMfdA8VP2a2YGJuxycwtOEqWmTLuxNC'
    . 'jRnxXYnm4nVszwkT3wutPxcL3x16KB9FOWtVZzOazDwCq9UPErA1M34WhS8EQ20upfRNciFRUVEbxsTXVuJvt3xsD3x1LC74+ime9d6/KsoMEs3Ap+fZKt81'
    . 'GmXRnY370Snb0z6ijvVdfCVllZaDQFvKs61Xy/wP2tRtKWwYsSjxsyIX87ydazPCRPfC60/FwffH5B/Ddi4FBwO0Ixmc1mOO5q/FPILLPFyy2clWm5YlW+zo'
    . 'Aw5hQCAuKoiihE5qqoijqh/Nb0brc8bA98dSwu+PopnvXevyCLoE5Ggd26iiRXxHYnmpvciKOqnNrtCoVhKwFZao1bFiVVtVFhQF9VVV17M8JE98LrT8XC98'
    . 'fkBZUM7SEABu+VZscYcs3OcG7SmRRE+m8lFUQqhE53FHVCqirc8bA98dSwu/PopjvXet7Wk7lkROlZETpWTE6VkxOlZETpWQ/ksiJ0rIidKyInSjAidKyInS'
    . 'jLxD+ldnit4LKi9KyI5/T/S7LG4grskTpK7LE6SuzROldnidK7NE6V2eJ0rs8TpWRE6VkP5LJfyRhROSyonJZMTksiJ0rIfyWS/kjCfyRvszwkT3wutPxcH3'
    . 'x1DEaN5Wazms1nNZrOazWc1nM5rOZ1LOZ1LNZzWazms1nNZrOazWc1ms5rNZzWYzmhFbzTZ1/UszMdtcmRoTG4QQu0QuoIzcEfrH3Rm4PWPuu1QOsfdGcgdY'
    . '+67ZA6x90ZuB1j7ps7BH6x912yB1j7ozcDrH3RmoHWPuu0wuoLPh9SEaH1KqKqrb8bB98dSwu/PopjvXet0CVa0Y4v2Rju3N2eiMZ/UhFiONASnRYg2ElZz+'
    . 'pZz+pZz+pZz+pZ0Tms5/NZz+azX81nP5rOf1LOf1LOidSzonUs6JzWdE6lnROpZz+azonUs6JzWc/ms1/NZj+azH81mP5rMdzWY/ms1/NCK7ms080I7uBVWR'
    . 'dkUKYgGEfK6zPCRPfC60/FwvfG6LFEMVKLHxNsQ/6QgQ+lZDOlZDOlZDOlZMPpCyYfSFkw+kLJh9IWTD6QsmH0hZMPpCyYfSFkw+kLKZ0rKZyWUzkstvJYG8'
    . 'lhCwhYG8llM5LKZyWUzkslnSspnJZTOSyWcllM5LKZyWUzkhDbyQA5KjTwTcyFtgn/XBS02I7a7iN4VVbPjYPvjqWF359FMd671UnCD4nxbhtUWIXGpTn3WZ'
    . 'KiBCxO3lWzKB7M5m8fnGtLtjbi1zd6BINCqZsMs+11meEie+F1p+Lg++Nx+OIXckAgFPWqWnLg/ddsj9ZUra72nDF2hNcHCo+dRG8il9FREU16rHkxGxR6FV'
    . 'VseNg++OpYXfn0Uz3rvVSeyG8+ic66ypTPi1O4K3B/63+1ZbayjAVaEr2eKW8Ly5FyqgVVA3C6qJVbhdW6qqsScdmxNdRFwUEA0xblZjWCZcGHZRRpGGIZfC'
    . 'fWm9R4BjOgs8lPtZjxNdVSzvxAjvVmeEie+F1p+Lg++NzBsTVPRTDgOcFDgPeCWitFLQHx34GKflpeXgBn6lY8UuhFp4XAcVv2ILAVhRagCsKw03J6wlYSm7'
    . 'lSu9EbE1tN6eFhosNUwHfc6tdqjTMaBDxxKHajDxOx41DnmPa93ShaDDg/koE/ihOiOG5RXuiwMUI0JUjMGNDxHepruXJp+EK1vGwffHUsLvj6KZ713qpbun'
    . '/wCkUASaBSEqJeEG8VarA+XIJopJobAYAaq1JTPg7N4vosKwrCsKGxb1S6ioqKioqKiwrCtqw0WGqwBYFCcYZBChWpEh12DatMRekIW1G5BTU7EmPrUr3rU7'
    . 'erM8JE98LrT8XB98bmbk1Wiwvl3AKzJ/s5wv+kqLGgSjDEZvKjRnRn43qxYeGGXc7g6ixrGsaL0XVTaIlF9FVB21blj5KqrRF9E41QfRY6pxoswqq7FCwGHw'
    . 'K0LB5lGxoNdlVoeD5qZGQzssFtarRjXsaHnaAoEBsFuBimu5d6Jp+EK1PGwdSwu/PopnvXeqlu6f/q6Qe1kw1z9yxt5qZgwphmW8qAyHBYIbdwTorGipKmHN'
    . 'dFc5u789K961HerN8JE98LrS8XB98boe5A3T1luaccLcsD9xUrZ0SKauFAmMDGhrfz8z3TvRNPwhWn4yDqWF3x9FM9671Ut3T/8AWrUqv5+V71qO9WZ4SJ74'
    . 'XWl4uD743Q/pvqqqqr+fme6d6Ju4K0fGQdSwu/PopnvXeqktrXtThrOdRZg4rOajECqhEpvT4g3BMd8NUHVRfQ0WZRCJU0RifEKIuAWOqx0QjCix7KrHwKc/'
    . 'fQoEAJ79lQUYg4J0ZMfzRjimxQomMXhSw+MFFWZ4SJ74XWl4uD743Q91NcFVCqgqhVVVVVQuxX1uJVUL6qvyJo/hOQ3K0fGQdSwj+OfRTQpGd6qXjZTw5RYY'
    . 'G0bkW6pFVgHJYAhDCc2u1ZSwC9zaowwRRZaawBOZVZawhYAqcEYfJBgVFhCwBBoWXtqsDeSAA3XUTWqO7Jh4f1H/AKus7ZJxCbrT2TUIn3tueMD/ACPz6/la'
    . 'pv4sSg3D/u60D/7sEakjMZEYPVsytH57dxugTRh/CdoRiQX7jT1WBnWFls6wspnWFlM6wspnWFlN6wspvWFkt6wslvWFkt6wslnWFks6x/ayWdY/tZLOsf2s'
    . 'lnWP7WSzrH9rJZ1j+1lM6x/ayWfuD+1ks/cH9rKZ1hZTOsLKZ1hZbOsLLZ1hYGdYWBnWFlw+sLLh9YWXD6wsEPrCww+sKkIb3hOnGM7raeac4uNXKFDdEdgb'
    . 'vU84SssJcbzdbEuYkLG3e1SM02YhBw38U5ocKFZT27toVTyKxHkViPIrF5FY/I/ZY/I/ZY/I/ZY/I/ZZnkfssz+J+yzP4n7LM/ifss3+J+yzf4n7LN/ifss3'
    . '+J+yzT0n7LNPSVmnpKzj0FZx6Cs09BWaegrNPQVmnoKzT0FZp6Cs09BWa7oKzXdBWa7oKzT0FZp6Csxx3MKyYsT6vhH9qGxrG4Wpzg0VKk6zc4Zj9I1ZG08D'
    . 'cmOKtTrLgxviln/6RsSZ8loSZWhZlaFmfJaFmfJaFmfJaEmfJaEmfJaEmfJaFmPJaEmPJaEmPJaEmPJaEmPJaEmPJaEmPJaEmPJaEmPJaEmPJaEmPJaEmPJa'
    . 'EmPJaEmPJaEmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJaDmPJNsR42xXABdrlZFtIHxO5qNGdFcXv33xpCLLvzpT7KHbDRs'
    . 'jtIK0xLc1peW5rS8tzWmJbmtMS3NaYlua0xLc1piW5rTEtzWmJbmtMS3NaYlua0xLc1piW5rTEtzWmJbmtMS3NaYlua0xLc1piW5rTEtzWmJbmtMS3NaYlua'
    . '0xLc1piW5rTEtzWmJbmtMS3NaYlua0xLc1piW5rTEtzWmJbmtMS3NaYluadbcAfTUp4mp/YRhYpeAyAzAzWBWY7ms13NZruazHc1mO5rMdzWY7msbuaxu5rG'
    . '7msbuaxu5rG7msbuaxu5rG7msbuaxu5rG7msbuaxu5rGeaxu5rG7msbuaxnmsZ5rG7msbuaxu5rG7msZ5rGeaxnmsZ5rG7mi4nWcxrt4XZ4XSPsuzwukfZdn'
    . 'hdI+y7PC6R9l2eF0j7Ls8LpH2XZ4XSPsuzwukfZdnhdI+y7PC6R9l2eF0j7Ls8LpH2XZ4XSPsuzwukfZdnh9I+y7PC6R9l2eH0j7LIh9IWRD6QsiH0hZEPpC'
    . 'yIfSFkQ+kLJh9IWTD6QslnSslnJZTOSymcllM5LKZyWUzkspnJZTOSymcllM5IQ2jcP/ALNFT/jJ/wDjAflHteT8LqLBF6v6WCL1f0sEXq/pYIvV/SwRer+k'
    . 'xrh9RrfsVfmE37FXUNzmxCdjv6WCL1f0suL1f0sEXr/pYIvV/SwRer+kGRK7Xf1+dA/4uB/xcf8AF//EAC8RAAICAQMDAwQDAAICAwAAAAABAhEDEBIxBCAh'
    . 'EzBBBTJAUSJCUGBhFCNScaH/2gAIAQIBAT8B/wCD0JdqVj/XsORf4L7H33qvZv3U/wAJLuSOO9sv8Jv312fGt6LnsvWyy9WL8FR7qF48jfc5f4V6LtfZY2Xo'
    . '+69FpRRRtKKNvsJV3xQ32t0N+1X4r0SKLRYu16LRl6vuRXvpCVd8VZJ9rftVpf41aPXxr8d9aV+Mhd6Q/wCKH2N+5f5F6vs+NIwcuD0ZHoyPRlrsdWPiyjbS'
    . 'djXizaxQ80UJeaY1ToUGyMbNvA/ESMXLwj0ZHozPRkejIlFx8P20JUN9jft3+VWl9t9+9kMlK2SlZ/GSVjyefB6rPWYsjQvPI5+S/NlpebN9cEWvn4JSv8GK'
    . 'onL47G/bv/fXsRNw3q2X7sp0fyZtZtNpRRRRWtG02m02lFFFFdtllm43Fm4ssssvulP9G2T5PTNhsNhsNhsNhsNhtNptKKK96iu++2TpEFfl6OSR6osi/Ar8'
    . 'S9JypEI/4bY8qFlRfdl4I8E5UhedKISr2KKKK0URRWn07p45Lc14PQguEZelx5FTRlwvHPY/wJc6T/Asv8JuiUr1jLaxduUjwZOROikxutI8dsIbjb5pHT/S'
    . 'Y1eQj9PwL+p9Q6C0pYkR6HO+IkPpWd8+CP0Z/wBpEfpGJcsj9PwR/qKCiqiUUfVIeYyJ8+/PnSfP4tFdyxyPS/bFjiVH9Esaq465uBRvSMaJOzE/HblI8GRe'
    . 'SKsboavSPHbDijpY31KvRtJWyGaE/tfY88FLaQyqfB/5UHKlx5//AAz9bCFpcnTZvWhuPqULxWT4T7mL2J86T5/HUWz0/wBnpo2ovti/JJU60yojKjxySlem'
    . 'JeO3IR4JRs8rSyEb7lLgg9uaM9OqhOc1Bvwx40k5P4IqlplUnGovyPp80pOdpWY+l2TTsl0kKaj4I4MUPtQ2df1EI43H5ZzDWUhPXd7E+dJ9i1UTaUUV7ChJ'
    . 'ixftm2KN36HJvslkSHNmOV+H2Zub0aslGi9IxvR9mQjxo4pnpCxrtcxSsjwT+1MxS3QTOqTbjtR6OWW7xyYlJRqQ5E+pxx5kS+p4V8kvq8f6on9VyPhD63qJ'
    . '8Ma6iXNjMfnSUtIQ0kyyEu+fOk+6Me56JCxSFi/bNsUX+i++b8eNFFsUK8sjNPXIv43q1Z6SFiRXdkI8ezLnTFJPkf2HSfVXijsmrJfWv/jEn9XzPikPrOpn'
    . '8s9HPPkj0U/li6FfLF0mNEcUFwtesjWSzHyZP4utIQ1kxLSL7p86T57Yq+2mbD00bUX7klTstIubNn7ZGr15i17mQjx7LVjjWmLN4alp0mGM3chY4rhez1sf'
    . 'CZOW0k7dshCytJPSOke6f3aT50aPKEREmbTavwnbZGCROVeDc3yRQtI8klTrSxexkI8e3KNaRnR0Ev5PvlNR5HmSIzbZ12RRh5G7IxvyLSQ9I6JC7Z/dpPns'
    . 'RBX+LtV3pLz5KI8dmb7r0Xs5CPHuPD4tDVHTZ3inZjzRyR3I9W6aJZJEk68G1/sUEvJOClyenEz5I4lfyZJubtkY2RX8BaZNVqu2f3aT57EY/wAaSZtpG3ty'
    . 'q4plabjy+/IR49yJ1OLzZVMx5ZY3cTpsuPKq+SkuyzNnWNWzLkeR7mYMDyP/AKJxSbSMfnwLR+TabTaUUJds/u0nqtIPz22erBur0bojL4f4n9WNaV7GQjx7'
    . 'bMZlVxTGrJ4ZRVibTtHS9Yp/xnzq8kVyzJ1eOK5MudzdsXkWWSjtWmN+SSp+7k+7Seq0XOvV9X6P/wBkvqGWRPPOXLPK8mOe6Kkc/wAWX/G/wLQ5ULzpEftZ'
    . 'CPHtsic4xGLqI7NkzKkn/E3EesyVVjySfLJSobbIYnNkcKR6cTIkn4FyZORIoor2Z/dpPnuT8afVIqlI3G4afyfT5XgQ+bP6+3ekpUbxNryNNDZHSzKv5e1k'
    . 'I8dy7lyQVxaHyJWeiZOn+Vpjy7Sc93JFWRmoqkjfI/kxprnSXCYvcyfdpPuh9un1CG7CzfXB8kemyz+1HQdPLDjqWld7aQpEXYn+z5IyH5FE2G3tytePayEe'
    . 'Pdxc0TVMjKj1RzkzJD51xKNeDwbkb0OV6L7Be5k+7SeqFphKJRTVMX0zp07ohgxx+1FdrdClYpWO0WSFxQk0xwHFFdlmbqMeH73RD6n083SkJ3p1sbxX+jF1'
    . 'Mo8kZqStexkI8e7iflGdfyEcEsiRPJuYk2O0JtcGNqRsRSHWmP8AQu198/u0nz3Yn57bFJM9TTIfFEX+jzdjj5EvZ6jq3e2BLPOP8rOonLJLfLT6P1kt3oy0'
    . 'nHdFx0hNxdoxdQpc9+Ujx7sODql/LR+FbJOyMNzpEIKKJxiySosjmb8MvWDpj8P3Mn3aT7FpHnSicmjxKJBCpOiUfjRxsUaK9vJ9r0yq4sfGn0qDl1CrRGeG'
    . 'zI464uorxITvjtykeO1OvYx8GfzFMcqJTsSbIxa4NrNhLGicK0hkrkSso4Zk57V35Pu0n2rRfvScb8ih48ihRX4DM+F45aT+n5Zx3Y0Q+mdRJ1tOh6FdNH/v'
    . 'Xr1/7ezHlcDHNT89mQjx2yjYnRfdjMmRen5G7IQcmQgoo3I3o3jlZVn/AIeSX2xNjXJie0lFcpkifCfau/J92k+e+D/j7V+zKSirY+sXwLqo/JcZoWHH+u2U'
    . 'lBXIzT3ycn29Jw+zKR47mrNv6F279pKTYo2yK28Eenyz4iR+m538EfpMv7SI/S8S5ZHosMf6kccY8LTrOgjm/lHkyY5Y5bZG9xFkU0cw7FpOXwhduT7tJ9+H'
    . 'h9zdG8fJ8kf0R77Ooy757fjXzHzEh1bXJDqIP5H1MEPq/wBIfUzZNt8lD7Ok4fZlI8e5KVDdmPG8kqRs2HSpPLG+9yS5JdVij/Y6vL0+aPnkmq0xZLTi+1ui'
    . 'Ct33ZPu0nz34X5rWUqE/PkXhklaNht9mxkvE2XpN/Gu8sssm+3pOH2ZSPHtylQ3Yo2YY7WjNGpEHtaZHNBx3WS6zDH+xL6niXBL6q/6xJfUcz4JdTllzI8vk'
    . 'rSULMmJx0jPWzzJiVd2T7tJ898HUkNaOJS9mmSko8sfUY0PrF8IfVT+B5JPlmRfIpG7tsWkue3pOH2ZSPHtSlQ3ZGNiVEODqOb7KKKKKKKKHEnj8/wAdIyoQ'
    . '1YlXfk+7SfPsPz576Za/Z6kT1f8Ao9SRKXyzJlcmbhPWyUK9ix9vScPsykePalyRViVaY+DKriiPBRRRRRWm+I8qPWN7ZW1WShZtYlS9nJ92k+fYxy3Lb8lG'
    . '1jcVyx5InrfpHqS7uqyedpei0sWksX69tadJw+zKR49pxTEq1xsT3R2kZbfDLRvieqj1WXNm2R6ZtR/E3I9Q59zJ92k+fZ9SX7G2/a6rG73LRK+Bx2cjYhIR'
    . 'Y6fI8X69vpeH2ZSPHZZZZZZZZZZZuFkp2jfCZsX7P/WuT1Ma4R636PWHlN5ZfZZZZZZZZfZk+7SfPZaLRaLRaLRaLRaLRZaLLLLLR6UP0eIrwSUpOzaxRYk6'
    . 'KYkzaxJk8VmyX6Nkv0bX+jazaxxelFHTcdmXgjxo2UVpRRRRRRRRSKRRRRRRRRRXZXdRRRwJ6ZPu0nzo3RV8m1FFFFFFIpFIoooooopFIooopFIor2KKKJY0'
    . 'yUNpRg47MvBHgYlq2J/4U/u0nzpy9Z5fhG5kMrXP57JxtFGHsykeB6y1WrY2WJliei0sbL0T0vSyyxiZZ8EuBTEyAxGT7tJ6R0yOoiErJJJGF+NeNLLEyyyx'
    . 'FljLLGxFlj1cmkV82bz1BS8WSfgi7WlGPsykeB89y1o2m02m0Xg5K02m02lFFG0o26UUbSj4ocD0z00KNaz+7SekeNMiuJCVHiI3ZhXzo0bTabSih6JaVptK'
    . '0oSKKEbdNiqj0kekj0kPx/FHp2JVpRDsykeD50f+Iif3aT50jxrPF8oojjbEq/wKI9mUjwfP+Mif3aT0jx/jrsykeB99G02M2so22KLGvJRRts2m3wUUbTYz'
    . 'ayhLSMfJRtNpsJRrun92k9I8dyibGbGbWUbWbRp2JFeRo22embT5NgkNFFG02jjRsZQ4+Tb5NrNr1ZXblIcDQn37mWy2Jm43PWxOvJuHJsTo3Flll/s3PS2W'
    . 'WWW++fOk+dOH2pm43MUjcXRuZuZbLPk3Fm5lsTL/AEXrbLNzEWWOVlm5lv2Zq0Y38aNHksssssssssssssssvSyyyyyy/arVLzpkXyQla08os3Fm43G43G43'
    . 'G43G43G43Fllllllllllllllllll+zKHyhSa5N6NxuNxuNxuLLLLNxuLLLLLLLLLLL92u2UGvMRZf2eoj1Eeojejejejejcjcjcjcbkbkbjcbiyyyyyyyy9L'
    . '0sssssssss8sS/0aNqNqNqNqNqKRSKRSKRRSKRRRRRRRRWlFFaV2UVpRWlf7Nl/5D/Nvuv3l/jN/jUUymedfJ5KEmeez408lnk8iR5KZ5EUVov8AFb7X/wAS'
    . 'b/4u+5/8R//EAEwQAAEDAQMIBgcGAwcEAgIDAQEAAgMRBBIhECAiMTJRcZETMDNBYXIjNEBCUoGxBRRDYpKhUILBRFNgc6LR4RUkcHRjspPwgIOQ8f/aAAgB'
    . 'AQAGPwL2Op1/RUGz9f8AwR0jvkq/wOgX5vorrdn69dT2nAE8FpNI4j/EF52yF4dfj7JQLx3q63V3nf11fZ6WeFz/AB7h81W12j+WP/daNlYTvfpLQY1vAIsk'
    . 'Y17T3OCfCOzOkzh/h6iuN1DrsVh7LQK63V9f4II42lznYADvQlt+k7+6GocUGMaGtHcM37wwacGP8vf1DrtNFpd1VnLrPESYxiWK0NY0NaCMBw9oayVjXtuO'
    . 'wcFanMssLXCM0Ib/ABGgVwbXf12/2WpwCwwCut2fr19PZmg002Fozy0ioOBUtn+E4cO7PtPhZ3nqrN/lBWniPp1t2Njnu3NFVedZJwPL1Tf8tytf+U7+B49d'
    . 'fO0dXW1K8PZau5KqoMG/X+C2h9pjvgUaPBMa78KUY7xmVJpxXpLXCP5qrRMsnBq9HZHnzOomuZZvSXbtI8aoyPskl0a6Y51s/wDVfnH7waytxjYdRUb2Glpd'
    . 'tNHeN5Qe8CBh736+SkhftMJarN/lBWniPpnsitMYe1wNAd6tEcUbGXW3gGimrMjs8e0804IRwM4u73ZLS9tLt6mHgm2m2tvF+LY+4DxV02SIeLcCgKl0T8WO'
    . '/pnN8jla/wDKdlc6zQmQNwKabTCY72quX1R3MJ0bxRzTQjI77vCZLuuiD7RA6NpNKnIIoGF7z3BOllssjGN1kro4Y3SP3BGSazSMYNbiFKZ3yVjI0W4KGSzR'
    . 'BgDrrvH26+7ZHW+Kx9kwyVOpbhu/g0lkpSVpv+YKGUe/H9CoZ55WRtcwHE+CpZonSn4naIVGSCMbomqr2WqXiCV6pP8A/jK0bHN8xRB1reIW/C3Fy6Ozxhg/'
    . 'c5LUyMUbfzbb/wCq/MDRrOCjs8sEbwxt2pCk+71axrzcxxRfI8vcdZKgeTpAXD8l0g/FZVWb/KCtPEfRQ2fue7HgpLRBOWtYLxbJ/vkvMglc3eGkr1af9BXq'
    . '0/6CrO5tnlF14JJbQBS11XD9MkLSNFumfkprVJA0SNGDm4Gqkf8ABHggywNcb22WnEBXnOtMLvGqgjf78gB5qaWFl97G1a1Ns9qo5smo3aUKld3xaYyyyuld'
    . 'HQ3WYJomLHNdsuadeRnkcrTGwVc6MgBULSD4haipXyMLekfVtdys72sJaxxvEd2RscTHOc49wQG5WgPaW1kJyWiZ7CGuoG1700saTckqadwydNdPRsYalWmg'
    . 'rgPqr9NFjDUq0XRXUf3U4Gz0ePNSeDm+20Cut2R1lG8/ZdLJUrH+DttLGhxaCKFNkfEAxuySLrQgbXa3OphRndzXq/SHfIaqkcbGeVtMlXvDR+YrStkXyxXr'
    . 'Q/SVC37OmqQ6851MOC6WWrZh+EBrPgpJn7Uji45tt/8AVfmWUH+9CmI1hjvplkrq6XBWbfccrN/lBWniPonv+CNPA99zW5LPCPdYK8cx9nY708opT4RvyWh/'
    . 'eGAfumj4pBVX5eze2447leilZIPylFsjQ5p1gp4i1RPD2fVNnhdea79slqJ/u8tnHxC/zQj7o2DJH5XfTJiAtkcsuwz9KwFOGTEA8VsN5ZezZ+kKgFMlI2MY'
    . 'PyimQiONjK/CKKOzV0pHXiPAe23RtHX1nh7JgvHJ47lU+wU9nDWirjgAmy2oCWfd7rMtJp23vgbiVSy2b+aQ/wBFjaSwbo8FV73PP5jXI2ONpc92AAVZrQyN'
    . '3wgXkZMJohrczu+Wdbf/AFn5kU3928OQc3FrhUIvskzGtPuP7l6e0xtb+TEpsELaManBhqyIdGP6psbLU8NaKAUCdLK4ve7WU6M/iRkBPgBuu1tPirrrHN/K'
    . 'KhDofvEI/O6g/dMbO8PlA0nAUqpbPZJ33Q661rRXFGCeedj/AIdRRbaWPbIcdPXkliP4jMPkn2cm6Ti124qgs98b2uFFelc2zDeDV37JsV5zg0UvPNSp5WYt'
    . 'c6jVWyRWhhPeNELpLdbHzP7mV0W/7ptlB05TU+UZbKR/dgL74xhfG5oDqe6chtkrCxt2jL3enzspfBAbVY2SOvmKwskf6ijG5wjjOtrMKoRysZOBqLsCvU2f'
    . 'rXo7PCzxNSvvXTlz9RrqpuosbJHXwcV6mz9aLG3YGnXc180IiGzMGq/rHzXqjP1otiZHDX3hiV0UgE7BqvHEfNXYIGRH4ib1EWmkzCa0f/uvR2VjXb3OqnTT'
    . 'PL3u7/bL7taqeqx9lxy0br3/AMJive6C7IZp3XWj90WQkwQ7m6zxOUNaKk9wQfapRAPhAq5aFqlB8QCvvFqiE0Dhd6Zn4fyQexwc12IIySxxijDpAbq5tt/9'
    . 'Z+aLNaQXQ+64a2f8KrLZF8zRVfbIfkaow2EOFcDKf6ZjJozR7DUIXXBsvvRnXkqcAnMszhNP4bLUZbWKmT8U+4Uy0tsnTx2bB9ob7nDfRMs8YbLLtdIDsDIy'
    . 'aI0ew1CFXtim72OP0WCvTTRxjxKdZrFW47B0h7+CidueD+6qcB4otY8Ty/CzV8ynTzGr3ftl+4zOoa1jJ7/DJUMZXfdWKbZ4HVii1u+J2TpHXLQZ26R3eAU7'
    . 'ukbai1xZQ+5/yjHBJVpxud7PBEzvHo8RF8SgcZWwGU4sH4nBfeGXLO+MXQB7/hxyOtMhbLI006M+54om+00F/wC7bv8AhNnhc1jpDjF/UfwK8fksNQ6vH2eg'
    . '1fwqG0HZadLgg9jg5pFQR3roK6EIFB4nMNvkFXE3Y/DxylrgC04EFP8As0k9A8dLBXu3tyCbpTFJShwqCmwNndNNrdhQNzLZ/wCs/rqMtc4HnK9LPI/zOy9G'
    . '6ECaIXWsaMHpzqAVNaDVmYPfzWOXTke7i7ODekEzR/eCv7rCCAc1clmoz4GYDLIyCUsEgoV0tnkLHEUPii5xLnHEk96bJG4te01BC6eaSr+7w4Jn3iUvuCgy'
    . 'CaB9131X3kSu6at6/wB9U6ad955/gNTqVO89V4+z48v4bcjcHxf3b9S+8dF0Ti2jsa1zLLT4Myx22MC/FLTHxC07LKHeBFEW2aMQfmOLkXOJJOsnMtn/AKz/'
    . 'APB/gvAKvU+Ps+Gv+JPme7omU9H+Y/7J9gkwmgccPDMs8Xe597kP+c+2f+s/2KzuE0I6be7UnMJBummGZEIr2k2pqaqKjG0kFRpItdrGBzL1DQ9+YSATTE+G'
    . 'diCKq0vlDqxjRoVchYXGlV92FjiklxLjKaIhsEcNzRoz+CUCu7up8fZ6D+I0aCTuC6a3MdHENTDrf/wnSOoyONvJfeo3Fkl4uqE5z2hskZo6mo5SWGsUeg3x'
    . '8c+1/wDrPzAK0r3r1+JevRL16JevRL16JevRL16LKHFpAOo70Gljg46hRdAdCmLvBSS2KYvdFtCtV0Ur3gUqKJ7PhcQpHRNr0YqcUxjY3C1XsXKCTpA/pN2p'
    . 'Wfyp722gx9A3DJC5zw7pRXDuVnimkq2X4e5GJlbtARVf9PnYGkDRI7/Hinwu1sNMkUzywtk1UKdFK0dFLrNNX/CFzs34t8EGjWcE2zyMuyONAhDaNOTvOKJY'
    . 'KNrgERdEdoiGH/7uVtB3f0KuWabonFuJO5PjcauaHAlTed31yX3WmOPGlCvXol69EvXol69EvXol69EvXol69Eg5tpjkxpQez0CoFXqfH/BIZLY4Y2/HC3FU'
    . '6cjxc00RbI8dEDgxmyuigaCRiSTgEIWm844vdvKLnEADvKdZbG7ROD5N/gOonvGl6FzR10EXRMHREGu+ihtHQtHR929G1PjoxwukDcppoWXYjtmiMlmirJ3U'
    . 'anPOtxqrZHH2h/2Vzo33tVKKxwydoFGLaz0jBTEK5Z4jddtXQr3RivlKHTxnQOjebVNkmaQ9h0bzar7xOw9D8NKrpYmaY1UBqpJiKXzWmSyMkwdUYJpc3EDc'
    . 'UwRNuxxigr3qz1+MLpSNm6Wq6bMekpiSP6q0R2oX2CrW4V7051kjrIR3VVq6Z9HSasEwt1NBqrRLI6jcRXxUjhqLif4DQKmSncPbsP4u59ncBewNRVa4R/Iv'
    . 'TzveN3d7SXWmLpG0wFK4roImdFFu35ekiPEHUV6sL3mXSSngO4dS8zQ35K1aaIOcLrW7Lcoc00IxCAtlnvOHhUIssUHR+NKUVTluWKC4T30pRVJxP8C8cnif'
    . '/Fnjl8P/ABXXvy8f4JV5uBY3nLFrea1M5r3Oa/D5r8Pmvw+a/D5r8Pmvw+a/D5r8Pmvc5r8Pmvc5r3Oa/D5r8Nfhr8Nfhr8Nfhr8Nfhr8Nfhr8Nfhr8NfhL8'
    . 'JfhL8JfhL8JfhL8JfhL8Jfhr8Nfhr8Nfhr8NfhrXGtca/DWuPktca1xrXGtbFrYtpi2mLaYtpi2mLaYtpi2mLaYtpi2mLaYtpnJbTFtMW0xbTF+GVqpwVWG8'
    . 'qHqLsTC5Vnl+TViyvi4rFtn5rVZua1WbmtVm5rVZua1WbmtVmWqzLVZlqsy1WZarMtVmWqzLVZlqsq1WX9lqsy/sy/s3Jf2bkv7NyX9m5L+zcl/ZuS/s3Jf2'
    . 'bkv7NyX9m5L+z8l/Z+S12fktdn5LXZ+S1wclrg5Lag5Lag5Lag5Lbg5Lbg5Lbh5Lbh5Lbh5LtIeS7SHku0h5LtIuS7WLku1i5LtYuS7WLku0i5LtYuS7WLku'
    . '1i5LtYuS7WLku1i5LtIuS7SLku0i5LtIeS7SLku0i5LtIuS7SLku1i5LtYuS7WLku1i5LtYuSp0kPJV6KN3i1Vs8lPByuStLT1V1q3u+JXY9I7+5aTz/AIK0'
    . 'XEKkmHisde9XXc87pJNGL/7LujYNQVIR0bd/eqve53E/4KvMcWnwV20aQ+Ia1jR7DqIV04tOy7f1FAqd/eV0bDo/X+E4AlYQv5LSMbeLl6xDzWhJE/g5Ue0j'
    . '+AXH7P0V0/IotOsZlDsNxcrxGAwa1X5D/wAf4OxxjOsIsOIdi0pzHChaaZ5f8KoNbsy60VKrM75BYRhbLeSxjCrC7+VyuuBB9p0WOPALCzyfMUWm6GPzPWnb'
    . 'GfyCq/tMnBtF6qP/AOyRaIsrODartn/yii993mcthq7h8ljQq73fC7EK9Bg4a4/9v4BdOtqbIO/A5jfifpFFo2I8B/ge870bN5WLTIfzLCKMfJaUMZ+S9HWI'
    . '/stMVb8Q1ZjoHHFmI4Jkw9/A8c+u8qnwjKGN1lXW4u7znXX6+525FjhiPYdCGR3Bqwssg44L0s1mi80i0/tFrvCJhcsI7dL/AC3QvUoh/nTLQ+5x+SOq9Ym/'
    . 'lAasWyP88hWjFEPlVbdOGCxe4/PMaXEkldnXisI2j5Kjo2n5K9D+layKfsvvLBRw7Qf19vp8WCPhjlYzeQFI4e63+A4NJXZP/Suxk/SsY38lq/gQnnFT7rTn'
    . 'FrhUHuK6SPGI/wCnLH+bRVfhcM9ifxy3jtuydK93RtOrDEq5J8nb8gjjGP0XSRv6SmsUyV95vXdPM4Wez/G/vVYbI61U/FmN1ipGbDD/AJcV5etWk+RoYsYn'
    . 'yf5kpK0ILOz+Sv1XbOHlwWk9zuJy1WLli9aCukY5Q0aygN2aJm9+DlpbB0XcE6M+6fbo+Kk4ZYfOFNw9uoxpK9M/5NWjC3icVuWsrWVtFY0PELShjPyXZlvl'
    . 'ctCYjzBaIEnlKo9pbxHtl5w0GY8c66wVK0x80WOFWnAp0fLhkh84UnEZ7E/jka3KLuDmihbuRjkH/C+73a11O7qK4zX3u3q+/wCTd6J35HN6w2+2dkzYYfeK'
    . 'vSi+dccPut8T/sqyOc89yxo3isZOQWJcUbooc2lTkwBWwV3D5rF6xLitAUzpG+GSCb4mUPEddfcOCaQKE9fHxUnDLD5wpuHtt6bD8verrQGjcOsodIbjisY7'
    . 'h3sXonh/hqKo9pafHraNBdwVRA4De7BentcEfgMV280nAUWhNI3zBXsHN+IZ7N7tI5txoxVBr7ynX/lxyRy7tE5IfOFJxGexP45CdwyiSM0IV5uDhtN3ZL7z'
    . 'wG9GSQ8Buy/Lq2RN23m6mWWPsoG0pv8A/wBK+JziqDX3nNvM5Lu5rF4WLiVs14rBreXWuG4rZPo36+PWho71TuCr3d2dU7X0Td/UR8VJwyw+cKbh7XdYKlV2'
    . 'n7/YaOo4bnL0ZuHcdS0h88/0cL3fJVmfFAPzuXpbW+U7owvQ2EO8ZDVUjuRD8jVpyvdxOZgcN29dLHsnWN2c0bgEGN1lXcb3xK65BjRUlb3HWVecrzvkMj/C'
    . 'mSHzhScRnsT+OQjwyiOMY/RXGa+92/IY5BwO5dHIOB35flm1OdG4+4HO/ZOO8pztw9iocmiCaY4ZjvHFWiPey9y60yfIK4NZzukd8lXv7lU9RHxUnDLD5wpu'
    . 'HtVdlu9XWCg+vstWYeCu3TVYQuA3uwX/AHFrgj8BiV+POf0hf9vZIY/EipVDO4D8uCxNePU9GdmTBUPdmtO8BB7dYV4a+8K675Fb3HWUXOOCvHV3DK/xIGSH'
    . 'zhScRnsT+ORrsoEeN7Eu3q+/5DevvN+ju4d1NyvDBw2m7kWSfI7kRWuRzt+ZU6s8eLXD9keKeMy4wVKq0h/gqOaWnxzyGUAbtOccGpzIp2Oa1tb7sAeCs87a'
    . '1fUO4qjgWnxUdsGI2yO9qLY6VmAeK8FNJMJLkWsMGJKmMIqSz0T36vmnSPZG14u3XN9/flY75JgOp2ifmnMPcadZwRcc287Z+qvOVT1MfFScMsPnCm4e0Ua0'
    . 'lVk0juHsmAJVSLg/MaLTtIPgwVWjA6TzlUiEcXlavSSvd8+uDtxTtx0s1m9uicl5qq35hFzjQKupvcMyOH+Y5IfOFJxGexP45bp2m5OjLekb3VOpGSQ8BuyC'
    . 'SM0IXRhojB1078lwa3ZlOohd+YKRu4qm8ZcMGjW5XWDid6e91o2u4nUjX0jfLVExCjO7NkFTVrC4Ad6LY7O6Rr8Hsc3AoSWcxOia7G87Z8FNZvvDYWtmL2Op'
    . 'hRMEbzJcYGF5G0uw9OY+iv1wpwUUzyyOOzNbedXciWSFja6IARvyvNfHMc4fh0JV7dipD3O0uedfeMO4LAIuaKOzKOdhm+C8FU9VHxUnDLD5wpuGdcibUodK'
    . '3XqIz6NFVpv+TV2deK7NnJbAWpd61uXvLBnNU7vYdFpKrI+OPzFYzOk8gXorOOLzVUv3BuaKLScTx6i5DG6R25oVbTIyAbhpFafSycXUX3myBwDdtpNcN/UW'
    . 'eXwuH5Zt1+w/9st5hxWmdXdmGR5o1qdK7vyQ+cJ/EZ7E/jlDmrDX3jO3u3IudrzOOeVVNcHucJGXqnxCYfHKQx5aDuTHsc/He5Xg0Xqa1JHnB7HFrh3hUdaH'
    . '0y330rSmrPuxsLlaYtcj2FBWaXey6flm336vr1F9jQyP434BYWqIngVdlZTce45KhY9XHxUnDLD5wpuGc5h1vGCdH393FUzbz8G/VUaKD2fBh4r0k8bfnVYd'
    . 'JL+wXooY2ccVpSu4DDrGy2usUfw+87/ZdHBG2NvhlLHirSKEKSA6hi07xnyN+BwfnCGc0+F2cXPIa0d6uswiH75YfOFJxGexP45lQaFUkFfELb5rbbzW1Xgq'
    . 'RiniqnrrHLubdPyK4FVytxFboKLHV1nuT6xPxReW0a49VoxvPALsqcVpPY391pzOPALZc7iVows5KgGSaL4HkL/Lk+uZeds/XM6NvzzKP7Fmk/8A2V1outGA'
    . 'A7shikFWn9k6N+sdbHxUnDLD5wpuGcHNNCE2QfPiukGzJ9cy+/V3D2TAEqrqMH5jRaVor4MFVoQOf53LQDI/K1acjncT18lqk03xuo1p7vHOFqaNOHX5c8xn'
    . '8Rpbn3dtm4rSJYfFYTR81jMzmvRNLzyC9I7DuA1ZkPnCk4jPYn8euJzLztS2Qr0eB3KhyFPb/dSfVFMPhkx1L0cFfktGMDiVrA4BUfI4jM0YZD/KuzDfMVpz'
    . 'MHALSke79l2VfMVoxMHAZdJzW8StK0x/I1WiZH8GrSZI0b9aD2ODmnURklPdIA9Tx/FHXllx2VQZbjNffmAAVJ7k2D8Q6Uh8czpWjTZ+4zcGlaqKpzo+Kk4Z'
    . 'YfOFNwz7jjoSfVOj79Y4rHJeOyP39h0WOK9JJHHxctt8nlFF6OBnFxqqdJdH5cFia8fYpRG9rejFce9SWZ+F9tKeIy+nnYzwriqQQySnedEL0fRwj8oqVjLI'
    . '5g2pHnRCuviMrvicUYmEmMi82ua1+41T6aq1HXw+cKT5Z7E/j1wzG0y7nb1dcMlsh3sDuRQTpIgXOifRzfDLotJ4BaNnk5UWlcZxctO0D+Vq0nSP+dFhZ2nj'
    . 'itBjW8Bl05Y28XLG0tPlxWhHK/5UXo7M0eZywdGzytWnaZT81ia8cx9nJ0XC8OOSzTbwWJnGicz4TReCoMt1u1mm2yDRjwZ4uVVcYKlVDmOO5Y5Kt7N+I8PD'
    . 'JisLi2wtaoBnR8VJwyw+cKbh1GltswKvDU/FUCoOswBPBVLbg/MaLTtLeDBVaMcknmNF6NkcfAVWnM8/P2eeE4TPoR4hRWgYBxa/+hRYD00nwt7vmqWeN8cZ'
    . '/uxT91emmiYf1FadrkPlaFVzXyn87lrjjY35UTmTFsDxWldTgnPiNY2i40786GTe2nLr4fOFJ8s9ifx9iuO1ZlHIVxG9XO6RpZzCPg5WmLe0OVZIWOPBaNnj'
    . '5LAAcMvpJo28XLt73lFV6OCV/HBejgjbxNV2wZ5Wr0lold/N1cB3uu88hf3xPDlXdinXdTqOV0ZaDazWQx7TzRMs8WwwUyO8uSbzHIYj8juKLXChHVx8VJwy'
    . 'w+cKbh1F+P8A/wCq8/5ALxPU4Ru+eC9JPEz51W1LJwFF6OzsHi7FdrdG5uC0iTx9rjnYKuYagb020faD+hZ7raY0WjAHO+J+JyEGXpH/AAx4qlniZEN7tIr0'
    . 'tpld86LooWl7vE6lX7xCXbqFGGdhY8Zzh8Dq9fD5wpOIz2J/H2O67Fv0VQcMtHCoUEzdkOb8lMPGqY342luUw2ZrXFuDnnUu3u+UUWnNI7i72FrxraaoPHvC'
    . 'qtEXxRlBo1qPvIbSuX8yqc02t405MGeAyjxByPP5jl+8tHg//fq4+Kk4ZYfOFNmSOoDJX9lpNo74mqsfpG+GvL4DN0I3H5L0jo4vM5aVoc/wjatCzXvGRy0L'
    . 'kY/I1acj3cT/AAAW6VoMj9ivujJd7Sb+7H9UQ+S7H8DMBk9CyjO97tS9bbe8mCMVsiAZK71luI4HdkbMG1dE/X4FGmNNea6P42kZ1Ggk+Co4EHx6iHzhScRn'
    . 'sT+Psm8blVuZ0gxN1WeQ4XZBkcRroaLH2SA7hd5IveaNGtPu95y+Kqc1sfuDF58FRuAGAGWLiiVXKWuxacCjGfkd46qPipOGWHzhTZlWOLT4KkgEg/dYkxn8'
    . 'yaWFpkr3bslMl+0yCEbveWEcsvmNF6KCKP5VWlK7n/BbOW+626eIVY+1kN1nh4oucS5xxJPfkis4wvupXwTYom3WNFAMjo5GhzHChB71N9nvJcbP2ZPfGdSJ'
    . 'kIa3vval91sYDYa6Tmil/wD4zWP3FPb45gaBUlfnOspgG2Bj1EPnCk4j657E/j7LULx3ZWlXmYPCjkBreaMksfwvI9hc9kT3NbrIGrLM15oI315rdGNQy1Kv'
    . 'HOx7STF2ZEfzBSu/Kc2o7RmI8R1UfFScMsPnCm4dRwyCZ4BnfsA+74q88kuP8IIp0kLtpn9QonQyESRu2HDuOWGvfUftmWeRji1xjIqDTvXpJHv8xrnxy/G3'
    . 'M6Z40zq8FRuMh1eCLnGpPUQ+cKTiM9ifx9mqFR2Dsh8MjS3V3hVYeI3Kb81HddNZ2OlNphZfNdl2FTRQWMxaU0Yd01cQ46vkrNG37t0B0bQ19L16vPggDK5t'
    . 'nsTiTTjq8SUTSlTq3KgRbXa15AhUpwd3Gmd0jx6OPE+JVcwNYLzj3LTJewe5erTOq3Zfj1MfFScMsPnCm6iu9Rx9xOKe7uBuj+GBrQSTgAO9C2XyLXE4Pw1c'
    . 'EC0hso2o+8Zbg1RNu/PqB/8AG/65elfst7t5W951BF7jUnqYfOFJxGexP49dTNwzbknNOGQjxV5hoVHNdobl12ZUgphfG5vSYtqNac4ujcY+0a11Szjk6KMg'
    . 'YVxXQTyhjRWpHghHK7pIWuxcPquks8dYNd1yMscXRDd/XIXy2lrndGWCMM0z3Cp3KB8sLnzWfCMh1Ad1UX9DG+WtWvd7pTmxSlocbxw70XvcXvPeVU7WVzvh'
    . 'xKvd3cFf+NodnR09/SObpa7ujklLNm8aZrfN1MfFScMsPnCmz6ZIxvB+iNf4X6CB7h8WpvNdNO5sk/dTU1fcYXB7ifSEd3goWwV6S8KEd2S9gZnbDf6ovcau'
    . 'JqT1EsXxNryylrQ0jxRe81Jy0AVSOjH5lpl7jv1J8Va0zIfOFJxGexP4+w+CoM8Re6VUIjIFVnJRxVpfcG1T+jZZA2zuxYzF4H5t6kfapK9M4dCz4aayNw7l'
    . 'HLV73xTnHXrH/CtVpksnRdPEayX8HuPwjIbri2uGCqSSfHqana+mUMYKuKmh1vkYQSgoJN1WHOYPhwzag0IXRumdTObHux6mPipOGWHzhTcM+9kik+FwUzPz'
    . 'fwsGGaRlNxwQ9M1vBgxyEPs7zMTi9tMQqWWC7+aQ1/ZGSZ5e86yepjPii09xVMvo2Eqsz/k1ejYAvSSNHgvQx18XIveauOZD5wpOIz2J/Hr6Kp1KnURv/MFJ'
    . 'd3oU17shyX2G68Yqa7Z+jnmF2V17nQIM6OAUbcr0eNF0QmkEfwg4dZedtfTLUoWgDSdUcMloi+F5Uo+BwfnflOtVaeqozSKqdfUx8VJwyw+cKbOAVMsE/wDe'
    . 'xA/P2BkYIBcaY6kJWO6WL3jTZP8ACQ/4mgrDXlZp0oNleij+bljIQNzcM+HzhScRnsT+PX3n8uqad2Cjl/vIwf2UbtzhVF0ekz6I5fHeqHrLztf0y1K/KmX/'
    . 'AHyXDhkc7+8aHKSP44yM/RJC2v2W2tsrtCtty2ytorWVr6uPipOGWHzhTZ17fmQO74ZCzqqDE+Cq2zPA3uwXp4i2uo92Yy04SNu1eG+4hYLWb7XaLHO/+pWh'
    . '2EmLPDw/hEZ+E3cl4dXD5wn8RnsT+PW0Cq7F306t3NWZ/wANW/uioZR70YP7K/D82og5aOXhv6q+7X9MmpABpqVR0kUbd2tB88jpqe7SgVMlmn4sKjP5lIzc'
    . '4j2qPipOGWHzhTZoaO9UHdmW2HcBIPlnUhifJ5QtIRxeZy9NaHkg0LY2LCyGQ/8AyuTrjWMr3MFKZJIXCocFQ5G2yNweTpdGN3+6bYrQawvwYT7p3cFeiwhk'
    . 'xb+U7kXHGZg/1D+ETR+AeMtWYjqofOFJxGexP49bU7X06wjeFIz4H15rjiofyVZkk+F9HKoy0KqMW/TN9HBK7g1djc85otOeNvAVWjK6UjvpgtS1BUGJV9/a'
    . 'H9s17v7twd/TJf8AjaHe1R8VJwyw+cKbNL92GaIzqla5iLdxpmMjrS+4NqhFG26xuAGSVgxJIcAidZOsqriAN5Whff5WrCKnncpWGm1XDI2zOPoZjSm5yd0Y'
    . 'o2QdIPAqO1HaF1/9CrVAdWi7+ilj+F5H7+3Vgiq0e8cAg6eLRPvA1Cd0rqRRirqd6FhZYG3XaLXkaynQsJLCLza7s1o7naOZjr3qh59RD5wpOIz2J/HrOkPd'
    . 'q660R72V5JvJTxfC+vPJHamjBui7wVQsOWTVkAMwiafCq05Zn/svVw7zmq0Io2cG5NSMMJw952/LRX5C3pP/AKra5LBpWDQrpFDktEXxRlBWd+4Fh6nBY+wR'
    . '8VJwyw+cKbNb445scvwuBUw7q1HzzA4e6aoEOvE40aKrRgI8XmiHSdHpNIF3I7w0uWVknxt+mSADUx188AmsH4ceKjjdrc1g/eqtL9zWhTv+KRx/f2m5BE6Q'
    . '+C6SaA3O8g1oo7OzAvOvchYpYXPfqdI7uQMdTDJs+HgrN9zJYyjbxbuVps9pJkj2QSnx33NLTdNCv+oz6MMOIJ7ypJ/d1N4ZocO41RI1HHMuuFQvDuOfD5wp'
    . 'OIz2J/HrA3d10Y+KreaPg5TRfHHXlkoRUK8GPZ4NdgqiGviXKrcWfTMEculH/wDVBzTUHvyYuCMMLsPecO/Mvv2/pmtyzRfA8hPHwPDuqoVUYjr4+Kk4ZYfO'
    . 'FNmUVM6y2j+8iFeIzYDuF0/LJG/4Xj/ZYu5KlNaAEcji3ROGC1MbxNUyQuvXXU2aZOlgeWO+qEtsc4tc+9IRrUMFncHRM0iRvUtqdg+QF/8AQeyhrQXOOoBd'
    . 'J91dTdXHMfPZu1NS53zU8E73TRXK6WNEIPdDi1vzGCkPdI0OChtB2mXT/RfdnRdPGNQ7wnEQthssbNQ+JPANGyz0r80yyffW2aBmsDWU8We0SS2j3T3Z0TvC'
    . '7mlrkWnOh84UnEZ7E/j1bevjf8LgVKFZ/wAxu883HUr0ZFPh3ZlATcOtqvB14IxxfN2Zfftdw3LUtldwWLl3lYCmWU/GA9Sx/HGesqNk9dHxUnDLD5wpuGZG'
    . 'PHPZvhlp8jmyRUe4h9QGiq7IN87v9k4GXu1Nag7fjke3c765JAfCmbFZnta0M13fe3ewmdlnkMQFb9MFHFeu33BtdypbrXIXUrd1KP8A6eHBoFHVVqtjhUxN'
    . 'o1G0sLmB+ppIGHBOZM1zZAcQ7XldHc6WF3uqKzWSyMgjrelujuUkkR0o7uPiFFL94bBOzXXu8FH9lWWTpabTkZWxMkvCmKMMTBA066a8lXEnjnvb8JrnXhrb'
    . 'nQ+cKTiM9ifx6v5ewRSfGwfRRSfC8FVyXW61tlY45LzNe7MN0kV15gmnbpe63csGjJrGTUu5a1XJZp94LCoz4p7Nxp1ZaUQe7rY+Kk4ZYfOFNwzI+OfbIN7L'
    . '4+Wa5ndIzL0Y1tJCvGUg8aI3pGuqO5aDCVpYAd3sbJPtS19CX6mNQttjmMsHfX6pkTdp5uhP+ymjCKEfuvzRO+hUNqtkjnUbQMYdadbPsyrSzW09/grRB8QD'
    . 'wnN6WS82SjY+4jgrM78QtNeGVk/RNlu9zk4WWyMge7W5FzjVxxJ60s+MUWmwtziM2HzhScRnsT+PVjx9ggd8NW/uirPJ8UYyV7jkwBWytYVQ7T+quuFCM0TS'
    . 'tqfdaV3La6kP/u3g/wBMhd8YDusD9/Wx8VJwyw+cKbhmRn82ewHU+rD805m40zGyMwc3ELTi0vBaLQEfSEV3LScTx69zmRvc1usgasn377Qn6GD3QNZT7X9m'
    . 'TPdc1td35jIZ7XdoDR0mNELH9nFtoY3bdex3oyu/BbUDxUtutFoh9NUdGDj4IvimrPI+r49yZaI7RFed7h7gponztknlrot3pk0LqPar33OPpfiRmndVx/b2'
    . 'JrtxQ7wtD0bvDUvSNw7ndxzGu+WbD5wpOIz2J/Hq2u3ewSt+F9eeSIfAS3LgBk1jJgFcAF4e9m9HOce5+XVk15NS1ZbTHvjNMkD/AAu9YfDrY+Kk4ZYfOFNw'
    . 'zKoHfnNf8Jqnmm3pLUFqau5f8ddSKJ8nlFVckY5jtzhRCCLDvc4+6E+I/aB6ZgxNf6KNs7i2Eu0nDcrRYLJFcgjZQfmqnMOtpom2eSYuiZst3KSSftbRsx5h'
    . 'tELo9dAwnEqee2ysYHAaAKllge6LpCdnco57znuY4OxK6Z0TYzSmC0XObwKqcT49bQCpVZC2IeOtesOr5VWMiXhrVCKZrD4ZLrgHNPcUZLNpN+DvGU5sPnCk'
    . '4j657E/j1lO9vX2iPeyvLJaIvheHc8lVrzDFEdLvO7PDJRej397UHMIIPeMmvJqya8tD34KSPvY4hO/I+vWP4dbHxUnDLD5wpuGa3e3DPss29l0/LrbsbHPO'
    . '5oqrsjHMO5wplxVnZ9nRhsRGLw2qs09qYGWokUHf4q23dsgAfuhZJ7Y91qOBoaAFdEXXmuFWu3oN/vGFv9VaWhppW/8AIoyyYsgoabz3J01ptkEMQwY3cF0c'
    . 'M4nbSt4ZaxSvjr8JVZZHv4nr6yGngFsLAEcFXXKe/dmXm4SjUd6odeY5u45l4ejl+LfxVyVtNx7inZsPnCk+X1z2J/HrAe7v6+MfFVqKlj+OP6ZKZNWQxRu0'
    . 'u8juzOllGh3Der8eLN27MwNWnW1X2Gv9OptG5xv81Kz4mdY/h1sfFScMsPnCmzTGfe+ue7/4pPr1FGgk7gvSRvZX4m0QihYXvPcFJaHTF8zMS1uyMll+6NaJ'
    . 'JtqSnhVSdO0feIibrgO/MhlvGd8tLodssqpobbZ2Xo9Tm+KkhlfRkmhe8QcE6Zs0fQOffvVxCYyI3mwihPiopPurn2sa3eKexlmjaHChvJ4hldHf2qKr3udx'
    . 'Psd86zl4ZwkGqQV+eY5vxDN6OVoc0p8kNZIv3bmw+cKTiM9ifx63onfLrmP3OBT1ZjvN3nmmGE6XvO3Zgll2e4b8t6Ify5l9hoVTBr/hWvJqzYJvjZd5JvJF'
    . 'u406t3Wx8VJwyw+cKbNqNYQePnnWmD44/pnC1220CywnZrrK6Oz2gTspW8r1nuOtzzpXhshWttua03BtfJCWF9x9KVVus0ri9xxx8QqFNsX2nCXtZg1wU0Vk'
    . 's/Q2WFtanvKcRqqcosVus3TxNwHBOg+zbK2zNdrcsVc6aS7uveztbvOY7Oh4nMjd455lstI5fg913+yMcjSxw1g5YfOFJxGexP49TQd6q4Zlx50u47+ujk+J'
    . 'oKjk+BwKrvyXUYojj3u3ZgllGj3N35NWTEqowfv3q69tDlBBoR3oRzkB/c7fnxSfBJ9cjj8WPVtb8+tj4qThlh84U3DOo7Ydrzo9xN1SM+FxGYxp1FwCifbL'
    . 'T0FmjF0NbrLl99sExliGJB3JkMQq95oEPsmzO0jjM/I6aWG5DJHrJVptAtkWsubGNal+92Xpw8UruRsf2dZ/u8btZ9uZxzOOQZjYx7gx45rXbxXPpKKPGy8a'
    . 'wqSCrDsvGo5IfOE/iM9ifx6lrjqV06ii05l2Tmqg1HWQu+GrUVZpN8YyGOE+Z2YJZxo9zd61ZusKjvkR3KjtXcd+YI5sWdx3KoNQc20jc29yyRO8KdWfDDrY'
    . '+Kk4ZYfOFNn9DIfKc0O3GqLhqeA7MwVmnszmmVm0wnmpYLRI0zS1owHVVSTWgE6FG0Tn2f7NYXuNS566aRjGGl2jUGutMt0CgFVU48f4BVBw78zxVctTi87L'
    . 'UXONScTmt/Lh1BjlaHsOsFGay1ki72+83/dQ+cJ/EZ7E/j1XQO2hsf7L8wVDmaJWmKeIWiQeqlb8LweeRg/u3FqMMJ8zswTTjD3WlawtawC7lry0V1wq0q83'
    . 'Sj+mZTaZ8KvsNRmPj+JpaqHWF5XdUXbuuj4qThlh84U3UdHMeDs2zS+Fw5tYpHsr8JV57nPPif4NQ7KqDXL+bcrsrA8bxgVsSqkMd3xci97i5x787ia9U21R'
    . '+jka686mpyk4jPYn8eqqFddhMP8AUtzlRwpnUdj49TaI/ijryX7KSHV0jr2YJZR5WrHO1LUscpkhGHe3MvMP/KrW67vaVUEHLaWfnJ5qVv5a9UI/meuj4qTh'
    . 'lh84U3U3XaTPoqsdXLIO+J4d/DdFxC90/Ja6cOqoEOqKfxGexP49XUK5Obr/AI+48VdeFVukM6nUM/NVqvP17swSzDHubl1LWta1LVm6RA4rtm/LFXor1/hg'
    . 'cyoW531QdvyCT+8YCm+OCp1Bce5Fx7+uj4qThlh84U3VVBoVSQfMKrTVTQ/3jD7JWOzyvG8NR6N8TKGmm5dCJ2TOG1dGyd3sNIxRo1vOoLSaZnb3alToIv0h'
    . 'diGn8uC9BN/LJ/uvSQup8QxHWbh4rVh9c2gzin8RnsT+PW3Dpx7j3L0b8fhdrWk2h3q8DUZgz6IPftfTIMgmmGl7rdyxC1Zuk5o4lYzt+WK0RI75LQhA8xWD'
    . 'mt4BaUz+axx6gRzau52Szy7iWoHxT+fUXBqGZVxIJRG7qo+Kk4ZYfOFN1sV7fRSM3OPXeis0rvG6pIb8UJi2ukNKI2oWyObSDdAYK0y21l6OJoPBXTqjeHtO'
    . '9qrZ7W2GyOaNb7qil/u3g/unvGqVof7A2JuHeTuCZDE260Kg1ZcVhiFV0Qa74mYFVs0glHwnAq7NG6M/mGZqWLmhe8fktgfMrF1B+UKtK+JzcNW9UGcU/iM9'
    . 'ifx6+l68PzK7dAzBn3nbX0yA5G2iXEnFo3eOWjpm13DFaLZHfJaEA+ZWDmt4BaUzz81jj1906Ue7cnvYahpDsjH/ABNz8NZzAO7vRduVeqj4qThlh84U3W13'
    . 'LpO6Rod1Po4pH8G5bVap7OZn2fG7epUKL7SskJs1X3DHWoVins1rbZ43R+kvPuqRnSNmcHbTTW8rF9mino2X38SvtIzvLIiA1zmjFdNZHPfJY9FxftOarA+e'
    . '3xwOjjo4HElNuPktNmG17pK6MWFgo2417jVzR7A6bvef2Cc75Z1clyRrXt3OCrA50J3awqmJr2fG3FbXILHHisAOoqcGqg1Z5T+Iz2J/H2QZ15219MwsZq37'
    . '1ZnfkpyyAMNC80r4ezSR1weKFeG9Rn4SRn1zKnachCOLurj4qThlh84U3XWd/wANWZ0Vrc5rmvpUD3aq3Ode6aFl9mOCqraTLdlhIOgLujlngIBEkeo+C9HS'
    . 'O0WTbgGDT4hR2e12psBhlNK4mnD5qzSWWSW0MY69JeFK8EZYvs6DpD78mkVNC1wbHM689oGtHE4+xw+VfM9XV8dHfE3Aq9GelZ+4z96vO1dU/iM9ifx9pvO2'
    . 'vpmStbqbT5oK5/dvIyB3wu67RjefkuypxK0pGD91pSOPBbFeJV6EUPwqmUtcKhPpiK16q+7ZCMh+Q8UXHEnq4+Kk4ZYfOFN107O9hD850ErP+yls7WVJ1OUt'
    . 'hm1vY6M+Kkd92kuR1q44YBWmS0WiGOGZhjo52NVcgnE7ANsCmQSwvLHjvCLiTV2v2iP8uiqdx1ZtOoL2UZJv7irkjbpzQ3qK5X8RnsT+PsgzLztr6Zlxmz9V'
    . 'Iz4mFfNWqLyuySj8teo0Ynn5Ls7vmK05WN4YrSleeGC7O95itGNg+WfXU/errxQ5Sr0fLqKd3eVTUAsNkausj4qThlh84U3XPi/vGEZrSdVRVGeLpGMFLoJ1'
    . 'UTLXoRzMFA5gXpbTK/i72bAFY4LfwC2OZWJaOAWJcVg0IxnU/VxVCtHEblu6igyVyXZBXcdyrtM+LMcc+87MfxGexP4+z3jtfTMus2frki40Tgrn94wjIQdR'
    . 'R0S5nc4LRiefktgN4laczBwFVpSPd+y7KvmK0Y2DgOuuvH/Cxxb3OzKjByo4UObQc1Qalcbs/XrY+Kk4ZYfOFNw66J+5ylb+b2jBjljdbxK0ph8kDcca/EaL'
    . '3G8BVaRcVgwZ+vTbtDJj1FVTMocQVfs2P5P9liqI5152z9c1/EZ7E/j7Ld71U7WZdbs/XKHbineKsz/zge0UIqChEHbTa45lDzVDzzNYG9XW4N+vXR8VJwyw'
    . '+cKbr45f7xgPseEblpyxs+axlc/yhaMNfMVotY3gFi92S84aDf36sPZrCvN1943dVXOqdCT4wqSDX7w1HO/KNapmv4jPYn8fZKBXjtfTLVXW7P1zYn72hA/C'
    . 'aprx7wB9nJJoBiSnzDZ1N4INkxG9VGW64It9ij4qThlh84U3Xwu+AlvW4AldmRxXpJ4m/OqxfJJwC0LMP5itG6zyhaT3H55wjb8zuQjYKAdZfYaFYYP72+wX'
    . 'XAEHuKvwfoKocDlujWVdGc/iM9ifx9k6Q6+7LUqjdnOj8C5qKs7vy3eXsunPG3+ZdoXnc0Lo2jo4t2/jkLz3auKprbuV5p9lj4qThlh84U3XyWY+/i3iiDrG'
    . 'fgCV2ZHHBeltETfnVbUknDBejszf5sVQODR+ULSe48T1QYwVc40AXRjF523ePUUzqg0IVyfRd8XcfYdIY71XabvGSp2jnv4jPYn8fZLveMlSqDZz5B8Lg7I6'
    . 'Pvjf9eu0iBxWlaYudVg57+DV6OzOPmctGOJnyqu3cPLgtOR7uJzNw3oBuy3Vkq1aVWrQxKqfYo+Kk4ZYfOFN19RgQtYjn/Zyo5hWorCM/NelniZ81jJJL5RR'
    . 'eisjeLzVaJbH5QtN7ncT175D7jcPn1FB1N06bNx7l6N2O7v9hv0o5Y58nyz2J/H2S800KxYFjgN2eE+P420+eTTPopNF3h49Rpva3iVpWln8uK0Gyv8AlRej'
    . 'sw/mctExs4NWlaZOa0nE8eoxcFv9pj4qThlh84U3sNBIaeOK2wOAWnI4/P2R8fxtw+WfRvV1BofBUmHSDf3r0b6nd3+w4Zz+Iz2J/H23gg4awukbsux/4Xgh'
    . 'FMDJENW9qr94a3wfgvWWny4rQZK/9l6OzsHmNVg9jPK1adplP8yxxyYNKxoOJW2Pku8rBq7gtpd61LuWv2yPipOGWHzhTfwcPYaObiFhRsvez/bM9I8V3DWu'
    . 'iYLkffvp14vEvZuKD2GrT7IE/iM9ifx9vuu2T+y3grDHLsOWk5jeLlpTfpC1SO/ZYRN+awIbwCxcTk1ZNf8AAo+Kk4ZYfOFN/CKjWqdLe8wqtUf6VpSmm4YZ'
    . 'LzhpPx9gq3EHW3er7Dh9PYwpOIz2J/HPwaSthy2HLYcthy7Ny7Ny7Ny2HLYcthy2HLYcthy2HLs3Ls3Ls3LYcuzcthy2HLYcthy2HLYNNy2HBbLlqetl5XZl'
    . 'bB5LYcthy2HLYK2Cthy2CtgrYK7Mrs3Ls3Ls3Ls3Ls3Ls3LsX8l2L+S7F/Jdi/kuxfyXYv5LsH8l2D+S7B/Jdi/kuyeuycuzctgrYK2CtgrYK2HZ8fFScMsP'
    . 'nCmz9CN7uAXYScl2EnJdhJyXYScl2D+S7CTkuwk5LsH8l2EnJdhJyXYScl2EnJdhJyXYScl2EnJdhJyXYScl2D+S7CTkuwfyXYP5LsH8l2L+S7B/Jdi/kuxf'
    . 'yXYv5LsX8l2L+S7F/Jdi/kuxfyXZP5Ls3Ls3LYcgbRoMbjj3qgkZzXaM5rbasDk2Hcl2T+S7J/Jdm7kuzdyXZu5Lsn8l2TuS7Ny7Ny7Jy7J/JXmRP8RTWg66'
    . '5vge5aitRWo5mJW2FttW2Fgc8cU/iM9ifxzbztFm8rQZeO9y2qcFtuW25bbltuW25bbltuW25bbua23Lbctty23Lbctt3Ndo7mtt3Nbbua23Lbctty23Lbct'
    . 'ty23LbdzW25bbua23Lbctty23c1tuW25bbltuW27mtty23Lbctty23LbdzXaO5rtHc12jua7R3Ndq/mu1fzXav5rtX812r+a7V/Ndq/mu1fzXav5rtX812j+'
    . 'a23c1tuW0VtFbRWsrWVg4r0jA7xV6I3hu782PipOGWHzhTZvSSHooviPeqWeEPd8b1hJdH5V28nNdvJzXbyc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzX'
    . 'byc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzXrEnNdvJzXbyc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzXbSc12r+a7R3Nbbua2itoraK2itty7R3Nd'
    . 'q/mu2k5rt5Oa7eTmu3k5rt5Oa7eTmu3k5rt5Oa7eTmu3k5rt5Oa7aTmu3k5rt5Oa7eTmu3k5rtpOa7aTmu2k5rtpOaxkfzW0VrK1rReQqStDhvGtXonXhu7x'
    . 'mt4p/EZ7E/jmdLLs9w3rHlnaLSVRwI/j9QjIwaY1jfmR8VJwyw+cKbM+9WnY91vxKrtXc0ah/ge+w0KvNFHjabmM4p/EZ7E/jlp3aysNQ1Z1O7vVArpRae7+'
    . 'P1CEjdl+WPipOGWHzhTZQw7IxcfBaOEbcGjOvSno2/utku4ldlyKrA8g7nK5I26f4+Ht1hNlZsvxys4p/EZ7E/jlr3vOf4nWtEE8MnSD59ay1yR0jdzbxzwG'
    . 'ipPch0sMkddV4U6gzdG7ox79MMzUfZ6hpIy3rppkF4UrlkZ8OkMsfFScMsPnCmyvf70pu/LOE8o0zsjdm3JBwO5GN3d+/sri1rnBoq6g1BNkLSGO1O7jn1ZD'
    . 'dZ8b8An2Z5Di3vGbGyaTooyaOfuTW2WStW6TNd3555igu3gL2kaLoZrt6lcDVXbPC6ThqUTpnMPSVwb3ewyxfBpjLH5gn8R9c9ifxyxN/LnXjqbkJpjeNSoi'
    . 'BQluKoUW51Biumc4Q/le01QijYXvOAAV77tXwa4EotcCHDuKbHG0ue7AAJtnkLHsZ7odpnjvy9HBE6R25oXSTWZ7Wb9eRsVpkut7m/Gdyjhs8nSMbM3HdjqV'
    . 'l8zs/wC8WhvSOa2850mofJPslnY59fe1AK7FG57tzRVXZY3xnc4UyWfD3x9MxjPu8t57b7Rd1jJO+eBsjg6gJ4ZPvz7PHO2TQa0nEDejE+7Q6TbuqmcLQ+YR'
    . 'xE92spsNlc02gP0sbxplia4VBeAVALNEIw4GtFQKjhRc1g0nJ8ihd1oXmUGUje05Y+Kk4ZYfOFNlgb4VzRe2W6Rzb8uruCwNWnUulG0z6ZrIXvEV51C53ups'
    . 'H3zR6O9crp1T42yNlDTS+3UUX2xlcNF2u78laImWK49ztFv0Nct1jXOO4CquFpDtVE20A3pQKyR7hmX47NM5u8NVCKEb1ffFI1p7y3BTQ9AyS/qPj4+Chszr'
    . 'GIhXbuUb/LnWiR7WOc0C7XuTQyzX7+p7tlGeal87gnSiGTo24l13BEW2mrQDtk8VILKXGGuiTkfPaK9Cw0oPeKdN9n0D26rrqh3hkLw110azTBWiWS0iMsGA'
    . '3eJ8FBamWtkjn69zvKukuOuar1MMkn+UfqrPHKGlhaKh2ooyRWcvDfcZhRNEjWMY3Fobk6ao1VLfBdI1ji0d4Un3il6nfuRIOn/qrm9K+Mtb45TJIdeAp3K4'
    . '75Hflu/E0jLH5gpPl9c9ifxyx+QZtEG5JBuemDczJeGtuc63Fl+U1phUgDcpHS2WSz6VAH6yFM6eJ5OLMPdxREP2bK+GuDhr/wBletUDHUGs6x81aTdpdabn'
    . 'Cqnils4bZmjQepY4oy688YAd/eoW2GzXXukoTU4BNiAq93cNp/iVJfsxjAw3tcp4mbLHkBRwSvcwOri3WrE2G9ceWnSNcaqy+ZyZCzae66E3pSxzXGjXNOtQ'
    . '2d7i0SGlQoehc94fWpdvUU8bpS9zg0h3BRzQ9LeLgHXj4JtgtOnXCN39Cunhb/28n+g7kLU2Jz3Ft99zW7FNYyzysuvq4uFQBxyQecfRSvMDOmo5t87+7JDa'
    . 'mB/T6FSDhVRu9FRraEU2vFWme133y3u40GKtbD7spH7IwteGUberSqtX2Y21uZHC69qwJVs+/X7RPE+5ec5SyQR32xOunFWexxWVrLQHUr3N8a+KiMzmnpK7'
    . 'Pcn25t/pwCdeGBT5oY6sZrNU2wz0MTzRh+EldLCP+3k/0Hcn/aBkeHCpDaYa0z7R6R94gG5TxX2daLNHcvSsrvNVZvK5XgtVKIK40E8EH96/lTj3pzOjOX5H'
    . 'LHxUnDLD5wpssPkzZXeIGS+R8snSPGj9VU4ALc0agnt3tOZZWu1GQKzlkJLcbzg1V0729TutNlvMoLpe1Ttiszwy9oXWYIugsbRMAw6LcfFTPtlncaOAbeqF'
    . 'bRaLO7o433WVqO9faEDYnMiBF2oVr6GN76G8borSqNktDXl0Y0Xkd24p7YxRjxfA3VTomODLrb1SvulpuuEQvuA1FdC6Gc3dZa2gVptcgvNbptaf2U9iLXEs'
    . '2g9uDk6OOKR4jk0aNOKa84FrwcjrZa4XTSSDRaPd3KV8T2t6MgaXenQnF7XXcMcVpWWcfyFNlhjmY9uo3CgLVZ3R39YI1HeE6J0EjqHBzWmhVydpaegIIcuh'
    . 'nc4C7eo3vQFmgk6FzRSlTirzrG370YicW6VVJY7U10ZLidNpAIKc2yCjCanGqlu6r5+qvAVLnuJUl+OSMkmooQgGskdTULpTy9lw3Gvu/CVN94YX3KECuCtU'
    . 'LBdb0eiOSD2xSFpjGIajZ7VHJoDCRzdY3FPZGKMcL4G7IIz2eq9TWm01mqN+NwPBYRuPyQaYxfubsU2/Ebo13goBHFonXQJpihFb3utT72u6niRgdhUVVGN2'
    . 'gMAhoPodptEXd7cRlZwKOSLzBSfL657E/jlj8gzekPdqyzjgUfBoy4ajqzTC6PpYia0rQhBskL4oz75NaK8bTBVehLp3bmigTm26kJrokDCir98jVzpnAfEW'
    . 'YKv3uP5JzXOdFjgXjAq8602Z3FFtkPTSd1BohFzjUk1JVn6MVuOvO8Avs0vNLrrxO4VCs4s8zZLpdWis9fE/srP8Fw041VmEYq7pAmi1yMbexbeTmOlADTgX'
    . 'twKfG6WgHe9uDleZLHX/AONmKc2esGOF/EEL1qKngprNC6R7nig0aDIxtqkEcgFHB4wKfFY3iSRwoLowbkZZ7boOaLt6lWuVb9k/R/wnCyekf3BraNUsdprc'
    . 'lN6/uKL4ntc490bMSulbJec7WGsxT32dwkldjRraVPipxF2zzJzQibZ5ekr8OpRNtrm6WoFt6pT7NY9LpBdrdoAp5J2mONxvC9uorzZIq/ljxT22hpibXRvC'
    . 'tQuhvHo6bVzR4Iwl5uU1lmiVZo4CehikD3OprUBs0l8Naa4IOcKhB3dvW2FtNW1zVK/NYPatdeCJ35PkcsfFScMsPnCmyw+TNkH5k19K0V5upXtTe8LcAqDY'
    . 'GRx3DMZKw0cw3gh0z+gf3gjBeuRLQc+Y/lCr96A8CCnML3saNT3DApt2QyVON0akC2UyncwK8J75+FoNVa7Ra39G6cimFQFX7xf8GhPtBF2uAG4K176N/qp5'
    . '5Ii4OJw3tO5G7BMG/wDyMwKtIa3/ALd2iQPdRfA4uA77pCdHJamBzTQhNgs9eiaalx945GtkvdK2O50dNeClpr6U/RB9qjd6OW85vei+ISgD420TopbS1r26'
    . 'wgLM0z44nUKKptFzwcDUJ9nsZLy8UL6UACZK0ejjBvOXQzzhj6VpRdHefc/vLuC9bYnMsZMshwDqUAyGCYEwuNQR7pVfvcfzwXrbPkjZrKHXHbTzhVTz0PR3'
    . 'btd5TpwLwaA1w+Sr95DfB2CqJ+kO5gT7Q4Xa4Abhk6IN0qXbu5dFJW53Edy7dq7dqu1N34qKvTA+AV4y3fAo6dynxd66GE3q6yjJTRApVQufqa3Fdu1dFFiO'
    . '85WcCjki8wUny+uexP45Y/JmBo70GjuyufZ3Bg1ElH7wauONd+WneNXsEd4VbeFUbj4GflixJTp3C6NTW7hkjnZtMdVAPdFjrjl7kXNdZovJrK6QAtjaLrAe'
    . 'oYZWF8YOk0HWFGbGylG6TgKfKnUu0ekiftMWjZ5i7caJltmjY8MwbH8I8PFMDrJCAJ+lN0d3+6dBBH0Ubtok4n2H5HLHxUnDLD5wpssHkzSw6pB++Svu94V8'
    . 'HBXGbA/fKR3v0fYOmAvNOD27wgXzBvg9upFtkBlf3GlGhWiW3ui0m3r0u+qLLH6WTuNNFqLiak4k5jg8F0Mm0B3eKvG0Qfz60RZz08ndTZTpHmrnGpOSb71D'
    . 'eLm4O1/yqCBljuOEtcTsY7+9EQvbIe5kSdbPtBl6/qdr6P5K2N+40Mjqhvxf7Z8X3i50eNb+pXYXNleNljNSfK81e81PWgSBpFDrW03wa1Okd35rOBRyRecK'
    . 'T5fXPYn8csflzHO3ZhilBpWocECwUa0UFcw078f478jlj4qThlh84U3/AO9+Wz/5ebUa1ukG0MlK5S5xoB3q97owaP4+3gUckXnCk+X1z2J/HLH5MzHZKqCM'
    . 'mvLryVc5F38d+Ryx8VJwyw+cKbLZv8vOD2OuuCpOLh3jUqtkYfmsXDmtu+dzVjos7mj/AAA3gUckPnCk4j657FJxyx+XO1rWta1rWtf8f+Ryx8VJwyw+cKbL'
    . 'Zv8AL/wW3gUeOSHzhScR9c9ifxyx+X/BX8pyx8VJwyw+cKbLZv8AL/wWzgfojxyQ+cKT5fXPYn8csfl64NaKk4AK/LE5jb1yp35srnziMsbVoI28tlna3TkL'
    . 'rxrlkjjs0c5cymn7niqPs7LObo0Waj45l2NheaVoMlte9tXRR3m46sxscbbz3HAISS2eOEPGHR7OY2GKl52qqtplbV0UdW46jm0Cc6WF7Qw3ST3HJazI2vRx'
    . 'Xm+BTbba5X3CaXIwr1ni6KOlA2uWO122WS7JssjH9U+64WSG7o3sVaLQR6RjwAa5AaGhVntAb6R7yCa5bkLbzqVorr2lrh3Hqf5Tlj4qThlh84U2Wzf5fX+k'
    . '7Nuk/SpgizCmsY1wzXOjjc4NpWiMcjS1zdYOQOG0zCXTBxOqieSI7rG1JfiB8kI4nSSFp2jot+QUMIlE7HFtS3BSxt2WuICskrRpyXr2baS8V6OK83HvyP6a'
    . 'Ux0bVtBWpQvVu99F6JtoDrxp0g1tURbMHlw0h8KdHEKNAHemCZzmx10i0VKIYSW1wrlgn1PfIWk+CcWWqOQh12gGsb8290L7t2/WndvyNvsLbwqK94yBs8hj'
    . 'Z8QFVhltcrhpx0upsgmaXk0MfeM2GN4q1zqFSMbqDiBkDMKazjTBaGw4X2Y1wzm8CjxyQ+cKT5fXPYn8csbt2HXWOWyQX9HTczXVXegnONcd6YLPA9zbgrTH'
    . 'SVib0LqOHpzVW6lnNR2NSgLTZ5BFQ1rgv+4sp6Kjg4uGA8UaIRvLSbodgvsyNxoHSkFWmNlgMLoOycBtpjZ4JWxe8aUVognstp6OUUvRtxCskYv1aw7e1TxT'
    . 'vvMske662tV63af/AMapZ3veymtwoharLG9wBu6IrXwUQcOiEwa57R7tV9rwa7jKKywmx9K20Nq+amyVaZDZ/vUkT+jDP6oXGljHtD7vwpkkME01nprGJxCD'
    . 'WiYVlqOm1pkXdrNFapn+h6F1Lhxx3Jloisf3qWUmtRW6EOkb0TXyYhmF1fadjj0ndHRo3oRQfZ9JK6T3jWpHmzMNqbgW2c6neKdaJrEZ5SaNjPcN6Iibda5o'
    . 'dd+FQyWeLpHh7ukLdoIgxWh141Na4qzRloivMb0jWe6vtGyR4noqM8V0Mlmk+7yYPDhhxT2tNWhxAKFrIJq+la4NCrZrM7oSBdLBUFSWW1QPFlcK1dhdPgo2'
    . 'vs5kY1+JI0SF9pQWYXz0wIaNyk6eIRP6Vt1zhiU6wPsxFnjiq2fcd6sv+a5WeWytfMJW4/lKZYHWMuvsxtH5laHMhu2qoDC8d3fRSxzRYxQ3+mpgHbuplk8K'
    . 'ZY+Kk4ZYfOFNls791WdXdcI56x4hw2aqGdrjeMlx9e5T2aOxua6JtY5fjQk6CTpukpT8qsno5KyH0v5Vbr0RFxw6N7u9fdfuhxjvC0fmVofJBIHtHo/Eq2Ge'
    . 'C5QAtc4YqFstLhd3qRoglaCfdBopHWmKWl00Jwq5Tulhka5rdAbyrHWKSsh9L+UJxs0MtGu0cK1CbPDAdMVfGPdK+yr0fRy3qOHzU/8AmFWIxRuku3gbvcrF'
    . 'ejEcl0hwop5XRdP0TKiP4ioJ44uhEzalm4qzTMcXdM3GvcVa2Nxc6E0CndJC8SCnR1wxQgsVi6V3vyvbtcFZ3/diIzQyXRohymFpjD5OkBiuY4KMyxdHIJsK'
    . 'jFwT/K36JzLLCy+TpSu90KR7o4rTOzAmAd6tH3izlreiOk9uoqUFxDmx32+Kg6JjnlshqAmGWLo5el7xiQqTvcxlNbRVetT/AP4037tK+TfebRWno4+kmBbT'
    . 'eB4K70Vo1XaUOpWNvQXLQ4lt3vcporVE4dA29G9w1eChsxspcJY733jc5Fkf2eXSl225vcr9oayC002I3a0GtFXHABRtmsX3h8jqPI9wL7Ts0WkQQAFanTwX'
    . 'HAtuOcMeCiidsudinzNshszoX3fMELwrcBfd+KncmWx0Bglc4sc09/ivs97XlzZaOxTxLE9sV8knwRls9jfDJG+6W7wrMeikvvPpPyq3h0Og1o6OR2dNMdUc'
    . 'Zyw+cKT5fXPYn8croT72pU630Mz2cFQ2l/ywV2O0SAbqpzfvElHa8U0/eZNDVimdN9q9HV9C0jV4p0brS97PrkbaWWyOF5AD2Sdysn2fZZQ4MOMpwF4p0X34'
    . '2i0OwqNUaeye3ujbdrj3ncqfeZEXPcXOPecykMz2A9wX/ULbahdDtVavcQrRI1xYJzpDeEyea21YRebZ2HWpLZ9+bZWudp44p87p2xWeKjdI6RCd92lfHFqa'
    . 'Felkc8+JQkjcWuGohWiyWmbozKQ8SO3q/J9qN6LX0cfvJ/2jaJ2RxdIXdH7xT7UwmNznVFO5NjltkjWE0J3BP+62g0rS+33l0n3h97UjJI4ucdZKrDI5nBUN'
    . 'ocvvlqtLWsa7EVq5xT7UwmMk4U7lddaH0OTob7ujrW73VV2Od7W7ldlne5u5dH95ku6tavRSOYfBQl1sNoJbUt+AroDO8x/DVCzdO1kbKv0zgFHZrBO/oom0'
    . 'Lh7xRjbaH3SqG0y04ro5J5HM3E9S2Aa9bssfFScMsPnCmyy2bv22cerFpitUUbiBfY/uKZYYZmyuL7z39yex9t6ecijWtxDPFXvvMlU7/uJNLXigySZz2juK'
    . 'rPbA83fRwtNUH/8AVavDL12737lffbjK3C627QOPfyyUFofTxxQLp5KjEYoONofVupO/7iTT14q6LS+ic5szwXa/FCZ0jjI3UT3Ivcaucakq7FOYmk4p1bR9'
    . '4pgH7058VpbZ7m04nuTIY523IW4yye9vKhs0Dr8cA2t5QfG4scO8Jr3WiSrdS9YcqC0vRpaZMd5QdNI55Gqq6SV1529Pjs2LxJWRo1kJz4GTMoMTRUk+0r1W'
    . 'Xiy73/CnySTMfPIy6xjDWle9HoZXMqqyyOfTfmXo3lh3hesOQl6V/SDU6quSzvc3cr09sD9HQgaarG0P+SqVZ/OFOI5nt0z3q/G9zXb1SaVzxuTGRvDHk4OJ'
    . 'pRfdTafvMjjV7u4eCD2OLXDUQvTWkUYKkyHUFFFAaxwNuh29XTaJKcUP+4fgnH7xJpa0InzOcwd2c2L8SfSPDLD5wpPl9c8eCflqF0jdr3h/gjpX7XutV46z'
    . 'lZ4Yp3jhliP5gph4Vyte00LcV95i2XbQ+E+xBhcbo1D2a9G8sdvCuyWh5G7rw9ho5uIKL3GpOJ9gNpnwhZ/qTpXfIbhlhH5qp3iQM90fzTZPkcy81aOg/csR'
    . 'T/AmiKrGj5N3cFeccx0p78AmxfM5jHdz24p8R905atxB1tOoq/ZvnGdYVDgf8C0aCT4Lpba67ujGsoClyNuywZj5zqGiFHD/ADHPD9y3tcrrs2lbw3FaUI+R'
    . 'XZu5rs3c12Tua7J3Ndk7muydzXZO5rsnc12Tua7J3Ndk7muydzXZO5rsnc12Tua7J3Ndk7muxdzXYnmuxPNdiea7E812J5rsTzXYnmuxPNdiea7E812J5rsT'
    . 'zXYnmuxPNdiea7E812B5rsP3XYfuuw/ddh+67D916v8AuvV/9S9X/wBS9X/1L1f/AFL1f/UvV/8AUvVv9S9W/wBS9V/1L1X/AFL1X/UvVP8AUvVf9S9W/wBS'
    . '9X/der/uvVv3Xq/7r1f916v+69X/AHXYfuuw/ddh+60YG/NUrQbhm/l7yq6mtCLz35hszjrxaumjGm3WN4zKg0KpMxsvHWtmVnDFbc36VtzfpW3N+lbc36Vt'
    . 'zfpXaTfpXaTfpXaT/pXaT/pXaT/pXaT/AKV2k/6V2k/6V2k/6Vtz/pW3aP0rbtH6Qtq0cgtu0fpW3aOQW1aOQW1aOQW1aOS2rTyC2rTyWu0r+0r+0r+0r+0L'
    . 'VaFqtC1WhbNoWzaFs2hbNoWzaFs2hbFoWxaFsWhbFoXZzrs512c67OddnOuznXZT812U/NdlPzXZz812c/NdnPzXZT812U/NdlPzXZT812U/NdlPzXZT812U'
    . '/NdlPzXZT812U/NaNlkd5nK7BHHAPyjFXnuLjvOYI2DE/sg3UxgxKfLv1cOouu2PoscR3FfE3eP8GVfotXc1oVNTR3ZtRgQrjzSYfujLBRr+9vcVdkaWnx/w'
    . 'Zoto34jqV1n8zj3roIT6Maz8XVaJw3LS0Sq0aeC94LW5a3LW5a3LW5bTlrctblrctblrctblrctblrctblrctpy1uW05bTltOWty1uWty1uWty1uWty1uWty'
    . '1uWty1uWty1uWty1u5rW7mtbua1u5rW7mtbua1u5rW7mtbua97mve5r3ua97mve5r3ua97mve5r3ua97mve5r3ua97mve5r3ua97mve5r3ua97mve5r3ua97'
    . 'mve5r3ua97mtR5r3GrQFeKq41z6jWrloF4fENapWOQbisA9nArtZF2si7WRdrIu1kXayLtZF2si7WRdrIu1kXayLtZF2si7WRdrIu1kXayLtZF2si7WRdrIu'
    . '1kXayLtZF2si7WRdrIu1kXayLtZF2si7WRdrIu1kXayLtZF2si7WRdrIu1lXayrtZV2sq7WVdrKu1lXaSrtJV2kq7WVdpKu0lXaSrtJV2kq7SVdpKu0lXaSr'
    . 'tJV2kq7SVdpKu0lXaSrtJV2kq7SVdpKu0lXaSrF0pVeiHFypfvn4WK7sR/CO/rtZWsrWVrK1laytZWsrWVrK1laytZWsrWVrK1laytZWsrWVrK1laytZWsrW'
    . 'VrK1laytZWsrWVrK1laytZWsrWVrK1layta1rWVrK1rWVrWta1rK1laytZWsrWtZWsrWVrWsrWVrWtaytZWsrWVrK1laytfW6Mzx816w9esPXrD16w9esPXr'
    . 'D16w9esPXrD16w9esPXrD16w9esPXrD16w9esPXrD16w9esPXrD16w9esPXrD16w9esPXrD16w9esPXrD16w9esPXrEi9YfzXrEnNesSc16xJzXrEnNesSc1'
    . '6xJzXrEnNesSc16xJzXrEnNesSc16xJzXrEnNdvJzXbyc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzXbyc128nNdvJzX'
    . 'byc128nNdvJzXbyc128nNdvJzXbyfqWk9x4n/wDmcIoIy95QdbH9K74G4NCpDBGzg1C1xt04tqne3/xZ92mpWWGopzyelmjj8zqJ0bp+kDhQhjap88cExs41'
    . 'PLe7/wAByOhiLxGKup3IR2iMscReyxtcKguAUsMDLjABQfLK1jRVzjQBSySQFrYto1zIop2B7DWoPBStaMA8gc1G1wwLgDzUsUDAxgpQZZi+0xw9Gy8A73kx'
    . 'sdoZPeYHVb3ZlitDY6SyOcHO354mihLmF9wHxToZW3XtNCMjbO17GF3e5OYSCWmmBqMlltLYx0z5CHO368gc3WMQrJbrJZHXomXXOk0Wkr/uvtLox8EAV602'
    . '2QeLngK907ZXD4yXK1NqQWgtYPj/AMZ3A5jfFxou3s/6129n/Wu3s/6129n/AFrt7P8ArXb2f9a7ez/rXb2f9a7ez/rXb2f9a7ez/rXb2f8AWqZIopwHMNcN'
    . '+CmiuSRAki7jqUbJROWanP3BGxuZK2IPILqdyt4e2Zos4NzDaK+zbR0XRSulo8n3sU5kcbj0l0A0wX/SPu0nTFlfvHii3dgrDLZoDddEC+Rve5EemdfNTrNV'
    . 'ZJhFN0snaDXRMmMHRzCal4jF6i+zJbI90kjK/ePFAGN92MuBdTBW+32iE2hsL9GId9SrDbbLGYo53Csfwmqm4N+itE7hIY4W6o9bihb7VZXWq/JcoNTRvVLP'
    . 'G90LwHtFP2TWws6Nromuu7lb3iHpZ2UuDvCoWPH8qt5ns9KR1ZK4alYCxrnUea0GpNtnRy9MZKU/LwX2cGxzHp6dJ4K6+zSy2Vprd11CMM32KOg7ngXbqa2y'
    . 'zl5NbzK1uK2B8Qle2KrG+K6P0raGt3EYp7p2zXLpN/e5R2eVkrWk6WGpCy9HMGdLdrTG7vqnWNjJBEH7ZGpu9Wuy2eyvhlsrbwkPvKxf5x/rk9MLzY237p7y'
    . 'g6TEnBjB3ohsnQM+GP8A3RdHqGuR5wTJbTSazNPpOi2gFSKGNlW1ZJGiD3ZSRJEynxOou3s/6129n/Wu3s/6129n/Wu3s/616xZ/1r1iz/rXrFn/AFr1iz/r'
    . 'Xb2f9a7ez/rXrFn/AFovM0LqdzXY/wCMQ9ji1zTUEdyo9sEni5qutcyEfkCuXo2n4w3FM7IXddG7SaZyAGbLW6ghHejcQKXy3FGMiNz6UEtNIZOiYWvjGprx'
    . 'qWjFZ2nfQroWFk75TgH9yjfbWtbFeLWtbvXSfaToo7PG3W7bKexlyJrsKgY0Tn2BoLdl97ZVlgvskmgN+Qt2a7k60SBoc74VKyAtpJrqNSpZmxmzk65dQKdD'
    . 'ZOhe1uBfTvTppn33u1ldLZ33TqO4qaaOy2d7YRVxRie9rYzrawUqjHEWuj13XjUi8mIg+5dwCfpRm9qq3ZQa7opCPecMVddNcbujwyCaB9x4WlBZ3HfQppa9'
    . 'kQBrRjdaEkEMIa91wPGtPs72QslbokgK5ejB+MNxTrO5sTbwo57RiVFYiG9HG68D35GzxUqNYOohNmDXMoy7dPdks1zvZU8ck1ifFI5sbzcu7jjRVjs0cLa1'
    . 'wGk7j/4Mq0kEd4VCSQvSyvkp8RyOZHK9jXaw00rmdCJniP4QcMxwDiA7WN/V0D3AVrr71U45wjiaXOPcF99+1SxgbssJ+qNiuVhcXOZ+ROkkddY0VJUto+N1'
    . 'f/Fl10j3DcXVTv8AtL8rvfvd25XX0ZH8DdX/APij/8QALBABAAIABAMIAwEBAQEAAAAAAQARITFBURBhcSAwgZGhsfDxQMHR4VBgcP/aAAgBAQABPyH8IxwM'
    . 'ZpWWp6erfg95i2mncLbf/pkWEPnd+wdggQQckhHXExjHus0bdiK5HLvziiAtYGNp3aQV+ofjKXL7yvD49w6K3/B9O0s9XMP/AClmLgTSjLsnCoEDgCsjM5zl'
    . 'QyIsWLGMY9wsxjtMEMD8OhtsMwxecEL/AJHl33syZ59wtvfURGuXrZIGHhP9oeVPnPWHUByiECCmwMrK5i7/AOZfheJ5/wDfBWEHme2QgQIIYGWrtBD+tFcW'
    . 'LFjGMe00FqiPlh56/iVYwNXaVp6rDxvO/GUvvSdG07h6d65jqO1QxpnC+Y1mFzwOg7POjq1X6Z+ce2wVi29jul25oFcJTswGgwfkWoWYwyj9BwRGo/8ADfkN'
    . '4AKO0HAgQgRCC1jseLPLIsWXwYx7NXMJMXpEVrb+I1bfVYdAA8iVMXc9+/s7i6i33of4iOjV4eXbpBNB1Iy7rHurx9Hb+fTDtqSIiaPC58btPnNncUpdYGvZ'
    . 'HsGVhOZGbxEce5+Y2nwG3/D1vJ3NQIEDgD0A7c5eLixYsZcvtqCyiLhMPd+IF4GLNwvomAKaDNdJqMPPq7+jeuncq2u9WZVd1iLXrFCzpuXB8mejhcoiG6qY'
    . 'cpsWeksr05Z5s9pn7JVfOZMXhcBAC1Sh0O0L+DlNDsoAAM1NXmm0Htlbh6I+8x9fao6Jn3s51rMHxcI/maO2EhxGGsg5SjOLFLuZ8N5ltmrCiDrmNusFyxgc'
    . 'gM0q8lxHZrrWgdzHxXZq8SFmzIz5rmdr5LaD5GkTgpEbRCnxhCJpcN104gCVvyzloDtsnA4bq4WFylvTRnwDjymdhCYFZiiBnAUO3CUnfyImdMRUR1vwYl5N'
    . 'TbYwV8O/MZmXF9u4OBAgQILf9F2jNYsYx432eabNo7tX+Ixs3mWYu8UuKEwTJy79kW5RWt7RwVHfVJM9d/JkQwHr/oS6uPzuQ1ibv0/6xlSuY88WOYz1jaCZ'
    . 'TLfxYzWJ1Lv0Q1rSnmLrHBhhApDYDIUF9XtBoccU9QdWAefmBu3nGHl4AOGMY9drtZi3eLcECsoPxmDPkXKD4miXteg7MX0iB3YlhyEqD3LI4+M+VfqfCv1C'
    . '3f1wa2vKWnuPS0rAmIUr0/8AVTeYLp5XWcbmKviWog8TXG0Os5lGYvzliLL7reKWeRoZsaG1MT0vCIQth9t/RmvA66dCwtY2eUvoDsDlmcF8DlKwe1q1GQpg'
    . 'iCS5wTwlAPANKDOFsZBeIKvylQ+6AIAMDIR58HZmLYkFLWH41hu6hZ0K14CXGFxqWnC0oIkTLS2pGBtsYXQQAZA4bBWYxiKtLpX7lWOrPOPeoqIGXPfuDgQI'
    . 'ECAPGdpQOW8+cWLFi8L7NSj8UW44DaACgonlpNWWDwBkfgXYGR3F1FvHvrLCCobKgbWSmjtqxcEwBZNriga7g/zDKZsEJsxIfa0xSlvO+2LfP9JigxLhVlVz'
    . '5y4gmLF5jaVd4AbvZzQaHE8jPuwe8YPNKwJdRwBxvQXKo/4Lgr4uE+E2R35qnihNUJOl3+opmXDJN2L7wszuPV85fVh13BTiuamUcRgzxgW5D8iy+KOAXvGE'
    . 'HXJFgNGodjMgOzYyEBmK8M1s7MENDymU5YiVBqVgxVeKWIwaubi/riGaRTMdSByHoI7srlLf4JghDkqYJ6Ti5nAXp4OuWZpABQDYKmGiWajESU2g2fCZKcto'
    . 'CHq0O3lBAKm0/wBu9VfuACjtEOJAgQIyALYy23f6ilxYvB7LQWtEfAYe78RjBMcz3cOc+l1jhLfwKsHj3Kvvn/tAZrKE9u2PQ3ecK4WVN+jJiOB0/Sf2Wol0'
    . 'g/2c14IvXgyfKa1YffuTdWUVxjMnd7TPFocaz/gMZIvjRGKaO8XwiaQrvWqnnUrOXDdd3nDcWQZL/qGDYDAPKYmcl1ieU8wI3FHUp2QMridRHO28SEh3db4f'
    . 'xMjDgi6SoyAXIxDDeBpFDUxOhAYJczL1mcdqnxyr9ph5xQuvJlSl2Digodz8if6gB59Cc1lzeEWoYEBq2XeIuEsWpQfcTByIDT+jGUR7cPSYR1/Ym6MMeVSy'
    . '0De0Cv2QpbrW1TAMiGxV/lzNNuCJh4F5yykNOnU5sBwNKaeaZw/2EoqG5Fe0SjG/YTMtyKL/AKI1ZVYtjqmBS82o2pAP7Jl51ij0XKBNSwPk3i5L3ro0gVlj'
    . 'dsXOoru/ADwmZiBexsd5nMiaUZd0QhCCIy5CKyWsWLFiy+yAvwc4it8D8SzHywAUFExOELE36HSL+Avi7lad/hGas5hhDCepPS2DVmRIVmH8MCLbe/BuCqAt'
    . 'WPgGPrLQiuppn6iugDe4tXmhLisLEmBTC3UtsF1532c8Rkdgwf3PKrWBfSb/AJM8KBa8iUH3Q01yft7FTaX5xCp+KwPLclGjG4tGa4EyUuM6brr0gm7oYiji'
    . '+O8ui/MhOzxnaD61YkJoOt7cMcLHAmpZdjzakssxHKMRjb9pTBwGpGw0Ocrn/KTGLzFRBkPJrD6EuGzwGgcuL0lzLLZ9epEIKmNgXAUqyxVhkHKGXI5EqZZG'
    . 'V4H0k84cxsEQ7JrzQsRb5uaiOtBnr6G0SKEw2A8jMCghKBpX3efCtbSFnMHO9IaquVrvP+I111Zn7R+Fdi5e/dHCoQgTKHo/cwXkufOLFixY9kBji6Ed2sfw'
    . '25TeHlz3hDAtaDVm2fU8b77Itl29wtdfwDILRBvwZfsEGA3ihoK0KLX9dirdgXQZ9WkOBF1oLEhVZa/C3iYKRw2AmWG822ZQNDr2M02h3iUIomSTkW4l6tYy'
    . '+GXVknO5c4jt+o0L0DsAUI2HEq0ru8LgNdXnsijgxM4IC4e6IMW3xfuMULmF3Ws+NCuye5s848WDUBzIz8bC1bzXbqYY6VhCMAmmyblH/frzlSpllbg2TWFN'
    . 'xTFCdM67Gxsfg34uXv3BxCECBAl3T+swb/Aixixj2SG+zaKq3P8ACBcoZi48QF+HUx3HIyDT8Hr3IuvwsXAXmDptMJ4AFSNfLiSvDV77bly5nHgHjQmIekrX'
    . 'Uo7zQA463laETg1otXsZpjI/5JjK/Evxe9IECPjYHNi23AIjPNixY9rLH+I4tv4RuhhgcDGBhxbtCKVrbL/B8B3Of4oXHCWhVMVjhRud8fJ4hIrOJpyo7bBA'
    . '0PwLhxBoGJ/UVEkS7GuFQMBDlA2pJcsc5GBzh/U6Gz2EA7pCmC9ghYbAybvYrhS4AsszN4kgVwejn5StJ2VoTM1KuA0KyglGzZRRzt/D13LvCEqBErMDV2gg'
    . 'KCXU5ZusuXFj2csf4j+CXzwgBlx0taIzoHv+HZ07m7/FGteQWwHiTwSc9oxgrbAMggksl0FbgAwb0ME2lxhVybfV4ntqvkZTQ43mCgtkTG+PvPpj+z6Y/s+m'
    . 'P7Prj+x/zj+yv+H+wWAjTVmvDM8WGHRGvQbFb4QGrjKmIOW8zHE+JvAhE96/qfWYsKEQtp5QIotpp/OUbXjUYMkrwhfE/qY6qsa1d4G0zL8ZhUZgdn9lDDS3'
    . 'Ci+c1nWFsxjbFrocnrMd3EDXnKmQFFdWF4xk1K983jST/uEE21Ac41QgHW3PpExtV1J9MpmUlTHC8JWuCgKDpzekwEpAJCuJexg0xnPXHiOc+S3Ql7BbVz4v'
    . '+z4P+z4P+z4P+z5P+z4P+z4v+z4P+x0i7n17d+Ll3pAhPiwnzYyz16dY2xYseD2K0XeL+KHO7RVb+Gt4dzd/iqhoacmVOnjS8RB2Nl1UFpLynVz8YrEGCB3Z'
    . 'eiGF+RMYgylB4xOTgHR7HOPboRxW1WqO1XZw4VLqbX1smGkMlKl222eOnKbzR2m7mx5IGMwT5tBQ66tHq6R84xdWbYiez9wfXObu46e8bUfU32gKdRJVLJjp'
    . 'w8c5iHUV+mGrPR9BXtLJ7IsHSoOrGAsgMLIYI/czAluZgGhoSrhkI4jMwf1C7hBE1a1qNQ0RPNyiCySMXbidQjy9WyDwxnSFtWGbDWYEqinqXSCiade2n+wd'
    . 'FSZoVMBH0i8hETsY8l7Hh3tmeXfEIgBiw6Hi7wZgjYly+LxAc9CLbb+Jzmh5vxF7l/IuVFgZBMJKCJ3McX6wteQ/Jy7FyCKE9cZjbDIi3wqAxKyzzmn5jL/Y'
    . '4KtUGA7HG5cvsYemiKhW7lMoAgbrn14pcWIaMAzqgt02g9E6wOajXrFairirwGmMwmzgLetYyYpauv4NnfkagLWDRms3hapsEuX2WAbYit/ERCs34i/+jrhX'
    . 'GoEMO3XCuwQgvAlbHNnCBuZdkwOFy48VAtiv/kr/ANCuNcKlSpUrhX/FqV2qlSoASpXZqVKlSpUOATNP8cGcbAzwS+Fdhl/DLvK78KoFXSGANhzmsTm1HAB6'
    . '/wC+E+VPlR5EeVHkQ5UOXDlQ5MORLk9g7k+JnJ805PmnJ805fmnL805fmnzM5fmnxM5M1snpnpi9vkJezyE5HkJyPIT5ifET5ifMT5ic3yzn+Wc/yzn+Wc/y'
    . 'zmeWc3yz6CP+BOZ5OEPqof4kf8KfTz6efUz6WfQz6GfUz6ifQz6SfQT6KfVT6bgT6KfST66fVTLj5EEw67hmAbZMYCiaPcWwmqZHVl4UHb/cukbyYup/s+mT'
    . '65Ppk+gT6pPuifZE+4J8knwSfBJ8knwSfBJ9QT6CK/wkwaeUl7PKnI8qfKJ8YnxCfEJ8wnxCfMJ8wnM8qUa+VPof8n03+T67/J9H/k+j/wAnxf8AJ8T/ACfK'
    . '/wAh8h+p8B/J8P8AyfPfyfPfyfIfyfIfyfAfyfHfyfAfyfIfyU/J7Te+DpPhv5Pgv5Pkv5Pkv5Piv5H5L9T4L+T4/wDk+f8A5Pn/AOT43+T5/wDk+P8A5Pj/'
    . 'AOT5/wDk+T/k+b/k+T/k+T/kq+f2mWN1/wATABdH2jhYvD84x5k69O6DHbq6EtQbiiaIWqNOGxgTHf8A8SnAUDHsylbPIcyVU6aE7VPfZhv0f2Fb0g1f2xRN'
    . 'uMV/JYm9T/w98KgMf1VR8Ll2D+wuEe9F0m/n7D+9wYK1aCGMF8edHSkc0+MP+SxXTC5j9DdpKfSeVZ+EmJ8kxPWXQvM/4CCmPJYeZ2ewwgaSk7CYjnH6lJgN'
    . 'DV0CMLroaDY/Or/lV2HhXkr6fMjMAqOjozGTIO2DOQw6zEOsPoa9gmhtCGBQ+ec9VrjDL9JPVOYMJzfwpiYbzE/J9edZiNDf9iPosf1DA29ln9JB9YZDrfpj'
    . '7/f6yhRXsZmq8ZjsPqXDSegIpk65DLOPPEf5G4ILZx67iZfn443h+Ep1+52MZn7HKMo9SdX8epUqVKlSuzUr/h1AWN6OL0IH1U8PKH0ZyM9hjBF6Lj5JmpMs'
    . '52HsDzFANYDwH+dum3TG2IHE+b9CfuyMV7BMgB63+JSi9Tu67FcPVwmZKG9fdAFk8j9RSmoDzAKN5xyHM2ehH34H5swy82Nl/wCLL2i/FPGKlCOxI9TiLl8E'
    . 'h4FBomnupc9GoygCgrW2a/1BSJWDqosFgT0dvJ/PpdIYse84vk2MylXV+oq4uf4VcKlSpUqVKlSpXH0GhYZR/FE/6I5IdXHOI6/8EJZ5cdFzYvZEwwzkMRY6'
    . 'PNt04risLLxJzGr9dv0b7x3xRUGq8jaXLG8jxBvExWOJZGMvrrN0G7LpM/DNbnAFJh2czUj3Idg1mdrDkfubp28uXn4TwUzM8coZTy4UUWy+cVPWAXecD1V2'
    . 'p7J6zyy+AYUDuwZkEP6KZWK9Y3tYtM+Ix3AicgEIPFkVWwN94ZmPBN3McTAvc0f+HGEw/BnHv6lSuNSpUqVKlSpUuPeWkxC1+eMJwrs29ZVk+DCP+9PsJV/S'
    . 'LewGfqTz1vQ8n395MSO63pLAbofkVxCHj7FG7Qlj2StwgcwHIZMF8WjeM/EMVvo4OJ8Bv2/TvvxK9srti3CJ9SPjZS+IOSZrchQ6inxIXC1i2biR7XDWcwBC'
    . 'y0aQZU2Q4dsLhvlVw1hRRSsgeryIRKuIydD1doF6FtDoaQS/FJs0P5gRALTg3HsA0VbXHHNmZroTKvHis/GjSfgQP8SZU211eEYMGXNyMR1MZk85zx6Qfzvh'
    . 'G8ZBlC2YDXtpWfc6+xKfA5/j1KgSoEGqC4rVp0GbrtBgzB7Fy5cuLF4LC02Gkzw3j9TOl7ocrwCu4uXLlxits2FwrwKfrDFc8LzBLBnhpnS+HPbBvCpUqVKh'
    . 'YT9p2S1pTOA/EgFXHLrCwzTFeBmcSfAb9v0778au3Dx9Bek2Z64EL+RqM+WPN7TFrZBkdiVCCg7jtLjyIDJ2BhwY5XBwMM0I/sXilxZdWUht+LKqPBlgoLmo'
    . 'PmHrGnnQuG9Cwn7+TKFF12DgIQYMuZ4OTOdsQgXC8oDLvQIxVQScBziPpYdHaCrxRj5N/TvVwnwOf41QJUDgB/okAyam3pLly5cuXFly4sWLFl8DOB+zLmOJ'
    . '1jzaRvLNBiPjwuXxWecWYYA8xDynpVc85rgPrpX6EI9Y1b/NxZ5q9WX4nuzmxxx5ssVmRWUEDrxn2QvCUPkL04Phia1NWsfH0dHj4BMD98DI3iVsPI4Dz5es'
    . 'eBPgN+36d9+JUbh8bW6zdBuwaV5mzcsutZhMNDNbkTc4eR343V2B2eQPeMYxma9o1+0EUdJ+P+wEOV4wYsZfdVKgQJSqETMYMucHWpdEOFy16VncbS6v+d7a'
    . 'gyhjfu8jtVAMXL+4FzFZN45S171cJ8DnHvDjUqVKlcAhwEiVua/1OdYb9UuXLixeC5cuLLjDDDDLxmFGY5jlLTE+SemALmPdMH1i3qiSraUEsm+xTkxDA9I9'
    . 'bLdXwZzp4S9vCDt4QdvD+y9vD+y8vSEr2Dj33iNmKnsXTcEnJXpPFwJll8hE4Y+RLxhEUBh6zJz5DiAHSPPh8JvPiN+36d93j2zA48CVuIEd21uR5uBcBwDJ'
    . 'yNp1woxX8go0GOq94Qgope8cE6TmI7Fn7HBjGMunzZWNv8VLfBpF4QYy4wgt4dXViMGck4Cu0SlWrpA5zH3VS4Zm6atoromCiLoUxJTCBkXgptzmemBUY2/U'
    . 'oL8M0lVHWgpteNc0oPIeY0wpy3hbhXvxgM0D0hUXODLw4V2bOQ9gsAmNMjjzZmAPZJ1YMjdPIIbxs/fKhPgc496HGoWl5eX2g9om0sweUxAPAvFi+AZBpLly'
    . '5cWLL7AuMMMssPADUxyLhVT3JNXURXjG9J5EQ0HxvOeSI4ZfFY9ip88JfD4x9SBmDdEdHs/BIcBz0mm8t1j5DKgxLAwPA7BUbj/kcSfAb9v0b79hseNDqcKJ'
    . 'Dy0P+JjMtDI7HD0F6TZifP1VvJwxc/UdhvXSgUZEYxYxi+ubdhPjhHS+DU6iCZxmp4xMiYSO5nA7nb4CmBnSBH16R7IV8dlrNJVCZhB66QJJEE8y3imQiskY'
    . 'h4wEJSJc1i7qtn80xxdRMSZPGBHLQjDnvEVr4vXlDgAhFWLkha/ccxmzysrTRPguHBjwEHuhAigDkQCAY4axOFwKxHZwlwGLLg4DAJ5QDbv1ynwOcezv8bsE'
    . 'ZoBmFj2iXl/pMeufhjMuHVXhyz9cu1nRnzsPrIDO/lNWeu5fAw2GBLly5cuXFlxZfEYZYY9N4gtAjmtbYPmzMk/CIHQ7Ci0J7q+L2etbRKxo+TkQLG/ReRL+'
    . 'b9EHBl9gYt4v1IOLBRqwV3aPE/U9DGCisgy7FUgWzP0eWxocSfKb9v0779glYpJesB8Ds3N9mUJha7HXIYxjFizMOUZUaTG4LZHiThQupcx8cJFyixajmTAJ'
    . 'sdMbGYzytPMjKtTCVwqBMlEiUk6NsNe0tji45xxlhFVgpgQ4BwBBJdU7GHnLspsvMxAmCzXCDfvFlDhfCwBhyIrheLkFxbXsOZ+azpvOh70HnL+r5GPQZUws'
    . '+Muz6G34GpT4HOPZrfBX5mkY+Yt7aI7IpGk4hAiAv0DWCEh6HAhDsXLl8Lly5cWMMPAuXcHunuwJ5P5Z6TJTSwjmwv6wmqe5T0iK1t3Zfc5zFV8Q/IesMhGh'
    . 'z6uvEFDSNRl8S3NOT21v5HTJh2U2EYLryZXB4VM4qCmMJOBq93sE+A37fp337NAlBqQX7IgeAOWCashPpYpkY7s46RV1exUmmbGMWMYxgW1Nam43ox7SzQVG'
    . '4viTsBQXaAfxAA3Bi9sVrIy6y+otY3XJlSoQScaST6prNa9cJ6F1x6cETN/g9Ivg/NAUANgmGphrHaw9HY2d7fAQ44EYYACjA4XBRXq/XCsOFSLmu5p4oQAD'
    . 'yYEsZ68orchlYue5v+EqE+Bzj2bMDsZghLgdooT1OmrgHAKge4ly5fA4XLly5cuX2ReEhTHIuJupDjKpxs57ej0Jli/E83i/Fxe1fZqDgCEYYb8UHsMzaXFu'
    . 's/J4vYBQwgU4HMwh2RBYXh9GeGGOHnD7inX4e0ATc7Cz4DZDsk+I37fo3378qt5hFiiwx4E3hVWH0lIPcRWhSaS6YBC6zSJq6+Q/yZzfGeFDhgMWLGtpTDBZ'
    . 'NSZDx4mQTpHIJcIQTc0YvKe9amdl5JPWBGejdUb58xnoVsygXzhlmconpa/QntIHvKZ0cggQ3kGGOcowwV4lPqM8Ejq7mHAlgoZu8BBQaHCohU5m3YVsqgas'
    . 'wXeKHp4ZTDix4DyU418cOznw8JmA6mElCOp3ahT5HPthgTAeWhg9Suwl0gpMyBMBf2ONwYMJcuXL7Qmk9HkmZ84vImsPovNmSrmnCMXYNZbGfNfBfG5cvurl'
    . 'YZeeciD4tk9H+5UuXZvd7GcvPiAaxhF8WLMaGYi/1eRMFhYvt6VlCWD1wOj2UG0oAuZ4Jxh2Xuieo93b9G+/fkaXKLF4A6LhcunQhRQYMDvEOaL8Oc8PV5MV'
    . 'cAGdixJWKayqziNJ8xmlrd/ZMlH1vaD+Y8Z6xX6Jnxb3g+uhZPGVyh19NiZmOwY9gMfWebMz7TIt+OcydNsJ6RS2e6vhOAHZEnsM/SMNg8yemJ7sxPk39EiN'
    . 'avkY1OQzYbOg4ZSlrM3aLcFxOB7n55nhEUnOFLjOUWNkbEFJgkJgd9i4Ljai8ZlqN8Ib9bMkT0JccGbfdqHPmc49puV4vWdmYQw/C6wXrZu0ASoMpcuXLly+'
    . 'C5fBcC0zyXKCluFGc13DmbtuB9IX39ebMmLbAeRL84vG5lFl9u+0cFozJ0zEIqTZHO4Ydbq4dWSWvI0fFxW2s85HDwhQQVdLyJSkvkIB0jCwTdaVHR5SqI/I'
    . 'c3z7XWQ9YO29xT1Hu7fo3376jPgsYsHEUsnaXfGr3R2lZdndKjL7CIx3NCUpcA/Br9x3ms4pld5t4BRPJXDIynpb00W9njz0EGeeO05ODlE9cBRs24vPgvgu'
    . 'XLl8S+2ix4K4BIL8BOD7xCOa9ELjg26AkNZB68R1N6Sy2tvBcAOvwDdmDxSc3fh9Sf2mksqykTR6Lj5RLsDpNnhffKnPgc+wFtEtwJZIuqRyEGuYFZAmNu88'
    . 'LlwYMuDLvAx6Qe62+B6zyDi/yJrD6f1nn3K4XVtpPbErV3VxeFy5cv8AEIYq1HogASKDD5DTxgwl/nMShgBMET5zxciWejX1MaPLMLyIMW8VwBuswPU7TzmP'
    . 'DCnJNx1O1zsXhYQ413ZPgN+36d9++rK6xixY8GpbAaArXi7ImjLZG+eqGflhecxyw9Pv9TGXUueLMQ7BrNUjlx657HO6IsuXwuXLl9m5cuO4wB8GZBgHxLj1'
    . '1tE5hZ7QVbUppAe6uFQ6TFZEVJa8HiwyjxPN8eBYlI7KM5/p6wgrKZ8Rh+AxOem/ceLUAasyAVHpDL/CvA8JYpKTeVBtdxjwh4PSjgxo3Kvygzt+C2Zv9Q9C'
    . 'Vq6MHrEvMGXWUW4x4XLjwvDute4riM0zCXidWUVDF4pYuXVpGE2/2NWbI8pC0uj/AGe01/2gma0uLpspgddot0DAZZ3hlACCMSC6mXYxfl45mQh2OS+hcalW'
    . 'grg9snyG/b9G+/fFhHWMeDx3g5xa6z24rBBGOUTeNrwel1KZSjJTdVQvNWuL1lxRYsuXLl8L7pX22/4qgQgYmBwcXFzq8JhRs3wuTisiOHtZXBjGQs6EgVAD'
    . 'oaEZVBnXiPRnLgWYzuV4hXdGjcmJ4GPlD36Bz0n7jwIPIdVUptxnDzSqNs5POIZ2b3osQ9Ti8KVHyWK8I5it6MVh51iebAcWbFD0ljbaxRjF8HhcuOUvjcz7'
    . 'DMu/oY1hkW0MLmMHzeCLnGwtW7GIrmmzU+ULZRLQ4K0KmwEZuQ5j9RlBBUxMKeMpRtib9PjPs8ntlTZDrpDiiJFAazHtP10qOUdJpHvyAejffvi14sY8LLhL'
    . '/Y67TBGBz4NJTbsIxhYy95UBYNb1jHDPKXB/tRhZcuX3eG8zOWenVLlwo3ELoD/JTS/s7LPnjHmbzUbobxItrDixlCCvDjQ4d68F4tBc+MJBCsbwi0cTFmBt'
    . '/tA/ffinPgc+ycQCvLFGQ+ryyHOtBl1ctl8Fjxvgxly+7vu9eNzGJN2Vj7kt4cvihTylVLqbNx9WEl8CKVBSo5J6uD7ovafTN9TCEIEosE4XT/ZgCyb3Megi'
    . '1de5J8Bv2/Tvv39OnyjGPBlRBPOLLAImsNK/c4XPulYxCbyLkzMcM3OMO5IfE4Ll8XtkQOJaYYAZmDg6yntNX1d4MtlRnM1hVg59GCLDjcBVvYI9bx8TKIQW'
    . 'uASwW6pHBrLhznhLNVbREkzgcooQ4CDij9MEtFrLnBcUKmgazBgN09J2QcEcZQ6sKbOp3ygT0n7j2agTnjFCXx8iMYnsUQjGPPCXpLly+wsWLHhceF8MJfcX'
    . '277aY31BTHe5cjE9O8PiWM4m5uTHKIySxv1PcYhrR4QoMqdb4QX1r7n0iAlWr3RPkN+36d9+/LP8XBjHKINHmi4i1GLnT+4WcCXBTG5SA7T1IqdAMrHBly5c'
    . 'QAAclM4FvGSV5Si1BijypLi5OJKNtpc6OjOrHTrE6iCgEw0Xhyg41xTfG/lZQ6qZkMW83NwlzZh58UV4jPODwmjDMQeTtKGzBV7wZPjMtqtK7rSZlKcRZu5e'
    . 'kpEuZNUOEXRLEwHgQqjL0CEGHCrmoxPAlL4AIpdlt9YpWMr1vhNrl8RqVTqfp3y5T0B78TiSg3TBgRYjMJ1jBqBb8+F8WMuXLlxi9p4X+O4XNq5R4sJbaCqP'
    . 'J3ecVDCpwJ7rlZi1oA4vSoC4hsJW+7uRGdNI1XuBXl7rii3iVKiN23yPHZqpagroSqHu5vKVLZJwR1MTg7nY+c3nwG/b9O+/eVXGiZRL4IbamUaKOIamLgyW'
    . 'LBuwraLFbLnWRcGpS1vU5L+MJ6ZCLYQ2HVi9Ct2u1zMcYZWYL/REhiP2gFPWDC1CJQwOY4u0YgmhZVWbRw4YqrWXwviQgubhoyl1Ht4UCeaC/rAOUMxPH0dM'
    . 'SEIQlyuM7uGnsEGcixHEloZ4NYL1eN8SQO53yoT5HPt1Ja4EE5rp6XNuhp0cZrFiy4xjLixZfB7JxvtX3l9i+mrp/RlBBhtp4pZVdcYp7VbkDGIrt3g8GEzz'
    . 'uvHubVywPRnNYIt24VK1z/Q8Zk2vlnB6X3rHzhmKc1vlLoTwh5Sx4bXs8+B37fp337uiPYeEbA98aChQacDNzxFjxGWLgDPnEIsDJoxJdZFZnDoLGUQxeFE3'
    . 'hSHEyRvwF1MGz6Q1G7BBQUVaRWgtoy5dycFYDo4klqDNiCr1XQNVGUmzVPpdnvOcwujgwhBg8FxsctGm6MFaxZcvjTtwc4h1gKh6JHDWsV76cp6T98Ti4Oso'
    . 'AyMIYJgnJ7owZcWOPBZfG+D2RJTK6FurEyVhgnmG3OV/x1Te0oqTjmRC43CSlUoY3Mi7zf1L06QEcW+L2OfEb9v077/gcuGBt/UY8CcBYvBknOL/AKIB37D6'
    . 'S28qTcvGXxW+M0DcmPDGmAyiv9Pv3ZMEfKRcuAyUGsoBgMjfnF8Ijndl7cOEdHj9U+0z/wDdGUGEIcSdxEiT9LhS0Vv7S7+sU/vFv7SzNPj+Auc9N++BwOFo'
    . '88B0gg4Nyo+jicGLL4seAaF2hb6QoQOT9Y6U/MrxONRoLBnlvc5w0Qc2/obSoS4ib9fD7drX/gigpW137kwTJGGsu5XBjHtc+U37fp3377hQKsEwvQ4nsgsY'
    . 'MJge1Q+tnw/1DX2ZY65TGQpz3ekCcRHJ41ms9pj/ABWXdMCPKcAmSYuYlBvKzqwXpM1Aj1HeAABQbRj4RvvU/ctHIA9GKj/sQhCHBIwnCuxX4K4T0377OaQq'
    . 'gFlCiCHh5sH81jGOceFxIuMHFrxldSdZ8iF2wNRDuxejuv6oosG5FQjAIJlO+jFOQmD1iwO36l6X2S3LM5s9yEYt2vQz8GZKEiyvzzPeZ9i+x1/HeCpadUw+'
    . '+BLC0A6ZwKAKiCHK1IiNJTxY8Hsc+A37fo3372s2oFJjzhJUqPZBjGLxgm+4+Af5Bi7CMf52PBlopMELKnqaeUErZL4KAsdJafvOKpm1mz1cSaBG4x5NLRUs'
    . 'zWC3Kbg6wLIPCAQKNAaykAl9YBAqXwwYt9ft7zEPGDIy9P8A6QhCBUJUSXxPxlwnpv32CXP5HWPFMAzAniRka3kjx9GwFsOcGh8zjTKOQ8SIp9obs80RqVZp'
    . 'QTBCvOfWMYfOJ6FsxPNtjHHDgiVxB4Sdcoh0QB4nrj4wTLO/n/pLsQVJ5r9SuijyuL/JrhauCzWyl6Xa5VyajHG3KWqHGqb5EIMR9amfjC4E1wtHj8y4XZkr'
    . '8SG1OZhxjMNaTnKq4OQyYkSJGPYZ8Bv2/Rvv3BGfZshw9aJElR7QGPDGp0I/VSpNr8jLK0z0H+RxioUmvReDPMqaMtmBM9kIPkpZp5zV4JhX+oIeEUZqM3SP'
    . 'SMiBWKymBWyQ9BxwgFXADWC7wb+TrOcdFzePpNMurMPSZJrw3FKdawmCHPaDo2fuHAQigyhzJfpURz3EKCfgq+xKemPfiQlB1xIkHCY4X+5DHzeGxTNGXM4Y'
    . 'D4MREUsnj0mS1s/TnEfe1wpvNlxq4HDR5rgasNOH0sfHBMoIeY9vgRSLQOpbgpVVXr+ibT+Yq/qAK4eoO3cvjfehNf4oMDq6RsUMmPVUV4oraNWYd9WjZ3dP'
    . 'COKEt21mdotaZO2M76y/dM/zMr5OMsMLbF0wrQvaJ5vQ95UNmX2OXZTNhYITYE+MUUGJrBN4uDGMePxm8+A37b8t9+4rI9gLaIQ+jHrEiRInbQY8BO5XfBLZ'
    . '+XwlqOgOalRKZCkTBja07LySwBbpmEXM16pnAmCWodB1/wAQeBrBkyqjlj4zlhfQCbJLcpu/KLXEWR85zlcJwGSDG74Uc8oy5Xu0W9kdHCHAQhFFDgqzZPOB'
    . '24kr8BUp6Y95rxoxq1KkGQVEiccTpzLwIx44zY4JuqiZ4tHRxe8X7WGNlCsDCG5YVsYZvSf6t+kRokigs/yJA5zhZkNk1JW/UFo6REMsqFGB4HvKm0ReeJT+'
    . '/GW659u+9duNAtWXNQLoHyRoo4JhTKhDrCsDEcF+BM4IlYl1XjHdh0MgZUfRSmDiUr+Y2gcpnZNuZKJTq8FO/SXb85Y0uZf+V0TIlC6Fjdr6VFl9gbylnhHH'
    . 'wDDywfSZ5J6xjHj8JvPgd+36d9+447CiuV3GJEjHtgPBylWf6E2YbTz/ANlx0R+CPEYNGhbMY4v67Y9ESnRLxyy1j1IXenPKKt4ZFryOJWkep/J85kKehMif'
    . 'jhEZvjT/ABSZ8dRmW/BcqIoK8TH1JhbIOpjxEIQ7AIFlOIz64OBCoO/VCfM5x49DMSJ2EZiWavCRjwWZ0zBwJ6ZTRh3H2tCEXiKRZjmwruRPNB3hHZNV939l'
    . 'cczj6ly+N1Fx9bwFNmld7UrhUfmp4FDPrLKGLJeJq4ea6NXwJYmmk4t4OMrl6cYK+0FIJa8WyynMPAiWcDhCbXo8usaj2xFg1qUCW05KEYpQpe5GptAQqlWw'
    . '36sxPg9YcnSFRulnQWiNJiMSyF1V9vesT0e1QYSfuIxj2GfAb9v0779xRk7AvxuDGMe0pjGEIa7k86fqOC16WwyGTjwTAdy6T9c4RZp6mOS04GrdMcnjWTDV'
    . 'NYHKQW5MOrBNwL6nnBZPwngRzHnRLVehHQfix0gQu/iHNUoY9uNnuy1csL0Zz8/VDgIdkCEPKDMxJVweMq4ld0q7A58znxOCp2XMGvo9ZS+DGOy4grmYzTI0'
    . 'Y2CuMdC8PeYOmzwJhP8A457N66xlnNHCMGHFAlcL7F91UC0KtdCUd9aizq6+EaSqyVByCaQ+1H1GUn168rFe3nF5l6n/AAjPMmdxxqUUeqnJmhyZZzjzIGDA'
    . 'dgW6jA3WQYAAfa9b4EO92Myr36zkJz574GMbi2xmsppAHdXK0OC+OPnaTCDgIOBR+WZ0jHsE+A37fp337isiPGtbE4MYke24xhnCbmek/wBQUecHdT6Rijxk'
    . 'amrXhHZ+soWj6wF8swhknNDKMCXCjYwRjnN4F0HNmRAi2rwimavYIEbH14YW4+Hv+iYkaYzCuXmhDgIQ4DiEJQ2inrwJiINY97IE+Jzjx6MOyJgmhb8AjqDj'
    . 'x5I8F5WWTLKa74TCDeb/ACJ57tyxK0+a5fe1cLOFvp1MZf4/7DMbk1F4MzcYnC0RGkyYlHQspjULl3oXptRKkMVm7D0xgSOBU00ekT6y5ypdkCja7cOYmvKK'
    . '4XjcFFcjeafXujyeUQVUKLZfuZYQAZDYlcb7N9zyfWXJSFU5MJX5jSULEZGPiRcW/wA1GPYB8Bv2/Rvv3hDnwuCJZk8E7QDwMYxjB3AvI/yam4MvDNvwb/fA'
    . 'EpLmQLwmXKOelQwt8JqTKp5o05dgRiTB0MiZPX+yqhjMiUNkPGD1MBzVgf8AcBkBxwytR1GP6hmc5z3ZvSEUIdkDiGzePFaQWR7mR2Bz4nPsVQ0blAcgPZMR'
    . 'y8x9UAWCh8SP/bLIYdPJFNouL2WPaYKjO+kVj24ShjBoG5BS0NNpM8leENTIwCbuUCB5ggsXPAfg1KnFWBVMqmmGMmZZQeWLMsuDcRL0wozx0lTPC7Va9Zue'
    . 'hVibqLHeMqlUgwXdmly0xzO4jisdxWy+1faMOTAAxYEIGmLyEs/gfeKCRpg8kcIRgiZdgmMGOCO2DOfALGHWM5zdDeUNZJCD0GMY92QD0b79wSxqPYqW6Xh2'
    . 'A7IjgYxm0uDb9VPBFJj3kB0f5wulNY+Eb1xlSp06D9Bz4ijSDYc8BL+hRm/oTGrMQa5oRHTHTFi9JW1DwjmlDBeDwWMoW8YiOHkVg1tjwMIQ7QDgIb4pcGFe'
    . '9XOfI58SExw6mDgMPCZnVfi0PxcflkfDwI9xU5+VC9JqF2wvXiLFqNXaaN8jcq89417IBWK8m1Yy80GZ0w/aLcSzlDl7zQezVTnzmjx40YPaPiKui6xIG5jH'
    . 'q/pVzFZCG3+8wlrwWephxYKM2Dcshet2Lly+Fy5fYBVBaxAI8xA7urM1HmltVnGZNiXK4IgBfwsdiQNI6djOP+8sRRyAtWyMOh+5d03mdBiKuUYxjwZ6jtno'
    . '337ihp4MeC6qw6IACNjiPBjhAcGewGMeC0MrviSvajL53jqr4FQTA0jcyNwXQOswbOX0058KrSXUTAGr9fSOKb+Z/wAy50S8xPaowf4zABajmufAOFwLyIpL'
    . 'KJcuUmsEPBfvc67E6mP6hCHbAIRVxRxnvFRnoP32CXYwOHRwCCGGYZg2ab4R6dY0yi8M+BAr3kFrKzbVlvOZC8fhgQg4TdDE3cJQeUwKgWsriTCN5SYCzzyS'
    . 'JwcEfam7wBYdKgbBGyxYmzhDwWrsAxh9fOHTYywV3VfuGHRLkpxlYi3tckeuZsSkGOAN2spfH9aAGR3Fy5cvtEEh2uRK4Y+5C4TqBn2CA1adGfYx0/qTX4Cl'
    . 'UYaNnTmbREqf3b9Zcewz4jft+nffuadkHYpxev8AXYHCPjjgYxhkz4FDMCZWv7mIlDvwS5XBdQam5A9Jz41pSB1v63lwFtLLx2u7pMbpElQh6keTyZglHmn2'
    . '3gTOOSsD0TLsVYZq6r/YbXJbeMRLWghDtAITrKjsGRxnu1xnoD37JlqSxme85NmJBwhLpfWunWGPG5p+7MPfHKJ6CUGV6c5zNLGN885oXaFGZHklRk9vA0Yj'
    . 'wVKtf9iXBDEwYDXgC7DLmJLTgNW93fgQ88mOl8KgEAW58gnLedTqB1lUxXKqevqgGSX3Ny+8gD04nHw8FR59inM/VGPDbgq+MqolhwDB4IGvjk6G70iSbodJ'
    . 'wWL5ms+I37fp337mhpgIrchCTAOox4GEIHPCHiMPZBjNXTgvlcVHP/iswa5YiVMJKBtrM0OUnyHOVXHrCt63lLGGWUv0DrL5HwIQv6bqj2p6MuXFLIsGZNLR'
    . 'aH8vF7FImNT0H+Sqdm4eQp5yEIdsAlG+XsMjiPd7nPgc+1iRocnOJBDBwge6p0YzP+hLbecpv5RDbzhZoR0We19dl4Sm+rW+ZHlqT78uHSG+T3Sv99oUKjqM'
    . 'ANi2JhGIEzuC5dYMVkM1dcP3F5JVVNawKo433Fy/wCK1BxwN012kTa/XODwGmzSco6LIUGDB4OEqPj8TlPn+H7PKXcwfMxj+Zr2/Rvv3RZTpxifEDP8Acz8T'
    . '143GBammuFUk1OAdpDGZE1njQeDcFDMebbvWq/XAMS3ANORLZTwPZTO3reUp0wyAHY1HmSlipzUU/tdHguEHS5Wa/wBkNmBYmTxWLMGbaPiuEPmN3hCEO2AS'
    . 'iGXYjKZ/eqnPSHv2zByCe0FQ8dwhmUAypviSuUXgrFgTEZo5pDFKHJua5EywKqKUsutuy/SL5wGKu8woRo4URBgRagEcWxW6uL+XXDw4MAzGyZCAvgEyx1g8'
    . 'rmS1fCRlzDt4gd+kT4uzd7NV3M3cYDL4CcGbI7GGlz2b/FPgTOfJNe36N9+7oAXcbwezkfyIApNGPG9OctJh96AC+mR7MMeGZPipFTB1hEfcfU7/AHLcgyH2'
    . 'P7xJHW69VzY5oI7x6E1C9YnIETr8IpmrwXOyIx5wZe3bmvX/AGXCDU1YXFfqAhJ5nWbiO4nOMFDLzgqK+ElMzfkMOA7YBv6L8YiLm8c3BWni90qE9Ie/cVjE'
    . 'ZL7PBHCjF1++JtGPzHg84gS5sC5zxzdL7D2rl/lJiavSAgB1OCyzXyCBA6AIW3bUf2EIeav0mYCBdrBczsMhFy5cupeVLlAPT0Z8417fp337skgiJkkvAC+5'
    . 'zgSmHr/YgYjsiVjTC4tITA4jGM0PKdQo6q5g63YsHUFWYVVTLLuMp1Mh6sXOXx4r4mQTOTdZmsTGxMNKwY2Isw6dP5DiwB3U06phELMZf0ivqmzGLGU0hAnT'
    . 'F+51D6EIQ7QCUAfDLsDGLR2HPulTnpD37ghB07XolPw1NSCCfw0jG+7LdIr1e1cuXL/LqVL3EqVMo9fSIEY+JGEU6UVW1t7kRrSuGWR0j4uEFoS5cuYTyg+b'
    . 'r2/Tvv3hAkRMRNJVA019J5zws2WvgOZ2rL9MpeNoxjGOTrUo90WPElgV2s2Qrm5wTCLuEfTmzFBuQsF/uDZghqJhunWGUB4S+FSoRg/NUz1+X8IokdThhsEu'
    . '1l92EEpNYo01+UbaC5QlQGHihh/JUTlZ+Mslo1wHaAGWBczCF2MJHp3y4T0B790rqDUjJiIYAYJNojqY8GLxuXL7m+FRCalqa84THE2pV2NZW6WcPEfgEYWF'
    . '8pi8pTVrNcHhMUA2CIS1v38Ii4ToH6S9a/7Yg33WcItOdgleNjc5/wCJiSk4RzzORKPBcuLH5E+V37fpX374gHxpg6TSjpv9RB6CwY9r/mdkDGXGMZjdVkFi'
    . '3h8ZwmPcjpoUhDey+p5xSwWZMYdgazeQTNTy/lPQ1p7xHnls+Uf1mbM2we0R2nqxl8FkWpcGUsd6hhs9f7DBY2Muq5u9cZyIDOTFp48BCHYFuzc5vYAilYbR'
    . 'Hc1U145O7nCeg/ce5JcsNijFRCNz1wmklCLwL3dTTuh15scXjLlRtqFMa64x4nGpQsu0aecgLHylg4RUBrHLFmLWaVyxQ8gy56Pt+A1VH3cwswKD9srQb14g'
    . 'FCyYp0msvnGVafJH0Zy7bRfYyZzB7pcyg6dIug+NBPoBKMWbl8BnAFZoUM49Xu/EIuXPRT4Tft+hffuiO0GKlpiqYDlzp7HroxjHgJUFsyvi04Cwi+9sYYgE'
    . 'Z8G7nCEcUjPEek/RCmgHO/24Of8Ar+RLtK549ykFyqly5klNZ5joh/y9NMaffh9BPphCEIcCmAcly7G1rHogP5G4jLNxewuPdrhPQfuPdVElwGauYAfwseD2'
    . 'bnVExmVFjemzIpv+xGJmYZ4nlM/IqleH+x80BhD3GXhD1v5MXdMQArQ8YcLoTVHP9+c6IbmbLwhUNYgvY4HpMArU/KPwAeMuPw1j86sIuXwq4BAq84MRrG4J'
    . 'Y/IzWZGEA3D5ZkMxr4UDketMsXQhwGGsMtpkWDswpwtjvuwAMBpxxhxH5U+d37fo337kjvDcmMYwFUFrK9d8Z8qO1VrgtvbV9cHBelnGZq/AJ2GBLlUMee5B'
    . '143wgTFOAhCHc+UdlnxqYEajy5QRRl5mh2F3iYT0n77vEQQR73Z8ODlGVwz2VjdFlweFgSlMbs1ylIg6xVomlzDDxiy5WgG6Cr/Y4XSbdHKj5qR9NC8ggBIA'
    . 'ZQiRqDDokpjuBi26QIABmBzlH4Q1Tm9eEiLg8BUxnTSVwuFJdB+ebwdrWdFeFr4Q3iPA0QwWTnKUk0m8wAQ4RDuXwDczuk+V37fp33/FLLjGMsgC1him+M7u'
    . 'BEN84sVPMQLjj5tjGckl88Id76XLmuumI70u4/UwJnC8dGU5Z6XpEahEwR0lwYIBsMc9xB3IQhBlGM7exg1i4c2YwNeJDA2LXjfeqHPTHv3axiRJyYzpkxjx'
    . 'sKNcII1QlwTBCYFnqOHxJWGBApuEY3V8RVtixEVGQLrwMnyGcXGEmVXnefC/xAXIYKzo8YYLxapfrNtc+ASSrmhzc+0AheYoHo9X+xkgdHgeJy0DXpCABRFw'
    . 'LsJYWy4Z3SfCbx7Xo337ijvVUmMsqC1hnMfEoFcKiYytbCf6CMZ4Yo1W7Ptwb34Hhj2yejS5+hgnpgGPSrEblcxnpEmOCXFix4C8pZb+sVtD16QYMUFg3ITZ'
    . 'U6/zKpplxplLOxSWB8CUIo/kRc8YZ/fYXvcTnpD3j3RLIJR7Lx/OBSax4XLWatTa5fsA40tVTf2YDzbzl3VOiV5fiVMpmo6E2TqZoF8dMmflT91Sfuln61Rw'
    . 'qgAUCTUOc/sO6bWzCOsSzFzgweOPCg2zE6ODCFaGfRF7YuR/e0eCYHkYQ4sw1RtlobxlxYPSfO79v0b7/ikrDtLsuWVBawjm8ZQW4BLq1HNisCA5yfUwnJZ/'
    . 'yWycPFzH9cK46CmCG2SxOc9C+c96TJ6kJHonVH7BGegay5cviMMMMMMMMxmDR16JqN5H74CqNZ51u8asDs5IDXZMhgzX3mZaOfYPfbnPSPePdEJdzaAL6TZ0'
    . 'XBlfg1wqVczGeEr0s30BNwEpBY+whp+YvWA9z0ek/SnhwxpwrSXERpMmWKnyHggNAesNEhBhBwKUOrWM6QBHAiKMwCOTFLKmbrPjSK6WEwR0iaXjMQQl8VVF'
    . 'WkyIWLGOT0nzm/b9G+/41MKY6IYzl6cVAq0GsRr0YZmRiswZleV08cZj1QM6OEyw2ly5cuXL7kfZZZZeIWMDYBHWVjMCaMcoYMc2EprTpslXcNNDxC4NFpqm'
    . 'bkV8b7/Up6Y9+9ubtSUM3Tnl+DUEqC3lPWslR9RV2anNqZrnnhVPf2qqBcXHrM46x5tol4YQ5JyIklHAMAqYGBNXFCr1jZmR8ddQS44ceSrSiBbfwi7FwN5Q'
    . 'HvvN/DCAPCWLjoj4lmY/UKAFBkRZcYuDPjN+36d9/wAUkILXSHmL4kFTQax3YhhiTWcuC63/AAwhhzDyMPKHmJcvuALw3hvDZYYWPEXBDGsZBvMflmjkyl6n'
    . 'Q1EEFljrxWWBjO6Zcb/ExGemPePfHXVX3OL2Kldn07C5jYDfDPR6WTWJtURzs53TI1+TPXv7QzIZz2m8r0qqgDKEQYXCuFG/TTiKICoHryZpxZnubkbgpwTg'
    . 'k4sz8oRfZuM8wwYMqbb1sx8GDSCGY5kXgphgD0Nd2MXLiy585v2/Svv+LwkFprk4iyUGax1le+PBmTEg87+8nmpc7aXdVXbAexz2AeAseAjV5T16hC2itW+r'
    . 'hGG6y29b9QtjBo7BzQ5bHzg0BPbhcNa0Afx1znoj3j3rEfql2xhtUlJwSVwqVGqc5FzGQm8vIRLJzHyUm/e7grksJE77AgIIqVwqNIqBqwzTjt3YciAlSPsh'
    . 'LOvjwisoggge7ECZkoKND3m0qlpCCTjEgeC+08CQ5kuR7R1OD67SNJjgy4wYp8Zv2/Tvv+KSPW+nBwlBmsyhn1gpwvBdIwY59lthBQ8od7icOWL+93wDDGLL'
    . 'HpA7F5qmUR2LvSWl38s4DzCj2nu0PdM4LsCPX2XhjA3m6DzWRERVhDfnwt11NGH5jpcWBdxyIjJa/jqjPRHv3zAl1FiaSnUUxuNQPnVkHUeVMRr74COlO2Jl'
    . 'Z9bUJuDACoDYzscwnY6pXbz3vDKq/K4gj2b67mJqe05MoRwx7Eqwlb1G9DLHZqeTwlMxIcSkkkHAuXLly4UhSkscMnqQctvGzHzZdRhhR6r3dv0b7/gFXZKU'
    . 'CFoh3uYfTZdvGLchq646MSXW7Ywsg/ivBMseIWNZsW9IBYPLJcWU0t7ZnY8gPWZEfNX2nwhuszC8ip6Ra0+a+FmjwuvhOW5faus2B6zTC+eBMCXDQMofmLlP'
    . 'RHvHvmMuDbP7RGXNiT1l+IIQqAcGEsl9zUJpx80r/suR45tgYYcx32juLBEq4mvmKGYl7eCmcGSqSV/LvD/cCsNzgPCNGpddhUk7OL4jDbBgm8LEMEisuLHh'
    . 'nzm/b9G+/wCFSd4N9aOXS2RCPRG28XrMVkzDztRwuW5ygUM2FQy3lwx7KIIvDmix6XP+55WFgi9tXPHhmb8IH7Mms8Jcr+qcj44y34EU1Eq3Ta87NgHhF81/'
    . 'wVznoj3j+Akr8RijEWGjAVgH+24liPgAmA6ryQQjOrm5mOTCAcpRMPCV3C8IwMWWVswQJjjFU3qSgFZ5lcmaeeMqpTCSSTtgHiTbPgWLF5k+c37fp33/AA6r'
    . 'u1TGCG99ZuQcDWKE1maw+WcpMxgLIWZV5UPbMhlV5KzRdQkaH+eJehRHkq7MtpHNqK627NcKlSpX5s4z0x7x/AeFfiJKUIgyTSXhSSKMD5wQg1yXpKsUamM5'
    . 'GhK7VhKp2KaU8TinAqAwicU54FZf6hC8szVbMwcEkk7Xj2i1hjzufMb9v0b79xXpFE+un10+qn10+sn0k+kn10+qn0U+in1U+mn00+kn0k+kn00+kn00f8af'
    . 'TT66fXQ2h1qMJZq+kFqeFxHQ6EzLrojl5fByn8J9JPqp9XPq59VPr59fPr59LPoJ9RPqJ9RPpINl5UJgbgCU8QDA/YElcT/lPpZV/CfVz6OfQz6mfWzNQ8I4'
    . 'Z93uc9Me8e16gD+FChAaxj3EMIQhCAO9khWtGEaxrW9Xw2B5yf4eP+BProdayfDfQj5gMDJH5N4xuSxZAvhMhSBqEvggAQW5cAtmOGC+vjf+uIy8mMpyNyYD'
    . 'szFwOnjD/gQP8kPoQXZ8odXlPF5R0R1lUX/amh8+Uxg9JfAeEwx5Wnzm/b9O+/aq0R510mVOFtxtgn3E+wn2E++n30+2n20+24M+2n30+2n30++7JhM599Ps'
    . 'J9xPuJ9xPsp99w59tw599Pvp99w59lPup99PvuHPsp9lPtp91Pvu49rSlZH9/wCwNKfs8+3z7PPtPGlvvJ9nPvZ9hPuof7U/ZqZPlTBl735oRw7ncZ6Y9+zQ'
    . 'Kf0onprn+kwHkgr/AIAIBjEtet++/wD73ve9+3vf+5z3ylWFbPiNA+/lv9Z95Pv4H/aAzAwUZSvFK5hdotP8+Q+6PU7ykpatc2usmt58P96G8843fQmU3Qoj'
    . 'D0M4GGWGbegnzm/b9/79mqJe7y3YAyGRF4LUpwZC3Il0LzJfC/8ArXLl8FwYKSklWDEP1HcznPTHvHjX7D4/+S8lGAuMWonjUly5f/YuEkEEDknGRMue5Hj/'
    . 'ACzPlN+37737FUCy4nKYPgwhF4bPGg0MeiAAAGRGo9HaCjSq/wC6QMFZxDd1jk6ncTnPSHvHhk06WEw/QXkEWM0CMBYSv2IVb8NIRn954BU6hFnUrHxiJY76'
    . '/wDcHiCb/sNosqOnJ24Wbuj958JvxOx7737FG7bvCLw0OxSWa8I0rsLiNERNGVA8sO9K10OhojS+2nR1AxVl43i7dwPjOBsxPPsJLQ6n4d9jm/g4VKIbfLmL'
    . 'OiyKEO6f6O43OekPePCrMKJ5M4sWaBxtO466d+sVeIRb7wW5M43I7N+4rvbkYqznMdjKMZOdPaqHDm+NmymGew2XwqVwoinQuswxgbOg9W0vtZ5EsBU0+rLK'
    . 'ZfhaowdXKOOKrLw85fejwFLYz/0xlj4BrwIe17/37FLkFosWXxwg1urKggm5ajCrrWNcY5KxwjM5aO52gkCnADWYufdYZ3iapo7WXWjmgHhMAGiFJ4RqeUWK'
    . 'wZMW3h0Fs2hsERMEeGsl8RXXaVRDM0DrWUqYAOvJ6zSYJNG7ua1vH8nTs1OhjBNEMRw7YCdVquHdDWarGtr0l/ZyWvWLE6wkANom5UqeKJhvzOIGvYYGPgUB'
    . 'NIiMM2FOTrCM8aDTHHDLHgriYx3RABdWfIg18KxtHNyOnCpVMabixTuYTjSbwgarkS4hcAxQLkTF0lPCsu2XDCXQlnWOMMIMeyg9Jr29znpD3jwddlfzMuLL'
    . 'vgZRfjuxF40zA5vyL5xRdRnTlBEt3nFcc2jOHWiE4dUTzlkVsl7VrE/nEGryWKUWviyuMuTVxt8nW3AkANeSl6ROINmY3tHe1FPK3TWYSuHPcfRjO7CIKSGM'
    . 'gTheMXDpvK2VugAAoixWVNOcG5TK44QP1FzWkKdQx2B2wxuOexBwijKKkBiVDrFhtzu16toClb7X8ixROAWrcx2JQg65P55nGJFgmoVR5s94HZzZTJA5v6a3'
    . 'LNQZjFtcvGPjYJyeRYHCAG/klG/SWQWhfvWOEv283Uh2tqQuZSzAYTo5wS1tgvgFbS4YyprMYAVuhjwtNa3jzxXimegIYQZ0BSOlNox8G1nrILL7PvffsVl7'
    . 'IMQLXCGRnq7suWc6ehPgZjMphBrdTtWVya7AczK4ij6oZy3Iga3qYMwKqKqm7f7StKsTrwGMCXUG8NnwqdQWz2x1v0hhVbVmqEAjzoU5tuUzzcKrdU0I9vK9'
    . '4F0uenhcMs28NQF1Dt1VFMf6hPk5QzbF1GKCW0A5ZkvJtliSiSxQyVhhHALgUXaXBcSkBttvFxa7OL8tZj2syPiNplXIltgroRm4FVAw8zKqOmsC92xxqK7x'
    . 'GhaNtMpg8EP+pmQsbSB2FauB7tnpNfpbEzw5zFYUvCbuoJ4FP+wWInix9DWkVFY6AQEGvCWqYpA3yHOE0Bj0l47nVOYgxTNLjkPEuFmYdITK/eTIupp6Ib2D'
    . 'uMoV2YfFhtB2WSLBSJRlCNF0zhEca2uCcb6Sz52JCZXygNwsASq7nAgDK8kqIzU841eqG0c9eEvALiDMDTnCfC5Rze3uM9Ae8eC7OjNSyAqjFZSbWaMyUEtm'
    . 'C5HxlGbgs5aYiy8ienYxg7shwzvbY4UKeML2+cuHyLJu8bq4zeWDYKMqjgOHTwNE5BLe3KYZsVUYst8KjeIGm7VOuEBzDv8AAG3OWA6uY7jchuAC+IectFSj'
    . 's5EuqOlbyaPUjUpUpHpecvAhJ1WrdAhrcSlDJqH+otFLEho0sdcEgSXtx3CjyZbrFMQBam89IARYR4rVhvFqR5/yhQlYHkZYkQsmq5Dc8yYMwkQ7lQkOkVJQ'
    . '17ELXLCVc0uXrAUc1jDNIJ3CvGYUGACUl1nCA1cMX4wDZNPS0pJOG6YB6Qm59nMukQ0/SV4StJ3BVNYVAFg2Uo71AFmkdBtAfsjksvaMNt7h1DWESCDvzPOY'
    . 'S3K3ODa5hfMPxh9ZMcUZpLk4RKvMRiihU3Q5c458ch56xQKMedXhBrqBcd8I2TOUYynr4I9Zn4VWMY+jFElwZ8DtPOn3jHwrWeu7Z7/37BZeEeNmOGDq4BKe'
    . 'Zl0qONzTX7LClpFjygVo3BzDSJXa1TH2j80l6gY/fN1nlOtyhbwb/ke0LJg5jTeJfaEXymGu+GXjEL0GaFmFR6wy7r/Je8ZGqxTXEh4tw7t9UBWY42wvKbMU'
    . 'uopjkc401P1EZXtGw4xK4zRvLWC5Ao9UgA3VZ8L/AGLG9mI9Jl8MAeRZPKFSENC/oljoQVcecbXBLTuimpHNDwu7VY4ywkOysMr2lOLyMBnhazc2L6MPF79m'
    . 'zM+RNPqYETWiWV+vSYW6TVuqoowgbWzCUx4FKLc5YA4cIBjRTLMXZKPr4y/oNFWMTW0qYZxL/wBIUxYlHnVkzNssd3kZ+kBqEU3oV/ks7ANLDobBcrC9Vile'
    . 'crcEykkpRnKisGZgDoQPEHRAjGOTAmjHQmWvoSt8lcJ87lMzt7jPSHvHh8Ln2ZXrwPpMBFt0wa1qFC6vNjiWheAR8TMo35zCMPJX0i23xppKvMlnVOLNuSRH'
    . 'H1H+SsLkXhgdWFvHiPCpmAkH/GFuDidDu3EAxC7Yb4xbh7C6eeUYcsQgY4YeEREPfKyqGpbyMiJp/ngjl2jCUrwlZjMfKh1mNZPBzh0bwmG15XuCZ1hyUfKA'
    . 'phU1sUbRMo8GJNeUwcqgWBMZ5KmbjgLFjeEUemNvl3iUbp7sfKLOVLhLVV6wWVJaV6Ex+ss1CrzY+ew0sSg6zD565ZPQmCLU1se28ar9/wDkK5PmLxzm9jKR'
    . 'ULt1MNSUgXjXqQm1/E+xF6EEuAaBLOJEvKy8JgeZ+o4vGB+jCiINlNV/UyiTs7ImMsRubDDmjcUm4BGB9bJ+k25f40z4LjTC+YsEAeueSvuMopVJg0Fy62lu'
    . 'l3mLE7S8gus6hYeZcteq3XV8jj8jtPOmML4Ws9dxL7Hp337FZOlweGcyplsCuJd3s7yrWeR908uN+DWhK7m5fZGAsDOSXjCEjleTmAweW5cyZ0TflGiM1MX4'
    . '+5MCg7HysZukGat3my+Ny3iYZLQO1cuGhKC7cw3gdm+JEGko1juO8xfdgDzgFJOkTd7pSepMTFeH7RSmEsD25HC5fffK5RzeOnsTnoD34+h+/BxOJKqoHRlL'
    . 'ldYrxIbPhu9pYSuFqBd6bpr2q4VLqWzOVLluA6nsbX+kZJb+4qp+k/0IxkwgDedVx68CjpzOcTkqxmsvjgR1qEZCBmnkoeZMCmUDQeb/ACW3+3yxWZE9VZNa'
    . 'c94Js5lgK28w0glHlsL65EVeFqii05isJQKe9Fb251G3G+IKT2nRhnEwurI+rkEtLy/NlvC+3cuOMysBst1MVYGjtmC0vLY27L+DpPOmLH8zWer7Z7737FZe'
    . 'jxZqGwHG4T46RfnGu2xmexlqP+6fK5Rze3Oc9AQ8BXSe/HW4GHoNjMfp9k4AIKnMvOPAO57VpEeM6QP+/wDK7Tzp94wviaz13bPfe/Yr2HFIa8q8obZHJlNz'
    . 'znIec5h5zmEps85Xc85Wh01YyeF/934XKOfb3OegPePD0T345xpwYFkEgJyzWv5KE3kY4gJzEITzf6ynYTkPHf8A8B8rtPOn3jC+Br3CHp337Eez7OJk1OpO'
    . 'pOtL3pcL3Ji5sqV/3B8W0zdvcZ6A948PSffspZ1S+8vvNxvs5UqV+RXCpX/A+V2j817y4vka9wB7737Fex/8V83lHPtqnPQHvHh6H7/lVhem/wD0ol573lx/'
    . 'E1nqe2e+9+xWJOWV3rfFgNWLAhrY6SuITGFcZbaXweQFaissOKB3bHU0i886DZOvYoQqo20ZsqJmAXBaXLmcU3UbrCJEBjSGPj2AuT1ZRMmwxqK0z4XfEJAq'
    . 'tAawJLRMELCVLO1cZMTOLruGLvZdItWQRZw1eFx5DeV6whYiAOMMvGMTdJwa08Y4RAIGQ1nH5Gp8HLi3qzxgwIszmDSdzmvwqOfb3KekPfj6X797XAzgTSo0'
    . '50usa7WhOJiWmtS5nKlR4CBjK8o1gqzRM5sUsIZmDpUBS0pcRnTOWP4hAnJhx11zNmQYaCr0uIDBSvOnDgSuCGklVKtKqPVpegsi38NytagO7YSDR8Zf68ZV'
    . '7yljfYYsyPmGQA6SgQFYUpKhBGLQ1qnKUXVnDRGcqVwTbqbZK4egsLVzIVE1u7wDDCYjazR3lRwiVUbrytxjSD0GnePBcya1j4hwGrIblHHIeDmEXmwxaXWp'
    . 'k1WwLvlda9r5fpPMXvLi+ZrPW9s9179jsCc2PeokF6F4+sVzTItc2MbvbHiIQrlowDr0hmJaeYXpvhL5mFq1h6wSJygqmAFiBa5xar5DejzlnRNyWV52cTN1'
    . 'XOYqcWLDW81dLZQ+0oNBVlWwijdA11PoMwK2za+ksTzNDcjaX0FExeaWgRTXNLmExp2Uyx0qVrZzNGtIYWOmdsyZdaTwMTxlVTTwX1rlFbdrBYoF0c2XeNIh'
    . 'mOr9wDgJUy0qJNfB8DLCNbLDnEXHPo3L+hjlAXBiKzKkFJsq95ErKZ8wynpC0AOkyzYDRbtweaGhiuoNkZguORjlTJ4MPVOb8oAZWR74oNrE1t8omWbyIZxI'
    . 'g6PV2gEY4juJatTnC08mGPdFRdhXSYwF8ZJbaFXrCz4TCZuXSX24a8qbynX4HuswmBGMimpLqdsgRXmFV9XuJznoD341Vvuo92KttwA9yYq9Fk2VKouYLcz8'
    . '4PkeHRtOl0DLfphKwyrsReRFEqc80vPaBBjSqxMcNYjBUf2vIl0ygmR2I3YOFxjhlBbrybaGcy7k6v7y42BXmemEFdQIY2HcjyWoG3X8JRhNgNKZFnzXWCWB'
    . 'RXa4DFeCS45vOY07ncZdhYkquGxkaMhyIadKDNbghcBWPVhtLQTrFRbckwZAO35KhUAQLGrLSYMHMAiJkLztzI7MCqFqMWUsztFSra4qq4AwRvBV0w2kxNtD'
    . 'AcazFjzMr0wlUztCR0zpKFaU8Wxsh+gOkONzgYW7Mmd1mm/WY+qQ1C89Ji/eXjkxj9daWraWRzjQGrF9ZsxpVFLpxZoMdQwpE3kiV1QptC9FpVW685dIaFms'
    . 'kA8KSt8WBBEVTeUwXFfV2yHnMOTivXqVsmHbLw6YRPgoTHPR7VM/BfNjbOXPnN563tnvvfsUDzd1R0opIke7uKFxRYPhMFP0eyapjzPeBPf2dcUNb4OX4tlN'
    . 'kLEkXsMHQMRXtMMNMigrCJE3mD9BMCLrNgc94aLkdllgn+NTOr4tr2GL0tTC5UYrL7CRclKfAGagaYW6O0bT6UxdcpULVtQtQ5xwM0TY1lcWybqmP79VJM7A'
    . '5Cu8ZCQ3S3wynnha0G6qL/gypEDBa34mEbKQhgV3qVfhszZXTKJre8wxC3c75zDR8gJrio0TGpZau1SMj0jl/CQavymEpZu5/wASGDzK1h5y1QZ3ofKZZgsG'
    . 'auucbuZSvOWDpYrkTA6tWwVtOWf23E5wg1kLuzYJ/nF2+DpLV3JSeAuo9qoEZUZwmn7XcTnPQHvHgrzP5DM8o4dzk3tAnDJpCYBB5lcghA7D/EIX8YKz06Q/'
    . '3+/kyTUpFuBXNiYK6BLYquEN/fCjxmOwOATqnwxjvS6CmWiZeKpZj9ZfzwgqhFGUQudtbt4x3qDsktVQjVjQWW4OdS+4LYjlKQ8MHxctYOf1irXBV/A5/Opk'
    . 'l6TEi4WcGqlGfDAmQGdI4sYtxPea7ETKM0OArlLItkF4RUOlVCjrH2qNY2zPrFufwAajCABmDJhF5ktlL4826tTKegREpmmImpUrOEMmMWNFML2gSVHTBMUi'
    . 'rmusqSRAbLxay905lxesPAGIspk2oEXWZBFDkmiPCG0UkLAOGKcoi5uYLqwe8a+GJPGwjh67zHRb2f8AJqUovvvK7FR2OCU7cfym89b2yl7knV2PFhSkxGPQ'
    . 'T7YkSV+bfGuxUrjf5YcCreLO33jBbS3j4wKPwaK4cs/eiB5+0x4XplRgs9j+dd08K43EuVFmbqrgLnL7ukruLhs01alpnztV8AV3VSuC3WUNGW2nY6sqVwvu'
    . 'ahBGqmcdW0w0Lw8gOKFaehjCP9528JnkjNJ8sOwSSkjxUajyekSpoSV/zK7FSpUqVK7mpUqVKYsJLeiEH9pfTsKSx8pMMnH6uJaEzIhcaHsZsABzNOOCIVZR'
    . 'iq9uavK3IiAho/8ANqVKlSpUrjUruq4hAb1oLgcIzxEaSuSB159hh2D4rnCpOKvtHbU7VibkNLIRmXR3OxctwdVhr50v+JW69xjXKUtaUpWlCMc973ve97zn'
    . 'rSp5qeYnmJ5qednnJ5qObjm45jsiaG+BT5HD7+fE46dPF3mXe3uzdvp67q4b6OnZr+QhdW0TMvXl2MLYfi6kMXjoPlcquJpQZIwYb3w+aGaXzAn0yfTJ9Mn0'
    . 'yfRp9Kn1OfSZ9Jn0mfQ59Dn0OfS59en0TjAV9Q7C1w31rhgankJ9ATn+QnP8hPgqcj0z5JPgk+GT5JPkk+SQ+vn3xPtifaE+8J98T7on2M+5n3M+xn28+3/C'
    . 'UKRjOlCjhWwBANOdHwI93Ys80bMuaW9i+9mOg3YfUuk9WMy6VDbR3C4gqABRMQ0iK1/4sqXKJl3qM00CiryX7dkS6ixNIaATE95L4DjkfxYpP9B/4wXdr4Y/'
    . 's1WOOa/xAbiDD1fzumvEPJhlX52U82ZTJnxp9n2zP/2/u593Ps593Pu593Pu593Pu592T7kn3c+5J9iT7En25Ptyffk+7J92T7cn35Ptyfbk+/J9+T78n25P'
    . 'tSfa8VC+hcZS+ocRC+pTnS50udDmQ5kOZDny50udDnQ50udLnQ5kOZDmQ5kOfDn9gzs5/EAM3TrB8S5fDPfJLA/YdsUiDESDCsr9zeUl41ExpTwvWfVk+qJ9'
    . 'OT6cn0ZPpyfVk+rJ9WT6sn1ZPoyfVk+rJ9WT6Mn0ZPqyfVk+rJ9WT6Mn1ZPqyfVk+rJ9WT6sn1ZPqyfVk+hJ9GT6Mn0ZPoyfRk+hJ9GT6En1BPqCfEJ9AT6w'
    . 'nzCfMJ84nzifOJ8QnxifGJ8YnzyfLJ84nyCfMJ84nyCfOJ84nySfIJ84nyCfNJ8gnySfAJ8AhnwSwmH3TVv3mHEcsT/JYnrnqe9GpV/afZT7KffT76P+1Pvp'
    . '9tPtp99Ptp9tPtp9tPtp9tPtp9tPtJ95PvJ99PvJ9xPuJ9xPuJ9xPuJ9xPuJ95PuJ9xPuJ9xPuJ9xPuJ9xPuJ9xOY85zHnPuJ9hOY859xOc85znnOY859hPs'
    . 'J9hPuJ9hOc859xPuJ9xOY859hPsJzHnOY859hPsJ9xPsJ9hPuJ9xOY8+8FGxgdDT97PvZ97PtZ97PtZ97PvZ9rPtZ9rPtZ9rPtZ9rPtZ9zPvZ9rPvZ9rPtZ9'
    . 'rPvZ97PvZ97PvZ97PvZ97PvZ95/wxAAAEIQxDCMZLW93ve//AP8A9/8A/f8A/j+zz7PPsc+x8P8A2aetyP4q9w//ACZ/88YtGLtERpwf/HrXcv8A5TQjYaG6'
    . '6EcNvvmM2Ey5tEGqPTGZ/GV/45x/84CtBbEdq3ZH4GUg99OIF248uMWydtS9K/8AjVvuX/m30tehCQNA6jxvYPG5cCC9FcLgxlRQZANVjo6Cphe28riE196q'
    . 'KIhpsEX6CzcRA6vVvCyXwUYYy29iEx0dU6SuBCyWpNguVwviWgalETH41mOqZaS5Y7THw/15RxkG3FbPACxb1sGT0OBUKcTZIkLm2bOuWLMtX2p5wSw62qFb'
    . 'xsqPIKl5CyMqUVt0lUf+Lsyy7l/OsJavBO9v/wD7xz/ec9xZgaaw4Yq071GSGxxRgb4HMyiunknDMMWYbKUEOTeW0fDiHiC6HfLSAbOkXuYxBMLrozvlAJJi'
    . 'UdN4fK0gWm1vkhqAwLlZ7S21QHOmS7ypsG4xdMDKAGZVAOuPzCXndqum8GXDi1mRLuKi+ammLAPvpoiYohrBVVbcjpqxcUxKxQdZ/wAnB3QV9IdUyUn3iJL8'
    . 'TZURq7qljQuCJM6tUSmnHA0MYGjxdeFnLCIxzAHBb64xrX2rkea16Ri7WByMSWQ1trrPSOI7fUHWt5Sr9C2i3OKX6MYk51MKNwqBb2NY1Tc9UspSveyYc73g'
    . 'uaqo6p29XUXynUrR/wAnOXovkPjmgi22lHa9WJXZL3mK23rSZepBSYYPMmcEkfDjbZFVjO9OcxrSkIRzCJJbiv8Ar1xuyy/5NciYbSjYmGxMNiYbEw2J4TDY'
    . 'mGxPAngcbfzGpUMPTWD6TzQp+bKiyf4hFQb1jA6v8mTsgVzOswygLX+4Szcyn6LmeLjB+t5vCxtNtG/cy8wqjo2JeMWZVcG4e8F7MDD7gV3Ad/k1G3VLJzYx'
    . 'btMTg0xUeezJhKSFrFW3I3W9etkrGUQCISOuuUasrE9ukvbcoSx2SX0ZOzyLn7STgMUJGli3KEFareKNYMK0q8gf7AawizbrUT3/ADLH45xxje8BeYmyakET'
    . 'cAP3NDAIORvSb+pMt6WYtzWKO+dSg6uvkkbAXYB25QKtRBst5+fBU8lmFmMrfgku16MuoLgqy3TjKpEHCNmG8bWxhimIWbr9dijaYbEo2JRsSjYlGxKNiYbE'
    . '8CYbEw2JRsSjb/s34ad0/wDZMsaxKSBAhUFyZX7ctalx0/2yIW+OMFVulnPsFXqiaBz7sEYVggN3WIyKcVde1lIWgbn5GQd9zsQprcmc66Qcl1tCO0VeDY09'
    . 'P/E5Yy7p/wDMlxFsUB8YLgdjhvkYEo1C2a7d3/8AE34GXdrf/wAjvwMu7XT/AOQnC/A7ta/5l/8Atf/aAAwDAQACAAMAAAAQ/W6TvF6iCqhyergh46Mz+84D'
    . 'mOBV58Bc9/8A7/8A442/757zz33yz765K5L/ALCT+y/7995BW+m7ffuPtL8U0fWOYAJztDHH9nwhNcBYGS3e25o0I+8L/wCRHBMd/eed/wD/AP4w9+8+8489'
    . '888/AICCe/CCCy/7195BeqWDADX/AAfg8tyoY9fqwqGQ0xHS+jXyzztKTPZO6nuPv/bdIz+ZxsYWlddxf9/PP9+xCe/fcDpQBeOBKycfv/XeWEMRVk03jyNU'
    . 'ejsyabHag/IAzPoiXCTm80zjPPUT1YpP/ffdzRlWDxYaU1yuL+xZsF/snNjNrLBPFmxGPYn1v/8AnWE9VYDcRGhd3NpIL8qzyM/0N8fvf0BTg3PP0nP5ApZh'
    . 'P/vHaUFHZVwkEn0M/RkUg8Fy3fOweCcnjpq7nTCOZ7/wEqHE6Bg+UIClE6MJn/8AG8P9/OYTGNDC0EVxoo2vWjmF8/jrBSTGISQugBI9w9++8/MGJpv888yU'
    . '40PUFcySG/y0sfnHwwERK9nWgpotc++E0rc+dtGWdOPHyGVwDXo1UsMJ8XrtBBBJzdGBFhBdwy+6S2qNKhn2jTH0Iio7VBBPtCBBQsAnhPTE4yUH1UibWe7Y'
    . 'n088VVd99+jmMYNgLX/Swj5/ezmiRIQ55zlBttw9oA/vpTE0N74+LF+NXVsbTOO5FY05hUZaTmUmZkIoBQMB6hFnJoayK/PONxQ37i/8kwouG2994GO6y8+7'
    . 'AUNR4w091xtNY/8AeOOPIBGctqu95zyjr5FKJpo71SUEFrVgeJZZl5EpoUFszfSR09wCezB77jfMFnzLh7OVnvBt1j7W1DI8YVAIUYaysHK0UINoW3PO4kys'
    . 'Imte+gUdcSQKLxIiuuwvimrjlkI3ff8ASb0JB+F/p7vnRSva8tW5/doGh8LTw/LMIMMMMAETpODe5oNNKeacble+uqPc4wSIrLDCB16WGjo/b5UGlQpFtT1Y'
    . 'OBoaTX5M/wCKCrdzznS+7iYjF+l5F50OLGCDCPRAR949WSiD+TqeGnUWHeIl1z8DNEXwMshi/wAGAkgWMStZCfduTQtQ+M4YEaI+pyyp1XZF9L/tm/BFP8np'
    . 'ANIblr3pwOce7fo74i5fNdsIcFk279zFydjgu8Ie4M7tUDt/TO/hCO4eT1Vg9e4XGfFteQDt7TMY8dT/AGBC+WVmHhDDe37M4IFY9f0Io9JJ5FUTvsz0SWrm'
    . 'L0so05F6MMe4Lj7hCTC0cmM7ekLOo+F9QdT/AF4kE4kGq0LAz0mEuI4qbbbaBhuL2hoCW/Q9STGIm3qYbacjDezZTPpCwlR45ZWUChay1FOXf34yjznOS6zC'
    . 'DSb/AMhnEUcWr8+aek3dU/NQEl5G37cL+ckk4s/vPRGkjV70vkK5keg/UfPmWRnSwPeb6TNPdBSzptrsTAlnv3/HQhgx60qjcbnegnbwhf4esHgZ1URUcFhr'
    . 'vcJGP0/sVlgJMPkMg/xqPACuRUqeE012/WZV5oKc779+9dV5b16nsv0PQi2vxyq8EEdeDThwo8o26PZEn+6miUtEFlOPJQgkbgscL466sS4n3gX4KEh2JBi0'
    . '/wCbm17x0lKZM7ubNpSuSIJd4Cev657cLygKFmDSZvBDUFWdGMXOwsTZG4AuKNgMI14JFGBrzJGnVZFsxP8A7rlMQV7mlFTxMOI766aen0fNzNWP/wCjUrOX'
    . 'u+tv2gfgokG10QSH8bw8JKtX0NE24RPvqKA7vwqdKFp0uYb3OXt4bCddIsmlcTgjk7oaFGWFPPTGQwThv/1iw/RPNz1aZpBltQbEdAMZTk8u/wBQeRGQ5c5t'
    . 'YJVUrb9KBltJbBkPj0K0M66rpazXGU5AnXW2GjiMi4prqwaANbL9WF/D8deq09HLo+zb+v5LkYiXWQGxkJv2/wB3s9I5ZOGfC3AgWz8/82HHQ3cnJNxHHyGA'
    . 'MVBT73wcgJ91MkwGy/2C/DBvC8Oyw5nKz5K9wSmCSHQPwuE0buKf/o9SJ1SVJ+Ce2Rz/APEO/fyve2Zp+eey0pIpHsH6jvb6+BttuIPA8H0kgvxrXw9y1mVz'
    . 'eDQ7n8W8sJbKVJOrNhOZuEqyeNUgfBNu/wDNG6+FkFtrK/Hz7r01mMdc7vO314IpuMTOzoyXINBPMIL8VX+I5uwQEYdXE1oRrNd1AEb5ivIDTTueGnwdlVVX'
    . '69zskAlSZ1kD+6Cab4XNEYEGYlRYAGql9pc+n9xTHkqsEA/8UFWDhBJRxP8AreYv0Wv7WSUpPYxrO5AuIAMVpjwoc3+/i0ZFanI0WlIN+R9AY89QoUhyOFdy'
    . 'rTfjhPI9brzGUHqP/RjXAWUZoimz9gbwpzF9p9NgcL+cpyNyzuFGQ6VtiK6fLA4O9WT2zA/8NJdsQQ3K6ZEsYPOA6SJshVRjmpK2/wAgvzwSVqdVbCJFzK5u'
    . 'BktiQ/7elo2nVw5nfe6moujHN1/0Pwpedd8cfgqf6ptxjXgifeYvug/xzjcNn5zpvjGf4C5Bv+xE1vw/7hP1VxCk070B24+LoqlO3z8WfLvx+oi+kRvmf5kG'
    . 'IAuwDv26lul9ZltIInOuMpI3beqqaoP0IbqjEQhS8wyN0vv8umvRNMWhioR09fuM9nzu5ELoM2pdGRrooAov/wBQkz055RAEiey3KEJ5qgALa6/HH24HSGQ6'
    . 'kAKCr/8Aie1NDgePTuNqFlUEpFnIx/iZEAqG06ibtM2N1f8A9f8A98sILP8AeEFZyvptqmmlWUYUG1bxauG+1LFfk2NjA7e2U1FKrU1/Cq+XK/Q7WA5A5mcb'
    . '4KVBHOknRuOTz8VM1LNUrTt9GL//ANq0CjuaMAv9udbnuAElsm93tGuxtEpjaH0jIvfZkP4FPw+Pn6r2x2VIGb9ZTG5tjSX/AGI8J0OApv5fmL60SXzy/f2g'
    . 'vNo4GyC8jk8wYqcZ3Xf2YN4g+z/nNc0RHklW95Mhvj8OxR+8vuJAXAy8vaizZbz7siU5tGr6dRl/w8NkREn7fXe7T7trz3Qcrd4OFqIP+trxl965oveynWMw'
    . 'ppEQbe3JyH4fvzPrLYsSlD83CXMGUuu99rrjSRvgLBMhHHBekByNZv8A9lLmbLsUXgqxIdU8J7w2XkX2pTiZgVdTjknffAMwiZVwfVAT+PxUXklsAs83Tv4k'
    . 'VY3M9FJM0ZHLc0j4u+bquzA/9dvLeXTIbUvNTVzIox/uge0d/V4+7aH5oi62WjXo3ifPzOJS57/OWThws9Ign9N/tJdNBN9HaSiUg16KOoKKGTI/hkZx27Py'
    . 'K7yyAAQARhRhV9rGFcAPiibmWitXldutDXKOD/Vo1/8AB+hvPPvq2kt/sgghgoNvDwRHZeYUv88PrGibPS4QQb4cnGvwRQQQQQxQy17QqVePyCPfxlaq162Z'
    . 'GLQvsS9zK6atqG1fFJBjd0hOthngR/CNmHbleyFEYmQAWcmpf85yru9iEdOHiEWQNeKMB7rXXWLLy6v/AMK63h8LmfJkPryoOkEP+exfPQWvE2HbYz4bSaHn'
    . 'Pg33k3lw2m4Gf4q+fn9+pF8BVvNPB0gX14gPXVdhvm2mOW8C/XYfpkq2ZhEjuHO4MBQRXcQBij6kcnW+8LSIzzgRz79Yhb84P8sIY8BNYf8A9bma2L8NOx99'
    . '9NQQkiQBAiAhtG8BFc888hAVUhW+7YfAg/c8RQhAFfXyz6qA8c4wwwgMo2+j25QgFI9IT1vm6W/9JrX2rNbsZgxMAc5xk845xX8kQxhd918wgD9cRPsrewiA'
    . 'UvInqBDDW9W0TsM8qYN+opFRAZOuPxXdbYZ5pE9+taqFNv3W2EAXgbCZH4T8h0WvYSF3eZGeuBrnB16Ryu14Bp9/4kFVGhHeeFEtX6P8MO+T2sdjibhZON/f'
    . '52GZnN6j2InXXP8A2/8AoInnizbvgSovuxHw0HKbPbwfjpV5IMVmKPpsvX+IWgkJA7fqRGRzH2knHHjnHMdeLr6o79VCKs665DPY2Yi0UR+0UC0G3SlGWEA2'
    . 'orSYOqZiDsJ74qd/bS8M0KiJO0JSDfXuW0GmGavT6YLbL7nHOcTUyy7r7CL+9MMs8qtgUYL9InlYx/LvH33HOIIKgQFiY7yRD0AQjXmGkFFn1lg0V/OdqQgW'
    . 'tMEG3++/PJbLLLLJYoZuMIJMMOtMMMJL6oJFX677r8ITV0WzGEkY44IDQxg0EFGPKSHF2111n0//AOPqCMwy/Xehr116kYqxRBRBNNBNtMEMQgAAkAAAqDnP'
    . 'DfPPt4y++aDG++++fcrFd8891w5wgEKCGGOW/wDvQdcaxzzy14zz82J8St58nY/YAeVfc/8APIBbbLwlAAAhLyxsXj0tP/3ScDr34JLw6gauHbf312gAABX3'
    . '+5K5zjGFU/PDQT/c9HHGGsNuKzhYXHYAMFh3/sAQwBW0wBL+0366tc2iwK7+bEULPV7b6FGqL4WFilVzymOJPJ77a4zjMs9vAAdMU07JI00113N9zyAMX6QY'
    . 'F21/8QByfM47P8wIIIPPeITzyRATNJDRKLa74MIK8kXLS/0EAD76/wDs08BVnPwgCW1p7iBJ3zPOM8ayU1G7FWhzjH77AIUjHMNxRtaz/tO9/P08soAAEBYs'
    . 'IACjS+CCO+91oEZhBBDe+2u0oPHLV8Ce1x3ZALVdzy7OOCSxCBBj9d/c9f8AwgPY3nPfQwv/AEKMP3yF57zz4AAABxwAIMMP6MJ8P2Hx310AEIJ4B7z3+P0D'
    . '6OF4P8EMF4IP4D7wIIP/xAArEQACAQEGBgMBAQEBAQAAAAAAAREhEDFBUWGRIHGhsdHxgeHwwTBAUGD/2gAIAQMBAT8Q4khIY3CE/lkNT6jY7GIaJLGly7HY'
    . 'v8If/lNFePdjY3YLmDmxX0EEsJCsVaKwJFdxJCQgIll8fB+/tleSRjZJJclaxOJCzEWJ/wApKRw/4lKiG26sbGxrCEUz7l3mwQQSESPqYi5xpCRAl+SdXtu/'
    . 'oniSSSNjdkFFaxKeNKK8DK4atxfFtwagd3AqJGhIgKodq8XCCBKbIdkMhyNR/hhKxsbG7TdEux8EVBBISEhG3CEVO/8AxRgAiJ9cvJKCXZJNjZJApG54EuNO'
    . 'VZBCxqW4v4suGNB3VHRCVBZiAqIvWXisxoNKChjeDE6DCyDZcgToUlY3PE3Clj7TYw1g1Zj/AEiUiwQSsZdFpC/xdQhXnViMxnkMaXwsbGyR2sTHjSl2OBJk'
    . 'hIrxq3F/FjGI2FickVENZlDsVETNRuBUqNiS5FLmRFw0m4IihCd9hRZHE2kpYyw2NjY2MIkD2e7BBIQ6p3CSShf4JTRElSiXJDGsAkmybXZJaxKbXwqhKi1N'
    . 'lR2K98WzwS7JOySSeCFZLJJJJ/wcFJJfZI2NjYwtwO8CVgglZev8T7xdg0ZF+XE2ySSTZgcET/nUXDcCbfAn0LI+fRms9n4NZ7Pwaz2fgQ6DU4ZeMx4EX2o5'
    . 'E0tMozI1o3CcjrVBKEuGq15FC2qdhOnpgg25GGk1Xs/Bq9H4NXo/Bq9H4MEFrcVGN2tjY2MKSliDcCUJYJCJahf5XANm5fHNjEWQQRwwRZHAvHJzwqpvOyOF'
    . '5Q1kkgRUOU1lMTDFoVpTe5qPcYSUtIdEoPvIemolUdw0lQaxka3jGJNJIXUskiSSSSSSRuCSybGxsbGGPgFSQkJCL07hf5Mf+TZBBHGBK0mTJkyeRMnkTyJ5'
    . 'E8jSE2RLIlkSyJZEshsrx/4TZJJNkkkkkk2khJIwww2NmkCGQjpCBEwSKcMi430KN7f8LlTi7vGyGukP9oenPTnoT0J6k9WesPSHpT0h6w9QQ+g/JC9Il9JL'
    . '6T1J6U9aevPXj+pPRnqz156f7PV/Z6v7PR/Z6H7PS/Z61+T0L8nrX5HsotP39H+Ol7fqdh/TCYW8rDwXl6D+mPD6R3ZLfunvD3B7o9kS+4n9xP7j8mQ+wh9h'
    . '7A9ie5Pdnsx/dnuz3v0e1+j3P0e5+j3q8Ht14PZrwe7Xg9+vB7NeBfZrwe1Xg96vB7VeD3q8HvV4ParwTeVeBROpH4gT1zYP3R1EB8tc+DHcfTEXRJKsdv67'
    . 'I1LrhuOyWn8lIS6X7DWh8EECC4IgUri5mMi38EUpWh4p5fmJbvP59EuiTbr98jCtzxGiCOOOFRdDXXQRPWK/tHY9zcJefgSlTVbynDzxTZJJI3Ykkkkknikk'
    . 'mxcTZE0g0h/QPYdqvXQS5SeKEsyw0OWr3dV14FNbBu6Q3OzuLOFVvQS5JFEJDpa5ieiwPOXyPqoWr1XkaIIEiUTjUUJXunM+pNYzCJlkj0wvofySTBhsbvZd'
    . 'rMNj6MahwyBoggaIIIsjhbCintIxcNN92lwySNk2jYw7FJJCKPNtLtxt0N/oWKm7F/Z9GNOZeJLk3yfChCQkRZJJJc4IZH8lgkSIC5bI6tLE78xLbKdUY1HC'
    . '6/fB+bVHVu5iMboha00XWXJkAc6PB5/rx8e66vFvJfqEVkCLrJrEiuuiMIKTVlTxzH2V3N2Uibv1zZeCl0Sxf2jVxKxFQJdirKEJoaIIIHqRVinjxMZxf8II'
    . 'Lt6xeRXSYx4O/DOtViSRkkjY2NkjY2MqK1yE4amWAkIIKwoYmLJ1++pTVh53ryKZJVhIbRLQVIeWib+hYL5tLopMWq5Lz4Eism3gT3VJJHosXb2JSos88iZm'
    . 'qiChinYQehKLN8xqGxNf3+nWLvwfm1R1buY7m6Mj4zdZLVjp7zq8Xl+uHtbrqsnmv1SOgIuM2xGiSKGGNbAfIiSG3CLlEEWS0aF4/pI5NVp1I1tQmXqkjhmi'
    . 'ZJWkDYgcLul88PI4F1y5ECffMUKz3v8Ar/gzaXfwd+GderUjsY2NjEBpmLZbF6uYzTJbFYUVw02KvHkr+dYMB3H0p3E28fKn31HV49a9xIlCsgglUQGaxqPF'
    . '39F4Nr9NUJEqTcbB5dCdfqxjmI3/AD+HWLvwfu1R17uJV9qNafQqtE+v7FCkuEuQsA7h/r/kb2S9HovNjIncrxElCtmtOQI2MCKqE8pMajcuSRRGtBKIuFVN'
    . 'I7jWqIZCOtIaVBMKCqIa6KKmSUrQs9XoJhRG2oiaDU0k79S5sjWhIZWyYcHy2NcHchnUq0lGUTH7cmWsX0dGSMYzPoXs/wAUGnFuQXMM4i+E2EVwUJXCryqX'
    . 'DvoN3S5KfBex8z8QU9SIte6sSiOq4IDyP7sucGPqeTwY4K88JpYmKIW9/wAWokLhKh1C78H7tUdW72Us9MH8C6HH8ofHJdL9xttyxCpV7sUuBHdOJCymDwYl'
    . '4vBLZGMknLvGtpzcKbkJ2XyGFGPIWvCva3Yk+EkQwLgfFCKVTcs/oSJQhiTbzfxf0TgSwSYRTTwWQXuv4IxQ7e7DOrQViJqGJkftPw+hkjaiuI0INWrKDGXt'
    . 'MvyEKfxM9c6i2EgS4khqbGivHOiGpTascy7DJIeGhnLOofSz6F08icqEsEI6hd+D92qOrd+FCQnCmFmk2qiTWUDHITHfzGXPydUQ1kN2ZSvN2GwaWw8IbYIY'
    . 'tXuw1I7cMhoHEFHXTyLSISHI3anlpzJlUyBqUsRBgSUYXknKvSe4+myPAqaDPPAdypD02WOzuwzq1akRColU/wBmMGlVAjaWMMVWWXtSyV7KS5ISsn/GkEN3'
    . 'jS3kLkicQ7Vjmd7SYmIVnULvwfu1R1bvahEF1YMLL4f68kyhevA0JlMQFzVOTlpoOV4+hDbFjfCxqw0Noykl7/i1FVEKgQttd+n2NtuWxh0y5CAg1E7sjciF'
    . 'YjhzGBcNDQx2d2GdWrEvY8S5V1ftCSzs8GO9BCWUoJ7xfSkuMEkrv+CAMYt1YklcYA7JFDcqUMvmNcv2A3QwExOzqF34Pzao6t3tQlYhOHNZTQDkK4ToMlTw'
    . 'PB/Yu4R7h78n9jKOGiSSeBtwTSJSKZwt7/YisYQvf9DV/wAJh0tiSJDeMUhRYaEVg8VOH2JMC4Uqo7/Ixjs7sM6tWGMkovY5pMJWMVkf7p4gVRIUMoHrwRC0'
    . 'Fzgh8RpWenLuIkoQhCOuXfg/Nqjq3exCEJSXFV4FCaiUl1EmgRJQl2TgxLnoJ75ThyXU8D/YDXyjwfIcKMQMpqQwQ3dLMyu6pe8vsVUQl11ZR7lrl/WMAlnN'
    . 'm0ijOAm4IKqaThOcIyETEwktrMfzhLnYxjO/DOrVhsbEQMBDp/zOg5sT4X6L9eLF4mW2kfCRjp0u3E2vgqLdiqhpgp54iOuXfg6t3R1bvYhWUKBiIlnPIgqv'
    . 'zEkdFCsITnEvNF6y1Q7OUOUpdVqiEqlz85MbbsggqE6isXgkI6YS6vNk8Ve5f16EhJYe1SheoqtT0h+Bru6HkSu6Q8Jt/opf1+ieFFclchoY7O9DOrVhkkJn'
    . 'JA1wpZEakqWJIqOEjgj/ADT5PcqSG5NJOaFWVObq+omJiOqXfgbfd0dW7iEIgZcOSvYqJhFASB7Bbmh41gss8MmzC3+GaHVMtemSa8xYryiBKRm5C4qFi8kK'
    . 'PPPFvNkh1a5fsB5dLfqEjQx1caSu8mQ9qiEWIsMdnehnVoMZCJh3sKAnNbJ99C+6laSEnUifbBkQkCUQwZH+0jTiRTUjTVLIp87VGXGPaCmYhTJQwwjql34P'
    . 'zao6t3EISWNFVBMbVV8/qyoCiDlaE457CNGQjI10P7KENDR1uPh4G28RAgfO8EKS+bxbJHVXLMbGVYyZtVFbEImhjRhBB9BZUNWGOzvQzq1YoNYXZNNCZXYx'
    . 'spEpbK1DFVQnWdRNUBdA7/8AJJu4kkEZTGjoJpiVZEc2OVGPZkICEu9f5EImrCOqXfg6t3R1buIRfYxb/FO9jDYIPYujQwdw3CknCFMn8n58lKUMZs/J89RJ'
    . 'TzeLZereCzY7Oq+iyRmFIh3WGsGHsETVRC0fyeRE4ZBWwx2d6GdWrDQ1ZPtbXqfCPuJlKY0EzvCTgSwpEluqxMuKRHcG8wIgUKCuI2NDEqiHZqbWMoqVeSsg'
    . 'HtPCusI65d+Dr3dHVu4hGAUsW5uTT6iakVmkC2SCUKEyMaRIhZyULir+H0QkCl5AjllGhVkiZAJjVHsHGsqzFS+PoawpYx2d6GdWrEvmRQ4Y9lCLNdvZRFUa'
    . 'G5RJe07Cc2rQSbcEBeiRQJhnIymWIaEiQnQ23eQRa2iYnDbUaacMgiS6RravkUNfIuHaMJIsI65d+Dr3dHVu4hEAxMRiFtw/jBiyjAXjlfZLUUpBEDoVYuJ+'
    . 'ckJqq4vNk+IXV8hWkLsN85duRSyW5+SZIUicDVQwwww46c+bsJlBoWGQ2OzvQzq1YY7IOq+bYlrIuN6CNkAhvAScwNZIVN9RMS8dxiJqpCoEJQN5CoVsggSI'
    . 'IGUEt1WCNSWUDkQpIDKY1xs1nJ/Fz6NiSx1VIgVJbCQjrl34Ord0dW7iEIbWEwyepg53rNZCkzmsU8mJiUrWQrEO2qeFiWjm8EKl5i8WOruSxbyRg4VyyEx3'
    . 'xgzCvEhyVKeA1mucaxXlEFarpHGHHHNYlG9Bhqi8KWN2d2GdSrDPgQ8FezbLJXaolomIiiplbsZqMySHiXxjvGIYxtsjgjgmy7TbXcSiiFbZCy0jFSsRExmJ'
    . 'pvaU88etkpqGKdKo3IQXe/vB1bujq3exCL5BOTUbl/PAx4ZSm7PmJ1/G38i+WVpaSiXj5MIC+bwQiLri8WxybyWLZJ6mCwRBYSHQ0LFT6X9jEyuMSwfLUalw'
    . '0VFweVwNhSd1dX8XCMTGlmJiOzuQzqVYYxrbXzX9RE4Hm8lVlTZwIVJMqJoY6En/AKySSOUl6FRHTc1z5MiTGW74w5iaa+RSNEuVsnB5vuIMMJ63jU5rvwde'
    . '7o6t3EIVmCvFZka2Ks+fkkiTsoJCw+I6d1lbiHFKS8EQ45vFj2zksWx6byWCRImLMJESpbECUjBz38kC6U7mOCIS5+SEObPVD1Gq1wJ6uEPaXYcsBIeya5DG'
    . 'd2GdarDsZ+4Go3IT5FSerO68piCIEiLYsTMaj/CEEsSFcMd/UNNZtsUfHMk3L4Icy+3MwQhyIraODfu1R1bvYhMVRoTYDWQmqpnH88E0pU45/I0M4h2hhcpJ'
    . 'XvBC4YWOrzZf/eCxbG53JYIp6S5m3yR5Wy4iRe7/ABQv8YxxguVY8ngQpwfD88UTNZe7yyGiIwwxDNvv8ECa5Wi/rHGw2SO3uwzr1YYxjGRBaXI+lf6JQJWx'
    . 'F5KJRElUhQjOOppxpCM0KLKUMj1aRhCUl8wj6cwyeYnhgQboNZjQ0dkJt/dqjq3exCEgYyLat6iQXIFi8hCXCXXVl9nAsW/A3ulvpohke9YLyCCCCC4A85aK'
    . 'T6r2dH96kk64rFDKiWwZzYixX0MQFGvjNpYsur6amQtX9rZGo4O7DOtVhjQ0MdGPybXWn9FYlKjElAsE2SLDcl8KRArBRMFCZKxgIaiRpMuATRjYYa6tjQ0O'
    . 'TIIv4Vv7tUde725xPinLd2SveQtIhLrqy+G1yz+htst9NEVAn2xQ8u0lxuYQR9Gi8pZc6lASCROBMhNChcoz5eBqVDJxcPHNy8D1soaGbcsTUS2M1T8RyWI3'
    . 'OlscFI3Ll8HdhnWrgMaJByK+Kc8OohLikxQJkoRMnikkaL0EbDn8F7w5sb/mjEjKGgdROxaO+wYUKhqKr2MQUDEixBBRDdmK392qOrd7EJiZI2O2I0pe08iK'
    . 'uEXyGuX7AcnS3+hC1aL0OySSbE2JJFAcpp1LpnLy8imkjlD5zjPn5HNMNUHtRuIqNc5skmsY7O7DOtQVsDQ0VFOqa2dOghMkkkaJSxocVcq9ia/fTvBLglu/'
    . 'Hcb734heX1FiV5tsSVqGZ3O8STGgyrZK8lo7FllipyN2PKRCUsiVBobGArerd0dW72IkTskZJJnmVeeJI3V7l+wGNssIwsKUDw1iSSSSRS7hNwEwWdlUE3Ah'
    . 'wv6i5eBaFXpjsUriTZJNg+HuwzrEFwMaEibIZ2jz5PHIWSShJxU9K9jET507kfYPx3JL74hffUhcuT1r3EqQGGGxkomtyGkAxJoJFaRUCRqgwgg0SSJ4owwl'
    . 'eHWA7IVvXu6Ord7ZJE7IILFDTkeGHUYmmYsaGhLh0XGwGgJ+AsYSYshvYmtyOQllYliIKQhOB8AgfB3YZ1K4EWRYw3IM8kIISBsY0+BsbLytMPASQilhCVu4'
    . 'scyYJsGyNRA5TIKCU7hBBqyRMZq6yw9sR1rujr3e1vCyarZizGzFnNmLObM1GzHn9mazZizGzNRszNNmPObMSQ22YsV2Zq9n4MM24l/g+hYzPhiV4mJeLZiz'
    . '2zNVszWbM1mzIr22Ys/sxZ/ZiWPZmt2YnY9mLObM1ezHmdmXuezEavt7sM6hBWsoSvlDy+6NPujT7o0+6Fk90aLdDyW6Hl90PJ7oeT3Rp90aXdDyO6NDuhZX'
    . 'dCzou6FFC6xOpX2bFOCWqFjbyLy2A6/4BL8Q+iBfTPJ9EGTHJ5J1/N5PoTyfSBLdvI026HHc3QkaoMMNNikR1DujrXexJXfdm1eS6sWUscqBK9t2TBno2MYJ'
    . '82PPbs127NVuzVbs1O7NXuzV7s1+7NXuzVbs1W7NZuzUbs1u7NZuzUbs1e7NRuzU7s1e7NfuzW7s1u7NTuzVbsWZ3YkY92ZtuxY7bil5uNKo1VGvPyQ9uWue'
    . 'a85qzuwzqVY+L6WLeSGtAsjhfLvfbQWUJNkLKbI0WyFktkeoQvqEeoR6BHoEegR6BHoEegRptkafZGn2Qk3LsjQbCXgaA2XpsNl67I0eyHl9kaLZGn2Rp9ka'
    . 'PZGh2Q8jsjQ7IRuXZCODYakNNhm0uqreOaH5FcGXp+MmMPIpt6h3R1ruSK4S+MPl0Gm8Y65WLq4rNvBYIhJmRivrtxMTm7/VCQkJCRFrKBt6VKihNWpu1IEw'
    . 'ys77+ZeVZ3YZ1CsK2l1C54v+fBPQQrhhvVf4eSZy9xiPzDFeRAfKf+SQ1amdwjV9iU0GNFqZ3Epgbe4pEG1ypWonToxlp+AIizqHdHVu43Ik6lAkiF4754Id'
    . 'NrIXgZT7sakvVXL6tZchjuFSRjyktGOJHglCQkEiQpaGhDaRReJw5FByyOBE5oJSo8oQ4RolV6E5CSG/gmebqOwlbib2UQII27vbUXFJ1FqO7DOqQR1D7sSh'
    . 'fYxC+aDMaVOBJVXHTVi4LS8XnOgyOZ05P87KYdcFAjSgUhCKiolDQ1mESaWKHDLiwlRZGuCRIQoUFQbqNElUEIYShsZGDFIOKjLUQyVJtOE6Uw5MTCnMq8h4'
    . 'kYsVTmYn10WVBXhhNeBPTCOHzR0jGtjyQ0/AEiLOud0dW7jx+V40oWkS2YhVXzE37lXdeKbIkqq5kw1xl/V8jsasQYaWEvF4hBNIFZxFAcGOQi0bEpCOEhMy'
    . 'lCdpdklTL0FOR66c2l0Ep0QsoEHLdlS4hVCFdCH3EXh3YZ1SCO4+5cLwFV2c9iV8Q8xWSvVGP0OjJbGN8VPgY4aRvgJ8Rk0HUMaEFRJCqEN25ZOgoSZG7oK1'
    . 'eQokdcqYsckMTNAlIV5SG7csmeTbJdcdCpPa8EE2Rc7+g2zLqurcKlbLfzG35IKm4jooVc12NoQ3Q7iRFnWO6Ordz82tlxqe2T3E9SkjmPdFfRjSfkH1dJai'
    . 'Uam45T/xoTJ4FwM65F8d+GdcgjuvuyBlGhlTLYYryh3A6cxf1C7/AIQrKEqInjRPBP8As+Dr3Y2hFXOXfg653R1buLP7XjUWS8yXmag2dGyP+SRMkkkTJJJs'
    . 'Spqi+O7DOuQR3n3dibVxMmJyRJJJJNsk2SSSSSST/m7evdh9pHXLvwdY7o693NXQns/shsYx2LjOIluGqahHaTqQom7xaxmfcYTvBzVkKaEmJlFRu9fQoSHg'
    . 'GNIbFUhXFZuchiTvGsMDEqaqchlVCmwnEq8xmUCalBKdEKSl8WSjvFQah2pIlO3Kr+FI0ts7sM65BFL5G+74UOlgwaYDSxoxKqSJIGsCQqJhuSBMlYTHjgkR'
    . 'YqJSJRJiRoh1aE1EskbJVtAWKj5dF3KUR1C78CErV3Q5F5u5jIrms07yIbLVTzX68chogdiEhooxA0UIOYJSRw0NHCdyEvBCUUViUpRsiC4dUpieiELqJ726'
    . 'spxBLVqSDVFBDUUCKSi4aO8S3MF7S8SSUDRzXZCmmBdiCBBrFs+r5PtY+EK9hmU0qwxjfhf33nPhRR0HGCFkyFeiZvFA4eBAkQg0RAkkOComsRogkdROCEJs'
    . 'bTE4uIsUZWNjQSO+5b6F8Xv4sQ0L6d+CZ7rnydGNVVx9fuxXDLg+6eDKlyyf1T/Bt+zwP3fg/G/A/Z+D8b8H734P3vwfnfg/O/B+d+D8b8H4/A/H4H4/A/H4'
    . 'H4/A/H4H6/A/D4H5fA/c/B+Z+D8z8H7n4PzPwfsfg/Y/B+J+Bey8H4n4F7rwL33gVV8JN/wRwmow5LzsN7pbEtMsOzzv71sR7wn4x8jAKKJk/sYFymfjHvc+'
    . 'nyNVHteD0TPRMn9TJfcJ/cJ/cJ/cJfcJfYJ/YJ/YJfYJmmadmt6v7PV/Z6n7PS/Z637PW/Z637PW/Z61eT1v2et+z0K8i+hXk9CvJ61eT0q8ly2KXdiehuQ5'
    . 'b5uXViUuEhhfCQ0OwV2XnhRXn0+imuuL9PQSfkaC3NJbmhuNLcaW40NxobjQ3H7M/Jn5M/Jn5M/Jn5M/Jn5M/Zn7M/Zn6M1txrbjU3GpuNTcam41NxqbjU3G'
    . 'puNTcam41NxqbjdihMlS/D9ohnEtY1Khjiy+/wAM1pesDZ4vzNXszX7M1+zNXszV7M1ezNXszV7M1ezNXszX7M1ezNXszV7M1ezNXszV7M1ezNfszX7M1ezN'
    . 'XszXbM1WzNdszVbM12zNdszUbM1mzNdszXbM12zNdszWbM1mzFVDOQzXOWP9fYSVQl1eb4JJGKqFntxZ7cee3NRuajc1G5qNx5zc1m5rNzWbms3NRuajc1G5'
    . 'rNzUbmo3NRuajc1G5qjUbmoNQao1RqDUGoNQao1RqjVGo3LwY3woIU+ak9U8Hqng9U8Hqng9E8Hong9E8Hong9U8Hong9U8Hong9E8Hong9M8Hong9M8HrF4'
    . 'PWLwesXg9IvB6ReD0C8HqF4PQI0WyNHsjT7I0+yNPsjT7I0+yNPsjT7I0+yNPsh3KF8WyTZJJJJP/nqX+af+OSSSSSbJskkX/XFkUngSqYwNEDpY1FqrcNDU'
    . 'CUi1FZD/AJZJ4JJJ45GyTEf/ACTyByn+o0/5zNP+czT/AJzNP+czS/nMmumj+sThkokQG0SmUVUNq8pBKmSkFJkhKpKJQi4o0JoYaYCeY3NxKxGVjw4llV/T'
    . 'S/nM0f5zNN+czS/nM0/5zFUaWvzP/KeCeCf8mYj4V/pP/DPBNk/4ppDvG/8AxMR2uxf/ACSTxL/Zf+S/+r//xAAqEQADAAIBBAIBBAMBAQEAAAAAAREhMRAg'
    . 'QVFhMHGBkaGx0UBQwfDh8f/aAAgBAgEBPxDqQhCExsfRYhuvhGh8Pqq/1SZ6EoRBISHtEMkoGMY+hHYp9a4S4pS8Xhr0N2634jbfDVdHvp3nyNwp/hVyxKa4'
    . 'SEhIoYWdxsbGxsZBKGz31rhc0peiHRRvqbuOYK9id5uC4o84J3C6Ry4J0bPMcIVdBclKUpeKiqCd6lx3HwuEhIQWKKDY2Xh42UwviS4vNKXhudLd65HTFKiz'
    . 'PcSPnsuNztGLDwJVwcPAnsUPLGwLRoao1k0sia4HlCTKGs5F4jXTEN6PLI70YCU6krhdCQkJCQnbLsbGy8I2GN5H8CVFA2UvVRu9DfbraI3saxIuBvpDPXPZ'
    . 'cIZgjt4SFQeBPwhKjTHnBpwSo8qCL8jbbI3lFE3LSpqlfYTM9+L1MbwI5JCQkJFUELC0NjY2UiN3PwryMIYbKUpS8t9FnwNUUPnBIQXHZzOiOIXEITobfGOI'
    . 'mT4UuhEtcoQkJDG4iILYw2XiGF8KQkNwdFKUpSl4b6L8bgVYlREneiYca4ev90ev90ev90PAlRPgaYFjWaJlQRCLZlkKXcY4cMNsGsfZUeoUtJ5/kaNe9LR9'
    . 'wYh6/wB0er90ev8AdHr/AHQw5EqJTlCEIS4FLWXdGxjZDC+N+BfhvRSlL8RVClSdOSS8dUPeWmX0NxME8aGJuz2Uw0p9HpRQcTZDxoKySq9ju4mnkT7CfQhx'
    . 'pvAzF+bzSl5SEpwuEIQiK8BsbGyBfibPml6qXm9FKXmlKXimOKilRgpSlL80+JJwkjBgwKCgqWWOFRLdGxtCEOu5UVFRUVfArHuLb2PcX5K8l+SvJXkoohGN'
    . '/JXkryV5PsX5KKK8lEIKlYmLLKKLKLLLLLLdol10RcCyWK8l+S/Jfkvyfc+x9j7H2PuX5E3k+59xN5IzJnyZ8mTJnyZ8lfkz5I/JnyR+SvPCEIQglTDpyhdx'
    . 'bwfghrYn8dLxGyiTIsjUZr54bTjUElX/AKNC2IaGHkSPK4T6GGo0WxGw8OMTtVFEfXRMxotsaJCTwZ0hj2aDZGPLqa+xaevwb2vPcejkx87xOM2hL5rworEy'
    . 'lXzKSsc/LYMaqoo+dDUNRcPJFpFw9R9L29IaQrLFEe74Rn8vs7Ee0jYv5x/J2R+X9DWf0EbSf7Ggr7Jai9DDE/xRZfnqovg08avlo3zCCRBJxjXQq9DHYQEN'
    . '5FCQXO1tctgh2SGnYQViXpQvY+dDQQoqE4CVq4SIuLy8XyFeKf8AwSKIiRqx8Thgd5WX6+/Amvk1+jjMiJxT8OKv+iZ2p+j139J0TKp2/wDM+rNC3oCafDTB'
    . 'pwxdLY8aPkbKQSJ0IS40CG72SJ7dEnSEy0XhFIUWfAZZJlceiMxrLXDEXvo1NBKZBuiZYQ9q9cPokh40qF5JA2Y/+jSm208eqKSk7wxxdjHMZSNJN371ldiU'
    . 's0rubcr1XfsRzJ98veHK/GuyFKip6QlKIoC9gln457aGJ1CY1SEJ3RH0PjXxsuWNd8ueWQQNBqNJD5XCRrEMWgWxWQtEjYMvFMYsjffnC40+SKKSMY8ZUlxw'
    . '9xKKI2HwzU0cbwaeRLYuhCcFaD6GSQtH3SKwNp0gSUnuX/QhNTa8CF3NPL8o1dfSZ3q/uL+zSS/f+jYH4QgtF9v+BZaUjT7riWFx3HxFDMnBFKXnXxsujT4p'
    . 'l8vhrhBr0hjtBK/4C7a/YnXgNnsvVRhDQIdkQaxF4svg/wCS8ISMfaYhsSJRcPfLNTR8KNBNrKGkGydmIkhamxP9rNJ/BTBr8S/pDybf2/8A6NaF+4rvZvlf'
    . 'yaV/QSNC4FtF5j040yyQbwUFtVmmWQ0QXOvjR0NUfgz10J3Yt7F3GJOkUP403PDO2QtAtqkq0ny19B/HF6nvo1NXUxcLSMcxrhKx/YxIs7GrF+BLqpS34Ixr'
    . '3G94LK9GA0SwM14aMT6dXGjiihAaqsSIaPcRJJaLwyj+N3sfdiS9xuIeAIuoZtZXDKBjm7cONDVV9D30amj4mk9m8hM12WQu6/j/APSE6XCXcJLP/f8AkOK7'
    . 'f2QrZehrVj08BUlgaGio1fDOYQlwY46dXGjmi1iGvVeb8jd5B40ZYMxcEy8UT8mRuCXPS99Gpo+CkGNFl2jKTERcovEToht+f/dsiU+4/wBf6GGTxlG28GpP'
    . '+jxbNKC1IbPY1OlX6sf3j39C6XjhTTiGCnCZl06uNHQsQ+113ovxv60JIpC6XpDH/R1s0PwLoFrh76NTR1yiRBoZbWHrIhw7jaTLGFCInYWoh8UY73OyG1pB'
    . '/kzT0mXXkhiipIxutCYosTkOnVxsuUr4l0WxolWKRW/fGo2Mvf6b8yGqj8neQ1RILl76NTR1bEpzBB8tCG3gSsYhNp9y6IzKE/kNjcNQD08nwPt8IsmL1xBG'
    . 'UUJj5XC6tAjZdGjRHzKklWKMc+jEsZXJMQhndJmz/COkbaZb03rhCCY5ci2gySrjNzzgSYGuhD30amrqXKIINHRr8JCFIah1epa0KI4yrGQ1jmskFoXwSO3C'
    . 'Ddgm/kSMMMa4T6tXGrlCGWRjLv2wJW4kYNMrE73VQjzDTUPuxa+JonlkIcCdpp7HirD4jFBk1jhQQb3n9Rj4XD30amjpYxRC4fMEiDmiKe2MSCJGq1gY1DHi'
    . '4AG7SPMZwdzL8QfhoaGheBifTo42XDEIY9QaE3rWf0I0DSwGKbWdybd4aNpvt17AQ1RtjUw7XkohYH2sUYJtHHyiJ76/QaINC4e+jU1cvhiEUQmMsdN3kuIt'
    . 'o/FGkQ5ZCQ0Nhge4YSQaMmnYcTGMY316ONlw+gyTTGGzImOGT8mRSvxwanP2ISiMkWNaLk6NBVMiulLijG8sY2JFrm8ElWN0ntNfyISopgW2T/XA+maLYGsc'
    . 'vfRqauWLlcJiZRkGEGMmYQT1sZRjmIVkY+owLeRIF4jBBqoyT8kMJ8MfJi6NXGjlCfEJ8jiGxnsaSihs2swNDZQt+5DE8i6Q50hiWR5EktcXil4oMk7iR0wO'
    . 'j63xmOrt69cez0/12v3EUwJ5g+e/Roauh4E08ofC4pRsfBiFXkWsEWCvI4CCEmRriZOozAU+EiSJRCYmNjY88MWujRxtyxhMeKx5GHKS7nla2Kd8MdmsCrCE'
    . 'sCthASLXN4vROGacvA3RySM24cfZW+HjTPQzf6dhCxlD/AFpWHvo0NXQ1SiPmwt6GyEvCFrGPkexC2BN2J/IwhuS4ZhoSVDnA8DEl+RCY2NmT4Yh86ONuiQb'
    . 'jJcHsk2jIXcKaiRaHw3zfhhkmhgUx2HkeKF4/o0w9szV19v/AIhiEKl4X8C5bY0JY6NTV0oQbixI9cTobLEJ2o9sk0iCQ0bYwfihmDFoQ8pz/A2okY1o3gmV'
    . 'yYsVMiIo2NiRdD50caOmeBMsg3y2XpaITuV8FwxDLxqH8YC7Q0JOpRNa6Kyi/kf3xwuIfvujQ1dSUjG6FzPC5z0Y1j5ISkGYc/wblF9v+qPaF9K/0bSf7GmR'
    . '/ef5MEpfjhbo/n9jgmNCzEOM2Zr4fLYlzwxNBpnh86BGy62xeBujYz7LdC0G0HbSMrUFpMI0s9NKMOysOIO1IYpaI8waCvju7T6GdajohYKJ8fvujQ0fEuEI'
    . 'OasWCzwVS4okkQg0PhBWhtk/n+CeRvsaQ54xNp1C/CRcS8ISsbb1aBGjryPJf/eXuoJbUPZIwBpBL3J0tlLwuU3XkQTOy4omMs8EI4XQj98PnQ1fGhR7Vjni'
    . 'MYEDFezTEJFn2bpPxn+DVW/x/Z/cGb0l9L+zZH8fwPY1EIJSNGUWhYZLDE7nhosseEtCEnVo41ddh7JNodEN1ktfBTwIySl+Tvl+j+5DngZWhmkYi+xSjfYT'
    . 'yKBkxGQnCQj98PnQ1fEhRjVjGglIhsGKpCRCciKKKC4ENFGY7jw1VRPBaRdejjV1ofDyGPo2eYa9oNGqxt2DdpwalUs+xXAhxIh4HZrQmUomInCeQTh8I/eD'
    . '50NHxO9hrYFJEUasiyEqPpRcDaWxq7ieh+KHjsaxbNxbFaQkL4dHGj4FVaa9jZONHoNIfyJ6r/Ybdj+Rv7jbeyEJw/DrheCcVG74L2dwtNOPhCEQnL2ILgPn'
    . 'Q0fFsBCRcwbXkW9uwpiTu41dx9hD7CO2X7Fdv9yu7J7ZiT0h44Q22r4S+LRxo+FJUTfqbBkITr8ZdxD2iD47/Ax8hPJ6CpiDNsfYhCIQaGhISF/UHzoaOW0i'
    . 'CCCCCCCSRqJE6mQGD3MMUaPIogDVdiH7lO465qhNFRBBBBBJJAnzo41dHuPce49x7j3HuPcew9hHk9hPknyT5J8lBtdaDvafoOLpnrPCEtBt7M8M9LPDGZpZ'
    . 'PcPYF5wvGesQ2iCCCxvsfQaOK4QvISERBBBBBBBB6j1EeCfBHgjwR4I8EeCPBBERERBCcQhBJJHoU40CNXCEomBeAnwT4J8E+CfB6j1HqIIII8E+CPB6D0Ee'
    . 'CCPB6D1EkERCcQhEQMML8rI1oxBY3SaB4uBLijJdaafRf8FtLfCaMPRp3jVxo4SyMS4gxe+jCZITTVXzNzYneKJ3mwvcTvWgh6EEiY+dDQLWicNFBcNVy0b2'
    . 'FgRH4nZY9jwqglKCRLAq1SCG0ilssZtRp24tjBAaMVyQ+Dex9jRGsqZENDRxuuNOKDEb0OeInO5Rk+G8w0rG1aTOHYY0E/ch7RmQQbUw0JEyiwMZYMMDrKHl'
    . 'CkwWTyS2CWNiRwe2bsMdJmwIILEN86Gg0cPA3WQSGnLVi4I4IFlSUizAvLg0FA8jIQasgaaKQmeWRxgJfcjyewVwWjUI3XQWIab0Noq7jGrIJ8EPhA0EokWh'
    . 'HRIrskUQ8MG+wk7iyJcisgNXklZEbyyCDYw9x7OBpgNEVYtIhiC4HzoaB6cJgX+i7mhqEaOmcn2Chz6EJF/nvQgsQ+dDQPTmIiIv8mfBoauNl1UX+hehITA+'
    . 'dDUYtMT6kzyhM1Uj0iwNo0L0GGm0Rgc9xY0TwkNkqy6pUqGql7mUGpmRrwa0i0miVsZg0J+6E73gbN4LpT0NiwjRxuuuSuRrFTQnOC3MWNE/sUnWjaIpS8Bq'
    . 'voTIohtBsnoibob2UwtzsMsHK2XKJtCdSlkokbHEXkYkQoFqzFlctEIQfOhoLLgT6U2tD8h7i3chh5E6sF5C8LyKh4w2DHNSMKYRZS0xMsie3I2Z4xSjZ5bL'
    . 'tE6WD3Dbe+aLL4SrOHw4/c6YKNCdOo9gxZ7jZqMTaM9gvIN2KJllCew6vsTrTPYdiik8jRY0LxMDbe+ErTK8jlENGmxvbTJ1jGprD2HavO3wx81EY64rkqbQ'
    . 'n8F+C/B9S/Bfg+p9T6l+D6l+D6Fcl+ABS8UpSlMldxIbgx0+KqO3BNJ4Z+RH1I8H1I8H0PofQ+h9D6H0PofQ+h9D6n1PqfU+h9D6H0PofQ+hXgrwfQ+p9CvB'
    . 'XgrwJN7EoayLL4nELvuGETgkkkgjhPT0fJgSsrKzJGRmSMjIyMjKMLoZl4Avi1MKo5CCCCSSSSCCCOFRBSCCCCCCCD04UJdEIQhBkIQiIQhCEIT4Z/htHtHr'
    . 'PQeg9B6D1HqPUeo9RPg9R6CfBJJJBBBBEQQQREEREREEERBBER46oTiD6X/qmi/wE+CdUIQhCcQhCDdD6p/g4IRSDi4o1iiootXhZ5eNlFkeOHumCv8AFhCE'
    . '4hCEIQhOEQSKYXE5b+dp9mR+SvJ7D2E8hJ9xrAo4U+BgJt4Yk8pFdgk8B1M0g2eBLsIGLJaHsEwj7j8BRsztCPiPyR+SPyR+SPyR+SPz8U4nMIQhOZxOUJF8'
    . 'LmcN2+OE/wAGCxzPjabFgX+LOJxCEIQhOJwjtrmcNz/fz4pxOJ0vFyv8kxf7r//EACkQAQACAQIEBgMBAQEAAAAAAAEAESExQRBRYXEggZGhsfDB0fHhMED/'
    . '2gAIAQEAAT8QvgeLWVw1gcAgQKgZhUApaA1WXsSlquDur8sJjh7LKeY/BtF2ii+K+BCAbtBleREalDA5HCptCGsMwOcu/RwPERhnx+XDaVxfBV8KhwfDca41'
    . 'KmnguvCYhx0mY+J8N8/FX/S5V8LlcLvhU7cb6caEL58iZA/A7cCEG0CBAglktm3cYb9/16zGBsGwcosUdRRSlMYsYxlSokC2gVmN+gZYCg9Ld4t+JKzGECEE'
    . 'DMInBVAbypvQrbBvn5YyvB0aXz6ch58S45nTwXwOsIdZR3nP4nDfiQhMK1+HE6eF8VRlIW4ObG6Y+rRDROdM76h/wrin/AeFzWef/n34P/M/41KqbR5SuD7e'
    . 'M4ax6dk3YAUA5CBAxAlbcAQ8CBVuNO7l+4lBsvycCiNFmLgWIsWMXjU9sHX/ACGNHKN+7N/Fc18O0CBA58TzU9A5vIlKqTJjHTkRGzkN/Ls5b6xZcuXLl8b4'
    . 'XCEBll0HNiqVKravAxL4GvDQuOz6f9alMpar84ftKD96tc7JfB5xZzZSq95rJ2wvsRCzhhHbMbDkzV6Re6r8ngJfgvjV+Kz/AAQ8ns/+W+OOnrMOiep4a8Rw'
    . 'T/0CAKsy7Xsk7sIEISoPCBwtjPKTFTjxul7PAt1eA4ooosYypUwU5zv25xFin1P1PN8OnF8F8Nq4EOGkl1dP2ekweGqNa3Xl8S9Z5P8Az8plLl5ly+Lx3hmE'
    . 'peWurMloMDpNPBdkOGKm+vF4aeHTiBktsTYJjCL0LWvoY7wOB0k3QMcW4F6wRuO1M1qezsI1cHhXE1DI9Yxa6543x1mnCrvs/ERdRiHJWssA+Gaa7AYIf8tP'
    . '+qRc0DoKadyDUjvbBHZiFPFjhXG/+WvgqPB4B4croaxQGjfm9+AQIECJAg4AeXDeAqgN2UkI2O3SJu4HUjC1FFFF4MqCVArGGkfR+4vcm7wGa+C4a+Mhw0lx'
    . 'uwdPw8jrK5PvkO6wGYbgpfXkciLwvrLly5fg6cCGJSV+uXiDPBAV0IiV1fDcOO3gbwSlnCW2Wx5wB004OmnAqYgjjRWMUnow5bXvIeo9OO8rid39EQaHbhXE'
    . 'FxUYs1IIjySLLF9n4mUmOJ2/DXgCwZKWpBYPV08OukBF8iYnFa2A8rjoCI0iaMu4Z0zNfFj9nCZzjiuBweFSq8Nc5ppPLila8L/5ErhrNJoihtuf8l3WCjQN'
    . 'uIVAgQIEOidCZp0pfUrWV0ho5oiBRtXd4G1FGGFixYvCp+yg7QhN5W/c8DjU08G/HMOFcDTgjAUaAMsNBGzqO7m9IICPeiH3aOa0rp1Of4G0uXL4XLl9ZcuW'
    . 'zfh5wmNasD8z54hCEMTeYxoe/DTieG+BmKmO2hIGtmKdo+xVDbvVzecCjW7HaZNZXRYmP9QA82IIFqb0LQLSlTp5hEiMbPsgYDcKgQSrmKtLmZO6DnKLL8/D'
    . 'a60gH0PBVVe+TrAeKKV+ZyVebaXljTMDBc3A7O1w0Fga0aJm9agJVhmraB0SnzhImLDtZXgWKf2UEGQNdEplYVOgemhyEma6reBYDK6BESzlr0hbYgRZqL0A'
    . 'WUI0UDutV5GCJLA2s2lYHJAALDVUW4BFCBIuhlDNaAxEwKE9SJdw+5h8g2OMh3G+cqvBcX19kuD7XlVdiLUHx2x0WGRtHQuFpAup0sjO0WIAR5sPrRBFdSY5'
    . 'M1hboAxW1Xaa0woql0LFrC7D6QqVNELsC1y7Ex85ENhbTzSXeTDBqa6SsvKhvQLb3UPOVxDVQ7SouoY6S3e6mTINqKPOaeHz43wIcQoAVdAh6Hk7fsxy3nhU'
    . 'qBAgQQIL4lnlcsmT0oRLLgDQOUsiqLrFFqLGFuM3lXCaa9P3fqZPHxO8eN+ImviqFSijDVaECs2mXq9uRFp8RebyDdjoCxYPu82LLly5fG4TbwEsTQaxX8g5'
    . 'HLxDhjDV8VcDg8TEy9wuiF7uh6JK12tDW9T6ehCoITDYPM8hB3zB5wDKPIl9YA0ju9ipe+bNvqVElHvkX4gZhYut60g8CiMHlfu5lUO41rzeV3gQQLmSipq6'
    . 'EgNizE7eDVf61D2CExAQpWboB7sEaapMGA0LbdY5NxbtIW+8XctrWe+qtXpHcmVW1fN6oDAoVOt7m9iNE2l1UqQeCZm9sH1gzyhrQ0yL2BI4xJjomQ00Cmnh'
    . 'mthqSwRZcgAGUVE3ytNR7SjVyIYwWnSiyAHV0NgAaAt3IJYu6Bp9L9ZQN6Ypi1HLVM4reHrw02u+DCYFBsA275iVQpSEYKMoa0cpVULqmWMGVSU6YzBC0kZo'
    . '16ki5BEWVnDGPs0yhYx1itZzrQu3zDWUQ6G5S/DVtM6DrM6ZSAaiJKIYdAa/ECONHReDmlcc6iToQh3VNBtmWNb9GMsQghblWqA1Vi2FSyuQH4l3ElwfQ0RE'
    . 'yS0AL2GXk3lsSQdQszLnLbpLgNrS3rKsDGAUCjHBdXK1yIl0XAtLS9iJEThlKhebn0gPTAtvTyBfKXMDBkD1mfdN5PfePws1eK/BrxoRb8d4HWa1/TpxqECB'
    . 'AggQSzjoHVeU0G6wdoYutuurM3GAixhYsuVmFntm+UzEzv8Apy78df8AkeDbjvGrfqG978oCEGgGCD3adH2eR1lugDGiekvxXwuXLuDxC8Evn7J58K4HG6iB'
    . 'boRGrV8Xl4V4WS3jSY3yTOLHylwhhqBbN20ZL0gTi5dBoGaDoEcAVu6emPZNsn1L2CNVIdma5LiE9WJTHCfCWPV6Vc6GnQgEQCja9hG9TZCjsX5qJvFuW1QS'
    . '6Ohp5eHD6OkPYOOTNlOdW/EVchZrZRNReUGLimYW3RvE85S1UV54a94N1zGiXVMdnW89D3mIS5dSUItayhCtiCFnqpUy9THuF5oNavzLi9O57ZLpZgN76Rvs'
    . 'gHlXdtb4IyKVVuHyAhtyBMiUTKCZ6Mz6wHfZxFGYAn5I4hQohW7as9MnpCVSQr3R7DhGIXWm9J+X8lA92Xmpe00gqB1xUfgJbul9ha31tAZvUgbowvUTX3I1'
    . 'bXMD8RFKABaroTUVZwjv3iy1ur+mA9BBHtDac6wcKvSmnqS9Qm4ae0UpleRDkwYJtJ1VPxCwroIHYIqEQoFiOySlOI7zEBbNQhQiixNxJRzUlfNoXEvgg5sU'
    . 'vdUdmLcPDVR0g8DhiWA1W0oHRu7vfiQOAggQIOJVRSyNAbyjRCw2NotbWPFCxRYsvglGHVZgN5e/U8W5X/AeBx8pc0lQs5roSp80NO3KBcApDbWnV+kcu+qy'
    . '+Fy+UuX4bl5lwhKm46uXThpwIOeAbyrlijQ08NcceFgwJntbQBzWJFwrjOQ0LdY5G8QADSLeOcqQBzX4POolN1am9dnzhfBZRR3Pyj51ytHmmUmj6Qme7MWw'
    . 'QU2XYfTYF9r7yq78l1CyHUsN4Z8Iv6WkPYhKiklsw3AU9LhG+gyPZ5IxRdSYzbQm+SyyMgJEDnIQDvmO7oCtqbU3TqwEKUrEqjpZPKJUcwDKAu2CKzEHBYUa'
    . 'AaEEFZh0avpfpEBVrs77DaPK5V5Rd7C0YYYUWidWbOhAcMnV1Nn56RrpmFg1BdURrQ1loDM3eKcwC/LSnQl1730hWqFqEe9h6n0l9o9UAG5qPRiLDTq4ZRPM'
    . 'InkDQfoVX38kKzO2Gaq137R3cBV1xjndL5wKmAEryC84QUSzA6qgd3Q66wY992UWr5AdmK22CD1IbZsK2bI9SC1SVY6UMipTpYwu85Qr6RHdsa6JWaBy6rEL'
    . 'wqBIibwoTeCx5Iyqm3F34mr2xgcnaOl1DiqIEaGyc0uKyeb+uMnswkOoNEoYust7wYA5KpHNwJK1lEewjB1B71/EQYYMm1FLDtUFU1gOSZE5DdTUL/rtKwiV'
    . 'Qj2C61LnPVM7ujKzoGoHsUtdUKLdW4v96AdaDJblGy4yUihKc6BfmxSBbAA0DQNg4V4N+D4GdsOrz6EKAFDQ4VfDylQIECBBBmCHpLMQyzWn5uh++ktgC18I'
    . 'Awtxi8L7YdBr2fuaHQ0NA8bx38B4dWjLyiIwnI5e/KAhBoECQLXQmAGg7fyPX0iKq2uVYsuXLqacbjFlx4E0lK7y06dZvzl+CoaypTh58d/Bf/B/IP2j8Vd+'
    . 'UAIU3HwW3TfHL8RkjseVhk8g6usVktq1dV5vOJC46cJNABqsIVoKweYXpa8yUClbm9gXvMm5Cl2VllKF5aLdJGK25siPKAYREpEsSVrH/S4HoYOlQjxdfT0n'
    . 'sOIoxFH0Sgu53q1Nr0gANl4z3oSOSwLy7tYsG1JTtYTXFOQmxvHLec85nhyfLKB0eY5E5LK5SUZum+9onnNoHkkM0Ja6DquIhDjf9KaOS73qDZLVQynK1Iyd'
    . 'rj4VnqZsabWF52ZjI5E2UVNRq9BrrETSUSX2NmzzEsTkyu+AJfcpjlZs3IgZrRyPUmuVpM+VrfSNWY2T9dcm6ymA3isqSq2qAYIKtYO7iFyBO1g4HQtmr7Ks'
    . 'A0WwMBLYFy8bpK1Fzzdy0lxTTp/ky8m6H1VcUFAKGgbq6HWbOxqVV8wWDuqyrdFsGpbJbcbjNXFjlUcDZxRnTIKbMNZuZK2bZXCbiZLyGuy6DtnOerm1WMtl'
    . '4lMQj27MdH0XRvGYIwypbFDLqrVroyAMQrQyBxugXbQL30EaqYRNXNpcj03xU3cBgdyMWYRotxuRDw+cPAcHgwlSrnOnWL0oAMAaE24mIFwxAgXBmBCBmGZJ'
    . 'bump8oVs6fW380u34XUmxFFzFjLlmFufyvSJ7i9pr/zeF8Thkg6iDYdzWKUQmu0D/ekYtz6r7vTpLi3GLly5cvMuXLly5fAimoBtzYpF1ZcviQhKuNXtwfFm'
    . 'VxvwbiYyItPNBvygi/WxJYHkwaRxcgPOdJ2EqnEqBmHDApYyj6mw7A84qxLiDk2wikTciDFctI6m9aOy7xmkL2tTcsrFC0sdNpzGabzKWt9dcFYzwrh638UD'
    . '0DwVHOtPcgVoB2KlZ41wWu1oRHomkPBxRSHvG3J6h75LUxKNIU6x8JGWPB819druKEncur5ANiXLl3hpOpOj6zPS51VGW+rKqCERRMyuO5B+iz2PAAUEbEap'
    . 'hlqKaDYCepY/GBhFXlOg5Ee2ZeZYQvnNVsxgdM+zimaiiCKhjmYUci6OY3eaxBtS6rCHcToX2k3JUSu4YAGgc43zMMoAFBzQavFrLUwIgZR2WmqsDenchBBb'
    . 'd0aq7jomlY0iwPLCgNAMBsHCptNISvBXB408PbY+tJr/AJK47wIQQIHAHAsZVMJZMHP+pmOhzX1zwFM0XAxeDpKVQunyP6ihVWVd/DXF4sXiHF2hc3B8toMC'
    . 'Waylh9A6wAsOgvrnLlxZcGXLlwZcvwksC1QaxFegaHLxbwiDe+xFVV147cLlcarx6aS3z2AodVjbemOkBhk/wEFgmgrpBZcWSEUhBa5vkRDw3AtMG1tVrNM4'
    . 'Uxq66Kmu5BC3TRDyWdaYjEzBLVV1XwPW3/BPYf8AGuF8XhUzL4VK8Tw0m/C+DwJcuJLINkWcK8Ov/FPBjHjY5xtbZpwqZlQIECBCBBfELzbzB0IkA0Y5cpqC'
    . 'l1y6cSUWLFmnADgXofJ6xqIqtq7xPBcuPhupniQFaNZdl+RACgDkQYVACrtNPfOdjmxgpG1crwXLly5cuDN8y+Fy5cvgY123ljGjTh2hw2hwsC3+xVW8Hnxv'
    . 'w34b8WiIkGP7u252OF3dNGKPEckjw55x6IzulpS5gSHncLeoieJ/RbQ9g4+UqV4ql8O0qFIRiRBT031qGRxLxD1UqsdyUy8uRooe8t9rbgTTGNYFZkcBFnSp'
    . 'VBeppM4GQGhpLMay+IKbHVSrB0Uss6ymPC0D9SWVZsWhcuEqWrRly7mDfFmgvUxrFdSVEV8KzkRolemALyuC9A3cEJgyV1oFC2W2by1EQhAXkVd+QRrxnC5f'
    . '/C+j6DnHPGpUCBK4GkIIMw4Apic8hKCyoJWPkvr5PKMPAKLFi8AOBZj8u8Sqqq5b4P8AwuPgrg2WD3hOFQhCiiDVfxzgLk9efd+pdRZfC5fgGXLgy+HfgM0B'
    . '/qXwuX4MUrFavTwEeFSuJ4NZXhWMlJM9jMfjQD0wa8zd0ItCJgArA20ACJNwrLSOpmk0SZ/bWyiJ3U2bV1iXRhaWw7tEw/h2gFS8yugeMbu8x7ErgLjF0Vat'
    . '6ELRZW4GYTmLNJgaQvkA7kD+RiCHVBoUdSLUsZjdlGttHygT4Qq/SqW3C6R5l8W3KBcUoKUSmgaKQyVY0wJDi6QSwXkbxyj2K5h3sITnwBo3i2rQtciLBsh6'
    . 'hXelBSxFuLwgwpcBaorVljB/3gWoxKgE0uDTfeI4bpGGBASKVNwtPxdQB5sxf6t0wzb3GDVKACmehrPJEiFVoHUHcR85QFdprBBphocKyfEGuBoVVR5zJtqR'
    . 'oVrC7wat3Cynkk62bSTQReMJiYAEw6snKVLGWFe7YC7GWprQAuGkb1xUqxrswwdlVbqjVBUNRBSCLnKBMCA2l2cnJKrVArUDlnOuecKQBRfpWLArOprcq/QR'
    . 'b+gj+KR/NIf80j+CQN+ohD9JA5mrCCl3OMTbjmHAuSaHOLfiISoaQIEHAENFl1XQc2EywZXdc2ElkYPPZ+4jUtW15vAUWKMYwKjK0OXVikpa5V46+F4sXjdS'
    . '524Zha1MM9lt3ZZm00NjtLly5cuXLl3POXwvgS5fAmmafMPHp2j5HB4s18C8DhpHxacoabGnROUvz8Uq7WKp2YG7VQh5LrflM1eSJShnl1m/QSng2VyFj1dD'
    . 'M2OcxaVg2AUHnqwGJUwfNWCGEFtjZd22+8wc5S8eNOLzJhUK3ahoErjRyPSU5HpKOR6SjkekxyPSY5HpK5D04NvOO+8EVLQHgJqGsA6X57T38HnBGr/SmKs1'
    . 'RVvOK3XVeFSlyFvmqW9rsPOy+NF1mNyKWaKW/MeszndLbB54ecGBNB5FVVrBoDGe2/fpY7koogVmQBVumhR3i4F7QlEtvby4xqx2sGiF67q8oACuhsFU2UXR'
    . 'lyJfSJHLsUqboadGLSNmBYZ2bctS5OqKxTQv0LhMnbFlQWb0ATYHLiucGfxoDfVcxHrC8ThEBQqVfWPwrSsNWjZQAcpUutKd0096jELUaDDQ8lvzj77aqk6u'
    . 'uxZHznSDUVhKFWdYxFAhDuC8WpQM1BjTZQNfppn3TTmwo7MvVQlBLUm9FKOozBKbqtKNdmBUxuHpKOR6RDk9Jjkeko5HpKOR6Sjkeko5HpKOR6QDYPSVKlSp'
    . 'U1+h7y/aXDiQ4ECBAgEEEsqaE1ernmJZQasC9vC6u7NEYWLFmLFJcWlf07Rma1ysIxjOniWXni4hCXwDCkA1WU3YG+5/UuLmLNZcGXLzLl8LxBnlLmZfG3Bp'
    . '4K4mJrvFfbjXhvxX4q4mJbmxg3ZQVNmHTPKY1tpn3NS/W6yg9qj/AK14whLlS0mUu6XIEaUNLlg4oYVmzQLM0a7xYS5dhxXdm6HwmSOcWtWf4YecDgaT0E5e'
    . '7KgVCkvLc4lys7wxHyPqPkLN2dISYzRBdU7rdivOWzXAFEDYnnCZhl8boUba1dQyR0Pjk1uRWItA1C1XVesS9YxNCCNOjA64umTQLUN1bUVwhC1LavnNZUqV'
    . 'KlQIHGpVSmBKlS30NWaAAUcQgSpUCBiBAgXAgQYg68KA3lOV/BHSLRLkex83hcIsWLHPA78o5sbva+B4MvixZcuX4iM5eRNYaaBoS5fG+Fy5fC5cPDU2luDT'
    . 'iQ8FRzjhp4K/46ca8FcNPHtK/wCFf8tJ5eA/56yvHUrjXA4VwqVK4VAjAcFSuBVogBQYlQIECVA4AhAQIEEERAKrQG8G2iWXLoSreXgvWWan6r5y0mEeIsdJ'
    . 'QayxuA0ORweDHwvB8e3C5cWXUvgeAONcDw2Y28IcKlR8NR14ecvrw8/DiV2lSjmSiY4YnnNozTjUqVwqVKesqVe3BTylXLdZTylpbky3WW5MtyZXRluTK58N'
    . '5VeCung241MeCu0rrK6yu0rrK7SiVPOY5zzJ5zHSUdJjpMcz1gXuTuJ3EoNz1gFanrK7esrqeso5nrO49Z3HrKcz1hFWesBzPWU5nrKOZ6wDmeso5nrAOZ6w'
    . '6j1lOZ6w6j1h1HrKcz1h2esHU9YHU9Z2GCcNvZ+4DS4OyJhbSnQ3ZbeWPKeSVGXzSaNSLSsdOvWX1I53JXaJ2j3jK6yu0qVKlpSa1PR4s2l8bl5i8Lg9xUAt'
    . 'WJEmaL9O0CO5UvQ/cz4/O94fsvzD7b8wrz9neP0n5h9p+Z9r+5Vp9vefWfufSfuIn437iv1fMaPo950vt3nR+3eHL+neHK+veA/T8z+C/cafw/3Pqv3H6r8z'
    . 'L9PvDlSriodJVf4Q/mSj+khT9RGAVwCIV/Q9oFt6H6nQ9H9Q5Ho/qH839Svf0f1K/wBP9T+R/U/gf1EP1f1P5X9Q/wAT+oh+j+o/5P8AU/xP9QL9f9Q/yn6n'
    . '8j+oL9X9T/Hf1P4P9T7f9Sn6fiXfT8T7n9T7n9RHT6e0D+v4n1v6jpff5R+v/E+z/Uq+n4n3v6j9h+I/Y/iW/b8Q+p/EB+n4noYoPmXJ06UP8igZb/4sZq1I'
    . 'UnCoy+FSpU1nArumCBeJnKrov8EtDBuU+Qim4G1iMX2/WV/Z959x/M+k/mH2X5iX0/eUfV94fTfmVfu/ef2p/vTTD/Bn+LJwBgqiu1PD+r7QL6vtAtvp6Tpf'
    . 'T0nS+3pOl9vSfT+uVff8T7P1w5319Ibf1+kfs72hKGeIJAo0mKpiv9SMWPTRX+pAf0Yf8bHK9FH8bFH6sU8G2rhUuB7SHmIzD9oQvq+8lpVUIkVXAmlQgdaJ'
    . 'XnDHDgsxXxxyxlgPAAL4hCKUCxm+KIH1hEXOUvVzVY++10Dp5kFKshoPNaJ2m3hvwWvzKaO6vKERVYuetciYyJLYducQba3qPIirVPdmeczL6y4LHSX1ly4r'
    . 'POX4LlvOXM8/AMvjnhcvhfCuFy+FSvExeF443fC+J4fPw3xeG8EPTBsfLSPkODW9zaAjYfum50iO0OS80eEjKS0phjbkOfolsT6DnlBr9GaJsBBuecQmdd2h'
    . 'BlEqUSuGOOOOONy5d+EhKlSuFcKlQlwlw4XF8VcGXmXL43Ll8FjwuXLeG3CuCcO6LC00iMPXtNo3UDqIY9jL60Ey+a2Tl6zeSglHIeQ3PFvwY0cDVXaU9WMb'
    . '8nYiXlVrn9efAWEvgC7SoEq4lcH/AI5m3AJXCpmVKgSpUDwMq9mVLsd2f4QAAXJfVqVbB6N9C5to8vwEItDlBeQJyQtpPZ0ZtE4VwwcH/jcz/wALCbx4XwvH'
    . 'rW8/qV1H7K7O8Wg4zZOA8AwAweLNj1Y6MzE4on/Pg/LGx88DBL414a4l8KlQJUqBKlQIECVKicFSpUqd/wDhUrjXFJUp4pEjwY8HHg34BKlSr0j2esfL1h2h'
    . 'FKtg8hvssnvBCzyWKx+6MdMpySeDbiYN0rc/6LiXdSU13X49Zc14aTOhtYmVa3Z8/wBJVmJs294c0XL/AAgVPeT7xGDHXcC9ND1i7BqmSJ/zqBKlSpUqVKlc'
    . 'AvQZXNDziYXOn4AgFN0B60g1mb5J5WY9a89/xKlLetPONGKbP3E2Mtn9cJCq9f4dFSu/dXsVEW+sI/dlehuQPxPZab9sxYFCvkjMZZxLA5vsakRSJUTxY/4X'
    . '/wAGa+IYiYAS6r0/UPGB8jo+Z8cLgnlCIJW296HkfMaesnePyTjsf8jhUDjXCpUqBA4CCkODbgSVKlcSpXhrwVKlSmVK4MTg8duCSuNcQgQiq/IGV+r5tQpW'
    . 'f5DE6Rw/ShFDvMviNRsb5uq/DL0Sqzeh0ejHMCX1iENWO9k8n5gMxankvmj08F9JcMwqXKLzrB8MUXaidXL88Klw8a7DdehAQiGcyvwdIptbYZlcFTABg6E8'
    . 'h59HpL7WzuDZHcY42jL8YZhFVKlTslC1YvIY0F3pTetQsVWyJ6pzZ9fTytCnN2j2Y6Ndu80CWS4bFeozGBzYd5FMOV+m8q2IZDvceVIAq43WvVs6YIJ7E9wm'
    . 'Yp1YqoZhJvpBZdaXvFbXc3ggKqBIjcyPqQ1vyK2vf+GXeDngX3JHBwB0JoHqcmVHjXirwaf8njrKhGu8s76nxBXLQuma/M3hCc0c8xBpXkdCoRUVZV3d+O80'
    . '41KlcKhpKlSoErgqEEEEEHB08DCRxriffDORD7K5n6JkmiF5geS/E9sknzKvk9olbcSaw4VKlSpUSVGMYxZcvguYuJvKlSpUqBfAKCEMwdj3eRELVjK4XUPn'
    . '1JYdSVvqyOVNzzbPlGLAcp3yJXuEC8YS8htfJHhbNeBrBX0M4ltv/BCEwACJvt/kxtqwyJrLqAOhy5wSFoXvDk8zadEbFmPjfJsfMZLRopuo1rlrBWWh3Ka/'
    . 'cTzgj4qgTk6we8QRKgk/LjXMPVnVRyuPweA7u9qA7GW1D0870FGX+HnS0icLdc+VEQ9sAXmLGxV2hPQTV+fsLwKu8MrNDqeU9l4/c3UeQD4lIWrNs0nnG+KW'
    . 'Ms9G9pTKiokUdOr0IqlhXoAfiOUQb3gZgE8IGOTzVT2gXVV+mK+jkiHWQbNYOiU+fBJXGvBVcargnOa+I8O3G5S1j8QffzI68Df2MxtHkPbNTNfAcDThUCVA'
    . 'gQOA4FSuAgwhBwTj+c86Y7nQlQze2+i/xB1U/wBHAeq3Ig9ojVfPK9PWytj1UPqjy+QJc57dK9Saq93RXk3Brb2vELwF3FPmzHRLs3y8dcWMWLFixZd8L4BK'
    . 'lcFSuA8xkox9Re0TJweBHg+gDmuxDyGrL7Dz6R3Z06BiUq7e9lfdyMq+5mfY8seO08oLc+65+FEIhb8oZYvZymr9zKSZsoKs5qsM1Ce7ZJzj+m20HfLdq3Nb'
    . 'hw6wnevTkbQNN4HlQ5c3YljcipZWjgmIpr2OTwkCLQC2MF4dJTRiLBulKu0Yf1DdHmcrRe0IBhgdvWuUpgKXWovVY2XkeB0CAhB2z+hEDG6I/MSvzcDDmlJt'
    . 'bDRuClNK4Y4HgDsQRLyPdnuUjNinMV8yvxu58RyVTrvzMl29IFTdCz3GKvDgxpaYeQ+IqDs9Y+QN+a39uCuFeCuFeA7htBhd2AMYgKoVmuGvgC0C7iKhSR14'
    . 'EeGmnBein2HMjrw+o5z274x146yuFcQlSoEC4EqBAlSoECEHAGUywwhLQBasDUmlVB1bPeaAQgo8+b1YosuXGGGGnBpihsaeZG1JKRIecuFTyR68Qln2T4lw'
    . '+TEhbvlO/C6ly4sXMYYYYSZcQim6LT6Q6j7hAPhOqR6YxDla6GHrMSiLKGnVxUohTot+bcgQ8AGFw1wJb2exNWViJKiKPQhzekLEZ7mVy7S4kmvQE+6Sl1mc'
    . '526vyD6xn2nOfQ8sfCaz7Ln40LmtDzom8uPxfnfdBuMwqKDtq+VswWui+cvfLaHavy7S2A8l0ofneWmEEzVz8cGHCpkndgNCusWNRLl/hN5lXtr5Q6w3Tpnn'
    . 'qPQ6y6byahNVhgBMhl9OR0iNEUuo+sdN+8IXmO0awvMIn0Zoo+3A/aU1Wc1Zr28wXCiho6YnvLqEUVxx1wAmZMdmPZi1NNZ2YW8KoaSW92QlSvBXBzHjaqII'
    . 'x5Q26asJS6XyH71lcWGWgthgyGjs/cOEYVpryX4c8faoPr5k34Z/YzPbvjHXgEquAQ8JCBAlSoEqUQIcARftDKKkTLsDmuxDWh5THSdu+sba5jDDDLwrL1+F'
    . 'VZazqxO1eJ2XJ5TI176/bV5pV1TUeSGODOUWLBurLiIDO69ziGd8UaeSIbMYbI8rS6mNhSX2RTYZQxvYwuLjLFIE6ciYUrZYd4FcNg2/FBWqtkPTOxF1KNWf'
    . 'cTaPBZTa8vswiSoEsHM1BAUBOwg4FtW6BuwNTuEdmldJTbTI6PMiMlUB89pSShDvvQ6SvZoGr5EppDAuDyP3FWKaDT9EP7gn2vOfY8vg0neGsz+xnwAYbmpD'
    . 'ypm8LZqfK51abHzC1pQnevTkbS0WMLq9pZgWSdOn25aI1A7d+TaXcINTePmXw34PQOkgAUYDlBjgVTVehvz2lJqC3zY94lRcjzov5gEraOhVfEoOAowtzSXG'
    . 'XLlxYEEwXDTACrgA1i+lqBSPU4SJdUXobtaHWO/ukuHNKsKEPMz7zSqGfc/lDOZXCokTg8K4VAw1rObq+kpah2z0fOOWVKlSpzOxeXN+Iuowl3c3pHXutXxX'
    . 'w9ui+nmS8xn3HOe3fGamErEqVKm0OJDgCBCDiCA4KQcVtAWJcLXoN2HubW5zW/xGGHiV4LLwrxgM686k6kXNes2Dola7kYoPu19uUMor0QntWsqE7kB7JbhT'
    . 'U+1RHMXrwv5qKrQYddtndEqBjFVv+EvN7qFfnNAWoZP3Lwoye67xa6tPyYK9m3R1mAcGq6Tdmgqtew3jOtGKtsbwVaeR5c2XZjNzTHrhvUzvDXCpWYUuRuO5'
    . 'YF7hi+glmx5j0hZaKFcv9dZSAGQ1fONhyZ25HIlVY4N1sHWOVowLg/vrHMqMJT1M5fAx4Ffc8vhOcNfBK409j2OGGdGx3izmu7D+1aiku75ZwS2+5LtT8u0u'
    . 'QXYOV5i33dYXUOC25g5rZh/AJaKWh+eZBwBh0A1fnGMtAteRNUaVL2No8CDUYbc0eRxERTIGyehMvZ7oiGXs/cfqDb1fdRAxpFc2VImgc12OsqhA4E71eEiQ'
    . 'U1Qo2ax8AtIQJghzxfgi8Oaqms5qrnM7JzgtKo2w6RfXq2oSxp2SBLhiZusFXqm+QFSnV5ojbmCLAvStWVzpqiwg2pjyjiRuVhAciyLMaAWNX6r5Nnyxf/OZ'
    . 'cFxR1yUn4gXw1KqJKgK1HMJUxwbVCgQOOr6+mrFDtb7HKYjNOGV5cnoducb5tjxbkdJakXQNA5HiuXNZ7dPs9Sb8PsOc9q+MGWBKlcNeAcSEDgBUC4CLonQZ'
    . '0YRP3Ru6GkDk07u0YDDI2L7nYmEKAUCgcg24WGXjVlhhh4QzedbhW68BkAtbN8IzpUgPWPQDqh+uksBTS/Qeppse5mNtO6q9hRDEpzd92Y77/fOXTrfXrvPp'
    . 'ygs0gvKHxHLez7EA71ZnoRTNlCZ6ckcG8XlOmxFq7zzDd5Qbu3PJu8iAFBS8qdCFzxPMb/cHhXKJeILVsH4nskCppr0pwOT0hcgcK5/V1gZz5Xfoc2Z0pS/R'
    . 'zerElcMyQseX0WJPpOc+x5Y+E1n0HPPdoZm8EbICFzsP4lzdTMOlGm+jaWxFjyVPzvGM3f8AlBuMPYtJi3C6D6ykYaY9TTndfOLfAhgYNVyIEFQUHAuE4szM'
    . '6F9SWhjsQrfMHhGw8lDvb5zWC5QMahKz0oG70gbIUjyc1/Et4y8Rlii9tO0D0K0kOtY9YxqplWYzrpmLLvgCzTwWqLE/UChcD0qjIvWExn1MRO7DSM0Y1XVC'
    . 'uavKIW7Q7Wlzohe9SlAC1tWtmzrrmU2kOqY05VVYmRDPBONOVc+ctwu2B+RCukurpp0lJVQ4odEfQ2I6iBq6D8XCE5V8wPlcEIBgi1LgyyvuenSdLXAEAorg'
    . 'orsyjgIzNK8o/nnNZXBIptTtOUP1no79CLmwYDQciPhrjmZ9t+YPp5k3m0+o5z2z4zUzeVxMMq1A5hXQg1oujuVm/TiQIEEsHzVMHc6ErFbgfl+CVdtzUi2h'
    . '9pEWn2JHRM6sWdnYP4m9PsRrr00zRrmvs0gGAWh+wQqcdll4V6uAyw9c6s6ku0YxrF67u16zsFtv0JjyutOB+hGil3piPNEaSeZmPueTXvFg1E+Uz5SrdNfa'
    . 'C3euN+XOPftD7tvmdXYOrUAJK6fJaT1mF6eZbh7JEZrjJFixyU1ZybjY076xZb8w3eUebOfV/U31315vOdmqMXsc+8LDBTt0P3CAtrbnXbrB1lq9THsxYhpL'
    . 'xwYaqZoPsbPeOIMopWEchyTeJO0jQeffjV6QBSDur0OroTHQtL9IOxUYPqbwfV2+In2HN4CtSPyTk9IecBlc/sTWaQZfA0FBa+e7yIzVtrxqUam89DY4jj4x'
    . 'b3Z6MDqSAbJkh/tSitHzGcq6D2cfmahyxGF+IKVab+kKnDXGWmrzisBKBtlK66S7yxWvb95Eb1LdzHAELSmNHu/XhHyaKRXOqCCgUFYVy83nAhrE1wgiNFGD'
    . 'eovKWecQ2ix+Up1x3xO1wadXQECh/PQPsgnmxm3ZPMr8wNRUnbfDxNNOB5ls+79SppglVBe5C7BCYYFZUqKdILtWtMtebykfJ41pPSj8QuI1ryBh+Zaor1BS'
    . 'aEmy5gNIOD4NfB7N+Z9vqTfh9Rzntnxmp8GsrWCTdF9R8Q3DM2xlfjzjvnkbJhIECWRYiCcjj9R1mm1g6P8AXqwt8AIMGEEEXwMsvhIL1Rlaoy8jLO2NtHmx'
    . 'PNGvtOMH06CeuZbh9m+rh7TLi8g+VI4c25b6stzir0iI0zRXThcWVvE5vf8AMMg1v6QBBZjg63qdfITUXlUXz1F1WVBb1g6TMsJSPkzPCJHPd4MPUlbkpX2i'
    . 'Tfn+WCVq516/5L0lnZIer/COGThXAjlNnA2fnyfWG7bWVRFcLeAMo22ggvMpsfRUbcGfec59jy8d+Jlmf0MvBWIlYLEpIKUh0vMS+J8hUwaHsiBSuSqHtm6v'
    . 'kNCIja1LWXKlS29HoEVx8LKMjuCVKavGIAwEfNi6t8kAGi3swStC9RFllPWMoTQRV01byJa9PJpGSjnFQa07FOW2MRK6BhV28GjCDp4x0OAfKKZqAtWXyuOG'
    . 'b3UetVKhDO/52UlFySe0pnmQJ6twgXerXpSAlM3SvVnTw6D2lLBLwHcdfaB0ryhajUs0vT98idyuFR7wLppbl25wUABQBgJc5JdavBvs/MAlDVmKkIwGBxyB'
    . '5r2GA/uBSYADQjvmE4BV10HUJXsrU02h0SmXLvg8NeDwrgTHtIr+nU44/YzPYPjFl8BEOAm1EbJXKKjtan5O8wjgqjA6PPX1m8t4BhrqX3vT5g1thBAxQeA4'
    . 'BBJLLD1xMeCd14nSzTRVX6oOZbB3VD9WiHoA0rO8Kq7m0j1GOW27OnppLpsouLvW6ll/mZur9Je1w0NamuhMGdo0cWcpy0g1sTTDZ3hSvpBJnfeWwLEO0V3W'
    . 'hyrnDqKOeGDWUdK84Dk0SNXXsHzZTbhxvK+/iLXhd3ve0M9b95mYR5WlnuQRXSWOpiLgkqVHbMYRs+odtIEC7W2PJAyB1B8xcGcrPtNuvh/0YcvtfoibvVzw'
    . 'Y5n2nOfU8seLwIfsbph92nj8jwEqVLdMunY4hVFxtWg3/qCpPkrFgB129nJjcHUopJgulNxFXB1CbTVIwHK38wL2TPWXGvbSzuYiIwo2ELjJbNdag2CNIrG9'
    . 'ttxeF7WewqHoO8q/VuJUZF1o0xpLu8WsnrPRmyfaVtU6IB6tEq1hv7IXBB5yM+rUbHnYQ/LKxCW/st1CQqdET61LRV0cjE2g9hc65++VYoiU3S9jLIV2xPVQ'
    . 'Y9tXAOqGZfsZVh0gMIOhMFasAVXyof2MQtUcbHylmS+85EMqegMBCZTK5lC6OR1jZd3cuXcKsoy1GgOqytWkmw3chh26wFAy9MqTIM1AzrJ31HS4QJvEWIV2'
    . 'tSupOlLaKqzR8XsEH28ziPsbz2r4xMs04Vwq4LEou0+wPeJ0xPRD1084vqpE2TU4e/I09jtzgvTy2g+ACh1eHDgMKYGpCaIHNa9XEM07cJ9wzGHKfsnaF526'
    . 'O6FYI6tmKnsZiN01VXqzAq42avXnL/cW/ukcsRUdn+x6+c88TXrGt/KXbvBslWazbSGcVFdYsTcqthBrS61dJhxPC3lJzpHlCpjSJGt4nKDRK7G16QOg2Kbf'
    . 'O0eUbScGAPP+JWq2BBuBp/oVD2EBtuYQQ0dEVtJZuiJfKotS4aXs+8U9dWKJT6Yw0K74GnzHcC5USJBGNOxGtgIxjGJD9TeY/Txj4TWfQc8928HaHgJ08HO/'
    . 'J4k0zTytXe25pLmjHWBmA16PSLgP0TmdJ2oGUPNT61PtBg5LzofqZF6WIge9I2RagQajhPKPKHdqDnLZn2ImXVpSfCVak6g8gyoS8x33Ur1Y2EPkISVTmnuw'
    . 'wFNvgCLz90WF2rnUeCTX4K5dgbd/sVLsaNGw80ssA/ZL6AJejLlKedpdDbUP0qTrFQL3YV0o7Rb1iG8Z8oDhhh3XtE21iQ49UkF6QpevWaWj9RmM5PqEDh1X'
    . 'L6d4UgVASosA6DoG39xmq3cP9ogxsl1pkTijPkPq9JeoVcymjQtAGquxExCXkHoLi5copRqJqMebx5zPMtp0X4NuiTTSAFlFjYvMJJpFXS+bNVq5WfHD3RVw'
    . '2a3i8cewn1epHWYn0HOP03xiywzK4VKiCUozJvXmyPynuSsaKhs4/bzmB7VyG7K5TofnvCSSCCSRVx+6Nd50MQi9obqpUfduP0E19QtJYG2FnyyiyFc6GFj3'
    . '1+wEbt0W1dY+C3SL57Yi426S2doujI94q67cFzN7xMwelzTF1L0vWW37Sv5M1g3mM5wxhaa3LPpMJX4ht2aNZdwLdcm4+K22Cz34ku9E93JsOxbNOdQRTs18'
    . 'pqYrnd6uC/OLDu4D6tszydpG/kHrAqetXxmrSvOMdlsNirXlyiVquaolEdlY6ETfeI1RLzDTHvMZOfvOdtv1K+K4TikSJwJmMeDGfSc4fr7fEaxfQ3zPu+Dw'
    . 'YTTiQ4iwc2XWOWJZHKdJZXjb6Lk9IUDtz4JKeb2dV0mqAYNBenRhl4aLxSPuCGwig7lxMFI9UXsIrSNSi8ymakJoBercCDGw/CYvKr1blNig5pRBVodab6Xc'
    . 'MRC5u86CJo0aKnyy3DtlXoUS9Fm1f5tssqF2rehRMU2b5PvF8/SOctzl+HvnfCCu81Cm9qT5pKYvWB5AHlZ7QjKUAd0P4gKqTsGq+dwza1F1XNhBzmW5EsdP'
    . 'N6xLYjau8eA5lTQQ1g7nQLfKAeH8zeXVbXvGVLgUJaaeVCJs1hsAUiu/CocK9s6uzo9GMcRfqDScLc4sc8GaR4+0QfTzJvw0X0uexfGJmBUYhAq7BbAMJVRx'
    . 'NekHBNH2jZIDa1RQ9JgeqegbH5hjwiHCF2RchbKQHLe5SLJX6wJdlfsD+eUdzG3oVgjBq7M9ly67arfvGXGB2Jlp8o0UG+8cLvPKODrFZ/WkHH+y/KpsVEzt'
    . '5MQyMrs+c/kz03jhzXe5hznB6zV3rtB6+kBxK1M1yIZNMa4ivbrL/UrGzEogX1gcl31Kk0ZzdURfOwYxutn1a9J1xxU89h5EwwDoYA+CM6JU6nl8gxtXNIwd'
    . 'sD3hYZ1LHtQQSgXrn3aHztCvLC5N5fvUFzG42QMJzINsW5XSddJfKc7luh0+8xeGpUYSJEiRMR4sP3N5j9XGPhJ9xzzHuv8AlnibPo+YsvGMomY0jQjq9nTp'
    . 'ATJYNHhdQIA0wHJV1kBG+lbw6a9CsfCRccVdXB7wDLd5mCpcx6zB1FqN1xcERe29zpYytxqNPS6lbZHNMxecYYW4w8Bi7ly4MeCSnAXOSD+IxpcByD8oHaU5'
    . '3zAS9mM3oG6wuyUiZ0SLcLTCgHa6sRCi1d+GiDES2HhQcZ3fOPQ6zWtzFVuKg0ewD+JhRDvv3iUTmoOasEc9PwPlz4VGJ4/Y59PqcN59hzntvxgyy4Cw2ESw'
    . 'NDFXoXdx8YMUefs+cSeZ2FF13eUsF4CCkYLSGhvzTkSyPXFWUHKETKfm9eukI7IL0LZpI9V18EEtTZcCeTQKHmtjx3RuD5aQudPaaJc6NxXdZCKx0reLnnKJ'
    . 'vVzTsPSMrSPosdTGdosvUEmrVHSF61Uc6E6cz1mxvHluxb13Mxeb/IfSXebg3jd2JXn1j+JZZy7Tzli4Gl3SXUWUUGO8fQym4Nqo7w52KqJZY6xmWoUPI6B9'
    . '3Yi10w6JyXyvlChsORMrUVNuDquhNe4nWO+UEc4mNKMl6lOlssKIgsVYktykXm8X7rdGGzuxA81NDvE7IuemsLcQ5HnGOBCnQfglzXXfvwkCJCTfkYnyJrYi'
    . 'YjyYmOBIxOP2nOfQ8vG+JPoOeV+7b/hUOBpwXk3zHlmcTgWNysiqzuO5yYDOmE3XJIEMRleVktw50sDJ1xEGRa8lZ7MQwTCk1b1xyNPeNgjKHVTb73Gp4HGG'
    . 'GGFjCy6lwYsuXLhydGKwVV1tPgEtcO5Dkc10qIyWQ90jpipkbqkpmPAu/wBXpHIvtWUiVFHiaEDXb1O7od+kpkLohFASkmVy2rhHzlY+D0wWWYfzCsabzvlY'
    . 'LadzUjCLusPo9SMTgyvBtPa59XqTeE+45x+h+MVrKmE068OURCOEcXZr5ktXWzq6DEvtcXFw3HWqvMccR2Y9ZdoKoAqtAFq8pSf9nq9Dp5ywCexXyM1HOjjX'
    . 'g2Fv41UZr1CuUPPeWusS6bm05WI82El3u9YuXlW0XVuFrt/2NxLPOLRRbvLUkWsb/EUzpiZZ1v3mrn+YpmXfW4FmjcRW9c6jdtfPSOdWMujW29eceWU6zF6X'
    . '2mhuvOZdQzs7wQ3w7zVvVh2+/uZ9dj7pMKbnOXb7typzlriWQFa3iI+z5ws9kRY6uremhzSP4CmU1R1ZlHiIhalnygwhHi6A/Lqu6wxjrgXBOoxzbdXeLea7'
    . 'b0Ix/nVEvRUWj0dB0AAoc51dCKrbE6hLKlrEOatu159oOri7mT54y4eIh1qdiaWOJ7dLyPdj73INUcHrq8DEiR4JPpOc+15PBXA1i+hun1un/UwHlHIJuXE4'
    . 'ygWzAC1mON4G45JMhBMmp1OZLg3V2Ym9Xl+IVZYA0Y2X1xrDFNE7MVO43E1pk09t4pimh6Dr2mDXgssMLFixZcuCy5dQjkFLdBcs5eJze8gxjMJKS6A5oCvy'
    . 'vWXtUyav5n2lgNCRvOiohzPF+VPbNIORHUGJfALYYWY5/wCNNeqy0cwu2csx0gByZGgMH5hXRgmjUHzCE7BO+M0imGlUNOup+N2ec14MY8CMZ7JPo9TgT7Dn'
    . 'B6D4x1YMMkCYMEQWmhEQ3m/iGC3XWXtwCxzxz/YR7KZe16dDppFUe9/cxovFaVyiVxlcR1dfzKMm2OdRXz015xLLe0ccs9Ji7ksrE0ZIqjopjfGIuNX9f7Fp'
    . '5TXWXCm83e3OXgz6zfl+ILVDp0mrq2PrF25dY9AR07u8fWdfee0vSa68HGNOUM+Ux6S11N9pZVDi7JrpLYqGJBLuBizamt4d+cRTd4bAS0iDh58C8XLAavOV'
    . '8MxDcwgap3mjP8EBlDuxQwWgMdhMsu435S9uBDprL4c289+JnBLGpy58srv3exLiAZ8g+1G8Qixa1O8dIxiR14JPpOc+15fBtDh9hzTH6NIcL4nh243W7Qtx'
    . 'RElabWUrXcyqDXtYHSNnoh0P1YmEgD2tv5lDKB0zr6br0esdY1zH1OXXSEYV5Id+48DDFxYqly4xihFRRETUcRYWDnCvFjNKxLwdIsFOLQUWxoOltrdyvVLO'
    . 'FlrZrNjjvFptViFiVbCrbS7EwkIJMBTToXXlGCPoarE1vqlalb1bFEp5tR0YGW6uxL0SQaAcV4AxEMzNcQHT9nl7RF2V6RKRwQg55RFh9q5QE34KQPQ10uIj'
    . 'D1TVrK8AbJhXqLS70BydGMThXDfj7BPu9Sb8MfsZntPxmp4EOBGSGaK9ltA1o0ec+IJ1XAaKr3bYrEOWz99Ys3ZTjBFncL6SzheY2TftozEq761RE1Yae8vS'
    . '9DeaFukXGw84l04rnLKpO03SomW89I054izRcvGh0ud0wlXt59o2Pzt5SizTNS6UrP3Ecu/5uFDbZFvaqducStovLFffWOHLoRaxnzmWaB1lht2lrpf7lhg8'
    . '2Upq848oaPXaLZU56TswaNWawbjQrQ0AbqxHVK93EU3yyNWzSYkceNwG7qJpvUJLlC3t4bLL6ah5TEvMW8suXsweHPjH0Kz3OAEcirW01s9CYiG9Tq5D3n0V'
    . 'uDaJEiRLjHgzD6mYq+jj4jWfZc8+l04XPP8A4PC5WrvhGZwSovddAmpq9Vq8DKFcvlGWGo0chd+aPrWEBBwmROcxPLEyvuepNMSO4ck3OkvqoU61RyEfKphr'
    . 'wU3huHtgBzFw+UyZqsrgsa6p6xlsXO8cKjKCi0tMPVAsXxOEgJtFAU0u2DMrDUBSMMKcimupKsddVLYud7kw0wGcGzaqkWUmwNK6ofC0sFzIAoZXo4MTDEw1'
    . 'dVRWg7aZOAqWyrkCUQrc0rJiXG2vp1qNstso01Li1Ypesg325x+/l63VH6h6HcbHkfljvedTKZIq3SHV9yCkU4nAM+uJQ2h3do+5HXDUGBwgAAZuaqHoBHVm'
    . '678LL62U6gg618MPdGDVdJlhVtdCaZcGXrjV1aB6OU3jGeceDwz7CD6eZx+o5z6bli5YMECoFwRCzVnoby40AKIDvAfMqhRiirZza8d4o3aPeO915m3WL3H5'
    . 'lX1Kjqt4tRrnrLPOUj0VWI/VR1UTm3pFwxfaK0mai0xdLzFrnPaDe8ObGz1jkN37pM9zp+Jrvjny7RxoY+Ib2aQM6PJiVm9OW0Xpn4j5xvTftrHDibZdInvv'
    . 'F0mo2lfMXGJctnTb5lveZmrEbzyAL2HItmERPj3W7ldNGNJctA4zZcwql1oHOIWxoRIVdgG4lVosMDEpt5BtrXu4mRyJi61fOLLx4CEsSsgvOp7XKoyc54K3'
    . 'goXrJXxHHOyugbAbByjmMCNEwWvlLyT06dNfrUYtRoB2H7lRTVTVhY+jHHB14YfY8sfBpDWP6W/xRpwCHEh4ODswCGiXFuXDS1dv9iDSPV6sMDKPYOBRYVtz'
    . 'j1xGp1dZtSlemkLqi01Hk8mMco+hiw3wINHRIoSXW7z62lkUv7iYveVJaGDpLQqcm2yK60/mT2YMA1Lyl1TC54lzg7BBqp9CLnSl1sHSIuLhC7S6pNmolt1Y'
    . 'jmrqzRUvgW4TKGPQBVwBlWCR2GnJyOvNlRvcsxWAm7P4ObEsgomqfQBrvrM8ERLHbnLHF9mKo9FijjijWG6swcqVPZI2WYTTGkB3ynIbjGoCpAHkBbwHguAs'
    . 'Mk59FdD0+YxiTv4fbp9nqTfhi30ue1fGOVhrAgQgXK/59LuwcyrGj0UPssQISr+y+YuzFYgA6XWko3sdc6yut2y7FnOsXewlHfR9JqaSnmxF5i52/UVYP7Fr'
    . 'tL1/MdNDtFzvEbk8p+NZsv0lrnXpLtK8o4zcHOtdtoIVr5NRoWUPx2lpd+kW0X2g0OvWo2bZPaXWvpBrMXkdpeu/nF7Rav53l5/EyXjdbRyrTKT1vbzIOA3H'
    . 'bFarv2lmBUrutsVAembdVWByIVk1AOoKLd1iFLuwXINgNgwRcTvNqY8Cb38QM6QHVV+mPzKh8gvKnWIdU94BUaSsRukld5YleXa/vf4IVOik2fdZjpFbLPkt'
    . 'l2vWH9hn3j/E9Nb+okYk+45zP6GMeLrwJ9hzeCvaE1leAc4qixlQWx6kQF/O37JViwgbS2eEOhjlHrFKotDUmLQQ6UH2j/LivRHfyTMu9F7oHudYsDnqQBrm'
    . 'VONwwhsejYZiZcJLIVXV4VV3qCykWDoBZWrpWW4qmbG5qIajbrFITQK12G0uLLly5cuEMyQMroG8qkUYWz9xZVwBZ7TaNga+qdHK6F7zNtmOKUN3l7Ah3A85'
    . 'fsosxzFLJVxvyjkdYNBF1c69A5xvvPJFlLoPpOo9I41uEKaboJoVyJ828V22xqs2jGOsrg8PYpT79yb8PqOc9r+MdYcBAmpW6vkbsDDQUOkwzE1hjM3RuY+t'
    . 'iKMGLxFeY16R219Yu6wOmY0+6y7MDFTVqpbZblheh3ndZFznSXa4J5y0ziBW9+ygU0ObCrEDs5Q3umzR5xRhuC8py4Gn7jQ0uekVu7daIXNFG3p1giJq7v6l'
    . '7/WXnX0l1uj8R1NS/eZNjtMmfRj78Lrd/XDTEuDLlw6R7S4sWVRGVx3mOG32opHCrHqTE6rjqlPuRaTk9TlCCmIDUoDmGpBnAc94QeVKh6P3L839gzLIrV1V'
    . 'yx6xIIxzMPoZn3PLHjbwJ9BzeFtuBw24XWkevG7QC2Bpu7devJ2mjajQOHKAZcvKPL8wopnbkzAwG3CrK/ZAXEbTdAfeNw22UUaPcWK9dOlk5L5lb+se4Gwn'
    . 'VKvEoVDYDJ0eZGq9QTQcxl5ixcRYvSXLl8C4lQMrKAi8r9Z+IUmbD+AtWgS2y/J7n3EHKllIpbzLdki9JT1Vnn+ShD0QvYX8JzN4o44MFkv7OjiBAHdEVuOx'
    . 'iux2CBfkmrSusXzzUF881J/PEPqSYDCMYxj4F6KL6eZN+H0HOe2/GJl4A4DWUH9h3PnwGqXGV2Ga5D9C47XqRtbaYWUby2x67RekrduCKoKmC+0urGjm8rMN'
    . 'n2KPe37QFbqsH8jFfTWWeUXaNRdaNoBgwr1RfTSxo9MzqGqqKsdQwntuSyNaFtGs9wnNHJl4uLjsZiwcNy0Mw5vQlvl0l13/ABBvX05z9x1x8ay9ri3OeIsu'
    . '+eN5dOdJfQ4c48Lalw9eDL7SuHUm8dZ10jKgYgK4G/WWsodNWYlE7qH9Jm0g2z2k2efAbRIIIIkSmJw+o5z6XljxqEIfsb/Bh6+EL8LI2oAysDFqTf8AY9Y3'
    . 'mOkPA4opmjslimj7Wfk0/MXX09JmPaFBUWDyY1YW3moH3GMnbaGDq5XpECLEKTOnAxGIU0d1zJXstiMPR5MWLLl8blZmYeQotzRzevxFxPZSIPNAtU7BGMS1'
    . 's966PK4n4QkO9FqOl1ApAABQBoBwMMZ2DJ83ogfiHAwwNI7Cr2nTLkfBqcG8ZVKjCSpXBRK4PBicHjl20H38yb8HX2Mwel+MTLAhCaSwH7g+UTsE5MoINYkv'
    . 'PagEeUdaOHfnHWXao7pW87y8gcrjuuPwXJDodB6zNv6ph67ETQ+tIE9J03lblitTOi208pe17r4Rh1bxfaG21V5uWU81JpTByRpGKMiQeRp94ppHNQWN5wwi'
    . 'ldpjXEHT2IkV66FOi8mLoC21hU9SdB6RjiSah2swgvZyRSq95o7QbJoKJe2PKY73HWFarM64/BFLxfnLy5myTOcy43jWdI9qjHhpLjrDnLjKlSs7SokrpLLW'
    . '/KCbShrlyIA2L6vxM1Wa64Jrop6Gfia6FA5qvYzO1L00cIl3NxMV+jESgaRKSJcSDMESCMZ9Bzn2PLw7TTiQfY3zEeKjbicKolcQQAq4ohsyeXJyOvOJGGDr'
    . 'DXH3RxRYmr6exWfERlsL0o/MLyHrBEKhbpNP2SV4zDBXO+NC+bRDDvubdO/BawsZqVpK1uq79zmdYs3luTBKCcgyxkLTRp+qVKBUP8NawwetH9cEEWgOwPLW'
    . 'ubGNa6rnt+QQ+QdqdAIBp45hdnXm+Uy1TQT3QLcyj6J8w/A9sWi0lDuN/iGgsY6qR9yOOAejE6plB1o8HVBmUYSJ4A41GPBj4D6aYffqTfgbq+jFXa/GOrCE'
    . 'EIpdfNavpBBA1NWIhRE6KqHqEJGlA3tJ+I26vrHPPOkC9o1FzZtAX0mmqYZjFvNaq5WUKAdiHgWZocw9BuxAJIoVgUAbBsTLuIDuFij0KP2B7y2D64REN0HE'
    . 'uPOZrMS5QYwbFV8thbnYyiNRaEUryxgShOrmz7lvaaQQpoX7k9sCvBjkIBG3dlysRww1zBtecrLzmO8XTIV7R22uXppHfMdajNuGsc8GLL2jrC5XnLQJcGsQ'
    . 'TszF0ZPWDV6FwkhhI1ok1PXWG9m0EqF2GlXWjEIYMjFfNW6aUT6iO7nJuiJe5UDb/IYMNHpA6D2t8zelvu37EJfQq4wwe9RExIruYmmY1KThsHDvzJWU9KP7'
    . '6eAAcCRIfobz7HlleEn1HPPrdIeE0hvLvHgkYV4NQTXn8pY28BswQTfx8eFRjCKp1hJ5xnML8LOZATzPwwX1oblR+YqNI6tbF2Wfpdi7WSydXq+7+5nnqrX/'
    . 'AB1iXSaw/KZYkHmjxhpaDk1KPXETHdy89LYIINuf0UPaUYUaW3rVwVEHK8QyATdRn/M3Lm76S7OFkNgC1OgE2SrJQOz5PlB2/wAkhr8zahvvUyh1QDHR0YLG'
    . 'o77D2+4IrDu584sHfUZ+QhRXDGHGjTj5RHqXMYbYLk4YuWdY68Dg8WPF8DrtpYP3kjrCY/YzPuuWOrA4MpchRvnae1S7gDFTViKUv9gX7QkwSxuQPmZ2KIzS'
    . 'qTlHob7xs0bDmD+JTgCGIGsKNec1vmy/RfsmapSWcmNF2OxtGpmN+PQiKGh6DLTNeReKcmNIeQwQDTAp6j8EmKVFdUB6Zlvdp5w6lE9nV9K9Y1JYrUSR7o1b'
    . '7x+Ei2sFejB2a9+GZgdLl67Q1rnNBUbZvSGlRcxywZl+kuLxXEHtBmkeN2XBKHyaCeaYHeZmTdXHUDrpLTLZWGXTvQOJ2U7ghBNxooidzuoWTdqI8u0PddGF'
    . '9o0F5ZUHtddMoWtAOUN2UYNjNOdL84+tnWqDl5K53VbRbSEfrh26uXzmnT2hjOnX+zq+8Brc9iXRUCm43rCaIUOQuUVLjhGC1Y7dTkynt59GvR6wQcAiR4Rf'
    . 'Q8viJV9DOZp9Yh4GEOTyjGMcgtUAgLaNuayvrMnApOAIIdYYNZumMU2MUmvXSHvURkzk8yvmMEJ1wF+FhWIIkGQdRHUhxhKubshryYaMcCP5D2gjZWivkftL'
    . 'theCjkmxhdXtc+jU2l/OS2HRihdYitdxMDS1+5Llzd4F5XvOSCCAEq0AyvKVQQZGwfWeUpNHpDdK5aLioUmwassdIYIFYR5bzFoSdB17VAtrAOQq+eM5nHXA'
    . 'uiuCOgtz1O01aV7uhlcMoxXBjE4OZfC5yGyHJ95JvwH2N591yxwoQYmtiHmxAWEfIrjxgu4iIaxJWcqarb2qPqa7SkcLAEpqt5ohWWGRlW9VDtntBIBb7df4'
    . 'PpHUY2qr66vtA0QLOVEpy95QqIyzXnB7Lli2Xrega94MdWBAbN2rkE5kOS1qGxlGE5MPLXLytDkwFGhppKe6MaUEetfXoi0MrwH5EQN5e55u8HMc7SsR3dJc'
    . 'N60nJf8Aku5vOms2m7wqVXDLKgXAFwbraAGVitazLTtbvprFIrLBSPJOcoP4gBLqUvwyc79HXLWLPlte1jXYrjpG5tY88j0a8ofQtO+y7JGZL86/IyW1f4XU'
    . 'uhBy5MRV+hTMItAsC0aGsNaIDo57w20ljEaq4LtcNsvK8QQCxAAS4F4aNpQ536TDQDz1gruq61+42Kw92/aK9qe+8ezOvwVfAsgHrutk6kPrLh2GyQwQRInB'
    . 'D6DljKrhrwJ9BzeNCafVjGbQR1i/sFw3nnLJkhggqHWHheZq4WC10iOqfRhKvMnkrntFyoXtyUPepWusbiG8LqoNJBA4Tk3NTODv1OY6ak0pXsR5fXF9AIzf'
    . 'lhSn2H2ZjhXlWuSbMdpM1fMnLmy2k1idCvI1Yfk+ps+vKUt91GVCHrT5TLd4t8QRzPT98+8B2g7mtUMvnKqcnOF3kcInuILTYHPC+IMUcdx3wqK+ILAApEsS'
    . 'MJqmOrlAmGYEWEpbDEeDGPFms9un2+pN+H3HOD0nxmphCWoa+23Llesqm/hGs1mNp1PxaWj3YjlpFeR/EqpvQ0LquUrtMC9yawFbzmB9G8I5SApgCi1YaVD0'
    . '43yX+YgAVWsQ2wpfYB930zYtQxdlHdJr8xu9JdxLhYOHvpBIbu0irbGTRi65SpXWZhV5i3cPKXNeK524OUw2gXC5M1woDWC1Qp0uUQOLClg3q5n4kBTdWCqW'
    . 'c4jiyb3WtuzG2kwtpUta2clAX1Yca4GDGuQaLTvEBcqpZlXnet7yo5xvoR0lNfcpdlbjeMP6LM4AAzWXO0rfNhoAfnDMnGgrKuEyFoYg1bgQQ7TFpoaBMHtM'
    . 'JevFu35xPEEcDqDtcuxRQcjzGLEK1CXuwoKAip09pddO0us+8u4Z5/EuZw90KYU0pRCcoOQEuNdw/MMHAxIdT6Mf0dsvr4CEP0N8x+jSHgqXtPnRwxYwLXau'
    . 'JcEEMGIJu4Vl4NPGys5kWIBejz1se8M4TDypWBmXjdnJ8wp1mm4LNeWwS5sDkvwhDfdRl5RREJbgadZ1hRQRMI6kOAVHvdB5f7DKzGpym7D3hzDsRoSsjp+i'
    . 'tu89ig3KDFD0mkqtuAOb7eRGP5yICh6UqCKU6JyYiKRUo6l7XpQNCT6Axf8AK5EcXHXETwuaXLV8nZ8oadMUGUUvDEhHeXkdoxjHw4dlPteZN+Gf0Mz2z4x1'
    . 'YPB7V8MwQzdBmHWakTTkL33sxC3gHJHszdzg5aSlKWThcPnVy20xGBXFwuLdXg7JN1MDpNDBKGjlThPKOBOQiHShYtFnpFATZa++faGqSs1L5ruxoy64L95Q'
    . 'b8MoM03ly4SnlErM3lMFeixQEigLVdg5zGE4jdpBUb0o5sxrLkg0CLthEsuB6LjWyr8svlKEAc3BadrQ+7o87RNXkcV15zF6WGcwY2noptgomRMMILDR3D8h'
    . 'C9LtuPB0BNfO4U3yNaI27IEzLRcvVdoig1s2uya40EJewW7xz0ULU2rKG7DzGpoJrwxoaxWWuLhKhwuFJhAy7os9yJBcaZTs6MQqFN51YGsBvTzhb6+a04RE'
    . 'iT7jnPseXjrwIT7jnnvEPAcMvO4HgbWz96h1ggzwjN0E3cAluETAzBi6nYPnHtHN8VfiWJFbetR9yDEbY0idVUkswpcN7PJTBDHNhE0XytgpYTA06T16xXeV'
    . 'qxhikvdqd0QqCTYn5RKuKxhylz5G2stvS7+ZrHsp7jDcq9pUqoR1gPKXvBV1BpzDNssTa1fTaNuSB3G5TQVOujfuPCo44/AxwGEcx5U/z4lxNxVs/emrwMZv'
    . 'w9sn0epN+H3HOP0HxmphCE00Fvm1BSnJYYcwa8LWgY+BcxT5qXaNXY6KaQBt6KmThw7jKV5ppQsKBWjon42j1DCshvS6rsxhXt7X4fMVDBcFmg110OcYKW62'
    . '9Y2iesemJbUVjrwveMJrHvLhqRSPhBhagUUZioAze0FpnLA7oSjQt0BbriVM1U+u8gUcmzMAmR0jQ9ILsoQaRMjE2K1JMmaa5cu0yaVbDQHZa5q7Axcb3nkK'
    . '1a6PIpFyouAEoWiwGAYEtUjjgBgvm5uK3JaOgMpO15y4sw8YMHNGVVcvjW6rFKQ3RqR5bEOuxqh0uBZME0fQNiEXj78x0lpfODemXhdYuOyaypUqbS88BJyq'
    . 'Y7XmYDGQCHUcaVLWEyItvXb5VBzR69CObo0xEuFCHVBBGcp7n5gmqMZ95zn2PL4NJvDWH7G+D7uUIQ8CtnJgjwcnNa7b+0FUIWJyYl6Z4IIam/hOJZcHCeDC'
    . 'anrA1cR0FPmCnUj0z8Sxl+ly9orlFQg6iWTUG6GLvQdWp7RruXgu3FVteixnJprT179eUW92VCIiImRNSWC3TCck5X0O8N9mWjPaam/KI17yF6TsXP0zTM0e'
    . '64d6QQixyaJunWMXdPymOljrpCeyx8B5muKZHF28AIgDIvwwgzX80syDMeL4M+0n2vMm/D7DnPbPjHVhBj6+IeTc2gt7Jc3wwQ8HAqHewYCaq80ITfrcuWZO'
    . 'ajZ+SX0F2TLKgOzC21u3nOwzclXA85gKoiwhR2mDr6Rmm0uJKXSaGOXmhCj1goitfTzpNOsT7PKsrSq1bQDdZVT7UBY1HY3tcEjFos818l8hZbRNVVcFcud3'
    . 'LdsDure5oviaZg6EpgL0ZSzuXclqOZ2GCUoXdGaieUTDSOUR0EKk6M9B1MynYIWatkwq6Ai625LGvemkM8BFc1pbpZZA9KJCJWx1QauWjrovoxqsmrE82OyX'
    . 'FnT2Jeev3eXfX49Y2n3M2iQHvKzGsTZlOQEz3Ay/jPNmNo5qfsgYatt9dr5MU9eBK5Jsx0wxnW4rl9WAXcw/EqC4Wsarh1IbJRW+a7emveEyFFI4R5S3eNv7'
    . 'g9eDVGO8030ufQ8keOnA1j+xvn3ukOBp4MjmIcRjFqBaGXersfxNIvMgHvLy5vhhg5E5kFeAOi5kN9tnMD8LKM/oWfMtzPkoKPuIYhlrowc2MKjeyoiWp7mV'
    . 'Yo0hVVVredPc7d4g0g3QYPag7Qe8HeJv6CUqteYxETWBQ6fBqbQcFYREge/GprCPTMI+xVEaR3ZsA6Rqj84zEtSO0y6w3rcHMFPzDzss5Wn4m96H0FH8RRx5'
    . 'uKKKPgzmqOCR6/c4XKD6cBSrRjHg+D26fT6k34Y/QzPaPjHVhwKIKxHysns+3CPA1IdZfZzmVEhOtX7iOBe2HzMcthzBPWMcAutk5rPeJyr1uXe8WHaOWI1L'
    . 'F1mRBDWWVTzoRiRmjjnQMSmB1jAt0OQvL5GZRjlSFWSt7rbWJHzvLABZERm2ILjYCjV5W9pmSw6u3Iu9lmGcrfZbSDYOGsaMt/yZQPkesymLmAFmjBa5YXig'
    . 'KxzkblndUVIihuNaaLasTlfPbqFgpPSAsCCdqmx7gwyj+aXg8o40ly4ww4QbazGm9VKut10jY0MehLvmkve8wIZcigC1ZYAOVTu7QeqdbLAa22o57MT5m1L2'
    . 'Hq6sEmeBxMSfyVT3+jtE9qMpQ0j5xjjMHlHdadroLPcZWEcCKGWNHQ+Mhr2Z7zOGSDR56T8xt7fL6xRcH2HOfZ8kZfgJj9jOP6uXEfBUJsxz2gp4s6XFG6/W'
    . 'sIsABojvFhjviHXXnK7pvvENRIK4RDBwGR0Ug6Iuwc+ajpFD/I/Es3h+0fgscRTsuneIs7kqfjjNY7hC1IcsDmfLbvG68sNAfOAGxCL6bw3rcuTnMyouz/X1'
    . 'bSobsoaRy2ohuTPTqHyesH7I8tBt+ZVOOBVRyj6h7EcnBvM1RVSraYP1DXuhW/6QoUccUccUUXC8kuH3klwbmKMsYM+pBwZt4Pbp9nqcTf2MzDsfjHVgQ4Do'
    . 'jXdtD1LJlxK3h6k5SREuir5uKli4b0T0g6NPPQ9IjatxeUTm9YkH1mD5qfaBmB9PJdtMxGX9tuq4DddIcE+CihdqCW8aaQ3XdFqWtWVt3OutBsEcs6KErnID'
    . 'sN4FGzydotSqMtLiVBd6DS8rigiAPTInArk22tJUTNaNaHQDYvaktqfOvX0FKaFq3i/VzsIgd6o85b7/ACrvS0tBVaEektdyJTXeadY2JV5bVbFC9qrAtASp'
    . 'bOcupdx1l1KLrMDfMUbVFc5flLe34i4o/sPrCLPSYYvdz7LDklQRC/VdotEwmjAy4xftLhBhlEBDTF6imJHQhmX7haHUv4uBWWswEsiUmrNTfczVdSFoDUCw'
    . '6TR0ecolnCuY6R/Q3i+7t4VxIR/Y3ze83heHaYB1JuRlS6gIojqOj9Y4aJ0xLslhZFAN7cMQw8GfSpjDNZjsIZRkbtdPZlyXY8xT5qUSpRjuqIeWu7L1Tadn'
    . 'Mnudu8Q5tWU5esULKOspxX0LtPt7QVZlCwdSpj8az06uvpKuQDSJSPJgoa2jK8ZvI8jchNELurOb2e5Cs72JT8hmmn5SgUYixZcLAzgMW/wfSahtDoKfzNQZ'
    . 'DyU/EcceY4qiji49Iulj1zf4lwlx32iYjsRpgpj4X6afR6nDSfcc4b+ljHVhCDyiigAbJpKWAaDZ1Pz5xHj2pGh7RQc3az2uWowD2izFvEa9I1itNMJVpsB2'
    . '1UzpK8I5jlJMKs2c5XVMJlYCuYANDlswss3PwQ3drOZK2QZDYU4fXvMu0WxS8wxzXG8zCepOrE0EmkCxZqQ5MjibSydhy3NubHmae095VdIBBFMVHuGgG0ta'
    . 'jhrMqm61oukcBG6rqrqwpRrVcflV6QCsCOHaLemvbisu5tL2l1r8R6Iqrl3wuDH3j9eGb4GstjQB7XmCsBWw5EGakDQzXA4NijKiwnJdL2pNV1NkJebQOxg/'
    . 'Mco6NMoWPRvhUxx1hQqt2Tv1Hq6TOLMA9T86MWoXDB9TyxuHgNZ9hzw19WnjI4MY24A1WGbMVBB5MFR1lkOjB8BKRVOT1+ZWCHEdcA6zXwiGCahzUIRm+d2z'
    . '3I1iNt2WIBeRcks+YUlrSC9yh3rLbOpPc7SnA2FxrmYC10fAN+06TygGf5Tdl6pqAdIUlswiuiD51j3NXyOY7nWHLC0uC8Wk5jCUBWhbk/wZUviYoTPoNutP'
    . 'kRjWkLdmGFAAfIX3vwNRRYjiijiiOoHQwQlzeZ9gi9pwGLjx24eyfE+n1Jvw+05z2D4xysIQeAWUq6nb9+kM0pNk0eGJL1mZjJUjsqQOs+SCr2l+tOuE5yey'
    . '5oTLq/BMA2z+CPsx364mQ7KcBDBfaYongeVCA2tQ0uVMwHY5p2BavIhM8XQpFO9DGwCAFKA5bQo3wG2DRvIuvOGSdoy1SugXAbSrPj09cDrVrBvFQUJ2mZbA'
    . 'tV0tVqUNgwQly0vPC4sWXLI6MPnwK83jcXEuakZc+1LzHNdOc+kaJfWZPWE5jR6jBUqoMC2o9RqSsQ302+FZmkFAEabZa8gIuvExais7koRs9eM+8r2+Hh4r'
    . 'RDWFAjsfkeVQGdqCXofIs95eVCr/AKuMYaeAn2HPPpdPAHhAi/LhwvvBuMAOWw+YUdLh2GyROFjI0xAx4HI78z3gPSA1kHA0cBgnJBBmKu5U0pG3dtt1pezO'
    . '/LUpTI3os94VlgQrvVorz5u0sxmWbesHV2FRU60NTyD7DeWrE75nsCHApiUZghDMZvwSZujy6SyFGIwfh6QXtCEJSWcoQX1oVyd/cIM7i9hzGd4uJTwapq48'
    . 'kfhcV254nOVW6r9PiYuFRcJIrEPc197hCEwAco76GOFCR4M14e2T7PUm/DD6GYvtbY6sIMIQalQx1bHe/D5S8iIm0ti61CzFt6IPUbj/ADhRo3PiJq6d6/LC'
    . 'bMPdv2Jp09oMPaAXhGz3lvcEXGWdgWXqMF6vVkVHOgtdLhOwVrHU6WNe8WOYVbaltirTOBWVfXNRW7gAVBjkEZevmwveW8p1iY34XCtODryihvFziXjEV4dN'
    . 'uLLmeG+8uXc3icKeCjWBWNELHfPKXnhu4RzsLsdzhZC2BoNjyYfFAO51JYWgeZvFWkLaxu4DmzznIbvlHzvTqmVixVhBpJZ62t2Gz5lQdOBZKYSIiHOFhHAB'
    . '+HkmSAgN6Qc+jzMm/OYLNU/L4cXwk+g5571/wIYzN9OLt37tz05RwgDzd+qO/fTqDMOPWQdS7kCE95PSVYvJZ9NYbGDWGCCHhcN8oK7lzN8pHQRe4Q0JuPOv'
    . '8hXVMcih9lFvepnXm/z5CA5RIgKac488FGeQ+XI82YLzyA0gNB3BU+CW5sJ6Jusc25R2iKjIuaacB79HrHbLevodMZacULkbR2nV7PszGTJ5vIbM2tOxKIiB'
    . '14D9FUPX/KH4pk7I0/ErmEXsCfg8RHHXErQpx12HrETtLXrxFg5sHM6gPEUvGoTHsI/p5k34Z/YzPruWOrDgNwly001hVyKU15ft9ZRt1hBBrFUiDcHCmXi/'
    . 'IhxinsX8zXS10f0lU4PQhq9HdmHTDXz61nVrOfvHVcSorFvWLM3ly8RTmekWWDaWxb6RVzLl3wuD6cL68Llm1z8eCv7K6ys8pUqVfXvmVn8zyj5HlNtD0jmx'
    . '7aLXzPyQGxYSyXUGas65mb5vImiUJaj4faVEOo+8KTnS1OoMetzVz4bXp0OkWO/Elrz/AIR+Jh5l3CPnDrhJwQSIomRGFTjiCNtj1TDubwEjf4cqV4CC/sZz'
    . '374hxzXC4cVwMKKRNGFcyBoE/pN9SGQYRXD0jnhy36krEeDCig0RyRAvGBanfnNwrhHijgy6ggBXSXQ/C5TXyUuzZ8zVlzHWHReLmdKqMsjVUbsrmvGlOR/B'
    . '5sSvu0ANJnnCBhTPZqIhz5iotkEKxtCqSUICCIliR7UwLPM9P8SzrNIUwQm7SfJchue5KSN3UPUPuesoAMNSpZpFF6jMq8pH5H2jnRpHVD+PExeC2Ny/4PzC'
    . 'BCal2l69PA7Wd+Dx9qh+nmTfh9hzn1XLFywhB4b8BCIRwN9Z+HHaeTUjum01od6QSzAMaHT5TrHbYjsB2H5i5KdbivMz7xebFjyuXpHDpEG8rG0t58bj3Ixd'
    . 'uFR7zpL9ZeItS7nrN5pBxvLnf0lEDrNce01b0hnrDdwINN3VIF00lSDD1C6iw9zRlMHWofZgaDpyn11jpyZVbXg3Fl7X4KgPZWuwbsEBVAOj96ysnXgG8LnL'
    . 'lEvXAww2Rq/iZf6VleAhB9jfB6/xjnwKDcQpRojDdJuN0P8AAd+cZjcXuHUeXtKhOvY9Qjhp14PF0XJ9ESxeIHfw6+IbXkvyjNASXSnP1AJ8hZ01b1htBbFu'
    . 'MdExYWF8h8+R5srrcvOex4XHcIPJPaqzD+3ATXH3Fnt3QRrrHslthe0Uc8J/JiDdG6r2RSJcHmNt31POOtU92ckOxB9W84yFVgjfyUfTygFaEecsZg0Bfuar'
    . '9iC+FYH+xdfMu414Eoo64NymOvTzio2xYY1gwgyc5ZUayooFu0u8+A1nt0w+vUm/DFPpc++5Y6sIQYMOApMwVn4LSQh2Wp8zR8o0wORqdyFFYI54kUGmr3x+'
    . 'P3HnPvr6TUjGU0uVrRjsNYuecXE0hPSMZc1TXSFok8dUwLWwGnWVrAwQUNdUOkPNHjJurc1mJibS+FcNuFTTfzn4nx8Sv8m08oHkwgYRc7f4HtDNUVd5XB52'
    . 'wyyCvwxcVF++u++HqRyXWwL2/IQwdtOHnkrzqALETpL6zWJEjyjnPgBwBe0oW3GpDrccpV2TaGpiqleXKd5SQZFW/IObAAW3nAVCXgE838T7Tl41xJ9Bzz63'
    . 'TiS/Bd8AjwFkB18+67NJRJLqgXbbyZ6TsJz6nOAQdnFdzhUdYiutMUUW6xXw2lhhbQHXEPE2F/f6QVXMiHc69YjzcIvoJvoH2G3edUEbxPF8okKIZlVDpb2n'
    . 'XkXzDL8ZOYvZG0d6BfNS6OTIXoBLsC5DfraAI+1DHpSPFDu1e80YgxrcDRhN5YpJlEI5I0k8oKG5dP8AUVQAWI2JzGOH6MAD3GVA/uK/MAQV5MA/nivhUcvK'
    . 'XOLZ9MQlSmU/xAxbS+cqZsLyi3Z4uqbvDXhXD2KZfXqcfoOc9v8AjNTBl8CEGHDVUURqGNxphzi6VDc9ZgahBe12ezDGsdj9RGgPm4il+1EW97i5i7XLlekc'
    . 'aS5W8b2Ll00yx1fQHtD3lqRr10XHVHXMsfDeUoBraa4hwWVsGVEXgNYc60asq9RqHqMboXlVgsZMOtZiIC1ysoNXJLggZKNFVnrA47zV4MvhUOcIbOs57zlW'
    . 'mzNtPKPm8+CMNErp9zY6spSYWxu266ruymGvUXNhCU+8hlurubX7m4yGqdaw+ZBxfnD5L+iU/wB0Z5Do+Sy+cY5aM9oDdHmlHvK6o5ZPQnxxv1YM83RehDZz'
    . 'gGnm3Ft0ix8r0g2LKyVmsDdKFms+h0Ob0gYK5rVc3gNsu4WGec+Jl0fhxlSuJrPsOfi1w8QuMeDMmSIV0XtDqR1jG6N9C48EhXsIUXiKLcBORoA1YYBJWPT/'
    . 'AF8SsVNclle0zVAyLtU1S8jAs5iMnLvAjBc0Sjsg8sJeDPQH1WKs5Uv2Al+E9G/VuWlM6gx6FRRzAaveGJcuXL4PDfIOqLdbc40lljtjsyganLfMf40mpCXC'
    . 'lJNnHE1A3GGi3a9bL4I48cLiIUC6wV0OcW22YhrGWM/lP3pK+xoObsetRNbV7jxJdbwY4e1RV9OpN+H3HOe0/GanjcIQgwg03EMqhhGAvUbj2aLlblBtt6RK'
    . 'NfKLEvWXylbRxMZcIAKTwC1sK0jQsiDiXV+W2DQaVWXSPtPapwGdx1Go9IhGrGNaNha4NCROwEx3cZbXfeAFioQ0WfO/mTOblZZeY/lDwgQb1Deqp2xjniFY'
    . 'FYFw3fJowzlXEkHAUXe+VkEuSPIiWKBxvesa8pU0ld5UrpDpKo5yvSVE9esrnNrzKzNtrmfu2amIPOzLnm+Q1YnOF+C7iYtKC93WVzXouRvJ0izvyFz93sMz'
    . 'iOtAdfkHnLBS0QqdL1iGS67MP2kIvWFto/KXjPctGAgufreXOJvhXFw2Add+k/cCStAme8OqXsdE7uD1xPuOWMCo8Sp9xzz6XTxPAXNpfBleGuFI5Nw6ws3c'
    . 'AlyKAMrAICmDb/cvMGoK7rnXbMZGOC16O3zHPkD1F+wQVJZlUFALA7XpC5RiLLly5cGDBgy5fBjFYgYZQcZOcNazcDQ6uWZ4gGGV0bOTmII9IhG7B0e/Jib6'
    . 'r2cnw+seeDPtHHNeDtzRubUqBC2IA0qL9Rt+UsVNekj2DPnG1hNJQUb8K8PtvwzL69Sb8PuOc9n+MdXgPAZcGDB2gzzpMEs1gVN2Xus9mLnaYKZQhELXALUx'
    . 'gUHcjcN6Y0ahEKDjAkGr8oICkQPuRdgVy9YDo1eHaGY5QyJ4d6YTex+Ux18oGqVuU1+QYUTZBcmtRERfSAQWCUYwDn6EISoMtpRgKKIvgRsWaHUHIlFUrkO8'
    . 'NfOANgHWoubgyrlROnA9Z2hibTrPKVvwJTFRiBhw+sq4pV2s7zrQx4A284Gbrzl0NGIKQxBBAXLtBUN/p1jzE1x3Fa67XX0Qy63qU5Q6IXKcuPA4mjbV6wFl'
    . 'OT39oyoAFECoX4VqFY3Ymie7QfQ2yqyxqPE1n1HPPf8A48ZmGDHhYk1leAj2n4hhg1g+yKALVhgimDU7Os0lQUKAFqtBHTYAxRUfLSXbcb7in4iqx2qAP5lC'
    . 'GAWvPIDCqLLly+BDiSpZdWXylMWvOHrUpWi7yaxJ5FPxAtX5A/liZh+bbyjoUYMd1s9N47JqClckmHBSCFEMMylh2ctI/uPMcfCGxy7EWrbOvAjjdwD96NYG'
    . 'gsW3tDtu9CPDWdqrrL4NC2Krfj9un3+pN+Bv6GZ9tyx1fCQYMIMry0YyY4RNZD+qGDzZg8LihrYDviEoHyurNtchjcOUVFCe1Ch0yHeMw4zSy7G3BeIEDSpQ'
    . '47LJvGF8jKDCnk7wJVyQ+gUhfMlhMBhau1c3MAGyr9423lyvWVwqVnpKlYm20rvPWfPAxK0lSpUKmqDsRNboIuGkPTemz2Y2H8hOYj7w3edaGl5RaswZciAC'
    . 'uFcMEQob7S4JYko1kkKXpN+jPO527ticx0TqQx04JJpCIptTfSNYfICgNiVw65bChCCV4vMy5Fp1mAoKnu0+55YvCGY6+xnPf+OeJBXC/HXgtTu1wHEoXIoA'
    . 'tWEgAYNToOvWMY4ABargI2oDuf5l5toc6B8MTsDyaSAZgUvV/iWY1NYXeR+Erc3zLeNwzELQ28jLGgu96nrKGyHf2WVzzIQ/BK15yAfllc4m/sukGMfyj6x8'
    . 'LQ5GI5TXzwkOssaRSEagMdB3OupMzJgdBzW5wCOu3ARBEEZzUwNHr+kGwImEdoAlD5RHmLc1gQjZkUaP3DrA1dA1WXzJk8t11eBPOXNbSuL4PZ/hh+nmTfgf'
    . 'obz67lmp4EOIwYMHgoU6kBmx0p0FPhigKGHuTmi65jl/s0RCS2gWutESokCCYIaG8zHtNVoE1FqU7NbEqQhSUzlSiukA5C86mXWOsZWZpUJtHpKqVwrSVKjN'
    . 'rle0ohCULonvykajX6RNI1yT3aSuqHMvYRZ5Jc9WOMW7J6EWsLzbPvAlV+QDp6mPKWVPZle+uOTt+0RSDqdP+8MVTKcEZKWsrOSzmS+sI1NRmf8AO7LhGqiN'
    . 'GUXBnAfmtu2jNeootHY7vZ4oVLYpOwF92MCpTvCLazMMCkZTCmt/c9IqjQl3eT6zlj4SfUc8938QQhxvwvgQXdcoQ0S4AORQBlgQRDudB168NY4cBarQEdER'
    . '1F+pk3VJutP2L+UOupN9FX4mPAYc6D8oObgGrMuYlMyBPL7AU0edxYymigerK5Hd/bJTIe4x+CU6/uEPyyios39l0ggVfIPrUvVW1yuU2jLlrGhrwbN+Br5l'
    . '+868tKw8LffwYTmtpu6KBh6cjFZeZwhoR1gjTV2d/wC5jgAjFvjcCnTljB+7Q/WW0a80y4qVlovm9ORKOF3HWDXw1nhpw9m/MX08yb8HX0Mz7zlmp4Y4DwIN'
    . 'QgxRVnSUHWXY15iNPsxGAFDs5PmLssGGtYqU1Gu0Xj1l8Kalaw1lFaSpRKgHOeaVzmjSDVGXprPJlR17yhZ5gD2mt5N375VKYsJs0zDVj9T1I9Gd9tGfE82z'
    . '6suFVRyMToSppKqesyEs2QIaiaMvSkAn0PR9mMqWVAPRc/ALlBxiVQJgnLcG3eYXWgDvtEEOgRbbiTeE5qnsOSbw1zKt9Q6nVnlBFLoFKNk2YQ0TK5EsYUYo'
    . 'jsmO8qPDpawQWTJu/UogR9Z75PreWPhJn9DOe98HiHC+BxY+O4IBBoGrKqgtdjyOvWVRjgFYVqaAjBkZd116dIucy6CMRShPkjK19wAAgO2Evd/MS7zK9IQV'
    . 'yKPSXcKvdgDQIyzhvwsvVG0eqPVGKIkzayzfg5RhYNgqOwRaFRy80ZeVlzzEWTrMphITFr/jpM7b0oVKIGrSX2bRgrz6yxqD593TpLMODQ8L4Kns3xPs9Thp'
    . 'D9jeP622ObhL4XDgPAhmDLDdwogwlnciJylxyFviMRj3xHFxiEydIYlRJvKqVA4VrLVDik2F3MhQ6AesAEvcqPIgbCOSPmxxnzRfwSjRPSv1YHnDsUehM8r5'
    . 'q5aqa5ptnpuxBQGCiMEI1Uh+kPZBLxCLuEjmwSjr1m4IciewPm8G4y1+CI/6jk7zOLi84DvA5w6oVdZklKXA7UZNRxCOB7w6y5aaQcw0pWSeQdnv1iadU1Ab'
    . 'U/hzEIaJLTEaF5aZlGVEhv0dWAxCoNAmeNsxywOjPveWMvwE+o557v8AHErgcb4XLly5fgvg+B1A1WFhBZdhyOvWDMJCJCtTQEXODzXN6dJq4GvnL2h8w9St'
    . 'LrZ/EtDDlbNn4ihWdrkX5cTunfGWUnEMdSPAPVE8Ko1YFNYwteSNCLU8gjvAJmpi9WvnEVDjW7vMgcmcBsSDwCAbR26nWZPB5czZgS63jbjccRVh4Xg8PZfh'
    . 'n2epwuL6G8+y5ZqeN8CDBgwYMuLFlHtnuQwTEcxZ6TCwIobS0tGJ5ysxx26xKkHQf4QU6OB9562fYBLvbhbzYnmTR69DEo9kCfVnpyJXppDdUHvDCCh3mFxW'
    . 'y2b667BuwVFU3BzerrMai0wQw2QBiDLBLju26ikHIOkvDEwNIekiu8fmDcNx5TS09utOp/obwJG3Tqw3eE9WZjcuodGsowQgJXBljSD9SrjyIl+I29wtez6x'
    . 'K+0Ok6kKo1mQ5KOR1ek0rdW7cXhZN8WWs6MH3dsZv4CfQc8w+vQ8BN+F8Llwly5fiAYgzsNXhvAxmtFARsyD59b+oI6xRV12vWUNcoj7tR00PywV2L6kemBX'
    . 'qPwIDnGGu8euYxnqR6o23jXWLzj1x648A234NEqtXmEsEc3BLK5Nr3oNxeHMWz0PdLDI3hHpzDox3ju2hrBL15kaHkW+RzgNFGR06nJjQ3qbrkm00mEGULWO'
    . 'cYt8Tg58e0vj7d8Mw+nUm/D7DnD9rbNT4LhBhBgwa4MUAHSV5DzPiKXYRskR04Aio5zfBhLsFoN8IHYGbAe8yPPa35EQ6TNrbzcw0eGjX6aR9oEGSIFTzH2h'
    . '0nlwkjygEDAwC9IFgrYaozQTAjxDFH4A9d5Tt16zMg5hZqAYh5itZuLzfiYhSAdCGILcG4y/rek5jCFYpRS/J10ekVbaX3liMazqS3fhUby+Gd4QXlxeA1LE'
    . 'pWMVg+dudGVjRzRkex30mGL1mL6K0fKO/Oc5M2OCqpVpNJe0f3dvB14aS8zeL7G+L13xNJvGHHbwXL4vF4WDBDXNbwLhoz3gARte/Bu+b+pojLblwHaLekOg'
    . 'G4BXot+s5w+WBf4idk+hjYND0EB9TgI5xDvHPhYYYw34erOrCzUui5QEtzPuksA1svQtMSpzwfNkETlA/YH5lmFOjZPVXtLoUbB9iLre6/nGL29JS0tj40R1'
    . '6D7+XpHTGVa21fV/RtAphRZzNDkwmrcjR5JE7MwVdTrHiLtXdi+HXwM18F8fbvhmk+8keH0HOffcsdWX4B4DBhBgy+ApIFqUbwpLAMaNzr7nUi+k7LB0SWQ1'
    . '2HD6NmCq82BWhar25NSD5p82o6pDRK9CfVelZm7TZE9IcpUFfAJKbShrwAlQIcKYKQZh1/8AxAeqaLtKTWYdYDeZdeZlY6Y26e8K0tnnD0oeoxAMMWGK1guC'
    . 'jcwsdPKPwu2kpnIvG7+7uWRdEbI5OvOqTSt4x1IW4a8FeCxd1BWx5L7MEEHQMjG6k5B6bwIxiHzl28xp93yx8X3HPPd/jhfG+JL8FSuBK8C49AkBcjyL8pSO'
    . 'BumhevOVcrgxjF0N9sRjK+1LkkcgZXo3hIrgjo795r0WGBERBEbE5juRJrmRwA1Mto9hfxFAJq/NspGolh7JaGxLR5q/aPsRso9AfMuKR0rU87wlDndelSdY'
    . '9OveW7e0NCnlKtQO7Lbjyld1luj7MwHKR2HzAfQhfhKf1w0MsoaR0VDscAXAIQYsvwb+O5cWo8fbvhn0+pN+GH2Mz7Llmp49OBDgS4Mvg8BdrIUMdCAQFTHM'
    . '3rUVW22WvQmVtVebrA4AxBCt4CUIQRsRzKlSoECBiASkHQeaYj0fRFtMxay68yi25QS5ott7TGZ9Rk/ZiIKrlXeE2qmRCUx9TDK2sarl4ddjnEXUYSk39qI6'
    . 'JBRSxhDvt5qesxQTPuxr5XGVYQl1w764AVrOpDqheHAZ1axnqwg0I6jHxibOnlyjOAxWzFTDdy0es+95eDxJvF9jfPepXDPDXwaS+JwqVcoeGnGoSpUYkZTG'
    . '/sMfQa/JGBYRdqnW7N+SStXV9Lk9SZJiNHLJx1GmzER7UC74T3jJUbr9iJI9s3XqrLsbss9CpY0nID62ZY1br7AKJerN2r3hbp7Qmwud69YNbLovYuOIzovu'
    . 'in5kgx9TaK9w6VH4ctjzR2CUaL3GPxCJ+RUW9W4cAhCDLly5f/CvDfg9u/Mw+vU4VDYfS5j9rGanwXBlwYMJcGyXwS4mOAxRKqHaEIQYMNJUriEC4ECE0iYX'
    . 'FOxG8JsrBq3fmHLUjVHXkxBi4GQFXYLjRoOGv8mnnUdkbtWLU2L0o5zC0AwciDKgxHRmtHHRKGYNh9gllkWNWkbRhITNRRBTII0kNXCs/vGR74gsC2GzuJsm'
    . '5FKJu4fWlxwTqgeHv4GKN4EblQjQsgrIqTHhjz0hBf1cY+AgR/Q3zLuOGv8AzONSrjNcSVKiRIkSdmSmYMNRO2tdjrczchdmWPHUdenrMjCeR3IuoFbJMB0g'
    . 'Lg1uHdqerB5I7z0LYFa/9K0QToPKH0ue7ZL92peAXL4Al954sy4bux2H0WPLHyIrU80vhUrgrwgECVU04hAxcrh5SuNR4HCvB7F8M+/1OKr7GYL+xjNX/C5c'
    . 'IaQ4XGAiRioQhBhCoQeFSrlQKgcblwmWYraKVzE0hbYYJermUpHk/ZmomiiQurq5VyzHBBpn7i95YjBgjsIIMEu2AjC5UMwC0ciJWkrQagREHRwbDTLKyJql'
    . 'FjB+ORmhKieUNn5lnE5zr8PHDrh1QDw1lJrM8W9Y5a8D18LypYXT8zD7OPBlPC4QX9DOCu78LKuYzuiw/wBLH/Sz+tn9rD/Yw/0PAJwq3+9n9rF/3Z/SzJ+b'
    . 'C/wHKSsiwv8Aos/tZip6Wc/tYg1HLV/sw05atDskHAFtf5IHgvb+Ivmu5/M+QcL6F2jCvqopr63gjlTciZ3fUcXvHmPBqAGWykLhF9pRokb5w68TrpHdgEcJ'
    . 'AGFiqRDLBXqMasUouQ7y6wIRaeCEjrAxF2kxlkc7wLoU8nwPD2b8z6/U4m/oZir72M1PgqdI6FpzB61LsnrYSJ/oZRKbM9P7sOHd3wtMv9THS9zP7mEiSJAg'
    . 'SinJ04zEI4uWzNKRlUjAMQ6z1MT19XNEEJGETmcKTAxSXCcPS8vQlMKHYehBoXdBD3yyPaQzFny5Rr05Q/emUeCE1DvGVC9YWZMV7F7Q0RVDTIwhDgMU4dM6'
    . 'q+B7d/SQ5O0xBm2i24/veCceog386f3EKfnRNweafa0boX3Eq5LuwRIqyMDpPNXG+ZTvF5zunUnUluX+k+15Y+DXhld9XPf+LwpRWvwG8D0n1r7ExIuUAisP'
    . '9LHa9bH/AEMS/bn9HP6ef0c/vor+/P7+f18/t5/Zz+kn9BLf3p/bRT9+f1s/tZ/az+1nL9XP6OP+in9vP76f38/t5/Rz+mn93P6mf0c/p5/TS/8Abn93P7Of'
    . '18P9PP7yf3E/uJ/UQHT10pMD5obPrODlv7kv/ah/qoDwS5XWEvrEv1TzxXVu6l+vqZb+/Dm3nlv7ULNbzQX7EcsPTIlNKOxT5kBgMtfh3gtTw7cMu2+GfX6k'
    . '34KvoZj+ztjq8McNQ+nGjpde+k0EW3zzP4l2jlUkvc/T2j9j+IwikFGkyfBKfrvxKolZK/BCMZ/eT+tn9LOT6yf1s/pZ/UT+8n9LLP3Z/axX92f3M/uZ/Yz+'
    . 'vi2q+eag3mmuvu5fueacxu6j/p4qtbzSnSIJwXadIPs5ox+aaSfngTA7KL/fgf7su/dmgeuin7UP9zH/AGMv19TLf3ot+VP66Kfty5/Nh/s4f7OH+/mL8uWf'
    . 'tyzX1M900YjV93E6p5ohz66BXZza9JsLJwX4YvDrLHcOHSazr8Fh3r80+l5fET2Xzz3fiTLYHJr+iWU0WIHSWRgamMkwFSW+D1nThFURe8s4L4XNP+FSuN/8'
    . 'WLDgSvDrEqV4gleI8BApjDqhNcaPpkhkibIPkmTaXMz2r4Zh9upx+w5wfc2xZZcJlven122vp7TZz+IOwHPrMSZQNSEHuvlEvOB6zvekS85SUl8H/wA9eIhj'
    . 'hfGvCcTwaQZfC4MJ6k6ku3ls0FQponJNzpDdFatT3CXbxh65aV/1n3vLKlSuOJ7f557/ADbhfGj6IRdEdfAHAubPqlr14OmLmDbk84IVqDQhOMnUfMikFEMv'
    . 'hdf93h38FSv/ACEricK8Vy+suDU2L4KP0nqcpRCCo457F8M+71Jvw+g5z6bliy8L81nuM+ukQgCaQHF1zeApm92JW1uKgCq0BvMS7Jofpr6QIJm9z5FEBV1K'
    . 'nzCYjJ5ABk8yZcEVoHMdE7ccse3/AFzNv+S/8arwnhOBw7cDgS5ctg3EJn1mhKwa3W28ujNmYnrQ8DSpsvq4xJUBv4Pb/PPf5pKg6AgO9eAsbR58S3BmaYqm'
    . '5cjymM23bfoRq6UhSPUjZQ0+5s/iX/xOF8ont85XNqw2e9WTPCr4XCoDWRtloBuwgoSIRmtWZrx1iC1aCRSg2K9JZxODHRQH1h4Lg3KuadO/irhTWkp4ckBY'
    . 'y6hbPuLGNYkFpME0WpiiOVGWc+KG5LcTOXzmvpViN4T2b4Y/p5nHP7GZ99yzU8Ce9Xgd07rxTv280l3DRECbG0RzexFLXMVYEzXAYplA74/G8KbNh0TQdGHh'
    . 'sgLFhbMDTV/8mLUvXiELKsNC3WLzhSJoaDW/G+AXMNaJuC4cfS/YJfpumggEHNZhmX5RRLCUcXDO717XoXbpKmzlL+4rnk10ZSXKxK4KQ/0/QSg552kquer4'
    . 'VnymViVT91w9YtarNYRppSt7coBJfE4Vx1hCacC44Ou+rs7PvPjd4c/iT6Xk4lqHDeey+ee/8eR4+ZlkoFimXw1ZVK9Ng/MDcEcrhoVRfIIsGE1NaF9dYKga'
    . 'h3IejRv0h8GOD3TAFU6AGrA+doBAsoaDteYuJ9sPQ8tdpUqChJ1DfpcfrlvfyVkYUVduVsEaW6vlnROQHO90RUYkCkTUTZiJswhRlsA5rQdVI41ybuZPmcR6'
    . '4SxcsoNvSzzdDMrE43KFvQlinzcqK1rXb2QbZU0mvAZxYsAbsBVtqKoJQF7i4ibBx7iRbOjkay7TGiPnQcdYbDFoo5gC/KMdp8zXlUgb4WlkxLmYOdGHVEVJ'
    . 'yo+OZAtThmSae4gApN8zNItGwxF+dlB0FmtNNw3tysAVLXzKvMExZvNNZcGgmRHzPapdBY5b7Q7rsdMIe7TSu0adJnAZPzdAiejFODqXELZ0GNxegMsZFOaY'
    . 'lfreCN8aqkRCgaRKSMob2fMySEILZOkccp0Zc3SDg7m1UQ4py4ezfDPs9Sbwn2HOfbcs1MGAiwadYKlAvKKSu8q5RZ9GwPkalt6RZmNVgxqWPGq61bco2C1u'
    . 'FzQ+1uRuufRp9YsalSoWAKmgC1eUvA40WNWdTzrPKWhF66JoYyvditMw1jmNBuX6crGlMy2+btc0d1expvcXI7ykcOonbpoWMQmMxjaMzPLnsBZb4vAN6sc7'
    . 'xURMS/KZLmg0d60yW0bjDZtLNGWFro1nyuJqiyI5I5JRsTO5pSKZn9BoIR5G0NTJo4wYsIBsIU29G2msTVBtmKNYVAvSFAFNjqE6bFnaM+vgSa1yDWsY0lc4'
    . 'wDCgHQ3cw8Z6Q5C1FappHermoUHI7DIca7hGTMA5bq3bXS5SrlDBNaLxdV2GQqust6kR0nEdrLooYR1wkZrZ0YGVTUosAKHvHKLqS2Go1WmOudCMiOu/TC6/'
    . 'kcQrOD3b0w1eNLi20YGAm7dgUKK8NtY3mYioxRlGw3oU5S68YiilWvOHQITRcvqEAO6u9FrKS5ymoGrrGYwKws0Uy93z5Q/feEa/kPl5wJrXrEbiLlNALVrE'
    . 'wRHdBZ0xrXA2mobRyhquvR2gVWYZ3B+TbhVxqPJpzxf4nVwno1FlwXr8CILPuOOuGeBPYfPPe/jhdxVMW48VFhLBxAG7AzKF+sS0Gwyvq/VM8aTXdSo1JE4a'
    . '7h+ZVTbiA6yyhoDBqHeHq4IIQZzRjEKy1jEAfh7V7YlsAxUTuEuLYpBzqNGv0jvkB6ygMEzZEKnVrlrTLP8AcDLKtlzrKMIGAdcIoFHVXziRs/Pd3lBLvy3l'
    . 'UDW4GZTc3cGgSlX6OhohBaGpnUjZ3km6ZR5GPKDkOhiqAul1rAHTWUoO+tqId+4lHhJ1Kvy1nWRuhG3+TvKiPZKIpQ4ylRps9FTUFDUXHSM4JQzQABG8Qa1Y'
    . 'J50ArALe0XZpoUDzbKGl2YwnvQ1GyrktfMbETsWB2rJyQ6ALDBlYQChKLC9NOsAizc+YKWqAYsGZQ+eydglqg7GkpZ3e0rwcXSROsK2qi6lvaTtneM4DCDDz'
    . 'lrB3biOILaONDGIpAsjdofiOHX4BApBKthLzjiAoUVWTOw9ZhpUIMRWReF5R7bSQi7aGAW53gz0TsINxpWYHkQvkbN1VmqtRvbRiAFFWngBmzdrrNN5U1sAc'
    . 'rXSDY/UCRk90vZeTgBQ2m2ot5tU9TaP3OIFXvWtXyglDWibqVVN9YmEChQjZbK5awISETWxW4xAUnM+cClwt7xi4d0pQoducHSnaDRWLlSpFw+seegN6lLha'
    . 'VRC29MlSyAgwjziuOwRH1mVPZvhg+/mTfh9xzn03LNTw9D/LFipSpdRDmEvQF+aggVFAasGPUtLPmkdZBqJrffz+sy+6pWAJWQpT8z1Yoe0J5ordOpCJBGLA'
    . 'b03XqTJdjuOgSwq2cRAFACxplVeumO0GvSnr0VF4q66S7d51urElXeNmOcucenZy735x7ePlllQbF6oyO0RjKIR5jO3OUO1SAAC7lerpAKMOQhUGCzNIQqfa'
    . 'sHIpdTGpNHsrGajpRToy/KTo0ggZyvswNHZDgnUMLYeUDCQhhmHQocsQgo7ebaNNRXPtG/natcl1BQ21ElPvJKk2FOMRvqdaiX0D7TUYASTrXLXyMnAUdx9Y'
    . 'aBlQGwrZ1ifWUYGBG5wRGIbHiz6DzejUbjhiejvMeNcF5HbEOdpsR7BMm2zFo95zsRyOTMpQKgkltaFN4ziWAXYtLC0W9MMw8AC1zzkpVGsJaopkL0BSZrXE'
    . 'uimDqVhTWOU0jDrpoJauKKzLHkCXcDoiLVAU6MaRoA1GUttAatC+c1p5h2HQbsrrLaRpJEaUXIbzSG2i4A6ay2uyzliw0mIMZBisq4FjZ1TXSaSpeFeg2KKd'
    . '4KblKKgXgN+lPeU1inzIfBL7NtmLXUQpgFQxSH4lzKoykaLrWXUoXM8Awy3AYwDAxK4Fac4LuiwMDV0urqZHRzYT8oF0AmxGWOzKjrepvIoDsSzAA0qc6rU2'
    . 'YES8hmlBPMZriRXf9HPp27h3F9aRV9PCLFl8SZ9r557v8cCOAs08eoJO+58oEJ1gWYADzEhHH9ev5izUppHnNKHlXM8mbcNuDUl7m+tkRHGHePvwJOVpX3F9'
    . 'otyIbL+UKbTP29SKOwy8SF+bSqwOdU9I2RHQ30LRdEMlPIav1CO3QLoM7BaWuvE9Ua7xAanQNzlkuFJsiu1ICw1oZ5kTBryHKr3VlVfNAIbLbWjmsAIbcG5e'
    . 'mH0hQshFQWbDWApEJvOiJURLdaS+dQLWFyoBTyAvMEFi6yvIw0lkCfwY5nRdHmDygAAAQeeDi+QYbmmHPRKHukIsaHKyVCcxabLNn9Gw7EDfJtwA2tGscoT1'
    . 'A35RvjrRFXgiNXTkfWGQv0rqWAKDYA21EYF1VRr2asNSAKqARExcMo1zeSAi2xYq0LBg6FsHByz2qDNG5onWO2QvsvVIY1yw1ddpt3cNHN7QrRqdRQoabrbA'
    . 'NFURbo2uyu8HUwCwmUlAa3cL7pd0jAyZ1reEk8Rn0ghdcUGLthMw3JT3s6NXWphtPVB6UafMj+sW+zID2MnWVNtDBeqmovkhwDFnS0UqjWkXwfuQA3Mhpm9M'
    . 'QehTVxQwLwS9GMnLr5QzAzqhs1CtbaqQ+JYuRvl+I9xDp70CDUyIMhsOYfiZRPl+VhGESB1y8CKxe8fmEXpvhj+3mTfhh9zMX3dsWXhY7P5Teanfglk/TDFf'
    . 'qG73Iv8AYMs/mO49ZbcGjv0ch3l8nbwJbBXlL5vwTViUMCLyU5IvMHPDpHPlrPKOVXdaCsid6YF7JGD34Qawy4bo2DPSVFCWh9J3JXhCpc2qt8xmUFO3EJAX'
    . '2LZfXGEhyqAAbaxbmZevlgHcsMehkCrtkoRpmofsmH/yyAebMntvatSO7qvVZh7iHPO3vEPHubiBVlPRIn5VwLsWFO2owqjU3YtLqKOh6RcZANt2Ere1x6Ci'
    . 'hPUwsxbDNrArcAtc5XtKTsRIQ8UzcB5hhzpymoaQ5PsqqNvZsBS9TDbSO8NKYGYeZs8jK7+IdK6wuc12egZqZNNMVL/rDByaQ+TUTapaHowKGLoAZi31GItn'
    . 'RSmOkob1zeQ2heNNZejN00NtKvvmqhLzNaRvpDUipVsraUbAVe8LVunKuq85nN1h2OoUOMjAAXl7BB/R9r/pDIUKeFjs0tKtaVUaAdRMqOajXvATky5NCdGE'
    . '6kGb0tfXJK+IvYTKZ3QHdYD0UFulVm7qrzYgxMc2mbhpfKzfMdmUq1uom4+0PoHJoeSQ+1zki9iWa7BB0q1rrAkkWCo5BUUhzGbuWBvyiKaWw6gq/SPqrJiU'
    . 'ZpeturCeCxGNAHPnDxksBLod4EBlaIPpUSGUlAGQHOu8MQai+1vn1bdnWn1/ZPv+TgvgEx+znM+/+PCEWSoL11Dp1g31UdesJaaQ8r1Vvr1Br0hfocW9APIG'
    . 'lbSpUG+vUuXnESJSSvDnnLXVuaQRoy3NiruzSXHOsL26nOj0q4aJ20IGhWb3WiK/oW72he6qq82KXWUArmaK6rolnnKG2FO1cHuZiztywzkF12j7bGJe3lJl'
    . 'NgCW5zMF5y+zOsxL1lTJ+oZGRsuBPpjHXlHD5M1KINaS1dZvBSL5sVdWZ5xkiWCCUbamG8J2hHTe/fULjymnV0GuKadXWAj8ftSgOL5Hfyhg/q3b+G3q10up'
    . 'ndYLZqNu8vOrOsVYS5rKmkuo51lQhiKF75hBfbfDPp+ZN+Gf0Mw393GOrLgrqfImkNhzlQIeawl0yerJOiZk4tvqOsVndia6r5RKxGvNzenIlrwD6mNvO5en'
    . 'zENiEvguJSd5RgtExax5swEGEU3iXrL7R6w28OwSzzN4WSF5y5aJ6MybEa/ZbzTkBfOIBwACtVDlHblBHtaPn1WNgK6xne0LU2r1VlmIOpACPWrM3ThvjCbl'
    . 'coN8GAulq4mWvFmxKhg5ZPSN1fTdWsUastGb1uDU4L/g4mSSCax1k3isYzoQuUtOPqABzcsrk6yUlU2GDc13YZc0m8vVmhpeLtm6lDAlucVesFOkaGAakW9n'
    . 'RrpMBeI27UdwGZ1mQKlvY2OhFt4KbzLjc1lHKaQRpBc5zIxxLhwWNd5qZnIScgMHdlf9sDQsA7E1gy5c+lb59u3ZbLfu4T7Pkix4JL4O+388z7vga8L68BTF'
    . 'IWQ3K9YQxMI8ROAlCwGdtYjiwFKtqmxygy5cJwAKGy6yuNR8Vy/AUaAdiuOY51B7lwAcAdjhfPwBwqVO/Gq47eA6S7mOPfhcvl4M/wDBRvfMJ7V8M+/1Jvw+'
    . 'w5z73kmphO4U90qVzlDTRjiKZKBqJowKkIc3p6PswazAAdJQdxvFe3CzZRaBKoC2PVerq8NpXGpXGvBW/G2azyIq8K8F3rL4VLqOZpjaDyjKhDwUblk0MYOR'
    . 'wrx7cKlQIdoVy4EJfD6bnn07dwLz+tJh9/CL4sez889zm0NZgSnCwgJcCwzbZgtf0Qn89D/JQ/y0f9Ij/mp/HRaDWgR7BDyy4ORsTbgTyleB4X4KePXhc146'
    . 'Q4awOFcO3ju/+DxOB/xzlHPuwmPbfDMvt1JvPKfYc5n97GboQV1vmcXBHSNlqc4EQFFr9nmdJsDdd1Sa/CEVLRZ7XCEG1QHzDoD03HXQQswm1YdVul3NeFca'
    . '/wCe/hrw14uk28en/GuFcTieH6bnn17dwLz+9Jh93DwVwIPsb4a73iceB0M5h5pf+xl/7GX/AKmf0mc1erP7DETUlzgqVKleOvDUqaSuFMqVKlQKhw08DNfF'
    . 'pwviR8Gv/DXhdO1e7CezfDF9/M4/Uc5tvqYssIfubuPlw6E9Ja9Eq0EA0B2ixVLqrLGBKluZO8nd4HUqUsplSuFSpUqVKlMqVKmeFSpUrgpluCpWIHhJpwv/'
    . 'AJ1MzSawIErwG/rZysvraPCOX1dnG/AvT+ee/wAOBsnqVxrx3wfBW8Zvx018NcahxzxHl4D/ALacNIcK4Evw3wuawIWBr94T2j8z7fU4i/sZn3vLNTCCrPou'
    . 'BCVKlSuDEiRONcKj4a4WQTWLesMXyudp34Vcr/gEqVKhiXKlJ4K4V04VCVMTSVK8VcCHhqYfSyn33dGLCmHkfGl+L2Pz8KJcFFo540j/AMqjiagZ6EaD1YeO'
    . 'WCjUxffRluUbJcsgq6NFbpTR+6RygKkSS70hejQeUK5kolz2Y0KzGxbbrtCNkjWBS7R7PmDcqUxA6ikCujkELkKo40FUVDXTRjRqVDaEDwQcvpPTn0jUd0oI'
    . 'o7bkx56wbm8xVqHeNYYA4C217S7j7KB3OVfCK3QLi8ZhqSsXtFqBBcBaloCUgcc2APU4bcP3EQGGvZljBRjCnNmumpLULYJGW5u8pJaWZwVbRSkwaXApx2AO'
    . 'CS8rP+yybOwZ02N2yxm6WsQuQVaad6lms/EFg2Ezcqoq9ZDHUq0tzpvGdxSveD/wCBAaFsa3eE9m/MP38zhUVfUzPqeWOrCZOfRcCVwuVGVw1jRAvSNSJW0r'
    . 'jsMbjWdGs0VA2J9kZCzZlWFaJeXNpYDcMN0HuyryzKWCIDeY4W3tUgZNpfJlXw+5oUUXrha5w50KnKkOAOMucayhLQRn3xOfbeLBbBKCgW6xPGTaMChoa7RK'
    . 'IrmeYlR8pYlAAta9osDe0HtOFhq8hiOxr19zF1cdUEW6ybvNtLpy7qgXXXD7RLjip2K5c6wmbjmxpuiPDGcHCmzW0tLEuKjf9bDorXEOn5dK1VKocVBgtLSm'
    . 'DEhT1LRblcr0gXsu9hqnSJasKT+WlbRyXeCaxuGqbNbdpeJOSOKLNhiWDD5wIqbIOjdEfySmKG8pzjaIQNIlJETscSbWaR6LWN0kC98EFM60AGQ04Fg11lFV'
    . 'Oa3TPANNk28ARFOSPrmkv9UvL/r4T7Pkl+I+j8893hGbnZ9OtIYni38CwLSa5ofmfEbxs7Sr7dQ9mFWq+bG4frrsz2z5RmRCrbvLo5QYIOosLurJxthxGCOo'
    . 'reuzSBYGS6Ki4U1GOjWGbBofMqIrV2cTZYYEo2erVAH2iZOQKNlqzTNZiz6qqAqyOdQb3TxlSndE0bLlgqgcOuICOQzVmRvSiUuv2hmxRW19lNjGY1cV1FCB'
    . 'lRV4w1vKPfQX1VNB372zkrlUKrremWstYNEADGhueeZRtMzUNu5oowwY48qHbulN420lEVdhWhAKXYYh78T2IVi7w+WKnXMB8kcFFW6XcBcrhCgM2oV1axHw'
    . 'JF9YBpe01kkaJKGsJ25woiGisU7tJAgTdRtTCh3e0uKJmSXoCt3HrPPv0daZdDDXnGONLuuemk06wWNOV6GK7aUxZeBCCUWKUMW6EEasiVS6XVN+ccsjsmoH'
    . 'VpIVSWlp5mg5n4Jnbk13APmEEByeCE6iSisA6x5gwMTeF0rcY/Qwlo2hXbmXu2bEzKHV1xo3TuVUTApwrQ6OWDyguZJoKJOtLWu8G0Qx6GaS1bDXN6kyGNn2'
    . 'iEp1kBRVadTyYZgtRd5wNASvwyo0E47OTUaM8oVt5eCZnVaK6wbL8QlkzMFxzhd8PYpl9+pHXhj9zM+85YmWYuajKdDYPZ8VcamO7sQI5rUO5+Zy5Rac9hep'
    . 'ccqy3zgKHJChRdHJx8TJltG4qz594bMVyCLg1WXVvNH9JsFZo3eUMys5mC6eUwWxXtvGoTqnoB0JU6+LE5nNONOcMo3qvTZ0WiIBqxEJroQxXKGQywotbk5l'
    . '6Yy22ZK2Ue8a/ZKooVtzuctCQqPhNENb+YAbuCsEUbr20e80RaoNbq29+0sa8QWuLTaHCGdmVcjUOBD1te/OPqjC5AKbgW1C2xLLSkB0GxlF5nAylG1O8Urt'
    . 'fkwR1RVsgsrUHOVmsGanKNBtu67wRHmGqcWFVZbaBSUSupTZStc89op61yFW3vR1hnH+KHNQLEhrvAXbjLyj8XsypvhLDVc6M2MAwCxeha1ISfEzqotjTTnE'
    . 'ECruXsZ5SoeK5jb3UVggS2Ttu6HnL1PlmWMUMm7wU1sjFX9F6wHN0ecqKdmyujeOmW2kxx1EpWEuvfSJJrusVN2hNP5CGTmKsApgGD9x3SyzTipSje73lRnU'
    . 'XkkovfTuzUjjAmAIggaFyhYd7s9Zm95q9fOtJoaoJgbM121iEArFKLUHm1XnEIMGwqjLUNZ924cE8rpLC+bUYf0y0KAQXktfiNTAG0ZAbZqE4T9i4m6cDHOU'
    . 'uRlljF2qYuveXqSKxK1q7jctE+esCzcu8tRq2uAQIEYXTheQezES6nL34Ev38J9nyTTw7z2/zzGPvGCGAXux/cXkikdmVQVw14X4WaSsMOp7mqy+sQmvCNHz'
    . 'AzMK0CgXLWVZl/TkJu651L6JHNSp9GvPGM3NsdyVhNi4jsZamodWgadaYAFNhL6MctGdHWyLMdnnDYuJtuo7cw94fUwbhSbnplvoRdHaFMyyiXCphUHP61cf'
    . 'pFu+YZbz4Ck1RvBuakS+scsvb0wlNacVV45S4gB8Wd1VHnC35UaqF0XrodeaG+WvLcFh1w5caRuv3WYtjd3nU5XCOXRizoojS18QEcqSo5BoeUci+RGqwxMS'
    . 'ZOZXefWrzkZeQKZhtZavRQ84GJEKOCrnjS76azYdUPQLOgXtBQLKgzSgC0Zq4PjxSRcJXfn+Zdpdyacij4SyJYrT7tORAOnLZo+cZBrGa9Qua2wp03BrnGc3'
    . '0jMyVhACzoL2hDMpFXJQMTkIGjA77dDnMJIaYOQBqNdXh50UvzjUCNWg0Vh8ph72qjWnZ84roKEMovZetX5JA44NtNFunRY6pwAT2HOZGLIpBSWWsMaGz6S5'
    . 'p9tS22zNujBxRWLXqAwPhJbVGl8/OVRw04BDgBAKmgN4aBGnz6HlCEN9l8Mw+vUl5naG/uZmP2MYsvCxRTU7ng7/AAgVSUm3ieIoDVCeUqRHP5TWdPZ5zZWD'
    . '7yo8jfXSFxNjt3MyhpfpKaqzUJRsMKPSMs4tLoVjs5VGTWOKEKF5tbsD60VJpA1F1p3mqfJggW1TS8uMSzp9tuiqlxtecQOrK00oEIO4WCXWpRzgKLjaKEAB'
    . '0yBT5x01YAporHZjRDuBWKQNC0uebLp2JYvrEGgcKtFGgHKow/UGM2uJdEuhloLo6HLWpkF0RAcmgXemIZ73RDZY06MT2Sk3hQYvajGCIsZq4aK6CtY+sbrv'
    . 'pylgQ6kW1wFN9RjwsSra9QlaSFCqfWrnVQRLzwa8p0PCLO8Bgg/zKBQUGMYIDyl6m6BqmmN6jLEm9abMGtZsZ0bRAKt5tMSrbhYIvsvjFyjg68UN6RL6w9TJ'
    . 'pC60GCLd5V54HTUqyq5PM6Mvtr0vP61F1par23bygMDcIJNLAL85oRLfsk6sF3Wh7Qbq21PLYXUawPaLVzV1h3WofMWvQowZaDdeUXXW3MbctbeccbNiAedA'
    . 'FzSiCkCxdmkS91jtYK9c5fpM6jhh0ZVpWRBpcQvpLzHbhsselmGIiVBg2aWC3zYlwJBS710e6AINal0VjGzlUoYVVoa0trTrcKSoECEBiX7osg+3vLlsd/Xw'
    . 'n2fJHw1A5mfrf5nSDD2SGnB5iwGzKugYFrfJ0lzwWnG/DfBlxjEuF8HpE6D3It4czBoV24XL41EgF3Rcwl1eAXXEQW0LlLui4NS+FGVNAOxKzeL5y4dUvjWI'
    . 'Eou6L5yricalQlwmkacOSVfA4hKlQJbLdpSAgmoeYciLoYR3ZUI9Yx5UEMa01utv+TB4ArgcvTCEHYQroPwQXmVKkyi2SGFurVbgnNqMCV4HwATIPcjKbARI'
    . 'MIDYRlWGmXXAaC0XMpUqHXhUO/DTggxTa5yVLZfGpRAliEEihKrl1I8B1YIda1iLhaMS48alcDhTlw6QVTRCy0cxCD+pI2vDhD2ltJcadaZfCpUCBCLIk245'
    . 'Bk9Abl+rjnMdJ5VgfTuwlwIbofQD+ERDkbvl+OFSqmvETILD9n8TTO1OW/5SuDGZ+iTk9IVduqp+aj9Z1MPnwmKYkquNeCpX/TTw1x8pVSpmXxCA8pUp5Snl'
    . 'KeCoGNJnlLQUtyZbrLS3JiJtM8meUqU8mU8pTygPKC5QXWDhvpgzn5rB3ZUI9Vl5rvHTemHINiVXALlbDVzZq+bjyhbuVcth8su4jGl0lj1lRRodUo9bgeoq'
    . 'z5jzK4VEBa6zkU/O0oBxSOr+hHrhSFJ5ReGZVTEWaxOseFSppLjmVAzwrhv4WVNpZweFcblxhcqVUqVKf+ACmJcymHBJUqNyoEqVwVA4WMoQxPpKJlsLXJrb'
    . '7cEmB6A0vm+G0rgSjHZk1zI7FesHh0HID9kTxZ9fyAekclMenLZ7j8TQUZrxziVfERkx2hYgxRSJ2LmSDe4Jl/8A3KBHGWpY5rWra8rwGc38ngw/0s/pZ/Wz'
    . '+9n9LP62P+nn9vP7uH+vn9LP6mf08/p47Hr5T+7AdW88/uYbjeaf1kdr1k/rJTufNAt/qgWr9U6l80efkbt4D1LAIkdFO0jzT6XDkXzz7HHa9+cj3J9CnVeq'
    . 'dT6oc56pyUeaN7lhEXOWxV8UcuVWBNZUAZvHlnI6sUiUwORoHVii66thseRKrhczhA7t+bqdSKlrUyHLo+I6CaTWXUSpt0yPeFheKqTtz6zI8qAvXMBPtes+'
    . 'xfmP2b5n0f8AM+l/mG59PrD7L8y77PvPpP5hv/d6x+0/MfpPzMn3fWfZfzDd+/1n3n8xH7nvKPve8H1+r1n3L8wCcbsy6eHqktyZ5dc4b4eqzOs8of8ANjqM'
    . 'Afvg/wBuP6kP+hHM9eNz6nAoBMfBIYB0Hv8Aln8/P5+fxs/gYBveWfwEdn0E/kIf4yG76SfwkP8AETq/kj/l5e/gw/ysP8TP4acv0U/ip/JT+BhdkdMXsi4D'
    . 'jQHdEtvaSesu5VypeOGTuE2CMzDgrrK9X9Eo7X3tYHp8+PSZFrburmdOZF5At89Q/iW124C/U2iJiokZXDylkvHhvjiL4MS5cvwYmnC8QmOvgubS5cvhcvHg'
    . 'x4blkuWS7nn4LJcs43LOFy88fKCACvIzCR1WT0zbuzGwD1fyw9aV3avN1+IPgFaRKlGiSrdJMBPc5k1hEGRzP4M1gIUPR38o44B4K/8AFXDTjUr/AIVKlf8A'
    . 'c4EZUqPhPBUolQOGcE4iDpuuhGICWAEN12HKXMcwaGx0+8JUfHd7G3k/qepBdiw0tec1A3bC+kcvpAX8Q/w0/pkQ/eR2PXIP+8lf7Sf2yfwks/Wn8NMf4U/m'
    . 'J/DT+En8JP4SHDiD+ch4cFMLDqoTwS6IUSI+rfE+rfifdvxxiSeEVVH6sN30H6h/gP1EPoe0LvwP1P5D9TN9z0h/gf1P4D9T7h+J/K/qJ/q/qP8Aj/1Ot+T9'
    . 'T+P/AFB/1/1Bv1f1E/1f1P4v9T+P/U/mf1P439R/x/6n8/8Aqfzf6n83+p/N/qH+D/U/g/1Or6f6nU9H9R5/p/qIfp/qdX0/1Or6f6i1+g8p2LG4j+TDdnOL'
    . '0asteNjTsG3jZuthSPMYVuUDwOj5ayy3Gz6Dk8o8vW2N5B+ZdoB3YhPVx4L/AL+xpZOXY4bLdw82ibb4V1FJ1ZqcRdVa+Kq6vg1F11zxTmsSOstPEarLq6Kx'
    . '04c8/wALjZp/kT/In+FNv6oH/XP8Gf48C/rmn9PAh2IP4sEM7ZwH+nxLa1SztxG4/wBdI7ZQQ30v0lU33f0lmD+piU2VedPh7RQhNUEdL0Qii3VfK7aTXwJK'
    . 'leCoRFhTs1AlBnf+4f6eWa+v/c/u/wByr9uAMev/AHFf34/7uf3M/q5/fz+7n9XP6GP+hn9DD/Qz+hn9LP7Wf2s/sZd+7P72f3s/rZ/efuf3v7n97+5/ez+9'
    . 'n9rP72P+tn97P6yH+9n9ZP6yYcepj/rZ/WT+yn9lP6if3E/up/UT+in9FP76f2k/vIf7if1E/sJ/VT+pn9bP6Cf2U/vJ/eT+yn99P7Cf2s/qY/72f3s/rJ/W'
    . 'y4pXupl41x08DDShNEaSBhzQEnvcP8x+pb+h+p/EfqfzH6n8R+p/MfqB/ofqK/ofqfwf6n8H+pR+n+p/P/qH+Z/U/g/1D/M/qH+b/U/l/wBQ/wAf+ov+j+p/'
    . 'J/qfzf6i/wCv+p/B/qfyf6mT8P8AU/k/1P5P9T+D/U/k/wBT+D/UW/T/AFKv0/1FtfQ/qfdfqN/0e0+4/UPoPxPoP1PsP1PsP1Psf1Pq/wBT6H9T6v8AUX+n'
    . '4i0f9FLf3p/bS79yf0s/vZ/ey392FOfWz+xln7M/oZ/Sz+pimfcz+xj/AKOf0M/sZd+zL/3fBlk0Tqj9mL4YCCrv1F8VR8FSrlcHhtwGXLGX/wBGITfjfC/+'
    . 'TCVwuPi0/wDJfhWDxPDfDSa8TxXwuXxOFzXieE8Ny5fG/FcxLmvh0l/8dIy/ASsS/AP/AC1lSoE3lSpUIeCotuJnjXDvFvaVK4M18VeKpXCpRKlSpUfHfGq/'
    . '7Vwrg14KgbQ04HTx78K8GZfG/EWus2ZfQiIEMIlJ5eKof8fKa8Q4bypUqVwqVLrwBwrhUqVKmfBXCuHlElQIcalSokqVUqpUqVKhKldJXCpUqJElShfCuAca'
    . 'gRbS/DvKvjUrx14Myv8AxV4KlcTxVxqVK46+Cv8Ai8L8NTPMCujeRgObGbUFT0iPwneEG6sx5tW+spowSONbWuJ7LGjKqE346eE8Gf8Ahn/mHHThc18NSpUq'
    . 'VKlSunCpTwqVElSpiPGpUONQJUqVKjQW7RKvgHAlcAjgjw04Vwr/AIV/wquNSo8dOFR8F/8ASqcnC+JwrM7ZeBib0/8ABxt/y1lTSeUqAEIgBuuhNcKI6hTO'
    . 'bKHqSnA32zFpQLz3ot+0IFyCEiKgaPOPWSMAfZVaWdYPHTw6eJ8Jwrgw8Vf8K8FcNoSpXhrhUrhXCq4JKlYlSpUqa8QuEqVHnL2NPEQ4K3pxLfFv4Klf8Xge'
    . 'C+Pl4L43wOO9Qpl6HI0YvLrg2GP1BcdkiY5ibIkCJUtsAVghE9FjULTBAuVXLLZU8GrGox1Ad1jSj6pQI0cMlppcsakWtYN6DFKHqQSJojhhACN0QA8gg9G5'
    . 'xQE8xY5w5KEKuVcsMMy70LiL+FUTtfi20xVwlx7oEy+vvWoMvVgxuBUxcFlsdBAi1ijQjTgQN1VN5xKuJoIYOqK3al0vDoIvlpIbdzCU6xEunCwQBdBryBAr'
    . 'LmQqUMJyY70qExSNhURdV0NoW1nU2ygsfUjS0pgxyXaHQvWUVL5WXTIXzm6gknyJcU10AVNy687gGSJc4prc5WhT2xDGAPb/AKPj2hMeE/51KhDjUrwunCvB'
    . 'UrjXDPFlEDwViVAlSsTT/wCnCpWPASoqJX/V8NSoSjnKJUqHC+DO2u1u185fp6b9RD9b9S79L9T+X/Uo/X/U/nv1P5z9TqPk/U/kP1P579Qf9b9REv236jvK'
    . 'MlWNO0uBaBLQYTD18oerBqq6NbSHeVc2sqxSugwBNZJAjss1bt7mKRJRbNGSDHN2iP8AFoMFM0GL03gBIEixHBVZXnaOlZVF1i5doDoRk0VJftCqSS0Fou2r'
    . 'ePaCHYMTTCsja5mep4VWarv1llt5L5BaqyFaaoHm9YBugaVTWxgRuN41qQASKzj1hCMZUcYtQx0MuYMyR0vzQ6DkdsWawgvtSEt2y6JrGhqbBHbONTUoN2nP'
    . 'YKgR+DcXNRZpReQSLnwb3Y3e7Vt7ylMi1pSwDnfG9RGANIr6VMB42mK4WbBs5yy+7TNUurrOIGjbWWbFpeU1jLdT2bVAhpS50qLTrwPccKBqFLqpvgF0NCDK'
    . 'qafkzGc0vFUclucOcR1rVKUtIJTYPOYhMWzGrSwecG1bgWjkPJtcQBJPEHKqGQL6xaEZBE6wUaHuiY/prQC4RKWHNqJ0fdzpp0Lz1uzSOz63OCW3QGSgobi7'
    . 'TfEOFt0YwbGg4vQdWZgABbDqZPaoKuqf3GS3co84E0BMDraWnG5lUTq8yA2JNbGHUZSlVQ7pH4hwCMExKxeOZD/Pfqfx36n8/wDqfy/6n8P+p/N/qY8+j/Uq'
    . '/T/U/g/1P4j9Qf8AX/US/T/UpcZYrjWCszN+M8OsrjXhqV4alROFeBJUCVKlSq41wqV0lcKlcKuEBKrNy3WHy41KeFcNDgtv/aoFyuF8M3wrhvxrhrMblyn+'
    . 'Erkek/gSv8Er/BK/wSv8Eo5PSV/glf4JR/hKP8JjlKg77VJNEYdh6sHvari5epWv1jUVqwKnjuWoXtAnNxdGqu4N9GYbWkXY65Nqoz0lEMq0gUK3S6pLUcjg'
    . 'Sroy6ueZqUUqq6rzlutbg21ARDppGexig8mLkIJ76tuJQGmYiTFkc4BVdaV05XMl4iiZqFV9XLSoi6qiXYFqm4QuZxa7Loot2Ddmcx1v64waC+Rku/OFXgmQ'
    . 'goq1dIc4PJwEOtSmcRJZ74mLjzBhYW1HWXttUceTLN0gUAaAMAMATFSQlzdrCe5DJlSfOcmSFvYlGeMOOoIqnSO02wLaqEQdU0h+Al5RuDlztmfRtG5WF0Ns'
    . 'oPmMK6lgL5RmI6p45Iy9YtTrq9YSS0AEtUYTkwEXMsHrRBg9nSG7ZejEAJuqBvFIBxddiKDFLPwjK++lZhWhyyVb5aLzqEjXvQtFq29eU1e87EBXVZaHKXzj'
    . 'Phpd7Is04zsgwbCM5FLRqN3sy2fKF7GJuy3rePKa4C9Yw0p0rBiKsB0qOR1tuTIejG7fDaIOoM6D0lf4J/An8CfwJ/An8CV/glH+Er/BK/wT+BCzAPLhXh8p'
    . 'XEh4a4VK4HhrjUolSpUqVK8FeCpUq+OkIECBAlAKss0v8uJw2gQhMx4qaca4M28L4wlZ8Lwr/wAHeVNO/G/FmXNYW0ChBuJkYmWQqJqg6LWXeN1alTalFDgg'
    . 'oReCUAoWs6RErlW1XV4rnZLRqENbmODDTadhNgDUHOeNy/FeYfjx8JQQaOrWJBNQtTqq6vhqXpXxrfVCF9JTG42Nem85ZXAPnXLXNldl6xJcF6D1fx1Ywkt+'
    . 'uiHrQ4HDbwd+F/8ADBwq+GJX/lrhXhrwV4q4PBlTeBKgQJp0lzQHvwx4fKEIqL8Hbx14Klf8NvFnhUrht4Ej4N4408deDPgqbeOuFTfhp/yODxo1h88EIFCC'
    . 'aax2jA0W2tlLUdNd4SPa6ENFcs2vBynfx6zp/wAb8FeCpXGvDX/Y41AlSuFzaV4niQhAmk+sXxJvxOGk2ljicXwb8Q4k0j/w78HhXi9nxpLrv4NJXhJ5eHaZ'
    . '4Y4HjqV/38po8NPBr4XxXceC+A/41/zqBDw1wqaTMqVxJUrjvxcQ4ECGk153c5jwVDnKhxuaS+J/weFcTjXGpXB414NfHXgWtP8AnfC+G/DTwMr/AM7HxVNP'
    . 'HfEeBKlVKlcSHgqV4DwaeCoEriHCvBjhUqVK41KmngJVcA4mRpb9ZcHjfgGXKnV4XL8N+Am8McbhL8BNf+Vy8cTjcZcaYJcOF8L4DwvjpLl7S9pfC5fC5fE4'
    . 'vC+F/wDK5fBeBwuX4zg8CXxOF+vg14HgI+HThczDwX4D/pfC/BfAn//Z';

/*
   ماژول احراز هویت چندسطحی (KYC) — لایهٔ گارد، جدا از هستهٔ پرداخت.

   این ماژول هیچ جدول یا فیلد پرداختی را تغییر نمی‌دهد. وظیفه‌ها:
     · سنجش سقف روزانه/ماهانهٔ واریز کارت‌به‌کارت از رسیدهای تأییدشده،
     · ثبت و احراز کارت‌های کاربر،
     · گرفتن درخواست سطح ۱ و ۲ با گردش‌کار کامل،
     · تأیید/رد مدیر و ارسال عکس و کپشن به تاپیک همان سطح.
*/

const KYC_LEVEL_TITLES = [
    0 => 'بدون احراز هویت',
    1 => 'احراز سطح ۱',
    2 => 'احراز سطح ۲',
];

/** بالاترین سطح احراز هویت در این نسخه */
const KYC_MAX_LEVEL = 2;

/** خط جداکنندهٔ استاندارد پیام‌ها */
const SEP = '➖➖➖➖➖➖➖➖';

/** پیش‌شماره‌های کارت بانکی ایران → نام بانک */
const KYC_CARD_BANKS = [
    '603799' => 'بانک ملی ایران', '603770' => 'بانک کشاورزی', '603769' => 'بانک صادرات',
    '610433' => 'بانک ملت', '991020' => 'بانک ملت', '627412' => 'بانک اقتصاد نوین',
    '627381' => 'بانک انصار', '505785' => 'بانک ایران زمین', '622106' => 'بانک پارسیان',
    '622994' => 'بانک پارسیان', '639194' => 'بانک پارسیان', '585983' => 'بانک تجارت',
    '627393' => 'بانک تجارت', '627760' => 'پست بانک ایران', '639347' => 'پست بانک ایران',
    '627648' => 'بانک توسعه صادرات', '627649' => 'بانک توسعه صادرات',
    '636214' => 'بانک آینده', '502229' => 'بانک پاسارگاد', '639607' => 'بانک سرمایه',
    '639346' => 'بانک سینا', '502806' => 'بانک شهر', '504706' => 'بانک شهر',
    '628023' => 'بانک مسکن', '621986' => 'بانک سامان', '589463' => 'بانک رفاه کارگران',
    '639370' => 'بانک مهر ایران', '627960' => 'بانک کوثر', '627488' => 'بانک قوامین',
    '636795' => 'بانک مرکزی', '505416' => 'بانک گردشگری', '505801' => 'بانک سپه',
    '627353' => 'بانک صنعت و معدن', '627961' => 'بانک صنعت و معدن', '589210' => 'بانک سپه',
    '636949' => 'بانک حکمت ایرانیان', '627884' => 'بانک دی', '502938' => 'بانک دی',
    '585983' => 'بانک تجارت', '639599' => 'بانک قرض‌الحسنه رسالت',
];

/* ── ۱) خواندن وضعیت ─────────────────────────────────────────────────────── */

function kyc_on(): bool
{
    return set_bool('kyc_on', true);
}

function kyc_level(int $uid): int
{
    $level = (int) DB::val('SELECT kyc_level FROM users WHERE tg_id=?', [$uid], 0);
    return max(0, min(KYC_MAX_LEVEL, $level));
}

function kyc_set_level(int $uid, int $level): void
{
    DB::exec('UPDATE users SET kyc_level=? WHERE tg_id=?',
        [max(0, min(KYC_MAX_LEVEL, $level)), $uid]);
}

/** سقف روزانه و ماهانهٔ هر سطح (تومان) */
function kyc_caps(int $level): array
{
    $level = max(0, min(KYC_MAX_LEVEL, $level));
    return [set_int('kyc_l' . $level . '_daily', 500000),
            set_int('kyc_l' . $level . '_monthly', 5000000)];
}

/** تبدیل تاریخ شمسی به میلادی (برای پیدا کردن اول ماه) */
function j2g(int $jy, int $jm, int $jd): array
{
    $jy += 1595;
    $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8)
        + intdiv(($jy % 33) + 3, 4) + $jd
        + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;
    if ($days > 36524) {
        $gy += 100 * intdiv(--$days, 36524);
        $days %= 36524;
        if ($days >= 365) {
            $days++;
        }
    }
    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $gy += intdiv(--$days, 365);
        $days %= 365;
    }
    $gd = $days + 1;
    $leap = (($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0);
    $lengths = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    $gm = 1;
    foreach ($lengths as $len) {
        if ($gd <= $len) {
            break;
        }
        $gd -= $len;
        $gm++;
    }
    return [$gy, $gm, $gd];
}

/** منطقهٔ زمانی ایران (+03:30) */
function kyc_iran_tz(): DateTimeZone
{
    return new DateTimeZone('+03:30');
}

/** آغاز روز (۰۰:۰۰) و آغاز ماه شمسی به وقت ایران */
function kyc_day_start(?int $ts = null): int
{
    $ts = $ts ?? now_ts();
    $shift = (int) IRAN_OFFSET;
    return intdiv($ts + $shift, DAY) * DAY - $shift;
}

function kyc_month_start(?int $ts = null): int
{
    $ts = $ts ?? now_ts();
    [$jy, $jm] = jparts($ts);
    [$gy, $gm, $gd] = j2g($jy, $jm, 1);
    $dt = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $gy, $gm, $gd),
        kyc_iran_tz());
    return min(kyc_day_start($ts), $dt->getTimestamp());
}

/** درگاه‌های ریالی آنلاین که مشمول احراز هویت و سقف واریز ریالی هستند (تتراپی، کریپتو و استارز معاف‌اند). */
const KYC_RIAL_PAYMENT_METHODS = [
    'zarinpal',
    'aqayepardakht',
    'iranpay1',
    'iranpay2',
    'iranpay4',
    'variza',
    'sibilpay',
];

function gw_requires_kyc(string $gw): bool
{
    return $gw === 'card' || in_array($gw, KYC_RIAL_PAYMENT_METHODS, true);
}

/**
 * مصرف سقف: جمع رسیدهای کارت‌به‌کارتِ تأییدشده + واریزی‌های موفق سایر درگاه‌های ریالی مشمول احراز
 * (به‌جز تتراپی که بدون احراز و بدون محدودیت سقف واریز است).
 */
function kyc_spent(int $uid, ?int $ts = null): array
{
    $ts = $ts ?? now_ts();
    $dayStart = kyc_day_start($ts);
    $monthStart = kyc_month_start($ts);
    $methodsSql = "'" . implode("','", KYC_RIAL_PAYMENT_METHODS) . "'";
    $dayReceipts = (int) DB::val("SELECT COALESCE(SUM(amount),0) FROM receipts "
        . "WHERE tg_id=? AND status='approved' AND reviewed_at>=?", [$uid, $dayStart], 0);
    $monthReceipts = (int) DB::val("SELECT COALESCE(SUM(amount),0) FROM receipts "
        . "WHERE tg_id=? AND status='approved' AND reviewed_at>=?",
        [$uid, $monthStart], 0);
    $dayGateways = (int) DB::val("SELECT COALESCE(SUM(amount),0) FROM payments "
        . "WHERE tg_id=? AND status='paid' AND method IN ($methodsSql) "
        . 'AND COALESCE(paid_at, created_at)>=CAST(? AS INTEGER)', [$uid, $dayStart], 0);
    $monthGateways = (int) DB::val("SELECT COALESCE(SUM(amount),0) FROM payments "
        . "WHERE tg_id=? AND status='paid' AND method IN ($methodsSql) "
        . 'AND COALESCE(paid_at, created_at)>=CAST(? AS INTEGER)', [$uid, $monthStart], 0);
    return [
        'day'   => $dayReceipts + $dayGateways,
        'month' => $monthReceipts + $monthGateways,
    ];
}

function kyc_summary(int $uid, ?int $ts = null): array
{
    $level = kyc_level($uid);
    [$daily, $monthly] = kyc_caps($level);
    $spent = kyc_spent($uid, $ts);
    return [
        'level' => $level,
        'title' => KYC_LEVEL_TITLES[$level],
        'daily' => $daily,
        'monthly' => $monthly,
        'spent_day' => $spent['day'],
        'spent_month' => $spent['month'],
        'left_day' => max(0, $daily - $spent['day']),
        'left_month' => max(0, $monthly - $spent['month']),
    ];
}

/* ── ۲) کارت‌ها ──────────────────────────────────────────────────────────── */

function kyc_cards(int $uid, ?string $status = null): array
{
    if ($status !== null) {
        return DB::all('SELECT * FROM kyc_cards WHERE tg_id=? AND status=? ORDER BY id DESC',
            [$uid, $status]);
    }
    return DB::all('SELECT * FROM kyc_cards WHERE tg_id=? ORDER BY id DESC', [$uid]);
}

function kyc_card_get(int $cardId): ?array
{
    return DB::one('SELECT * FROM kyc_cards WHERE id=?', [$cardId]);
}

function kyc_card_mask(string $number): string
{
    $digits = preg_replace('/\D+/', '', fa_digits($number)) ?? '';
    if (strlen($digits) !== 16) {
        return $digits === '' ? '—' : $digits;
    }
    return substr($digits, 0, 4) . '-****-****-' . substr($digits, 12);
}

function kyc_card_bank(string $number): string
{
    $digits = preg_replace('/\D+/', '', fa_digits($number)) ?? '';
    return KYC_CARD_BANKS[substr($digits, 0, 6)] ?? 'نامشخص';
}

/** اعتبارسنجی لان (همهٔ کارت‌های بانکی ایران این شرط را دارند) */
function kyc_card_valid(string $number): bool
{
    $digits = preg_replace('/\D+/', '', fa_digits($number)) ?? '';
    if (!preg_match('/^\d{16}$/', $digits)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 16; $i++) {
        $digit = (int) $digits[15 - $i];
        if ($i % 2 === 1) {
            $digit *= 2;
            if ($digit > 9) {
                $digit -= 9;
            }
        }
        $sum += $digit;
    }
    return $sum % 10 === 0;
}

function kyc_card_find(int $uid, string $number): ?array
{
    $digits = preg_replace('/\D+/', '', fa_digits($number)) ?? '';
    return DB::one('SELECT * FROM kyc_cards WHERE tg_id=? AND card_number=?', [$uid, $digits]);
}

function kyc_cards_verified(int $uid): array
{
    return kyc_cards($uid, 'verified');
}

/**
 * قفل حساب به کارت‌های احرازشده:
 * تا وقتی هیچ کارتی احراز نشده، واریز از هر کارت ثبت‌شده آزاد است؛
 * بعد از اولین احراز، فقط کارت‌های احرازشده معتبرند.
 */
function kyc_locked_to_verified(int $uid): bool
{
    return count(kyc_cards_verified($uid)) > 0;
}

function kyc_pending_request(int $uid): ?array
{
    return DB::one("SELECT * FROM kyc_requests WHERE tg_id=? AND status='pending' "
        . 'ORDER BY id DESC LIMIT 1', [$uid]);
}

/* ── ۳) گارد واریز کارت‌به‌کارت (نقطهٔ اتصال به هستهٔ پرداخت) ─────────────── */

/**
 * اگر واریز باید متوقف شود، پیام + دکمه‌ها را برمی‌گرداند؛ وگرنه null.
 * ترتیب سنجش: سقف روزانه ← سقف ماهانه ← کارت احرازشده.
 */
function kyc_guard(int $uid, int $amount, int $orderId = 0): ?array
{
    if (!kyc_on() || is_owner($uid)) {
        return null;
    }
    $sum = kyc_summary($uid);
    $amount = max(0, $amount);
    $back = [btn('« بازگشت', 'home', null, 'danger')];
    $levelText = kyc_level_emoji($sum['level']) . ' ' . $sum['title'];

    /* راهکارهای همیشگی: ارتقا، تتراپی، رمزارز، استارز. سقف برای کارت‌به‌کارت و درگاه‌های ریالی مشمول احراز است. */
    $solutions = "💡 راهکارها برای ادامه واریز/خرید:\n\n"
        . '۱. ارتقای سطح احراز هویت از منوی حساب کاربری جهت افزایش سقف ریالی.' . "\n\n"
        . '۲. استفاده از درگاه تتراپی (درگاه انلاین،بدون احراز) یا درگاه‌های رمزارزی (کریپتو) — بدون محدودیت سقف و '
        . 'بدون نیاز به احراز هویت.' . "\n\n"
        . '۳. پرداخت مستقیم با استارز تلگرام (Telegram Stars ⭐) — کاملاً بدون '
        . 'محدودیت سقف.';
    /* دکمهٔ «بدون سقف» به همان لیست درگاه‌ها می‌رود تا کاربر تتراپی/کریپتو/استارز
       را انتخاب کند؛ هیچ سقفی روی آن‌ها نیست. */
    $noCapData = $orderId > 0 ? 'inv:gw:' . $orderId : 'home';
    $buttons = [
        [btn('⬆️ ارتقای سطح احراز هویت', 'kyc:up:'
            . min(KYC_MAX_LEVEL, $sum['level'] + 1), null, 'success')],
        [btn('🔷 / ₿ / ⭐️ پرداخت بدون احراز (تتراپی، کریپتو و استارز)', $noCapData, null, 'primary')],
        [btn('🪪 وضعیت احراز هویت', 'kyc:home', null, 'primary')],
        $back,
    ];

    if ($amount > $sum['left_day']) {
        return ['text' => "⚠️ کاربر گرامی، مبلغ درخواستی بیشتر از سقف مجاز واریز "
            . "روزانه ریالی شماست!\n\n"
            . "📊 وضعیت شما:\n\n"
            . '• سطح فعلی: ' . $levelText . "\n\n"
            . '• سقف مجاز روزانه: ' . money($sum['daily']) . "\n\n"
            . '• باقی‌مانده سقف امروز: ' . money($sum['left_day']) . "\n\n"
            . '• مبلغ این سفارش: ' . money($amount) . "\n\n"
            . $solutions, 'kb' => $buttons];
    }

    if ($amount > $sum['left_month']) {
        return ['text' => "⚠️ کاربر گرامی، مبلغ درخواستی بیشتر از سقف مجاز واریز "
            . "ماهانه ریالی شماست!\n\n"
            . "📊 وضعیت شما:\n\n"
            . '• سطح فعلی: ' . $levelText . "\n\n"
            . '• سقف مجاز ماهانه: ' . money($sum['monthly']) . "\n\n"
            . '• باقی‌مانده سقف این ماه: ' . money($sum['left_month']) . "\n\n"
            . '• مبلغ این سفارش: ' . money($amount) . "\n\n"
            . "این سقف اول هر ماه شمسی از نو شمرده می‌شود.\n\n"
            . $solutions, 'kb' => $buttons];
    }

    if ($sum['level'] >= 1 && count(kyc_cards_verified($uid)) === 0) {
        return ['text' => "⚠️ کاربر گرامی، برای واریز ریالی مشمول احراز باید حداقل یک "
            . "کارت احرازشده داشته باشید.\n\n"
            . "📊 وضعیت شما:\n\n"
            . '• سطح فعلی: ' . $levelText . "\n\n"
            . '• کارت احرازشده: ۰' . "\n\n"
            . "حساب شما در این سطح فقط از کارت‌های احرازشده واریز می‌گیرد.\n\n"
            . $solutions, 'kb' => [
                [btn('💳 کارت‌های من', 'kyc:cards', null, 'success')],
                [btn('🔷 / ₿ / ⭐️ پرداخت بدون احراز (تتراپی، کریپتو و استارز)', $noCapData,
                    null, 'primary')],
                $back,
            ]];
    }

    return null;
}

/**
 * گارد در نقطهٔ انتخاب درگاه: اگر کاربر کارت‌به‌کارت را انتخاب کرد و
 * فاکتور از سقف رد شده بود، همان‌جا جلویش گرفته می‌شود. کریپتو و استارز
 * هیچ‌وقت به این تابع نمی‌رسند.
 */
function kyc_guard_gateway(int|string $chat, ?int $messageId, int $uid, array $order): bool
{
    $block = kyc_guard($uid, (int) $order['payable'], (int) $order['id']);
    if ($block === null) {
        return false;
    }
    Tg::show($chat, $messageId, $block['text'], $block['kb']);
    return true;
}


/* ── ۴) متن‌ها و صفحه‌ها ─────────────────────────────────────────────────── */

const KYC_TERMS_TEXT = "📜 <b>Terms and conditions</b>\n\n"
    . "۱. کارتی که باهاش واریز انجام میشه باید به نام خودتون باشه.\n"
    . "۲. مسئولیت هر واریز از کارت متعلق به شخص دیگری که با اکانت شما انجام بشه، "
    . "متعلق به خودته.\n"
    . "۳. اطلاعات و مدارک فقط برای احراز هویت استفاده میشه و در اختیار کسی "
    . "قرار نمی‌گیره.\n"
    . "۴. فروش سرویس به شکلی که خلاف قوانین باشه ممنوعه و باعث مسدود شدن حساب "
    . "می‌شه.\n"
    . "۵. اطلاعات و مدارکی که می‌فرستید باید درست و مال خودتان باشه؛ کارت هم باید "
    . "به نام خودتان باشه.\n"
    . "۶. پشتیبانی می‌تواند هر درخواستی که مدارکش مشکوک یا ناخوانا باشد را رد کند.\n\n"
    . "Pressing the button below means\nyou accept these terms.\n\n"
    . "⚠️ <i>The terms are in Persian and are\nnot translated — this is a contract, "
    . "and\na machine translation of a\ncontract cannot be relied on. Ask\nsupport "
    . "if you need it explained.</i>";

/** دکمهٔ لغوی که همهٔ صفحه‌های KYC باید داشته باشند */
function kyc_cancel_btn(): array
{
    return [btn('❌ انصراف', 'kyc:cancel', null, 'danger')];
}

/** تنها دکمهٔ «یک قدم عقب» در صفحه‌های KYC */
function kyc_back_btn(string $data): array
{
    return [btn('🔙 بازگشت', $data, null, 'primary')];
}

function kyc_level_emoji(int $level): string
{
    return [0 => '⚪️', 1 => '🥇', 2 => '💎'][max(0, min(KYC_MAX_LEVEL, $level))];
}

/** صفحهٔ وضعیت احراز هویت */
function screen_kyc(int|string $chat, ?int $messageId, int $uid): void
{
    $sum = kyc_summary($uid);
    $level = $sum['level'];
    $cards = kyc_cards($uid);
    $verified = 0;
    foreach ($cards as $card) {
        if ($card['status'] === 'verified') {
            $verified++;
        }
    }
    $pending = kyc_pending_request($uid);

    $text = '🪪 <b>سطح احراز هویت</b>' . "\n"
        . SEP . "\n\n"
        . 'سطح فعلی: <b>' . kyc_level_emoji($level) . ' ' . $sum['title'] . "</b>\n\n"
        . '<b>سقف واریز ریالی (کارت‌به‌کارت و درگاه‌های ریالی)</b>' . "\n"
        . '• روزانه: ' . money($sum['daily']) . ' — باقی‌مانده <b>'
        . money($sum['left_day']) . "</b>\n"
        . '• ماهانه: ' . money($sum['monthly']) . ' — باقی‌مانده <b>'
        . money($sum['left_month']) . "</b>\n\n"
        . '<i>این سقف‌ها برای کارت‌به‌کارت و درگاه‌های ریالی است؛ تتراپی (درگاه انلاین،بدون احراز)، رمزارز و استارز بدون احراز و بدون سقف واریز هستند.</i>'
        . "\n" . SEP . "\n"
        . '💳 کارت‌های ثبت‌شده: ' . count($cards) . ' · احرازشده: ' . $verified;

    if ($pending !== null) {
        $text .= "\n\n⏳ یک درخواست سطح <b>" . (int) $pending['level']
            . '</b> هم‌اکنون در حال بررسی است.';
    }
    if (kyc_locked_to_verified($uid)) {
        $one = kyc_cards_verified($uid)[0] ?? null;
        if ($one !== null) {
            $text .= "\n\n🔒 حسابتان به کارت‌های احرازشده قفل شده؛ واریز فقط از "
                . '<code>' . e(kyc_card_mask((string) $one['card_number'])) . '</code> '
                . 'و کارت‌های احرازشدهٔ دیگر.';
        }
    }

    $rows = [];
    $next = $level + 1;
    if ($next <= KYC_MAX_LEVEL) {
        [$nd, $nm] = kyc_caps($next);
        $text .= "\n\n↗️ <b>ارتقا به " . KYC_LEVEL_TITLES[$next] . "</b>\n"
            . 'سقف روزانه ' . money($nd) . ' • ماهانه ' . money($nm) . "\n";
        if ($next === 1) {
            $text .= "\n<b>چی لازمه:</b>\n· یک کارت بانکی به نام خودتان\n"
                . '· عکس همان کارت فیزیکی در دست';
        } elseif ($next === 2) {
            $text .= "\n<b>چی لازمه:</b>\n· نام و نام خانوادگی\n· کد ملی\n"
                . '· تاریخ تولد' . "\n· شماره تماس\n"
                . '· یک عکس سلفی که چهره‌ات و کارت ملی و کارت بانکی کنار هم '
                . 'در آن باشد';
        }
        if ($pending === null || (int) $pending['level'] < $next) {
            $rows[] = [btn('⬆️ ارتقا به ' . KYC_LEVEL_TITLES[$next], 'kyc:up:' . $next,
                null, 'success')];
        }
    }
    $rows[] = [btn('💳 کارت‌های من', 'kyc:cards', null, 'primary')];
    $rows[] = [btn('🔙 بازگشت', 'menu:wallet', null, 'danger')];
    Tg::show($chat, $messageId, $text, $rows);
}

/** فهرست کارت‌های کاربر */
function screen_kyc_cards(int|string $chat, ?int $messageId, int $uid): void
{
    $cards = kyc_cards($uid);
    $text = "💳 <b>کارت‌های من</b>\n" . SEP . "\n\n";
    if (!$cards) {
        $text .= "هنوز هیچ کارتی ثبت نکردی.\n"
            . 'شمارهٔ ۱۶ رقمی کارتی که می‌خواهید با آن واریز کنید را ثبت کنید.';
    } else {
        $text .= 'هر کارتی که ثبت می‌کنی، با یک عکس از خودِ کارت فیزیکی احراز '
            . "می‌شود.\n\n";
        foreach ($cards as $card) {
            $statusText = match ($card['status']) {
                'verified' => '✅ احراز شده',
                'pending' => '⏳ در انتظار احراز',
                'rejected' => '❌ رد شده',
                default => '⏳ در انتظار احراز',
            };
            $text .= '· <code>' . e(kyc_card_mask((string) $card['card_number'])) . '</code>'
                . ' — ' . e((string) $card['bank']) . ' — ' . $statusText . "\n";
        }
    }
    if (kyc_locked_to_verified($uid)) {
        $text .= "\n🔒 بعد از اولین احراز، حسابتان فقط با کارت‌های احرازشده واریز "
            . 'می‌گیرد.';
    }
    $rows = [];
    foreach ($cards as $card) {
        if ($card['status'] === 'verified') {
            continue;
        }
        $rows[] = [btn('📸 احراز کارت ' . kyc_card_mask((string) $card['card_number']),
            'kyc:cardv:' . (int) $card['id'], null, 'success')];
    }
    $rows[] = [btn('➕ افزودن کارت', 'kyc:add', null, 'primary')];
    $rows[] = [btn('🔙 بازگشت', 'kyc:home', null, 'danger')];
    Tg::show($chat, $messageId, $text, $rows);
}

/** درخواست شمارهٔ ۱۶ رقمی کارت */
function kyc_ask_card(int|string $chat, int $uid): void
{
    $prev = (array) (State::get($uid)['data'] ?? []);
    kyc_forget($chat, 0, $prev);
    kyc_prompt($uid, 'kyc_card', [], "➕ <b>افزودن کارت</b>\n\n"
        . 'شمارهٔ ۱۶ رقمی کارتی که می‌خواهید با آن واریز کنید را بفرستید.' . "\n\n"
        . 'کارت باید به نام خودتان باشد.');
}

/** صفحهٔ شرایط و قوانین */
function screen_kyc_terms(int|string $chat, ?int $messageId, int $uid, int $level,
                          int $cardId = 0): void
{
    $back = $level >= 2 ? 'kyc:home' : 'kyc:cards';
    Tg::show($chat, $messageId, KYC_TERMS_TEXT, [
        [btn('✅ می‌پذیرم', 'kyc:accept:' . $level . ':' . $cardId, null, 'success')],
        kyc_back_btn($back),
    ]);
}

/**
 * ارسال عکس نمونه (بنر مقایسهٔ کارت فیزیکی و اسکرین‌شات) + متن راهنما،
 * سپس رفتن به حالت انتظار عکس.
 */
function kyc_send_banner(int $uid, int $level, int $cardId, string $cardMask,
                         ?array $carry = null): void
{
    if ($level >= 2) {
        $instructions = "📸 <b>عکس سلفی با مدارک</b>" . "\n"
            . "➖➖➖➖➖➖➖➖" . "\n\n"
            . 'کارت ملی و کارت بانکی را با دو دست، با فاصله‌ای متعارف، '
            . "زیر صورتت نگه دار؛\n"
            . 'طوری که هم <b>چهره‌ات کاملاً واضح</b> باشد و هم متن و اعداد هر دو '
            . "کارت خوانا.\n\n"
            . "✅ <b>درست</b>\n"
            . '• چهره‌ات کامل و بدون ماسک و عینک تیره در کادر باشد.' . "\n"
            . '• هر دو کارت کامل، بدون تاری و بدون انعکاس نور.' . "\n"
            . '• شمارهٔ کارت و کد ملی خوانا باشند.' . "\n\n"
            . "❌ <b>قبول نمی‌شود</b>\n"
            . '• عکسی که صورتت در آن نیست یا نصفه است.' . "\n"
            . '• اسکرین‌شات، عکس از صفحهٔ گوشی یا عکس فوروارد شده.' . "\n"
            . '• کارت ناخوانا، تار یا با بازتاب نور.' . "\n"
            . '• کارتی که به نام خودتان نیست.';
        $stateName = 'kyc_l2_photo';
    } else {
        $instructions = "📸 <b>احراز کارت " . $cardMask . "</b>" . "\n"
            . "➖➖➖➖➖➖➖➖" . "\n\n"
            . 'عکس همین کارت را بفرستید — یک عکس تازه با دوربین گوشی از خودِ کارت '
            . "فیزیکی، در حالی که توی دستت است.\n\n"
            . "✅ <b>درست</b>\n"
            . '• کارت توی دستت باشد و انگشت‌هایت توی عکس معلوم باشند.' . "\n"
            . '• شمارهٔ ۱۶ رقمی و نام صاحب کارت کامل و خوانا باشند.' . "\n"
            . '• کارت بیشترِ عکس را پر کند؛ نور کافی، بدون برق فلاش.' . "\n"
            . '• تاریخ انقضا و CVV2 لازم نیست — با انگشتت بپوشانشان.' . "\n\n"
            . "❌ <b>قبول نمی‌شود</b>\n"
            . '• اسکرین‌شات یا عکس از همراه بانک، اپ بانک یا کارت مجازی.' . "\n"
            . '• عکس از روی صفحهٔ گوشی یا لپ‌تاپ، یا عکس یک عکس.' . "\n"
            . '• عکس فوروارد شده.' . "\n"
            . '• کارتی که به نام خودتان نیست.';
        $stateName = 'kyc_photo_1';
    }
    $carry = $carry ?? (array) (State::get($uid)['data'] ?? []);
    kyc_prompt($uid, $stateName, ['card_id' => $cardId] + $carry, $instructions);
    kyc_send_banner_image($uid, $level);
}

/** ارسال تصویر نمونهٔ همان سطح (یک‌بار آپلود می‌شود و file_id آن کش می‌شود) */
function kyc_send_banner_image(int $uid, int $level = 1): void
{
    $level = $level >= 2 ? 2 : 1;
    $caption = $level >= 2
        ? '🖼 <b>نمونهٔ عکس درست و غلط</b>' . "\n"
            . 'کارت ملی و کارت بانکی زیر صورت، در دست ✅ · اسکرین‌شات صورت ❌'
        : '🖼 <b>نمونهٔ عکس درست و غلط</b>' . "\n"
            . 'کارت فیزیکی توی دستت ✅ · اسکرین‌شات و عکس صفحه ❌';
    $key = $level >= 2 ? 'kyc_banner2_file' : 'kyc_banner_file';
    $fileId = trim(set_get($key));
    if ($fileId !== '') {
        Tg::photo($uid, $fileId, $caption);
        return;
    }
    /* عکس فقط برای گرفتن file_id یک لحظه روی سرور نوشته می‌شود و
       بلافاصله پاک می‌شود؛ هیچ مدرکی روی دیسک نمی‌ماند. */
    $saved = kyc_upload_banner($uid, $caption, $level);
    if ($saved !== '') {
        set_put($key, $saved);
    }
}

/** تصویر نمونهٔ داخل کد را روی سرور می‌نویسد و به تلگرام آپلود می‌کند */
function kyc_upload_banner(int $uid, string $caption, int $level = 1): string
{
    $bytes = base64_decode($level >= 2 ? KYC_BANNER2_B64 : KYC_BANNER_B64, true);
    if ($bytes === false || $bytes === '') {
        return '';
    }
    $path = sys_get_temp_dir() . '/panel_kyc_banner_' . $level . '_'
        . bin2hex(random_bytes(4)) . '.jpg';
    if (@file_put_contents($path, $bytes) === false) {
        return '';
    }
    try {
        return Tg::uploadPhoto($uid, $path, $caption);
    } finally {
        /* مدارک و بنر هیچ‌وقت روی دیسک نمی‌مانند */
        @unlink($path);
    }
}

/* ── ۵) ثبت درخواست و کارت به کارت ─────────────────────────────────────── */

/** شناسهٔ تاپیک هر سطح در گروه گزارشات */
function kyc_topic_id(int $level): int
{
    $level = max(1, min(KYC_MAX_LEVEL, $level));
    return max(0, set_int('kyc_topic_' . $level, 0));
}

/** نام دقیق تاپیک‌ها در سوپرگروه گزارشات (خواستهٔ مالک) */
const KYC_TOPIC_TITLES = [
    1 => 'احرازی های سطح 1',
    2 => 'احرازی های سطح 2',
];

/**
 * تاپیک اختصاصی همان سطح. اگر ساخته نشده باشد، یک‌بار ساخته و ذخیره می‌شود؛
 * تلاش ناموفق تا ۱۰ دقیقه تکرار نمی‌شود تا به API فشار نیاید.
 */
function kyc_topic_ensure(int $level): int
{
    $level = max(1, min(KYC_MAX_LEVEL, $level));
    $have = kyc_topic_id($level);
    if ($have > 0) {
        return $have;
    }
    $chat = report_chat_id();
    if ($chat === '') {
        return 0;
    }
    if ((int) set_get('kyc_topic_fail_at', '0') > now_ts() - 600) {
        return 0;
    }
    $thread = Tg::createTopic($chat, KYC_TOPIC_TITLES[$level]);
    if ($thread <= 0) {
        set_put('kyc_topic_fail_at', (string) now_ts());
        log_line('warning', 'kyc topic create failed', ['level' => $level, 'chat' => $chat]);
        return 0;
    }
    set_put('kyc_topic_' . $level, (string) $thread);
    Tg::sendThread($chat, '📌 این تاپیک مخصوص بایگانی دائمی «'
        . KYC_TOPIC_TITLES[$level] . '» است؛ هیچ پیامی از این تاپیک پاک نمی‌شود.',
        $thread);
    return $thread;
}

/**
 * نام قطعی تاپیک‌ها را روی تلگرام اعمال می‌کند (اگر تاپیک از قبل با نام
 * دیگری ساخته شده باشد). یک‌بار برای هر شناسه انجام می‌شود.
 */
function kyc_topics_rename(): void
{
    $chat = report_chat_id();
    if ($chat === '') {
        return;
    }
    $done = (string) set_get('kyc_topic_named', '');
    $stamp = [];
    foreach ([1, 2] as $level) {
        $thread = kyc_topic_id($level);
        if ($thread <= 0 || str_contains($done, $level . ':' . $thread)) {
            continue;
        }
        $res = Tg::call('editForumTopic', ['chat_id' => $chat,
            'message_thread_id' => $thread, 'name' => KYC_TOPIC_TITLES[$level]]);
        if (is_array($res) && ($res['ok'] ?? false) === true) {
            $stamp[] = $level . ':' . $thread;
        }
    }
    if ($stamp !== []) {
        set_put('kyc_topic_named', trim($done . ',' . implode(',', $stamp), ','));
    }
}

/**
 * در استارتاپ: اگر تاپیک‌های احراز هویت نبودند بساز، و نام قطعی را بگذار.
 * اگر گروه تنظیم نشده باشد، هیچ کاری نمی‌کند (و لاگ هم نمی‌سوزاند).
 */
function kyc_topics_startup(): void
{
    if (!kyc_on() || report_chat_id() === '') {
        return;
    }
    $made = false;
    foreach ([1, 2] as $level) {
        if (kyc_topic_id($level) <= 0) {
            set_put('kyc_topic_fail_at', '0');
            if (kyc_topic_ensure($level) > 0) {
                $made = true;
            }
        }
    }
    if ($made) {
        log_line('info', 'kyc topics created on startup',
            ['1' => kyc_topic_id(1), '2' => kyc_topic_id(2)]);
    }
    kyc_topics_rename();
}

/** ساخت/بازیابی تاپیک‌های KYC — خروجی: [موفق, متن] */
function kyc_topics_build(): array
{
    if (report_chat_id() === '') {
        return [false, 'اول گروه گزارشات را ثبت کنید.'];
    }
    $made = 0;
    $have = 0;
    $failed = 0;
    foreach ([1, 2] as $level) {
        if (kyc_topic_id($level) > 0) {
            $have++;
            continue;
        }
        set_put('kyc_topic_fail_at', '0');
        if (kyc_topic_ensure($level) > 0) {
            $made++;
        } else {
            $failed++;
        }
    }
    $text = 'تاپیک‌های احراز هویت — آماده: ' . fa_digits($have)
        . ' · تازه ساخته شد: ' . fa_digits($made)
        . ($failed > 0 ? ' · ناموفق: ' . fa_digits($failed) . ' (ربات باید در گروه '
            . 'مدیر باشد و گروه «تاپیک» داشته باشد)' : '');
    return [$failed === 0, $text];
}

function kyc_photo_id(array $message): string
{
    if (isset($message['photo']) && is_array($message['photo'])) {
        $sizes = $message['photo'];
        return (string) (end($sizes)['file_id'] ?? '');
    }
    if (isset($message['document']['file_id'])
        && str_starts_with((string) ($message['document']['mime_type'] ?? ''), 'image/')) {
        return (string) $message['document']['file_id'];
    }
    return '';
}

/** ثبت درخواست احراز + کارت بررسی برای مدیران */
function kyc_submit_request(int $uid, int $level, string $photoId, array $payload,
                            int $cardId = 0): int
{
    $reqId = DB::exec('INSERT INTO kyc_requests(tg_id, level, status, payload, photo_id, '
        . 'card_id, created_at) VALUES(?,?,?,?,?,?,?)',
        [$uid, $level, 'pending', json_encode($payload, JSON_UNESCAPED_UNICODE),
         $photoId, $cardId, now_ts()]);
    State::clear($uid);
    Tg::send($uid, "✅ <b>درخواستت ثبت شد</b>\n\n"
        . 'سطح: <b>' . KYC_LEVEL_TITLES[$level] . "</b>\n"
        . 'همین حالا برای بررسی به مدیر فرستادم. نتیجه را همین‌جا بهت خبر می‌دهم.'
        . "\n\n" . 'تا آن موقع می‌توانید از ربات استفاده کنید.',
        [[btn('🪪 وضعیت احراز هویت', 'kyc:home', null, 'primary')]]);
    kyc_post_admin_card($reqId);
    return $reqId;
}

/** کارت بررسی درخواست برای همهٔ مدیران (چت خصوصی) */
function kyc_post_admin_card(int $reqId): void
{
    $req = DB::one('SELECT * FROM kyc_requests WHERE id=?', [$reqId]);
    if ($req === null) {
        return;
    }
    $uid = (int) $req['tg_id'];
    $photo = (string) $req['photo_id'];
    $kb = kb_ensure_back(kb_clean([
        [btn('✅ تایید احراز هویت', 'kyc:ok:' . $reqId, null, 'success')],
        [btn('❌ رد درخواست', 'kyc:no:' . $reqId, null, 'danger')],
    ]));
    $caption = kyc_admin_card_caption($req);
    foreach (receipt_targets() as $adminId) {
        if ($photo !== '') {
            Tg::photoThread($adminId, $photo, $caption, 0, $kb);
        } else {
            Tg::send($adminId, $caption, $kb);
        }
    }
}

/** متن کامل درخواست برای مدیر */
function kyc_admin_card_caption(array $req): string
{
    $uid = (int) $req['tg_id'];
    $level = (int) $req['level'];
    $user = user_get($uid);
    $payload = json_decode((string) ($req['payload'] ?? ''), true);
    $payload = is_array($payload) ? $payload : [];
    [$name, $uname] = receipt_who($uid);
    $text = '🪪 <b>درخواست ' . KYC_LEVEL_TITLES[$level] . ' #' . (int) $req['id'] . "</b>\n\n"
        . '👤 ' . e($name) . ' · <code>' . $uid . '</code>' . "\n"
        . '🔗 ' . e($uname) . "\n"
        . '📎 لینک: ' . (trim((string) ($user['uname'] ?? '')) !== ''
            ? '<a href="https://t.me/' . e((string) $user['uname']) . '">t.me/'
                . e((string) $user['uname']) . '</a>'
            : '<a href="tg://user?id=' . $uid . '">پیام به کاربر</a>') . "\n"
        . '📅 ثبت‌نام: ' . fa_ts((int) ($user['created_at'] ?? 0)) . "\n"
        . '🪪 سطح فعلی: ' . KYC_LEVEL_TITLES[kyc_level($uid)] . "\n\n";
    if ($level === 1) {
        $card = kyc_card_get((int) ($req['card_id'] ?? 0));
        /* برای مدیر، شمارهٔ ۱۶ رقمی خام و کامل — تا با عکس تطبیق داده شود */
        $text .= '💳 شماره کارت: <code>'
            . e((string) preg_replace('/\D+/', '', (string) ($card['card_number'] ?? '')))
            . "</code>\n"
            . '🏦 بانک: ' . e((string) ($card['bank'] ?? '—')) . "\n";
    } else {
        $text .= '📝 نام: ' . e((string) ($payload['name'] ?? '—')) . "\n"
            . '📝 نام خانوادگی: ' . e((string) ($payload['family'] ?? '—')) . "\n"
            . '🔢 کد ملی: <code>' . e((string) ($payload['ncode'] ?? '—')) . "</code>\n"
            . '📅 تاریخ تولد: ' . e((string) ($payload['birth'] ?? '—')) . "\n"
            . '📱 شماره تماس: ' . e((string) ($payload['phone'] ?? '—'))
            . ' <i>(ارسال با کانتکت تلگرام ✅)</i>' . "\n";
        $cards = kyc_cards($uid);
        if ($cards) {
            $text .= "💳 کارت‌های ثبت‌شده (شمارهٔ کامل برای تطبیق):\n";
            foreach ($cards as $card) {
                $text .= '· <code>'
                    . e((string) preg_replace('/\D+/', '', (string) $card['card_number']))
                    . '</code> — ' . e((string) $card['bank'])
                    . ' — ' . ($card['status'] === 'verified' ? '✅' : '⏳') . "\n";
            }
        }
    }
    $text .= "\n🕒 " . fa_ts((int) $req['created_at'])
        . "\n<i>عکس مدرک بالای همین پیام است.</i>";
    return $text;
}

/* ── ۶) گردش‌کار سطح ۲ (پرسش‌های گام‌به‌گام) ──────────────────────────────── */

function kyc_l2_start(int $uid, int|string $chat, int $cardId = 0): void
{
    if (kyc_level($uid) < 1) {
        Tg::send($chat, '⛔️ برای احراز سطح ۲ باید اول احراز سطح ۱ تأیید شده باشد.',
            [[btn('🪪 وضعیت احراز هویت', 'kyc:home', null, 'danger')]]);
        return;
    }
    if (kyc_pending_request($uid) !== null) {
        Tg::send($chat, '⏳ یک درخواست در حال بررسی دارید.',
            [[btn('🔙 بازگشت', 'kyc:home', null, 'danger')]]);
        return;
    }
    kyc_prompt($uid, 'kyc_l2_name', ['card_id' => $cardId],
        "📝 <b>نام:</b>\n\n" . 'نام کوچکت را به فارسی بنویسید.');
}

function kyc_ask_phone(int $uid, int $cardId = 0, ?array $carry = null): void
{
    /* دادهٔ گام‌های قبلی حفظ می‌شود؛ فقط وضعیت عوض می‌شود */
    $keep = $carry ?? (array) (State::get($uid)['data'] ?? []);
    if ($cardId > 0) {
        $keep['card_id'] = $cardId;
    }
    State::set($uid, 'kyc_l2_phone', $keep);
    $sent = Tg::call('sendMessage', [
        'chat_id' => $uid,
        'text' => "📱 <b>شماره تماس</b>\n\n"
            . 'برای اینکه شماره‌ات قابل تأیید باشد، دکمهٔ «📱 ارسال شمارهٔ من» را بزن؛ '
            . 'توسط تلگرام تأیید می‌شود.' . "\n\n"
            . 'اگر دکمه را در دسترس ندارید، شماره را همین‌جا بنویسید.',
        'parse_mode' => 'HTML',
        'reply_markup' => [
            'keyboard' => [[['text' => '📱 ارسال شمارهٔ من', 'request_contact' => true]]],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ],
    ]);
    $promptId = (int) ($sent['result']['message_id'] ?? 0);
    if ($promptId > 0) {
        $keep['prompt_msg'] = $promptId;
        State::set($uid, 'kyc_l2_phone', $keep);
    }
    Tg::send($uid, '⌨️ از دکمهٔ پایین استفاده کنید یا شماره‌ات را بنویسید.', [kyc_cancel_btn()]);
}

/** حذف کیبورد پایین صفحه */
function kyc_hide_reply_keyboard(int $uid, string $text): void
{
    Tg::call('sendMessage', ['chat_id' => $uid, 'text' => $text, 'parse_mode' => 'HTML',
        'reply_markup' => ['remove_keyboard' => true]]);
}

/** اعتبارسنجی کد ملی ایران (۱۰ رقم + رقم کنترل) */
function kyc_national_code_ok(string $code): bool
{
    $code = preg_replace('/\D+/', '', fa_digits($code)) ?? '';
    if (!preg_match('/^\d{10}$/', $code)) {
        return false;
    }
    if (preg_match('/^(\d)\1{9}$/', $code)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (int) $code[$i] * (10 - $i);
    }
    $rem = $sum % 11;
    $check = (int) $code[9];
    return $rem < 2 ? $check === $rem : $check === 11 - $rem;
}

/** اعتبارسنجی تاریخ تولد شمسی: 1370/05/03 */
function kyc_birth_ok(string $value): bool
{
    $clean = preg_replace('/\s+/', '', fa_digits($value)) ?? '';
    $clean = str_replace(['-', '.'], '/', $clean);
    if (!preg_match('/^(1[2-4]\d{2})\/(\d{1,2})\/(\d{1,2})$/', $clean, $m)) {
        return false;
    }
    $jy = (int) $m[1];
    $jm = (int) $m[2];
    $jd = (int) $m[3];
    if ($jm < 1 || $jm > 12 || $jd < 1) {
        return false;
    }
    $max = $jm <= 6 ? 31 : ($jm <= 11 ? 30 : 30);
    if ($jd > $max) {
        return false;
    }
    [$cy] = jparts(now_ts());
    return $jy <= $cy && $jy >= 1200;
}

/** نرمال‌سازی شمارهٔ موبایل ایران: 09xxxxxxxxx */
function kyc_phone_clean(string $raw): string
{
    $digits = preg_replace('/\D+/', '', fa_digits($raw)) ?? '';
    if (str_starts_with($digits, '0098')) {
        $digits = substr($digits, 4);
    } elseif (str_starts_with($digits, '98') && strlen($digits) === 12) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
        $digits = '0' . $digits;
    }
    return preg_match('/^09\d{9}$/', $digits) ? $digits : '';
}

function kyc_valid_persian_name(string $value): bool
{
    $value = trim($value);
    if (mb_strlen($value, 'UTF-8') < 2 || mb_strlen($value, 'UTF-8') > 30) {
        return false;
    }
    return (bool) preg_match('/^[\x{0600}-\x{06FF}\s\x{200c}]+$/u', $value);
}

/* ── ۷) روتر پیام‌های KYC ────────────────────────────────────────────────── */

function kyc_cancel(int|string $chat, int $uid): void
{
    State::clear($uid);
    Tg::call('sendMessage', ['chat_id' => $chat, 'text' => '✖️ لغو شد.',
        'reply_markup' => ['remove_keyboard' => true]]);
    screen_kyc($chat, null, $uid);
}

/**
 * پاک کردن هر ردی از مدارک در چت خصوصی کاربر:
 * خودِ پیام کاربر + پرسش قبلی ربات + پیام تأیید موقت قبلی.
 */
function kyc_forget(int|string $chat, int $userMsgId, array $data): void
{
    if ($userMsgId > 0) {
        Tg::delete($chat, $userMsgId);
    }
    foreach (['prompt_msg', 'ack_msg'] as $key) {
        $id = (int) ($data[$key] ?? 0);
        if ($id > 0 && $id !== $userMsgId) {
            Tg::delete($chat, $id);
        }
    }
}

/** پرسش تازهٔ ربات + ذخیرهٔ شناسهٔ آن تا در گام بعد پاک شود */
function kyc_prompt(int $uid, string $state, array $data, string $text, ?array $kb = null): int
{
    /* شناسهٔ پرسش قبلی دور ریخته می‌شود (خودش قبلاً پاک شده)؛
       پیام «دریافت شد»ِ همین گام می‌ماند تا در گام بعد پاک شود. */
    unset($data['prompt_msg']);
    $GLOBALS['panel_kb_locked'] = true;
    try {
        $msgId = (int) Tg::send($uid, $text, $kb ?? [kyc_cancel_btn()]);
    } finally {
        $GLOBALS['panel_kb_locked'] = false;
    }
    if ($msgId > 0) {
        $data['prompt_msg'] = $msgId;
    }
    State::set($uid, $state, $data);
    return $msgId;
}

/** پیام «دریافت شد» که در گام بعد پاک می‌شود */
function kyc_ack(int $uid, array $data, string $text): array
{
    $msgId = (int) Tg::send($uid, $text);
    if ($msgId > 0) {
        $data['ack_msg'] = $msgId;
    }
    return $data;
}

function kyc_message_router(array $message, array $state): void
{
    $uid = (int) ($message['from']['id'] ?? 0);
    $chat = (int) ($message['chat']['id'] ?? $uid);
    if ($uid === 0) {
        return;
    }
    $text = trim((string) ($message['text'] ?? ''));
    $data = is_array($state['data'] ?? null) ? $state['data'] : [];
    $cardId = (int) ($data['card_id'] ?? 0);
    $userMsgId = (int) ($message['message_id'] ?? 0);
    $lower = mb_strtolower($text, 'UTF-8');
    if ($text !== '' && in_array($lower, ['لغو', 'انصراف', 'cancel', '/cancel'], true)) {
        kyc_cancel($chat, $uid);
        return;
    }

    /* هر چه کاربر فرستاده (متن یا عکس) از چت خصوصی پاک می‌شود؛
       مقدار اول در استیت ذخیره شده است. */
    kyc_forget($chat, $userMsgId, $data);
    unset($data['prompt_msg'], $data['ack_msg']);

    switch ($state['state']) {
        case 'kyc_card':
            $digits = preg_replace('/\D+/', '', fa_digits($text)) ?? '';
            if (!preg_match('/^\d{16}$/', $digits)) {
                kyc_prompt($uid, 'kyc_card', $data, "❌ شمارهٔ کارت باید ۱۶ رقم باشد.\n\n"
                    . 'دوباره بفرستید — مثلاً:' . "\n" . '<code>6037000000000000</code>');
                return;
            }
            if (!kyc_card_valid($digits)) {
                kyc_prompt($uid, 'kyc_card', $data, "❌ این شمارهٔ کارت معتبر نیست "
                    . "(رقم کنترل اشتباه است).\n\n"
                    . 'شماره را از روی کارتت دوباره بخوان و بفرستید.');
                return;
            }
            $existing = kyc_card_find($uid, $digits);
            State::clear($uid);
            if ($existing !== null) {
                Tg::send($chat, '✅ این کارت قبلاً ثبت شده بود: <code>'
                    . e(kyc_card_mask($digits)) . '</code>');
                screen_kyc_cards($chat, null, $uid);
                return;
            }
            $cardId = DB::exec('INSERT INTO kyc_cards(tg_id, card_number, bank, status, '
                . 'created_at) VALUES(?,?,?,?,?)',
                [$uid, $digits, kyc_card_bank($digits), 'pending', now_ts()]);
            Tg::send($chat, "✅ کارت ثبت شد\n\n"
                . 'شماره: <code>' . e(kyc_card_mask($digits)) . "</code>\n"
                . 'بانک: ' . kyc_card_bank($digits) . "\n\n"
                . 'برای اینکه از این کارت بشود واریز کرد، باید آن را احراز کنید.',
                [[btn('📸 احراز کارت ' . kyc_card_mask($digits), 'kyc:cardv:' . $cardId,
                    null, 'success')],
                 [btn('➕ افزودن کارت دیگر', 'kyc:add', null, 'primary')],
                 [btn('🔙 بازگشت', 'kyc:cards', null, 'danger')]]);
            return;

        case 'kyc_card_terms':
            State::set($uid, 'kyc_card_terms', $data);
            screen_kyc_terms($chat, null, $uid, 1, $cardId);
            return;

        case 'kyc_photo_1':
            $photo = kyc_photo_id($message);
            if ($photo === '') {
                kyc_prompt($uid, 'kyc_photo_1', $data,
                    '📷 لطفاً <b>عکس</b> کارت را بفرستید (نه متن).');
                return;
            }
            $card = kyc_card_get($cardId);
            if ($card === null) {
                State::clear($uid);
                Tg::send($chat, 'کارت پیدا نشد. از «💳 کارت‌های من» دوباره شروع کنید.',
                    [[btn('💳 کارت‌های من', 'kyc:cards', null, 'danger')]]);
                return;
            }
            kyc_submit_request($uid, 1, $photo, ['card' => $card['card_number']], $cardId);
            return;

        case 'kyc_l2_name':
            if (!kyc_valid_persian_name($text)) {
                kyc_prompt($uid, 'kyc_l2_name', $data,
                    '❌ نام را به فارسی و درست بنویسید (۲ تا ۳۰ حرف).');
                return;
            }
            $data = kyc_ack($uid, $data, '✅ دریافت شد');
            kyc_prompt($uid, 'kyc_l2_family', ['name' => $text] + $data,
                "🧾 <b>نام خانوادگی:</b>\n\n" . 'نام خانوادگیت را به فارسی بنویسید.');
            return;

        case 'kyc_l2_family':
            if (!kyc_valid_persian_name($text)) {
                kyc_prompt($uid, 'kyc_l2_family', $data,
                    '❌ نام خانوادگی را به فارسی و درست بنویسید (۲ تا ۳۰ حرف).');
                return;
            }
            $data = kyc_ack($uid, $data, '✅ دریافت شد');
            kyc_prompt($uid, 'kyc_l2_ncode', ['family' => $text] + $data,
                "🔢 <b>کد ملی:</b>\n\n"
                . 'کد ملی ۱۰ رقمی‌ات را بفرستید. کد ملی باید مال خودتان باشد و با کارتت '
                . 'یکی باشد.');
            return;

        case 'kyc_l2_ncode':
            if (!kyc_national_code_ok($text)) {
                kyc_prompt($uid, 'kyc_l2_ncode', $data, "❌ کد ملی معتبر نیست.\n\n"
                    . 'باید ۱۰ رقم باشد و رقم کنترلی درستی داشته باشد. دوباره بفرستید.');
                return;
            }
            $data = kyc_ack($uid, $data, '✅ دریافت شد');
            kyc_prompt($uid, 'kyc_l2_birth', ['ncode' => preg_replace('/\D+/', '',
                fa_digits($text)) ?? ''] + $data,
                "📅 <b>تاریخ تولد:</b>\n\n" . 'مثال: <code>1370/05/03</code>');
            return;

        case 'kyc_l2_birth':
            if (!kyc_birth_ok($text)) {
                kyc_prompt($uid, 'kyc_l2_birth', $data, '❌ تاریخ تولد معتبر نیست. '
                    . 'با این شکل بفرستید: <code>1370/05/03</code>');
                return;
            }
            $data = kyc_ack($uid, $data, '✅ دریافت شد');
            $data['birth'] = str_replace(['-', '.'],
                '/', preg_replace('/\s+/', '', fa_digits($text)) ?? '');
            kyc_ask_phone($uid, $cardId, $data);
            return;

        case 'kyc_l2_phone':
            $phone = '';
            $viaContact = false;
            if (isset($message['contact']['phone_number'])) {
                $contactUid = (int) ($message['contact']['user_id'] ?? 0);
                if ($contactUid !== 0 && $contactUid !== $uid) {
                    kyc_prompt($uid, 'kyc_l2_phone', $data, '❌ این شماره مال حساب خودتان '
                        . 'نیست. شمارهٔ خودتان را بفرستید.');
                    return;
                }
                $phone = kyc_phone_clean((string) $message['contact']['phone_number']);
                $viaContact = $phone !== '';
            } elseif ($text !== '') {
                $phone = kyc_phone_clean($text);
            }
            if ($phone === '') {
                kyc_prompt($uid, 'kyc_l2_phone', $data, '❌ شمارهٔ موبایل معتبر نیست. '
                    . 'باید با ۰۹ شروع شود و ۱۱ رقم باشد.');
                return;
            }
            DB::exec('UPDATE users SET kyc_phone=?, phone=? WHERE tg_id=?',
                [$phone, $phone, $uid]);
            kyc_hide_reply_keyboard($uid, '✅ شماره‌ات ثبت شد' . ($viaContact
                ? "\n" . 'تأیید با کانتکت تلگرام ✅' : ''));
            kyc_send_banner($uid, 2, $cardId, '', ['phone' => $phone,
                'phone_contact' => $viaContact ? 1 : 0] + $data);
            return;

        case 'kyc_l2_photo':
            $photo = kyc_photo_id($message);
            if ($photo === '') {
                kyc_prompt($uid, 'kyc_l2_photo', $data,
                    '📷 لطفاً <b>عکس</b> کارت ملی و کارت بانکی را بفرستید.');
                return;
            }
            kyc_submit_request($uid, 2, $photo, [
                'name' => (string) ($data['name'] ?? ''),
                'family' => (string) ($data['family'] ?? ''),
                'ncode' => (string) ($data['ncode'] ?? ''),
                'birth' => (string) ($data['birth'] ?? ''),
                'phone' => (string) ($data['phone'] ?? ''),
                'phone_contact' => (int) ($data['phone_contact'] ?? 0),
            ], $cardId);
            return;

        case 'kyc_reason':
            State::clear($uid);
            if ($text === '') {
                Tg::send($chat, '❌ دلیل رد را بنویسید.');
                return;
            }
            [$ok, $note] = kyc_admin_review((int) ($data['req_id'] ?? 0), false, $uid, $text);
            Tg::send($chat, ($ok ? '✅ ' : '❌ ') . e($note),
                [[btn('🪪 احراز هویت', 'ad:setg:kyc', null, 'success')]]);
            return;

        case 'kyc_banner_admin':
            $photo = kyc_photo_id($message);
            State::clear($uid);
            if ($photo === '') {
                Tg::send($chat, '❌ عکس نفرستادی. دوباره از «🪪 احراز هویت» امتحان کنید.',
                    [[btn('🪪 احراز هویت', 'ad:setg:kyc', null, 'danger')]]);
                return;
            }
            set_put('kyc_banner_file', $photo);
            Tg::send($chat, '✅ عکس نمونه ذخیره شد.', [[btn('« احراز هویت',
                'ad:setg:kyc', null, 'success')]]);
            return;
    }
    State::clear($uid);
    Tg::send($chat, 'از دکمه‌های روی پیام استفاده کنید یا «لغو» را بزنید.',
        [[btn('🪪 وضعیت احراز هویت', 'kyc:home', null, 'primary')]]);
}

/* ── ۸) دکمه‌های KYC ─────────────────────────────────────────────────────── */

function kyc_callback(int $uid, int|string $chat, int $messageId, array $parts): void
{
    $action = (string) ($parts[1] ?? '');
    $arg = (int) ($parts[2] ?? 0);
    $arg2 = (int) ($parts[3] ?? 0);

    if (in_array($action, ['ok', 'no', 'pending', 'banner', 'resend'], true)
        && !admin_can($uid, 'full')) {
        Tg::send($chat, '⛔️ این بخش فقط برای مالک یا هم‌مالک فعال است.');
        return;
    }

    switch ($action) {
        case 'home':
            screen_kyc($chat, $messageId, $uid);
            return;

        case 'cards':
            screen_kyc_cards($chat, $messageId, $uid);
            return;

        case 'add':
            kyc_ask_card($chat, $uid);
            return;

        case 'cancel':
            kyc_cancel($chat, $uid);
            return;

        case 'up':
            kyc_upgrade($chat, $messageId, $uid, $arg);
            return;

        case 'cardv':
            $card = kyc_card_get($arg);
            if ($card === null || (int) $card['tg_id'] !== $uid) {
                Tg::send($chat, 'این کارت پیدا نشد.',
                    [[btn('💳 کارت‌های من', 'kyc:cards', null, 'danger')]]);
                return;
            }
            if ($card['status'] === 'verified') {
                Tg::send($chat, '✅ این کارت قبلاً احراز شده است.',
                    [[btn('💳 کارت‌های من', 'kyc:cards', null, 'success')]]);
                return;
            }
            State::set($uid, 'kyc_card_terms', ['card_id' => $arg]);
            screen_kyc_terms($chat, $messageId, $uid, 1, $arg);
            return;

        case 'accept':
            $level = max(1, min(KYC_MAX_LEVEL, $arg));
            if ($level === 1) {
                $card = kyc_card_get($arg2);
                if ($card === null || (int) $card['tg_id'] !== $uid) {
                    Tg::send($chat, 'کارت پیدا نشد.',
                        [[btn('💳 کارت‌های من', 'kyc:cards', null, 'danger')]]);
                    return;
                }
                kyc_send_banner($uid, 1, $arg2,
                    kyc_card_mask((string) $card['card_number']));
                return;
            }
            kyc_l2_start($uid, $chat);
            return;

        case 'ok':
            [$ok, $note] = kyc_admin_review($arg, true, $uid);
            Tg::send($chat, ($ok ? '✅ ' : '❌ ') . e($note),
                [[btn('🪪 احراز هویت', 'ad:setg:kyc', null, 'success')]]);
            return;

        case 'no':
            $req = DB::one('SELECT * FROM kyc_requests WHERE id=?', [$arg]);
            if ($req === null || $req['status'] !== 'pending') {
                Tg::send($chat, '❌ این درخواست پیدا نشد یا قبلاً بررسی شده.',
                    [[btn('🪪 احراز هویت', 'ad:setg:kyc', null, 'danger')]]);
                return;
            }
            State::set($uid, 'kyc_reason', ['req_id' => $arg]);
            Tg::send($chat, '📝 <b>دلیل رد درخواست #' . $arg . '</b>' . "\n\n"
                . 'دلیل را بنویس؛ همین متن برای کاربر فرستاده می‌شود.',
                [[btn('🔙 بازگشت', 'ad:setg:kyc', null, 'danger')]]);
            return;

        case 'pending':
            screen_kyc_pending($chat, $messageId);
            return;

        case 'resend':
            kyc_post_admin_card($arg);
            Tg::send($chat, '🔁 کارت درخواست #' . $arg . ' دوباره فرستاده شد.');
            return;

        case 'topics':
            kyc_topics_startup();
            [$okTopics, $noteTopics] = kyc_topics_build();
            Tg::send($chat, ($okTopics ? '✅ ' : '⚠️ ') . e($noteTopics),
                [[btn('« احراز هویت', 'ad:setg:kyc', null, 'success')]]);
            return;

        case 'banner':
            State::set($uid, 'kyc_banner_admin', []);
            Tg::send($chat, '🖼 عکس نمونهٔ کارت (همان بنر مقایسه‌ای) را بفرستید تا '
                . 'در ربات استفاده شود.', [kyc_cancel_btn()]);
            return;
    }
    screen_kyc($chat, $messageId, $uid);
}

/** شروع ارتقا به سطح بعدی */
function kyc_upgrade(int|string $chat, ?int $messageId, int $uid, int $level): void
{
    $level = max(1, min(KYC_MAX_LEVEL, $level));
    $current = kyc_level($uid);
    if ($level > 3) {
        Tg::show($chat, $messageId, 'این سطح هنوز فعال نشده است.',
            [[btn('🔙 بازگشت', 'kyc:home', null, 'danger')]]);
        return;
    }
    if ($level === 1) {
        $cards = kyc_cards($uid);
        if (!$cards) {
            State::set($uid, 'kyc_card', []);
            Tg::show($chat, $messageId, "➕ <b>افزودن کارت</b>\n\n"
                . 'برای احراز سطح ۱ اول باید کارت بانکی‌ات را ثبت کنید.' . "\n\n"
                . 'شمارهٔ ۱۶ رقمی کارتی که می‌خواهید با آن واریز کنید را بفرستید.'
                . "\n\n" . 'کارت باید به نام خودتان باشد.', [kyc_cancel_btn()]);
            return;
        }
        screen_kyc_cards($chat, $messageId, $uid);
        return;
    }
    if ($current < $level - 1) {
        Tg::show($chat, $messageId, '⛔️ برای ' . KYC_LEVEL_TITLES[$level]
            . ' باید اول ' . KYC_LEVEL_TITLES[$level - 1] . ' تأیید شده باشد.',
            [[btn('🪪 وضعیت احراز هویت', 'kyc:home', null, 'danger')]]);
        return;
    }
    if (kyc_pending_request($uid) !== null) {
        Tg::show($chat, $messageId, '⏳ یک درخواست در حال بررسی دارید. تا نتیجه نیاید '
            . 'درخواست تازه ثبت نمی‌شود.',
            [[btn('🔙 بازگشت', 'kyc:home', null, 'danger')]]);
        return;
    }
    screen_kyc_terms($chat, $messageId, $uid, $level, 0);
}

/** فهرست درخواست‌های در انتظار (مدیر) */
function screen_kyc_pending(int|string $chat, ?int $messageId): void
{
    $rows = DB::all("SELECT * FROM kyc_requests WHERE status='pending' ORDER BY id LIMIT 10");
    $text = "🪪 <b>درخواست‌های احراز هویت</b>\n\n";
    if (!$rows) {
        $text .= 'درخواستی در انتظار نیست.';
        Tg::show($chat, $messageId, $text,
            [[btn('« احراز هویت', 'ad:setg:kyc', null, 'danger')]]);
        return;
    }
    $buttons = [];
    foreach ($rows as $row) {
        [$name] = receipt_who((int) $row['tg_id']);
        $text .= '· #' . (int) $row['id'] . ' · ' . e($name) . ' · '
            . KYC_LEVEL_TITLES[(int) $row['level']] . ' · '
            . fa_ts((int) $row['created_at']) . "\n";
        $buttons[] = [btn('#' . (int) $row['id'] . ' · ' . $name,
            'kyc:resend:' . (int) $row['id'])];
    }
    $buttons[] = [btn('« احراز هویت', 'ad:setg:kyc', null, 'danger')];
    Tg::show($chat, $messageId, $text, $buttons);
}

/* ── ۹) تایید/رد مدیر و گزارش دائمی تاپیک ───────────────────────────────── */

function kyc_admin_review(int $reqId, bool $approve, int $adminId, string $reason = ''): array
{
    if (!admin_can($adminId, 'full')) {
        return [false, 'دسترسی ندارید'];
    }
    $req = DB::one('SELECT * FROM kyc_requests WHERE id=?', [$reqId]);
    if ($req === null) {
        return [false, 'درخواست پیدا نشد'];
    }
    if ((string) $req['status'] !== 'pending') {
        return [false, 'این درخواست قبلاً بررسی شده است'];
    }
    $uid = (int) $req['tg_id'];
    $level = max(1, min(KYC_MAX_LEVEL, (int) $req['level']));
    $cardId = (int) ($req['card_id'] ?? 0);
    $card = $cardId > 0 ? kyc_card_get($cardId) : null;
    $mask = $card !== null ? kyc_card_mask((string) $card['card_number']) : '';

    DB::exec('UPDATE kyc_requests SET status=?, reviewed_at=?, reviewed_by=?, reason=? '
        . 'WHERE id=?', [$approve ? 'approved' : 'rejected', now_ts(), $adminId,
        $approve ? '' : $reason, $reqId]);

    if (!$approve) {
        if ($cardId > 0) {
            DB::exec("UPDATE kyc_cards SET status='rejected' WHERE id=?", [$cardId]);
        }
        State::clear($uid);
        $body = "❌ <b>درخواست " . KYC_LEVEL_TITLES[$level] . " تأیید نشد</b>\n\n";
        if ($mask !== '') {
            $body .= '💳 کارت: <code>' . e($mask) . "</code>\n";
        }
        if (trim($reason) !== '') {
            $body .= '📝 دلیل: ' . e($reason) . "\n";
        }
        $body .= "\nمی‌توانید مدارک را درست کنید و از اول بفرستید.";
        support_send_admin_message($adminId, $uid, $body, [
            [btn('🔁 تلاش دوباره', 'kyc:home', null, 'success')],
            [btn('☎️ پشتیبانی', 'menu:support', null, 'primary')],
        ]);
        return [true, 'درخواست رد شد و به کاربر اطلاع داده شد'];
    }

    if ($cardId > 0) {
        DB::exec("UPDATE kyc_cards SET status='verified', level=?, verified_at=?, "
            . 'verified_by=? WHERE id=?', [$level, now_ts(), $adminId, $cardId]);
    }
    kyc_set_level($uid, $level);
    State::clear($uid);

    $head = $mask !== '' ? '✅ کارت <code>' . e($mask) . '</code> تأیید شد.'
        : '✅ مدارکت تأیید شد.';
    support_send_admin_message($adminId, $uid,
        $head . ' از این به بعد می‌توانید با آن واریز کنید.' . "\n"
        . '⬆️ سطحت هم رفت به ' . KYC_LEVEL_TITLES[$level] . ' – سقف واریزت بالا رفت.',
        [[btn('🪪 وضعیت احراز هویت', 'kyc:home', null, 'success')],
         [btn('« خانه', 'home', null, 'danger')]]);

    $userData = user_get($uid) ?? [];
    $payload = json_decode((string) ($req['payload'] ?? ''), true);
    $userData['request'] = $req;
    $userData['payload'] = is_array($payload) ? $payload : [];
    send_kyc_level_report($level, $userData, (string) $req['photo_id'],
        ['id' => $adminId]);

    return [true, 'تأیید شد — سطح ' . $level . ' ثبت و گزارش در تاپیک ارسال شد'];
}

/** کپشن گزارش دائمی هر سطح */
function kyc_report_caption(int $level, array $userData, array $adminInfo): string
{
    $level = max(1, min(KYC_MAX_LEVEL, $level));
    $req = is_array($userData['request'] ?? null) ? $userData['request'] : [];
    $payload = is_array($userData['payload'] ?? null) ? $userData['payload'] : [];
    $uid = (int) ($userData['tg_id'] ?? ($req['tg_id'] ?? 0));
    $uname = trim((string) ($userData['uname'] ?? ''));
    $adminId = (int) ($adminInfo['id'] ?? 0);
    $stamp = fa_ts(now_ts());

    $adminName = trim((string) (user_get($adminId)['name'] ?? ''));
    $adminLine = '👮 تاییدکننده: <code>' . $adminId . '</code>'
        . ($adminName !== '' ? ' · ' . e($adminName) : '');
    $link = $uname !== ''
        ? '<a href="https://t.me/' . e($uname) . '">@' . e($uname) . '</a>'
        : '<a href="tg://user?id=' . $uid . '">پیام به کاربر</a>';

    $text = '🪪 <b>' . KYC_LEVEL_TITLES[$level] . ' — تأیید شد</b>' . "\n"
        . SEP . "\n"
        . "<b>اطلاعات حساب</b>\n"
        . '🆔 شناسه عددی: <code>' . $uid . "</code>\n"
        . '👤 نام پروفایل: ' . e((string) ($userData['name'] ?? '—')) . "\n"
        . '🔗 یوزرنیم: ' . ($uname !== '' ? '@' . e($uname) : '—') . "\n"
        . '📎 لینک کاربر: ' . $link . "\n"
        . '📅 تاریخ ثبت‌نام: ' . fa_ts((int) ($userData['created_at'] ?? 0)) . "\n"
        . SEP . "\n";

    if ($level === 1) {
        $card = kyc_card_get((int) ($req['card_id'] ?? 0));
        $text .= "<b>کارت احرازشده</b>\n"
            . '💳 شماره کارت: <code>'
            . e((string) preg_replace('/\D+/', '', (string) ($card['card_number'] ?? '')))
            . "</code>\n"
            . '🏦 بانک: ' . e((string) ($card['bank'] ?? '—')) . "\n"
            . '📌 وضعیت: تأیید شد ✅' . "\n"
            . '🕒 زمان تأیید: ' . $stamp . "\n"
            . $adminLine;
        return $text;
    }

    $text .= "<b>اطلاعات هویتی</b>\n"
        . '📝 نام: ' . e((string) ($payload['name'] ?? '—')) . "\n"
        . '📝 نام خانوادگی: ' . e((string) ($payload['family'] ?? '—')) . "\n"
        . '🔢 کد ملی: <code>' . e((string) ($payload['ncode'] ?? '—')) . "</code>\n"
        . '📅 تاریخ تولد: ' . e((string) ($payload['birth'] ?? '—')) . "\n"
        . '📱 شماره تماس: ' . e((string) ($payload['phone'] ?? '—'))
        . ' <i>(' . ((int) ($payload['phone_contact'] ?? 0) === 1
            ? 'ارسال با کانتکت تلگرام ✅' : 'ورود دستی') . ")</i>\n\n";

    $cards = kyc_cards($uid);
    if ($cards) {
        $text .= "<b>کارت‌های ثبت‌شده</b>\n";
        foreach ($cards as $card) {
            $text .= '· <code>'
                . e((string) preg_replace('/\D+/', '', (string) $card['card_number']))
                . '</code>'
                . ' — ' . e((string) $card['bank'])
                . ' — ' . ($card['status'] === 'verified' ? 'احرازشده ✅' : 'احراز نشده') . "\n";
        }
    }
    $text .= "\n" . SEP . "\n"
        . '📌 وضعیت: ارتقا به سطح ' . $level . " با موفقیت انجام شد 🚀\n"
        . '🕒 زمان تأیید: ' . $stamp . "\n"
        . $adminLine;
    return $text;
}

/**
 * ارسال دائمی عکس مدرک + کپشن کامل به تاپیک همان سطح.
 * این پیام هیچ‌وقت حذف نمی‌شود (هیچ فراخوانی deleteMessage برای آن وجود ندارد).
 */
function send_kyc_level_report(int $level, array $userData, string $photoFileId,
                               array $adminInfo): int
{
    $chat = report_chat_id();
    if ($chat === '') {
        return 0;
    }
    /* همیشه تاپیک اختصاصی همان سطح؛ اگر ساخته نشد هرگز به General نمی‌رود
       و گزارش کامل برای مدیران در چت خصوصی می‌ماند */
    $thread = kyc_topic_ensure($level);
    $caption = kyc_report_caption($level, $userData, $adminInfo);
    if ($thread <= 0) {
        log_line('warning', 'kyc report has no topic', ['level' => $level]);
        foreach (receipt_targets() as $adminId) {
            $note = '⚠️ <b>تاپیک «' . KYC_TOPIC_TITLES[max(1, min(KYC_MAX_LEVEL, $level))]
                . '» ساخته نشده بود</b>؛ این گزارش در گروه ارسال نشد.' . "\n"
                . 'از ⚙️ تنظیمات → 🪪 احراز هویت → «🧵 ساخت تاپیک‌ها» درستش کنید.'
                . "\n\n";
            if ($photoFileId !== '') {
                Tg::photo($adminId, $photoFileId, $note . $caption);
            } else {
                Tg::send($adminId, $note . $caption);
            }
        }
        return 0;
    }
    if ($photoFileId !== '') {
        $msgId = Tg::photoThread($chat, $photoFileId, $caption, $thread);
        if ($msgId > 0) {
            return $msgId;
        }
        /* اگر تلگرام عکس را نپذیرفت، متن گزارش از دست نرود */
        $sent = Tg::sendThread($chat, $caption . "\n\n<i>عکس مدرک: "
            . e($photoFileId) . '</i>', $thread);
        return (int) $sent;
    }
    return (int) Tg::sendThread($chat, $caption, $thread);
}

function send_kyc_level_1_report(array $userData, string $photoFileId,
                                 array $adminInfo): int
{
    return send_kyc_level_report(1, $userData, $photoFileId, $adminInfo);
}

function send_kyc_level_2_report(array $userData, string $photoFileId,
                                 array $adminInfo): int
{
    return send_kyc_level_report(2, $userData, $photoFileId, $adminInfo);
}


/* ── گروه گزارشات: هر نوع گزارش تاپیک خودش را دارد ─────────────────────── */

const REPORT_KINDS = [
    'general' => '📢 گزارش‌های عمومی',
    'sales'   => '🛒 خریدها',
    'topup'   => '💰 شارژ کیف پول',
    'receipt' => '🧾 رسیدهای کارت‌به‌کارت',
    'usage'   => '⚡️ مصرف و صورت‌حساب',
    'panel'   => '📦 پنل‌ها و تعلیق',
    'users'   => '👥 کاربران',
    'support' => '💬 پشتیبانی',
    'error'   => '⚠️ خطاها',
    'daily'   => '📅 گزارش روزانه',
    'backup'  => '💾 بکاپ',
    'panel_health' => '🩺 کارت سلامت پنل‌ها',
];

/** شناسهٔ گروه گزارشات (یا کانال قدیمی) */
function report_chat_id(): string
{
    $chat = trim(set_get('report_chat'));
    if ($chat === '') {
        $chat = trim(set_get('report_channel'));
    }
    return $chat;
}

function report_topics(): array
{
    $raw = trim(set_get('report_topics'));
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function report_topic_id(string $kind): int
{
    if (!set_bool('report_topics_on', true)) {
        return 0;
    }
    $map = report_topics();
    return (int) ($map[$kind] ?? 0);
}

function report_ready(): bool
{
    return report_chat_id() !== '';
}

/**
 * آیا پنل مدیریت باید قفل باشد؟
 * تنظیم «report_force» (پیش‌فرض روشن) یعنی تا ثبت گروه گزارشات، مدیریت قفل است.
 */
function report_required(): bool
{
    return set_bool('report_force', true) && !report_ready();
}

/**
 * ارسال یک گزارش به تاپیک مربوط خودش (اگر تنظیم نشده باشد، هیچ کاری نمی‌کند).
 * هر گزارش فقط یک بار ارسال می‌شود: متن یکسان در بازهٔ کوتاه تکرار نمی‌شود.
 */
function post_report(string $text, string $kind = 'general'): void
{
    $chat = report_chat_id();
    if ($chat === '') {
        return;
    }
    $fingerprint = md5($kind . '|' . $text);
    $recent = json_decode((string) set_get('report_recent', '[]'), true);
    if (!is_array($recent)) {
        $recent = [];
    }
    if (($recent[$fingerprint] ?? 0) > now_ts() - 120) {
        log_line('debug', 'duplicate report skipped', ['kind' => $kind]);
        return;
    }
    $recent[$fingerprint] = now_ts();
    $recent = array_filter($recent, static fn($ts) => $ts > now_ts() - 600);
    set_put('report_recent', json_encode($recent));
    $thread = report_topic_id($kind) ?: report_topic_id('general');
    $sent = Tg::sendThread($chat, $text, $thread);
    if (!$sent && $thread > 0) {
        Tg::send($chat, $text);
    }
}

function report_status_text(): string
{
    $chat = report_chat_id();
    if ($chat === '') {
        return "🔴 <b>گروه گزارشات تنظیم نشده</b>\n\n"
            . 'بدون این گروه، هیچ گزارشی برایت ارسال نمی‌شود. ' . "\n"
            . 'ربات را در گروهی که «تاپیک‌ها» در آن فعال است عضو و <b>مدیر کل</b> کن، '
            . 'بعد شناسهٔ عددی گروه را همین‌جا بفرستید تا تاپیک هر گزارش ساخته شود.';
    }
    $map = report_topics();
    $lines = '🟢 <b>گروه گزارشات</b>: <code>' . e($chat) . '</code>' . "\n"
        . 'تاپیک‌ها: ' . fa_digits(count($map)) . ' از ' . fa_digits(count(REPORT_KINDS)) . "\n\n";
    foreach (REPORT_KINDS as $kind => $title) {
        $thread = (int) ($map[$kind] ?? 0);
        $lines .= ($thread > 0 ? '✅ ' : '▫️ ') . $title
            . ($thread > 0 ? ' <code>#' . $thread . '</code>' : ' — ساخته نشده') . "\n";
    }
    return $lines;
}

/** شناسهٔ گروه باید عددی و از نوع سوپرگروه باشد (با -100 شروع شود). */
function report_group_id_check(string $raw): array
{
    $chat = trim(preg_replace('/\s+/', '', $raw) ?? '');
    if ($chat === '') {
        return [false, 'شناسهٔ گروه خالی بود؛ عدد گروه را بفرستید.'];
    }
    if (preg_match('/^-?\d+$/', $chat) !== 1) {
        return [false, 'شناسه باید فقط عدد باشد (بدون فاصله و حرف). مثال: <code>-1003861909935</code>'];
    }
    if (!preg_match('/^-100\d{6,}$/', $chat)) {
        return [false, 'شناسهٔ سوپرگروه همیشه با <code>-100</code> شروع می‌شود. '
            . 'دستور <code>/getgroupid@myidbot</code> را داخل گروه بفرستید و همان عدد را کپی کنید.'];
    }
    return [true, ''];
}

/**
 * ثبت گروه گزارشات: اعتبارسنجی → پیام تست → ذخیره → ساخت تاپیک‌ها.
 * خروجی: [موفق, متن]
 */
function report_group_setup(string $raw): array
{
    [$idOk, $idWhy] = report_group_id_check($raw);
    if (!$idOk) {
        return [false, $idWhy];
    }
    $chat = trim(preg_replace('/\s+/', '', $raw) ?? '');
    $info = Tg::getChat($chat);
    if ($info === null) {
        return [false, "گروه پیدا نشد.\n\n"
            . '۱) ربات را عضو گروه کنید.' . "\n"
            . '۲) ربات را <b>مدیر کامل (Administrator)</b> کنید.' . "\n"
            . 'بعد شناسهٔ عددی گروه (مثل <code>-1003861909935</code>) را بفرستید.'];
    }
    $type = (string) ($info['type'] ?? '');
    if (!in_array($type, ['group', 'supergroup'], true)) {
        return [false, 'این شناسه مربوط به گروه نیست؛ شناسهٔ گروه گزارشات را بفرستید.'];
    }
    /* پیام تست، قبل از هر ذخیره‌ای: بدون آن معلوم نیست ربات واقعاً می‌تواند بنویسد */
    $tested = Tg::send($chat, '✅ <b>اتصال ربات به گروه گزارشات با موفقیت تایید شد.</b>' . "\n"
        . 'از این پس خریدها، رسیدها، شارژها، مصرف، تعلیق‌ها و خطاها همین‌جا ارسال می‌شوند.');
    if (!$tested) {
        return [false, "ربات نتوانست در گروه پیام بفرستد.\n\n"
            . 'ربات را عضو گروه کنید و دسترسی <b>مدیر کامل</b> (ارسال پیام) بدهید.'];
    }
    set_put('report_chat', $chat);
    if (trim(set_get('backup_chat')) === '') {
        set_put('backup_chat', $chat);
    }
    $title = (string) ($info['title'] ?? $chat);
    $note = '';
    if (empty($info['is_forum'])) {
        /* تاپیک پیشنهادی است، نه الزامی: بدون تاپیک همه‌چیز در یک جریان می‌رود */
        set_put('report_topics', '[]');
        $note = 'تاپیک‌ها (Topics) در این گروه فعال نیست؛ گزارش‌ها در جریان اصلی گروه '
            . 'ارسال می‌شوند. اگر می‌خواهید هر گزارش تاپیک جدا داشته باشد، از تنظیمات گروه '
            . 'حالت تاپیک را روشن کنید و دوباره شناسه را بفرستید.';
    } else {
        [$okTopics, $noteTopics] = report_topics_build();
        $note = $noteTopics;
        if (!$okTopics) {
            $note .= "\n" . 'گروه ثبت شد؛ تاپیک‌ها را بعداً با «🔁 ساخت تاپیک‌های باقی‌مانده» بسازید.';
        }
    }
    log_line('info', 'report group bound', ['chat' => $chat]);
    return [true, '✅ گروه گزارشات ثبت شد: <b>' . e($title) . '</b>'
        . "\n<code>" . e($chat) . "</code>\n\n" . $note];
}

/** ساخت تاپیک‌های گزارش که هنوز ساخته نشده‌اند. خروجی: [موفق, متن] */
function report_topics_build(): array
{
    $chat = report_chat_id();
    if ($chat === '') {
        return [false, 'اول گروه گزارشات را ثبت کنید.'];
    }
    $map = report_topics();
    $created = 0;
    $failed = 0;
    foreach (REPORT_KINDS as $kind => $title) {
        if ((int) ($map[$kind] ?? 0) > 0) {
            continue;
        }
        $thread = Tg::createTopic($chat, $title);
        if ($thread > 0) {
            $map[$kind] = $thread;
            $created++;
            Tg::sendThread($chat, 'این تاپیک مخصوص «' . $title . '» است.', $thread);
        } else {
            $failed++;
        }
    }
    set_put('report_topics', json_encode($map, JSON_UNESCAPED_UNICODE));
    if (!$map) {
        return [false, 'هیچ تاپیکی ساخته نشد؛ مطمئن شو ربات در گروه مدیر است.'];
    }
    $text = 'تاپیک‌های آماده: ' . fa_digits(count($map)) . ' عدد'
        . ($created > 0 ? ' · تازه ساخته شد: ' . fa_digits($created) : '')
        . ($failed > 0 ? ' · ناموفق: ' . fa_digits($failed) : '');
    return [$failed === 0, $text];
}

/* ── بکاپ خودکار: هر ۲۴ ساعت، به گروه بکاپ، بدون ماندن روی سرور ────────── */

/** گرفتن یک عکس لحظه‌ای از دیتابیس. خروجی: [مسیر یا '', خطا] */
function backup_ext(): string
{
    $ext = preg_replace('/[^a-z0-9]/', '', mb_strtolower(set_get('backup_ext', 'panelbak'))) ?: 'panelbak';
    return $ext;
}

/**
 * بررسی معتبر بودن فایل بکاپ: باید پسوند خودِ ربات را داشته باشد و
 * محتوایش gzip (یا مستقیم sqlite) باشد.
 * خروجی: [ok, پیام, مسیر فایل sqlite موقت]
 */
function backup_unpack(string $path): array
{
    if (!is_file($path)) {
        return [false, 'فایل پیدا نشد: ' . $path, ''];
    }
    $ext = mb_strtolower(pathinfo($path, PATHINFO_EXTENSION));
    /* فرمت استاندارد و تاریخ‌دار: sibil-backup-YYYY-MM-DD.sqlite3
       پسوند قدیمی (.panelbak) هم برای بکاپ‌های قبلی پذیرفته می‌شود. */
    if (!in_array($ext, [backup_ext(), 'sqlite3', 'sqlite', 'db'], true)) {
        return [false, 'این فایل بکاپ این ربات نیست. فایل '
            . '<code>sibil-backup-YYYY-MM-DD.sqlite3</code> یا .' . backup_ext()
            . ' را بفرستید (پسوند فایل: ' . ($ext !== '' ? $ext : '—') . ').', ''];
    }
    $payload = @file_get_contents($path);
    if ($payload === false || $payload === '') {
        return [false, 'فایل بکاپ خالی است.', ''];
    }
    $data = $payload;
    if (str_starts_with($payload, "\x1f\x8b")) {
        $data = function_exists('gzdecode') ? @gzdecode($payload) : false;
        if ($data === false) {
            return [false, 'فایل بکاپ سالم نیست (باز کردن gzip انجام نشد).', ''];
        }
    }
    if (!str_starts_with($data, "SQLite format 3")) {
        return [false, 'محتوای فایل بکاپ، دیتابیس این ربات نیست.', ''];
    }
    $temp = sys_get_temp_dir() . '/panel-restore-' . bin2hex(random_bytes(4)) . '.sqlite3';
    if (@file_put_contents($temp, $data) === false) {
        return [false, 'نوشتن فایل موقت انجام نشد.', ''];
    }
    return [true, '', $temp];
}

/**
 * سلامت دیتابیس برای کپشن بکاپ: integrity_check + شمارش جدول‌های مهم.
 * خروجی: ['ok' => bool, 'integrity' => string, 'counts' => array]
 */
function backup_health(): array
{
    $integrity = 'unknown';
    try {
        $integrity = (string) DB::val('PRAGMA integrity_check', [], 'unknown');
    } catch (Throwable $ex) {
        $integrity = 'error: ' . $ex->getMessage();
    }
    $counts = [];
    foreach (['users', 'panels', 'orders', 'payments', 'receipts', 'wallet_tx',
              'kyc_cards', 'kyc_requests'] as $table) {
        try {
            $counts[$table] = (int) DB::val('SELECT COUNT(*) FROM ' . $table, [], 0);
        } catch (Throwable $ex) {
            $counts[$table] = -1;
        }
    }
    return ['ok' => $integrity === 'ok', 'integrity' => $integrity, 'counts' => $counts];
}

function backup_snapshot(): array
{
    $source = db_path();
    if (!is_file($source)) {
        return ['', 'فایل دیتابیس پیدا نشد.'];
    }
    $raw = sys_get_temp_dir() . '/panel-raw-' . date('Ymd-Hi') . '-'
        . bin2hex(random_bytes(3)) . '.sqlite3';
    try {
        DB::pdo()->exec("VACUUM INTO " . DB::pdo()->quote($raw));
    } catch (Throwable $ex) {
        if (!@copy($source, $raw)) {
            return ['', 'کپی دیتابیس انجام نشد: ' . $ex->getMessage()];
        }
    }
    if (!is_file($raw)) {
        return ['', 'ساخت فایل بکاپ انجام نشد.'];
    }
    /* فایل استاندارد و بازشو با sqlite3: sibil-backup-YYYY-MM-DD.sqlite3 */
    $target = backup_temp_path();
    if (!@copy($raw, $target)) {
        @unlink($raw);
        return ['', 'ساخت فایل بکاپ انجام نشد.'];
    }
    @unlink($raw);
    @chmod($target, 0600);
    return [$target, ''];
}

/** ارسال بکاپ به گروه و پاک کردن فایل از سرور */
function backup_send(string $caption = '', bool $force = false): array
{
    $last = (int) set_get('last_backup_at', '0');
    if (!$force && $last > 0 && (now_ts() - $last) < 300) {
        return [true, 'همین چند لحظه پیش یک بکاپ ارسال شد؛ برای جلوگیری از تکرار انجام نشد.'];
    }
    [$path, $error] = backup_snapshot();
    if ($path === '') {
        return [false, $error];
    }
    $size = (int) filesize($path);
    $chat = trim(set_get('backup_chat'));
    if ($chat === '') {
        $chat = report_chat_id();
    }
    if ($chat === '') {
        @unlink($path);
        return [false, 'گروه بکاپ تنظیم نشده؛ فایل روی سرور نگه داشته نشد و پاک شد.'];
    }
    $thread = report_topic_id('backup');
    $health = backup_health();
    $text = ($caption !== '' ? $caption . "\n" : '')
        . '💾 <b>بکاپ ' . e(brand()) . '</b>' . "\n" . SEP . "\n"
        . '📅 ' . fa_date_only(now_ts()) . ' → ⏰ ' . fa_time_only(now_ts()) . "\n"
        . '📦 حجم: ' . fa_digits(round($size / 1024, 1)) . ' کیلوبایت' . "\n"
        . '🩺 سلامت دیتابیس: ' . ($health['ok'] ? 'سالم ✅' : 'هشدار ⚠️ ('
            . e($health['integrity']) . ')') . "\n"
        . '👥 کاربر: ' . fa_digits($health['counts']['users'] ?? 0)
        . ' · 📦 پنل: ' . fa_digits($health['counts']['panels'] ?? 0)
        . ' · 🧾 رسید: ' . fa_digits($health['counts']['receipts'] ?? 0) . "\n"
        . '🪪 احراز: ' . fa_digits($health['counts']['kyc_cards'] ?? 0) . "\n"
        . SEP . "\n"
        . '<i>فقط داده است، بدون سورس. برای بازگردانی کافی است همین فایل را '
        . 'کنار سورس ربات بگذار و اجرا کن؛ همهٔ حساب‌ها، موجودی‌ها و پنل‌ها '
        . 'برمی‌گردند.</i>';
    $okSend = Tg::document($chat, $path, $text, $thread);
    @unlink($path);
    /* فایل تنظیمات هم کنار بکاپ می‌رود تا بازگردانی، کامل باشد */
    if ($okSend && backup_with_env()) {
        $envFile = env_file_path();
        if (is_file($envFile)) {
            $envCopy = backup_env_temp_path();
            if (@copy($envFile, $envCopy)) {
                Tg::document($chat, $envCopy,
                    '⚙️ <b>فایل تنظیمات (.env)</b>' . "\n" . SEP . "\n"
                    . 'این فایل کلید ربات و تنظیمات اتصال است؛ همراه بکاپ '
                    . date('Y-m-d') . " نگهش دارید.\n"
                    . '<i>دسترسی: فقط اعضای همین گروه. برای خاموش‌کردن این فایل: '
                    . 'تنظیمات → بکاپ → ارسال فایل تنظیمات.</i>', $thread);
                @unlink($envCopy);
            }
        }
    }
    if ($okSend) {
        set_put('last_backup_at', (string) now_ts());
        return [true, '✅ بکاپ ارسال شد (' . fa_digits(round($size / 1024, 1)) . ' کیلوبایت).'];
    }
    return [false, 'ارسال بکاپ به گروه انجام نشد؛ ربات باید در گروه مدیر باشد.'];
}

/** اگر زمانش رسیده باشد، بکاپ خودکار می‌گیرد */
/**
 * بکاپ خودکار: هر روز رأس ساعت ۰۰:۰۰ به وقت ایران یک‌بار.
 * اگر ربات ساعت ۰۰:۰۰ روشن نبود، اولین باری که بیدار شد همان روز جبران می‌کند
 * (چون مبنا «شروع امروز» است، نه فاصلهٔ ۲۴ ساعته از آخرین بکاپ).
 */
function backup_due(): bool
{
    if (!set_bool('backup_on', true)) {
        return false;
    }
    $hour = max(0, min(23, set_int('backup_at_hour', 0)));
    $nowLocal = (int) (now_ts() + IRAN_OFFSET);
    $todayAnchor = $nowLocal - ($nowLocal % DAY) - (int) IRAN_OFFSET + $hour * 3600;
    $last = (int) set_get('last_backup_at', '0');
    if ($last >= $todayAnchor) {
        return false;
    }
    /* ساعت بیدارباش هم رسیده باشد */
    return now_ts() >= $todayAnchor;
}

function maybe_backup(): void
{
    if (!backup_due()) {
        return;
    }
    $hour = max(0, min(23, set_int('backup_at_hour', 0)));
    [$ok, $note] = backup_send('بکاپ خودکار روزانه — ساعت '
        . sprintf('%02d:00', $hour) . ' به وقت ایران');
    log_line($ok ? 'info' : 'warning', 'backup: ' . $note);
    if (!$ok) {
        set_put('last_backup_at', (string) now_ts());
        post_report('⚠️ <b>بکاپ خودکار انجام نشد</b>' . "\n" . e($note), 'error');
    }
}

