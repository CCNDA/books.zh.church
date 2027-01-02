<?php
declare(strict_types=1);

/**
 * 出版日期解析（tools/import.php 用；2026-11-27 小芯從 import.php 的 parse_date() 抽出並加防呆，Asana 1220948673053089）
 *
 * 熊叔叔 11/27 TG「甲 照建議兩批都修」。正式庫查到兩批壞資料：
 *   ① 民國年月被當西元：衛理、天恩、格子外面、橄欖等書房給「930501」「0111-04-26」這類民國日期，
 *      舊版只取前 4 碼當年份 → 9305 年、0111 年。
 *   ② 假日期：校園等書房空白日期被填成 1899-12-30（Excel 起點）、1900-01-01、0000-00-00。
 * 規則：
 *   - 先把非數字刪掉（舊行為，各爬蟲的輸出都依賴它）
 *   - 假日期（18991230、19000101、00000000 開頭）→ 沒有日期
 *   - 前 4 碼是合理西元年（1500～明年）→ 照舊
 *   - 民國：2 碼年（40～99，後接合法月份）或 3～4 碼年（以 0／1 開頭，數值 40～今年民國），換成西元
 *   - 都不是（例如 2108 這種未來年份、0008 這種太小的年份）→ 沒有日期，寧可空白也不要錯
 * 回傳 [書用 YYYY-MM 或 YYYY, 版本用完整]，跟舊版一樣。
 *
 * 2026-12-05 第二批（Asana 1221190706089723；檢核點 4 抽樣抽到 #39454 出版日 1901-01-01）：
 *   ③ 1901-01-01：浸信會出版社網店「沒有日期」的佔位值（來源頁自己就寫 1901.01.01）→ 沒有日期
 *   ④ 1905-05～1905-09 的完整日期：其實是「年份數字被試算表當成天數」——2002 變成 1899-12-30 之後第 2002 天＝1905-06-24
 *      （基道 2026-07 首批匯入有兩百多筆；來源頁現在已改回 2002-6-1）。換算回去落在 1950～明年就還原成那個年份
 *      （只有年，月日是假的）；換算不合理的（例 1905-09-15＝2085）→ 沒有日期。
 *      代價：真的在 1905 年 5～9 月出版、而且日期寫到「日」的書會被誤判；站上目前沒有這樣的書。
 *
 * 2026-12-27 第三批（Asana 1221359930458792；以利「YYYY/M/D」月日不補 0）：
 *   ⑤ 舊版先刪非數字再切：2014/4/1 → 201441 → 月份 41 不合法 → 只剩年（更早的版本直接存成 2014-41，正式庫 42 筆版本、32 本書，
 *      12/27 fix6 已修）；2001/1/12 → 2001112 → 被切成 2001-11-02（錯）。
 *      現在：開頭是「四碼西元年＋分隔字（年 . / -）＋月＋（分隔字＋日）」的寫法，先照分隔字拆、月日補 0，再交給下面同一套防呆。
 *      月份不在 1～12 → 只留年；月合法但日期不存在（checkdate：含 2/30、平年 2/29、4/31）→ 只留年月；兩種都記一筆警告（pubdate_warnings()），不硬湊。
 *      民國寫法（110/08/01、0111-04-26、9305-01-01）年份不在 1500～明年，不走這條，照舊。
 */

const PUBDATE_PLACEHOLDERS = ['18991230', '19000101', '19010101', '00000000'];

/** 有分隔字的西元日期：四碼年＋月＋（日）。日只在緊接分隔字後才收（「2016年11月第1版」的 1 不是日）。 */
const PUBDATE_YMD_SEP = '/^\s*(\d{4})\s*[年.\/\-]\s*(\d{1,2})(?!\d)(?:\s*[月.\/\-]\s*(\d{1,2})(?!\d))?/u';

/** 解析時遇到的可疑值（月或日不合法）都記在這裡；呼叫端用 pubdate_warnings(true) 取出並清空。 */
$GLOBALS['PUBDATE_WARNINGS'] = [];

function pubdate_warnings(bool $clear = false): array
{
    $out = $GLOBALS['PUBDATE_WARNINGS'] ?? [];
    if ($clear) $GLOBALS['PUBDATE_WARNINGS'] = [];
    return $out;
}

/**
 * 「2014/4/1」「2001/1/12」「1993-41-05」這類有分隔字的西元日期 → 補 0 的數字串（YYYY／YYYYMM／YYYYMMDD）。
 * 不是這種寫法（或年份不在 1500～$maxYear）回 null，交給舊流程。
 */
function pubdate_split_sep(string $s, int $maxYear): ?string
{
    if (!preg_match(PUBDATE_YMD_SEP, $s, $m)) return null;
    $y = (int) $m[1];
    if ($y < 1500 || $y > $maxYear) return null;
    $mm = (int) $m[2];
    if ($mm < 1 || $mm > 12) {
        $GLOBALS['PUBDATE_WARNINGS'][] = "月份不合法，只留年：{$s}";
        return $m[1];
    }
    $out = $m[1] . sprintf('%02d', $mm);
    if (isset($m[3]) && $m[3] !== '') {
        $dd = (int) $m[3];
        if (!checkdate($mm, $dd, $y)) {   // 2015/2/29、2014/2/30、4/31 這類不存在的日期也擋
            $GLOBALS['PUBDATE_WARNINGS'][] = "日不合法，只留年月：{$s}";
            return $out;
        }
        $out .= sprintf('%02d', $dd);
    }
    return $out;
}

const PUBDATE_SERIAL_MIN_YEAR = 1950;

/** 1905-MM-DD 是不是「年份被當成天數」：回還原的年份；不是這種回 null；是這種但年份不合理回 0 */
function pubdate_serial_year(string $d8, int $maxYear): ?int
{
    if (strlen($d8) < 8 || substr($d8, 0, 4) !== '1905') return null;
    $mm = (int) substr($d8, 4, 2); $dd = (int) substr($d8, 6, 2);
    if ($mm < 5 || $mm > 9 || !checkdate($mm, $dd, 1905)) return null;
    $serial = intdiv(gmmktime(0, 0, 0, $mm, $dd, 1905) - gmmktime(0, 0, 0, 12, 30, 1899), 86400);
    return ($serial >= PUBDATE_SERIAL_MIN_YEAR && $serial <= $maxYear) ? $serial : 0;
}

function pubdate_fmt(int $y, ?string $mm, ?string $dd): array
{
    $m = ($mm !== null && $mm !== '' && (int) $mm >= 1 && (int) $mm <= 12) ? sprintf('%02d', (int) $mm) : null;
    $d = ($m !== null && $dd !== null && $dd !== '' && (int) $dd >= 1 && (int) $dd <= 31) ? sprintf('%02d', (int) $dd) : null;
    $ys = sprintf('%04d', $y);
    if ($m === null) {
        return [$ys, $ys];
    }
    return [$ys . '-' . $m, $ys . '-' . $m . ($d !== null ? '-' . $d : '')];
}

function parse_date(?string $s): array
{
    if (!$s) return [null, null];
    $maxYear = (int) date('Y') + 1;
    // 有分隔字的西元日期先照分隔字拆（2014/4/1、2001/1/12），再走下面同一套防呆
    $d = pubdate_split_sep($s, $maxYear) ?? preg_replace('/[^0-9]/', '', $s);
    if (strlen($d) < 4) return [null, null];
    foreach (PUBDATE_PLACEHOLDERS as $ph) {
        if (str_starts_with($d, substr($ph, 0, min(strlen($d), 8))) && strlen($d) >= 6) return [null, null];
    }
    $rocMax  = (int) date('Y') - 1911;
    $y4 = (int) substr($d, 0, 4);

    // 年份被當成天數（1905-06-24 其實是 2002 年）：只還原年份
    $sy = pubdate_serial_year($d, $maxYear);
    if ($sy !== null) {
        return $sy > 0 ? pubdate_fmt($sy, null, null) : [null, null];
    }

    // 合理西元年：照舊行為切（YYYYMMDD／YYYYMM／YYYY）
    if ($y4 >= 1500 && $y4 <= $maxYear) {
        return pubdate_fmt($y4, substr($d, 4, 2) ?: null, substr($d, 6, 2) ?: null);
    }
    // 民國 3～4 碼年（0111…、1100801…）：前 3 碼或去掉前導 0 的前 4 碼
    if ($d[0] === '0' && strlen($d) >= 6) {
        $roc = (int) substr($d, 0, 4);
        if ($roc >= 40 && $roc <= $rocMax) {   // 0008 這種當民國 8 年（1919）多半是錯的，不收
            return pubdate_fmt($roc + 1911, substr($d, 4, 2), substr($d, 6, 2) ?: null);
        }
    }
    if ($d[0] === '1' && strlen($d) >= 5) {
        $roc = (int) substr($d, 0, 3);
        if ($roc >= 100 && $roc <= $rocMax && (int) substr($d, 3, 2) >= 1 && (int) substr($d, 3, 2) <= 12) {
            return pubdate_fmt($roc + 1911, substr($d, 3, 2), substr($d, 5, 2) ?: null);
        }
    }
    // 民國 2 碼年（930501、9305…）：40～99 年、後面兩碼是合法月份
    $roc2 = (int) substr($d, 0, 2);
    $m2 = (int) substr($d, 2, 2);
    if ($roc2 >= 40 && $roc2 <= 99 && $m2 >= 1 && $m2 <= 12) {
        return pubdate_fmt($roc2 + 1911, substr($d, 2, 2), substr($d, 4, 2) ?: null);
    }
    return [null, null];
}
