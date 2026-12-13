<?php
declare(strict_types=1);

/* 17) Router — messages */

/** ذخیرهٔ پنل با کلید API + تست اتصال + پیام نتیجه */
function panel_save_api(int|string $chat, string $name, string $url, string $apiKey): int
{
    $url = normalize_panel_url($url);
    $count = (int) DB::val('SELECT COUNT(*) FROM pg_panels', [], 0);
    $panelName = trim($name) !== '' ? trim($name) : 'پنل ' . fa_digits($count + 1);
    $panelId = DB::exec('INSERT INTO pg_panels(name, url, api_key, is_default, active, created_at) '
        . 'VALUES(?,?,?,?,1,?)', [$panelName, $url, trim($apiKey), $count === 0 ? 1 : 0, now_ts()]);
    $row = DB::one('SELECT * FROM pg_panels WHERE id=?', [$panelId]);
    [$okTest, $note] = $row ? panel_test($row) : [false, 'پنل پیدا نشد'];
    if ($okTest) {
        post_report('🔌 <b>پنل پاسارگارد وصل شد</b>' . "\n"
            . 'نام: ' . e($panelName) . "\n<code>" . e($url) . '</code>', 'panel');
    }
    Tg::send($chat, ($okTest ? '✅ پنل «' : '⚠️ پنل «') . e($panelName) . '» ذخیره شد.' . "\n\n"
        . ($okTest ? '✅ ' : '❌ ') . e($note)
        . ($okTest ? '' : "\n\nکلید یا آدرس را با «🔑 تغییر کلید API» اصلاح کنید."),
        [[btn('🎭 نقش‌های این پنل', 'ad:role:' . $panelId . ':0:0', null, 'success')],
         [btn('➕ محصول روی این پنل', 'ad:cats')],
         [btn('🧪 تست دوباره', 'ad:pg:' . $panelId . ':test'),
          btn('🔌 پنل‌ها', 'ad:panel', null, 'danger')]]);
    return $panelId;
}

function handle_message(array $message): void
{
    Tg::$answered = [];
    try {
        handle_message_inner($message);
    } catch (Throwable $ex) {
        report_exception($ex, (int) ($message['from']['id'] ?? 0), 'message');
    }
}

function handle_message_inner(array $message): void
{
    $uid = (int) ($message['from']['id'] ?? 0);
    $GLOBALS['panel_act_uid'] = $uid;
    $chatId = (int) ($message['chat']['id'] ?? 0);
    if ($uid === 0) {
        return;
    }
    $chatType = (string) ($message['chat']['type'] ?? 'private');
    if (in_array($chatType, ['group', 'supergroup', 'channel'], true)) {
        // در گروه‌ها و کانال‌ها ربات هیچ پیامی نمی‌فرستد
        return;
    }
    /* Telegram has already charged this user: account/channel UI gates must not swallow the receipt. */
    if (isset($message['successful_payment'])) {
        pay_stars_success($message);
        return;
    }
    $name = trim((string) ($message['from']['first_name'] ?? '') . ' '
        . (string) ($message['from']['last_name'] ?? ''));
    /* «کاربر تازه» یعنی هنوز هیچ رکوردی برایش نبود — ملاک ثبت دعوت و پاداش */
    $isNewUser = user_get($uid) === null;
    $userRow = user_ensure($uid, $name, (string) ($message['from']['username'] ?? ''));
    $text = trim((string) ($message['text'] ?? ''));
    $state = State::get($uid);
    if ((int) ($userRow['is_blocked'] ?? 0) === 1 && !is_admin($uid)) {
        Tg::send($chatId, '⛔️ دسترسی حسابتان بسته شده است. برای پیگیری «☎️ پشتیبانی» را بزنید.',
            home_kb($uid));
        return;
    }

    /* ── قفل عضویت اجباری کانال: تا عضویت تایید نشود هیچ بخشی باز نیست ── */
    if (force_join_blocked($uid)) {
        State::clear($uid);
        force_join_show($chatId, null);
        return;
    }

    /* ── /start و /help ─────────────────────────────────────────────── */
    if ($text !== '' && str_starts_with($text, '/start')) {
        $payload = trim(substr($text, 6));
        /* Tetra's bot-gateway callback starts this exact bot with an opaque
           local handle. The handler calls provider verify; Telegram's start
           value alone can never settle a payment. */
        if (pay_tetrapay_start_return($uid, $chatId, $payload)) {
            State::clear($uid);
            return;
        }
        $referrer = ref_parse_start($payload);
        if ($referrer > 0) {
            /* فقط کاربر تازه دعوت ثبت می‌کند؛ کاربر قدیمی پاداش دوباره نمی‌گیرد */
            referral_credit($referrer, $uid, $isNewUser);
        }
        State::clear($uid);
        show_home($chatId, null, $uid);
        return;
    }
    if ($text === '/help' || $text === '/راهنما') {
        State::clear($uid);
        Tg::send($chatId, "🎓 <b>راهنما</b>\n\nیک بخش را انتخاب کنید یا جستجو کنید.",
            help_home_kb(admin_can($uid, 'full')));
        return;
    }
    if ($text === '/admin' || $text === '/مدیریت') {
        State::clear($uid);
        if (!is_console_admin($uid)) {
            Tg::send($chatId, '⛔️ پنل مدیریت برای شما فعال نیست.');
            return;
        }
        screen_console($chatId, null);
        return;
    }
    if ($text === '/wallet') {
        screen_wallet($chatId, null, $uid);
        return;
    }
    if ($text === '/my' || $text === '/panels') {
        screen_panels($chatId, null, $uid);
        return;
    }
    if ($text === '/version') {
        Tg::send($chatId, 'نسخهٔ ' . e(bot_name()) . ': <code>' . PANEL_VERSION . '</code>');
        return;
    }

    /* ── کیبورد پایین ربات (v3.20.0) ─────────────────────────────────────
       متن هر دکمهٔ کیبورد به همان callback قبلی خودش وصل است؛ یعنی هیچ کارکردی
       عوض نشده و فقط جای دکمه از «شیشه داخل پیام» به «کیبورد پایین» رفته. */
    if ($text !== '' && !str_starts_with($text, '/')) {
        $menuData = ui_text_to_data($uid, $text);
        if ($menuData !== '') {
            State::clear($uid);
            ui_dispatch_text($chatId, $uid, $menuData);
            return;
        }
    }

    /* ── بازگردانی بکاپ: مالک فایل sibil-backup-*.sqlite3 را می‌فرستد ──── */
    $doc = $message['document'] ?? null;
    if (is_array($doc) && !empty($doc['file_id']) && admin_can($uid, 'full')) {
        $docName = (string) ($doc['file_name'] ?? '');
        $docSize = (int) ($doc['file_size'] ?? 0);
        $isBackupName = preg_match('/\.(sqlite3|db|panelbak)$/i', $docName) === 1
            || str_contains($docName, 'sibil-backup');
        if ($isBackupName) {
            if ($docSize > 45 * 1024 * 1024) {
                Tg::send($chatId, '⚠️ فایل بکاپ بزرگ‌تر از حد تلگرام است (۴۵ مگابایت).');
                return;
            }
            [$stageOk, $stageNote] = backup_restore_stage((string) $doc['file_id'], $docName);
            if (!$stageOk) {
                Tg::send($chatId, '⚠️ ' . $stageNote,
                    [[btn('« مدیریت', 'ad:home', null, 'danger')]]);
                return;
            }
            Tg::send($chatId, $stageNote . "\n" . SEP . "\n"
                . '⚠️ <b>بازگردانی، دادهٔ فعلی را با این بکاپ جایگزین می‌کند.</b>' . "\n"
                . 'پیش از جایگزینی، یک نسخهٔ ایمن از دادهٔ فعلی روی سرور ذخیره می‌شود. '
                . 'ربات چند ثانیه قطع می‌شود و بعد با دادهٔ بکاپ برمی‌گردد.' . "\n\n"
                . 'مطمئنید؟',
                [[btn('♻️ بله، بازگردانی کن', 'ad:restore:ok', null, 'success')],
                 [btn('🔙 انصراف / بازگشت', 'ad:restore:no', null, 'danger')]]);
            return;
        }
    }

    /* ── حالت‌های ذخیره‌شده ─────────────────────────────────────────── */
    if (str_starts_with((string) $state['state'], 'kyc_')) {
        kyc_message_router($message, $state);
        return;
    }
    switch ($state['state']) {
        case 'bc_forward':
            if (in_array(mb_strtolower($text, 'UTF-8'), ['لغو', 'cancel'], true)) {
                State::clear($uid);
                Tg::send($chatId, 'لغو شد.', [[btn('« پیام همگانی', 'ad:bc', null, 'danger')]]);
                return;
            }
            $msgId = (int) ($message['message_id'] ?? 0);
            if ($msgId <= 0) {
                return;
            }
            State::clear($uid);
            $targets = bc_targets(bc_segment());
            if (!$targets) {
                Tg::send($chatId, 'برای این مخاطب کاربری پیدا نشد.',
                    [[btn('🎯 تغییر مخاطب', 'ad:bc:seg', null, 'success')]]);
                return;
            }
            bc_job_start($targets, 'copy', '', $chatId, $msgId, set_bool('bc_pin', false),
                $uid, '🔁 فروارد همگانی تمام شد', BC_SEGMENTS[bc_segment()]);
            Tg::send($chatId, '🚀 <b>فروارد همگانی در پس‌زمینه آغاز شد</b>' . "\n" . SEP . "\n"
                . '🎯 مخاطب: ' . BC_SEGMENTS[bc_segment()] . "\n"
                . '👥 تعداد کل: ' . fa_digits(count($targets)) . "\n\n"
                . '<i>گزارش کامل (تعداد کل / موفق / مسدود شده توسط کاربر) '
                . 'همین‌جا برایت می‌آید.</i>',
                [[btn('« پیام همگانی', 'ad:bc', null, 'success')]]);
            bc_job_dispatch();
            return;

        case 'awaiting_support_reply':
            [$replyOk, $replyNote] = support_reply_deliver($uid, $message, $state);
            Tg::send($chatId, $replyNote, $replyOk ? home_kb($uid)
                : [[btn('❌ لغو پاسخ', 'support_reply_cancel', null, 'danger')]]);
            return;

        case 'wiz':
            wiz_advance($message);
            return;

        case 'rb_ask':
            /* تنظیم درجای نقش ربکا: مقدار را می‌نشاند و همان پیام را ویرایش می‌کند */
            rb_role_ask_apply($message);
            return;

        case 'help_search':
            State::clear($uid);
            $hits = help_matches($text, admin_can($uid, 'full'));
            if (!$hits) {
                Tg::send($chatId, 'چیزی پیدا نشد. یک کلمهٔ دیگر امتحان کنید.',
                    [[btn('« راهنما', 'help:home', null, 'danger')]]);
                return;
            }
            $buttons = [];
            foreach ($hits as $key => $hit) {
                $buttons[] = [btn($hit['title'], 'help:s:' . $key)];
            }
            $buttons[] = [btn('« راهنما', 'help:home', null, 'danger')];
            Tg::send($chatId, '🔎 نتیجهٔ جستجو — یک بخش را باز کنید:', $buttons);
            return;

        case 'discount_order':
            State::clear($uid);
            $orderId = (int) ($state['data']['order_id'] ?? 0);
            $order = order_get($orderId);
            if ($order === null) {
                Tg::send($chatId, 'این سفارش پیدا نشد.', [[btn('« منو', 'home', null, 'danger')]]);
                return;
            }
            if (in_array(mb_strtolower($text, 'UTF-8'), ['لغو', 'cancel'], true)) {
                Tg::show($chatId, null, invoice_text($order, 'پرداخت سفارش'),
                    invoice_kb($order, $uid));
                return;
            }
            [$okApply, $noteApply] = apply_discount_to_order($orderId, $text, $uid);
            $order = order_get($orderId) ?? $order;
            Tg::answer('', '', false);
            Tg::send($chatId, ($okApply ? '✅ ' : '❌ ') . e($noteApply));
            Tg::show($chatId, null, invoice_text($order, 'پرداخت سفارش'), invoice_kb($order, $uid));
            return;

        case 'discount_panel':
            State::clear($uid);
            $panelId = (int) ($state['data']['panel_id'] ?? 0);
            if (in_array(mb_strtolower($text, 'UTF-8'), ['لغو', 'cancel'], true)) {
                Tg::send($chatId, 'لغو شد.', [[btn('« پنل‌ها', 'menu:panels', null, 'danger')]]);
                return;
            }
            [$okPanel, $notePanel] = panel_apply_discount($panelId, $text, $uid);
            Tg::send($chatId, ($okPanel ? '✅ ' : '❌ ') . $notePanel,
                [[btn('« پنل‌های من', 'menu:panels', null, 'success')]]);
            return;

        case 'topup_amount':
            State::clear($uid);
            $amount = to_int($text);
            $min = set_int('min_topup', 50000);
            $max = set_int('max_topup', 20000000);
            if ($amount === null || $amount < $min || $amount > $max) {
                Tg::send($chatId, 'مبلغ نامعتبر. باید بین ' . money($min) . ' و '
                    . money($max) . ' باشد.', [[btn('« کیف پول', 'menu:wallet', null, 'danger')]]);
                return;
            }
            $order = create_order($uid, 'topup', $amount, null, ['topup' => $amount]);
            Tg::send($chatId, invoice_text($order, 'شارژ کیف پول', 'مبلغ: ' . money($amount)),
                invoice_kb($order, $uid));
            return;

        case 'discount_code':
            State::clear($uid);
            $orderId = (int) ($state['data']['order_id'] ?? 0);
            $order = order_get($orderId);
            if ($order === null) {
                Tg::send($chatId, 'سفارش پیدا نشد.', home_kb($uid));
                return;
            }
            $basePrice = (int) $order['payable'] + (int) $order['discount'];
            [$amount, $note] = discount_check($text, $basePrice);
            if ($amount <= 0) {
                Tg::send($chatId, '❌ ' . e($note), [[btn('« بازگشت', 'home', null, 'danger')]]);
                return;
            }
            DB::exec('UPDATE orders SET payable=?, discount=? WHERE id=?',
                [max(0, $basePrice - $amount), $amount, $orderId]);
            DB::exec('UPDATE discounts SET uses = uses + 1 WHERE code=?',
                [strtoupper(trim($text))]);
            $discount = $amount;
            $order = order_get($orderId) ?? $order;
            Tg::send($chatId, '✅ کد اعمال شد.' . "\n" . invoice_text($order, 'پرداخت سفارش',
                'تخفیف: ' . money($discount)), invoice_kb($order, $uid));
            return;

        case 'fj_channel':
            /* ثبت کانال اجباری: تجزیه → بررسی مدیر بودن ربات → ذخیره */
            if (!admin_can($uid, 'full')) {
                State::clear($uid);
                Tg::send($chatId, '⛔️ سطح دسترسی تنظیم کانال را ندارید.');
                return;
            }
            if (in_array(trim($text), ['لغو', 'انصراف', 'cancel', '/cancel'], true)) {
                State::clear($uid);
                Tg::send($chatId, 'انصراف داده شد.', force_channel_admin_kb());
                return;
            }
            /* parse → getChat(type) → getChatMember(admin); شناسهٔ نهایی همیشه canonical است. */
            [$chOk, $chChat, $chUsername, $chLink, $chWhy] = force_channel_validate($text);
            if (!$chOk) {
                Tg::send($chatId, $chWhy . "\n\n" . 'دوباره بفرستید '
                    . 'یا «🔙 انصراف / بازگشت» را بزنید.',
                    [[btn('🔙 انصراف / بازگشت', 'ad:fj', null, 'danger')]]);
                return;
            }
            State::clear($uid);
            set_put('force_channel_id', $chChat);
            set_put('force_channel_username', $chUsername);
            set_put('force_channel_join_link', $chLink);
            set_put('force_channel_on', '1');
            Tg::send($chatId, "✅ <b>کانال اجباری ذخیره و فعال شد</b>\n" . SEP . "\n"
                . 'شناسهٔ عددی: <code>' . e($chChat) . '</code>' . "\n"
                . 'نوع: ' . ($chUsername !== '' ? 'کانال عمومی' : 'کانال/گروه خصوصی') . "\n"
                . 'لینک عضویت: ' . ($chLink !== '' ? '<code>' . e($chLink) . '</code>'
                    : '— (برای نمایش دکمهٔ عضویت، لینک خصوصی را همراه شناسه بفرستید)') . "\n\n"
                . '<i>نوع چت و مدیر بودن ربات تأیید شد؛ قفل برای کاربران فعال است. '
                . 'مالک و ادمین‌ها قفل نمی‌شوند.</i>',
                force_channel_admin_kb());
            return;

        case 'report_group_id':
            /* ثبت گروه گزارشات: اعتبارسنجی (-100…) → پیام تست → ذخیره */
            if (!admin_can($uid, 'full')) {
                State::clear($uid);
                Tg::send($chatId, '⛔️ سطح دسترسی تنظیم گروه گزارشات را ندارید.');
                return;
            }
            if (in_array(trim($text), ['لغو', 'انصراف', 'cancel'], true)) {
                State::clear($uid);
                Tg::send($chatId, 'انصراف داده شد.', console_kb());
                return;
            }
            [$groupIdOk, $groupIdWhy] = report_group_id_check($text);
            if (!$groupIdOk) {
                Tg::send($chatId, '❌ ' . $groupIdWhy . "\n\n" . 'دوباره بفرستید.',
                    [[btn('🔙 انصراف / بازگشت', 'ad:report:setup', null, 'danger')]]);
                return;
            }
            State::clear($uid);
            [$bound, $boundNote] = report_group_setup($text);
            if (!$bound) {
                Tg::send($chatId, '⚠️ ' . $boundNote . "\n\n" . 'شناسه را دوباره بفرستید.',
                    [[btn('🔙 بازگشت به آموزش', 'ad:report:setup', null, 'danger')]]);
                return;
            }
            Tg::send($chatId, $boundNote);
            screen_console($chatId, null);
            return;

        case 'unlimited_initial_users':
            $productId = (int) ($state['data']['product'] ?? 0);
            if (in_array(mb_strtolower($text, 'UTF-8'), ['لغو', 'انصراف', 'cancel', '/cancel'], true)) {
                State::clear($uid);
                screen_product($chatId, null, $productId);
                return;
            }
            $product = product_get($productId);
            $count = to_int($text);
            if ($product === null || (int) $product['active'] !== 1 || !product_is_unlimited($product)) {
                State::clear($uid);
                Tg::send($chatId, 'این محصول نامحدود دیگر فعال نیست.',
                    [[btn('« خرید پنل', 'menu:buy', null, 'danger')]]);
                return;
            }
            [$countOk, $countWhy] = unlimited_user_count_check($product, $count ?? 0);
            if (!$countOk) {
                Tg::send($chatId, '❌ ' . $countWhy . "\n\n" . 'دوباره فقط یک عدد بفرستید.');
                return;
            }
            State::clear($uid);
            screen_username_choice($chatId, null, $productId, 'buyu', (int) $count);
            return;

        case 'unlimited_add_users':
            $panelId = (int) ($state['data']['panel_id'] ?? 0);
            if (in_array(mb_strtolower($text, 'UTF-8'), ['لغو', 'انصراف', 'cancel', '/cancel'], true)) {
                State::clear($uid);
                screen_panel_detail($chatId, null, $panelId);
                return;
            }
            $panel = DB::one('SELECT * FROM panels WHERE id=? AND tg_id=?', [$panelId, $uid]);
            $count = to_int($text);
            if ($panel === null || !panel_is_unlimited($panel)) {
                State::clear($uid);
                Tg::send($chatId, 'این پنل نامحدود پیدا نشد.',
                    [[btn('« پنل‌های من', 'menu:panels', null, 'danger')]]);
                return;
            }
            [$countOk, $countWhy] = panel_unlimited_user_count_check($panel, $count ?? 0);
            if (!$countOk) {
                Tg::send($chatId, '❌ ' . $countWhy . "\n\n" . 'دوباره فقط یک عدد بفرستید.');
                return;
            }
            $count = (int) $count;
            $unit = panel_unlimited_user_price($panel);
            /* v3.18.7 never sells an hour merely because capacity grew. */
            $hourly = panel_is_hourly_unlimited($panel);
            $price = $hourly ? 0 : panel_unlimited_users_hourly_total($panel, $count);
            State::clear($uid);
            $order = create_order($uid, 'users', $price, (int) ($panel['product_id'] ?? 0), [
                'panel_id' => $panelId,
                'block' => $count, // سازگاری با فیلد قدیمی؛ شاخهٔ تحویل با unlimited_users تشخیص می‌دهد.
                'sale_type' => PRODUCT_SALE_UNLIMITED_USERS,
                'unlimited_users' => true,
                'unlimited_billing_mode' => $hourly ? UNLIMITED_BILLING_HOURLY : UNLIMITED_BILLING_LEGACY,
                'unlimited_online_billing' => $hourly ? 1 : 0,
                'user_count' => $count,
                'per_user_price' => $unit,
                'min_users' => panel_unlimited_min_users($panel),
            ]);
            $detail = '📦 پنل <code>' . e((string) $panel['panel_username']) . "</code>\n"
                . '👥 تعداد کاربر: <b>' . fa_digits($count) . "</b>\n";
            if ($hourly) {
                $detail .= '💵 افزایش ظرفیت: <b>رایگان</b>' . "\n"
                    . '⏱ نرخ هر کاربرِ آنلاین: ' . money($unit) . ' / ساعت'
                    . "\n<i>تنها دقیقه‌های اتصال زندهٔ کاربران تازه، در گزارش ساعتی محاسبه می‌شود.</i>";
            } else {
                $detail .= '💵 ' . fa_digits($count) . ' × ' . money($unit) . ' = <b>'
                    . money($price) . '</b>';
            }
            Tg::send($chatId, invoice_text($order, 'افزودن کاربر به پنل نامحدود', $detail),
                invoice_kb($order, $uid));
            return;

        case 'panel_username':
            $ctxName = $state['data'];
            $mode = (string) ($ctxName['mode'] ?? 'buy');
            $productId = (int) ($ctxName['product'] ?? 0);
            $unlimitedUsers = (int) ($ctxName['unlimited_users'] ?? 0);
            [$nameOk, $nameWhy] = panel_username_check($text);
            if (!$nameOk) {
                Tg::send($chatId, '❌ ' . e($nameWhy) . "\n" . 'یک نام دیگر بفرستید.');
                return;
            }
            State::clear($uid);
            if ($mode === 'trial') {
                start_trial_order($uid, $chatId, null, $productId, trim($text));
            } else {
                start_panel_order($uid, $chatId, null, $productId, trim($text), $unlimitedUsers);
            }
            return;

        case 'receipt':
            $orderId = (int) ($state['data']['order_id'] ?? 0);
            $order = order_get($orderId);
            if ($order === null) {
                State::clear($uid);
                Tg::send($chatId, 'سفارش پیدا نشد.', home_kb($uid));
                return;
            }
            /* A card receipt must be submitted before the invoice deadline.
               Once submitted, the order changes to review and finance may still
               decide it later; this guard never cancels that manual review. */
            if ((string) $order['status'] === 'pending' && order_cancel_if_payment_expired($order)) {
                State::clear($uid);
                Tg::send($chatId, '⌛️ مهلت ارسال رسید این فاکتور تمام شده است. یک سفارش تازه بسازید.',
                    home_kb($uid));
                return;
            }
            if ((string) $order['status'] !== 'pending') {
                State::clear($uid);
                Tg::send($chatId, (string) $order['status'] === 'review'
                    ? 'این رسید قبلاً برای بررسی ثبت شده است.'
                    : 'این سفارش دیگر برای ثبت رسید باز نیست.', home_kb($uid));
                return;
            }
            $photoId = '';
            if (isset($message['photo']) && is_array($message['photo'])) {
                $sizes = $message['photo'];
                $photoId = (string) (end($sizes)['file_id'] ?? '');
            } elseif (isset($message['document']['file_id'])) {
                $doc = $message['document'];
                if (str_starts_with((string) ($doc['mime_type'] ?? ''), 'image/')) {
                    $photoId = (string) $doc['file_id'];
                }
            }
            if ($photoId === '') {
                Tg::send($chatId, '📷 لطفاً <b>عکس رسید</b> را بفرستید (یا فایل تصویری).');
                return;
            }
            /* Recheck and claim inside BEGIN IMMEDIATE. The user may have had
               the receipt screen open when the deadline passed, or may tap
               twice from two Telegram updates; neither case may create a late
               or duplicate review record. */
            $submission = DB::tx(static function () use ($orderId, $uid, $photoId): array {
                $fresh = order_get($orderId);
                if ($fresh === null || (int) $fresh['tg_id'] !== $uid) {
                    return ['state' => 'missing'];
                }
                if ((string) $fresh['status'] === 'pending' && order_payment_expired($fresh)) {
                    DB::update("UPDATE orders SET status='canceled', paid_at=NULL WHERE id=? AND status='pending'",
                        [$orderId]);
                    return ['state' => 'expired'];
                }
                if ((string) $fresh['status'] !== 'pending') {
                    return ['state' => 'closed', 'order' => $fresh];
                }
                $receiptId = DB::exec('INSERT INTO receipts(tg_id, order_id, amount, photo_id, ref, '
                    . 'status, created_at) VALUES(?,?,?,?,?,?,?)',
                    [$uid, $orderId, (int) $fresh['payable'], $photoId, (string) $fresh['ref'],
                     'pending', now_ts()]);
                DB::update("UPDATE orders SET status='review' WHERE id=? AND status='pending'", [$orderId]);
                return ['state' => 'submitted', 'receipt' => $receiptId,
                    'order' => order_get($orderId) ?? $fresh];
            });
            State::clear($uid);
            if (($submission['state'] ?? '') === 'expired') {
                Tg::send($chatId, '⌛️ مهلت ارسال رسید این فاکتور تمام شده است. یک سفارش تازه بسازید.',
                    home_kb($uid));
                return;
            }
            if (($submission['state'] ?? '') !== 'submitted') {
                $closed = $submission['order'] ?? [];
                Tg::send($chatId, (string) ($closed['status'] ?? '') === 'review'
                    ? 'این رسید قبلاً برای بررسی ثبت شده است.'
                    : 'این سفارش دیگر برای ثبت رسید باز نیست.', home_kb($uid));
                return;
            }
            $receiptId = (int) $submission['receipt'];
            $order = $submission['order'];
            log_payment('card receipt submitted', [
                'receipt' => $receiptId, 'order' => $orderId, 'tg' => $uid,
                'amount' => (int) $order['payable'], 'ref' => (string) $order['ref'],
            ]);
            receipt_post_card($receiptId);
            Tg::send($chatId, '✅ <b>رسیدت ثبت شد</b>' . "\n\n"
                . '🧾 کد پیگیری: <code>' . e((string) $order['ref']) . '</code>' . "\n"
                . '💵 مبلغ: <b>' . money((int) $order['payable']) . '</b>' . "\n"
                . '⏳ وضعیت: در انتظار تأیید مدیر' . "\n\n"
                . '<i>به‌محض تأیید، همین‌جا خبرت می‌کنیم. مهلتی هم در کار نیست.</i>',
                [[btn('🧾 سفارش‌های من', 'menu:orders', null, 'success')],
                 [btn('« خانه', 'home', null, 'danger')]]);
            return;

    }

    /* ── پیام آزاد: ربات فقط به /start و دستورهای خودش جواب می‌دهد ──── */
    if ($text !== '' && str_starts_with($text, '/')) {
        Tg::send($chatId, 'این دستور را نمی‌شناسم. دستورها: /start', home_kb($uid));
    }
    /* غیر از این، ربات ساکت می‌ماند و به پیام‌های آزاد جواب نمی‌دهد */
}

/**
 * ثبت دعوت و واریز قطعی پاداش.
 *  · فقط کاربر تازه ثبت می‌شود (کاربر قدیمی معرف عوض نمی‌کند)
 *  · کسی با لینک خودش عضو نمی‌شود
 *  · حالت «نقدی ثابت» → همان لحظهٔ عضویت به کیف پول معرف
 *  · حالت «درصدی» → با اولین/دومین واریزی زیرمجموعه (در settle_payment)
 * خروجی: مبلغ پاداش نقدی پرداخت‌شده (۰ = پاداش نقدی نبود یا قبلاً پرداخت شده).
 */
function referral_credit(int $referrerId, int $newUserId, bool $isNewUser = true): int
{
    if ($referrerId <= 0 || $newUserId <= 0 || $referrerId === $newUserId) {
        return 0;   // دعوت خود
    }
    if (!set_bool('ref_enabled', true)) {
        return 0;
    }
    if (!$isNewUser) {
        return 0;   // فقط عضو جدید
    }
    if (user_get($referrerId) === null) {
        return 0;   // معرف در ربات نیست
    }
    $user = user_get($newUserId);
    if ($user === null) {
        return 0;
    }
    $current = (int) ($user['referred_by'] ?? 0);
    if ($current > 0 && $current !== $referrerId) {
        return 0;   // قبلاً به کسی نسبت داده شده
    }
    DB::exec('INSERT OR IGNORE INTO settings(key, value) VALUES(?,?)',
        ['_ref_' . $newUserId, (string) $referrerId]);
    $attached = DB::update('UPDATE users SET referred_by=? WHERE tg_id=? '
        . 'AND (referred_by IS NULL OR referred_by=0)', [$referrerId, $newUserId]);
    if ($attached === 0) {
        return 0;   // پیش‌تر ثبت شده؛ پاداش دوباره پرداخت نمی‌شود
    }
    log_line('info', 'referral joined', ['referrer' => $referrerId, 'invited' => $newUserId]);
    post_report('👥 <b>دعوت تازه</b>' . "\n"
        . '👤 معرف: <code>' . $referrerId . "</code>\n"
        . '🆕 دعوت‌شده: <code>' . $newUserId . '</code>', 'sales');
    if (ref_mode() !== 'cash' || ref_cash_when() !== 'join') {
        return 0;   // درصدی است، یا مدیر گفته با اولین خرید پرداخت شود
    }
    /* پاداش نقدی ثابت: همان لحظهٔ عضویت، با پیام اعلان برای معرف */
    try {
        return referral_welcome_cash($newUserId);
    } catch (Throwable $ex) {
        log_line('warning', 'referral welcome cash failed: ' . $ex->getMessage());
        return 0;
    }
}

/** Answer deadline-bound pre-checkouts before slower chat work in the same poll batch.
 * Advance by the maximum ID, not processing order, so prioritization cannot rewind polling. */
function handle_updates_batch(array $updates): void
{
    $nextOffset = 0;
    foreach ($updates as $update) {
        $nextOffset = max($nextOffset, (int) ($update['update_id'] ?? -1) + 1);
        if (isset($update['pre_checkout_query'])) {
            handle_update($update);
        }
    }
    foreach ($updates as $update) {
        if (!isset($update['pre_checkout_query'])) {
            handle_update($update);
        }
    }
    if ($nextOffset > 0) {
        Tg::setOffset($nextOffset);
    }
}

/** اصلی‌ترین نقطهٔ ورود یک آپدیت */
function handle_update(array $update): void
{
    /* Monetary protocol events must not enter the conversational/force-join router. */
    if (isset($update['pre_checkout_query']) && is_array($update['pre_checkout_query'])) {
        try {
            pay_stars_pre_checkout($update['pre_checkout_query']);
        } catch (Throwable $ex) {
            log_line('error', 'stars pre-checkout failed: ' . $ex->getMessage());
            Tg::call('answerPreCheckoutQuery', [
                'pre_checkout_query_id' => (string) ($update['pre_checkout_query']['id'] ?? ''),
                'ok' => false,
                'error_message' => 'Unable to validate this invoice. Please try again shortly.',
            ]);
        }
        return;
    }
    if (isset($update['callback_query'])) {
        try {
            handle_callback($update['callback_query']);
        } catch (Throwable $ex) {
            log_line('error', 'callback failed: ' . $ex->getMessage(),
                ['data' => $update['callback_query']['data'] ?? '']);
        }
        return;
    }
    if (isset($update['message'])) {
        try {
            handle_message($update['message']);
        } catch (Throwable $ex) {
            log_line('error', 'message failed: ' . $ex->getMessage());
            $uid = (int) ($update['message']['from']['id'] ?? 0);
            if ($uid) {
                Tg::send($uid, '⚠️ خطایی رخ داد. دوباره تلاش کنید یا /start بزنید.');
            }
        }
    }
}

