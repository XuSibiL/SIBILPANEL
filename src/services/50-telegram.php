<?php
declare(strict_types=1);

/* 5) Telegram client */

/**
 * POST JSON با ext-curl یا (اگر نصب نبود) با باینری curl.
 * خروجی: [بدنه یا null, متن خطا]
 */
/**
 * اجرای یک درخواست curl با پشتیبانی هم‌زمان از IPv4 و IPv6 (برای هر سروری).
 *
 * روش: اول curl خودش هر دو خانواده را امتحان می‌کند. اگر «اتصال» برقرار نشد
 * (مثلاً سرور IPv6 ندارد و مسیر IPv6 بی‌پاسخ است یا به آن وصل نمی‌شود)، همان
 * درخواست فقط یک‌بار با IPv4 تکرار می‌شود. تکرار فقط وقتی انجام می‌شود که هیچ
 * اتصال TCP برقرار نشده باشد؛ یعنی درخواست هنوز به تلگرام یا پنل نرسیده و
 * ارسال دوباره، پیام تکراری نمی‌سازد.
 *
 * $options: گزینه‌های curl به‌جز CURLOPT_TIMEOUT / CONNECTTIMEOUT / IPRESOLVE
 * که این تابع خودش تنظیم می‌کند.
 * خروجی: [بدنه یا false, متن خطا, کد HTTP]
 */
function curl_exec_dual_stack(string $url, array $options, int $timeout): array
{
    $started = microtime(true);
    $timeout = max(2, $timeout);
    /* اتصال اول کوتاه است (حداکثر ۱/۳ بودجه و ۱۰ ثانیه) تا برای تلاش دوم IPv4 وقت بماند */
    $connectTimeout = min(10, max(1, intdiv($timeout, 3)));
    $body = false;
    $error = '';
    $status = 0;
    foreach ([CURL_IPRESOLVE_WHATEVER, CURL_IPRESOLVE_V4] as $attempt => $resolve) {
        $left = (int) floor($timeout - (microtime(true) - $started));
        if ($attempt > 0 && $left < 2) {
            break;
        }
        $opts = $options;
        $opts[CURLOPT_IPRESOLVE] = $resolve;
        $opts[CURLOPT_CONNECTTIMEOUT] = $attempt === 0 ? $connectTimeout : max(1, min($connectTimeout, $left));
        $opts[CURLOPT_TIMEOUT] = $attempt === 0 ? $timeout : max(2, $left);
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $connected = (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME) > 0;
        $errno = curl_errno($ch);
        curl_close($ch);
        /* 6 = resolve، 7 = connect، 28 = timeout: فقط وقتی هنوز وصل نشده‌ایم */
        if ($body !== false || $connected || !in_array($errno, [6, 7, 28], true)) {
            break;
        }
    }
    return [$body, $error, $status];
}

function http_post_json(string $url, array $payload, int $timeout = 60): array
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (function_exists('curl_init')) {
        [$body, $error] = curl_exec_dual_stack($url, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
        ], $timeout);
        return $body === false ? [null, $error] : [(string) $body, ''];
    }
    $binary = curl_binary();
    if ($binary === '') {
        return [null, 'neither ext-curl nor the curl binary is available'];
    }
    $tmp = tempnam(sys_get_temp_dir(), 'panel-post-');
    file_put_contents($tmp, $json);
    $cmd = escapeshellcmd($binary) . ' -sS --max-time ' . (int) $timeout
        . ' -X POST -H ' . escapeshellarg('Content-Type: application/json')
        . ' --data-binary ' . escapeshellarg('@' . $tmp)
        . ' ' . escapeshellarg($url) . ' 2>&1';
    $body = shell_exec($cmd);
    @unlink($tmp);
    if ($body === null || $body === '') {
        return [null, 'curl binary returned nothing'];
    }
    return [(string) $body, ''];
}

function curl_binary(): string
{
    static $path = null;
    if ($path === null) {
        $path = '';
        foreach (['/usr/bin/curl', '/usr/local/bin/curl', '/bin/curl'] as $candidate) {
            if (is_executable($candidate)) {
                $path = $candidate;
                break;
            }
        }
        if ($path === '' && trim((string) shell_exec('command -v curl 2>/dev/null')) !== '') {
            $path = trim((string) shell_exec('command -v curl'));
        }
    }
    return $path;
}

/**
 * ایموجی‌های استاندارد یونیکد که روی هر اکانتی (عادی و پریمیوم) درست
 * نمایش داده می‌شوند. اگر جایی از ایموجی سفارشی (custom emoji) استفاده شد،
 * این لایه آن را به همین یونیکدها برمی‌گرداند تا دکمه هرگز خطای ۴۰۰ ندهد.
 */
const PLAIN_EMOJI_FALLBACK = [
    '⚙️', '🔌', '📊', '💳', '👥', '📢', '📦', '👤', '💰', '🛡',
    '🧾', '📈', '🔍', '🎁', '🎫', '💾', '♻️', '🪪', '☎️', '🔙',
];

/** متن را از تگ‌های ایموجی سفارشی پاک می‌کند و متن سادهٔ آن را می‌گذارد */
function tg_plain_text(string $text): string
{
    /* <tg-emoji emoji-id="…">😀</tg-emoji> → 😀 */
    $clean = preg_replace('~<tg-emoji[^>]*>(.*?)</tg-emoji>~su', '$1', $text);
    return is_string($clean) ? $clean : $text;
}

/**
 * تعادل تگ‌های HTML را برمی‌گرداند: تگ بستهٔ بی‌جفت حذف و تگ بازِ بی‌بسته در
 * انتهای متن بسته می‌شود.
 *
 * چرا لازم است: تلگرام با یک `<b>` بازِ بی‌بسته کل پیام را رد می‌کند
 * (`can't parse entities`) و کاربر هیچ دکمه‌ای نمی‌بیند. با این تابع حتی اگر
 * جایی در متن لو برود، همان صفحه با قالب‌بندی سالم تحویل داده می‌شود.
 */
function tg_balance_html(string $text, bool $keepEmoji = true): string
{
    if ($text === '' || !str_contains($text, '<')) {
        return $text;
    }
    $tags = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'code', 'pre',
        'blockquote', 'a', 'span', 'tg-spoiler', 'tg-emoji'];
    $pattern = '~<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:\s[^>]*)?)>~u';
    $out = '';
    $stack = [];
    $offset = 0;
    if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
        return $text;
    }
    foreach ($matches as $match) {
        $whole = $match[0][0];
        $start = (int) $match[0][1];
        $closing = $match[1][0] === '/';
        $name = strtolower($match[2][0]);
        $out .= substr($text, $offset, $start - $offset);
        $offset = $start + strlen($whole);
        if (!in_array($name, $tags, true)) {
            $out .= $whole;          // تگ ناشناخته را دست نمی‌زنیم
            continue;
        }
        if ($name === 'tg-emoji' && !$keepEmoji) {
            continue;                // حالت «ایموجی استاندارد»: خودِ تگ حذف، محتوا می‌ماند
        }
        if (!$closing) {
            $stack[] = $name;
            $out .= $whole;
            continue;
        }
        $index = array_search($name, array_reverse($stack, true), true);
        if ($index === false) {
            continue;                // تگ بستهٔ بی‌جفت: حذف
        }
        /* تگ‌های بازِ بعد از آن را ببند تا ترتیب درست بماند */
        while ($stack !== [] && end($stack) !== $name) {
            $open = array_pop($stack);
            $out .= '</' . $open . '>';
        }
        array_pop($stack);
        $out .= $whole;
    }
    $out .= substr($text, $offset);
    while ($stack !== []) {
        $open = array_pop($stack);
        $out .= '</' . $open . '>';
    }
    return $out;
}

/** یک دکمه را از ایموجی سفارشی خالی می‌کند */
function tg_plain_button(array $button): array
{
    if (isset($button['icon_custom_emoji_id'])) {
        unset($button['icon_custom_emoji_id']);
    }
    if (isset($button['text'])) {
        $button['text'] = tg_plain_text((string) $button['text']);
    }
    foreach (['copy_text', 'switch_inline_query_chosen_chat'] as $key) {
        if (isset($button[$key]) && is_array($button[$key])) {
            $button[$key] = $button[$key];
        }
    }
    return $button;
}

/** کیبورد کامل را به شکل سازگار با همهٔ اکانت‌ها برمی‌گرداند */
function tg_plain_kb(?array $kb): ?array
{
    if ($kb === null) {
        return null;
    }
    $out = [];
    foreach ($kb as $row) {
        $cleanRow = [];
        foreach ((array) $row as $button) {
            $cleanRow[] = tg_plain_button((array) $button);
        }
        if ($cleanRow) {
            $out[] = $cleanRow;
        }
    }
    return $out;
}

/** آیا خطای تلگرام مربوط به ایموجی سفارشی / نبود پریمیوم است؟ */
function tg_custom_emoji_error(string $description): bool
{
    $needle = mb_strtolower($description);
    foreach (['custom_emoji', 'custom emoji', 'emoji_id', 'premium', 'button_text_invalid',
              "can't parse entities", 'unsupported'] as $hint) {
        if (str_contains($needle, $hint)) {
            return true;
        }
    }
    return false;
}

final class Tg
{
    public static bool $dry = false;
    public static array $answered = [];
    public static ?string $pendingAnswer = null;
    public static int $photoSeq = 500;
    public static array $outbox = [];
    /**
     * Test-only call interceptor. It is null in production and is deliberately
     * never populated from configuration or an update payload.
     *
     * @var null|callable(string,array):?array
     */
    public static $callStub = null;
    /** جلوگیری از حلقهٔ بی‌پایان وقتی تلگرام حتی با ایموجی استاندارد هم خطا می‌دهد */
    public static bool $plainRetry = false;
    /** برای تست: پاسخ ساختگی getChat در حالت خشک */
    public static ?array $chatStub = null;
    /** برای تست: پاسخ ساختگی getChatMember در حالت خشک (true/false/null) */
    public static ?bool $memberStub = null;
    /** برای تست: پاسخ ساختگی getMe (username) در حالت خشک */
    public static ?array $meStub = null;
    private static int $topicSeq = 100;
    private static int $updateOffset = 0;

    public static function call(string $method, array $params = []): ?array
    {
        /* The interceptor exists solely for deterministic local regressions
           (notably Telegram Stars). It is opt-in and unset by default. */
        if (is_callable(self::$callStub)) {
            self::$outbox[] = [$method, $params];
            $stubbed = (self::$callStub)($method, $params);
            if ($stubbed !== null) {
                return $stubbed;
            }
        }
        if (self::$dry) {
            self::$outbox[] = [$method, $params];
            return ['ok' => true, 'result' => ['message_id' => count(self::$outbox)]];
        }
        $token = bot_token();
        if ($token === '') {
            log_line('error', 'PANEL_BOT_TOKEN is empty');
            return null;
        }
        $url = "https://api.telegram.org/bot{$token}/{$method}";
        /* Telegram gives pre-checkout only ten seconds. Never use the generic 60s budget. */
        [$body, $error] = http_post_json($url, $params, $method === 'answerPreCheckoutQuery' ? 7 : (isset($GLOBALS['wallet_worker_telegram_timeout']) ? 4 : 60));
        if ($body === null) {
            log_line('warning', "telegram $method failed: $error");
            return null;
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json) || ($json['ok'] ?? false) !== true) {
            $description = is_array($json) ? (string) ($json['description'] ?? 'unknown error')
                : 'bad json';
            /* اگر خطا مربوط به ایموجی سفارشی/پریمیوم باشد، همان درخواست یک‌بار
               با ایموجی‌های استاندارد تکرار می‌شود تا دکمه‌ها هرگز از کار نیفتند */
            if (tg_custom_emoji_error($description) && empty(self::$plainRetry)) {
                self::$plainRetry = true;
                try {
                    $plain = $params;
                    $parseEntity = str_contains(mb_strtolower($description), 'parse entities')
                        || str_contains(mb_strtolower($description), 'parse_entities');
                    if (isset($plain['text'])) {
                        $plain['text'] = tg_plain_text((string) $plain['text']);
                        if ($parseEntity) {
                            /* تعادل تگ‌ها را برگردان؛ پیام هرگز با HTML خراب رد نمی‌شود */
                            $plain['text'] = tg_balance_html((string) $plain['text']);
                        }
                    }
                    if (isset($plain['caption'])) {
                        $plain['caption'] = tg_plain_text((string) $plain['caption']);
                        if ($parseEntity) {
                            $plain['caption'] = tg_balance_html((string) $plain['caption']);
                        }
                    }
                    if (isset($plain['reply_markup']['inline_keyboard'])) {
                        $plain['reply_markup']['inline_keyboard'] =
                            tg_plain_kb((array) $plain['reply_markup']['inline_keyboard']);
                    }
                    log_line('info', 'telegram ' . $method . ': retried with standard emoji',
                        ['reason' => $description]);
                    $retry = self::call($method, $plain);
                    return $retry;
                } finally {
                    self::$plainRetry = false;
                }
            }
            if (!str_contains($description, 'message is not modified')) {
                log_line('warning', "telegram $method: $description");
            }
            return is_array($json) ? $json : null;
        }
        return $json;
    }

    public static function send(int|string $chat, string $text, ?array $kb = null): ?int
    {
        $params = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML',
                   'disable_web_page_preview' => true];
        $kb = kb_ensure_back(kb_clean($kb));
        if ($kb !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $kb];
        }
        if ($kb !== null && empty($GLOBALS['panel_kb_locked'])) {
            /* v3.24.0 — دکمه‌های صفحهٔ قبلی پیش از آمدن صفحهٔ تازه برداشته شوند. */
            ui_screen_retire($chat);
        }
        $result = self::call('sendMessage', $params);
        $sentId = (int) ($result['result']['message_id'] ?? 0);
        if ($kb !== null && $sentId > 0) {
            ui_screen_note($chat, $sentId);
        }
        return $sentId;
    }

    public static function edit(int|string $chat, int $messageId, string $text, ?array $kb = null): void
    {
        $params = ['chat_id' => $chat, 'message_id' => $messageId, 'text' => $text,
                   'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
        $kb = kb_ensure_back(kb_clean($kb));
        if ($kb !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $kb];
        }
        self::call('editMessageText', $params);
    }

    public static function delete(int|string $chat, int $messageId): void
    {
        if ($messageId <= 0) {
            return;
        }
        self::call('deleteMessage', ['chat_id' => $chat, 'message_id' => $messageId]);
    }

    /** ادیت اگر شد، وگرنه پیام تازه — همان رفتار show() در نسخهٔ پایتون */
    public static function show(int|string $chat, ?int $messageId, string $text, ?array $kb = null): void
    {
        /* صفحه‌های کاربر خودکار «داخل‌پیامی» می‌شوند؛ پنل مدیریت دست‌نخورده
           می‌ماند. اگر رندر rich ممکن نباشد، همین تابع مثل قبل ادامه می‌دهد. */
        if (empty($GLOBALS['ui_rich_try']) && ui_rich_enabled() && ui_user_rows($kb)) {
            ui_show($chat, $messageId, $text, $kb);
            return;
        }
        $kb = kb_ensure_back(kb_clean($kb));
        if ($messageId) {
            $result = self::call('editMessageText', [
                'chat_id' => $chat, 'message_id' => $messageId, 'text' => $text,
                'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
                'reply_markup' => $kb === null ? null : ['inline_keyboard' => $kb],
            ]);
            if ($result !== null && (($result['ok'] ?? false) === true
                    || str_contains((string) ($result['description'] ?? ''), 'not modified'))) {
                ui_screen_note($chat, (int) $messageId);
                return;
            }
        }
        self::send($chat, $text, $kb);
    }

    public static function photo(int|string $chat, string $fileId, string $caption, ?array $kb = null): void
    {
        $params = ['chat_id' => $chat, 'photo' => $fileId, 'caption' => $caption,
                   'parse_mode' => 'HTML'];
        $kb = kb_ensure_back(kb_clean($kb));
        if ($kb !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $kb];
        }
        self::call('sendPhoto', $params);
    }

    /** ارسال عکس به یک تاپیک — خروجی: شناسهٔ پیام */
    public static function photoThread(int|string $chat, string $fileId, string $caption,
                                       int $threadId = 0, ?array $kb = null): int
    {
        $params = ['chat_id' => $chat, 'photo' => $fileId, 'caption' => $caption,
                   'parse_mode' => 'HTML'];
        if ($threadId > 0) {
            $params['message_thread_id'] = $threadId;
        }
        if ($kb !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $kb];
        }
        if (self::$dry) {
            self::$outbox[] = ['sendPhoto', $params];
            return (int) (self::$photoSeq = self::$photoSeq + 1);
        }
        $result = self::call('sendPhoto', $params);
        return (int) ($result['result']['message_id'] ?? 0);
    }

    /**
     * آپلود یک عکس از مسیر محلی (multipart) و برگرداندن file_id.
     * برای ارسال بنر نمونهٔ کارت در KYC لازم است؛ اگر ناموفق باشد '' برمی‌گردد.
     */
    public static function uploadPhoto(int|string $chat, string $path, string $caption = '',
                                       int $threadId = 0): string
    {
        if (self::$dry) {
            self::$outbox[] = ['sendPhoto', ['chat_id' => $chat, 'path' => $path,
                'caption' => $caption, 'message_thread_id' => $threadId]];
            return 'DRY-PHOTO-ID';
        }
        $token = bot_token();
        if ($token === '' || !is_file($path)) {
            return '';
        }
        $content = @file_get_contents($path);
        if ($content === false || $content === '') {
            return '';
        }
        $boundary = 'panel' . bin2hex(random_bytes(12));
        $fields = ['chat_id' => (string) $chat];
        if ($caption !== '') {
            $fields['caption'] = $caption;
            $fields['parse_mode'] = 'HTML';
        }
        if ($threadId > 0) {
            $fields['message_thread_id'] = (string) $threadId;
        }
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $key . '"' . "\r\n\r\n"
                . $value . "\r\n";
        }
        $body .= '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="photo"; filename="banner.jpg"' . "\r\n"
            . "Content-Type: image/jpeg\r\n\r\n"
            . $content . "\r\n"
            . '--' . $boundary . "--\r\n";
        $url = "https://api.telegram.org/bot{$token}/sendPhoto";
        [$raw, $error] = http_request('POST', $url,
            ['Content-Type: multipart/form-data; boundary=' . $boundary], $body, false, 120);
        if ($raw === null) {
            log_line('warning', 'sendPhoto upload failed: ' . $error);
            return '';
        }
        $json = json_decode((string) $raw, true);
        if (!is_array($json) || ($json['ok'] ?? false) !== true) {
            log_line('warning', 'sendPhoto upload: ' . mb_substr((string) $raw, 0, 200));
            return '';
        }
        $sizes = $json['result']['photo'] ?? [];
        $best = is_array($sizes) && $sizes ? end($sizes) : [];
        return (string) ($best['file_id'] ?? '');
    }

    /** ویرایش کپشن یک عکس (کارت رسید) */
    public static function editCaption(int|string $chat, int $messageId, string $caption,
                                       ?array $kb = null): void
    {
        $params = ['chat_id' => $chat, 'message_id' => $messageId, 'caption' => $caption,
                   'parse_mode' => 'HTML'];
        if ($kb !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $kb];
        } else {
            $params['reply_markup'] = ['inline_keyboard' => []];
        }
        if (self::$dry) {
            self::$outbox[] = ['editMessageCaption', $params];
            return;
        }
        self::call('editMessageCaption', $params);
    }

    /** پاسخ سرتاسری را به آخر کار موکول می‌کند تا شعبه‌ها بتوانند خودشان جواب بدهند */
    public static function answer_later(string $callbackId): void
    {
        self::$pendingAnswer = $callbackId;
    }

    public static function answer(string $callbackId, string $text = '', bool $alert = false): void
    {
        /* اجرای دکمه از راه متن (کیبورد پایین) شناسهٔ callback ندارد؛
           درخواست answerCallbackQuery با شناسهٔ خالی خطاست. */
        if ($callbackId === '') {
            return;
        }
        if (self::$pendingAnswer !== null && self::$pendingAnswer === $callbackId) {
            self::$pendingAnswer = null;
        }
        if ($callbackId !== '' && isset(self::$answered[$callbackId])) {
            return;   // تلگرام برای پاسخ دوم خطا می‌دهد
        }
        if ($callbackId !== '') {
            self::$answered[$callbackId] = true;
            if (count(self::$answered) > 200) {
                self::$answered = array_slice(self::$answered, -100, null, true);
            }
        }
        self::call('answerCallbackQuery', [
            'callback_query_id' => $callbackId,
            'text'              => $text,
            'show_alert'        => $alert,
        ]);
    }

    /** ارسال پیام به یک تاپیک داخل گروه (message_thread_id) */
    public static function sendThread(int|string $chat, string $text, int $threadId = 0,
                                      ?array $kb = null): ?int
    {
        $params = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML',
                   'disable_web_page_preview' => true];
        if ($threadId > 0) {
            $params['message_thread_id'] = $threadId;
        }
        $kb = kb_ensure_back(kb_clean($kb));
        if ($kb !== null) {
            $params['reply_markup'] = ['inline_keyboard' => $kb];
        }
        $result = self::call('sendMessage', $params);
        return (int) ($result['result']['message_id'] ?? 0);
    }

    /** کپی یک پیام در چت دیگر (برای فروارد همگانی) */
    public static function copyMessage(int|string $chat, int|string $fromChat, int $messageId): bool
    {
        if (self::$dry) {
            self::$outbox[] = ['copyMessage', ['chat_id' => $chat, 'from_chat_id' => $fromChat,
                'message_id' => $messageId]];
            return true;
        }
        $result = self::call('copyMessage', ['chat_id' => $chat, 'from_chat_id' => $fromChat,
            'message_id' => $messageId]);
        return is_array($result) && (($result['ok'] ?? false) === true);
    }

    /**
     * پیام تازه با کیبورد پایین ربات (ReplyKeyboardMarkup).
     * کیبورد پایین را نمی‌شود به editMessageText چسباند، پس همیشه پیام تازه است.
     */
    public static function sendWithReply(int|string $chat, string $text, array $replyMarkup): ?int
    {
        $params = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML',
                   'disable_web_page_preview' => true, 'reply_markup' => $replyMarkup];
        if (empty($GLOBALS['panel_kb_locked'])) {
            ui_screen_retire($chat);
        }
        $result = self::call('sendMessage', $params);
        return (int) ($result['result']['message_id'] ?? 0);
    }

    /**
     * پیام «rich» — دکمه‌ها داخل خود پیام (Bot API 10.3+, RichBlockButtons).
     * v3.24.0: خروجی شناسهٔ پیام است (۰ یعنی تلگرام قبول نکرد) تا لایهٔ UI
     * بداند کدام پیام را باید «بازنشسته» کند؛ هر مقدار مثبت = موفق.
     */
    public static function rich(int|string $chat, ?int $messageId, array $richMessage,
                                ?array $inlineRows = null): int
    {
        $params = ['chat_id' => $chat, 'rich_message' => $richMessage, 'parse_mode' => 'HTML',
                   'disable_web_page_preview' => true];
        if ($inlineRows !== null) {
            $kb = kb_ensure_back(kb_clean($inlineRows));
            if ($kb !== null) {
                $params['reply_markup'] = ['inline_keyboard' => $kb];
            }
        }
        $first = true;
        if ($messageId !== null && $messageId > 0) {
            $edit = $params;
            $edit['message_id'] = $messageId;
            $result = self::call('editMessageText', $edit);
            if ($result !== null && (($result['ok'] ?? false) === true
                    || str_contains((string) ($result['description'] ?? ''), 'not modified'))) {
                return $messageId;
            }
            $first = false;
        }
        $send = $params;
        unset($send['parse_mode']);
        $result = self::call('sendRichMessage', $send);
        if ($result !== null && (($result['ok'] ?? false) === true)) {
            return (int) ($result['result']['message_id'] ?? 0);
        }
        $description = (string) ($result['description'] ?? '');
        if ($first || $description !== '') {
            log_line('info', 'rich buttons unavailable, falling back', ['why' => $description]);
            if ($description !== '' && (str_contains($description, 'not found')
                    || str_contains($description, 'unknown')
                    || str_contains($description, 'unsupported')
                    || str_contains($description, 'BUTTONS'))) {
                set_put('ui_rich_buttons', '0');   // یک بار بس است؛ دیگر تلاش نمی‌کنیم
            }
        }
        return 0;
    }

    /** سنجاق / لغو سنجاق پیام در چت کاربر */
    public static function pin(int|string $chat, int $messageId, bool $on = true): void
    {
        if (self::$dry) {
            self::$outbox[] = [$on ? 'pinChatMessage' : 'unpinChatMessage',
                ['chat_id' => $chat, 'message_id' => $messageId]];
            return;
        }
        self::call($on ? 'pinChatMessage' : 'unpinChatMessage',
            ['chat_id' => $chat, 'message_id' => $messageId]);
    }

    public static function unpinAll(int|string $chat): void
    {
        if (self::$dry) {
            self::$outbox[] = ['unpinAllChatMessages', ['chat_id' => $chat]];
            return;
        }
        self::call('unpinAllChatMessages', ['chat_id' => $chat]);
    }

    /** اطلاعات یک چت (برای بررسی گروه گزارشات) */
    public static function getChat(int|string $chat): ?array
    {
        if (self::$dry) {
            self::$outbox[] = ['getChat', ['chat_id' => $chat]];
            return self::$chatStub;
        }
        $result = self::call('getChat', ['chat_id' => $chat]);
        $info = $result['result'] ?? null;
        return is_array($info) ? $info : null;
    }

    /** ساخت تاپیک در گروه انجمنی — خروجی: شناسهٔ تاپیک یا 0 */
    public static function createTopic(int|string $chat, string $name): int
    {
        if (self::$dry) {
            self::$outbox[] = ['createForumTopic', ['chat_id' => $chat, 'name' => $name]];
            if (self::$chatStub === null) {
                return 0;
            }
            return ++self::$topicSeq;
        }
        $result = self::call('createForumTopic', ['chat_id' => $chat, 'name' => $name]);
        return (int) ($result['result']['message_thread_id'] ?? 0);
    }

    /**
     * ارسال فایل به چت/تاپیک.
     * در حالت خشک فقط در outbox ثبت می‌شود.
     */
    public static function document(int|string $chat, string $path, string $caption = '',
                                    int $threadId = 0): bool
    {
        if (!is_file($path)) {
            return false;
        }
        if (self::$dry) {
            self::$outbox[] = ['sendDocument', ['chat_id' => $chat, 'path' => $path,
                'caption' => $caption, 'message_thread_id' => $threadId]];
            return true;
        }
        $token = bot_token();
        if ($token === '') {
            return false;
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            log_line('warning', 'sendDocument: cannot read ' . $path);
            return false;
        }
        $name = basename($path);
        $boundary = 'panel' . bin2hex(random_bytes(12));
        $fields = ['chat_id' => (string) $chat, 'caption' => $caption];
        if ($threadId > 0) {
            $fields['message_thread_id'] = (string) $threadId;
        }
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $key . '"' . "\r\n\r\n"
                . $value . "\r\n";
        }
        $body .= '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="document"; filename="' . $name . '"' . "\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . $content . "\r\n"
            . '--' . $boundary . "--\r\n";
        $url = "https://api.telegram.org/bot{$token}/sendDocument";
        $headers = ['Content-Type: multipart/form-data; boundary=' . $boundary];
        [$raw, $error, $status] = http_request('POST', $url, $headers, $body, false, 300);
        if ($raw === null) {
            log_line('warning', 'sendDocument failed: ' . $error);
            return false;
        }
        $json = json_decode($raw, true);
        if (!is_array($json) || ($json['ok'] ?? false) !== true) {
            log_line('warning', 'sendDocument: ' . mb_substr($raw, 0, 200));
            return false;
        }
        return true;
    }

    /**
     * گرفتن فایل از تلگرام (بکاپ ارسالی مالک) و ذخیره در مسیر موقت.
     * خروجی: [مسیر فایل یا '', خطا]
     */
    public static function download(string $fileId, string $destDir = ''): array
    {
        $fileId = trim($fileId);
        if ($fileId === '') {
            return ['', 'شناسهٔ فایل خالی است'];
        }
        if (self::$dry) {
            self::$outbox[] = ['getFile', ['file_id' => $fileId]];
            return ['', 'dry-run'];
        }
        $token = bot_token();
        if ($token === '') {
            return ['', 'توکن ربات تنظیم نشده'];
        }
        $info = self::call('getFile', ['file_id' => $fileId]);
        $remote = (string) ($info['result']['file_path'] ?? '');
        if ($remote === '') {
            return ['', 'مسیر فایل از تلگرام نیامد'];
        }
        [$body, $error, $status] = http_request('GET',
            "https://api.telegram.org/file/bot{$token}/{$remote}", [], null, false, 300);
        if ($body === null || $status !== 200) {
            return ['', 'دانلود فایل انجام نشد: ' . ($error !== '' ? $error : 'HTTP ' . $status)];
        }
        $dir = $destDir !== '' ? rtrim($destDir, '/') : sys_get_temp_dir();
        $path = $dir . '/tg-' . bin2hex(random_bytes(4)) . '-'
            . basename($remote);
        if (@file_put_contents($path, $body) === false) {
            return ['', 'نوشتن فایل روی سرور انجام نشد'];
        }
        @chmod($path, 0600);
        return [$path, ''];
    }

    public static function getUpdates(int $timeout = 30): array
    {
        $result = self::call('getUpdates', [
            'offset'  => self::$updateOffset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query', 'pre_checkout_query'],
        ]);
        return $result['result'] ?? [];
    }

    public static function setOffset(int $offset): void
    {
        self::$updateOffset = $offset;
    }
}

/**
 * درخواست HTTP عمومی: با ext-curl اگر بود، وگرنه با باینری curl.
 * خروجی: [بدنه یا null, متن خطا, کد وضعیت]
 */
function http_request(string $method, string $url, array $headers = [], ?string $body = null,
                      bool $insecure = false, int $timeout = 25): array
{
    /* قلاب تست: درایورهای تست می‌توانند بدون شبکه پاسخ درگاه را شبیه‌سازی کنند */
    if (isset($GLOBALS['panel_http_mock']) && is_callable($GLOBALS['panel_http_mock'])) {
        return (array) call_user_func($GLOBALS['panel_http_mock'], $method, $url, $headers, $body);
    }
    if (function_exists('curl_init')) {
        $options = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($insecure) {
            $options[CURLOPT_SSL_VERIFYPEER] = false;
            $options[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        [$result, $error, $status] = curl_exec_dual_stack($url, $options, $timeout);
        return $result === false ? [null, $error, 0] : [(string) $result, '', $status];
    }
    $binary = curl_binary();
    if ($binary === '') {
        return [null, 'neither ext-curl nor the curl binary is available', 0];
    }
    $tmpBody = null;
    $cmd = escapeshellcmd($binary) . ' -sS --max-time ' . (int) $timeout
        . ' -X ' . escapeshellarg(strtoupper($method))
        . ' -w ' . escapeshellarg('\n%{http_code}');
    if ($insecure) {
        $cmd .= ' -k';
    }
    foreach ($headers as $header) {
        $cmd .= ' -H ' . escapeshellarg($header);
    }
    if ($body !== null) {
        $tmpBody = tempnam(sys_get_temp_dir(), 'panel-body-');
        file_put_contents($tmpBody, $body);
        $cmd .= ' --data-binary ' . escapeshellarg('@' . $tmpBody);
    }
    $cmd .= ' ' . escapeshellarg($url) . ' 2>&1';
    $raw = shell_exec($cmd);
    if ($tmpBody !== null) {
        @unlink($tmpBody);
    }
    if ($raw === null || $raw === '') {
        return [null, 'curl binary returned nothing', 0];
    }
    $split = strrpos(rtrim($raw, "\n"), "\n");
    if ($split === false) {
        return [$raw, '', 0];
    }
    $payload = substr($raw, 0, $split);
    $status = (int) trim(substr($raw, $split + 1));
    return [$payload, '', $status];
}

/**
 * ساخت دکمه. رنگ دکمه‌ها (style) همان قالب Bot API است که نسخهٔ پایتون هم
 * استفاده می‌کند؛ اگر تلگرام پشتیبانی نکند خودش نادیده می‌گیرد.
 */
/**
 * رنگ‌های دکمه‌های غیر از منوی اصلی — هر دکمه رنگ خودش را دارد
 * (ثابت است تا هر بار باز شدن صفحه، رنگ‌ها نپرند).
 */
function auto_style(string $seed): string
{
    /* از v3.20.0 رنگ‌ها ثابت و معنایی‌اند: آبی پیش‌فرض، قرمز فقط برای
       خرید/حذف/تعلیق/لغو. رنگ دیگر با هشِ نام دکمه نمی‌پرد. */
    return function_exists('ui_style_for') ? ui_style_for($seed) : 'primary';
}

function btn(string $text, ?string $data = null, ?string $url = null, string $style = 'auto'): array
{
    if ($style === 'auto') {
        $style = function_exists('ui_style_for')
            ? ui_style_for($text, (string) $data, 'auto') : 'primary';
    } else {
        /* رنگ دستی هم از فیلتر می‌گذرد تا رنگ‌ها یک‌دست بمانند
           (سبز فقط برای تأییدهای ✅، بقیه آبی/قرمز معنایی). */
        $style = function_exists('ui_style_for')
            ? ui_style_for($text, (string) $data, $style) : $style;
    }
    $button = ['text' => $text];
    if ($data !== null) {
        $button['callback_data'] = $data;
    }
    if ($url !== null) {
        $button['url'] = $url;
    }
    if ($style !== '') {
        $button['style'] = $style;
    }
    return $button;
}

/**
 * دکمهٔ کپی واقعی — با فیلد copy_text تلگرام همان لحظهٔ زدن دکمه، مقدار
 * داخل کلیپ‌بورد گوشی می‌نشیند؛ لازم نیست کاربر روی عدد بزند.
 */
function copy_btn(string $text, string $value, string $style = 'success'): array
{
    $button = ['text' => $text, 'copy_text' => ['text' => $value]];
    if ($style !== '') {
        $button['style'] = $style;
    }
    return $button;
}

/** @param array<int, array<int, array>> $rows */
function kb(array $rows): array
{
    return kb_clean($rows);
}

/**
 * هر صفحه‌ای که دکمه دارد، حتماً یک دکمهٔ «بازگشت» هم دارد.
 * مقصد: اگر صفحه مدیریتی باشد «مدیریت»، وگرنه «منوی اصلی».
 * @param array<int, array<int, array>>|null $rows
 */
/* ── تاریخچهٔ صفحه‌ها: دکمهٔ «بازگشت» یک‌مرحله برمی‌گردد ───────────────── */

function nav_scope(string $data): string
{
    return str_starts_with($data, 'ad:') ? 'ad' : 'user';
}

/**
 * callbackهایی که یک «کار» انجام می‌دهند، نه یک «صفحه» را نشان می‌دهند.
 * این‌ها هرگز در تاریخچهٔ بازگشت ذخیره نمی‌شوند؛ وگرنه دکمهٔ بازگشت همان کار را
 * دوباره اجرا می‌کند (مثلاً فاکتور پرداختِ منقضی یا ساخت سفارش تست).
 */
function nav_is_action(string $data): bool
{
    if ($data === '') {
        return false;
    }
    foreach (['inv:', 'pay:', 'trial:go:', 'buy:go:', 'buyu:go:', 'uname:', 'fj:',
                 'wallet:top:', 'cancel'] as $prefix) {
        if ($data === $prefix || str_starts_with($data, $prefix)) {
            return true;
        }
    }
    return false;
}

/** بخشِ هر صفحه: «بازگشت» فقط داخل همان بخش حرکت می‌کند */
function nav_section(string $data): string
{
    if ($data === '' || $data === 'home' || $data === 'nav:back') {
        return 'main';
    }
    $head = explode(':', $data, 2)[0];
    switch ($head) {
        case 'menu':
            $sub = explode(':', $data, 3)[1] ?? '';
            return in_array($sub, ['buy', 'trial', 'panels', 'wallet'], true) ? $sub : 'other';
        case 'buy':
        case 'buyu':
        case 'cats':
        case 'cat':
        case 'prod':
        case 'products':
        case 'psearch':
            return 'buy';
        case 'trial':
            return 'trial';
        case 'panels':
        case 'panel':
        case 'pn':
        case 'slots':
            return 'panels';
        case 'wallet':
        case 'orders':
        case 'track':
        case 'ref':
            return 'wallet';
        case 'kyc':
            return 'kyc';
        case 'help':
        case 'support':
            return 'help';
        case 'ad':
            return 'ad';
    }
    return 'other';
}

/** صفحهٔ خانهٔ همان بخش (یک قدم بالاتر از صفحهٔ جاری) */
function nav_section_home(string $data): string
{
    switch (nav_section($data)) {
        case 'buy':
            return 'menu:buy';
        case 'trial':
            return 'menu:trial';
        case 'panels':
            return 'menu:panels';
        case 'wallet':
            return 'menu:wallet';
        case 'kyc':
            return 'kyc:home';
        case 'help':
            return 'help:home';
        case 'ad':
            return 'ad:home';
        default:
            return 'home';
    }
}

/** صفحهٔ جاری (آخرین صفحهٔ پشته) بدون برداشتن چیزی از تاریخچه */
function nav_current(int $uid, string $scope = 'user'): string
{
    $stack = nav_get($uid, $scope);
    return $stack === [] ? '' : (string) end($stack);
}

/**
 * مقصد دکمهٔ «بازگشت» — یک‌جا و قابل تست.
 *
 * قواعد:
 *  ۱) از صفحه‌های «کار» (فاکتور، درگاه، ساخت سفارش) رد می‌شود؛ بازگشت نباید
 *     آن‌ها را دوباره اجرا کند.
 *  ۲) اگر صفحهٔ قبلی از بخش دیگری باشد (مثلاً کاربر قبلاً «تست پنل» رفته و
 *     حالا در «خرید پنل» است) به آن بخش نمی‌پرد؛ یک قدم بالاتر در بخشِ جاری
 *     می‌رود، و اگر خودش خانهٔ بخش بود، به منوی اصلی.
 *  ۳) در پنل مدیریت (scope=ad) رفتار قبلی حفظ می‌شود.
 *
 * خروجی: callback مقصد، یا رشتهٔ خالی یعنی «تاریخچه تمام شد».
 */
function nav_back_target(int $uid, string $scope = 'user'): string
{
    $current = nav_current($uid, $scope);
    $prev = nav_back($uid, $scope);
    $guard = 0;
    while ($prev !== '' && nav_is_action($prev) && $guard++ < 12) {
        $prev = nav_back($uid, $scope);
    }
    /* v3.23.2 — «بازگشت»ِ بی‌اثر حذف شد: اگر مقصد همان صفحه‌ای است که الان
       روی نمایشگر است، یک قدم دیگر عقب برو (قبلاً یک لمس هدر می‌رفت). */
    while ($prev !== '' && $prev === $current && $guard++ < 24) {
        $prev = nav_back($uid, $scope);
    }
    if ($scope !== 'ad' && $prev !== '' && nav_section($prev) !== nav_section($current)) {
        $sectionHome = nav_section_home($current);
        $prev = ($sectionHome === '' || $sectionHome === $current) ? 'home' : $sectionHome;
    }
    return $prev;
}

/** تاریخچهٔ هر بخش جداست: خرید/پنل‌ها یک تاریخچه، پنل مدیریت تاریخچهٔ خودش */
function nav_state(int $uid): array
{
    $out = ['user' => [], 'ad' => []];
    if ($uid <= 0) {
        return $out;
    }
    $row = DB::one('SELECT data FROM nav_stack WHERE uid=?', [$uid]);
    $raw = $row === null ? [] : (json_decode((string) $row['data'], true) ?: []);
    if (!is_array($raw)) {
        return $out;
    }
    if (isset($raw['user']) || isset($raw['ad'])) {
        $out['user'] = array_values(array_filter((array) ($raw['user'] ?? []), 'is_string'));
        $out['ad'] = array_values(array_filter((array) ($raw['ad'] ?? []), 'is_string'));
        return $out;
    }
    /* ردیف‌های نسخهٔ قبل یک آرایهٔ ساده بودند */
    $out['user'] = array_values(array_filter($raw, 'is_string'));
    return $out;
}

function nav_save(int $uid, array $state): void
{
    if ($uid <= 0) {
        return;
    }
    $clean = [
        'user' => array_slice(array_values(array_filter((array) ($state['user'] ?? []), 'is_string')), -25),
        'ad'   => array_slice(array_values(array_filter((array) ($state['ad'] ?? []), 'is_string')), -25),
    ];
    DB::exec('INSERT INTO nav_stack(uid, data, updated_at) VALUES(?,?,?) '
        . 'ON CONFLICT(uid) DO UPDATE SET data=excluded.data, updated_at=excluded.updated_at',
        [$uid, json_encode($clean, JSON_UNESCAPED_UNICODE), now_ts()]);
}

function nav_get(int $uid, string $scope = 'user'): array
{
    $state = nav_state($uid);
    return $state[$scope] ?? [];
}

function nav_set(int $uid, array $stack, string $scope = 'user'): void
{
    if ($uid <= 0) {
        return;
    }
    $state = nav_state($uid);
    $state[$scope] = $stack;
    nav_save($uid, $state);
}

function nav_push(int $uid, string $data): void
{
    if ($uid <= 0 || $data === '') {
        return;
    }
    foreach (['nav:', 'wiz:', 'wizrole:', 'cancel'] as $skip) {
        if (str_starts_with($data, $skip) || $data === $skip) {
            return;
        }
    }
    /* «کار»ها صفحه نیستند: بازگشت نباید فاکتور/پرداخت/ساخت سفارش را دوباره اجرا کند */
    if (nav_is_action($data)) {
        return;
    }
    $scope = nav_scope($data);
    if (($scope === 'user' && $data === 'home') || ($scope === 'ad' && $data === 'ad:home')) {
        /* صفحهٔ اول همان بخش، تاریخچهٔ خودش را صفر می‌کند و خودش نقطهٔ شروع می‌شود */
        nav_set($uid, [$data], $scope);
        return;
    }
    $stack = nav_get($uid, $scope);
    /* اگر مقصد از قبل در تاریخچه هست، به همان نقطه برمی‌گردیم؛
       وگرنه دکمه‌های «بازگشت» قدیمی باعث رفت‌وبرگشت بین دو صفحه می‌شوند */
    $pos = array_search($data, $stack, true);
    if ($pos !== false) {
        $stack = array_slice($stack, 0, (int) $pos + 1);
        nav_set($uid, $stack, $scope);
        return;
    }
    if ($stack !== [] && end($stack) === $data) {
        return;
    }
    $stack[] = $data;
    nav_set($uid, $stack, $scope);
}

/** یک صفحه عقب در همان بخش؛ خروجی: دادهٔ صفحهٔ قبلی یا رشتهٔ خالی */
function nav_back(int $uid, string $scope = 'user'): string
{
    $stack = nav_get($uid, $scope);
    if ($stack === []) {
        return '';
    }
    array_pop($stack);
    $prev = $stack === [] ? '' : (string) end($stack);
    nav_set($uid, $stack, $scope);
    return $prev;
}

function kb_ensure_back(?array $rows): ?array
{
    if ($rows === null || $rows === []) {
        return $rows;
    }
    $isAdmin = false;
    $isRoot = false;
    $hasBack = false;
    if (!empty($GLOBALS['panel_console_root'])) {
        /* خانهٔ پنل مدیریت: «بازگشت» یعنی صفحهٔ اول ربات */
        $rows[] = [btn('🏠 بازگشت به صفحهٔ اصلی', 'home', null, UI_RED)];
        return $rows;
    }
    if (!empty($GLOBALS['panel_kb_locked'])) {
        return $rows;   // مرحلهٔ فرم: فقط «❌ انصراف»، نه بازگشت اضافه
    }
    $menuCount = 0;
    foreach ($rows as $row) {
        foreach ($row as $button) {
            $data = (string) ($button['callback_data'] ?? '');
            $text = (string) ($button['text'] ?? '');
            if (str_starts_with($data, 'menu:')) {
                $menuCount++;
            }
            if (str_starts_with($data, 'ad:')) {
                $isAdmin = true;
            }
            if ($data === 'nav:back' || str_starts_with($data, 'nav:back:')
                || str_starts_with($data, 'inv:back:')) {
                /* Mirza's payment selector has exactly one «بستن لیست» action;
                   its invoice-back callback is already the intended way out. */
                $hasBack = true;
            }
            if (preg_match('/^[«↩🔙]/u', $text) === 1) {
                $hasBack = true;   // این صفحه خودش دکمهٔ بازگشت دارد
            }
        }
    }
    if ($menuCount >= 5) {
        return $rows;   // منوی اصلی صفحهٔ اول است و دکمهٔ «⚙️ پنل مدیریت» باید همان بماند
    }
    /* بخش از روی دکمه‌های همین صفحه تعیین می‌شود؛ دکمهٔ «⚙️ پنل مدیریت»
       (ad:home) در صفحهٔ کاربران نادیده گرفته می‌شود تا بازگشت از صفحهٔ
       خرید به پنل مدیریت نپرد و بازگشتِ صفحهٔ مدیریت هم داخل بخش کاربر
       نیفتد. */
    $scope = kb_page_scope($rows);
    $backData = $scope === 'ad' ? 'nav:back:ad' : 'nav:back';

    /* صفحه‌هایی که «بازگشت» را خودشان داخل پیام گذاشته‌اند (مثل نقش‌های ربکا)
       دست‌نخورده می‌مانند تا هیچ دکمه‌ای حذف نشود. */
    if (!empty($GLOBALS['kb_keep_back'])) {
        return $rows;
    }

    /* پنل مدیریت: پایین هر صفحه دقیقاً یک ردیف بازگشت با دو دکمه —
       یکی مستقیم به خانهٔ پنل مدیریت، یکی دقیقاً یک قدم عقب.
       دکمه‌های بازگشتِ خودِ صفحه (ad:home / nav:back / 🔙 / « ) جمع می‌شوند
       تا صفحه سه‌چهار دکمهٔ بازگشت هم‌زمان نداشته باشد. */
    if ($scope === 'ad' && empty($GLOBALS['panel_kb_locked'])) {
        $kept = [];
        foreach ($rows as $row) {
            $cleanRow = [];
            foreach ($row as $button) {
                $data = (string) ($button['callback_data'] ?? '');
                $label = trim((string) ($button['text'] ?? ''));
                $isBack = in_array($data, ['ad:home', 'nav:back', 'nav:back:ad', 'ad:root'], true)
                    || preg_match('/^[«↩🔙]/u', $label) === 1;
                if ($isBack) {
                    continue;
                }
                $cleanRow[] = $button;
            }
            if ($cleanRow !== []) {
                $kept[] = $cleanRow;
            }
        }
        /* v3.23.2 — «بازگشت» و «منوی مدیریت» از داخل متن برداشته شدند و به
           کیبورد پایین رفتند (خواستهٔ مالک: دکمه‌های ناوبری توی متن نباشند).
           صفحه‌های داخل پنل مدیریت فقط دکمه‌های کارِ خودشان را دارند. */
        return $kept;
    }

    /* هر دکمه‌ای که به «خانه» می‌رفت، حالا فقط یک قدم عقب می‌رود */
    foreach ($rows as $rowIndex => $row) {
        foreach ($row as $buttonIndex => $button) {
            $data = (string) ($button['callback_data'] ?? '');
            if ($scope === 'ad' && $data === 'ad:home') {
                $rows[$rowIndex][$buttonIndex]['callback_data'] = $backData;
                $hasBack = true;
            }
            if ($scope === 'user' && $data === 'home') {
                $rows[$rowIndex][$buttonIndex]['callback_data'] = $backData;
                $hasBack = true;
            }
        }
    }
    if (!$hasBack) {
        $rows[] = [btn('🔙 بازگشت', $backData, null, 'danger')];
    }
    return $rows;
}


/**
 * بخشِ یک صفحه (کاربر یا پنل مدیریت) از روی دکمه‌های خودش.
 *
 * اشکال قبلی: بخش از متغیر سراسریِ آخرین کال‌بک خوانده می‌شد؛ اگر آخرین
 * کال‌بک کاربر مربوط به بخش دیگری بود، دکمهٔ «بازگشت» صفحهٔ مدیریت به
 * پشتهٔ کاربر وصل می‌شد و کاربر از کارت یک کاربر، داخل «بخش پرداخت»
 * می‌افتاد. تنها دکمهٔ «⚙️ پنل مدیریت» (ad:home) در صفحهٔ کاربران حساب
 * نمی‌شود؛ هر دکمهٔ ad: دیگری یعنی صفحه، صفحهٔ مدیریت است.
 */
function kb_page_scope(array $rows): string
{
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach ($row as $button) {
            if (!is_array($button)) {
                continue;
            }
            $data = (string) ($button['callback_data'] ?? '');
            if (str_starts_with($data, 'ad:') && $data !== 'ad:home') {
                return 'ad';
            }
        }
    }
    $scope = (string) ($GLOBALS['panel_nav_scope'] ?? '');
    return $scope === 'ad' ? 'ad' : 'user';
}

/**
 * استانداردسازی همهٔ دکمه‌های بازگشت در سرتاسر ربات.
 * قانون: متن دکمه فقط «🔙 بازگشت» است و کارش رفتن به یک قدم قبل
 * (پشتهٔ ناوبری) — نه پرش به یک بخش نامربوط.
 * دکمه‌های «لغو» و «انصراف» دکمهٔ بازگشت نیستند و دست نمی‌خورند.
 */
function kb_back_normalize(array $button): array
{
    $text = trim((string) ($button['text'] ?? ''));
    if ($text === '') {
        return $button;
    }
    $data = (string) ($button['callback_data'] ?? '');
    /* بخش همان بخشِ صفحه‌ای است که این دکمه روی آن نشسته (kb_clean آن را
       یک بار برای کل صفحه حساب می‌کند) */
    $scope = (string) ($GLOBALS['kb_clean_scope'] ?? '');
    if ($scope === '') {
        $scope = (string) ($GLOBALS['panel_nav_scope'] ?? '');
    }
    if ($scope === '') {
        $scope = str_starts_with($data, 'ad:') ? 'ad' : 'user';
    }
    $backData = $scope === 'ad' ? 'nav:back:ad' : 'nav:back';
    /* انصراف/لغو: متن تمیز می‌شود ولی کارکردش همان لغو مرحله است */
    if (preg_match('/لغو|انصراف/u', $text) === 1
            && preg_match('/^[«↩🔙❌]/u', $text) === 1 && !str_contains($text, 'بازگشت')) {
        $button['text'] = '❌ ' . preg_replace('/^[«↩🔙❌\s]+/u', '', $text);
        return $button;
    }
    /* هر دکمه‌ای که با « شروع می‌شود، دکمهٔ بازگشت است */
    if (preg_match('/^[«↩]/u', $text) === 1) {
        $button['text'] = '🔙 بازگشت';
        $button['callback_data'] = $backData;
        return $button;
    }
    /* دکمه‌های بازگشتِ استاندارد همیشه به پشته وصل می‌شوند (به‌جز KYC که
       مسیر داخلی خودش را دارد) */
    if (preg_match('/^🔙/u', $text) === 1 && !str_starts_with($data, 'kyc:')) {
        $button['text'] = '🔙 بازگشت';
        if (!str_starts_with($data, 'nav:back')) {
            $button['callback_data'] = $backData;
        }
        return $button;
    }
    return $button;
}

function kb_clean(?array $rows): ?array
{
    if ($rows === null) {
        return null;
    }
    $seen = [];
    $out = [];
    /* بخش صفحه یک بار برای همهٔ دکمه‌های همین صفحه حساب می‌شود */
    $GLOBALS['kb_clean_scope'] = kb_page_scope($rows);
    foreach ($rows as $row) {
        $cleanRow = [];
        foreach ($row as $button) {
            $key = (string) ($button['callback_data'] ?? '') . '|' . (string) ($button['url'] ?? '')
                . '|' . (string) ($button['copy_text']['text'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            /* هر دکمه باید رنگ داشته باشد؛ بی‌رنگ یعنی «شیشه‌ای» و کاربر
               دکمه را به‌عنوان دکمه نمی‌بیند. رنگ‌های خود ادمین حفظ می‌شود. */
            if (!isset($button['style']) || (string) $button['style'] === '') {
                $button['style'] = 'primary';
            }
            $button = kb_back_normalize($button);
            $cleanRow[] = $button;
        }
        if ($cleanRow) {
            $out[] = $cleanRow;
        }
    }
    return $out;
}

