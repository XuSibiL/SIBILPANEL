<?php
/**
 * v3.23.1 — گارد متنی: هیچ متن آمادهٔ ربات نباید تگ HTML نامتعادل داشته باشد.
 *
 * چرا: تلگرام با یک `<b>` بازِ بی‌بسته کل پیام را با
 * «can't parse entities: Can't find end tag corresponding to start tag "b"»
 * رد می‌کند و کاربر هیچ دکمه‌ای نمی‌بیند (همین اتفاق در 3.23.0 صفحهٔ خانه را
 * از کار انداخت). این تست همهٔ رشته‌های داخل `src/` را می‌خواند و تعادل
 * <b>/<i>/<code>/… را بررسی می‌کند تا این اشتباه دیگر تکرار نشود.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$tags = ['b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'code', 'pre',
    'blockquote', 'a', 'span', 'tg-spoiler', 'tg-emoji'];

$pass = 0;
$fail = 0;
function okbal(bool $condition, string $label): void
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

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
foreach ($it as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
        $files[] = $file->getPathname();
    }
}
sort($files);
okbal($files !== [], 'source tree was found (' . count($files) . ' files)');

$problems = [];
foreach ($files as $path) {
    $source = (string) file_get_contents($path);
    /* هر دستور PHP جدا می‌شود تا رشته‌های به‌هم‌چسبیده (.) یک متن حساب شوند. */
    foreach (explode(';', $source) as $statement) {
        if (!preg_match_all("~'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"~s", $statement, $matches)) {
            continue;
        }
        $joined = '';
        foreach ($matches[0] as $literal) {
            $joined .= str_replace(["\\'", '\\"'], ["'", '"'], substr($literal, 1, -1));
        }
        if (!str_contains($joined, '<')) {
            continue;
        }
        preg_match_all('~<(/?)([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>~', $joined, $tagMatches, PREG_SET_ORDER);
        $stack = [];
        $broken = false;
        foreach ($tagMatches as $tagMatch) {
            $name = strtolower($tagMatch[2]);
            if (!in_array($name, $tags, true)) {
                continue;
            }
            if ($tagMatch[1] === '/') {
                $position = array_search($name, array_reverse($stack, true), true);
                if ($position === false) {
                    $broken = true;          // تگ بستهٔ بی‌جفت
                    continue;
                }
                while ($stack !== [] && end($stack) !== $name) {
                    array_pop($stack);
                }
                array_pop($stack);
                continue;
            }
            $stack[] = $name;
        }
        if ($broken || $stack !== []) {
            $snippet = mb_substr(preg_replace('~\s+~u', ' ', $joined) ?? '', 0, 70);
            $problems[] = basename($path) . ': ' . $snippet
                . ($stack !== [] ? ' [باز: ' . implode(',', $stack) . ']' : ' [تگ بستهٔ بی‌جفت]');
        }
    }
}

okbal($problems === [], 'every prepared text has balanced HTML tags');
foreach (array_slice($problems, 0, 10) as $problem) {
    echo "       → $problem\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
