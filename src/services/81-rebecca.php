<?php
declare(strict_types=1);

/* 8.1) Rebecca panel — client + helpers
 *
 * ربات دو نوع پنل می‌فروشد:
 *   • pasarguard  → همان مسیر قدیمی، بدون هیچ تغییری (کلید API)
 *   • rebecca     → ورود با یوزرنیم/پسورد و توکن Bearer
 *
 * تفاوت مهم: پنل Rebecca «نقش مدیر» (admin-role) به شکل پاسارگارد ندارد؛
 * ادمین با یک دیکشنری permissions ساخته می‌شود. بنابراین نقش‌ها را خودِ ربات
 * نگه می‌دارد (جدول rb_roles): یک نام + مجموعهٔ دسترسی‌ها + سرویس‌های مجاز +
 * سقف سرعت/آی‌پی. این همان «نقش»ی است که هنگام ساخت محصول انتخاب می‌شود و
 * هنگام تحویل، مستقیم به ادمینِ ساخته‌شده در پنل تبدیل می‌شود.
 */

/** نوع پنل: pasarguard | rebecca */
function panel_kind(array $row): string
{
    $kind = strtolower(trim((string) ($row['kind'] ?? '')));
    return $kind === 'rebecca' ? 'rebecca' : 'pasarguard';
}

/** کارخانهٔ کلاینت پنل — تنها جایی که نوع پنل تعیین می‌شود. */
/**
 * تبدیل زمانِ رشته‌ای/عددیِ پنل به epoch.
 * رشته‌های بدون تایم‌زون (مثل online_at ربکا) UTC فرض می‌شوند تا مقایسه با
 * ساعت خودِ پنل درست بماند، حتی اگر تایم‌زون سرور ربات چیز دیگری باشد.
 */
function panel_datetime_ts(mixed $value): int
{
    if ($value === null || $value === '') {
        return 0;
    }
    if (is_numeric($value)) {
        $ts = (int) $value;
        return $ts > 100000000000 ? intdiv($ts, 1000) : max(0, $ts);
    }
    $text = trim((string) $value);
    if ($text === '') {
        return 0;
    }
    $hasZone = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $text);
    $ts = strtotime($hasZone ? $text : $text . ' UTC');
    return $ts === false ? 0 : (int) $ts;
}

function panel_client(array $row): PgPanel|RbPanel
{
    return panel_kind($row) === 'rebecca' ? new RbPanel($row) : new PgPanel($row);
}

function panel_client_from_id(int $id): PgPanel|RbPanel
{
    $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$id]);
    if ($row === null) {
        throw new PanelError('panel not found');
    }
    return panel_client($row);
}

function panel_client_default(): PgPanel|RbPanel|null
{
    $row = DB::one('SELECT * FROM pg_panels WHERE active=1 ORDER BY is_default DESC, id LIMIT 1');
    return $row === null ? null : panel_client($row);
}

/** آیا این پنل API نقش (admin-role) دارد؟ پاسارگارد دارد، ربکا ندارد. */
function panel_has_roles(array $row): bool
{
    return panel_kind($row) !== 'rebecca';
}

/* ---------------------------------------------------------------- rb roles */

/** نقش‌های تعریف‌شده برای یک پنل ربکا (خالی برای پنل پاسارگارد). */
function rb_roles_all(int $panelId): array
{
    if ($panelId <= 0) {
        return [];
    }
    return DB::all('SELECT * FROM rb_roles WHERE panel_id=? AND active=1 ORDER BY id', [$panelId]);
}

function rb_role_get(int $roleId): ?array
{
    if ($roleId <= 0) {
        return null;
    }
    return DB::one('SELECT * FROM rb_roles WHERE id=?', [$roleId]);
}

/**
 * کاتالوگ رسمی دسترسی‌های ربکا — همان پنج گروهی که در پنل هست
 * (users / admin_management / sections / self_permissions / sudo).
 * کلید = مسیر نقطه‌ای، مقدار = [برچسب فارسی، گروه].
 */
function rb_permission_catalog(): array
{
    /* [نام کامل برای متن، گروه، نام کوتاهِ دکمه] */
    return [
        /* کاربران */
        'users.create'                  => ['ساخت کاربر', 'users', 'ساخت کاربر'],
        'users.delete'                  => ['حذف کاربر', 'users', 'حذف کاربر'],
        'users.reset_usage'             => ['ریست مصرف', 'users', 'ریست مصرف'],
        'users.periodic_usage_reset'    => ['ریست دوره‌ای', 'users', 'ریست دوره‌ای'],
        'users.revoke'                  => ['لغو لینک', 'users', 'لغو لینک'],
        'users.create_on_hold'          => ['کاربر معلق', 'users', 'کاربر معلق'],
        'users.allow_unlimited_data'    => ['حجم نامحدود', 'users', 'حجم نامحدود'],
        'users.allow_unlimited_expire'  => ['انقضای نامحدود', 'users', 'انقضا نامحدود'],
        'users.allow_next_plan'         => ['پلن بعدی', 'users', 'پلن بعدی'],
        'users.advanced_actions'        => ['عملیات پیشرفته', 'users', 'عملیات پیشرفته'],
        'users.set_flow'                => ['تنظیم فلو', 'users', 'تنظیم فلو'],
        'users.allow_custom_key'        => ['کلید سفارشی', 'users', 'کلید سفارشی'],
        'users.manage_speed_limit'      => ['مدیریت سرعت', 'users', 'مدیریت سرعت'],
        'users.manage_ip_limit'         => ['مدیریت IP', 'users', 'مدیریت IP'],
        /* مدیریت ادمین‌ها */
        'admin_management.can_view'     => ['مشاهدهٔ ادمین‌ها', 'admin_management', 'مشاهده ادمین'],
        'admin_management.can_edit'     => ['ساخت یا ویرایش ادمین‌ها', 'admin_management', 'ساخت ادمین'],
        'admin_management.can_manage_sudo' => ['مدیریت ادمین‌های سودو', 'admin_management', 'مدیریت سودو'],
        'admin_management.manage_sessions' => ['مدیریت سشن‌های ادمین‌ها', 'admin_management', 'سشن ادمین‌ها'],
        'admin_management.manage_2fa'   => ['مدیریت احراز دوعاملی ادمین‌ها', 'admin_management', '2FA ادمین‌ها'],
        /* بخش‌ها */
        'sections.usage'                => ['بخش مصرف', 'sections', 'بخش مصرف'],
        'sections.admins'               => ['بخش مدیران', 'sections', 'بخش مدیران'],
        'sections.services'             => ['بخش سرویس‌ها', 'sections', 'بخش سرویس‌ها'],
        'sections.hosts'                => ['بخش هاست‌ها', 'sections', 'بخش هاست‌ها'],
        'sections.nodes'                => ['بخش نودها', 'sections', 'بخش نودها'],
        'sections.integrations'         => ['بخش یکپارچه‌سازی', 'sections', 'یکپارچه‌سازی'],
        'sections.xray'                 => ['بخش Xray', 'sections', 'بخش Xray'],
        /* دسترسی‌های شخصی */
        'self_permissions.self_myaccount' => ['دسترسی به حساب من', 'self_permissions', 'حساب من'],
        'self_permissions.self_change_password' => ['تغییر رمز عبور خود', 'self_permissions', 'تغییر رمز'],
        'self_permissions.self_api_keys' => ['مدیریت کلیدهای API خود', 'self_permissions', 'کلید API'],
        'self_permissions.self_sessions' => ['مدیریت سشن‌های ورود خود', 'self_permissions', 'سشن‌های من'],
        'self_permissions.self_2fa'      => ['مدیریت احراز دوعاملی خود', 'self_permissions', '2FA من'],
        'self_permissions.self_placeholders' => ['مدیریت پلیس‌هولدرها', 'self_permissions', 'پلیس‌هولدر'],
        /* دسترسی‌های سودو */
        'sudo.nodes'                    => ['عملیات نودها', 'sudo', 'عملیات نودها'],
        'sudo.xray'                     => ['هستهٔ Xray و اینباندها', 'sudo', 'Xray و اینباند'],
        'sudo.settings'                 => ['تنظیمات پنل', 'sudo', 'تنظیمات پنل'],
        'sudo.subscriptions'            => ['تنظیمات سابسکریپشن', 'sudo', 'سابسکریپشن'],
        'sudo.backups'                  => ['عملیات پشتیبان‌گیری', 'sudo', 'پشتیبان‌گیری'],
        'sudo.maintenance'              => ['عملیات نگهداری', 'sudo', 'نگهداری'],
        'sudo.phpmyadmin'               => ['phpMyAdmin', 'sudo', 'phpMyAdmin'],
        'sudo.notes'                    => ['یادداشت روی ادمین/هاست/اینباند', 'sudo', 'یادداشت‌ها'],
    ];
}

/** برچسب کوتاه دکمهٔ یک دسترسی. */
function rb_perm_short(string $code): string
{
    $map = rb_permission_catalog();
    return (string) ($map[$code][2] ?? $map[$code][0] ?? $code);
}

/**
 * محدودیت‌های عددیِ سطحِ ادمین (همان چهار فیلدی که در پنل ربکا خالی می‌گذاری).
 * کلیدِ نقطه‌ای چون در همان ساختار permissions می‌نشیند.
 */
function rb_admin_limit_catalog(): array
{
    return [
        'users.max_data_limit_per_user' => ['بیشترین حجم هر کاربر', 'GB', 100000],
        'users.min_data_limit_per_user' => ['کمترین حجم هر کاربر', 'GB', 100000],
        'users.max_speed_limit_per_user' => ['بیشترین سقف سرعت', 'Mbps', 10000],
        'users.max_ip_limit_per_user'   => ['بیشترین تعداد IP', 'دستگاه', 1000],
    ];
}

/** گروه‌های دسترسی — یکی‌یکی در ویرایشگر نمایش داده می‌شوند. */
function rb_permission_groups(): array
{
    return [
        'users'             => ['👤 کاربران', 'users'],
        'admin_management'  => ['🛡 مدیریت ادمین‌ها', 'admin_management'],
        'sections'          => ['🧩 بخش‌ها', 'sections'],
        'self_permissions'  => ['🙋 دسترسی‌های شخصی', 'self_permissions'],
        'sudo'              => ['⚙️ دسترسی‌های سودو', 'sudo'],
    ];
}

/** کلیدهای هر گروه، به ترتیبِ کاتالوگ. */
function rb_group_keys(string $group): array
{
    $keys = [];
    foreach (rb_permission_catalog() as $key => $meta) {
        if ($meta[1] === $group) {
            $keys[] = $key;
        }
    }
    return $keys;
}

/**
 * نقش‌های آمادهٔ خودِ ربکا؛ کلیدها دقیقاً از خود پنل خوانده شده‌اند
 * (standard / sudo / full_access).
 */
function rb_base_presets(): array
{
    /* «حذف کاربر» و «ریست مصرف» در همهٔ نقش‌های آماده روشن‌اند: پنل هم موقع
       ساختن ادمین با این نقش‌ها همین دو را روشن می‌دهد (تصمیم صاحب پنل). */
    $standard = ['users.create', 'users.delete', 'users.reset_usage',
        'users.periodic_usage_reset', 'users.revoke',
        'users.create_on_hold', 'users.allow_unlimited_data', 'users.allow_unlimited_expire',
        'users.allow_next_plan', 'users.advanced_actions', 'users.manage_speed_limit',
        'users.manage_ip_limit', 'sections.hosts', 'self_permissions.self_2fa',
        'self_permissions.self_api_keys', 'self_permissions.self_change_password',
        'self_permissions.self_myaccount', 'self_permissions.self_sessions'];
    $sudo = array_merge($standard, ['users.set_flow',
        'users.allow_custom_key', 'admin_management.can_view', 'admin_management.can_edit',
        'sections.usage', 'sections.admins', 'sections.services', 'sections.nodes',
        'sections.integrations', 'sections.xray', 'self_permissions.self_placeholders',
        'sudo.nodes', 'sudo.xray', 'sudo.settings', 'sudo.subscriptions', 'sudo.backups',
        'sudo.maintenance', 'sudo.phpmyadmin', 'sudo.notes']);
    return [
        'standard'    => ['label' => 'معمولی', 'emoji' => '👤',
            'note' => 'نقش شخصی — کاربر عادی می‌سازد و مدیریت می‌کند.', 'keys' => $standard],
        'sudo'        => ['label' => 'سودو', 'emoji' => '🛡',
            'note' => 'دستیار مدیر — ادمین‌ها، سرویس‌ها، نودها و تنظیمات را می‌بیند.',
            'keys' => $sudo],
        'full_access' => ['label' => 'دسترسی کامل', 'emoji' => '👑',
            'note' => 'مالکِ پنل — همهٔ دسترسی‌ها.', 'keys' => array_keys(rb_permission_catalog())],
    ];
}

/**
 * ماتریس دسترسیِ «نقش اصلی» را از خودِ پنل می‌خواند (نه از عکس و نه از حافظه):
 * یک ادمین موقت با همان نقش و بدون permissions ساخته می‌شود، ماتریسش خوانده
 * و ادمین پاک می‌شود؛ نتیجه ۱۲ ساعت کش می‌شود.
 *
 * @return string[] کلیدهای نقطه‌ایِ روشن ([] یعنی نشد — از پیش‌فرض استفاده کن)
 */
function rb_panel_role_template(int $panelId, string $base, bool $force = false): array
{
    $catalog = rb_permission_catalog();
    if (!isset(rb_base_presets()[$base])) {
        return [];
    }
    if ($base === 'full_access') {
        /* ساختِ ادمین full_access و پاک‌کردنش با API ممکن نیست (۴۰۳)؛ خودِ
           تعریفِ این نقش «همهٔ ۴۰ دسترسی» است. */
        return array_keys($catalog);
    }
    $cacheKey = 'rb_tpl_' . $panelId;
    $cache = json_decode((string) set_get($cacheKey, '{}'), true);
    if (!is_array($cache)) {
        $cache = [];
    }
    $stamp = (int) ($cache['ts'] ?? 0);
    if (!$force && $stamp > 0 && (now_ts() - $stamp) < 43200
        && !empty($cache['keys'][$base]) && is_array($cache['keys'][$base])) {
        return rb_role_force_on(array_values(
            array_intersect((array) $cache['keys'][$base], array_keys($catalog))));
    }
    $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
    if ($row === null || panel_kind($row) !== 'rebecca') {
        return [];
    }
    $panel = new RbPanel($row);
    $username = 'sibtpl' . substr((string) mt_rand(100000, 999999), 0, 6);
    $password = 'T' . bin2hex(random_bytes(5)) . '!9a';
    $keys = [];
    try {
        $panel->raw('POST', '/api/admin', ['username' => $username, 'password' => $password,
            'role' => $base, 'status' => 'active']);
        $info = $panel->admin_info($username);
        $perms = (array) ($info['permissions'] ?? []);
        foreach ($perms as $group => $fields) {
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $field => $value) {
                if ($value === true) {
                    $keys[] = $group . '.' . $field;
                }
            }
        }
        $keys = array_values(array_intersect($keys, array_keys($catalog)));
    } catch (Throwable $ex) {
        log_line('warning', 'rb role template ' . $base . ' failed: ' . $ex->getMessage());
    } finally {
        if ($keys !== []) {
            try {
                $panel->delete_admin_by_username($username);
            } catch (Throwable $ex) {
                log_line('warning', 'rb role template cleanup: ' . $ex->getMessage());
                try {
                    $panel->update_admin($username, ['role' => 'standard']);
                    $panel->delete_admin_by_username($username);
                } catch (Throwable $ex2) {
                    try {
                        $panel->raw('POST', '/api/admin/' . rawurlencode($username) . '/disable');
                    } catch (Throwable $ex3) {
                        log_line('error', 'rb role template left behind: ' . $username);
                    }
                }
            }
        }
    }
    if ($keys === []) {
        return [];
    }
    $keys = rb_role_force_on($keys);
    $cache['keys'] = is_array($cache['keys'] ?? null) ? $cache['keys'] : [];
    $cache['keys'][$base] = $keys;
    $cache['ts'] = now_ts();
    set_put($cacheKey, json_encode($cache, JSON_UNESCAPED_UNICODE));
    set_put('rb_tpl_stamp_' . $panelId, (string) now_ts());
    return $keys;
}

/**
 * دو دسترسی‌ای که در همهٔ نقش‌های آماده همیشه روشن‌اند: «حذف کاربر» و
 * «ریست مصرف». (پنل هم موقع ساخت ادمین با نقش آماده همین دو را روشن می‌دهد.)
 */
function rb_role_force_on(array $keys): array
{
    foreach (['users.delete', 'users.reset_usage'] as $always) {
        if (!in_array($always, $keys, true)) {
            $keys[] = $always;
        }
    }
    /* ترتیب را بر اساس کاتالوگ یکدست کن */
    $order = array_keys(rb_permission_catalog());
    $keys = array_values(array_intersect($order, $keys));
    return $keys;
}

/**
 * کدام بخش‌ها و کلیدها برای هر نقش «قابل تنظیم» است.
 * ربکا: دسترسی‌های ادمین‌ها و سودو مالِ نقش سودو/دسترسی کامل است؛ نقش معمولی
 * اصلاً چنین کلیدهایی ندارد. پس فقط کلیدهای خودِ همان نقش نشان داده می‌شوند.
 */
/**
 * ماتریس دسترسی هر نقش، دقیقاً همان چیزی که خودِ پنل ربکا می‌دهد.
 * (منبع: پاسخِ پنل هنگام ساخت ادمینِ موقت با هر نقش؛ fallback آفلاین)
 *   · معمولی (standard): ۱۸ کلید — از بخش‌ها فقط «هاست‌ها»، بدون مدیریت
 *     ادمین‌ها، بدون هیچ کلید سودو، بدون set_flow و allow_custom_key.
 *   · سودو (sudo): ۳۷ کلید — از مدیریت ادمین‌ها فقط «مشاهده» و «ویرایش».
 *   · کامل (full_access): هر ۴۰ کلید — چیزی نیست که نداشته باشد.
 */
function rb_role_key_matrix(): array
{
    $usersAll = ['users.create', 'users.delete', 'users.reset_usage', 'users.periodic_usage_reset',
        'users.revoke', 'users.create_on_hold', 'users.allow_unlimited_data',
        'users.allow_unlimited_expire', 'users.allow_next_plan', 'users.advanced_actions',
        'users.set_flow', 'users.allow_custom_key', 'users.manage_speed_limit', 'users.manage_ip_limit'];
    $usersStd = array_values(array_diff($usersAll, ['users.set_flow', 'users.allow_custom_key']));
    $sections = ['sections.usage', 'sections.admins', 'sections.services', 'sections.hosts',
        'sections.nodes', 'sections.integrations', 'sections.xray'];
    $selfStd = ['self_permissions.self_myaccount', 'self_permissions.self_change_password',
        'self_permissions.self_api_keys', 'self_permissions.self_sessions',
        'self_permissions.self_2fa'];
    $sudoKeys = ['sudo.nodes', 'sudo.xray', 'sudo.settings', 'sudo.subscriptions',
        'sudo.backups', 'sudo.maintenance', 'sudo.phpmyadmin', 'sudo.notes'];
    return [
        'standard' => array_merge($usersStd, ['sections.hosts'], $selfStd),
        'sudo' => array_merge($usersAll,
            ['admin_management.can_view', 'admin_management.can_edit'],
            $sections,
            array_merge($selfStd, ['self_permissions.self_placeholders']),
            $sudoKeys),
        'full_access' => array_keys(rb_permission_catalog()),
    ];
}

/** کلیدهای قالبِ نقش از کشِ خود پنل — بدون هیچ درخواست شبکه‌ای. */
function rb_role_template_cached(int $panelId, string $base): array
{
    $catalog = array_keys(rb_permission_catalog());
    $cache = json_decode((string) set_get('rb_tpl_' . $panelId, '{}'), true);
    if (!is_array($cache) || !isset($cache['keys'][$base]) || !is_array($cache['keys'][$base])) {
        return [];
    }
    $set = array_flip(array_map('strval', (array) $cache['keys'][$base]));
    return array_values(array_filter($catalog, fn($key) => isset($set[$key])));
}

/**
 * کلیدهایی که «این نقش» واقعاً می‌تواند داشته باشد — به ترتیب کاتالوگ.
 * هیچ کلیدی بیرون از این لیست نه نمایش داده می‌شود، نه ذخیره.
 */
function rb_role_available_keys(int $panelId, string $base): array
{
    $catalog = array_keys(rb_permission_catalog());
    if ($base === 'full_access') {
        return $catalog;
    }
    $keys = rb_role_template_cached($panelId, $base);
    if ($keys === []) {
        $keys = rb_role_key_matrix()[$base] ?? [];
    }
    $set = array_flip($keys);
    $out = array_values(array_filter($catalog, fn($key) => isset($set[$key])));
    return $out !== [] ? $out : (rb_role_key_matrix()['standard'] ?? []);
}

function rb_role_allowed_groups(string $base, int $panelId = 0): array
{
    $out = [];
    foreach (array_keys(rb_permission_groups()) as $group) {
        if (rb_role_section_keys($base, $group, $panelId) !== []) {
            $out[] = $group;
        }
    }
    return $out;
}

/** آیا این نقش اجازهٔ داشتن/تنظیم این کلید را دارد؟ */
function rb_role_allows_key(string $base, string $key, int $panelId = 0): bool
{
    return in_array((string) $key, rb_role_available_keys($panelId, $base), true);
}

/** فیلتر یک لیست کلید بر اساس نقش. */
function rb_role_filter_keys(string $base, array $keys, int $panelId = 0): array
{
    $available = rb_role_available_keys($panelId, $base);
    $out = [];
    foreach ($keys as $key) {
        $key = (string) $key;
        if (in_array($key, $available, true)) {
            $out[] = $key;
        }
    }
    return array_values(array_unique($out));
}

/** کلیدهای یک بخش که برای این نقش قابل تنظیم است. */
function rb_role_section_keys(string $base, string $group, int $panelId = 0): array
{
    $out = [];
    foreach (rb_role_available_keys($panelId, $base) as $key) {
        if ((string) strstr($key, '.', true) === $group) {
            $out[] = $key;
        }
    }
    return $out;
}

/** کلیدهای مؤثر یک نقش آماده: اول از پنل، بعد پیش‌فرض داخلی. */
function rb_role_template_keys(int $panelId, string $base): array
{
    $fromPanel = rb_panel_role_template($panelId, $base);
    $keys = $fromPanel !== [] ? $fromPanel : rb_preset_keys($base);
    return rb_role_filter_keys($base, $keys, $panelId);
}

/** کلیدهای یک نقش آماده. */
function rb_preset_keys(string $base): array
{
    $all = rb_base_presets();
    return $all[$base]['keys'] ?? $all['standard']['keys'];
}

/** برچسب فارسی نقش آماده. */
function rb_base_label(string $base): string
{
    $all = rb_base_presets();
    $meta = $all[$base] ?? $all['standard'];
    return $meta['emoji'] . ' ' . $meta['label'];
}

/** دیکشنری permissions از روی نقش ذخیره‌شده (کلیدهای نقطه‌ای → ساختار تودرتو). */
function rb_permissions_build(array $keys): array
{
    $perms = [];
    foreach ($keys as $path) {
        $parts = explode('.', (string) $path);
        if (count($parts) !== 2) {
            continue;
        }
        $perms[$parts[0]][$parts[1]] = true;
    }
    /* ساختار پایه همیشه هست تا پنل خطای «permissions نامعتبر» ندهد.
       گروه خالی باید آبجکت {} برود، نه آراِی [] — وگرنه ربکا ۴۲۲ می‌دهد. */
    foreach (['users', 'admin_management', 'sections', 'self_permissions', 'sudo'] as $group) {
        $perms[$group] = !empty($perms[$group]) ? (array) $perms[$group] : new stdClass();
    }
    return $perms;
}

function rb_role_service_ids(array $role): array
{
    $raw = json_decode((string) ($role['services'] ?? '[]'), true);
    if (!is_array($raw)) {
        return [];
    }
    $ids = [];
    foreach ($raw as $id) {
        $ids[] = (int) $id;
    }
    return array_values(array_filter($ids, static fn (int $i): bool => $i > 0));
}

function rb_role_permission_keys(array $role): array
{
    $raw = json_decode((string) ($role['permissions'] ?? '[]'), true);
    return is_array($raw) ? array_values(array_map('strval', $raw)) : [];
}

/** لیست سرویس‌های پنل برای انتخاب در نقش (کش کوتاه‌عمر برای هر پنل). */
function rb_panel_services(array $panelRow): array
{
    $key = 'rb_services_' . (int) ($panelRow['id'] ?? 0);
    if (isset($GLOBALS[$key]) && is_array($GLOBALS[$key])) {
        return $GLOBALS[$key];
    }
    try {
        $client = panel_client($panelRow);
        $list = $client instanceof RbPanel ? $client->services() : [];
    } catch (Throwable $ex) {
        log_line('warning', 'rb services failed: ' . $ex->getMessage());
        return [];
    }
    $GLOBALS[$key] = $list;
    return $list;
}

/* ------------------------------------------------------------------ client */

final class RbPanel
{
    private array $row;
    private ?string $token = null;
    private int $tokenAt = 0;

    public function __construct(array $row)
    {
        $this->row = $row;
    }

    public function row(): array
    {
        return $this->row;
    }

    public function name(): string
    {
        return (string) ($this->row['name'] ?? 'rebecca');
    }

    public function auth_mode(): string
    {
        return $this->apiKey() !== '' ? 'api_key' : 'password';
    }

    /** کلید API رسمی ربکا (rk_…) از ستون api_key خوانده می‌شود. */
    public function apiKey(): string
    {
        return trim((string) ($this->row['api_key'] ?? ''));
    }

    public function has_key(): bool
    {
        return $this->apiKey() !== ''
            || ($this->username() !== '' && $this->password() !== '');
    }

    public function username(): string
    {
        return trim((string) ($this->row['username'] ?? ''));
    }

    public function password(): string
    {
        return (string) ($this->row['password'] ?? '');
    }

    public function base(): string
    {
        return normalize_panel_url((string) ($this->row['url'] ?? ''));
    }

    public static function from_id(int $id): self
    {
        $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$id]);
        if ($row === null) {
            throw new PanelError('panel not found');
        }
        return new self($row);
    }

    public static function default_panel(): ?self
    {
        $row = DB::one('SELECT * FROM pg_panels WHERE active=1 ORDER BY is_default DESC, id LIMIT 1');
        return $row === null ? null : new self($row);
    }

    /** احراز هویت: کلید API رسمی (rk_…)؛ فقط برای پنل‌های قدیمی، JWT یوزرنیم/رمز. */
    public function login(bool $force = false): void
    {
        if ($this->apiKey() !== '') {
            $this->token = $this->apiKey();
            $this->tokenAt = now_ts();
            return;
        }
        if (!$this->has_key()) {
            throw new PanelError('کلید API این پنل تنظیم نشده است؛ از My Account → API Keys یک کلید بسازید');
        }
        if (!$force && $this->token !== null && (now_ts() - $this->tokenAt) < 3000) {
            return;
        }
        if (panel_link_offline($this->row)) {
            throw new PanelError('connection failed: panel link is offline (retry later)');
        }
        $url = $this->base() . '/api/admin/token';
        $body = http_build_query(['username' => $this->username(), 'password' => $this->password()]);
        $timeout = max(5, min(120, set_int('panel_test_timeout', 20)));
        [$payload, $error, $status] = http_request('POST', $url,
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            $body, true, $timeout);
        if ($payload === null) {
            panel_link_note($this->row, false, (string) $error);
            throw new PanelError('connection failed: ' . $error);
        }
        $decoded = json_decode((string) $payload, true);
        if ($status >= 400 || !is_array($decoded) || empty($decoded['access_token'])) {
            panel_link_note($this->row, true);
            $detail = panel_error_detail($decoded, (string) $payload);
            throw new PanelError('login failed: HTTP ' . $status . ($detail !== '' ? ' — ' . $detail : ''), $status);
        }
        panel_link_note($this->row, true);
        $this->token = (string) $decoded['access_token'];
        $this->tokenAt = now_ts();
    }

    /** یک تماس REST با توکن Bearer؛ ۴۰۱ ⇒ یک بار ورود دوباره. */
    public function request(string $method, string $path, ?array $json = null, array $query = [], bool $retry = true): array
    {
        $this->login();
        if (panel_link_offline($this->row)) {
            throw new PanelError('connection failed: panel link is offline (retry later)');
        }
        $url = $this->base() . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->token];
        $body = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($json, JSON_UNESCAPED_UNICODE);
        }
        $timeout = isset($GLOBALS['wallet_status_timeout']) ? (int) $GLOBALS['wallet_status_timeout']
            : max(5, min(120, set_int('panel_test_timeout', 20)));
        [$payload, $error, $status] = http_request($method, $url, $headers, $body, true, $timeout);
        if ($payload === null) {
            panel_link_note($this->row, false, (string) $error);
            throw new PanelError('connection failed: ' . $error);
        }
        panel_link_note($this->row, true);
        $decoded = json_decode((string) $payload, true);
        if ($status === 401) {
            panel_link_note($this->row, true);
            throw new PanelError('کلید API پنل ربکا معتبر نیست (۴۰۱) — کلید را در «پنل‌های من» عوض کنید', 401);
        }
        if ($status >= 400) {
            $detail = panel_error_detail($decoded, (string) $payload);
            throw new PanelError('HTTP ' . $status . ($detail !== '' ? ' — ' . $detail : ''), $status);
        }
        return is_array($decoded) ? $decoded : [];
    }

    /** مثل request() ولی مقدار خام JSON را برمی‌گرداند (بعضی مسیرها عدد/رشته می‌دهند). */
    public function raw(string $method, string $path, ?array $json = null, array $query = []): mixed
    {
        $this->login();
        if (panel_link_offline($this->row)) {
            throw new PanelError('connection failed: panel link is offline (retry later)');
        }
        $url = $this->base() . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->token];
        $body = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($json, JSON_UNESCAPED_UNICODE);
        }
        $timeout = isset($GLOBALS['wallet_status_timeout']) ? (int) $GLOBALS['wallet_status_timeout']
            : max(5, min(120, set_int('panel_test_timeout', 20)));
        [$payload, $error, $status] = http_request($method, $url, $headers, $body, true, $timeout);
        if ($payload === null) {
            panel_link_note($this->row, false, (string) $error);
            throw new PanelError('connection failed: ' . $error);
        }
        panel_link_note($this->row, true);
        $decoded = json_decode((string) $payload, true);
        if ($status >= 400) {
            throw new PanelError('HTTP ' . $status . ' — ' . panel_error_detail($decoded, (string) $payload), $status);
        }
        return $decoded;
    }

    public function me(): array
    {
        return $this->request('GET', '/api/admin');
    }

    public function own_admin_info(): array
    {
        return $this->me();
    }

    /** نقش‌های این پنل = پریست‌های خودِ ربات (ربکا نقشِ API ندارد). */
    public function roles(): array
    {
        $out = [];
        foreach (rb_roles_all((int) ($this->row['id'] ?? 0)) as $role) {
            $out[] = [
                'id'          => (int) $role['id'],
                'name'        => (string) $role['name'],
                'is_owner'    => false,
                'users_limit' => (int) ($role['users_limit'] ?? 0),
            ];
        }
        return $out;
    }

    /** گروه‌ها؛ پیش‌فرض گروه‌های «ادمین» (چون گروه کاربر با آنها قاطی نشود). */
    public function groups(string $type = 'admin'): array
    {
        $data = $this->request('GET', '/api/groups', null,
            $type !== '' ? ['type' => $type] : []);
        $list = $data['groups'] ?? $data;
        return is_array($list) ? $list : [];
    }

    /** گروهِ «ادمین» با این نام را برمی‌گرداند و اگر نبود می‌سازد. */
    public function group_ensure(string $name): int
    {
        $name = trim(mb_substr($name, 0, 60));
        if ($name === '') {
            return 0;
        }
        foreach ($this->groups() as $group) {
            if (mb_strtolower((string) ($group['name'] ?? '')) === mb_strtolower($name)
                && (string) ($group['type'] ?? 'admin') !== 'user') {
                return (int) ($group['id'] ?? 0);
            }
        }
        try {
            $res = $this->request('POST', '/api/groups', ['name' => $name, 'type' => 'admin']);
            return (int) ($res['id'] ?? 0);
        } catch (PanelError $ex) {
            /* ۴۰۹ = همین نام از قبل هست؛ شناسه‌اش را از فهرست برمی‌گردانیم. */
            if ($ex->status === 409) {
                foreach ($this->groups() as $group) {
                    if (mb_strtolower((string) ($group['name'] ?? '')) === mb_strtolower($name)) {
                        return (int) ($group['id'] ?? 0);
                    }
                }
                return 0;
            }
            throw $ex;
        }
    }

    /** سرویس‌های پنل (برای انتخاب دسترسی نقش و برای تخصیص به ادمین). */
    public function services(): array
    {
        $data = $this->request('GET', '/api/v2/services');
        $list = $data['services'] ?? $data;
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $svc) {
            if (!is_array($svc)) {
                continue;
            }
            $out[] = [
                'id'       => (int) ($svc['id'] ?? 0),
                'name'     => (string) ($svc['name'] ?? ('سرویس ' . ($svc['id'] ?? ''))),
                'users'    => (int) ($svc['user_count'] ?? 0),
                'used'     => (int) ($svc['used_traffic'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * ساخت ادمین. امضای متد مثل PgPanel است تا مسیر تحویلِ موجود بدون تغییر
     * کار کند: $roleId اینجا شناسهٔ نقشِ ذخیره‌شده در ربات است.
     */
    public function create_admin(string $username, string $password, int $roleId, array $extra = []): array
    {
        $role = rb_role_get($roleId);
        if ($role === null) {
            throw new PanelError('نقش ربکای انتخاب‌شده پیدا نشد؛ دوباره نقش بسازید');
        }
        $body = [
            'username' => $username,
            'password' => $password,
            'role'     => (string) ($role['role'] ?? '') !== '' ? (string) $role['role'] : 'standard',
            'status'   => (string) ($extra['status'] ?? '') !== '' ? (string) $extra['status'] : 'active',
            'permissions' => rb_permissions_build(rb_role_permission_keys($role)),
            'show_user_traffic' => true,
        ];
        $services = rb_role_service_ids($role);
        if (!$services) {
            /* «هیچ سرویسی انتخاب نشده» یعنی همهٔ سرویس‌های پنل؛ در ربکا لیست خالی
               به معنی «بدون سرویس» خوانده می‌شود و ادمین بی‌سرویس می‌ماند. */
            try {
                foreach ($this->services() as $svc) {
                    $sid = (int) ($svc['id'] ?? 0);
                    if ($sid > 0) {
                        $services[] = $sid;
                    }
                }
            } catch (Throwable $ex) {
                log_line('warning', 'rb service list for admin create failed: ' . $ex->getMessage());
            }
        }
        if ($services) {
            $body['services'] = array_values(array_unique($services));
        }
        if (isset($extra['data_limit']) && (int) $extra['data_limit'] > 0) {
            $body['data_limit'] = (int) $extra['data_limit'];
        }
        if (!empty($extra['expire'])) {
            /* ربکا فیلد expire را int64 (epoch ثانیه) می‌خواهد؛ رشتهٔ ISO باعث
               خطای «cannot unmarshal string into ... expire of type int64» می‌شد. */
            $expire = $extra['expire'];
            $expireTs = is_numeric($expire) ? (int) $expire : panel_datetime_ts((string) $expire);
            if ($expireTs > 0) {
                $body['expire'] = $expireTs;
            }
        }
        if (isset($extra['users_limit']) && (int) $extra['users_limit'] > 0) {
            $body['users_limit'] = (int) $extra['users_limit'];
        }
        if (!empty($extra['note'])) {
            $body['note'] = mb_substr((string) $extra['note'], 0, 190);
        }
        $perms = (array) ($body['permissions']['users'] ?? []);
        $ipLimit = (int) ($extra['ip_limit'] ?? 0);
        if ($ipLimit > 0) {
            $perms['max_ip_limit_per_user'] = $ipLimit;
            $perms['manage_ip_limit'] = true;
        }
        $speed = (int) ($extra['speed_limit'] ?? 0);
        if ($speed > 0) {
            $perms['max_speed_limit_per_user'] = $speed;
            $perms['manage_speed_limit'] = true;
        }
        $body['permissions']['users'] = $perms;
        if (!empty($extra['group_id'])) {
            $body['group_ids'] = [(int) $extra['group_id']];
        }
        return $this->request('POST', '/api/admin', $body);
    }

    public function admin_by_username(string $username): ?array
    {
        try {
            return $this->admin_info($username);
        } catch (Throwable $ex) {
            if ($ex instanceof PanelError && $ex->status === 0) {
                throw $ex;
            }
            return null;
        }
    }

    public function admin_info(string $username): array
    {
        $username = trim($username);
        if ($username === '') {
            throw new PanelError('admin username is empty; refusing to read panel-wide stats');
        }
        $data = $this->request('GET', '/api/admins', null, ['username' => $username, 'limit' => 50]);
        $admins = $data['admins'] ?? [];
        if (is_array($admins)) {
            foreach ($admins as $row) {
                if (is_array($row)
                    && mb_strtolower((string) ($row['username'] ?? '')) === mb_strtolower($username)) {
                    return $this->normalize_admin($row);
                }
            }
        }
        throw new PanelError('admin not found: ' . $username);
    }

    /** یکسان‌سازی نام فیلدها با پاسارگارد تا مترِ موجود بدون تغییر بخواند. */
    private function normalize_admin(array $row): array
    {
        $row['users_usage'] = (int) ($row['users_usage'] ?? $row['lifetime_usage'] ?? 0);
        $row['lifetime_usage'] = (int) ($row['lifetime_usage'] ?? $row['users_usage'] ?? 0);
        $row['users_count'] = (int) ($row['users_count'] ?? $row['active_users'] ?? 0);
        $row['is_active'] = ((string) ($row['status'] ?? 'active')) === 'active';
        return $row;
    }

    public function delete_admin(int $id): void
    {
        $username = $this->admin_username_by_id($id);
        if ($username !== '') {
            $this->delete_admin_by_username($username);
        }
    }

    public function delete_admin_by_username(string $username): void
    {
        $this->request('DELETE', '/api/admin/' . rawurlencode($username));
    }

    public function delete_admin_with_users(string $username): array
    {
        /* ربکا با حذف ادمین، کاربرانش را هم پاک می‌کند؛ فهرست کاربران قبل از حذف
           برای گزارش برگردانده می‌شود. */
        $touched = [];
        try {
            foreach ($this->users_of($username, 100, 0) as $user) {
                $touched[] = ['id' => (int) ($user['id'] ?? 0), 'username' => (string) ($user['username'] ?? '')];
            }
        } catch (Throwable $ex) {
            /* فهرست کاربران اختیاری است؛ حذف ادمین نباید متوقف شود. */
        }
        $this->delete_admin_by_username($username);
        return ['deleted' => true, 'users' => $touched];
    }

    public function admin_username_by_id(int $adminId): string
    {
        if ($adminId <= 0) {
            return '';
        }
        if (isset($GLOBALS['rb_admin_name_cache'][$adminId])) {
            return (string) $GLOBALS['rb_admin_name_cache'][$adminId];
        }
        $data = $this->request('GET', '/api/admins', null, ['limit' => 500]);
        foreach ((array) ($data['admins'] ?? []) as $row) {
            if ((int) ($row['id'] ?? 0) === $adminId) {
                $name = (string) ($row['username'] ?? '');
                $GLOBALS['rb_admin_name_cache'][$adminId] = $name;
                return $name;
            }
        }
        return '';
    }

    public function update_admin(string $username, array $fields): array
    {
        return $this->request('PUT', '/api/admin/' . rawurlencode($username), $fields);
    }

    public function set_admin_users_limit(string $username, int $limit): array
    {
        return $this->update_admin($username, ['users_limit' => max(0, $limit)]);
    }

    public function set_password(string $username, string $password): array
    {
        return $this->update_admin($username, ['password' => $password]);
    }

    public function set_status(mixed $admin, string $status): array
    {
        $username = is_string($admin) ? $admin : (string) ($admin['username'] ?? '');
        $map = ['active' => 'active', 'disabled' => 'disabled', 'limited' => 'limited',
                'expired' => 'expired', 'on_hold' => 'on_hold'];
        return $this->update_admin($username, ['status' => $map[$status] ?? $status]);
    }

    /**
     * مصرف ادمین از مسیر رسمی GET /api/admin/usage/{username} (بایت).
     * خروجی با کلیدهای پاسارگارد هم سازگار است (total_users / data_limit / status)
     * چون موتور حساب‌داریِ مشترک همین کلیدها را می‌خواند.
     * اگر مسیر رسمی جواب نداد، جمع مصرف کاربران همان ادمین خوانده می‌شود؛
     * اگر آن هم نشد used_traffic = null برمی‌گردد تا «صفر جعلی» ثبت نشود.
     */
    public function usage(int $adminId, string $username = ''): array
    {
        $name = $username !== '' ? $username : $this->admin_username_by_id($adminId);
        $used = null;
        if ($name !== '') {
            try {
                $res = $this->raw('GET', '/api/admin/usage/' . rawurlencode($name));
                $used = is_numeric($res) ? (int) $res
                    : (int) ($res['used_traffic'] ?? $res['usage'] ?? 0);
            } catch (Throwable $ex) {
                log_line('warning', 'rb admin usage failed: ' . $ex->getMessage(), ['admin' => $name]);
            }
        }
        $row = $name !== '' ? $this->admin_info($name) : [];
        if ($used === null && $name !== '') {
            $sum = 0;
            $seen = 0;
            try {
                foreach ($this->users_of_all($name) as $user) {
                    if (isset($user['used_traffic'])) {
                        $sum += max(0, (int) $user['used_traffic']);
                        $seen++;
                    }
                }
                if ($seen > 0) {
                    $used = $sum;
                }
            } catch (Throwable $ex) {
                log_line('warning', 'rb usage fallback failed: ' . $ex->getMessage(), ['admin' => $name]);
            }
        }
        $usersCount = (int) ($row['users_count'] ?? 0);
        return [
            'used_traffic' => $used,
            'lifetime_used_traffic' => (int) ($row['lifetime_usage'] ?? ($used ?? 0)),
            'total_users' => $usersCount,
            'users_count' => $usersCount,
            'online_users' => (int) ($row['online_users'] ?? 0),
            'data_limit' => (int) ($row['data_limit'] ?? 0),
            'status' => (string) ($row['status'] ?? ''),
        ];
    }

    /* ---------------- مسیرهای رسمی کاربر (کاربر = کانفیگ) ---------------- */

    public function create_user(array $body): array
    {
        return $this->request('POST', '/api/user', $body);
    }

    public function update_user(string $username, array $body): array
    {
        return $this->request('PUT', '/api/user/' . rawurlencode($username), $body);
    }

    public function delete_user(string $username): void
    {
        $this->request('DELETE', '/api/user/' . rawurlencode($username));
    }

    public function reset_user_usage(string $username): array
    {
        return $this->request('POST', '/api/user/' . rawurlencode($username) . '/reset');
    }

    public function revoke_user_sub(string $username): array
    {
        return $this->request('POST', '/api/user/' . rawurlencode($username) . '/revoke_sub');
    }

    public function user_usage(string $username): array
    {
        $res = $this->request('GET', '/api/user/' . rawurlencode($username) . '/usage');
        return is_array($res) ? $res : [];
    }

    /* ---------------- آمار رسمی ادمین و پنل ---------------- */

    public function admin_usage_daily(string $username): array
    {
        return $this->request('GET', '/api/admin/' . rawurlencode($username) . '/usage/daily');
    }

    public function admin_usage_nodes(string $username): array
    {
        return $this->request('GET', '/api/admin/' . rawurlencode($username) . '/usage/nodes');
    }

    public function admins(): array
    {
        $data = $this->request('GET', '/api/admins');
        $list = $data['admins'] ?? $data;
        return is_array($list) ? $list : [];
    }

    public function set_admin_enabled(string $username, bool $on): array
    {
        return $this->request('POST', '/api/admin/' . rawurlencode($username)
            . ($on ? '/enable' : '/disable'));
    }

    public function nodes(): array
    {
        $data = $this->request('GET', '/api/nodes');
        $list = $data['nodes'] ?? $data;
        return is_array($list) ? $list : [];
    }

    public function nodes_usage(): array
    {
        return $this->request('GET', '/api/nodes/usage');
    }

    public function inbounds(): array
    {
        $data = $this->request('GET', '/api/inbounds');
        $list = $data['inbounds'] ?? $data;
        return is_array($list) ? $list : [];
    }

    public function system_stats(): array
    {
        return $this->request('GET', '/api/system');
    }

    public function users_of(string $adminUsername, int $limit = 200, int $offset = 0): array
    {
        $query = ['limit' => max(1, $limit), 'offset' => max(0, $offset)];
        if (trim($adminUsername) !== '') {
            /* پارامتر رسمی فیلتر مالک در GET /api/users */
            $query['owner'] = trim($adminUsername);
        }
        $data = $this->request('GET', '/api/users', null, $query);
        $list = $data['users'] ?? [];
        return is_array($list) ? $list : [];
    }

    /**
     * کاربرانِ آنلاین — برای موتور ساعتی. ردیفی که is_online دارد همان را ملاک
     * می‌گیریم؛ بقیه با تازگیِ online_at سنجیده می‌شوند (زمان پنل، نه ساعت سرور).
     */
    public function online_users_of(string $adminUsername, int $limit = 1000): array
    {
        $rows = $this->users_of_all($adminUsername);
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
        }
        $panelNow = $this->panel_now_ts() ?? now_ts();
        $out = [];
        foreach ($rows as $user) {
            if (array_key_exists('is_online', $user)) {
                if (!empty($user['is_online'])) {
                    $out[] = $user;
                }
                continue;
            }
            $ts = panel_datetime_ts($user['online_at'] ?? ($user['last_online'] ?? null));
            if ($ts > 0 && $panelNow - $ts <= 420) {
                $out[] = $user;
            }
        }
        return $out;
    }

    /** آمار سیستم از مسیر رسمی GET /api/system. */
    public function system_info(): array
    {
        try {
            return $this->system_stats();
        } catch (Throwable $ex) {
            return $this->me();
        }
    }

    /* --- سازگاری با PgPanel: این‌ها همیشه جواب می‌دهند و هرگز fatal نمی‌کنند --- */

    /** ربکا برای هر ادمین «online_users» رسمی می‌دهد ⇒ صورت‌حساب ساعتی پشتیبانی می‌شود. */
    public function online_billing_capability(): array
    {
        return ['ok' => true,
                'message' => 'شمارش کاربر آنلاین از فیلد رسمی online_users ادمین خوانده می‌شود'];
    }

    /** تعداد کاربران آنلاین یک ادمین (فیلد رسمی GET /api/admins). */
    public function admin_online_users(string $username): int
    {
        $row = $this->admin_info($username);
        return max(0, (int) ($row['online_users'] ?? 0));
    }

    /** همهٔ کاربران یک ادمین (یا همهٔ کاربران پنل وقتی نام خالی باشد). */
    public function users_of_all(string $adminUsername = ''): array
    {
        $out = [];
        $limit = 200;
        $offset = 0;
        for ($page = 0; $page < 50; $page++) {
            $query = ['limit' => $limit, 'offset' => $offset];
            if (trim($adminUsername) !== '') {
                $query['owner'] = trim($adminUsername);
            }
            $res = $this->request('GET', '/api/users', null, $query);
            $rows = (array) ($res['users'] ?? []);
            foreach ($rows as $row) {
                $out[] = $row;
            }
            if (count($rows) < $limit) {
                break;
            }
            $offset += $limit;
        }
        return $out;
    }

    public function user_info(mixed $ref): array
    {
        return $this->user_by_ref($ref);
    }

    /** کش کاربران یک نمونهٔ کلاینت — برای تبدیل شناسهٔ عددی به همان ردیف. */
    private array $usersCache = [];

    private function user_by_ref(mixed $ref): array
    {
        if (is_numeric($ref)) {
            $id = (int) $ref;
            if (isset($this->usersCache[$id])) {
                return $this->usersCache[$id];
            }
            foreach ($this->users_of_all('') as $row) {
                $rid = (int) ($row['id'] ?? 0);
                if ($rid > 0) {
                    $this->usersCache[$rid] = $row;
                }
            }
            if (isset($this->usersCache[$id])) {
                return $this->usersCache[$id];
            }
            try {
                return $this->request('GET', '/api/user/' . $id);
            } catch (Throwable $ex) {
                return [];
            }
        }
        $username = trim((string) $ref);
        if ($username === '') {
            return [];
        }
        $res = $this->request('GET', '/api/users', null, ['username' => $username, 'limit' => 50]);
        foreach ((array) ($res['users'] ?? []) as $row) {
            if ((string) ($row['username'] ?? '') === $username) {
                return $row;
            }
        }
        return [];
    }

    /**
     * وضعیت اتصال زندهٔ یک کاربر. ربکا فیلد رسمی is_online را در GET /api/users
     * می‌دهد؛ اگر false بود ولی online_at تازه بود، همان تازگی ملاک است.
     * کلید available مثل PgPanel برگردانده می‌شود تا موتور کیف‌پول/ساعتی
     * «نامعلوم» را با «آفلاین» قاطی نکند.
     */
    public function user_online_connections(mixed $ref): array
    {
        $row = $this->user_by_ref($ref);
        if ($row === []) {
            return ['connections' => 0, 'devices' => 0, 'available' => true, 'online' => false];
        }
        $online = !empty($row['is_online']);
        if (!$online) {
            $ts = panel_datetime_ts($row['online_at'] ?? ($row['last_online'] ?? null));
            $online = $ts > 0 && (now_ts() - $ts) <= 420;
        }
        $value = $online ? 1 : 0;
        return ['connections' => $value, 'devices' => $value,
                'available' => true, 'online' => $online];
    }

    /** ساعت خودِ پنل (از تاریخچهٔ CPU در GET /api/system) — برای مقایسهٔ زمان‌های بدون تایم‌زون. */
    public function panel_now_ts(): ?int
    {
        if (isset($GLOBALS['rb_panel_now_cache'][$this->base()])) {
            $cached = (int) $GLOBALS['rb_panel_now_cache'][$this->base()];
            return $cached > 0 ? $cached : null;
        }
        $now = 0;
        try {
            $sys = $this->system_stats();
            foreach ((array) ($sys['cpu_history'] ?? []) as $point) {
                $ts = (int) ($point['timestamp'] ?? 0);
                if ($ts > $now) {
                    $now = $ts;
                }
            }
            if ($now <= 0 && !empty($sys['uptime_seconds'])) {
                $now = now_ts();
            }
        } catch (Throwable $ex) {
            $now = 0;
        }
        $GLOBALS['rb_panel_now_cache'][$this->base()] = $now;
        return $now > 0 ? $now : null;
    }

    public function set_user_status(mixed $ref, string $status): array
    {
        $row = $this->user_by_ref($ref);
        $username = (string) ($row['username'] ?? (is_numeric($ref) ? '' : $ref));
        if ($username === '') {
            return ['ok' => false, 'detail' => 'کاربر پیدا نشد'];
        }
        return $this->request('PUT', '/api/user/' . rawurlencode($username), ['status' => $status]);
    }

    /** ربکا HWID ندارد؛ خروجی خالی تا جریان‌های کاربری نشکند. */
    public function reset_hwids(mixed $ref): array
    {
        return ['ok' => false, 'detail' => 'پنل ربکا HWID ندارد'];
    }

}
