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
    /* v3.23.2 — «خرید» عمل مخرب نیست و نباید قرمز/شیشه‌ای شود. */
    foreach (['حذف', 'تعلیق', 'لغو', 'انصراف', 'مسدود', 'ریست', 'بازنشانی',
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
            $item = ['text' => $label];
            /* رنگ دکمه‌های کیبورد پایین: تلگرام آن را فقط برای کاربر پریمیوم
               نشان می‌دهد و برای بقیه همان دکمهٔ سفید/معمولی می‌ماند — دقیقاً
               همان چیزی که خواسته شد. */
            /* کیبورد پایین هم یک‌دست آبی می‌ماند */
            $item['style'] = UI_BLUE;
            $line[] = $item;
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
    $rows = ui_reply_rows($inlineRows);
    /* هیچ دکمهٔ اضافه‌ای برای «بستن» نمی‌گذاریم: تلگرام خودش با آیکون
       کنار کادر نوشتن کیبورد را جمع می‌کند (is_persistent=false). */
    $markup = [
        'keyboard'          => $rows,
        'resize_keyboard'   => true,
        /* is_persistent=false یعنی کیبورد جمع‌شدنی است؛ با true تلگرام آن را
           همیشه بالا نگه می‌داشت و همان ایراد «کیبورد پایین نمی‌رود» را داشت. */
        'is_persistent'     => false,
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
    /* v3.24.0 — صفحهٔ قبلی هم دکمه‌هایش را از دست می‌دهد تا لمس کهنه کار نکند. */
    ui_screen_retire($chat, $messageId);
    $newId = Tg::sendWithReply($chat, $text, ui_reply_markup($inlineRows, $placeholder));
    if ($newId !== null && $newId > 0) {
        ui_screen_note($chat, $newId);
    }
}

/* ─────────── صفحهٔ جاری و «دکمهٔ کهنه» (v3.24.0) ───────────
 * باگ: وقتی کاربر از کیبورد پایین دکمه می‌زد، پیام صفحهٔ قبلی با همان دکمه‌های
 * شیشه‌ای سر جایش می‌ماند؛ لمس دوبارهٔ آن دکمه‌های کهنه، کارِ صفحهٔ قبلی را
 * اجرا می‌کرد («باگ روی دکمهٔ شیشه‌ای»).
 * راه‌حل: شناسهٔ آخرین صفحه در هر چت نگه داشته می‌شود و پیش از فرستادن صفحهٔ
 * تازه، دکمه‌های آن برداشته می‌شود (خود پیام می‌ماند). اگر دکمه‌ها داخل پیام
 * (rich) باشند و برداشتنشان ممکن نباشد، همان صفحهٔ منوی کهنه حذف می‌شود.
 * هیچ پیامی که محتوا دارد (فایل، رسید، کانفیگ) حذف نمی‌شود. */

function ui_screen_note(int|string $chat, int $messageId, bool $richScreen = false,
                        bool $hasButtons = true): void
{
    if ($messageId <= 0) {
        return;
    }
    $key = (string) $chat;
    $GLOBALS['ui_screen_msg'][$key]   = $messageId;
    $GLOBALS['ui_screen_rich'][$key]  = $richScreen;
    $GLOBALS['ui_screen_btns'][$key]  = $hasButtons;
}

function ui_screen_retire(int|string $chat, ?int $keep = null): void
{
    $key  = (string) $chat;
    $prev = (int) ($GLOBALS['ui_screen_msg'][$key] ?? 0);
    if ($prev <= 0 || ($keep !== null && $prev === $keep)) {
        return;
    }
    $hadButtons = !empty($GLOBALS['ui_screen_btns'][$key]);
    unset($GLOBALS['ui_screen_msg'][$key], $GLOBALS['ui_screen_rich'][$key],
        $GLOBALS['ui_screen_btns'][$key]);
    if (!$hadButtons) {
        return;
    }
    /* v3.24.2 — هیچ پیامی حذف نمی‌شود (خواستهٔ مالک: پیام‌های قبلی ربات بمانند).
       فقط دکمه‌های شیشه‌ای همان پیام بی‌اثر می‌شوند تا لمس کهنه کار نکند.
       اگر پیام «دکمه‌داخل‌پیام» (rich) باشد، تلگرام اجازهٔ برداشتنشان را نمی‌دهد
       و پیام دست‌نخورده می‌ماند — هیچ حذفی در کار نیست. */
    Tg::call('editMessageReplyMarkup', [
        'chat_id'      => $chat,
        'message_id'   => $prev,
        'reply_markup' => ['inline_keyboard' => []],
    ]);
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
    /* هر دکمه‌ای که «بازگشت/خانه/منو» دارد، در هر بخشی که هستیم، یک قدم
       عقب می‌رود — همان چیزی که از «بازگشت» انتظار می‌رود. */
    if (mb_strpos($key, 'بازگشت') !== false || $key === 'خانه' || $key === 'منو') {
        /* داخل پنل مدیریت، «بازگشت» باید در همان بخش یک قدم عقب برود
           (پشتهٔ جدا) — نه اینکه به منوی کاربری بپرد. */
        $state = $uid > 0 ? nav_state($uid) : ['ad' => []];
        if (($state['ad'] ?? []) !== [] && !in_array('home', $state['ad'], true)) {
            return 'nav:back:ad';
        }
        return 'nav:back';
    }
    return '';
}

/**
 * اجرای یک callback از راه متن (کیبورد پایین).
 * دقیقاً همان مسیر handle_callback_inner می‌رود، پس کارکرد هیچ دکمه‌ای عوض نمی‌شود.
 */
function ui_dispatch_text(int $chatId, int $uid, string $data): void
{
    /* v3.24.0 — صفحهٔ قبلی با دکمه‌های کهنه نباید زیر پای صفحهٔ تازه بماند. */
    ui_screen_retire($chatId);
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
            /* رنگ دکمهٔ داخل‌پیام: همان رنگِ معناییِ خودش (سبز=روشن/تأیید،
               قرمز=حذف/لغو، آبی=پیش‌فرض) تا وضعیت هر کلید از رنگش معلوم باشد. */
            $style = (string) ($button['style'] ?? '');
            $item['style'] = in_array($style, [UI_GREEN, UI_RED, UI_BLUE], true)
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

/* ─────────── رندر عمومی: هر صفحهٔ کاربر با دکمه‌های داخل پیام ─────────── */

/** آیا این دکمه‌ها را می‌شود داخل پیام آورد؟ (کپی/وب‌اپ/لینک خاص نه) */
function ui_rows_rich_safe(array $rows): bool
{
    $count = 0;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            return false;
        }
        foreach ($row as $button) {
            if (!is_array($button)) {
                return false;
            }
            $count++;
            /* تلگرام تا ۶۴ دکمهٔ داخل‌پیام را می‌پذیرد (تست شد: ۴۸ دکمه OK). */
            if ($count > 64) {
                return false;
            }
            if (isset($button['copy_text'])) {
                /* دکمهٔ کپی هم داخل پیام می‌رود: متن کپی به callback تبدیل
                   می‌شود و ربات همان مقدار را در یک بلوک کد می‌فرستد (لمس =
                   کپی). اگر متن بلندتر از حد تلگرام باشد، همان اینلاین می‌ماند. */
                $copy = (string) ($button['copy_text']['text'] ?? '');
                if ($copy === '' || strlen('cp:' . $copy) > 64) {
                    return false;
                }
                continue;
            }
            if (isset($button['web_app'])
                || isset($button['login_url']) || isset($button['switch_inline_query'])) {
                return false;
            }
            $data = (string) ($button['callback_data'] ?? '');
            if ($data !== '' && strlen($data) > 64) {
                return false;
            }
            if ($data === '' && !isset($button['url'])) {
                return false;
            }
        }
    }
    return $count > 0;
}

/**
 * HTML سبک ربات → بلوک‌های RichMessage.
 * null یعنی «این متن را نمی‌شود امن تبدیل کرد» و فراخواننده باید پیام معمولی بفرستد.
 * @return array<int, array<string, mixed>>|null
 */
function ui_html_blocks(string $html): ?array
{
    $html = str_replace(["\r\n", "<br />", "<br/>", "<br>"], "\n", $html);
    $lines = explode("\n", $html);
    $blocks = [];
    foreach ($lines as $line) {
        $line = rtrim($line);
        $nodes = ui_inline_nodes($line);
        if ($nodes === null) {
            return null;
        }
        if ($nodes === '' || $nodes === []) {
            continue;
        }
        $blocks[] = ['type' => 'paragraph', 'text' => $nodes];
    }
    if ($blocks === []) {
        return null;
    }
    if (count($blocks) > 400) {
        return null;
    }
    return $blocks;
}

/**
 * یک خط HTML → RichText (رشته یا آرایهٔ نودها). null = تگ پشتیبانی‌نشده.
 * @return string|array<int, array<string, mixed>>|null
 */
function ui_inline_nodes(string $line): string|array|null
{
    $line = trim($line);
    if ($line === '') {
        return '';
    }
    if (strpos($line, '<') === false) {
        return html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $map = [
        'b' => 'bold', 'strong' => 'bold',
        'i' => 'italic', 'em' => 'italic',
        'u' => 'underline', 'ins' => 'underline',
        's' => 'strikethrough', 'strike' => 'strikethrough', 'del' => 'strikethrough',
        'code' => 'code',
        'tg-spoiler' => 'spoiler',
    ];
    $nodes = [];
    $buffer = '';
    $stack = [];
    $offset = 0;
    $length = strlen($line);
    while ($offset < $length) {
        $lt = strpos($line, '<', $offset);
        if ($lt === false) {
            $buffer .= substr($line, $offset);
            break;
        }
        $buffer .= substr($line, $offset, $lt - $offset);
        $gt = strpos($line, '>', $lt);
        if ($gt === false) {
            return null;
        }
        $tag = substr($line, $lt + 1, $gt - $lt - 1);
        $offset = $gt + 1;
        $closing = str_starts_with($tag, '/');
        $name = strtolower(trim($closing ? substr($tag, 1) : $tag));
        $name = preg_replace('/\s.*$/', '', $name) ?? $name;
        if ($name === 'tg-emoji') {
            continue;                       // فقط متن داخلی می‌ماند
        }
        if (!isset($map[$name])) {
            return null;                    // <a>، <pre> و بقیه: پیام معمولی
        }
        if ($closing) {
            if ($stack === [] || end($stack) !== $name) {
                return null;
            }
            array_pop($stack);
            $text = html_entity_decode($buffer, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $buffer = '';
            if ($text === '') {
                continue;
            }
            $node = ['type' => $map[$name], 'text' => $text];
            $nodes[] = $node;
            continue;
        }
        if ($buffer !== '') {
            $nodes[] = html_entity_decode($buffer, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $buffer = '';
        }
        $stack[] = $name;
    }
    if ($stack !== []) {
        return null;
    }
    if ($buffer !== '') {
        $nodes[] = html_entity_decode($buffer, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if ($nodes === []) {
        return '';
    }
    if (count($nodes) === 1 && is_string($nodes[0])) {
        return str_replace("\n", ' ', $nodes[0]);
    }
    return $nodes;
}

/**
 * نمایش هر صفحهٔ کاربر: اگر تلگرام دکمهٔ داخل پیام را پشتیبانی کند، همان؛
 * وگرنه دقیقاً رفتار قبلی (پیام HTML + دکمه‌های شیشه‌ای).
 */
function ui_show(int|string $chat, ?int $messageId, string $html, ?array $kb = null): void
{
    $GLOBALS['ui_rich_try'] = true;
    try {
        ui_show_inner($chat, $messageId, $html, $kb);
    } finally {
        $GLOBALS['ui_rich_try'] = false;
    }
}

function ui_show_inner(int|string $chat, ?int $messageId, string $html, ?array $kb = null): void
{
    if (!ui_rich_enabled()) {
        Tg::show($chat, $messageId, $html, $kb);
        return;
    }
    $rows = kb_ensure_back(kb_clean($kb));
    if ($rows === null || $rows === [] || !ui_rows_rich_safe($rows)) {
        Tg::show($chat, $messageId, $html, $kb);
        return;
    }
    $blocks = ui_html_blocks($html);
    if ($blocks === null) {
        Tg::show($chat, $messageId, $html, $kb);
        return;
    }
    $rows = ui_copy_to_callback($rows);
    foreach (ui_rich_blocks($rows) as $block) {
        $blocks[] = $block;
    }
    if (count($blocks) > 480) {
        Tg::show($chat, $messageId, $html, $kb);
        return;
    }
    if (Tg::$dry) {
        /* در تست‌ها و حالت خشک: همان مسیر rich اما بدون تغییر رفتار fallback */
    }
    ui_screen_retire($chat, $messageId);
    $sentId = Tg::rich($chat, $messageId, ['blocks' => $blocks, 'is_rtl' => true]);
    if ($sentId > 0) {
        ui_screen_note($chat, $messageId !== null && $messageId > 0 ? $messageId : $sentId, true);
        return;
    }
    Tg::show($chat, $messageId, $html, $kb);
}

/** دکمهٔ کپی → دکمهٔ داخل پیام با callback کوچک `cp:<متن>` */
function ui_copy_to_callback(array $rows): array
{
    foreach ($rows as $rowIndex => $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach ($row as $buttonIndex => $button) {
            if (!is_array($button) || !isset($button['copy_text'])) {
                continue;
            }
            $value = (string) ($button['copy_text']['text'] ?? '');
            if ($value === '' || strlen('cp:' . $value) > 64) {
                continue;
            }
            $style = (string) ($button['style'] ?? UI_GREEN);
            $rows[$rowIndex][$buttonIndex] = btn((string) ($button['text'] ?? '📋 کپی'),
                'cp:' . $value, null, $style);
        }
    }
    return $rows;
}

/**
 * آیا این دکمه‌ها را می‌شود داخل پیام آورد؟ (هم صفحه‌های کاربر، هم پنل مدیریت)
 * تا هیچ دکمهٔ شیشه‌ای باقی نماند؛ صفحهٔ خانهٔ پنل مدیریت با کیبورد پایین
 * کار می‌کند و از این مسیر رد نمی‌شود.
 */
function ui_user_rows(?array $kb): bool
{
    if ($kb === null || $kb === []) {
        return false;
    }
    if (!empty($GLOBALS['panel_console_root'])) {
        return false;
    }
    $count = 0;
    foreach ($kb as $row) {
        if (!is_array($row)) {
            return false;
        }
        foreach ($row as $button) {
            if (!is_array($button)) {
                return false;
            }
            $count++;
            $data = (string) ($button['callback_data'] ?? '');
        }
    }
    return $count > 0;
}
