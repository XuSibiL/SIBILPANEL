<?php
/**
 * Regressions for 3.19.0 — «بازگشت» نباید بین بخش‌ها بپرد و نباید کار را تکرار کند.
 *
 * گزارش کاربر: در «🛒 خرید پنل» دکمهٔ بازگشت را زد، ناگهان رفت به «🧪 تست پنل»؛
 * و بی‌آنکه پرداختی کند پیام «⌛️ مهلت پرداخت تمام شد» دید.
 *
 * ریشه: پشتهٔ ناوبری همهٔ callback‌ها را ذخیره می‌کرد (حتی inv:gw / trial:go) و
 * بازگشت همان callback را دوباره اجرا می‌کرد.
 */
declare(strict_types=1);

$home = sys_get_temp_dir() . '/sibil-navback-' . getmypid();
@mkdir($home, 0775, true);
file_put_contents($home . '/.env', "PANEL_BOT_TOKEN=123456:TESTTOKEN\n"
    . "PANEL_HOME=$home\nPANEL_PRIMARY_OWNER_ID=1\nPANEL_BOT_NAME=Sibil Test\n");
putenv('PANEL_HOME=' . $home);
putenv('PANEL_ENV=' . $home . '/.env');
require __DIR__ . '/../sibil.php';
load_env();
db_bootstrap();
settings_bootstrap();

$pass = 0;
$fail = 0;
function oknav(bool $condition, string $label): void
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

$uid = 4242;

/* ── ۱) کارها وارد تاریخچه نمی‌شوند ─────────────────────────────── */
echo "── action callbacks are not history ──\n";
nav_set($uid, ['home', 'menu:buy'], 'user');
nav_push($uid, 'inv:gw:17');
nav_push($uid, 'trial:go:3');
nav_push($uid, 'pay:zarinpal:17');
oknav(nav_get($uid, 'user') === ['home', 'menu:buy'], 'inv:/trial:go:/pay: never pushed');
oknav(nav_is_action('inv:back:9') === true, 'inv:back is an action');
oknav(nav_is_action('menu:buy') === false, 'menu:buy is a screen');

/* ── ۲) باگ گزارش‌شده: خرید بعد از تست، بازگشت نباید به تست بپرد ── */
echo "── buy → back must not jump into trial ──\n";
nav_set($uid, ['home', 'menu:trial', 'trial:p:5', 'menu:buy'], 'user');
$target = nav_back_target($uid, 'user');
oknav($target === 'home', 'back from buy-home goes to main menu (got: ' . $target . ')');

/* همان تاریخچه، ولی درخواست بازگشت از تست: باید یک قدم داخل تست بماند */
nav_set($uid, ['home', 'menu:trial', 'trial:p:5'], 'user');
oknav(nav_back_target($uid, 'user') === 'menu:trial', 'back from trial product → trial home');

/* ── ۳) داخل یک بخش، بازگشت همان مسیر واقعی است ─────────────────── */
echo "── inside a section the real history wins ──\n";
nav_set($uid, ['home', 'menu:buy', 'buy:p:9'], 'user');
oknav(nav_back_target($uid, 'user') === 'menu:buy', 'buy product → buy home');
nav_set($uid, ['home', 'menu:buy'], 'user');
oknav(nav_back_target($uid, 'user') === 'home', 'buy home → main menu');
nav_set($uid, ['home', 'menu:panels', 'pn:12'], 'user');
oknav(nav_back_target($uid, 'user') === 'menu:panels', 'panel detail → panels home');

/* ── ۴) صفحهٔ «کار» در تاریخچهٔ قدیمی هم بی‌خطر است ──────────────── */
echo "── legacy action entries are skipped ──\n";
nav_set($uid, ['home', 'inv:gw:17', 'menu:buy'], 'user');
$target = nav_back_target($uid, 'user');
oknav($target === 'home', 'legacy inv: entry is skipped, not replayed (got: ' . $target . ')');

/* ── ۵) پنل مدیریت مثل قبل ──────────────────────────────────────── */
echo "── admin scope unchanged ──\n";
nav_set($uid, ['ad:home', 'ad:users', 'ad:u:55'], 'ad');
oknav(nav_back_target($uid, 'ad') === 'ad:users', 'admin: user card → users list');

/* ── ۶) پشتهٔ خالی ─────────────────────────────────────────────── */
nav_set($uid, [], 'user');
oknav(nav_back_target($uid, 'user') === '', 'empty history returns empty (caller shows home)');

/* ── ۷) صفحه‌های واقعیِ خرید (دسته/محصول) هم همان بخش خرید هستند ── */
echo "── real buy callbacks stay in the buy section ──\n";
nav_set($uid, ['home', 'menu:buy', 'cats', 'cat:4', 'prod:12'], 'user');
oknav(nav_back_target($uid, 'user') === 'cat:4', 'prod → cat page (real history kept)');
nav_set($uid, ['home', 'cat:4', 'prod:12'], 'user');
oknav(nav_back_target($uid, 'user') === 'cat:4', 'cross-section guard keeps buy pages together');
nav_set($uid, ['home', 'menu:trial', 'wallet'], 'user');
oknav(nav_back_target($uid, 'user') === 'menu:wallet', 'wallet home after trial history → no jump to trial');

echo "\n── result ──\n";
echo "pass: $pass   fail: $fail\n";
exit($fail === 0 ? 0 : 1);
