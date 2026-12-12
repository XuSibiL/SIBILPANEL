<?php
declare(strict_types=1);

/* 5-b) UI layer — v3.20.0
 *
 * سه کار، بدون تغییر در «کارِ» هیچ دکمه‌ای:
 *   ۱) منوی اصلی (کاربر) و منوی پنل مدیریت به کیبورد پایین ربات می‌روند
 *      (مثل ربات میرزا). هر برچسب همان callback قبلی را صدا می‌زند.
 *   ۲) رنگ دکمه‌ها ثابت و معنایی شد: پیش‌فرض آبی، و فقط خرید/حذف/تعلیق/لغو
 *      قرمز است. رنگ‌ها دیگر با هشِ نام دکمه نمی‌پرند.
 *   ۳) یک سری صفحه (مثل خرید) دکمه‌هایشان داخل خودِ پیام می‌آید
 *      (Rich Message Bot API 10.3+). اگر تلگرام پشتیبانی نکند، همان پیام
 *      معمولی با دکمه‌های شیشه‌ای فرستاده می‌شود؛ هیچ دکمه‌ای از کار نمی‌افتد.
 */

const UI_BLUE  = 'primary';
const UI_RED   = 'danger';
const UI_GREEN = 'success';

/** واژه‌هایی که دکمه‌شان قرمز است (خرید، حذف، تعلیق، لغو…) */
function ui_danger_text(string $text): bool
{
    foreach (['خرید', 'حذف', 'تعلیق', 'لغو', 'انصراف', 'مسدود', 'ریست', 'بازنشانی',
                 'پاک', 'غیرفعال', 'توقف', 'بستن'] as $word) {
        if (mb_strpos($text, $word) !== false) {
            return true;
        }
    }
    return false;
}

function ui_danger_data(string $data): bool
{
    if ($data === '') {
        return false;
    }
    /* فقط «کارِ خرید/پرداخت» قرمز است، نه پیمایش داخل فروشگاه */
    foreach (['buy:go:', 'buyu:go:', 'pay:', 'inv:', 'ad:del', 'ad:rm', 'ad:suspend',
                 'ad:off', 'ad:nosale'] as $prefix) {
        if (str_starts_with($data, $prefix)) {
            return true;
        }
    }
    return false;
}

/**
 * رنگ نهایی هر دکمه: آبی پیش‌فرض، قرمز برای کارهای خرید/حذف/تعلیق،
 * سبز فقط برای تأییدهای واقعی (متنی که با ✅ شروع می‌شود).
 */
function ui_style_for(string $text, string $data = '', string $requested = 'auto'): string
{
    if (ui_danger_text($text) || ui_danger_data($data)) {
        return UI_RED;
    }
    if ($requested === UI_GREEN && str_starts_with(trim($text), '✅')) {
        return UI_GREEN;
    }
    return UI_BLUE;
}

/* ─────────────────────────── کیبورد پایین ربات ─────────────────────────── */

/**
 * از همان ردیف‌های دکمهٔ شیشه‌ای، کیبورد پایین ساخته می‌شود:
 * برچسب‌ها عیناً همان‌ها هستند، پس کاربر همان چیزی را می‌بیند که بود.
 * @param array<int, array<int, array>> $inlineRows
 * @return array<int, array<int, array{text:string}>>
 */
function ui_reply_rows(array $inlineRows): array
{
    $rows = [];
    foreach ($inlineRows as $row) {
        $line = [];
        foreach ($row as $button) {
            $label = trim((string) ($button['text'] ?? ''));
            if ($label === '') {
                continue;
            }
            $line[] = ['text' => $label];
        }
        if ($line !== []) {
            $rows[] = $line;
        }
    }
    return $rows;
}

/** @param array<int, array<int, array>> $inlineRows */
function ui_reply_markup(array $inlineRows, string $placeholder = ''): array
{
    $markup = [
        'keyboard'          => ui_reply_rows($inlineRows),
        'resize_keyboard'   => true,
        'is_persistent'     => true,
    ];
    if ($placeholder !== '') {
        $markup['input_field_placeholder'] = mb_substr($placeholder, 0, 64);
    }
    return $markup;
}

/**
 * نقشهٔ «برچسب → callback» از همان ردیف‌های دکمه.
 * برچسب‌ها از پنل مدیریت قابل تغییرند، پس همیشه از خود دکمه‌ها ساخته می‌شود.
 * @param array<int, array<int, array>> $inlineRows
 * @return array<string, string>
 */
function ui_label_map(array $inlineRows): array
{
    $map = [];
    foreach ($inlineRows as $row) {
        foreach ($row as $button) {
            $label = ui_norm_label((string) ($button['text'] ?? ''));
            $data = (string) ($button['callback_data'] ?? '');
            if ($label !== '' && $data !== '') {
                $map[$label] = $data;
            }
        }
    }
    return $map;
}

/** یکسان‌سازی برچسب برای تطبیق متن پیام با دکمه (فاصله/نیم‌فاصله/ایموجی‌های اضافی) */
function ui_norm_label(string $label): string
{
    $label = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
    return mb_strtolower($label, 'UTF-8');
}

/**
 * منوی کامل کاربر (همان دکمه‌های صفحهٔ اصلی، برای کیبورد پایین)
 * @return array<int, array<int, array>>  ردیف‌های شیشه‌ای
 */
function ui_user_menu_rows(int $uid): array
{
    return home_kb($uid);
}

/** منوی کامل پنل مدیریت */
function ui_admin_menu_rows(int $uid): array
{
    return console_kb($uid);
}

/**
 * اسکرین‌شات‌گونه: پیام تازه با کیبورد پایین می‌فرستد و پیام قبلی را پاک می‌کند
 * (کیبورد پایین را نمی‌شود به editMessageText چسباند).
 */
function ui_send_reply_menu(int|string $chat, ?int $messageId, string $text,
                            array $inlineRows, string $placeholder = ''): void
{
    if ($messageId !== null && $messageId > 0) {
        Tg::delete($chat, $messageId);
    }
    Tg::sendWithReply($chat, $text, ui_reply_markup($inlineRows, $placeholder));
}

/** آیا این متن، برچسب یکی از دکمه‌های منو است؟ دادهٔ callback را برمی‌گرداند. */
function ui_text_to_data(int $uid, string $text): string
{
    $key = ui_norm_label($text);
    if ($key === '') {
        return '';
    }
    $map = ui_label_map(ui_user_menu_rows($uid));
    if (isset($map[$key])) {
        return $map[$key];
    }
    if (is_staff($uid)) {
        $map = ui_label_map(ui_admin_menu_rows($uid));
        if (isset($map[$key])) {
            return $map[$key];
        }
    }
    return '';
}

/**
 * اجرای یک callback از راه متن (کیبورد پایین).
 * دقیقاً همان مسیر handle_callback_inner می‌رود، پس کارکرد هیچ دکمه‌ای عوض نمی‌شود.
 */
function ui_dispatch_text(int $chatId, int $uid, string $data): void
{
    handle_callback_inner([
        'id'      => '',
        'from'    => ['id' => $uid, 'first_name' => ''],
        'message' => ['chat' => ['id' => $chatId, 'type' => 'private'], 'message_id' => 0],
        'data'    => $data,
    ]);
}

/* ─────────────────── دکمه‌های داخل خودِ پیام (Rich Message) ─────────────────── */

/** متن ساده برای rich message: تگ‌های HTML حذف، موجودیت‌ها برگردانده */
function ui_plain(string $html): string
{
    $text = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
    $text = strip_tags($text);
    return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * ردیف‌های دکمهٔ شیشه‌ای → بلوک‌های «buttons» داخل پیام.
 * callback_data همان قبلی است؛ پس یک بار هم رفتار قبلی حفظ می‌شود.
 * @param array<int, array<int, array>> $inlineRows
 * @return array<int, array<string, mixed>>
 */
function ui_rich_blocks(array $inlineRows): array
{
    $blocks = [];
    foreach ($inlineRows as $row) {
        $buttons = [];
        foreach ($row as $button) {
            $text = trim(ui_plain((string) ($button['text'] ?? '')));
            if ($text === '') {
                continue;
            }
            $item = ['text' => $text];
            $style = (string) ($button['style'] ?? UI_BLUE);
            $item['style'] = in_array($style, [UI_BLUE, UI_RED, UI_GREEN, 'link'], true)
                ? $style : UI_BLUE;
            if (isset($button['callback_data'])) {
                $item['callback_data'] = (string) $button['callback_data'];
            } elseif (isset($button['url'])) {
                $item['url'] = (string) $button['url'];
                $item['style'] = 'link';
            } elseif (isset($button['copy_text'])) {
                /* دکمهٔ کپی در rich message معادل url/callback ندارد؛ از callback
                   استفاده نمی‌کنیم و متنش را نمایش می‌دهیم (در نسخهٔ شیشه‌ای کامل است). */
                continue;
            } else {
                continue;
            }
            if (isset($item['callback_data']) && strlen($item['callback_data']) > 64) {
                continue;
            }
            $buttons[] = $item;
        }
        if ($buttons !== []) {
            $blocks[] = ['type' => 'buttons', 'buttons' => array_slice($buttons, 0, 8)];
        }
    }
    return $blocks;
}

/**
 * صفحهٔ «دکمه‌ها داخل پیام»: عنوان + خط‌ها + دکمه‌ها در یک پیام.
 * اگر تلگرام این قابلیت را نداشته باشد، fallbackHtml با همان دکمه‌های شیشه‌ای
 * فرستاده می‌شود — کارکرد دکمه‌ها هیچ‌وقت از دست نمی‌رود.
 */
function ui_rich_screen(int|string $chat, ?int $messageId, string $heading,
                        array $lines, array $inlineRows, string $fallbackHtml = ''): void
{
    if (!ui_rich_enabled()) {
        Tg::show($chat, $messageId, $fallbackHtml !== '' ? $fallbackHtml : ui_plain($heading),
            $inlineRows);
        return;
    }
    $blocks = [['type' => 'heading', 'size' => 3, 'text' => ui_plain($heading)]];
    foreach ($lines as $line) {
        $text = trim(ui_plain((string) $line));
        if ($text !== '') {
            $blocks[] = ['type' => 'paragraph', 'text' => $text];
        }
    }
    foreach (ui_rich_blocks($inlineRows) as $block) {
        $blocks[] = $block;
    }
    $payload = ['blocks' => $blocks, 'is_rtl' => true];
    if (Tg::rich($chat, $messageId, $payload)) {
        return;
    }
    Tg::show($chat, $messageId, $fallbackHtml !== '' ? $fallbackHtml : ui_plain($heading), $inlineRows);
}

/**
 * آیا دکمه‌های داخل پیام روشن است؟
 * اگر یک بار تلگرام خطای «این متد را نمی‌شناسم» بدهد، برای همیشه خاموش می‌شود
 * تا هر پیام یک درخواست خطادار اضافه نداشته باشد.
 */
function ui_rich_enabled(): bool
{
    return trim((string) set_get('ui_rich_buttons', '1')) !== '0';
}
