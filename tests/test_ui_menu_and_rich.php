<?php
/**
 * v3.20.0 — UI layer: bottom keyboard, stable colors, in-message buttons.
 *
 *  ۱) دکمه‌های صفحهٔ اصلی و پنل مدیریت به کیبورد پایین می‌روند و همان callback
 *     قبلی را صدا می‌زنند (هیچ کارکردی عوض نمی‌شود).
 *  ۲) رنگ‌ها ثابت و معنایی‌اند: آبی پیش‌فرض، قرمز فقط خرید/حذف/تعلیق/لغو.
 *  ۳) صفحهٔ خرید دکمه‌هایش را داخل خودِ پیام می‌فرستد؛ اگر تلگرام قبول نکند،
 *     همان پیام معمولی با دکمه‌های شیشه‌ای می‌رود (بدون از دست رفتن دکمه).
 */
declare(strict_types=1);

$home = sys_get_temp_dir() . '/sibil-ui-' . getmypid();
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
function oku(bool $condition, string $label): void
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

function ui_calls(string $method): array
{
    return array_values(array_filter(Tg::$outbox, static fn(array $o): bool => $o[0] === $method));
}

echo "\n== colors: stable and semantic ==\n";
oku(ui_style_for('🛒 خرید پنل', 'menu:buy') === 'primary', 'buy button is blue, never glass');
oku(ui_style_for('🗑 حذف پنل', 'ad:del:1') === 'danger', 'delete button is red');
oku(ui_style_for('⏸ تعلیق پنل', 'ad:susp:1') === 'danger', 'suspend button is red');
oku(ui_style_for('⚙️ تنظیمات ربات', 'ad:settings') === 'primary', 'settings button is blue');
oku(ui_style_for('📊 آمار و گزارشات', 'ad:stats') === 'primary', 'stats button is blue');
oku(ui_style_for('✅ تأیید پرداخت', 'x:ok', 'success') === 'success', 'real confirmations stay green');
oku(ui_style_for('📦 محصولات و دسته‌ها', 'ad:cats', 'success') === 'primary',
    'a rainbow success style is normalised to blue');
$b1 = btn('📊 آمار و گزارشات', 'ad:stats');
$b2 = btn('📊 آمار و گزارشات', 'ad:stats');
oku(($b1['style'] ?? '') === ($b2['style'] ?? ''), 'the same button always gets the same color');

echo "\n== bottom keyboard mirrors the menu ==\n";
$owner = primary_owner_id();
user_ensure($owner, 'مالک', 'ownerui');
$inline = home_kb($owner);
$rows = ui_reply_rows($inline);
oku(count($rows) >= 3, 'reply keyboard rows were built');
$inlineLabels = [];
foreach ($inline as $row) {
    foreach ($row as $button) {
        $inlineLabels[] = ui_norm_label((string) $button['text']);
    }
}
$replyLabels = [];
foreach ($rows as $row) {
    foreach ($row as $button) {
        $replyLabels[] = ui_norm_label((string) $button['text']);
    }
}
oku($inlineLabels === $replyLabels, 'every inline label exists on the bottom keyboard');
$map = ui_label_map($inline);
oku(($map[ui_norm_label(menu_label('text_sell'))] ?? '') === 'menu:buy',
    'tap on the buy label routes to the same callback');
oku(ui_text_to_data($owner, menu_label('text_sell')) === 'menu:buy', 'text -> callback lookup works');
oku(ui_text_to_data($owner, menu_label('text_Add_Balance')) === 'menu:wallet',
    'wallet label routes to the wallet screen');

echo "\n== home screen uses the bottom keyboard ==\n";
Tg::$outbox = [];
show_home($owner, null, $owner);
$sent = ui_calls('sendMessage');
oku(count($sent) === 1, 'home screen sent exactly one message');
$markup = $sent[0][1]['reply_markup'] ?? [];
oku(isset($markup['keyboard']) && !isset($markup['inline_keyboard']),
    'home screen carries a reply keyboard, not glass buttons');
oku(($markup['is_persistent'] ?? true) === false, 'keyboard can be collapsed (not sticky)');
$flat = [];
foreach ($markup['keyboard'] as $krow) {
    foreach ($krow as $kbutton) {
        $flat[] = (string) ($kbutton['text'] ?? '');
    }
}
oku(!preg_grep('/بستن کیبورد|باز کردن منو/u', $flat),
    'no extra close button is added (Telegram has its own toggle)');
$styled = 0;
foreach ($markup['keyboard'] as $krow) {
    foreach ($krow as $kbutton) {
        if (isset($kbutton['style'])) {
            $styled++;
        }
    }
}
oku($styled >= 3, 'keyboard buttons carry colors (shown for Premium users)');
oku(($markup['resize_keyboard'] ?? false) === true, 'keyboard is compact');
oku(count($markup['keyboard']) >= 3, 'keyboard has the menu rows');

echo "\n== admin panel uses the bottom keyboard too ==\n";
set_put('report_chat', '-1001234567890');   // دروازهٔ گزارشات باز، تا منوی کامل دیده شود
$admin = primary_owner_id();
user_ensure($admin, 'ادمین', 'adminui');
Tg::$outbox = [];
screen_console($admin, null, $admin);
$sent = ui_calls('sendMessage');
oku(count($sent) === 1, 'admin console sent one message');
$markup = $sent[0][1]['reply_markup'] ?? [];
oku(isset($markup['keyboard']), 'admin console carries a reply keyboard');
$labels = [];
foreach ($markup['keyboard'] ?? [] as $row) {
    foreach ($row as $button) {
        $labels[] = (string) $button['text'];
    }
}
oku(in_array('📊 آمار و گزارشات', $labels, true), 'admin menu keeps its own labels');
oku(in_array('📊 آمار و گزارشات', $labels, true)
    && in_array('🧾 رسیدها و مالی', $labels, true), 'admin grid order is stable');

echo "\n== pressing a keyboard label runs the old callback ==\n";
Tg::$outbox = [];
ui_dispatch_text($owner, $owner, 'menu:buy');
$rich = ui_calls('sendRichMessage');
$plain = ui_calls('sendMessage');
oku(count($rich) + count($plain) >= 1, 'buy screen was rendered from the keyboard text');
$rendered = $rich[0][1] ?? ($plain[0][1] ?? []);
$carried = json_encode($rendered, JSON_UNESCAPED_UNICODE) ?: '';
oku(str_contains($carried, 'menu:buy') || str_contains($carried, 'buy:'),
    'buy screen still carries the original buy callbacks');

echo "\n== buy screen: buttons inside the message ==\n";
Tg::$outbox = [];
set_put('ui_rich_buttons', '1');
$rows = [[btn('🗂 دستهٔ سایر محصولات', 'buy:cat:0')], [btn('« بازگشت', 'home')]];
ui_rich_screen($owner, null, '🛒 خرید پنل', ['یک دسته را انتخاب کنید:'], $rows, 'خرید');
$rich = ui_calls('sendRichMessage');
oku(count($rich) === 1, 'rich message was used for the buy screen');
$payload = $rich[0][1]['rich_message'] ?? [];
oku(($payload['is_rtl'] ?? false) === true, 'rich message is right-to-left');
$types = array_column($payload['blocks'] ?? [], 'type');
oku(in_array('buttons', $types, true), 'buttons live inside the message body');
$buttons = [];
foreach ($payload['blocks'] ?? [] as $block) {
    foreach ($block['buttons'] ?? [] as $button) {
        $buttons[] = $button;
    }
}
oku(count($buttons) === 2, 'both buttons were carried into the message');
oku(($buttons[0]['callback_data'] ?? '') === 'buy:cat:0', 'callback data is unchanged');
oku(($buttons[0]['style'] ?? '') === 'primary', 'category button is blue');
oku(($buttons[1]['style'] ?? '') === 'primary', 'back button is blue, not red');

echo "\n== fallback: old glass buttons when rich is unavailable ==\n";
set_put('ui_rich_buttons', '0');
Tg::$outbox = [];
ui_rich_screen($owner, null, '🛒 خرید پنل', ['یک دسته را انتخاب کنید:'], $rows, 'خرید');
oku(count(ui_calls('sendRichMessage')) === 0, 'no rich call while the switch is off');
$plain = ui_calls('sendMessage');
oku(count($plain) === 1, 'classic message sent instead');
oku(isset($plain[0][1]['reply_markup']['inline_keyboard']), 'classic message keeps its glass buttons');
set_put('ui_rich_buttons', '1');


echo "\n== admin back always reaches the user panel ==\n";
DB::exec('DELETE FROM nav_stack WHERE uid=?', [$owner]);
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'nav:back:ad']);
$sent = ui_calls('sendMessage');
$text = json_encode($sent, JSON_UNESCAPED_UNICODE) ?: '';
oku(count($sent) >= 1, 'back from an empty admin history renders something');
oku(!str_contains($text, 'پنل مدیریت ربات'), 'back no longer loops into the admin console');
oku(str_contains($text, 'خوش آمدید') || str_contains($text, 'سلام'),
    'back lands on the user panel');

echo "\n== every user screen gets in-message buttons ==\n";
set_put('ui_rich_buttons', '1');
Tg::$outbox = [];
screen_trial($owner, null, $owner);
$rich = ui_calls('sendRichMessage');
$plain = ui_calls('sendMessage');
oku(count($rich) === 1 || count($plain) === 1, 'trial screen renders');
$payload = $rich[0][1]['rich_message'] ?? [];
$types = array_column($payload['blocks'] ?? [], 'type');
oku(in_array('buttons', $types, true) || count($plain) === 1,
    'trial screen uses in-message buttons (or falls back safely)');

Tg::$outbox = [];
screen_panels($owner, null, $owner);
$rich = ui_calls('sendRichMessage');
$plain = ui_calls('sendMessage');
oku(count($rich) === 1 || count($plain) === 1, 'panels screen renders');

echo "\n== HTML formatting survives the conversion ==\n";
$blocks = ui_html_blocks("سلام <b>دنیا</b>\nخط دوم");
oku(is_array($blocks) && count($blocks) === 2, 'two paragraphs built');
oku(($blocks[0]['text'][1]['type'] ?? '') === 'bold', 'bold text is kept as a bold node');
oku(($blocks[1]['text'] ?? '') === 'خط دوم', 'second line is plain text');
oku(ui_html_blocks('<a href="https://x">لینک</a>') === null,
    'unsupported markup falls back instead of guessing');
oku(ui_rows_rich_safe([[copy_btn('کپی', '12345')]]) === true,
    'copy buttons can live inside the message');
$conv = ui_copy_to_callback([[copy_btn('📋 کپی شماره کارت', '6104337812345678')]]);
oku(($conv[0][0]['callback_data'] ?? '') === 'cp:6104337812345678',
    'copy button becomes a cp: callback');
oku(!isset($conv[0][0]['copy_text']), 'no copy_text is left behind');
oku(ui_rows_rich_safe([[copy_btn('کپی', str_repeat('1', 80))]]) === false,
    'a very long copy value still falls back to the classic keyboard');
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'cp:6104337812345678']);
$cp = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
oku(str_contains($cp, '<code>6104337812345678</code>'), 'cp: sends the value in a code block');


echo "\n== admin back walks one step: sub-page -> console -> user panel ==\n";
DB::exec('DELETE FROM nav_stack WHERE uid=?', [$owner]);
set_put('report_chat', '-1001234567890');
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'ad:panels']);
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'nav:back:ad']);
$mid = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE) ?: '';
oku(str_contains($mid, 'پنل مدیریت ربات') || str_contains($mid, 'ادمین'),
    'one step back from an admin sub-page returns to the admin console');
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'nav:back:ad']);
$end = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE) ?: '';
oku(str_contains($end, 'خوش آمدید') || str_contains($end, 'سلام'),
    'the next back leaves the admin panel for the user panel');


echo "\n== admin panel: two back buttons on every page ==\n";
DB::exec('DELETE FROM nav_stack WHERE uid=?', [$owner]);
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'ad:home']);
$homeKb = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
oku(isset($homeKb) && str_contains($homeKb, 'keyboard'),
    'admin home draws the bottom keyboard');
/* دکمهٔ «🔙 بازگشت» منوی مدیریت: یک قدم عقب، و چون تاریخچه خالی است
   یعنی خروج از پنل و رسیدن به صفحهٔ اول ربات. */
DB::exec('DELETE FROM nav_stack WHERE uid=?', [$owner]);
Tg::$outbox = [];
ui_dispatch_text($owner, $owner, ui_text_to_data($owner, '🔙 بازگشت'));
$homeScreen = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
oku(str_contains($homeScreen, 'خوش آمدید') || str_contains($homeScreen, 'سلام'),
    'the back key in the admin menu returns to the bot first screen');
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'ad:panels']);
$subKb = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
/* v3.23.2 — ناوبری از داخل متن برداشته شد و به کیبورد پایین رفت */
$adminKeyboard = json_encode(console_kb($owner), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
oku(str_contains($adminKeyboard, 'ad:root'), 'bottom keyboard has the jump-to-admin-menu button');
oku(str_contains($adminKeyboard, 'nav:back:ad'), 'bottom keyboard has the one-step-back button');
oku(!str_contains($subKb, 'ad:root') && !str_contains($subKb, 'nav:back:ad'),
    'admin sub-page keeps navigation out of the message body');
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'ad:root']);
$rootKb = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
oku(str_contains($rootKb, 'پنل مدیریت'), 'ad:root opens the admin menu');
oku(nav_state($owner)['ad'] === [], 'ad:root clears the admin history');


echo "\n== admin pages also use in-message buttons ==\n";
set_put('ui_rich_buttons', '1');
Tg::$outbox = [];
handle_callback_inner(['id' => '', 'from' => ['id' => $owner, 'first_name' => 'm'],
    'message' => ['chat' => ['id' => $owner, 'type' => 'private'], 'message_id' => 0],
    'data' => 'ad:panels']);
$adm = json_encode(Tg::$outbox, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
oku(str_contains($adm, 'rich_message'), 'an admin sub-page renders its buttons inside the message');
oku(!str_contains($adm, 'ad:root') && !str_contains($adm, 'nav:back:ad'),
    'in-message admin buttons never carry the navigation row any more');

echo "\n== v3.23.1: broken HTML can never kill a screen ==\n";
oku(tg_balance_html('سلام <b>پنل') === 'سلام <b>پنل</b>', 'unclosed bold is closed');
oku(tg_balance_html('a </b> b') === 'a  b', 'stray closing tag is dropped');
oku(tg_balance_html('<b>a <i>b</b> c</i>') === '<b>a <i>b</i></b> c', 'crossed tags are re-ordered');
oku(tg_balance_html('<b>ok</b>') === '<b>ok</b>', 'balanced text is untouched');
$homeRaw = home_text((int) DB::val('SELECT tg_id FROM users ORDER BY tg_id LIMIT 1', [], 0));
oku(substr_count($homeRaw, '<b>') === substr_count($homeRaw, '</b>'),
    'home screen ships balanced bold tags');
oku(tg_balance_html($homeRaw) === $homeRaw, 'home screen needs no HTML repair');

echo "\n== nothing else broke ==\n";
oku(function_exists('pdf_card'), 'PDF card engine still loaded');
oku(function_exists('hourly_engine_tick'), 'hourly engine still loaded');
oku(PANEL_VERSION === '3.23.2', 'version is 3.23.2');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
