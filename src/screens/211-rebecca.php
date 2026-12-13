<?php
declare(strict_types=1);

/* 21.1) مدیریت پنل Rebecca در ربات
 *
 * نقش‌ها روی پنل ربکا ساخته می‌شوند (نه موقع ساخت محصول) و هنگام ساخت محصول
 * فقط انتخاب می‌شوند. هر نقش = نام + دسترسی‌ها + سرویس‌های مجاز + سقف سرعت/IP.
 * همهٔ کلیدهای خاموش/روشن در یک پیام و با دکمه‌های شیشه‌ای انجام می‌شود.
 */

function rb_panel( int $panelId): ?array
{
    $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
    return $row === null ? null : $row;
}

function rb_perm_label(string $code): string
{
    $map = rb_permission_catalog();
    return $map[$code][0] ?? $code;
}

/* ------------------------------------------------------------------ screens */

/** نمایش صفحه‌های نقش با حفظ دکمهٔ «بازگشت»ِ خودِ صفحه. */
function rb_show(int|string $chat, ?int $messageId, string $text, array $rows): void
{
    $GLOBALS['kb_keep_back'] = true;
    try {
        Tg::show($chat, $messageId, $text, $rows);
    } finally {
        $GLOBALS['kb_keep_back'] = false;
    }
}



function screen_rb_panel(int|string $chat, ?int $messageId, int $panelId): void
{
    $panel = rb_panel($panelId);
    if ($panel === null) {
        Tg::show($chat, $messageId, 'پنل پیدا نشد.', [[btn('« پنل‌ها', 'ad:panel', null, 'danger')]]);
        return;
    }
    $GLOBALS['wallet_status_timeout'] = 8;
    try {
        screen_rb_panel_body($panel, $chat, $messageId);
    } finally {
        unset($GLOBALS['wallet_status_timeout']);
    }
}

function screen_rb_panel_body(array $panel, int|string $chat, ?int $messageId): void
{
    $panelId = (int) $panel['id'];
    [$okTest, $note] = panel_test($panel);
    $roles = rb_roles_all($panelId);
    $services = rb_panel_services($panel);
    $text = '🟣 <b>' . e((string) $panel['name']) . "</b>\n\n"
        . '🌐 آدرس: <code>' . e((string) $panel['url']) . "</code>\n"
        . '🔑 کلید API: ' . (trim((string) ($panel['api_key'] ?? '')) !== ''
            ? '<code>' . e(mb_substr((string) $panel['api_key'], 0, 12)) . '…</code>' : '<i>ثبت نشده</i>') . "\n"
        . '🔗 مسیر ورود مشتری: <code>' . e(panel_dashboard_path_normalize((string) ($panel['dashboard_path'] ?? '/dashboard/')) ?? '/dashboard/') . "</code>\n"
        . '🧪 وضعیت: ' . ($okTest ? '✅ ' : '❌ ') . e(mb_substr(str_replace("\n", ' · ', $note), 0, 120)) . "\n"
        . '🎭 نقش‌های تعریف‌شده: <b>' . fa_digits(count($roles)) . "</b>\n"
        . '🧩 سرویس‌های پنل: <b>' . fa_digits(count($services)) . "</b>\n\n"
        . '<i>ربکا نقشِ API ندارد؛ نقش‌ها همان‌جا که هستی ساخته می‌شوند و موقع ساخت محصول انتخاب می‌شوند.</i>';
    $buttons = [[btn('🎭 نقش‌های این پنل', 'ad:rb:roles:' . $panelId, null, 'success')],
                [btn('🧪 تست اتصال', 'ad:rb:test:' . $panelId),
                 btn('🔄 خواندن سرویس‌ها', 'ad:rb:svc:' . $panelId)],
                [btn('🔑 تغییر کلید API', 'ad:rb:creds:' . $panelId),
                 btn('🔗 مسیر ورود', 'ad:rb:path:' . $panelId)],
                [btn('« پنل‌ها', 'ad:panel', null, 'danger')]];
    rb_show($chat, $messageId, $text, $buttons);
}
function screen_rb_roles(int|string $chat, ?int $messageId, int $panelId): void
{
    $panel = rb_panel($panelId);
    if ($panel === null) {
        Tg::show($chat, $messageId, 'پنل پیدا نشد.', [[btn('« پنل‌ها', 'ad:panel', null, 'danger')]]);
        return;
    }
    $roles = rb_roles_all($panelId);
    $text = '🎭 <b>نقش‌های من</b> — ' . e((string) $panel['name']) . "\n"
        . SEP . "\n";
    if (!$roles) {
        $text .= "هنوز نقشی اضافه نکرده‌ای.\n"
            . '<i>«➕ افزودن نقش» را بزن.</i>';
    } else {
        foreach ($roles as $role) {
            $perms = count(rb_role_permission_keys($role));
            $services = count(rb_role_service_ids($role));
            $text .= '#' . fa_digits((int) $role['id']) . ' ' . rb_role_title($role) . "\n"
                . '   🔑 ' . fa_digits($perms) . ' / ' . fa_digits(count(rb_permission_catalog()))
                . ' دسترسی · 🧩 ' . ($services > 0 ? fa_digits($services) : 'همه')
                . ' سرویس · ⚡ ' . ((int) $role['speed_limit'] > 0
                    ? fa_digits((int) $role['speed_limit']) . ' مگ' : 'نامحدود')
                . ' · 📱 ' . ((int) $role['ip_limit'] > 0
                    ? fa_digits((int) $role['ip_limit']) . ' دستگاه' : 'نامحدود') . "\n";
        }
    }
    $buttons = [];
    foreach ($roles as $role) {
        $buttons[] = [btn('🎭 ' . rb_clip((string) $role['name'], 30),
            'ad:rb:role:' . $panelId . ':' . $role['id'])];
    }
    $need = rb_roles_need_align($panelId);
    if ($need !== []) {
        $buttons[] = [btn('♻️ همسان‌سازی ' . fa_digits(count($need)) . ' نقش با نقش اصلی پنل',
            'ad:rb:alignask:' . $panelId, null, 'primary')];
    }
    $buttons[] = [btn('➕ افزودن نقش', 'ad:rb:roleadd:' . $panelId, null, 'success')];
    $buttons[] = [btn('بازگشت به پنل', 'ad:rb:' . $panelId, null, 'danger')];
    rb_show($chat, $messageId, $text, $buttons);
}

/** «افزودن نقش» — سه نقش آمادهٔ ربکا + نقش سفارشی. */
function screen_rb_role_new(int|string $chat, ?int $messageId, int $panelId): void
{
    $text = '➕ <b>افزودن نقش</b>' . "\n" . SEP . "\n"
        . 'ربکا سه نقش آماده دارد. روی هرکدام بزنی، همان لحظه با دسترسی‌های '
        . "پیش‌فرض خودِ ربکا اضافه می‌شود.\n\n";
    foreach (rb_base_presets() as $base => $meta) {
        $text .= $meta['emoji'] . ' <b>' . $meta['label'] . '</b> — ' . $meta['note']
            . ' <i>(' . fa_digits(count($meta['keys'])) . ' دسترسی)</i>' . "\n";
    }
    $text .= "\n🛠 <b>نقش سفارشی</b> — از یکی از این سه شروع می‌کنی و همهٔ "
        . 'تنظیم‌هایش را خودت می‌چینی.';
    $buttons = [
        [btn('👤 معمولی', 'ad:rb:radd:' . $panelId . ':standard', null, 'success'),
         btn('🛡 سودو', 'ad:rb:radd:' . $panelId . ':sudo', null, 'success')],
        [btn('👑 دسترسی کامل', 'ad:rb:radd:' . $panelId . ':full_access', null, 'success')],
        [btn('🛠 نقش سفارشی', 'ad:rb:rcustom:' . $panelId)],
        [btn('بازگشت به نقش‌ها', 'ad:rb:roles:' . $panelId, null, 'danger')],
    ];
    rb_show($chat, $messageId, $text, $buttons);
}

/** انتخاب نقش پایه برای «نقش سفارشی». */
function screen_rb_role_custom(int|string $chat, ?int $messageId, int $panelId, int $roleId = 0): void
{
    $text = '🛠 <b>نقش سفارشی</b>' . "\n" . SEP . "\n"
        . 'چه نقشی را می‌خواهی سفارشی‌سازی کنی؟' . "\n";
    foreach (rb_base_presets() as $base => $meta) {
        $text .= $meta['emoji'] . ' <b>' . $meta['label'] . '</b> — ' . $meta['note']
            . ' <i>(' . fa_digits(count($meta['keys'])) . ' دسترسی)</i>' . "\n";
    }
    $text .= "\n" . '<i>همان نقش با دسترسی‌های پیش‌فرضش اضافه می‌شود و بعد همهٔ '
        . 'تنظیم‌هایش در یک پیام برایت باز می‌شود.</i>';
    $rows = [];
    foreach (rb_base_presets() as $base => $meta) {
        $rows[] = [btn($meta['emoji'] . ' ' . $meta['label'],
            'ad:rb:rcadd:' . $panelId . ':' . $base)];
    }
    $rows[] = [btn('بازگشت به افزودن نقش', 'ad:rb:roleadd:' . $panelId, null, 'danger')];
    rb_show($chat, $messageId, $text, $rows);
}

/** ساخت نقش از یک نقش پایه (بدون پرسیدن نام). */
function rb_role_create_from_base(int $panelId, string $base, string $name = '',
                                  string $kind = 'preset', int $speed = 0, int $ip = 0,
                                  array $services = []): int
{
    $meta = rb_base_presets()[$base] ?? rb_base_presets()['standard'];
    $roleName = trim($name);
    if ($roleName === '' && $kind === 'preset') {
        $roleName = rb_preset_next_name($panelId, (string) $meta['label']);
    }
    $services = array_values(array_unique(array_map('intval', $services)));
    return (int) DB::exec('INSERT INTO rb_roles(panel_id, name, role, permissions, services, '
        . 'users_limit, speed_limit, ip_limit, note, active, created_at) VALUES(?,?,?,?,?,?,?,?,?,1,?)',
        [$panelId, mb_substr($roleName, 0, 60), $base,
         json_encode(rb_role_template_keys($panelId, $base), JSON_UNESCAPED_UNICODE),
         json_encode($services), 0, max(0, $speed), max(0, $ip), $kind, now_ts()]);
}

/** نقش‌هایی که از نقش آماده ساخته شده‌اند ولی ماتریسشان با پنل یکی نیست. */
function rb_roles_need_align(int $panelId): array
{
    /* اگر از آخرین همسان‌سازی، قالب پنل تازه‌تر نشده باشد مزاحم نشو؛
       وگرنه هر ویرایش دستیِ کاربر دوباره «همسان‌سازی» را جلو می‌آورد. */
    $aligned = (int) set_int('rb_aligned_' . $panelId, 0);
    $stamp = (int) set_int('rb_tpl_stamp_' . $panelId, 0);
    if ($aligned > 0 && $aligned >= $stamp) {
        return [];
    }
    $out = [];
    foreach (rb_roles_all($panelId) as $role) {
        if (!rb_role_is_preset($role)) {
            continue;
        }
        $want = rb_role_template_keys($panelId, (string) ($role['role'] ?? 'standard'));
        $have = rb_role_permission_keys($role);
        $a = array_values(array_unique($want));
        $b = array_values(array_unique($have));
        sort($a);
        sort($b);
        if ($a !== $b) {
            $out[(int) $role['id']] = $role;
        }
    }
    return $out;
}

/** یکسان‌سازی ماتریس نقش‌های آماده با نقش اصلی همان پنل. */
function rb_roles_align(int $panelId): int
{
    $done = 0;
    foreach (rb_roles_need_align($panelId) as $role) {
        $keys = rb_role_template_keys($panelId, (string) ($role['role'] ?? 'standard'));
        DB::exec('UPDATE rb_roles SET permissions=? WHERE id=?',
            [json_encode($keys, JSON_UNESCAPED_UNICODE), (int) $role['id']]);
        $done++;
    }
    set_put('rb_aligned_' . $panelId, (string) now_ts());
    return $done;
}

/** نام بعدی یک نقش آماده: «معمولی»، «معمولی ۲»، «معمولی ۳» … (همان نقش چند بار مجاز است) */
function rb_preset_next_name(int $panelId, string $label): string
{
    $used = 0;
    foreach (DB::all('SELECT name FROM rb_roles WHERE panel_id=?', [$panelId]) as $row) {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === $label || str_starts_with($name, $label . ' ')) {
            $used++;
        }
    }
    return $used === 0 ? $label : $label . ' ' . fa_digits($used + 1);
}

/* --------------------------------- نقش آماده با سه پرسش (IP / سرعت / سرویس) */

function rb_preset_state(int $uid, int $panelId, string $base): array
{
    $state = State::get($uid);
    if (($state['state'] ?? '') !== 'rb_preset') {
        return ['panel_id' => $panelId, 'base' => $base, 'ip' => 0, 'speed' => 0, 'services' => []];
    }
    $d = (array) $state['data'];
    if ((int) ($d['panel_id'] ?? 0) !== $panelId || (string) ($d['base'] ?? '') !== $base) {
        return ['panel_id' => $panelId, 'base' => $base, 'ip' => 0, 'speed' => 0, 'services' => []];
    }
    return $d + ['ip' => 0, 'speed' => 0, 'services' => []];
}

function rb_preset_save_state(int $uid, array $d): void
{
    State::set($uid, 'rb_preset', $d);
}

function rb_preset_view(int $panelId, string $base, array $d): array
{
    $panel = rb_panel($panelId);
    $meta = rb_base_presets()[$base] ?? rb_base_presets()['standard'];
    $ip = max(0, (int) ($d['ip'] ?? 0));
    $speed = max(0, (int) ($d['speed'] ?? 0));
    $services = array_values(array_filter(array_map('intval', (array) ($d['services'] ?? []))));
    $name = rb_preset_next_name($panelId, (string) $meta['label']);
    /* ماتریس دسترسی از خودِ پنل خوانده می‌شود (کش ۱۲ ساعته) */
    $keys = rb_role_template_keys($panelId, (string) $base);
    $text = $meta['emoji'] . ' <b>افزودن نقش ' . e((string) $meta['label']) . '</b>' . "\n" . SEP . "\n"
        . '🔑 دسترسی‌ها: <b>' . fa_digits(count($keys)) . '</b> از '
        . fa_digits(count(rb_permission_catalog())) . "\n"
        . '<i>همان ماتریسی که نقش «' . e((string) $meta['label'])
        . '» در خودِ پنل دارد — مستقیم از پنل خوانده شد.</i>' . "\n" . SEP . "\n"
        . '⚡ سقف سرعت هر کاربر: <b>' . ($speed > 0 ? fa_digits($speed) . ' مگابیت' : 'نامحدود') . "</b>\n"
        . '📱 محدودیت IP: <b>' . ($ip > 0 ? fa_digits($ip) . ' دستگاه' : 'نامحدود') . "</b>\n"
        . '🧩 سرویس‌ها: <b>' . ($services === [] ? 'همه' : fa_digits(count($services)) . ' انتخاب‌شده') . "</b>\n"
        . '🏷 نام این نقش: <b>' . e($name) . "</b>\n" . SEP . "\n"
        . '<i>همین نقش آماده را می‌توانی چند بار بسازی؛ هر بار با سرعت/IP/سرویسِ خودش '
        . 'و نامش خودکار «' . e((string) $meta['label']) . ' ۲» می‌شود.</i>';
    $rows = [
        [rb_btn_state('⚡ سقف سرعت' . ($speed > 0 ? ' · ' . fa_digits($speed) . ' مگ' : ' · نامحدود'),
            'ad:rb:pr:' . $panelId . ':' . $base . ':speed', $speed > 0)],
        [rb_btn_state('📱 محدودیت IP' . ($ip > 0 ? ' · ' . fa_digits($ip) . ' دستگاه' : ' · نامحدود'),
            'ad:rb:pr:' . $panelId . ':' . $base . ':ip', $ip > 0)],
        [btn('🧩 انتخاب سرویس‌ها'
            . ($services === [] ? ' · همه' : ' · ' . fa_digits(count($services))),
            'ad:rb:pr:' . $panelId . ':' . $base . ':svpg', null,
            $services === [] ? 'primary' : 'success')],
        [btn('🔁 خواندن دوبارهٔ دسترسی‌ها از پنل',
            'ad:rb:pr:' . $panelId . ':' . $base . ':tpl', null, 'primary')],
        [btn('💾 ساخت نقش', 'ad:rb:pr:' . $panelId . ':' . $base . ':save', null, 'success')],
        [btn('بازگشت به افزودن نقش', 'ad:rb:roleadd:' . $panelId, null, 'danger')],
    ];
    return ['text' => $text, 'buttons' => $rows];
}

function screen_rb_preset(int|string $chat, ?int $messageId, int $panelId, string $base): void
{
    $uid = (int) (is_numeric($chat) ? $chat : 0);
    $d = rb_preset_state($uid, $panelId, $base);
    $view = rb_preset_view($panelId, $base, $d);
    rb_show($chat, $messageId, $view['text'], $view['buttons']);
}

/** صفحهٔ انتخاب سرویس‌های نقش آماده (چند انتخابی، خالی = همه) */
function rb_preset_services_view(int $panelId, string $base, array $d): array
{
    $panel = rb_panel($panelId);
    $meta = rb_base_presets()[$base] ?? rb_base_presets()['standard'];
    $services = array_values(array_filter(array_map('intval', (array) ($d['services'] ?? []))));
    $all = $panel !== null ? rb_panel_services($panel) : [];
    $text = '🧩 <b>سرویس‌های نقش ' . e((string) $meta['label']) . '</b>' . "\n" . SEP . "\n"
        . 'این نقش اجازهٔ ساخت و فروش کدام سرویس‌های پنل را دارد.' . "\n"
        . '🔑 انتخاب‌شده: <b>' . fa_digits(count($services)) . '</b> از ' . fa_digits(count($all)) . "\n"
        . '<i>✅ = مجاز · ❌ = خارج از دسترس. اگر هیچ‌کدام سبز نباشد، همهٔ سرویس‌ها مجازند.</i>';
    $rows = [];
    foreach ($all as $svc) {
        $on = in_array((int) $svc['id'], $services, true);
        $rows[] = [rb_btn_state(($on ? '✅ ' : '❌ ') . rb_clip(rb_service_label($svc), 28),
            'ad:rb:pr:' . $panelId . ':' . $base . ':sv:' . (int) $svc['id'], $on, 'danger')];
    }
    if ($all === []) {
        $rows[] = [btn('🔁 خواندن سرویس‌ها از پنل', 'ad:rb:svc:' . $panelId)];
    }
    $rows[] = [btn('💾 ساخت نقش', 'ad:rb:pr:' . $panelId . ':' . $base . ':save', null, 'success')];
    $rows[] = [btn('بازگشت به تنظیمات نقش', 'ad:rb:pr:' . $panelId . ':' . $base . ':form', null, 'danger')];
    return ['text' => $text, 'buttons' => $rows];
}

function screen_rb_preset_services(int|string $chat, ?int $messageId, int $panelId, string $base): void
{
    $uid = (int) (is_numeric($chat) ? $chat : 0);
    $d = rb_preset_state($uid, $panelId, $base);
    $view = rb_preset_services_view($panelId, $base, $d);
    rb_show($chat, $messageId, $view['text'], $view['buttons']);
}

/** نقشِ آمادهٔ ربکا (بدون دست‌کاری) یا سفارشی؟ */
function rb_role_is_preset(array $role): bool
{
    return (string) ($role['note'] ?? '') === 'preset';
}

/** عنوان یک نقش: «🛡 سودو — نام کاربر» */
function rb_role_title(array $role): string
{
    $name = trim((string) ($role['name'] ?? ''));
    $base = rb_base_label((string) ($role['role'] ?? 'standard'));
    if (rb_role_is_preset($role)) {
        /* نقش آمادهٔ ربکا: فقط نام خودِ نقش پایه */
        return $base;
    }
    return $name !== '' ? $base . ' — <b>' . e($name) . '</b>'
        : $base . ' — <i>نام تنظیم نشده</i>';
}

/** دکمهٔ خام با رنگ ثابت — برای کلیدهای وضعیت‌دار (سبز=روشن، آبی=خاموش). */
function rb_btn_state(string $text, string $data, bool $on, string $offStyle = 'primary'): array
{
    return ['text' => $text, 'callback_data' => $data, 'style' => $on ? 'success' : $offStyle];
}

/** نقشِ خالی برای پیش‌نویسِ نقش تازه. */
function rb_role_blank(int $panelId): array
{
    return ['id' => 0, 'panel_id' => $panelId, 'name' => '', 'role' => 'standard',
        'permissions' => json_encode(rb_preset_keys('standard')), 'services' => '[]',
        'speed_limit' => 0, 'ip_limit' => 0];
}

/** شناسهٔ نقشِ پیش‌نویس جاری (۰ = نقش تازه و ذخیره‌نشده). */
function rb_role_draft_id(int $uid, int $panelId): int
{
    $state = State::get($uid);
    if (($state['state'] ?? '') !== 'rb_role_draft') {
        return 0;
    }
    if ((int) ($state['data']['panel_id'] ?? 0) !== $panelId) {
        return 0;
    }
    return (int) ($state['data']['role_id'] ?? 0);
}

/** برچسب کوتاه سرویس — اسم میزبان‌ها و توضیح‌های بلند پنل نمایش داده نمی‌شود. */
function rb_service_label(array $svc): string
{
    $name = trim((string) ($svc['name'] ?? ''));
    $name = preg_split('/\s*[|·–—]\s*/u', $name)[0] ?? $name;
    $name = trim(preg_replace('/\s*\(.*?\)\s*/u', ' ', $name) ?? $name);
    if ($name === '') {
        $name = 'سرویس ' . fa_digits((int) ($svc['id'] ?? 0));
    }
    return mb_substr($name, 0, 20);
}

/** ورودی عددی کاربر: خالی/«-»/۰ = نامحدود (۰). */
function rb_limit_input(string $raw, int $max): int
{
    $map = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];
    $raw = strtr(trim($raw), $map);
    $raw = str_replace([',', '،', ' '], '', $raw);
    if ($raw === '' || $raw === '-' || $raw === '0') {
        return 0;
    }
    if (!preg_match('/^\d+$/', $raw)) {
        return -1;
    }
    return max(0, min($max, (int) $raw));
}

/** پرسشِ سقف سرعت/IP برای ساخت محصول — یک پیام، یک عدد. */
function rb_limit_ask_steps(string $field): array
{
    $isSpeed = $field === 'speed';
    $step = step_def('value',
        ($isSpeed ? "سقف سرعت هر کاربر را به <b>مگابیت</b> بفرست.\n"
            : "محدودیت IP هر کاربر را به <b>تعداد دستگاه</b> بفرست.\n")
        . '<i>خالی بفرستی یا ۰ بنویسی یعنی نامحدود.</i>',
        'text', '', $isSpeed ? '⚡ سقف سرعت هر کاربر' : '📱 محدودیت IP');
    $step['allow_empty'] = true;
    return [$step];
}

/* --------------------------------------------------- ویرایشگر نقش (یک پیام) */

/** محدودیت‌های عددیِ ذخیره‌شده در نقش (خالی = نامحدود). */
function rb_role_limits(array $role): array
{
    $raw = $role['limits'] ?? [];
    if (is_array($raw)) {
        return $raw;              /* پیش‌نویس */
    }
    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * صفحهٔ اصلی ویرایشگر: مشخصات + فهرست بخش‌ها + تنظیم‌های سرعت/IP/نام + ذخیره.
 * @return array{text:string,buttons:array}
 */
function rb_role_editor_view(int $uid, int $panelId, int $roleId, string $group = ''): array
{
    $panel = rb_panel($panelId);
    if ($panel === null) {
        return ['text' => 'پنل پیدا نشد.',
            'buttons' => [[btn('« پنل‌ها', 'ad:panel', null, 'danger')]]];
    }
    [, $role] = rb_role_draft($uid, $panelId, max(0, $roleId));
    if ($roleId <= 0 && rb_role_draft_id($uid, $panelId) > 0) {
        $roleId = rb_role_draft_id($uid, $panelId);
    }
    $name = (string) ($role['name'] ?? '');
    $base = (string) ($role['role'] ?? 'standard');
    /* v3.24.1 — فقط کلیدهایی که خودِ پنل برای این نقش می‌دهد؛ بقیه حتی
       شمرده هم نمی‌شوند (نقش‌های قدیمی که کلید اضافه داشتند هم پاک می‌شوند). */
    $available = rb_role_available_keys($panelId, $base);
    $perms = array_values(array_intersect(rb_role_permission_keys($role), $available));
    $services = rb_role_service_ids($role);
    $speed = (int) ($role['speed_limit'] ?? 0);
    $ip = (int) ($role['ip_limit'] ?? 0);
    $total = count($available);

    $text = '🎭 ' . ($name !== '' ? rb_base_label($base) . ' — <b>' . e($name) . '</b>'
            : rb_base_label($base) . ' — <i>نام تنظیم نشده</i>') . "\n"
        . ($name === '' ? '⚠️ <i>اول نام نقش را تنظیم کن؛ بدون نام ذخیره نمی‌شود.</i>' . "\n" : '')
        . SEP . "\n"
        . '⚡ سقف سرعت: <b>' . ($speed > 0 ? fa_digits($speed) . ' مگابیت' : 'نامحدود') . "</b>\n"
        . '📱 محدودیت IP: <b>' . ($ip > 0 ? fa_digits($ip) . ' دستگاه' : 'نامحدود') . "</b>\n"
        . '🧩 سرویس: <b>' . ($services === [] ? 'همه' : fa_digits(count($services)) . ' انتخاب‌شده') . "</b>\n"
        . '🔑 دسترسی‌ها: <b>' . fa_digits(count($perms)) . '</b> از '
        . fa_digits($total) . "\n"
        . SEP . "\n"
        . '<b>بخش‌ها</b> — هر بخش را باز کن و کلیدهایش را تنظیم کن.\n'
        . '<i>تغییر هر بخش همان‌جا در پیش‌نویس می‌ماند؛ با «بازگشت به تنظیمات نقش» '
        . 'دقیقاً به همین صفحه برمی‌گردی و بقیهٔ بخش‌ها را هم تنظیم می‌کنی. '
        . 'ذخیرهٔ نهایی فقط با کلید سبز پایین است.</i>';

    $buttons = [];
    $buttons[] = [rb_btn_state('✏️ تنظیم نام نقش'
        . ($name !== '' ? ' · ' . mb_substr($name, 0, 16) : ' · خالی'),
        'ad:rb:ask:' . $panelId . ':' . $roleId . ':name', $name !== '')];
    /* یک ردیف برای هر بخشی که «این نقش» اجازهٔ داشتنش را دارد */
    $allowed = rb_role_allowed_groups($base, $panelId);
    foreach (rb_permission_groups() as $gkey => $gmeta) {
        if (!in_array($gkey, $allowed, true)) {
            continue;
        }
        $keys = rb_role_section_keys($base, $gkey, $panelId);
        if ($keys === []) {
            continue;
        }
        $on = count(array_intersect($keys, $perms));
        $style = $on === 0 ? 'danger' : ($on === count($keys) ? 'success' : 'primary');
        $buttons[] = [['text' => $gmeta[0] . ' · ' . fa_digits($on) . '/' . fa_digits(count($keys)),
            'callback_data' => 'ad:rb:pg:' . $panelId . ':' . $roleId . ':' . $gkey,
            'style' => $style]];
    }
    /* محدودیت‌های عددی ادمین */
    $limits = rb_role_limits($role);
    $setLimits = 0;
    foreach (array_keys(rb_admin_limit_catalog()) as $key) {
        if (($limits[$key] ?? 0) > 0) {
            $setLimits++;
        }
    }
    if (in_array($base, ['sudo', 'full_access'], true)) {
        $buttons[] = [['text' => '📏 محدودیت‌های ادمین · ' . fa_digits($setLimits) . '/'
            . fa_digits(count(rb_admin_limit_catalog())),
            'callback_data' => 'ad:rb:ln:' . $panelId . ':' . $roleId,
            'style' => $setLimits === 0 ? 'primary' : 'success']];
    }
    $buttons[] = [['text' => '🧩 سرویس‌های پنل'
        . ($services === [] ? ' · همه' : ' · ' . fa_digits(count($services))
            . ' از ' . fa_digits(max(count($services), count(rb_panel_services($panel))))),
        'callback_data' => 'ad:rb:srv:' . $panelId . ':' . $roleId,
        'style' => $services === [] ? 'primary' : 'success']];
    $buttons[] = [['text' => '⚡ تنظیم سقف سرعت هر کاربر'
        . ($speed > 0 ? ' · ' . fa_digits($speed) . ' مگ' : ' · نامحدود'),
        'callback_data' => 'ad:rb:ask:' . $panelId . ':' . $roleId . ':speed',
        'style' => 'primary']];
    $buttons[] = [['text' => '📱 تنظیم محدودیت IP'
        . ($ip > 0 ? ' · ' . fa_digits($ip) . ' دستگاه' : ' · نامحدود'),
        'callback_data' => 'ad:rb:ask:' . $panelId . ':' . $roleId . ':ip',
        'style' => 'primary']];
    $buttons[] = [['text' => '💾 ذخیرهٔ نقش',
        'callback_data' => 'ad:rb:save:' . $panelId . ':' . $roleId, 'style' => 'success']];
    if ($roleId > 0) {
        $buttons[] = [btn('🗑 حذف نقش', 'ad:rb:delask:' . $panelId . ':' . $roleId, null, 'danger')];
    }
    $buttons[] = [btn('بازگشت به نقش‌ها', 'ad:rb:roles:' . $panelId, null, 'danger')];
    return ['text' => $text, 'buttons' => $buttons];
}

/** صفحهٔ یک بخش: همهٔ کلیدهای همان بخش، هر کدام با وضعیت خودش + بازگشت. */
function rb_role_section_view(int $uid, int $panelId, int $roleId, string $group): array
{
    $panel = rb_panel($panelId);
    $groups = rb_permission_groups();
    if ($panel === null || !isset($groups[$group])) {
        return rb_role_editor_view($uid, $panelId, $roleId);
    }
    [, $role] = rb_role_draft($uid, $panelId, max(0, $roleId));
    if ($roleId <= 0 && rb_role_draft_id($uid, $panelId) > 0) {
        $roleId = rb_role_draft_id($uid, $panelId);
    }
    $name = (string) ($role['name'] ?? '');
    $base = (string) ($role['role'] ?? 'standard');
    $keys = rb_role_section_keys($base, $group, $panelId);
    $perms = array_values(array_intersect(rb_role_permission_keys($role), $keys));
    if ($keys === []) {
        return rb_role_editor_view($uid, $panelId, $roleId);
    }
    $on = count(array_intersect($keys, $perms));
    $intro = [
        'users' => 'کارهایی که این ادمین روی کاربران می‌تواند انجام دهد.',
        'admin_management' => 'ساخت و مدیریت ادمین‌های دیگر پنل.',
        'sections' => 'بخش‌هایی از داشبورد ربکا که برایش باز است.',
        'self_permissions' => 'دسترسی‌های شخصی خودش (حساب، رمز، کلید API، ۲FA).',
        'sudo' => 'دسترسی‌های سطح سودو: نودها، هسته، تنظیمات، بکپ و نگهداری.',
    ][$group] ?? '';

    $text = $groups[$group][0] . ' — ' . ($name !== '' ? '<b>' . e($name) . '</b>'
            : rb_base_label($base) . ' — <i>نام تنظیم نشده</i>') . "\n"
        . SEP . "\n" . $intro . "\n"
        . '🔑 روشن: <b>' . fa_digits($on) . '</b> از ' . fa_digits(count($keys))
        . ' — سبز = روشن، قرمز = خاموش' . "\n" . SEP;
    $buttons = [];
    $row = [];
    foreach ($keys as $code) {
        $isOn = in_array($code, $perms, true);
        $row[] = rb_btn_state(($isOn ? '✅ ' : '❌ ') . rb_perm_short($code),
            'ad:rb:t:' . $panelId . ':' . $roleId . ':' . $code . ':' . $group, $isOn,
            'danger');
        if (count($row) === 2) {
            $buttons[] = $row;
            $row = [];
        }
    }
    if ($row !== []) {
        $buttons[] = $row;
    }
    $buttons[] = [btn('بازگشت به تنظیمات نقش', 'ad:rb:pg:' . $panelId . ':' . $roleId . ':back',
        null, 'danger')];
    return ['text' => $text, 'buttons' => $buttons];
}

/** صفحهٔ محدودیت‌های عددی ادمین. */
function rb_role_limits_view(int $uid, int $panelId, int $roleId): array
{
    [, $role] = rb_role_draft($uid, $panelId, max(0, $roleId));
    if ($roleId <= 0 && rb_role_draft_id($uid, $panelId) > 0) {
        $roleId = rb_role_draft_id($uid, $panelId);
    }
    $name = (string) ($role['name'] ?? '');
    $limits = rb_role_limits($role);
    $text = '📏 <b>محدودیت‌های ادمین</b> — ' . ($name !== '' ? '<b>' . e($name) . '</b>'
            : rb_base_label((string) ($role['role'] ?? 'standard'))) . "\n" . SEP . "\n"
        . '<i>سقف‌هایی که این ادمین می‌تواند به کاربرانش بدهد. خالی = بدون سقف.</i>';
    $buttons = [];
    foreach (rb_admin_limit_catalog() as $key => $meta) {
        $val = (int) ($limits[$key] ?? 0);
        $buttons[] = [['text' => '⚙️ ' . $meta[0] . ' · '
            . ($val > 0 ? fa_digits($val) . ' ' . $meta[1] : 'نامحدود'),
            'callback_data' => 'ad:rb:ask:' . $panelId . ':' . $roleId . ':lim:' . $key,
            'style' => 'primary']];
    }
    $buttons[] = [btn('بازگشت به تنظیمات نقش', 'ad:rb:pg:' . $panelId . ':' . $roleId . ':back',
        null, 'danger')];
    return ['text' => $text, 'buttons' => $buttons];
}

/** ویرایشگر نقش (صفحهٔ اصلی یا یکی از بخش‌ها). */
/** برچسب‌ها برای داخل دکمه کوتاه می‌شوند تا از حاشیهٔ دکمه بیرون نزنند. */
function rb_clip(string $text, int $max = 26): string
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
}

/** «🧩 سرویس‌های پنل» — سرویس‌هایی که این نقش اجازهٔ فروششان را دارد. */
function rb_role_services_view(int $uid, int $panelId, int $roleId): array
{
    $panel = rb_panel($panelId);
    if ($panel === null) {
        return ['text' => 'پنل پیدا نشد.',
            'buttons' => [[btn('« پنل‌ها', 'ad:panel', null, 'danger')]]];
    }
    [, $role] = rb_role_draft($uid, $panelId, max(0, $roleId));
    if ($roleId <= 0 && rb_role_draft_id($uid, $panelId) > 0) {
        $roleId = rb_role_draft_id($uid, $panelId);
    }
    $name = (string) ($role['name'] ?? '');
    $services = rb_role_service_ids($role);
    $all = rb_panel_services($panel);

    $text = '🧩 <b>سرویس‌های پنل</b>'
        . ($name !== '' ? ' — <b>' . e($name) . '</b>' : '') . "\n" . SEP . "\n"
        . 'این نقش اجازهٔ ساخت و فروش کدام سرویس‌های ربکا را دارد.' . "\n"
        . '🔑 انتخاب‌شده: <b>' . fa_digits(count($services)) . '</b> از '
        . fa_digits(count($all)) . "\n"
        . '<i>✅ = این سرویس برای این نقش مجاز است · ❌ = خارج از دسترس این نقش.' . "\n"
        . 'اگر هیچ سرویسی سبز نباشد، نقش به همهٔ سرویس‌ها دسترسی دارد.</i>' . "\n" . SEP;

    $buttons = [];
    foreach ($all as $svc) {
        $svcOn = in_array((int) $svc['id'], $services, true);
        $buttons[] = [rb_btn_state(($svcOn ? '✅ ' : '❌ ') . rb_clip(rb_service_label($svc), 28),
            'ad:rb:sv:' . $panelId . ':' . $roleId . ':' . (int) $svc['id'] . ':srv',
            $svcOn, 'danger')];
    }
    if ($all === []) {
        $buttons[] = [btn('🔁 خواندن سرویس‌ها از پنل', 'ad:rb:svc:' . $panelId)];
    }
    $buttons[] = [btn('💾 ذخیرهٔ نقش', 'ad:rb:save:' . $panelId . ':' . $roleId, null, 'success')];
    $buttons[] = [btn('بازگشت به تنظیمات نقش',
        'ad:rb:pg:' . $panelId . ':' . $roleId . ':back', null, 'danger')];
    return ['text' => $text, 'buttons' => $buttons];
}

function screen_rb_services(int|string $chat, ?int $messageId, int $panelId, int $roleId): void
{
    $view = rb_role_services_view((int) (is_numeric($chat) ? $chat : 0), $panelId, $roleId);
    rb_show($chat, $messageId, $view['text'], $view['buttons']);
}

function screen_rb_role_editor(int|string $chat, ?int $messageId, int $panelId, int $roleId,
                               string $group = ''): void
{
    $uid = (int) (is_numeric($chat) ? $chat : 0);
    $view = $group === '' || $group === 'back'
        ? rb_role_editor_view($uid, $panelId, $roleId)
        : rb_role_section_view($uid, $panelId, $roleId, $group);
    Tg::show($chat, $messageId, $view['text'], $view['buttons']);
}

/* ------------------------------------------- پرسشِ درجا (همان پیام ویرایش می‌شود) */

/** شروع پرسش: پیام فعلی به «چه بفرست» تبدیل می‌شود. */
function screen_rb_role_ask(int|string $chat, ?int $messageId, int $panelId, int $roleId,
                            string $field, ?array $draftOverride = null): void
{
    $uid = (int) (is_numeric($chat) ? $chat : 0);
    if ($draftOverride !== null && $draftOverride !== []) {
        $role = $draftOverride;
    } else {
        $ask = rb_role_ask_state($uid);
        if ($ask !== null && !empty($ask['draft'])) {
            $role = (array) $ask['draft'];
        } else {
            [, $role] = rb_role_draft($uid, $panelId, max(0, $roleId));
        }
    }
    if ($roleId <= 0 && rb_role_draft_id($uid, $panelId) > 0) {
        $roleId = rb_role_draft_id($uid, $panelId);
    }
    $baseLabel = rb_base_label((string) ($role['role'] ?? 'standard'));
    $limKey = str_starts_with($field, 'lim:') ? substr($field, 4) : '';
    $limMeta = $limKey !== '' ? (rb_admin_limit_catalog()[$limKey] ?? null) : null;
    $text = match (true) {
        $limMeta !== null => '⚙️ <b>' . $limMeta[0] . '</b>\n\n'
            . 'عدد را به <b>' . $limMeta[1] . '</b> بفرست.\n'
            . '<i>خالی یا ۰ یعنی بدون سقف.</i>',
        $field === 'name' => "✏️ <b>نام نقش</b>\n\n"
            . 'اسمی که ادمین می‌بیند را بفرست — مثلاً <b>نامحدود دو کاربره تانل</b>.',
        $field === 'speed' => "⚡ <b>سقف سرعت هر کاربر</b>\n\n"
            . "عدد را به <b>مگابیت</b> بفرست — مثلاً ۲۰.\n"
            . '<i>خالی یا ۰ یعنی نامحدود.</i>',
        $field === 'ip' => "📱 <b>محدودیت IP هر کاربر</b>\n\n"
            . "تعداد دستگاه را بفرست — مثلاً ۲.\n"
            . '<i>خالی یا ۰ یعنی نامحدود.</i>',
        default => 'این تنظیم شناخته نشد.',
    };
    $text .= "\n\n" . '🎭 نقش: ' . $baseLabel . ' — <b>'
        . e((string) ($role['name'] ?? 'تازه')) . '</b>';
    $buttons = [[btn('بازگشت به تنظیمات نقش', 'ad:rb:askback:' . $panelId . ':' . $roleId,
        null, 'danger')]];
    rb_show($chat, $messageId, $text, $buttons);
    /* پیش‌نویس باید همراه پرسش برود، وگرنه با عوض‌شدن وضعیت پاک می‌شود. */
    State::set($uid, 'rb_ask', ['panel_id' => $panelId, 'role_id' => $roleId,
        'field' => $field, 'msg_id' => $messageId, 'draft' => $role]);
}

/** وضعیت پرسشِ درجای نقش. */
function rb_role_ask_state(int $uid): ?array
{
    $state = State::get($uid);
    return ($state['state'] ?? '') === 'rb_ask' ? (array) $state['data'] : null;
}

/** پیام کاربر در حالت پرسش: مقدار را می‌نشاند و همان پیام را برمی‌گرداند. */
function rb_role_ask_apply(array $message): bool
{
    $uid = (int) ($message['from']['id'] ?? 0);
    $d = rb_role_ask_state($uid);
    if ($d === null) {
        return false;
    }
    $raw = trim((string) ($message['text'] ?? ''));
    $panelId = (int) ($d['panel_id'] ?? 0);
    $roleId = (int) ($d['role_id'] ?? 0);
    $field = (string) ($d['field'] ?? '');
    $msgId = (int) ($d['msg_id'] ?? 0);
    $role = (array) ($d['draft'] ?? []);
    if ($role === []) {
        [, $role] = rb_role_draft($uid, $panelId, max(0, $roleId));
    }
    $speed = (int) ($role['speed_limit'] ?? 0);
    $ip = (int) ($role['ip_limit'] ?? 0);
    $name = (string) ($role['name'] ?? '');
    $ok = true;
    $note = '';
    $limits = rb_role_limits($role);
    $limKey = str_starts_with($field, 'lim:') ? substr($field, 4) : '';
    $limMeta = $limKey !== '' ? (rb_admin_limit_catalog()[$limKey] ?? null) : null;
    if ($field === 'name') {
        if ($raw === '' || in_array(mb_strtolower($raw), ['لغو', 'cancel'], true)) {
            $ok = false;
            $note = '❌ نام خالی بود.';
        } else {
            $name = mb_substr($raw, 0, 60);
        }
    } elseif ($limMeta !== null) {
        $val = rb_limit_input($raw, (int) $limMeta[2]);
        if ($val < 0) {
            $ok = false;
            $note = '❌ فقط عدد بفرست — یا خالی / ۰ برای بدون سقف.';
        } else {
            $limits[$limKey] = $val;
        }
    } elseif ($field === 'speed' || $field === 'ip') {
        $val = rb_limit_input($raw, $field === 'speed' ? 10000 : 100);
        if ($val < 0) {
            $ok = false;
            $note = '❌ فقط عدد بفرست — یا خالی / ۰ برای نامحدود.';
        } elseif ($field === 'speed') {
            $speed = $val;
        } else {
            $ip = $val;
        }
    }
    if (!$ok) {
        $role['speed_limit'] = $speed;
        $role['ip_limit'] = $ip;
        $role['name'] = $name;
        screen_rb_role_ask($uid, $msgId ?: null, $panelId, $roleId, $field, $role);
        Tg::send($uid, $note);
        return true;
    }
    if ($roleId > 0) {
        DB::exec('UPDATE rb_roles SET name=? WHERE id=?', [$name, $roleId]);
    }
    /* پیش‌نویس ذخیره می‌شود و وضعیت پاک نمی‌شود تا همان لحظه در متن دیده شود. */
    rb_role_store_draft($uid, $panelId, rb_role_permission_keys($role),
        rb_role_service_ids($role), $speed, $ip, $name, $roleId,
        (string) ($role['role'] ?? ''), $limits);
    if ($limMeta !== null) {
        /* محدودیت‌های ادمین → برگشت به همان فهرست محدودیت‌ها */
        $view = rb_role_limits_view($uid, $panelId, $roleId);
        rb_show($uid, $msgId ?: null, $view['text'], $view['buttons']);
        return true;
    }
    /* سرعت / IP / نام → برگشت دقیقاً به تنظیمات نقش (مرحلهٔ قبل) */
    screen_rb_role_editor($uid, $msgId ?: null, $panelId, $roleId);
    return true;
}

/* ------------------------------------------------------------------ routing */

function rb_route(int|string $chat, ?int $messageId, array $parts): void
{
    $uid = (int) (is_numeric($chat) ? $chat : 0);
    $op = (string) ($parts[2] ?? '');
    if ($op === 'new') {
        wiz_start($uid, 'rb_panel', [
            step_def('name', 'یک نام برای پنل ربکا بفرست — مثلاً: <b>ربکا آلمان</b>', 'text', null,
                '🟣 افزودن پنل ربکا · گام ۱ از ۴'),
            step_def('url', 'آدرس پنل ربکا را بفرست — مثلاً:' . "\n"
                . '<code>http://1.2.3.4:19006</code>', 'text', null, 'گام ۲ از ۴ · آدرس'),
            step_def('api_key', "کلید API پنل ربکا را بفرست — با <code>rk_</code> شروع می‌شود.\n"
                . '<i>از پنل: My Account → API Keys → ساخت کلید (Lifetime: forever)</i>',
                'text', null, 'گام ۳ از ۴ · کلید API'),
            step_def('dashboard_path', 'مسیر ورود مشتری بعد از لینک پنل چیست؟' . "\n"
                . 'پیش‌فرض <code>/dashboard/</code> — اگر پنل تو مسیر دیگری دارد همان را بفرست؛ برای پیش‌فرض: <code>-</code>',
                'text', '/dashboard/', 'گام ۴ از ۴ · مسیر ورود'),
        ]);
        return;
    }
    /* قالب دکمه‌ها ad:rb:{sub}:{panelId}:… است؛ دکمهٔ کارت هم ad:rb:{panelId}. */
    if (ctype_digit($op)) {
        $panelId = (int) $op;
        $sub = (string) ($parts[3] ?? '');
    } else {
        $sub = $op;
        $panelId = (int) ($parts[3] ?? 0);
    }
    if ($panelId <= 0) {
        screen_pg_panels($chat, $messageId);
        return;
    }
    switch ($sub) {
        case '':
            /* دکمهٔ خودِ پنل در «پنل‌های من» */
            screen_rb_panel($chat, $messageId, $panelId);
            return;
        case 'roles':
            screen_rb_roles($chat, $messageId, $panelId);
            return;
        case 'role': {
            $onlyId = (int) ($parts[4] ?? 0);
            $onlyRole = rb_role_get($onlyId);
            if ($onlyRole === null) {
                screen_rb_roles($chat, $messageId, $panelId);
                return;
            }
            /* هر نقشی — چه از نقش آماده ساخته شده چه سفارشی — با ویرایشگر باز
               می‌شود تا سرعت، IP، سرویس‌ها و دسترسی‌ها یک‌جا قابل تغییر باشند. */
            screen_rb_role_editor($chat, $messageId, $panelId, $onlyId);
            return;
        }
        case 'roleadd':
            screen_rb_role_new($chat, $messageId, $panelId);
            return;
        case 'rcustom':
            screen_rb_role_custom($chat, $messageId, $panelId);
            return;
        case 'radd': {
            $base = (string) ($parts[4] ?? 'standard');
            if (!isset(rb_base_presets()[$base])) {
                $base = 'standard';
            }
            /* سه پرسش قبل از ساخت: سرعت، IP، سرویس‌ها. همان نقش آماده چند بار
               مجاز است (نامش خودکار «معمولی ۲» می‌شود) تا هر نسخه محدودیت یا
               سرویس خودش را داشته باشد. اگر پیش‌نویس همین نقش باز باشد،
               انتخاب‌های قبلی (سرعت/IP/سرویس) پاک نمی‌شوند. */
            $open = State::get($uid);
            $same = ($open['state'] ?? '') === 'rb_preset'
                && (int) ($open['data']['panel_id'] ?? 0) === $panelId
                && (string) ($open['data']['base'] ?? '') === $base;
            if (!$same) {
                rb_preset_save_state($uid, ['panel_id' => $panelId, 'base' => $base,
                    'ip' => 0, 'speed' => 0, 'services' => []]);
            }
            screen_rb_preset($chat, $messageId, $panelId, $base);
            return;
        }
        case 'pr': {
            /* نقش آماده: ad:rb:pr:{panelId}:{base}:{action}[:{svcId}] */
            $base = (string) ($parts[4] ?? 'standard');
            if (!isset(rb_base_presets()[$base])) {
                $base = 'standard';
            }
            $action = (string) ($parts[5] ?? '');
            if ($action === 'back') {
                State::clear($uid);
                screen_rb_role_new($chat, $messageId, $panelId);
                return;
            }
            if ($action === 'form') {
                screen_rb_preset($chat, $messageId, $panelId, $base);
                return;
            }
            if ($action === 'tpl') {
                $keys = rb_panel_role_template($panelId, $base, true);
                Tg::answer((string) $messageId, $keys === []
                    ? '❌ پنل جواب نداد؛ پیش‌فرض داخلی می‌ماند.'
                    : '✅ ' . fa_digits(count($keys)) . ' دسترسی از خودِ پنل خوانده شد', $keys === []);
                screen_rb_preset($chat, $messageId, $panelId, $base);
                return;
            }
            if ($action === 'svpg') {
                screen_rb_preset_services($chat, $messageId, $panelId, $base);
                return;
            }
            $d = rb_preset_state($uid, $panelId, $base);
            if ($action === 'speed' || $action === 'ip') {
                /* draft همراه ویزارد می‌رود، چون State با شروع پرسش عوض می‌شود و
                   مقدار قبلی (مثلاً سرعت) نباید گم شود. */
                wiz_start($uid, 'rb_limit_ask', rb_limit_ask_steps($action),
                    ['scope' => 'preset', 'field' => $action, 'panel_id' => $panelId,
                     'base' => $base, 'draft' => $d]);
                return;
            }
            if ($action === 'sv') {
                $svcId = (int) ($parts[6] ?? 0);
                $services = array_values(array_filter(array_map('intval',
                    (array) ($d['services'] ?? []))));
                $services = in_array($svcId, $services, true)
                    ? array_values(array_diff($services, [$svcId]))
                    : array_merge($services, [$svcId]);
                $d['services'] = $services;
                rb_preset_save_state($uid, $d);
                screen_rb_preset_services($chat, $messageId, $panelId, $base);
                return;
            }
            if ($action === 'save') {
                $speed = max(0, (int) ($d['speed'] ?? 0));
                $ip = max(0, (int) ($d['ip'] ?? 0));
                $services = array_values(array_filter(array_map('intval',
                    (array) ($d['services'] ?? []))));
                $roleId = rb_role_create_from_base($panelId, $base, '', 'preset',
                    $speed, $ip, $services);
                State::clear($uid);
                $role = rb_role_get($roleId);
                Tg::answer((string) $messageId, '✅ نقش «'
                    . (string) ($role['name'] ?? rb_base_label($base)) . '» ساخته شد');
                screen_rb_roles($chat, $messageId, $panelId);
                return;
            }
            screen_rb_preset($chat, $messageId, $panelId, $base);
            return;
        }
        case 'rcadd': {
            $base = (string) ($parts[4] ?? 'standard');
            if (!isset(rb_base_presets()[$base])) {
                $base = 'standard';
            }
            /* تا «ذخیره» زده نشود هیچ نقشی در «نقش‌های من» ساخته نمی‌شود؛
               فقط پیش‌نویس نگه داشته می‌شود. */
            State::clear($uid);
            rb_role_store_draft($uid, $panelId, rb_preset_keys($base), [], 0, 0, '', 0, $base);
            screen_rb_role_editor($chat, $messageId, $panelId, 0);
            return;
        }
        case 'pg': {
            $roleId = (int) ($parts[4] ?? 0);
            $group = (string) ($parts[5] ?? '');
            screen_rb_role_editor($chat, $messageId, $panelId, $roleId, $group);
            return;
        }
        case 'ln': {
            $roleId = (int) ($parts[4] ?? 0);
            $view = rb_role_limits_view($uid, $panelId, $roleId);
            rb_show($chat, $messageId, $view['text'], $view['buttons']);
            return;
        }
        case 'ask': {
            $roleId = (int) ($parts[4] ?? 0);
            $field = (string) ($parts[5] ?? '');
            if ($field === 'lim') {
                $field = 'lim:' . (string) ($parts[6] ?? '');
            }
            screen_rb_role_ask($chat, $messageId, $panelId, $roleId, $field);
            return;
        }
        case 'askback': {
            $roleId = (int) ($parts[4] ?? 0);
            State::clear($uid);
            screen_rb_role_editor($chat, $messageId, $panelId, $roleId);
            return;
        }
        case 't': {
            $roleId = (int) ($parts[4] ?? 0);
            $code = (string) ($parts[5] ?? '');
            $group = (string) ($parts[6] ?? '');
            [$okRole, $role] = rb_role_draft($uid, $panelId, $roleId);
            $baseScope = (string) ($role['role'] ?? 'standard');
            if (!rb_role_allows_key($baseScope, $code, $panelId)) {
                /* کلیدی که مالِ نقش دیگری است (مثلاً سودو برای نقش معمولی) */
                Tg::answer((string) $messageId, 'این دسترسی برای این نقش قابل تنظیم نیست.', true);
                screen_rb_role_editor($chat, $messageId, $panelId, $roleId, $group);
                return;
            }
            $perms = rb_role_permission_keys($role);
            $perms = in_array($code, $perms, true)
                ? array_values(array_diff($perms, [$code])) : array_merge($perms, [$code]);
            rb_role_store_draft($uid, $panelId, $perms, rb_role_service_ids($role),
                (int) $role['speed_limit'], (int) $role['ip_limit'], '',
                (int) ($role['id'] ?? 0), (string) ($role['role'] ?? ''));
            screen_rb_role_editor($chat, $messageId, $panelId, $roleId, $group);
            return;
        }
        case 'srv': {
            $roleId = (int) ($parts[4] ?? 0);
            screen_rb_services($chat, $messageId, $panelId, $roleId);
            return;
        }
        case 'sv': {
            $roleId = (int) ($parts[4] ?? 0);
            $svcId = (int) ($parts[5] ?? 0);
            $group = (string) ($parts[6] ?? '');
            [$okRole, $role] = rb_role_draft($uid, $panelId, $roleId);
            $services = rb_role_service_ids($role);
            $services = in_array($svcId, $services, true)
                ? array_values(array_diff($services, [$svcId])) : array_merge($services, [$svcId]);
            rb_role_store_draft($uid, $panelId, rb_role_permission_keys($role), $services,
                (int) $role['speed_limit'], (int) $role['ip_limit'], '',
                (int) ($role['id'] ?? 0), (string) ($role['role'] ?? ''));
            if ($group === 'srv') {
                screen_rb_services($chat, $messageId, $panelId, $roleId);
            } else {
                screen_rb_role_editor($chat, $messageId, $panelId, $roleId, $group);
            }
            return;
        }
        case 'lim': {
            $roleId = (int) ($parts[4] ?? 0);
            $field = (string) ($parts[5] ?? '');
            $value = (int) ($parts[6] ?? 0);
            [$okRole, $role] = rb_role_draft($uid, $panelId, $roleId);
            $speed = (int) $role['speed_limit'];
            $ip = (int) $role['ip_limit'];
            if ($field === 'speed') {
                $speed = max(0, min(1000, $value));
            } else {
                $ip = max(0, min(100, $value));
            }
            rb_role_store_draft($uid, $panelId, rb_role_permission_keys($role),
                rb_role_service_ids($role), $speed, $ip, '',
                (int) ($role['id'] ?? 0), (string) ($role['role'] ?? ''));
            screen_rb_role_editor($chat, $messageId, $panelId, $roleId);
            return;
        }
        case 'save': {
            $roleId = (int) ($parts[4] ?? 0);
            [$okRole, $role] = rb_role_draft($uid, $panelId, $roleId);
            if (trim((string) ($role['name'] ?? '')) === '') {
                Tg::answer((string) $messageId, '⚠️ اول «✏️ تنظیم نام نقش» را بزن؛ بدون نام ذخیره نمی‌شود.', true);
                screen_rb_role_editor($chat, $messageId, $panelId, $roleId);
                return;
            }
            $baseSave = isset(rb_base_presets()[(string) ($role['role'] ?? '')])
                ? (string) $role['role'] : 'standard';
            /* نقش فقط کلیدهای مجازِ خودش را ذخیره می‌کند */
            $permsSave = json_encode(rb_role_filter_keys($baseSave,
                rb_role_permission_keys($role), $panelId), JSON_UNESCAPED_UNICODE);
            $svcSave = json_encode(rb_role_service_ids($role));
            if ($okRole && (int) $role['id'] > 0) {
                DB::exec('UPDATE rb_roles SET role=?, permissions=?, services=?, speed_limit=?, '
                    . 'ip_limit=?, limits=? WHERE id=?',
                    [$baseSave, $permsSave, $svcSave,
                     (int) $role['speed_limit'], (int) $role['ip_limit'],
                     json_encode(rb_role_limits($role)), (int) $role['id']]);
            } else {
                /* نقش سفارشی فقط همین‌جا (بعد از «ذخیره») به «نقش‌های من» اضافه می‌شود. */
                DB::exec('INSERT INTO rb_roles(panel_id, name, role, permissions, services, '
                    . 'users_limit, speed_limit, ip_limit, note, limits, active, created_at) '
                    . 'VALUES(?,?,?,?,?,?,?,?,?,?,1,?)',
                    [$panelId, mb_substr(trim((string) $role['name']), 0, 60), $baseSave,
                     $permsSave, $svcSave, 0, (int) $role['speed_limit'],
                     (int) $role['ip_limit'], 'custom', json_encode(rb_role_limits($role)),
                     now_ts()]);
            }
            if ((int) $role['id'] > 0) {
                /* نقش موجود: ذخیره و برگشت به همان ویرایشگر تا بقیهٔ بخش‌ها را هم
                   بتوانی تنظیم کنی — نه پرش به فهرست نقش‌ها. */
                Tg::answer((string) $messageId, '✅ ذخیره شد');
                screen_rb_role_editor($chat, $messageId, $panelId, (int) $role['id']);
                return;
            }
            Tg::answer((string) $messageId, '✅ نقش ساخته شد');
            State::clear($uid);
            screen_rb_roles($chat, $messageId, $panelId);
            return;
        }
        case 'alignask': {
            $need = rb_roles_need_align($panelId);
            if ($need === []) {
                Tg::answer((string) $messageId, 'همهٔ نقش‌ها همین حالا مطابق پنل هستند.');
                screen_rb_roles($chat, $messageId, $panelId);
                return;
            }
            $lines = '';
            foreach ($need as $r) {
                $lines .= '\n• <b>' . e((string) $r['name']) . '</b> — '
                    . fa_digits(count(rb_role_permission_keys($r))) . ' → '
                    . fa_digits(count(rb_role_template_keys($panelId, (string) ($r['role'] ?? 'standard'))))
                    . ' دسترسی';
            }
            rb_show($chat, $messageId, '♻️ <b>همسان‌سازی با نقش اصلی پنل</b>' . "\n" . SEP
                . '\nماتریس این نقش‌ها با نقش اصلی خودشان در پنل یکی نیست:' . $lines
                . "\n\n" . '<i>دسترسی‌های فعلی با ماتریس نقش اصلی همان پنل جایگزین می‌شوند.</i>',
                [[btn('✅ انجام بده', 'ad:rb:aligndo:' . $panelId, null, 'success')],
                 [btn('« انصراف', 'ad:rb:roles:' . $panelId, null, 'danger')]]);
            return;
        }
        case 'aligndo': {
            $done = rb_roles_align($panelId);
            Tg::answer((string) $messageId, $done > 0 ? '✅ ' . fa_digits($done) . ' نقش همسان شد' : 'چیزی برای تغییر نبود');
            screen_rb_roles($chat, $messageId, $panelId);
            return;
        }
        case 'delask': {
            $roleId = (int) ($parts[4] ?? 0);
            screen_rb_role_delete_confirm($chat, $messageId, $panelId, $roleId);
            return;
        }
        case 'del': {
            $roleId = (int) ($parts[4] ?? 0);
            $used = (int) DB::val('SELECT COUNT(*) FROM products WHERE role_id=? AND panel_id=?',
                [$roleId, $panelId], 0);
            if ($used > 0) {
                Tg::answer((string) $messageId, 'این نقش روی ' . fa_digits($used) . ' محصول استفاده شده.', true);
                return;
            }
            DB::exec('DELETE FROM rb_roles WHERE id=?', [$roleId]);
            State::clear($uid);
            screen_rb_roles($chat, $messageId, $panelId);
            return;
        }
        case 'test': {
            $panel = rb_panel($panelId);
            [$ok, $note] = $panel === null ? [false, 'پنل پیدا نشد'] : panel_test($panel);
            Tg::answer((string) $messageId, ($ok ? '✅ ' : '❌ ') . mb_substr($note, 0, 150), !$ok);
            screen_rb_panel($chat, $messageId, $panelId);
            return;
        }
        case 'svc': {
            $panel = rb_panel($panelId);
            if ($panel !== null) {
                $GLOBALS['rb_services_' . $panelId] = null;
                $list = rb_panel_services($panel);
                Tg::answer((string) $messageId, '🧩 ' . fa_digits(count($list)) . ' سرویس خوانده شد');
            }
            screen_rb_panel($chat, $messageId, $panelId);
            return;
        }
        case 'creds':
        case 'key':
            wiz_start($uid, 'rb_key', [
                step_def('api_key', 'کلید API تازهٔ پنل ربکا را بفرست — با <code>rk_</code> شروع می‌شود',
                    'text', null, '🔑 تغییر کلید API'),
            ], ['panel_id' => $panelId]);
            return;
        case 'path':
            wiz_start($uid, 'rb_path', [
                step_def('dashboard_path', 'مسیر ورود مشتری بعد از لینک پنل (مثلاً <code>/dashboard/</code>)',
                    'text', '/dashboard/', '🔗 مسیر ورود'),
            ], ['panel_id' => $panelId]);
            return;
        default:
            screen_rb_panel($chat, $messageId, $panelId);
            return;
    }
}

/**
 * نقش آماده فقط‌خواندنی است (دسترسی‌هایش همان پیش‌فرض ربکاست) — ولی حذف و
 * مشاهدهٔ جزئیاتش باید کار کند. حذف همیشه با یک پیام تأیید انجام می‌شود.
 */
function rb_role_readonly_view(int $panelId, array $role): array
{
    $panel = rb_panel($panelId);
    $base = (string) ($role['role'] ?? 'standard');
    $meta = rb_base_presets()[$base] ?? null;
    /* v3.24.1 — همان فیلتر ویرایشگر: چیزی که این نقش نمی‌تواند داشته باشد شمرده نمی‌شود */
    $available = rb_role_available_keys($panelId, $base);
    $perms = array_values(array_intersect(rb_role_permission_keys($role), $available));
    $services = rb_role_service_ids($role);
    $speed = (int) ($role['speed_limit'] ?? 0);
    $ip = (int) ($role['ip_limit'] ?? 0);
    $roleId = (int) ($role['id'] ?? 0);
    $used = (int) DB::val('SELECT COUNT(*) FROM products WHERE role_id=? AND panel_id=?',
        [$roleId, $panelId], 0);

    $text = ($meta['emoji'] ?? '🎭') . ' <b>' . e((string) ($role['name'] ?? rb_base_label($base)))
        . '</b>' . "\n" . SEP . "\n"
        . '🔑 دسترسی‌ها: <b>' . fa_digits(count($perms)) . '</b> از '
        . fa_digits(count($available)) . "\n";
    foreach (rb_permission_groups() as $gkey => $gmeta) {
        $keys = rb_role_section_keys($base, $gkey, $panelId);
        if ($keys === []) {
            continue;
        }
        $on = count(array_intersect($keys, $perms));
        $text .= '   ' . $gmeta[0] . ': ' . fa_digits($on) . ' از ' . fa_digits(count($keys)) . "\n";
    }
    $text .= '⚡ سقف سرعت هر کاربر: <b>' . ($speed > 0 ? fa_digits($speed) . ' مگابیت' : 'نامحدود') . "</b>\n"
        . '📱 محدودیت IP: <b>' . ($ip > 0 ? fa_digits($ip) . ' دستگاه' : 'نامحدود') . "</b>\n"
        . '🧩 سرویس‌ها: <b>' . ($services === [] ? 'همه' : fa_digits(count($services)) . ' انتخاب‌شده') . "</b>\n"
        . '📦 محصولات استفاده‌کننده: <b>' . fa_digits($used) . "</b>\n" . SEP . "\n"
        . '<i>این نقش، نسخهٔ آمادهٔ ربکاست و دسترسی‌هایش تغییر نمی‌کند. برای سرعت/IP/سرویس '
        . 'متفاوت، از «➕ افزودن نقش» یک نسخهٔ دیگر بساز.</i>';

    $buttons = [];
    if ($used === 0) {
        $buttons[] = [btn('🗑 حذف این نقش', 'ad:rb:delask:' . $panelId . ':' . $roleId, null, 'danger')];
    } else {
        $buttons[] = [btn('⛔️ روی ' . fa_digits($used) . ' محصول استفاده شده — حذف ممکن نیست',
            'ad:rb:role:' . $panelId . ':' . $roleId, null, 'primary')];
    }
    $buttons[] = [btn('🎭 نسخهٔ دیگر این نقش', 'ad:rb:radd:' . $panelId . ':' . $base, null, 'success')];
    $buttons[] = [btn('بازگشت به نقش‌ها', 'ad:rb:roles:' . $panelId, null, 'danger')];
    return ['text' => $text, 'buttons' => $buttons];
}

function screen_rb_role_readonly(int|string $chat, ?int $messageId, int $panelId, array $role): void
{
    $view = rb_role_readonly_view($panelId, $role);
    rb_show($chat, $messageId, $view['text'], $view['buttons']);
}

/** تأیید حذف نقش — حذف بدون تأیید انجام نمی‌شود. */
function screen_rb_role_delete_confirm(int|string $chat, ?int $messageId, int $panelId, int $roleId): void
{
    $role = rb_role_get($roleId);
    if ($role === null || (int) $role['panel_id'] !== $panelId) {
        screen_rb_roles($chat, $messageId, $panelId);
        return;
    }
    $used = (int) DB::val('SELECT COUNT(*) FROM products WHERE role_id=? AND panel_id=?',
        [$roleId, $panelId], 0);
    if ($used > 0) {
        Tg::answer((string) $messageId, 'این نقش روی ' . fa_digits($used) . ' محصول استفاده شده.', true);
        screen_rb_role_readonly($chat, $messageId, $panelId, $role);
        return;
    }
    $text = '🗑 <b>حذف نقش</b>' . "\n" . SEP . "\n"
        . 'نقش: <b>' . e((string) ($role['name'] ?? '')) . '</b> · <code>' . fa_digits($roleId) . "</code>\n\n"
        . 'این نقش از فهرست پاک می‌شود. ادمین‌های ساخته‌شده روی پنل دست‌نخورده می‌مانند.' . "\n"
        . '<i>مطمئنی؟</i>';
    rb_show($chat, $messageId, $text, [
        [btn('✅ بله، حذف کن', 'ad:rb:del:' . $panelId . ':' . $roleId, null, 'danger')],
        [btn('« انصراف', 'ad:rb:role:' . $panelId . ':' . $roleId, null, 'primary')],
    ]);
}

/* --------------------------------------------------------- role draft helpers */

/** پیش‌نویس نقش در State می‌ماند تا هر کلید بدون ذخیره‌شدن در DB تغییر کند. */
function rb_role_draft(int $uid, int $panelId, int $roleId): array
{
    $state = State::get($uid);
    if (($state['state'] ?? '') === 'rb_role_draft' && (int) ($state['data']['panel_id'] ?? 0) === $panelId
        && (int) ($state['data']['role_id'] ?? 0) === $roleId && !empty($state['data']['draft'])) {
        return [true, (array) $state['data']['draft']];
    }
    $role = $roleId > 0 ? rb_role_get($roleId) : null;
    $draft = $role ?? [
        'id' => 0, 'panel_id' => $panelId, 'name' => '', 'role' => 'standard',
        'permissions' => json_encode(['users.create', 'users.delete', 'users.reset_usage',
            'users.revoke', 'users.manage_speed_limit', 'users.manage_ip_limit']),
        'services' => '[]', 'speed_limit' => 0, 'ip_limit' => 0,
    ];
    $draft['id'] = (int) ($draft['id'] ?? 0);
    rb_role_store_draft($uid, $panelId, rb_role_permission_keys($draft),
        rb_role_service_ids($draft), (int) ($draft['speed_limit'] ?? 0), (int) ($draft['ip_limit'] ?? 0),
        (string) ($draft['name'] ?? ''), $roleId, (string) ($draft['role'] ?? ''));
    return [true, $draft];
}

function rb_role_store_draft(int $uid, int $panelId, array $perms, array $services,
                             int $speed, int $ip, string $name = '', int $roleId = -1,
                             string $base = '', ?array $limits = null): void
{
    $state = State::get($uid);
    $prev = ($state['state'] ?? '') === 'rb_role_draft' ? (array) ($state['data']['draft'] ?? []) : [];
    if ($name === '' && !empty($prev['name'])) {
        $name = (string) $prev['name'];
    }
    if ($roleId < 0) {
        $roleId = (int) ($prev['id'] ?? 0);
    }
    /* نقش پایه (standard/sudo/full_access) با هر ذخیرهٔ پیش‌نویس نمی‌پرد. */
    $base = $base !== '' ? $base : (string) ($prev['role'] ?? '');
    if ($base === '' && $roleId > 0) {
        $row = rb_role_get($roleId);
        $base = (string) ($row['role'] ?? 'standard');
    }
    if (!isset(rb_base_presets()[$base])) {
        $base = 'standard';
    }
    /* محدودیت‌های عددی ادمین هم در پیش‌نویس می‌مانند. */
    if ($limits === null) {
        $limits = is_array($prev['limits'] ?? null) ? (array) $prev['limits'] : [];
        if ($limits === [] && $roleId > 0) {
            $limits = rb_role_limits((array) (rb_role_get($roleId) ?? []));
        }
    }
    $draft = [
        'id' => $roleId,
        'panel_id' => $panelId,
        'name' => $name,
        'role' => $base,
        'limits' => $limits,
        'permissions' => json_encode(array_values($perms)),
        'services' => json_encode(array_values($services)),
        'speed_limit' => $speed,
        'ip_limit' => $ip,
    ];
    State::set($uid, 'rb_role_draft', ['panel_id' => $panelId, 'role_id' => $roleId, 'draft' => $draft]);
}

/* ------------------------------------------------------- product wizard (rb) */

/** گام‌های ساخت محصول روی پنل ربکا — حالت حجمی یا نامحدود. */
function rb_product_steps(string $mode, int $catId): array
{
    return [
        step_def('name', 'نام محصول را بفرستید — مثلاً: پنل تانل', 'text', null, '➕ محصول ربکا'),
        step_def('emoji', 'ایموجی محصول — یا - برای ' . ($mode === 'unlimited' ? '♾️' : '💎'),
            'text', $mode === 'unlimited' ? '♾️' : '💎'),
        step_def('role_id', "🎭 نقش این محصول را انتخاب کنید:\n"
            . '<i>نقش، همان بستهٔ دسترسی است که در «پنل‌های من» ساخته‌اید.</i>',
            'pick', 0, '🎭 انتخاب نقش', 'rb_roles'),
    ];
}

/** دکمه‌های انتخاب نقش ربکا (همان نقش‌های ساخته‌شده روی همین پنل). */
function rb_role_pick_rows(int $panelId): array
{
    $rows = [];
    foreach (rb_roles_all($panelId) as $role) {
        $rows[] = [btn('🎭 ' . (string) $role['name'], 'wiz:' . (int) $role['id'], null, 'success')];
    }
    return $rows;
}

/* --------------------------------------- یک پیام، دو انتخاب: IP و سرعت */

function rb_limits_state(int $uid): ?array
{
    $state = State::get($uid);
    return ($state['state'] ?? '') === 'rb_limits' ? (array) $state['data'] : null;
}

function screen_rb_limits(int|string $chat, ?int $messageId): void
{
    $uid = (int) $chat;
    $d = rb_limits_state($uid);
    if ($d === null) {
        Tg::show($chat, $messageId, 'این مرحله منقضی شده؛ دوباره محصول را بسازید.',
            [[btn('📦 محصولات', 'ad:cats', null, 'danger')]]);
        return;
    }
    $ip = (int) ($d['ip'] ?? 0);
    $sp = (int) ($d['speed'] ?? 0);
    $text = '🎛 <b>سقف هر کاربر</b> — ' . e((string) ($d['name'] ?? '')) . "\n\n"
        . '⚡ سقف سرعت: <b>' . ($sp > 0 ? fa_digits($sp) . ' مگابیت' : 'نامحدود') . "</b>\n"
        . '📱 محدودیت IP: <b>' . ($ip > 0 ? fa_digits($ip) . ' دستگاه' : 'نامحدود') . "</b>\n\n"
        . '<i>در هر دو مورد خالی/۰ یعنی نامحدود. روی هر دکمه بزن و عدد را بفرست.</i>';
    $buttons = [
        [rb_btn_state('⚡ تنظیم سقف سرعت هر کاربر'
            . ($sp > 0 ? ' · ✅ ' . fa_digits($sp) . ' مگ' : ' · نامحدود'),
            'ad:rbl:ask:prod:0:0:speed', $sp > 0)],
        [rb_btn_state('📱 تنظیم محدودیت IP'
            . ($ip > 0 ? ' · ✅ ' . fa_digits($ip) . ' دستگاه' : ' · نامحدود'),
            'ad:rbl:ask:prod:0:0:ip', $ip > 0)],
        [rb_btn_state('➡️ ادامه', 'ad:rbl:go', true)],
        [btn('« لغو', 'cancel', null, 'danger')],
    ];
    rb_show($chat, $messageId, $text, $buttons);
}

/** ساخت نهایی محصول ربکا با مقادیری که در گام‌ها و پیام سقف‌ها جمع شده. */
function rb_product_create(int $uid, array $d, array $prices): void
{
    $mode = (string) ($d['mode'] ?? 'metered');
    $catId = (int) ($d['cat_id'] ?? 0);
    $panelId = (int) ($d['panel_id'] ?? 0);
    $panel = rb_panel($panelId);
    if ($panel === null) {
        Tg::send($uid, '❌ پنل پیدا نشد؛ دوباره محصول را بسازید.',
            [[btn('📦 محصولات', 'ad:cats', null, 'danger')]]);
        return;
    }
    $roleId = (int) ($d['role_id'] ?? 0);
    $role = $roleId > 0 ? rb_role_get($roleId) : null;
    if ($role === null) {
        Tg::send($uid, "❌ نقش انتخاب نشد؛ محصول ساخته نشد.",
            [[btn('🎭 نقش‌های پنل', 'ad:rb:roles:' . $panelId, null, 'danger')]]);
        return;
    }
    $hourly = max(0, (int) ($prices['hourly_price'] ?? 0));
    $perGb = $mode === 'unlimited' ? 0 : max(0, (int) ($prices['per_gb_price'] ?? 0));
    $perUser = $mode === 'unlimited' ? max(0, (int) ($prices['per_user_price'] ?? 0)) : 0;
    /* محدودیت IP و سرعت از خودِ نقش می‌آید؛ در ساخت محصول دوباره پرسیده نمی‌شود. */
    $deviceLimit = max(0, (int) ($role['ip_limit'] ?? 0));
    $speedLimit = max(0, (int) ($role['speed_limit'] ?? 0));
    $name = trim((string) ($d['name'] ?? ''));
    $emoji = trim((string) ($d['emoji'] ?? '')) === '-' ? '' : trim((string) ($d['emoji'] ?? ''));
    if ($emoji === '') {
        $emoji = $mode === 'unlimited' ? '♾️' : '💎';
    }
    $groupIds = '[]';
    try {
        $client = panel_client($panel);
        if ($client instanceof RbPanel) {
            $gid = $client->group_ensure($name);
            if ($gid > 0) {
                $groupIds = json_encode([$gid]);
            }
        }
    } catch (Throwable $ex) {
        log_line('warning', 'rb group_ensure failed: ' . $ex->getMessage());
    }
    if ($mode === 'unlimited') {
        $productId = DB::exec('INSERT INTO products(name, emoji, note, category, category_id, '
            . 'role_id, group_ids, max_users, device_limit, days, data_cap_gb, per_gb_price, '
            . 'hourly_price, min_balance, renew_price, slots_needed, panel_prefix, trial, '
            . 'active, created_at, panel_id, sale_type, per_user_price, min_users, '
            . 'unlimited_billing_mode, prepaid_amount, speed_limit_mbps) '
            . 'VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$name, $emoji, '', 'v2ray', $catId, $roleId, $groupIds, 0, $deviceLimit, 0, 0, 0,
             $hourly, 0, 0, 1, '', 0, 1, now_ts(), $panelId, PRODUCT_SALE_UNLIMITED_USERS,
             $perUser, 1, UNLIMITED_BILLING_HOURLY, 0, $speedLimit]);
    } else {
        $productId = DB::exec('INSERT INTO products(name, emoji, category, category_id, '
            . 'role_id, group_ids, max_users, device_limit, days, data_cap_gb, per_gb_price, '
            . 'hourly_price, min_balance, renew_price, slots_needed, panel_prefix, trial, '
            . 'active, created_at, panel_id, speed_limit_mbps) '
            . 'VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$name, $emoji, 'v2ray', $catId, $roleId, $groupIds, 10, $deviceLimit, 30, 0,
             $perGb, $hourly, 0, 0, 1, '', 0, 1, now_ts(), $panelId, $speedLimit]);
    }
    State::clear($uid);
    $text = '✅ محصول ربکا #' . $productId . " ساخته شد.\n\n"
        . $emoji . ' <b>' . e($name) . "</b>\n"
        . '🔌 پنل: ' . e((string) $panel['name']) . "\n"
        . '🎭 نقش: ' . e((string) $role['name']) . "\n"
        . '📱 محدودیت IP: ' . ($deviceLimit > 0 ? fa_digits($deviceLimit) : 'بدون محدودیت') . "\n"
        . '⚡ محدودیت سرعت: ' . ($speedLimit > 0 ? fa_digits($speedLimit) . ' Mbps' : 'بدون محدودیت') . "\n"
        . ($mode === 'unlimited'
            ? '🏷 اجارهٔ ساعتی پنل: ' . ($hourly > 0 ? money($hourly) . ' در ساعت' : 'ندارد') . "\n"
              . '👤 هر کاربرِ آنلاین: ' . ($perUser > 0 ? money($perUser) . ' در ساعت' : 'رایگان') . "\n"
            : '💵 هر گیگ مصرف: ' . money($perGb) . "\n"
              . '⏱ قیمت ساعتی خودِ پنل: '
              . ($hourly > 0 ? money($hourly) . ' در ساعت' : 'ندارد (فقط به ازای مصرف)') . "\n")
        . ($groupIds !== '[]' ? "\n👥 گروه «" . e($name) . "» روی پنل ساخته شد.\n" : '')
        . "\n<i>تحویل هر سفارش: یک ادمین با همین نقش در پنل ربکا ساخته می‌شود.</i>";
    Tg::send($uid, $text, [
        [btn('👁 پیش‌نمایش محصول', 'ad:prod:' . $productId)],
        [btn('➕ محصول بعدی', 'ad:cat:' . $catId . ':new', null, 'success')],
        [btn('« بازگشت به دسته', 'ad:cat:' . $catId, null, 'danger')],
    ]);
}

/* ------------------------------------------------- ثبت پنل ربکا از ویزارد */

/** ذخیرهٔ یک پنل ربکا (یوزرنیم/رمز) + تست اتصال + باز کردن کارت پنل. */
function panel_save_rebecca(int|string $chat, string $name, string $url,
                            string $apiKey, string $path): int
{
    $url = normalize_panel_url($url);
    $count = (int) DB::val('SELECT COUNT(*) FROM pg_panels', [], 0);
    $panelName = trim($name) !== '' ? trim($name) : 'ربکا ' . fa_digits($count + 1);
    $path = panel_dashboard_path_normalize($path) ?? '/dashboard/';
    $panelId = DB::exec('INSERT INTO pg_panels(name, url, api_key, kind, username, password, '
        . 'dashboard_path, is_default, active, created_at) VALUES(?,?,?,?,?,?,?,?,1,?)',
        [$panelName, $url, trim($apiKey), 'rebecca', '', '', $path,
         $count === 0 ? 1 : 0, now_ts()]);
    $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
    [$okTest, $note] = $row ? panel_test($row) : [false, 'پنل پیدا نشد'];
    if ($okTest) {
        post_report('🟣 <b>پنل ربکا وصل شد</b>' . "\n"
            . 'نام: ' . e($panelName) . "\n<code>" . e($url) . '</code>', 'panel');
    }
    Tg::send($chat, ($okTest ? '✅ پنل «' : '⚠️ پنل «') . e($panelName) . '» ذخیره شد.' . "\n\n"
        . ($okTest ? '✅ ' : '❌ ') . e($okTest ? mb_substr($note, 0, 220) : $note) . "\n\n"
        . ($okTest ? 'حالا نقش‌های این پنل را بساز.' : 'یوزرنیم/رمز یا آدرس را اصلاح کن.'));
    screen_rb_panel($chat, null, $panelId);
    return $panelId;
}
