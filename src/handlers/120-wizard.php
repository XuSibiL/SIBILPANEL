<?php
declare(strict_types=1);

/* 15) Wizard engine — هر ورودی چندمرحله‌ای از همین‌جا رد می‌شود */

function wiz_start(int $uid, string $flow, array $steps, array $context = []): void
{
    $state = ['flow' => $flow, 'i' => 0, 'steps' => $steps, 'values' => [],
              'ctx' => $context];
    State::set($uid, 'wiz', $state);
    wiz_render($uid, $state, $uid, null);
}

/**
 * شروع ویزارد «بی‌صدا»: فقط state را می‌نشاند و هیچ پیامی نمی‌فرستد.
 * برای جابه‌جایی میان دو ویزارد (مثل انتخاب پنل ربکا در ساخت محصول) لازم است،
 * وگرنه یک پیام «گام ۱ از …» اضافی زیر صفحهٔ فعلی ظاهر می‌شود.
 */
function wiz_start_silent(int $uid, string $flow, array $steps, array $context = []): void
{
    State::set($uid, 'wiz', ['flow' => $flow, 'i' => 0, 'steps' => $steps,
        'values' => [], 'ctx' => $context]);
}

function wiz_header(array $state): string
{
    $i = (int) $state['i'];
    $total = count($state['steps']);
    $title = $state['steps'][$i]['title'] ?? 'دریافت اطلاعات';
    return '<b>' . e($title) . '</b> · گام ' . fa_digits($i + 1) . ' از ' . fa_digits($total);
}

/**
 * تعریف یک گام ویزارد.
 * گزینه‌های دکمه‌ای باید قابل ذخیره در دیتابیس باشند (state به JSON می‌رود)،
 * پس یا «برچسب آماده» است («panels»، «roles») یا فهرستی از
 * ['label' => متن, 'value' => مقدار, 'style' => رنگ].
 */
function step_def(string $key, string $prompt, string $kind = 'text', mixed $default = null,
                  string $title = '', string|array|null $options = null): array
{
    return ['key' => $key, 'prompt' => $prompt, 'kind' => $kind,
            'default' => $default, 'title' => $title, 'options' => $options];
}

/** دکمه‌های یک گام را از روی برچسب/فهرست می‌سازد (همیشه از state خوانده می‌شود) */
function wiz_options(array $step, array $data): array
{
    $spec = $step['options'] ?? null;
    if (is_string($spec) && $spec === 'panels') {
        $rows = [];
        foreach (DB::all('SELECT * FROM pg_panels WHERE active=1 ORDER BY is_default DESC, id') as $row) {
            $rows[] = [btn((panel_kind($row) === 'rebecca' ? '🟣 ' : '🔌 ') . (string) $row['name'],
                'wiz:' . (int) $row['id'], null, 'success')];
        }
        if (!$rows) {
            $rows[] = [btn('➕ افزودن پنل پاسارگارد', 'ad:panel:new', null, 'danger')];
        }
        return $rows;
    }
    if (is_string($spec) && $spec === 'roles') {
        $panelId = (int) ($data['values']['panel_id'] ?? 0);
        if ($panelId <= 0) {
            $first = DB::one('SELECT id FROM pg_panels WHERE active=1 '
                . 'ORDER BY is_default DESC, id LIMIT 1');
            $panelId = $first === null ? 0 : (int) $first['id'];
        }
        if ($panelId <= 0) {
            return [[btn('➕ افزودن پنل پاسارگارد', 'ad:panel:new', null, 'danger')]];
        }
        $page = (int) ($data['ctx']['role_page'] ?? 1);
        $rows = role_buttons($panelId, 0, 'wizrole', $page);
        if (!$rows) {
            $rows = [[btn('🔄 خواندن نقش‌های این پنل', 'wizrole:' . $panelId . ':refresh:0',
                null, 'danger')]];
        } else {
            $rows[] = [btn('🔄 به‌روزرسانی نقش‌های این پنل', 'wizrole:' . $panelId . ':refresh:0')];
        }
        return $rows;
    }
    if (is_string($spec) && $spec === 'rb_roles') {
        $panelId = (int) ($data['ctx']['panel_id'] ?? 0);
        $rows = $panelId > 0 ? rb_role_pick_rows($panelId) : [];
        if (!$rows) {
            return [[btn('🎭 نقشی موجود نیست — رفتن به پنل', 'ad:rb:roles:' . $panelId, null, 'danger')]];
        }
        return $rows;
    }
    if (is_array($spec)) {
        $rows = [];
        foreach ($spec as $choice) {
            if (!is_array($choice)) {
                continue;
            }
            $style = (string) ($choice['style'] ?? 'auto');
            $rows[] = [btn((string) ($choice['label'] ?? ''),
                'wiz:' . (string) ($choice['value'] ?? ''), null, $style)];
        }
        return $rows;
    }
    return [];
}

/** نمایش گام فعلی ویزارد (با دکمه‌ها اگر گام گزینه‌ای باشد) */
function wiz_render(int $uid, array $data, int|string $chat, ?int $messageId): void
{
    $i = (int) $data['i'];
    $step = $data['steps'][$i];
    $text = wiz_header($data) . "\n\n" . $step['prompt'];
    $rows = wiz_options($step, $data);
    if (!$rows) {
        $text .= "\n\nبرای لغو: <code>لغو</code>";
    }
    $rows[] = [btn('« بازگشت', 'cancel', null, 'danger')];
    if ($messageId) {
        Tg::show($chat, $messageId, $text, $rows);
    } else {
        Tg::send($chat, $text, $rows);
    }
}

/** انتخاب دکمه‌ای در ویزارد */
function wiz_pick(int $uid, mixed $value, int|string $chat, ?int $messageId): void
{
    $state = State::get($uid);
    if ($state['state'] !== 'wiz') {
        Tg::send($chat, 'این انتخاب منقضی شده.', [[btn('« مدیریت', 'ad:home', null, 'danger')]]);
        return;
    }
    $data = $state['data'];
    $i = (int) $data['i'];
    $step = $data['steps'][$i] ?? null;
    if ($step === null) {
        return;
    }
    if (($step['options'] ?? null) === 'roles') {
        $panelId = (int) ($data['values']['panel_id'] ?? 0);
        [$roleOk, $roleWhy] = role_sale_allowed($panelId, (int) $value);
        if (!$roleOk) {
            Tg::send($chat, '❌ ' . $roleWhy);
            return;
        }
    }
    /* انتخاب پنل در ساخت محصول: اگر پنل ربکا باشد، بقیهٔ گام‌ها فرق دارد
       (نقش ربکا + IP + سرعت) و ادامهٔ ویزارد پاسارگارد معنا ندارد. */
    if (($step['key'] ?? '') === 'panel_id'
        && in_array((string) $data['flow'], ['prod_new', 'prod_new_unlimited'], true)) {
        $chosen = DB::one('SELECT * FROM pg_panels WHERE id=?', [(int) $value]);
        if ($chosen !== null && panel_kind($chosen) === 'rebecca') {
            $mode = (string) $data['flow'] === 'prod_new_unlimited' ? 'unlimited' : 'metered';
            $catId = (int) ($data['ctx']['cat_id'] ?? 0);
            $carry = ['panel_id' => (int) $chosen['id'], 'cat_id' => $catId, 'mode' => $mode];
            $steps = rb_product_steps($mode, $catId);
            wiz_start_silent($uid, 'prod_new_rb_' . $mode, $steps, $carry);
            $fresh = State::get($uid);
            if ($fresh['state'] === 'wiz') {
                $fresh['data']['values']['name'] = (string) ($data['values']['name'] ?? '');
                $fresh['data']['values']['emoji'] = (string) ($data['values']['emoji'] ?? '');
                /* نام و ایموجی قبلاً گرفته شده‌اند؛ مستقیم برو روی گام نقش. */
                $fresh['data']['i'] = min(2, count($fresh['data']['steps']) - 1);
                State::set($uid, 'wiz', $fresh['data']);
                Tg::answer((string) $messageId, '🟣 پنل ربکا انتخاب شد — نقش این محصول را بزن');
                wiz_render($uid, $fresh['data'], $chat, $messageId);
            }
            return;
        }
    }
    $data['values'][$step['key']] = $value;
    $data['i'] = $i + 1;
    if ($data['i'] < count($data['steps'])) {
        $next = $data['steps'][$data['i']];
        if (($next['options'] ?? null) === 'roles') {
            /* فقط نقش‌های همان پنلی که انتخاب شد، تازه از خودش خوانده می‌شود */
            $panelId = (int) ($data['values']['panel_id'] ?? 0);
            $data['ctx']['role_page'] = 1;
            if ($panelId > 0) {
                roles_cache($panelId, true);
            }
        }
        State::set($uid, 'wiz', $data);
        wiz_render($uid, $data, $chat, $messageId);
        return;
    }
    State::clear($uid);
    wiz_finish($uid, $data);
}

function parse_step_value(array $step, string $raw): array
{
    $raw = trim($raw);
    if ($raw === '-') {
        return [true, $step['default']];
    }
    return match ($step['kind']) {
        'int'   => to_int($raw) === null ? [false, null] : [true, to_int($raw)],
        'float' => to_float($raw) === null ? [false, null] : [true, to_float($raw)],
        default => $raw === ''
            ? (!empty($step['allow_empty']) ? [true, ''] : [false, null])
            : [true, mb_substr($raw, 0, 80)],
    };
}

function wiz_advance(array $message): void
{
    $uid = (int) $message['from']['id'];
    $state = State::get($uid);
    $data = $state['data'];
    $raw = (string) ($message['text'] ?? '');
    if (in_array(trim($raw), ['لغو', 'cancel', '/cancel'], true)) {
        State::clear($uid);
        Tg::send($uid, 'لغو شد.', console_kb() ?? home_kb($uid));
        return;
    }
    $i = (int) $data['i'];
    $step = $data['steps'][$i];
    [$ok, $value] = parse_step_value($step, $raw);
    if (!$ok) {
        Tg::send($uid, 'مقدار نامعتبر. دوباره بفرستید:' . "\n" . $step['prompt']);
        return;
    }
    $data['values'][$step['key']] = $value;
    $data['i'] = $i + 1;
    if ($data['i'] < count($data['steps'])) {
        State::set($uid, 'wiz', $data);
        $next = $data['steps'][$data['i']];
        if (wiz_options($next, $data)) {
            wiz_render($uid, $data, $uid, null);
        } else {
            Tg::send($uid, 'دریافت شد ✅' . "\n\n" . $next['prompt']
                . "\n\nبرای لغو: <code>لغو</code>");
        }
        return;
    }
    State::clear($uid);
    wiz_finish($uid, $data);
}

function wiz_finish(int $uid, array $data): void
{
    $values = $data['values'];
    $ctx = $data['ctx'] ?? [];
    switch ($data['flow']) {
        case 'admin_staff_target':
            /* این کنترل دوباره لازم است: ممکن است نقش کاربر حین ویزارد تغییر کرده باشد. */
            if (!admin_can_manage_roles($uid)) {
                Tg::send($uid, '⛔️ فقط مالک اصلی می‌تواند سطح دسترسی تعیین کند.',
                    [[btn('« مدیریت', 'ad:home', null, 'danger')]]);
                return;
            }
            $targetId = (int) ($values['tg_id'] ?? 0);
            if ($targetId <= 0 || is_bot_self($targetId)) {
                Tg::send($uid, '❌ شناسهٔ عددی معتبرِ یک حساب تلگرام را بفرستید؛ حساب خود ربات مجاز نیست.',
                    [[btn('➕ تلاش دوباره', 'ad:staff:add', null, 'primary'),
                     btn('« مدیران', 'ad:staff', null, 'danger')]]);
                return;
            }
            if (admin_is_primary($targetId)) {
                Tg::send($uid, '⚠️ این شناسه همان مالک اصلیِ قفل‌شده است؛ قابل تغییر نیست.',
                    [[btn('« مدیران', 'ad:staff', null, 'danger')]]);
                return;
            }
            screen_admin_staff_role_picker($uid, null, $targetId);
            return;

        case 'cat_new':
            $name = trim((string) ($values['name'] ?? ''));
            if ($name === '') {
                Tg::send($uid, 'نام خالی بود. دوباره از «دستهٔ جدید» شروع کنید.', console_kb());
                return;
            }
            $editId = (int) ($ctx['edit_id'] ?? 0);
            if ($editId) {
                DB::exec('UPDATE categories SET name=?, emoji=? WHERE id=?',
                    [$name, $values['emoji'] ?: '🗂', $editId]);
                Tg::send($uid, '✅ دسته به‌روز شد.', [[btn('« دسته', 'ad:cat:' . $editId, null, 'success')]]);
                return;
            }
            $catId = cat_create($name, (string) ($values['emoji'] ?: '🗂'));
            Tg::send($uid, '✅ دسته ساخته شد.' . "\n\n" . e($name)
                . "\n\nحالا داخل همین دسته محصول بساز.",
                [[btn('➕ محصول در این دسته', 'ad:cat:' . $catId . ':new', null, 'success')],
                 [btn('« دسته‌ها', 'ad:cats', null, 'danger')]]);
            return;

        case 'prod_new':
            $catId = (int) ($ctx['cat_id'] ?? 0);
            $panelId = (int) ($values['panel_id'] ?? 0);
            $panelRow = $panelId ? DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]) : null;
            if ($panelRow === null) {
                $panelRow = DB::one('SELECT * FROM pg_panels WHERE active=1 '
                    . 'ORDER BY is_default DESC, id LIMIT 1');
            }
            if ($panelRow === null) {
                Tg::send($uid, '❌ هیچ پنل پاسارگارد فعالی نیست.',
                    [[btn('🔌 پنل‌ها', 'ad:panel', null, 'primary')]]);
                return;
            }
            $roleId = (int) ($values['role_id'] ?? 0);
            if ($roleId <= 0) {
                Tg::send($uid, '❌ نقشی انتخاب نشد؛ محصول ساخته نشد.' . "\n"
                    . 'دوباره از «➕ محصول» شروع کنید.',
                    [[btn('➕ محصول جدید', 'ad:cat:' . $catId . ':new', null, 'success')]]);
                return;
            }
            [$roleOk, $roleWhy] = role_sale_allowed((int) $panelRow['id'], $roleId);
            if (!$roleOk) {
                Tg::send($uid, '❌ ' . $roleWhy . "\n\n" . 'محصول ساخته نشد؛ دوباره نقش امنی انتخاب کنید.',
                    [[btn('➕ محصول جدید', 'ad:cat:' . $catId . ':new', null, 'success')]]);
                return;
            }
            $roleName = '';
            foreach (roles_cache((int) $panelRow['id']) as $roleRow) {
                if ($roleRow['id'] === $roleId) {
                    $roleName = $roleRow['name'];
                }
            }
            $active = 1;
            $productId = DB::exec('INSERT INTO products(name, emoji, category, category_id, '
                . 'role_id, group_ids, max_users, device_limit, days, data_cap_gb, per_gb_price, '
                . 'hourly_price, min_balance, renew_price, slots_needed, panel_prefix, trial, '
                . 'active, created_at, panel_id) '
                . 'VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [trim((string) $values['name']), $values['emoji'] ?: '💎', 'v2ray', $catId,
                 $roleId, '[]', 10, 1, 30, 0, (int) ($values['per_gb_price'] ?? 0),
                 (int) ($values['hourly_price'] ?? 0), 0, 0, 1, '', 0, $active,
                 now_ts(), (int) $panelRow['id']]);
            $text = '✅ محصول #' . $productId . " ساخته شد.\n\n"
                . $values['emoji'] . ' <b>' . e((string) $values['name']) . "</b>\n"
                . '🔌 پنل: ' . e((string) $panelRow['name']) . "\n"
                . '🎭 نقش: ' . e($roleName !== '' ? $roleName : (string) $roleId) . "\n"
                . '⏱ ' . money((int) ($values['hourly_price'] ?? 0)) . ' /ساعت · 💵 '
                . money((int) ($values['per_gb_price'] ?? 0)) . ' /گیگ';
            $buttons = [[btn('👁 پیش‌نمایش محصول', 'ad:prod:' . $productId)]];
            $buttons[] = [btn('➕ محصول بعدی', 'ad:cat:' . $catId . ':new', null, 'success')];
            $buttons[] = [btn('« بازگشت به دسته', 'ad:cat:' . $catId, null, 'danger')];
            Tg::send($uid, $text, $buttons);
            return;

        case 'prod_new_unlimited':
            $catId = (int) ($ctx['cat_id'] ?? 0);
            $panelId = (int) ($values['panel_id'] ?? 0);
            $panelRow = $panelId ? DB::one('SELECT * FROM pg_panels WHERE id=? AND active=1', [$panelId]) : null;
            if ($panelRow === null) {
                $panelRow = DB::one('SELECT * FROM pg_panels WHERE active=1 '
                    . 'ORDER BY is_default DESC, id LIMIT 1');
            }
            if ($panelRow === null) {
                Tg::send($uid, '❌ هیچ پنل پاسارگارد فعالی نیست.',
                    [[btn('🔌 پنل‌ها', 'ad:panel', null, 'primary')]]);
                return;
            }
            $roleId = (int) ($values['role_id'] ?? 0);
            [$roleOk, $roleWhy] = role_sale_allowed((int) $panelRow['id'], $roleId);
            if ($roleId <= 0 || !$roleOk) {
                Tg::send($uid, '❌ ' . ($roleWhy ?: 'نقش معتبری انتخاب نشد.') . "\n\n"
                    . 'محصول ساخته نشد؛ دوباره از «➕ محصول» شروع کنید.',
                    [[btn('➕ محصول جدید', 'ad:cat:' . $catId . ':new', null, 'success')]]);
                return;
            }
            $perUser = (int) ($values['per_user_price'] ?? 0);
            /* v3.23.2 — اجارهٔ ساعتی خودِ پنل، جدا از نرخ هر کاربرِ آنلاین. */
            $fixedHourly = max(0, (int) ($values['hourly_price'] ?? 0));
            $deviceLimit = max(0, (int) ($values['device_limit'] ?? 0));
            /* «حداقل تعداد کاربر» حذف شد — پایین‌ترین تعداد را خود خریدار انتخاب می‌کند. */
            $minUsers = 1;
            $minBalance = (int) ($values['min_balance'] ?? 0);
            $prepaid = max(0, (int) ($values['prepaid_amount'] ?? 0));
            if ($perUser < 0 || $fixedHourly < 0 || $minBalance < 0 || $prepaid < 0) {
                Tg::send($uid, '❌ قیمت ساعتی نمی‌تواند منفی باشد (۰ یعنی پنل رایگان)؛ حداقل موجودی و پیش‌پرداخت هم نمی‌توانند منفی باشند.',
                    [[btn('➕ محصول نامحدود', 'ad:cat:' . $catId . ':new:unlimited', null, 'success')]]);
                return;
            }
            $roleName = '';
            foreach (roles_cache((int) $panelRow['id']) as $roleRow) {
                if ((int) $roleRow['id'] === $roleId) {
                    $roleName = (string) $roleRow['name'];
                    break;
                }
            }
            /* مدل جدید فقط برای محصول تازه فعال می‌شود. محصولات/پنل‌های قدیمی
               عمداً legacy می‌مانند تا اقتصاد فروخته‌شده‌شان تغییر نکند. */
            $tagline = trim((string) ($values['note'] ?? ''));
            if ($tagline === '-') {
                $tagline = '';
            }
            $productId = DB::exec('INSERT INTO products(name, emoji, note, category, category_id, '
                . 'role_id, group_ids, max_users, device_limit, days, data_cap_gb, per_gb_price, '
                . 'hourly_price, min_balance, renew_price, slots_needed, panel_prefix, trial, '
                . 'active, created_at, panel_id, sale_type, per_user_price, min_users, unlimited_billing_mode, '
                . 'prepaid_amount) '
                . 'VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [trim((string) $values['name']), $values['emoji'] ?: '♾️', mb_substr($tagline, 0, 180),
                 'v2ray', $catId, $roleId, '[]', 0, $deviceLimit, 0, 0, 0, $fixedHourly,
                 $minBalance, 0, 1, '', 0, 1, now_ts(), (int) $panelRow['id'],
                 PRODUCT_SALE_UNLIMITED_USERS, $perUser, $minUsers, UNLIMITED_BILLING_HOURLY, $prepaid]);
            $text = '✅ محصول نامحدود ساعتی #' . $productId . " ساخته شد.\n\n"
                . ($values['emoji'] ?: '♾️') . ' <b>' . e((string) $values['name']) . "</b>\n"
                . '🔌 پنل: ' . e((string) $panelRow['name']) . "\n"
                . '🎭 نقش: ' . e($roleName !== '' ? $roleName : (string) $roleId) . "\n"
                . ($fixedHourly > 0
                    ? '🏷 قیمت ساعتی خودِ پنل: <b>' . money($fixedHourly) . "</b> در ساعت\n"
                    : "🏷 قیمت ساعتی خودِ پنل: <b>ندارد</b>\n")
                . ($perUser > 0
                    ? '👤 قیمت ساعتی هر کاربرِ آنلاین: <b>' . money($perUser) . "</b> در ساعت\n"
                    : "👤 قیمت هر کاربرِ آنلاین: <b>رایگان</b> ✅\n")
                . ($prepaid > 0
                    ? '💳 پیش‌پرداخت پنل: <b>' . money($prepaid) . "</b>\n" : '')
                . ($tagline !== '' ? '🧩 توضیح: ' . e($tagline) . "\n" : '')
                . '📱 دستگاه هر کاربر: <b>' . fa_digits($deviceLimit) . "</b>\n"
                . '💰 حداقل موجودی برای خرید: <b>' . money($minBalance) . "</b>\n\n"
                . "پرداخت مصرفی است؛ فقط ساعت‌های اتصال زنده ثبت می‌شود — اول از پیش‌پرداخت، بعد از کیف پول.\n"
                . UNLIMITED_ROLE_GUIDE;
            Tg::send($uid, $text, [
                [btn('👁 پیش‌نمایش محصول', 'ad:prod:' . $productId)],
                [btn('➕ محصول بعدی', 'ad:cat:' . $catId . ':new', null, 'success')],
                [btn('« بازگشت به دسته', 'ad:cat:' . $catId, null, 'danger')],
            ]);
            return;

        case 'prod_new_rb_metered':
        case 'prod_new_rb_unlimited': {
            $mode = (string) $data['flow'] === 'prod_new_rb_unlimited' ? 'unlimited' : 'metered';
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $roleId = (int) ($values['role_id'] ?? 0);
            $role = $roleId > 0 ? rb_role_get($roleId) : null;
            if ($role === null || (int) $role['panel_id'] !== $panelId) {
                Tg::send($uid, "❌ یک نقش از همین پنل ربکا انتخاب کنید؛ محصول ساخته نشد.",
                    [[btn('🎭 نقش‌های این پنل', 'ad:rb:roles:' . $panelId, null, 'success')],
                     [btn('📦 محصولات', 'ad:cats', null, 'danger')]]);
                return;
            }
            /* IP/سرعت/سرویس از خودِ نقش خوانده می‌شود؛ مستقیم می‌رویم سراغ قیمت‌ها. */
            $draft = [
                'panel_id' => $panelId,
                'cat_id' => (int) ($ctx['cat_id'] ?? 0),
                'mode' => $mode,
                'name' => trim((string) ($values['name'] ?? '')),
                'emoji' => trim((string) ($values['emoji'] ?? '')),
                'role_id' => $roleId,
                'ip' => max(0, (int) ($role['ip_limit'] ?? 0)),
                'speed' => max(0, (int) ($role['speed_limit'] ?? 0)),
            ];
            $priceSteps = $mode === 'unlimited'
                ? [step_def('hourly_price', "🏷 <b>قیمت ساعتی خودِ پنل</b> (اجارهٔ پنل، تومان در ساعت)\n"
                        . '<i>۰ = اجارهٔ ساعتی ندارد.</i>', 'int', 0, '🏷 اجارهٔ ساعتی پنل'),
                   step_def('per_user_price', "👤 <b>قیمت ساعتی هر کاربرِ آنلاین</b> (تومان در ساعت)\n"
                        . '<i>۰ = بابت کاربر چیزی گرفته نمی‌شود.</i>', 'int', 0, '👤 نرخ هر کاربر آنلاین')]
                : [step_def('per_gb_price', "💵 <b>قیمت هر گیگ مصرف</b> (تومان)\n"
                        . '<i>کسر فقط به ازای مصرف واقعی؛ هر گیگ کامل یک بار.</i>',
                    'int', 5000, '💵 قیمت هر گیگ'),
                   step_def('hourly_price', "⏱ <b>قیمت ساعتی خودِ پنل</b> (اجارهٔ پنل، تومان در ساعت)\n"
                        . '<i>۰ = این محصول اجارهٔ ساعتی ندارد و فقط گیگی حساب می‌شود.</i>',
                    'int', 0, '⏱ اجارهٔ ساعتی پنل')];
            wiz_start($uid, 'prod_new_rb_price', $priceSteps, ['draft' => $draft]);
            return;
        }

        case 'prod_new_rb_price': {
            $d = (array) ($ctx['draft'] ?? []);
            rb_product_create($uid, $d, $values);
            return;
        }

        case 'rb_panel':
            panel_save_rebecca($uid,
                (string) ($values['name'] ?? ''),
                (string) ($values['url'] ?? ''),
                (string) ($values['api_key'] ?? ''),
                (string) ($values['dashboard_path'] ?? '/dashboard/'));
            return;

        case 'rb_key':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            if ($panelId > 0 && trim((string) ($values['api_key'] ?? '')) !== '') {
                DB::exec('UPDATE pg_panels SET api_key=? WHERE id=?',
                    [trim((string) $values['api_key']), $panelId]);
                $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
                [$okCred, $noteCred] = $row ? panel_test($row) : [false, 'پنل پیدا نشد'];
                Tg::send($uid, ($okCred ? '✅ ' : '❌ ')
                    . e(mb_substr(str_replace("\n", ' · ', $noteCred), 0, 200)));
            }
            screen_rb_panel($uid, null, $panelId);
            return;

        case 'rb_path':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $path = panel_dashboard_path_normalize((string) ($values['dashboard_path'] ?? '')) ?? '/dashboard/';
            if ($panelId > 0) {
                DB::exec('UPDATE pg_panels SET dashboard_path=? WHERE id=?', [$path, $panelId]);
            }
            screen_rb_panel($uid, null, $panelId);
            return;

        case 'rb_limit_ask': {
            $scope = (string) ($ctx['scope'] ?? 'prod');
            $field = (string) ($ctx['field'] ?? 'speed');
            $max = $field === 'speed' ? 10000 : 100;
            $value = rb_limit_input((string) ($values['value'] ?? ''), $max);
            $draft = (array) ($ctx['draft'] ?? []);
            if ($value < 0) {
                /* ورودی نامعتبر: همان پرسش دوباره، بدون گم‌شدن مقادیر قبلی */
                wiz_start($uid, 'rb_limit_ask', rb_limit_ask_steps($field), $ctx);
                return;
            }
            if ($scope === 'preset') {
                $panelId = (int) ($ctx['panel_id'] ?? 0);
                $base = (string) ($ctx['base'] ?? 'standard');
                /* پیش‌نویس از ctx می‌آید (State با باز شدن پرسش عوض شده) */
                $d = (array) ($ctx['draft'] ?? []);
                if ($d === []) {
                    $d = rb_preset_state($uid, $panelId, $base);
                }
                $d['panel_id'] = $panelId;
                $d['base'] = $base;
                if ($field === 'speed') {
                    $d['speed'] = $value;
                } else {
                    $d['ip'] = $value;
                }
                rb_preset_save_state($uid, $d);
                screen_rb_preset($uid, null, $panelId, $base);
                return;
            }
            if ($scope === 'role') {
                $panelId = (int) ($ctx['panel_id'] ?? 0);
                $roleId = (int) ($ctx['role_id'] ?? 0);
                $speed = (int) ($draft['speed_limit'] ?? 0);
                $ip = (int) ($draft['ip_limit'] ?? 0);
                if ($field === 'speed') {
                    $speed = $value;
                } else {
                    $ip = $value;
                }
                $draft['speed_limit'] = $speed;
                $draft['ip_limit'] = $ip;
                rb_role_store_draft($uid, $panelId, rb_role_permission_keys($draft),
                    rb_role_service_ids($draft), $speed, $ip,
                    (string) ($draft['name'] ?? ''), $roleId);
                screen_rb_role_editor($uid, null, $panelId, $roleId);
                return;
            }
            $draft[$field === 'speed' ? 'speed' : 'ip'] = $value;
            State::set($uid, 'rb_limits', $draft);
            screen_rb_limits($uid, null);
            return;
        }

        case 'rb_role_name':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $roleName = trim((string) ($values['name'] ?? ''));
            if ($panelId <= 0 || $roleName === '') {
                Tg::send($uid, 'نام نقش خالی بود؛ دوباره بسازید.',
                    [[btn('🎭 نقش‌ها', 'ad:rb:roles:' . $panelId, null, 'danger')]]);
                return;
            }
            $roleId = DB::exec('INSERT INTO rb_roles(panel_id, name, role, permissions, services, '
                . 'users_limit, speed_limit, ip_limit, note, active, created_at) '
                . 'VALUES(?,?,?,?,?,?,?,?,?,1,?)',
                [$panelId, mb_substr($roleName, 0, 60), 'standard',
                 json_encode(['users.create', 'users.delete', 'users.reset_usage', 'users.revoke',
                     'users.manage_speed_limit', 'users.manage_ip_limit']),
                 '[]', 0, 0, 0, '', now_ts()]);
            State::clear($uid);
            screen_rb_role_editor($uid, null, $panelId, (int) $roleId);
            return;

        case 'panel_pass':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $password = trim((string) ($values['password'] ?? ''));
            [$okPass, $notePass] = panel_change_password($panelId, $password);
            Tg::send($uid, ($okPass ? '' : '⚠️ ') . $notePass,
                [[btn('« پنل', 'pn:' . $panelId, null, 'danger')]]);
            return;

        case 'prod_field':
            $productId = (int) ($ctx['product_id'] ?? 0);
            $field = (string) ($ctx['field'] ?? '');
            $meta = PRODUCT_FIELDS[$field] ?? null;
            if ($meta === null) {
                Tg::send($uid, 'این گزینه پیدا نشد.', console_kb());
                return;
            }
            $value = $values['value'];
            if ($field === 'peruser' && (int) $value < 0) {
                Tg::send($uid, '❌ قیمت نمی‌تواند منفی باشد. (۰ = پنل رایگان)',
                    [[btn('« محصول', 'ad:prod:' . $productId, null, 'danger')]]);
                return;
            }
            if ($field === 'prepaid' && ((int) $value < 0 || (int) $value > 100000000)) {
                Tg::send($uid, '❌ مبلغ پیش‌پرداخت باید بین ۰ تا ۱۰۰٬۰۰۰٬۰۰۰ تومان باشد. (۰ = بدون پیش‌پرداخت)',
                    [[btn('« محصول', 'ad:prod:' . $productId, null, 'danger')]]);
                return;
            }
            if ($field === 'minbal' && (int) $value < 0) {
                Tg::send($uid, '❌ حداقل موجودی نمی‌تواند منفی باشد.',
                    [[btn('« محصول', 'ad:prod:' . $productId, null, 'danger')]]);
                return;
            }
            product_update($productId, $meta[2], $value);
            if ($field === 'role') {
                DB::exec('UPDATE products SET active=1 WHERE id=? AND role_id>0', [$productId]);
            }
            Tg::send($uid, '✅ ذخیره شد: <b>' . e((string) $values['value']) . '</b>',
                [[btn('« محصول', 'ad:prod:' . $productId, null, 'success')]]);
            return;

        case 'gwfield':
            $gw = (string) ($ctx['gw'] ?? '');
            $field = (string) ($ctx['field'] ?? '');
            if (!isset(PAY_GATEWAYS[$gw])) {
                Tg::send($uid, 'درگاه پیدا نشد.', console_kb());
                return;
            }
            $value = trim((string) $values['value']);
            if ($gw === 'sibilpay') {
                if (!admin_can($uid, 'full')) { Tg::send($uid,'⛔️ دسترسی تغییر درگاه ندارید.'); return; }
                if (!in_array($field,['endpoint','key','min','max','cashback'],true)) { Tg::send($uid,'این تنظیم برای سیبیل پی وجود ندارد.'); return; }
                if ($field === 'endpoint') {
                    $sibilInput=rtrim($value,'/');
                    $value=pay_sibil_base($value);
                    if ($value==='') { Tg::send($uid,'آدرس HTTPS معتبر با پورت صحیح وارد کنید.'); return; }
                }
                if ($field === 'key') {
                    $value=pay_sibil_key($value);
                    if (!preg_match('/^(sibil_pay_live_|sp_live_)[A-Za-z0-9_-]+$/D',$value)) { Tg::send($uid,'کلید live معتبر وارد کنید.'); return; }
                }
                if (($field==='cashback'&&((int)$value<0||(int)$value>100))
                    ||($field==='min'&&((int)$value<1000||(int)$value>gw_max($gw)))
                    ||($field==='max'&&(int)$value<gw_min($gw))) { Tg::send($uid,'محدوده مبلغ یا درصد معتبر نیست.'); return; }
            }
            if ($field === 'endpoint' && !in_array($gw, ['iranpay4','sibilpay'], true)) {
                Tg::send($uid, '❌ فقط آدرس سرویس ابان‌پی قابل تنظیم است.',
                    [[btn('« درگاه', 'ad:pay:' . $gw, null, 'danger')]]);
                return;
            }
            if ($field === 'endpoint' && $value !== '' && !gw_https_url($value)) {
                Tg::send($uid, '❌ آدرس سرویس باید یک HTTPS معتبر و بدون اطلاعات ورود باشد.',
                    [[btn('🌐 دوباره', 'ad:pay:' . $gw . ':endpoint', null, 'primary')]]);
                return;
            }
            if (in_array($field, ['min', 'max', 'daily', 'cashback', 'minfiat'], true) && (int) $value < 0) {
                Tg::send($uid, '❌ مقدار منفی معتبر نیست.', [[btn('« درگاه', 'ad:pay:' . $gw, null, 'danger')]]);
                return;
            }
            if ($field === 'help' && $value === '-') {
                $value = '';
            }
            $settingKey = match ($field) {
                'minfiat' => 'pay_' . $gw . '_min_fiat',
                'daily' => 'pay_' . $gw . '_daily_limit',
                'endpoint' => 'pay_' . $gw . '_endpoint',
                'help' => 'pay_' . $gw . '_help',
                default => 'pay_' . $gw . '_' . $field,
            };
            set_put($settingKey, $value);
            if ($gw === 'sibilpay' && in_array($field,['endpoint','key'],true)) {
                if($field==='endpoint'&&preg_match('~/g/[A-Za-z0-9_-]+$~D',$sibilInput??'')) {
                    set_put('pay_sibilpay_storefront',$sibilInput);
                    set_put('pay_sibilpay_storefront_scope',pay_sibil_address_scope());
                }
                set_put('pay_sibilpay_hook_next','0');
            }
            if ($field === 'minfiat') {
                set_put('pay_' . $gw . '_min_cache', '0');
                set_put('pay_' . $gw . '_min_at', '0');
            }
            /* فقط کلید اصلی می‌تواند درگاه را روشن کند؛ readiness همچنان همهٔ رازها/کال‌بک‌ها را می‌سنجد. */
            if ($field === 'key' && $value !== '' && set_get('pay_' . $gw . '_on') !== '1' && !in_array($gw, ['card','sibilpay'], true)) {
                set_put('pay_' . $gw . '_on', '1');
            }
            $saved = in_array($field, ['key', 'key2'], true)
                ? 'کلید محرمانه ثبت شد و نمایش داده نمی‌شود.'
                : ($field === 'help' && $value === '' ? 'راهنمای مشتری پاک شد.' : e($value));
            Tg::send($uid, '✅ ذخیره شد: <b>' . $saved . '</b>',
                [[btn('« درگاه', 'ad:pay:' . $gw, null, 'success')]]);
            return;

        case 'swapkey':
            $value = trim((string) $values['value']);
            if ($value === '') {
                Tg::send($uid, '❌ کلید خالی است. دوباره از «💎 سواپ‌ولت» شروع کنید.',
                    [[btn('« سواپ‌ولت', 'ad:pay:swap', null, 'danger')]]);
                return;
            }
            set_put('swap_api_key', $value);
            set_put('swap_rates_at', '0');
            set_put('swap_star_at', '0');
            set_put('swap_rates_cache', '');
            $check = swap_get(SWAP_PATH_CHECK);
            if (!swap_ok($check)) {
                Tg::send($uid, '⚠️ کلید ذخیره شد ولی سواپ‌ولت تأییدش نکرد:'
                    . "\n" . '<code>' . e((string) ($check['_error']
                        ?? ($check['message'] ?? 'پاسخ نامعتبر'))) . '</code>'
                    . "\n" . 'کلید را دوباره بررسی کنید.',
                    [[btn('🔑 کلید دوباره', 'ad:pay:swap:key', null, 'primary')],
                     [btn('« سواپ‌ولت', 'ad:pay:swap', null, 'danger')]]);
                return;
            }
            swap_rates(true);
            swap_star_usdt(true);
            screen_swap($uid, null, true);
            return;

        case 'setting':
            $key = (string) ($ctx['key'] ?? '');
            /* شماره کارت و نام صاحب کارت را می‌شود با هم فرستاد؛ خودمان تفکیک می‌کنیم */
            if ($key === 'card_number') {
                [$cardNo, $holder] = parse_card_input((string) $values['value']);
                if ($cardNo === '') {
                    Tg::send($uid, "❌ در متن ارسالی شمارهٔ کارت پیدا نشد.\n\n"
                        . 'مثال درست:' . "\n"
                        . '<code>6104331002032630 سید ابوالفضل موسوی</code>',
                        [[btn('🔢 دوباره', 'ad:set:card_number', null, 'primary')],
                         [btn('« مالی', 'ad:finance', null, 'danger')]]);
                    return;
                }
                set_put('card_number', $cardNo);
                if ($holder !== '') {
                    set_put('card_holder', $holder);
                }
                Tg::send($uid, "✅ کارت به کارت تنظیم شد\n\n"
                    . 'شماره کارت: <code>' . e($cardNo) . '</code>' . "\n"
                    . 'صاحب کارت: ' . e(set_get('card_holder', '—')) . "\n\n"
                    . '<i>کاربر این شماره را با یک ضربه کپی می‌کند.</i>',
                    [[btn('💳 کارت به کارت', 'ad:pay:card', null, 'success')],
                     [btn('« مالی', 'ad:finance', null, 'danger')]]);
                return;
            }
            /* آیدی پشتیبانی: @name و لینک t.me هر دو پذیرفته و یکسان ذخیره می‌شوند */
            if ($key === 'support_link') {
                $rawSupport = trim((string) $values['value']);
                $supportHandle = '';
                if (preg_match('~t\.me/([A-Za-z0-9_]{3,32})~i', $rawSupport, $sm)) {
                    $supportHandle = $sm[1];
                } elseif (preg_match('~^@?([A-Za-z0-9_]{3,32})$~', $rawSupport, $sm)) {
                    $supportHandle = $sm[1];
                }
                if ($supportHandle === '' && $rawSupport !== '') {
                    Tg::send($uid, "❌ این آیدی معتبر نیست.\n\n"
                        . 'یکی از این دو شکل را بفرستید:' . "\n"
                        . '· <code>@my_support</code>' . "\n"
                        . '· <code>https://t.me/my_support</code>',
                        [[btn('📞 دوباره', 'ad:set:support_link', null, 'primary')],
                         [btn('« تنظیمات', 'ad:setg:report', null, 'danger')]]);
                    return;
                }
                set_put('support_link', $supportHandle !== '' ? '@' . $supportHandle : '');
                Tg::send($uid, "✅ «آیدی پشتیبانی» ذخیره شد: <b>"
                    . e($supportHandle !== '' ? '@' . $supportHandle : '—') . "</b>\n\n"
                    . '<i>دکمهٔ شیشه‌ای «☎️ پشتیبانی» همین حالا به '
                    . '<code>https://t.me/' . e($supportHandle) . '</code> وصل شد.</i>',
                    [[btn('« تنظیمات', 'ad:setg:report', null, 'danger')]]);
                return;
            }
            set_put($key, (string) $values['value']);
            $label = SETTING_LABELS[$key] ?? 'مقدار';
            $backTo = match (setting_group_of($key)) {
                'finset' => 'ad:finset',
                'card' => 'ad:pay:card',
                'kyc' => 'ad:setg:kyc',
                default => 'ad:setg:home',
            };
            Tg::send($uid, '✅ «' . $label . '» ذخیره شد: <b>' . e((string) $values['value'])
                . '</b>', [[btn('« بازگشت', $backTo, null, 'danger')]]);
            return;

        case 'disc_new':
            $code = strtoupper(preg_replace('/\s+/', '', (string) $values['code']) ?? '');
            if (strlen($code) < 3) {
                Tg::send($uid, '❌ کد باید حداقل ۳ حرف باشد. دوباره از «➕ ساخت کد تخفیف» شروع کنید.',
                    [[btn('🏷 کدها', 'ad:fin:disc', null, 'danger')]]);
                return;
            }
            if (discount_row($code) !== null) {
                Tg::send($uid, '❌ این کد قبلاً ساخته شده. یک نام دیگر بفرستید.',
                    [[btn('🏷 کدها', 'ad:fin:disc', null, 'danger')]]);
                return;
            }
            $percent = max(0, min(100, (int) ($values['percent'] ?? 0)));
            if ($percent <= 0) {
                Tg::send($uid, '❌ درصد تخفیف باید بیشتر از صفر باشد.',
                    [[btn('🏷 کدها', 'ad:fin:disc', null, 'danger')]]);
                return;
            }
            $maxUsers = max(0, (int) ($values['max_users'] ?? 0));
            $perUser = max(0, (int) ($values['per_user'] ?? 1));
            if ($maxUsers > 0 && $perUser > $maxUsers) {
                $perUser = $maxUsers;
            }
            $hours = max(0, (int) ($values['hours'] ?? 0));
            $days = max(0, (int) ($values['days'] ?? 30));
            DB::exec('INSERT INTO discounts(code, percent, amount, max_uses, max_users, uses, '
                . 'per_user, first_only, hours, days, expires_at, active, created_at) '
                . 'VALUES(?,?,0,?,?,0,?,?,?,?,?,1,?)',
                [$code, $percent, $maxUsers, $maxUsers, $perUser,
                 (int) ($values['first_only'] ?? 0), $hours, $days,
                 $hours > 0 ? now_ts() + $hours * 3600 : null, now_ts()]);
            Tg::send($uid, '✅ کد تخفیف ساخته شد.' . "\n\n"
                . '🏷 کد: <code>' . e($code) . "</code>\n"
                . '💯 تخفیف: <b>' . fa_digits($percent) . "</b>٪ (روی خرید و مصرف هر گیگ)\n"
                . '👥 سقف: ' . ($maxUsers > 0 ? fa_digits($maxUsers) . ' کاربر'
                    : 'نامحدود') . "\n"
                . '🔁 هر کاربر: ' . ($perUser > 0 ? fa_digits($perUser) . ' بار' : 'نامحدود')
                . "\n"
                . '🛒 نوع: ' . ((int) ($values['first_only'] ?? 0) === 1 ? 'فقط خرید اول'
                    : 'همهٔ خریدها') . "\n"
                . '⏳ مهلت کد: ' . ($hours > 0 ? fa_digits($hours) . ' ساعت' : 'نامحدود') . "\n"
                . '🏷 مدت تخفیف مصرف: ' . fa_digits($days) . ' روز',
                [[btn('🏷 فهرست کدها', 'ad:fin:disc', null, 'success')]]);
            return;

        case 'refund':
            $raw = trim((string) $values['ref']);
            $order = DB::one('SELECT * FROM orders WHERE ref=? OR id=?',
                [strtoupper($raw), to_int($raw) ?? 0]);
            if ($order === null) {
                Tg::send($uid, 'سفارشی با این کد پیدا نشد.',
                    [[btn('« مالی', 'ad:finance', null, 'danger')]]);
                return;
            }
            if ($order['status'] === 'refunded' || (int) $order['payable'] === 0) {
                Tg::send($uid, 'این سفارش قابل برگشت نیست.',
                    [[btn('« مالی', 'ad:finance', null, 'danger')]]);
                return;
            }
            $amount = (int) $order['payable'];
            add_balance((int) $order['tg_id'], $amount, 'refund', (string) $order['id'],
                'بازگشت وجه سفارش #' . $order['id']);
            DB::exec("UPDATE orders SET status='refunded' WHERE id=?", [(int) $order['id']]);
            support_send_admin_message($uid, (int) $order['tg_id'],
                '↩️ مبلغ ' . money($amount) . ' بابت سفارش #'
                . $order['id'] . ' به کیف پولتان برگشت.');
            Tg::send($uid, '✅ بازگشت وجه انجام شد.' . "\n" . 'سفارش #' . $order['id']
                . ' · ' . money($amount) . "\n" . 'موجودی جدید کاربر: '
                . money(balance_of((int) $order['tg_id'])),
                [[btn('« مالی', 'ad:finance', null, 'danger')]]);
            return;

        case 'user_balance':
            $tgId = (int) ($ctx['tg_id'] ?? 0);
            $amount = (int) ($values['amount'] ?? 0);
            if ((int) ($ctx['sign'] ?? 1) < 0) {
                $amount = -abs($amount);
            }
            if ($amount === 0) {
                Tg::send($uid, 'مبلغ صفر است؛ تغییری ندادم.', console_kb());
                return;
            }
            $newBalance = add_balance($tgId, $amount, 'admin', (string) $uid, 'تغییر دستی ادمین');
            post_report('💰 <b>تغییر موجودی توسط ادمین</b>' . "\n" . 'کاربر <code>' . $tgId
                . '</code> · ' . money($amount) . "\n" . 'موجودی جدید: ' . money($newBalance));
            support_send_admin_message($uid, $tgId,
                '💰 موجودی کیف پولتان تغییر کرد: <b>' . money($amount) . '</b>' . "\n"
                . 'موجودی جدید: <b>' . money($newBalance) . '</b>');
            Tg::send($uid, '✅ انجام شد.' . "\n" . 'موجودی جدید: <b>' . money($newBalance) . '</b>',
                [[btn('« کاربر', 'ad:u:' . $tgId, null, 'success')]]);
            return;

        case 'find_panel':
            $q = trim((string) ($values['value'] ?? ''));
            $digits = preg_replace('/\D/', '', $q) ?? '';
            $row = null;
            if ($digits !== '' && $digits === $q) {
                $row = DB::one('SELECT * FROM panels WHERE id=?', [(int) $digits]);
            }
            if ($row === null) {
                $row = DB::one('SELECT * FROM panels WHERE panel_username=?', [$q]);
            }
            if ($row === null) {
                $row = DB::one('SELECT * FROM panels WHERE panel_username LIKE ? '
                    . 'ORDER BY id DESC LIMIT 1', ['%' . $q . '%']);
            }
            if ($row === null) {
                Tg::send($uid, '🔎 پنلی با «' . e($q) . '» پیدا نشد.' . "\n"
                    . '<i>نام کاربری پنل یا شناسهٔ عددی آن را دقیق بفرستید.</i>',
                    [[btn('🔍 جستجوی دوباره', 'ad:find:panel', null, 'success')],
                     [btn('« جستجوی سفارشات', 'ad:find', null, 'danger')]]);
                return;
            }
            screen_find_panel($uid, null, (int) $row['id']);
            return;

        case 'find_inv':
            screen_find_invoice($uid, null, (string) ($values['value'] ?? ''));
            return;

        case 'find_extend':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $gigs = max(0, (int) ($values['gigs'] ?? 0));
            $days = max(0, (int) ($values['days'] ?? 0));
            [$okE, $msgE] = admin_panel_extend($panelId, $gigs, $days, $uid);
            Tg::send($uid, $msgE);
            screen_find_panel($uid, null, $panelId, (int) ($ctx['back_user'] ?? 0));
            return;

        case 'usermsg':
            $tgId = (int) ($ctx['tg_id'] ?? 0);
            $okSend = support_send_admin_message($uid, $tgId, (string) $values['text']);
            Tg::send($uid, $okSend ? '✅ پیام رسید؛ دکمهٔ پاسخ پشتیبانی هم زیر آن قرار گرفت.'
                : '❌ پیام نرسید (کاربر ربات را بلاک کرده یا دسترسی شما تغییر کرده).',
                [[btn('« کاربر', 'ad:u:' . $tgId, null, 'success')]]);
            return;

        case 'user_gift':
            $tgId = (int) ($ctx['tg_id'] ?? 0);
            $percent = max(0, min(100, (int) ($values['percent'] ?? 0)));
            $days = max(0, (int) ($values['days'] ?? 0));
            [$okGift, $msgGift] = user_discount_grant($tgId, $percent, $days);
            if ($okGift && $percent > 0) {
                support_send_admin_message($uid, $tgId,
                    '🎁 یک تخفیف اختصاصی <b>' . fa_digits($percent) . '</b>٪'
                    . ($days > 0 ? ' برای ' . fa_digits($days) . ' روز' : ' بی‌پایان')
                    . ' روی خریدهایت فعال شد.');
                post_report('🎁 <b>تخفیف اختصاصی</b>' . "\n" . 'کاربر: <code>' . $tgId
                    . '</code>' . "\n" . 'درصد: ' . fa_digits($percent) . '٪', 'sales');
            }
            Tg::send($uid, $msgGift, [[btn('« کاربر', 'ad:u:' . $tgId, null, 'danger')]]);
            return;

        case 'user_slots':
            /* v3.25.0 — افزودن یا کاهش اسلات خریداری‌شدهٔ کاربر توسط مدیر کامل.
               کاهش فقط روی اسلات‌های خریداری‌شده است؛ پنل‌ها دست نمی‌خورند. */
            $tgId = (int) ($ctx['tg_id'] ?? 0);
            $count = max(0, (int) ($values['count'] ?? 0));
            $backKb = [[btn('« کاربر', 'ad:u:' . $tgId, null, 'success')]];
            if ($count < 1) {
                Tg::send($uid, 'تعداد باید حداقل ۱ باشد؛ تغییری ندادم.', $backKb);
                return;
            }
            if ((int) ($ctx['sign'] ?? 1) < 0) {
                $bought = (int) (slots_total($tgId)[1] ?? 0);
                $take = min($count, $bought);
                if ($take < 1) {
                    Tg::send($uid, '🧩 این کاربر اسلات خریداری‌شده ندارد؛ چیزی کم نشد.', $backKb);
                    return;
                }
                $left = $take;
                foreach (DB::all('SELECT * FROM slots WHERE tg_id=? AND count>0 ORDER BY id DESC',
                    [$tgId]) as $slotRow) {
                    if ($left <= 0) {
                        break;
                    }
                    $dec = min($left, (int) $slotRow['count']);
                    DB::exec('UPDATE slots SET count=count-? WHERE id=?', [$dec, (int) $slotRow['id']]);
                    $left -= $dec;
                }
                $delta = -$take;
            } else {
                DB::exec('INSERT INTO slots(tg_id, count, expires_at, created_at) VALUES(?,?,?,?)',
                    [$tgId, $count, null, now_ts()]);
                $delta = $count;
            }
            [$freeNow, $boughtNow, $usedNow] = slots_total($tgId);
            $availNow = max(0, $freeNow + $boughtNow - $usedNow);
            $warn = ($freeNow + $boughtNow - $usedNow) < 0
                ? "\n⚠️ این کاربر بیش از اسلات آزادش پنل دارد؛ هیچ پنلی حذف نشد." : '';
            support_send_admin_message($uid, $tgId, '🧩 تعداد اسلات‌های شما تغییر کرد: <b>'
                . ($delta > 0 ? '+' : '−') . fa_digits(abs($delta)) . '</b>' . "\n"
                . 'اسلات آزاد فعلی: <b>' . fa_digits($availNow) . '</b>');
            post_report('🧩 <b>تغییر اسلات توسط ادمین</b>' . "\n" . 'کاربر <code>' . $tgId
                . '</code> · ' . ($delta > 0 ? '+' : '−') . fa_digits(abs($delta)) . ' اسلات',
                'sales');
            Tg::send($uid, '✅ انجام شد.' . "\n" . 'اسلات خریداری‌شده: <b>' . fa_digits($boughtNow)
                . '</b> · آزاد: <b>' . fa_digits($availNow) . '</b>' . $warn, $backKb);
            return;

        case 'trackcode':
            $code = trim((string) $values['value']);
            $found = order_by_code($code, $uid);
            if ($found === null) {
                Tg::send($uid, '🔎 سفارشی با کد <code>' . e($code) . "</code> برای شما پیدا نشد.\n"
                    . '<i>کد پیگیری را دقیق بفرست؛ همان کدی که بعد از پرداخت گرفتی.</i>',
                    [[btn('🧾 سفارش‌های من', 'menu:orders', null, 'success')],
                     [btn('« خانه', 'home', null, 'danger')]]);
                return;
            }
            order_track_card($uid, null, $found);
            return;

        case 'rsearch':
            receipt_find_card($uid, null, (string) $values['value'], $uid);
            return;

        case 'psearch':
            panel_find_card($uid, null, (string) $values['value']);
            return;

        case 'usersearch':
            $query = trim((string) $values['value']);
            $tgId = preg_replace('/\D/', '', $query) ?? '';
            if ($tgId !== '' && user_get((int) $tgId) !== null) {
                /* شناسه دقیق ⇒ مستقیم کارت کاربر */
                screen_user_card($uid, null, (int) $tgId);
                return;
            }
            if ($tgId !== '' && $tgId === $query && user_get((int) $tgId) === null) {
                /* شناسهٔ ناشناس: هیچ ردیفی ساخته نمی‌شود */
                Tg::send($uid, '🔎 کاربری با شناسهٔ <code>' . e($tgId) . "</code> در ربات نیست.\n"
                    . '<i>هیچ ردیفی هم برای این شماره ثبت نشد.</i>',
                    [[btn('🔎 جستجوی دیگر', 'ad:usearch', null, 'success')],
                     [btn('« کاربران', 'ad:users', null, 'danger')]]);
                return;
            }
            if (str_starts_with($query, '@')) {
                $query = substr($query, 1);
            }
            screen_users($uid, null, 1, $query);
            return;

        case 'reffield':
            $field = (string) ($ctx['field'] ?? '');
            $value = (int) ($values['value'] ?? 0);
            if ($field === 'percent') {
                $value = max(0, min(100, $value));
                set_put('ref_percent', (string) $value);
            } elseif ($field === 'min') {
                $value = max(0, $value);
                set_put('ref_min', (string) $value);
            } elseif ($field === 'cash') {
                $value = max(0, $value);
                set_put('ref_cash', (string) $value);
            } elseif ($field === 'maxdep') {
                /* قانون طلایی: ۱ یا ۲ واریزی؛ بیش از آن پذیرفته نمی‌شود */
                $value = max(1, min(2, $value));
                set_put('ref_max_deposits', (string) $value);
            }
            screen_referral_settings($uid, null);
            return;

        case 'panel_api':
            $name = trim((string) ($values['name'] ?? ''));
            $url = normalize_panel_url(trim((string) ($values['url'] ?? '')));
            $apiKey = trim((string) ($values['api_key'] ?? ''));
            if ($url === '' || $apiKey === '') {
                Tg::send($uid, '❌ اطلاعات ناقص است. دوباره «➕ افزودن پنل» را بزنید و کامل کنید.',
                    [[btn('➕ افزودن پنل', 'ad:pg:new', null, 'success')]]);
                return;
            }
            if (!str_contains($apiKey, 'pg_key_')) {
                State::set($uid, 'panel_key_confirm',
                    ['name' => $name, 'url' => $url, 'api_key' => $apiKey]);
                Tg::send($uid, "⚠️ این کلید شبیه کلید API پاسارگارد نیست (باید با "
                    . '<code>pg_key_</code> شروع شود).' . "\n\n"
                    . 'اگر همین را از پنل گرفته‌ای، تأیید کنید:',
                    [[btn('✅ همین کلید درست است', 'ad:pg:savekey', null, 'success')],
                     [btn('🔁 کلید را دوباره بفرستید', 'ad:pg:newapi'),
                      btn('« لغو', 'ad:panel', null, 'danger')]]);
                return;
            }
            panel_save_api($uid, $name, $url, $apiKey);
            return;

        case 'panel_key':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $apiKey = trim((string) ($values['api_key'] ?? ''));
            if ($panelId <= 0 || $apiKey === '') {
                Tg::send($uid, 'کلید خالی بود؛ تغییری ندادم.',
                    [[btn('« پنل‌ها', 'ad:panel', null, 'danger')]]);
                return;
            }
            DB::exec('UPDATE pg_panels SET api_key=?, last_ok_at=0, last_error=NULL WHERE id=?',
                [$apiKey, $panelId]);
            $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
            [$okTest, $note] = $row ? panel_test($row) : [false, 'پنل پیدا نشد'];
            Tg::send($uid, ($okTest ? '✅ ' : '⚠️ ') . 'کلید API ذخیره شد.' . "\n\n" . e($note),
                [[btn('🎭 نقش‌های این پنل', 'ad:role:' . $panelId . ':0:0', null, 'success')],
                 [btn('« پنل', 'ad:pg:' . $panelId, null, 'danger')]]);
            return;

        case 'pg_loginpath':
            if (!admin_can($uid, 'full')) {
                Tg::send($uid, '⛔️ تغییر مسیر ورود فقط برای مالک/هم‌مالک مجاز است.');
                return;
            }
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
            if ($row === null) {
                Tg::send($uid, 'پنل پیدا نشد.');
                return;
            }
            $path = panel_dashboard_path_normalize((string) ($values['dashboard_path'] ?? ''));
            if ($path === null) {
                Tg::send($uid, '❌ فقط یک مسیر معتبر مانند <code>/dashboard/</code> بفرستید؛ '
                    . 'لینک کامل، پارامتر، فاصله و مسیرهای .. پذیرفته نیست.',
                    [[btn('🔁 تنظیم دوباره', 'ad:pg:' . $panelId . ':loginpath')],
                     [btn('« پنل', 'ad:pg:' . $panelId, null, 'danger')]]);
                return;
            }
            DB::exec('UPDATE pg_panels SET dashboard_path=? WHERE id=?', [$path, $panelId]);
            Tg::send($uid, '✅ مسیر ورود مشتری ذخیره شد؛ اتصال API بدون تغییر ماند.'
                . "\n🌐 لینک تحویل: " . e(panel_dashboard_url((string) $row['url'], $path)),
                [[btn('« پنل', 'ad:pg:' . $panelId, null, 'success')]]);
            return;

        case 'pg_edit':
            $panelId = (int) ($ctx['panel_id'] ?? 0);
            $panelRow = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
            if ($panelId <= 0 || $panelRow === null) {
                Tg::send($uid, 'این پنل پیدا نشد.', [[btn('« پنل‌ها', 'ad:panel', null, 'danger')]]);
                return;
            }
            $newName = trim((string) ($values['name'] ?? ''));
            $newUrl = trim((string) ($values['url'] ?? ''));
            /* «-» یعنی همین مقدار بماند */
            if (in_array($newName, ['-', '—', 'skip'], true)) {
                $newName = '';
            }
            if (in_array($newUrl, ['-', '—', 'skip'], true)) {
                $newUrl = '';
            }
            $changed = [];
            if ($newName !== '' && $newName !== (string) $panelRow['name']) {
                DB::exec('UPDATE pg_panels SET name=? WHERE id=?', [$newName, $panelId]);
                $changed[] = 'نام';
            }
            if ($newUrl !== '') {
                $clean = normalize_panel_url($newUrl);
                if ($clean !== '' && $clean !== (string) $panelRow['url']) {
                    DB::exec('UPDATE pg_panels SET url=?, last_ok_at=0 WHERE id=?',
                        [$clean, $panelId]);
                    $changed[] = 'آدرس';
                }
            }
            Tg::send($uid, $changed
                ? '✅ ' . implode(' و ', $changed) . ' به‌روزرسانی شد.'
                : 'چیزی تغییر نکرد.',
                [[btn('« داشبورد پنل', 'ad:pg:' . $panelId, null, 'success')]]);
            screen_pg_panel($uid, null, $panelId);
            return;

        case 'report_chat':
            $raw = trim((string) ($values['chat'] ?? ''));
            [$reportOk, $reportNote] = report_group_setup($raw);
            Tg::send($uid, ($reportOk ? '' : '⚠️ ') . $reportNote,
                [[btn('📢 گروه گزارشات', 'ad:report', null, 'success')],
                 [btn('« مدیریت', 'ad:home', null, 'danger')]]);
            return;

        case 'bc_text':
            $text = trim((string) $values['text']);
            if ($text === '') {
                Tg::send($uid, 'متن خالی بود؛ چیزی ارسال نشد.', [[btn('« پیام همگانی', 'ad:bc')]]);
                return;
            }
            $targets = bc_targets(bc_segment());
            if (!$targets) {
                Tg::send($uid, 'برای این مخاطب کاربری پیدا نشد.',
                    [[btn('🎯 تغییر مخاطب', 'ad:bc:seg', null, 'success')]]);
                return;
            }
            /* ارسال همگانی در پس‌زمینه: ربات هیچ‌وقت قفل نمی‌کند و تایم‌اوت نمی‌دهد */
            bc_job_start($targets, 'text', $text, 0, 0, set_bool('bc_pin', false),
                $uid, '📣 ارسال همگانی تمام شد', BC_SEGMENTS[bc_segment()]);
            Tg::send($uid, '🚀 <b>ارسال همگانی در پس‌زمینه آغاز شد</b>' . "\n" . SEP . "\n"
                . '🎯 مخاطب: ' . BC_SEGMENTS[bc_segment()] . "\n"
                . '👥 تعداد کل: ' . fa_digits(count($targets)) . "\n\n"
                . '<i>پیام‌ها یکی‌یکی و با فاصله ارسال می‌شوند؛ گزارش کامل '
                . '(تعداد کل / موفق / مسدود شده توسط کاربر) همین‌جا برایت می‌آید. '
                . 'می‌توانی ربات را عادی استفاده کنی.</i>',
                [[btn('« پیام همگانی', 'ad:bc', null, 'success')]]);
            bc_job_dispatch();
            return;
    }
    Tg::send($uid, 'ویزارد نامعتبر.', console_kb());
}

/** اولین نقش غیرمالک پنل را برمی‌گرداند تا محصول بدون پرسش اضافه ساخته شود. */
function auto_role_id(array $panelRow): int
{
    try {
        $client = panel_client($panelRow);
        foreach (roles_normalize($client->roles()) as $role) {
            if (empty($role['owner'])) {
                return (int) ($role['id'] ?? 0);
            }
        }
    } catch (Throwable $ex) {
        log_line('warning', 'auto_role_id failed: ' . $ex->getMessage());
    }
    return 0;
}

