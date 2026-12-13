<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$manifest = require $root . '/build/manifest.php';
$src = '';
foreach ($manifest as $rel) { $src .= (string) file_get_contents($root . '/src/' . $rel); }

/* ۱) توابع تعریف‌شده و صدا‌شده */
preg_match_all('/^function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/m', $src, $m);
$defined = array_count_values($m[1]);
$dupes = array_keys(array_filter($defined, fn($n) => $n > 1));
echo "۱) توابع: ", count($defined), " یکتا · تکراری: ", json_encode($dupes, JSON_UNESCAPED_UNICODE), "\n";

/* ۲) فراخوانی توابع تعریف‌نشده (خانواده‌های داخلی) */
preg_match_all('/(?<![\w>$:\'"])((?:screen_|rb_|panel_|product_|order_|wallet_|pg_|usr_|ad_|wiz_|tg_|Tg::)[A-Za-z0-9_]*)\s*\(/', $src, $calls);
$callSet = [];
foreach ($calls[1] as $c) { if (str_contains($c, '::')) { continue; } $callSet[$c] = true; }
$missing = [];
foreach (array_keys($callSet) as $fn) {
    if (isset($defined[$fn])) { continue; }
    if (function_exists($fn)) { continue; }
    /* متدهای شبیه‌سازی‌شده در رشته‌ها را نادیده بگیر */
    $missing[] = $fn;
}
echo "۲) فراخوانی بدون تعریف: ", $missing === [] ? 'هیچ ✅' : json_encode($missing, JSON_UNESCAPED_UNICODE), "\n";

/* ۳) کالبک‌های تولیدشده و مسیرهای موجود */
preg_match_all("/'((?:ad|menu|home|usr|backup|help|ref|pay|role|prod|set|tx|panel|order)[a-z0-9_:\\-\\{\\}\\.\\$]*)'/i", $src, $cbm);
$callbacks = [];
foreach ($cbm[1] as $cb) { if (str_contains($cb, ':')) { $callbacks[$cb] = true; } }
$prefixes = [];
foreach (array_keys($callbacks) as $cb) { $prefixes[strtok($cb, ':')] = true; }
echo "۳) پیشوند کالبک‌ها: ", json_encode(array_keys($prefixes), JSON_UNESCAPED_UNICODE), "\n";

/* ۴) جست‌وجوی راز/محتوای حساس در سورس */
$patterns = [
    'bot token' => '/\b\d{8,10}:[A-Za-z0-9_-]{30,}\b/',
    'chat id عددی' => '/\b6\d{9}\b/',
    'پسورد پنل' => '/sibil\d*sibil/i',
    'کلید پنل' => '/\b(?:pg_key_|rk_)[A-Za-z0-9-]{8,}/',
    'IP عمومی' => '/\b(?:\d{1,3}\.){3}\d{1,3}\b/',
    'توکن گیت‌هاب' => '/ghp_[A-Za-z0-9]{20,}/',
    'ریکا کانفیگ/کلید خصوصی' => '/BEGIN (?:RSA |OPENSSH |EC )?PRIVATE KEY/',
    'کارت/IBAN' => '/\bIR\d{24}\b/',
];
foreach ($patterns as $label => $re) {
    preg_match_all($re, $src, $mm);
    $hits = array_values(array_unique($mm[0] ?? []));
    printf("۴) %-22s %s\n", $label . ':', $hits === [] ? 'پاک ✅' : count($hits) . ' مورد → ' . implode(', ', array_slice($hits, 0, 5)));
}

/* ۵) طول متن دکمه‌ها (سقف ۶۴ بایت ریک‌باتن‌ها) */
preg_match_all("/btn\(\s*'([^']{1,120})'/u", $src, $bm);
$long = [];
foreach (array_values(array_unique($bm[1])) as $t) { if (strlen($t) > 64) { $long[] = $t; } }
echo "۵) دکمه‌های بلندتر از ۶۴ بایت (متن ثابت): ", $long === [] ? 'هیچ ✅' : json_encode(array_slice($long, 0, 5), JSON_UNESCAPED_UNICODE), "\n";

/* ۶) State::set با کلید رزروشده */
preg_match_all("/State::set\(\s*\\\$uid,\s*'([^']+)'/", $src, $st);
echo "۶) وضعیت‌های ویزارد: ", json_encode(array_values(array_unique($st[1])), JSON_UNESCAPED_UNICODE), "\n";

/* ۷) فراخوانی مستقیم Tg::show داخل helper های *_show (ریسک بازگشت بی‌نهایت) */
preg_match_all('/function\s+(screen_[a-z0-9_]+|rb_[a-z0-9_]+)\s*\([^)]*\)[^{]*\{(.{0,600})/s', $src, $fm, PREG_SET_ORDER);
$selfCall = [];
foreach ($fm as $f) {
    if (preg_match('/\b' . preg_quote($f[1], '/') . '\s*\(/', $f[2])) { $selfCall[] = $f[1]; }
}
echo "۷) توابع با فراخوانی خودشان (۶۰۰ کاراکتر اول): ", $selfCall === [] ? 'هیچ ✅' : json_encode($selfCall, JSON_UNESCAPED_UNICODE), "\n";

/* ۸) VERSION */
echo "۸) نسخه: ", trim((string) file_get_contents($root . '/VERSION')), "\n";
