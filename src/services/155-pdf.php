<?php
/**
 * 155-pdf.php — موتور PDF سبک و بدون وابستگی بیرونی (نسخهٔ 3.19.1)
 *
 * چرا دستی؟ پروژه بدون Composer است و نباید به mPDF/TCPDF یا ابزار سیستمی
 * (wkhtmltopdf/Chromium) وابسته شود؛ وگرنه روی سرور بدون آن ابزارها خطا می‌دهد.
 *
 * چه چیزی پشتیبانی می‌شود:
 *   - فونت TrueType جاسازی‌شده (Vazirmatn) با کدگذاری Identity-H
 *   - شکل‌دهی حروف فارسی/عربی (Presentation Forms-B) + چیدمان راست‌به‌چپ
 *   - متن، خط، مستطیل، جدول ساده
 *
 * اگر فونت نبود یا هر خطایی رخ داد، خروجی null است و فراخواننده باید
 * جانشین (متن ساده) بفرستد. هیچ استثنایی به بیرون پرتاب نمی‌شود.
 */

final class PdfFont
{
    private string $raw;
    public int $units;
    public int $ascent;
    public int $descent;
    public int $xMin, $yMin, $xMax, $yMax;
    /** @var array<int,int> codepoint => glyph id */
    private array $cmap = [];
    /** @var array<int,int> glyph id => advance width (font units) */
    private array $adv = [];
    private int $defAdv;

    public static function load(string $path): ?self
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        return self::load_bytes($raw);
    }

    /** فونت از بایت‌های خام (نسخهٔ جاسازی‌شده داخل کد). */
    public static function load_bytes(string $raw): ?self
    {
        try {
            return new self($raw);
        } catch (Throwable $e) {
            if (function_exists('log_line')) {
                log_line('warning', 'pdf font load failed: ' . $e->getMessage());
            }
            return null;
        }
    }

    private function __construct(string $raw)
    {
        if (strlen($raw) < 1000) {
            throw new RuntimeException('font file is missing');
        }
        $this->raw = $raw;
        $n = unpack('n', substr($raw, 4, 2))[1];
        $tab = [];
        for ($i = 0; $i < $n; $i++) {
            $o = 12 + 16 * $i;
            $tag = substr($raw, $o, 4);
            $tab[$tag] = [unpack('N', substr($raw, $o + 8, 4))[1],
                          unpack('N', substr($raw, $o + 12, 4))[1]];
        }
        foreach (['head', 'hhea', 'hmtx', 'cmap', 'maxp'] as $need) {
            if (!isset($tab[$need])) {
                throw new RuntimeException('font table missing: ' . $need);
            }
        }
        $head = $tab['head'][0];
        $this->units = max(1, unpack('n', substr($raw, $head + 18, 2))[1]);
        $this->xMin = self::s16($raw, $head + 36);
        $this->yMin = self::s16($raw, $head + 38);
        $this->xMax = self::s16($raw, $head + 40);
        $this->yMax = self::s16($raw, $head + 42);
        $hhea = $tab['hhea'][0];
        $this->ascent = self::s16($raw, $hhea + 4);
        $this->descent = self::s16($raw, $hhea + 6);
        $nH = max(1, unpack('n', substr($raw, $hhea + 34, 2))[1]);
        $hm = $tab['hmtx'][0];
        for ($g = 0; $g < $nH; $g++) {
            $this->adv[$g] = unpack('n', substr($raw, $hm + 4 * $g, 2))[1];
        }
        $this->defAdv = $this->adv[$nH - 1] ?? (int) round($this->units / 2);
        $this->parseCmap($tab['cmap'][0]);
    }

    private static function s16(string $raw, int $off): int
    {
        $v = unpack('n', substr($raw, $off, 2))[1];
        return $v > 32767 ? $v - 65536 : $v;
    }

    private static function u32(string $raw, int $off): int
    {
        return unpack('N', substr($raw, $off, 4))[1];
    }

    private function parseCmap(int $base): void
    {
        $raw = $this->raw;
        $numTables = unpack('n', substr($raw, $base + 2, 2))[1];
        $best = null;
        $bestScore = -1;
        for ($i = 0; $i < $numTables; $i++) {
            $rec = $base + 4 + 8 * $i;
            $pid = unpack('n', substr($raw, $rec, 2))[1];
            $eid = unpack('n', substr($raw, $rec + 2, 2))[1];
            $off = $base + self::u32($raw, $rec + 4);
            $fmt = unpack('n', substr($raw, $off, 2))[1];
            $score = 0;
            if ($fmt === 12) {
                $score = 30;
            } elseif ($fmt === 4) {
                $score = 20;
            } elseif ($fmt === 6) {
                $score = 5;
            }
            if ($pid === 3 && $eid === 10) {
                $score += 3;
            }
            if ($pid === 3 && $eid === 1) {
                $score += 2;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [$off, $fmt];
            }
        }
        if ($best === null) {
            throw new RuntimeException('font has no usable cmap');
        }
        [$off, $fmt] = $best;
        if ($fmt === 12) {
            $this->parseCmap12($off);
        } elseif ($fmt === 4) {
            $this->parseCmap4($off);
        } elseif ($fmt === 6) {
            $first = unpack('n', substr($raw, $off + 6, 2))[1];
            $count = unpack('n', substr($raw, $off + 8, 2))[1];
            for ($i = 0; $i < $count; $i++) {
                $g = unpack('n', substr($raw, $off + 10 + 2 * $i, 2))[1];
                if ($g > 0) {
                    $this->cmap[$first + $i] = $g;
                }
            }
        }
    }

    private function parseCmap12(int $off): void
    {
        $raw = $this->raw;
        $nGroups = self::u32($raw, $off + 12);
        if ($nGroups > 20000) {
            throw new RuntimeException('unreasonable cmap');
        }
        for ($i = 0; $i < $nGroups; $i++) {
            $g = $off + 16 + 12 * $i;
            $start = self::u32($raw, $g);
            $end = self::u32($raw, $g + 4);
            $gid = self::u32($raw, $g + 8);
            if ($end - $start > 65535) {
                continue;
            }
            for ($cp = $start; $cp <= $end; $cp++) {
                $this->cmap[$cp] = $gid + ($cp - $start);
            }
        }
    }

    private function parseCmap4(int $off): void
    {
        $raw = $this->raw;
        $segX2 = unpack('n', substr($raw, $off + 6, 2))[1];
        $seg = intdiv($segX2, 2);
        $endOff = $off + 14;
        $startOff = $endOff + $segX2 + 2;
        $deltaOff = $startOff + $segX2;
        $rangeOff = $deltaOff + $segX2;
        for ($i = 0; $i < $seg; $i++) {
            $end = unpack('n', substr($raw, $endOff + 2 * $i, 2))[1];
            $start = unpack('n', substr($raw, $startOff + 2 * $i, 2))[1];
            $delta = self::s16($raw, $deltaOff + 2 * $i);
            $ro = unpack('n', substr($raw, $rangeOff + 2 * $i, 2))[1];
            if ($start > $end) {
                continue;
            }
            for ($cp = $start; $cp <= $end && $cp <= 0xFFFF; $cp++) {
                if ($ro === 0) {
                    $gid = ($cp + $delta) & 0xFFFF;
                } else {
                    $p = $rangeOff + 2 * $i + $ro + 2 * ($cp - $start);
                    if ($p + 1 >= strlen($raw)) {
                        continue;
                    }
                    $gid = unpack('n', substr($raw, $p, 2))[1];
                    if ($gid !== 0) {
                        $gid = ($gid + $delta) & 0xFFFF;
                    }
                }
                if ($gid > 0) {
                    $this->cmap[$cp] = $gid;
                }
            }
        }
    }

    public function gid(int $cp): int
    {
        return $this->cmap[$cp] ?? 0;
    }

    /** پهنای گلیف بر مبنای ۱۰۰۰ (واحد PDF) */
    public function width1000(int $gid): int
    {
        $w = $this->adv[$gid] ?? $this->defAdv;
        return (int) round($w * 1000 / $this->units);
    }

    public function bytes(): string
    {
        return $this->raw;
    }
}

/** شکل‌دهی حروف فارسی/عربی به Presentation Forms-B */
final class PdfShaper
{
    /** cp => [isolated, final, initial, medial] ; دو عضوی = فقط اتصال از راست */
    private const FORMS = [
        0x0621 => [0xFE80],
        0x0622 => [0xFE81, 0xFE82],
        0x0623 => [0xFE83, 0xFE84],
        0x0624 => [0xFE85, 0xFE86],
        0x0625 => [0xFE87, 0xFE88],
        0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C],
        0x0627 => [0xFE8D, 0xFE8E],
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92],
        0x0629 => [0xFE93, 0xFE94],
        0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98],
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C],
        0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0],
        0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4],
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8],
        0x062F => [0xFEA9, 0xFEAA],
        0x0630 => [0xFEAB, 0xFEAC],
        0x0631 => [0xFEAD, 0xFEAE],
        0x0632 => [0xFEAF, 0xFEB0],
        0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4],
        0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8],
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC],
        0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0],
        0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4],
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8],
        0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC],
        0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0],
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4],
        0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8],
        0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC],
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0],
        0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4],
        0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8],
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC],
        0x0648 => [0xFEED, 0xFEEE],
        0x0649 => [0xFEEF, 0xFEF0],
        0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4],
        0x067E => [0xFB56, 0xFB57, 0xFB58, 0xFB59],
        0x0686 => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D],
        0x0698 => [0xFB8A, 0xFB8B],
        0x06A9 => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91],
        0x06AF => [0xFB92, 0xFB93, 0xFB94, 0xFB95],
        0x06CC => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF],
    ];

    /** لام + الف */
    private const LAM_ALEF = [
        0x0622 => [0xFEF5, 0xFEF6],
        0x0623 => [0xFEF7, 0xFEF8],
        0x0625 => [0xFEF9, 0xFEFA],
        0x0627 => [0xFEFB, 0xFEFC],
    ];

    /** ارقام (لاتین/عربی/فارسی) و جداکننده‌ها هرگز برعکس نمی‌شوند */
    public static function isRtlChar(int $cp): bool
    {
        if (($cp >= 0x30 && $cp <= 0x39) || ($cp >= 0x06F0 && $cp <= 0x06F9)
            || ($cp >= 0x0660 && $cp <= 0x0669)) {
            return false;
        }
        return self::isArabic($cp) || ($cp >= 0xFE70 && $cp <= 0xFEFF);
    }

    public static function isNeutral(int $cp): bool
    {
        return in_array($cp, [0x20, 0x2E, 0x2C, 0x3A, 0x2D, 0x2B, 0x2F, 0x28, 0x29, 0x25,
            0x2010, 0x2013, 0x2014, 0x00B7, 0x060C, 0x061B, 0x061F, 0x066B, 0x066C, 0x2022], true);
    }

    public static function isArabic(int $cp): bool
    {
        return isset(self::FORMS[$cp]) || ($cp >= 0x0600 && $cp <= 0x06FF) || ($cp >= 0xFB50 && $cp <= 0xFEFF);
    }

    private static function dual(int $cp): bool
    {
        return isset(self::FORMS[$cp]) && count(self::FORMS[$cp]) === 4;
    }

    private static function joinsPrev(int $cp): bool
    {
        return isset(self::FORMS[$cp]); // هر حرفی که شکل «final» دارد
    }

    /**
     * متن منطقی → رشتهٔ Presentation Forms (همچنان منطقی)
     * @param array<int,int> $cps
     * @return array<int,int>
     */
    /** @return array<int,int> */
    public static function codepoints(string $t): array
    {
        $out = [];
        $n = mb_strlen($t, 'UTF-8');
        for ($i = 0; $i < $n; $i++) {
            $ch = mb_substr($t, $i, 1, 'UTF-8');
            $out[] = mb_ord($ch, 'UTF-8');
        }
        return $out;
    }

    public static function shape(array $cps): array
    {
        $out = [];
        $n = count($cps);
        for ($i = 0; $i < $n; $i++) {
            $cp = $cps[$i];
            if ($cp === 0x200C) { // ZWNJ: اتصال را می‌شکند، خودش چاپ نمی‌شود
                $out[] = 0x20;
                continue;
            }
            if (!isset(self::FORMS[$cp])) {
                $out[] = $cp;
                continue;
            }
            // لام + الف → لیگاتور
            if ($cp === 0x0644 && $i + 1 < $n && isset(self::LAM_ALEF[$cps[$i + 1]])) {
                $prevJoins = $i > 0 && self::dual($cps[$i - 1]);
                $out[] = self::LAM_ALEF[$cps[$i + 1]][$prevJoins ? 1 : 0];
                $i++;
                continue;
            }
            $forms = self::FORMS[$cp];
            $prev = $i > 0 ? $cps[$i - 1] : 0;
            $next = $i + 1 < $n ? $cps[$i + 1] : 0;
            $joinPrev = $i > 0 && self::dual($prev);
            $joinNext = self::joinsPrev($next);
            if (count($forms) === 4) {
                $idx = $joinPrev && $joinNext ? 3 : ($joinPrev ? 1 : ($joinNext ? 2 : 0));
                $out[] = $forms[$idx];
            } else {
                $out[] = $forms[$joinPrev ? 1 : 0];
            }
        }
        return $out;
    }

    /**
     * ترتیب منطقی → ترتیب دیداری (برای PDF که چپ‌به‌راست می‌نویسد)
     * بلوک‌های لاتین/عدد دست‌نخورده می‌مانند.
     * @param array<int,int> $cps
     * @return array<int,int>
     */
    public static function visual(array $cps): array
    {
        /* ساده و بی‌خطا: خط را به «واژه» می‌شکنیم، ترتیب واژه‌ها را برمی‌گردانیم
           و فقط واژه‌های فارسی/عربی را حرف‌به‌حرف معکوس می‌کنیم.
           فاصله‌ها همیشه سر جای خودشان می‌مانند (باگ چسبیدن عدد به واژه ندارد). */
        $words = [];
        $cur = [];
        foreach ($cps as $cp) {
            if ($cp === 0x20) {
                if ($cur !== []) {
                    $words[] = $cur;
                    $cur = [];
                }
                $words[] = [0x20];
                continue;
            }
            $cur[] = $cp;
        }
        if ($cur !== []) {
            $words[] = $cur;
        }
        $out = [];
        for ($i = count($words) - 1; $i >= 0; $i--) {
            $w = $words[$i];
            if ($w === [0x20]) {
                if ($out !== []) {
                    $out[] = 0x20;
                }
                continue;
            }
            $isRtl = false;
            foreach ($w as $cp) {
                if (self::isNeutral($cp)) {
                    continue;
                }
                if (self::isRtlChar($cp)) {
                    $isRtl = true;
                }
                break;
            }
            if ($isRtl) {
                foreach (array_reverse($w) as $cp) {
                    $out[] = $cp === 0x28 ? 0x29 : ($cp === 0x29 ? 0x28 : $cp);
                }
            } else {
                foreach ($w as $cp) {
                    $out[] = $cp;
                }
            }
        }
        return $out;
    }
}

/** سازندهٔ فایل PDF با یک صفحهٔ A4 */
final class PdfDoc
{
    private PdfFont $font;
    private array $ops = [];
    private array $usedGids = [];
    public float $pageW = 595.0;
    public float $pageH = 842.0;

    public function __construct(PdfFont $font)
    {
        $this->font = $font;
    }

    /** @return array<int,int> */
    private function glyphs(string $text, bool $visual = true): array
    {
        $cps = [];
        $len = mb_strlen($text, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($text, $i, 1, 'UTF-8');
            $cps[] = mb_ord($ch, 'UTF-8');
        }
        $shaped = PdfShaper::shape($cps);
        if ($visual) {
            $shaped = PdfShaper::visual($shaped);
        }
        $gids = [];
        foreach ($shaped as $cp) {
            $g = $this->font->gid($cp);
            if ($g <= 0) {
                $g = $this->font->gid(0x3F) ?: 0; // ?
            }
            $gids[] = $g;
            $this->usedGids[$g] = true;
        }
        return $gids;
    }

    public function width(string $text, float $size): float
    {
        $w = 0;
        foreach ($this->glyphs($text) as $g) {
            $w += $this->font->width1000($g);
        }
        return $w * $size / 1000.0;
    }

    public function text(float $x, float $y, float $size, string $text, string $align = 'right',
                         array $rgb = [0, 0, 0], bool $visual = true): float
    {
        if ($text === '') {
            return 0.0;
        }
        $gids = $this->glyphs($text, $visual);
        $w = 0;
        foreach ($gids as $g) {
            $w += $this->font->width1000($g);
        }
        $wPt = $w * $size / 1000.0;
        $startX = $x;
        if ($align === 'right') {
            $startX = $x - $wPt;
        } elseif ($align === 'center') {
            $startX = $x - $wPt / 2;
        }
        $hex = '';
        foreach ($gids as $g) {
            $hex .= sprintf('%04X', $g);
        }
        $this->ops[] = sprintf("%.2f %.2f %.2f rg", $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
        $this->ops[] = sprintf("BT /F1 %.2f Tf 1 0 0 1 %.2f %.2f Tm <%s> Tj ET", $size, $startX, $y, $hex);
        return $wPt;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $rgb = [210, 214, 222],
                         float $lw = 0.6): void
    {
        $this->ops[] = sprintf("%.2f %.2f %.2f RG %.2f w %.2f %.2f m %.2f %.2f l S",
            $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255, $lw, $x1, $y1, $x2, $y2);
    }

    public function rect(float $x, float $y, float $w, float $h, array $rgb = [245, 247, 250]): void
    {
        $this->ops[] = sprintf("%.2f %.2f %.2f rg %.2f %.2f %.2f %.2f re f",
            $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255, $x, $y, $w, $h);
    }

    public function output(): string
    {
        $content = implode("\n", $this->ops);
        $objs = [];
        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objs[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        $objs[3] = sprintf(
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>",
            $this->pageW, $this->pageH
        );
        $objs[4] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";

        // W array فقط برای گلیف‌های استفاده‌شده
        $w = [];
        foreach (array_keys($this->usedGids) as $g) {
            $w[] = $g . ' [' . $this->font->width1000((int) $g) . ']';
        }
        $wArr = '[' . implode(' ', $w) . ']';
        $scale = 1000 / $this->font->units;
        $bbox = sprintf('[%d %d %d %d]', (int) round($this->font->xMin * $scale),
            (int) round($this->font->yMin * $scale), (int) round($this->font->xMax * $scale),
            (int) round($this->font->yMax * $scale));
        $objs[5] = "<< /Type /Font /Subtype /Type0 /BaseFont /Vazirmatn /Encoding /Identity-H /DescendantFonts [6 0 R] >>";
        $objs[6] = "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /Vazirmatn "
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> "
            . "/FontDescriptor 7 0 R /DW 600 /W " . $wArr . " /CIDToGIDMap /Identity >>";
        $objs[7] = sprintf(
            "<< /Type /FontDescriptor /FontName /Vazirmatn /Flags 4 /FontBBox %s /ItalicAngle 0 "
            . "/Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 8 0 R >>",
            $bbox, (int) round($this->font->ascent * $scale),
            (int) round($this->font->descent * $scale), (int) round($this->font->ascent * $scale * 0.7)
        );
        $fontBytes = $this->font->bytes();
        $objs[8] = "<< /Length " . strlen($fontBytes) . " /Length1 " . strlen($fontBytes)
            . " >>\nstream\n" . $fontBytes . "\nendstream";

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $body) {
            $offsets[$i] = strlen($out);
            $out .= $i . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $count = count($objs) + 1;
        $out .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $out .= "trailer\n<< /Size " . $count . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $out;
    }
}

/** دسترسی به فونت و ساخت سند */
function pdf_font(): ?PdfFont
{
    static $font = null;
    static $tried = false;
    if ($tried && $font === null) {
        return null;
    }
    if ($font !== null) {
        return $font;
    }
    $tried = true;
    /* ۱) فایل کنار پروژه (نسخهٔ مخزن)  ۲) فونتِ جاسازی‌شده داخل همان sibil.php
       نسخهٔ دوم تضمین می‌کند روی سروری که فقط فایل تک‌فایلی را دارد هم PDF ساخته شود. */
    $candidates = [
        dirname(__DIR__, 2) . '/assets/fonts/Vazirmatn-Regular.ttf',
        __DIR__ . '/../../assets/fonts/Vazirmatn-Regular.ttf',
        __DIR__ . '/assets/fonts/Vazirmatn-Regular.ttf',
        __DIR__ . '/../assets/fonts/Vazirmatn-Regular.ttf',
    ];
    if (function_exists('panel_home')) {
        $candidates[] = panel_home() . '/assets/fonts/Vazirmatn-Regular.ttf';
    }
    foreach ($candidates as $path) {
        $font = PdfFont::load($path);
        if ($font !== null) {
            return $font;
        }
    }
    if (function_exists('sibil_pdf_font_bytes')) {
        $bytes = sibil_pdf_font_bytes();
        if (is_string($bytes) && $bytes !== '') {
            $font = PdfFont::load_bytes($bytes);
        }
    }
    return $font;
}

function pdf_new_doc(): ?PdfDoc
{
    $font = pdf_font();
    return $font === null ? null : new PdfDoc($font);
}

/**
 * کارت سلامت پنل → بایت‌های PDF (یا null اگر ممکن نبود)
 * @param array{title:string, subtitle:string, meta:list<array{0:string,1:string}>,
 *              head:list<string>, rows:list<list<string>>, footer:string} $card
 */
function pdf_card(array $card): ?string
{
    try {
        $doc = pdf_new_doc();
        if ($doc === null) {
            return null;
        }
        $M = 40.0;
        $W = $doc->pageW - 2 * $M;
        $y = $doc->pageH - $M - 10;
        $doc->rect(0, $doc->pageH - 90, $doc->pageW, 90, [17, 24, 39]);
        $doc->text($doc->pageW - $M, $y, 18, $card['title'] ?? '', 'right', [255, 255, 255]);
        $doc->text($doc->pageW - $M, $y - 24, 10, $card['subtitle'] ?? '', 'right', [203, 213, 225]);
        $y = $doc->pageH - 110;

        foreach (($card['meta'] ?? []) as $row) {
            $doc->text($doc->pageW - $M, $y, 11, (string) $row[0], 'right', [55, 65, 81]);
            $doc->text($M, $y, 11, (string) $row[1], 'left', [17, 24, 39]);
            $y -= 18;
        }
        $y -= 6;
        $doc->line($M, $y + 8, $M + $W, $y + 8, [226, 232, 240]);
        $y -= 8;

        $cols = $card['head'] ?? [];
        $rows = $card['rows'] ?? [];
        if ($cols !== []) {
            $nCols = max(1, count($cols));
            $weights = $card['weights'] ?? array_fill(0, $nCols, 1.0);
            if (count($weights) !== $nCols) {
                $weights = array_fill(0, $nCols, 1.0);
            }
            $sum = array_sum($weights) ?: 1.0;
            $widths = [];
            foreach ($weights as $wgt) {
                $widths[] = $W * ((float) $wgt / $sum);
            }
            /* مقدار پهنای هر ستون با فونت ۹ برای کوتاه‌کردن متن */
            $clip = static function (PdfDoc $d, string $text, float $maxW, float $size): string {
                if ($d->width($text, $size) <= $maxW) {
                    return $text;
                }
                $cut = $text;
                while ($cut !== '' && $d->width($cut . '…', $size) > $maxW) {
                    $cut = mb_substr($cut, 0, mb_strlen($cut, 'UTF-8') - 1, 'UTF-8');
                }
                return $cut . '…';
            };
            $doc->rect($M, $y - 4, $W, 20, [243, 244, 246]);
            $xRight = $M + $W;
            foreach ($cols as $ci => $c) {
                $doc->text($xRight - 5, $y + 2, 10, $clip($doc, (string) $c, $widths[$ci] - 10, 10),
                    'right', [31, 41, 55]);
                $xRight -= $widths[$ci];
            }
            $y -= 22;
            $i = 0;
            foreach ($rows as $r) {
                if ($y < $M + 60) {
                    break;
                }
                if ($i % 2 === 1) {
                    $doc->rect($M, $y - 4, $W, 18, [250, 250, 252]);
                }
                $xRight = $M + $W;
                foreach ($cols as $ci => $_) {
                    $cell = (string) ($r[$ci] ?? '');
                    $doc->text($xRight - 5, $y + 1, 9, $clip($doc, $cell, $widths[$ci] - 10, 9),
                        'right', [17, 24, 39]);
                    $xRight -= $widths[$ci];
                }
                $y -= 18;
                $i++;
            }
        }
        $doc->text($doc->pageW - $M, $M, 8, (string) ($card['footer'] ?? ''), 'right', [107, 114, 128]);
        return $doc->output();
    } catch (Throwable $e) {
        if (function_exists('log_line')) {
            log_line('warning', 'pdf card failed: ' . $e->getMessage());
        }
        return null;
    }
}
