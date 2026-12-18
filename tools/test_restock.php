<?php
declare(strict_types=1);
/** 重匯更新 availability 規則單元測試（不連資料庫）：php tools/test_restock.php [lib 路徑]（Asana 1221265923846737） */
require $argv[1] ?? __DIR__ . '/lib_restock.php';
require_once __DIR__ . '/lib_title.php';

$ok = $bad = 0;
function t(string $name, bool $cond, string $info = ''): void { global $ok, $bad; if ($cond) { $ok++; echo "  ✓ $name\n"; } else { $bad++; echo "  ✗ $name $info\n"; } }
function pf(?string $av, string $mt = 'print'): array { return ['media_type' => $mt, 'availability' => $av]; }
/** 用真的 strip_title_promo → strip_title_stock 走一遍（跟 import.php map_record 同一條路） */
function run(string $source, string $title, array $formats, bool $ebook = false): array {
    $ts = strip_title_stock(strip_title_promo($title)['clean']);
    return restock_ops($source, $ts['stock'], (bool) $ts['hold'], $ebook, $formats);
}
function apply(array $formats, array $ops): array { foreach ($ops as $o) $formats[$o['format_id']]['availability'] = $o['new']; return $formats; }

// 規則 2：備註拿掉 → NULL；加上備註 → 寫進去
$o = run('elim', '火魚(中英對照)', [11 => pf('OutOfStock')]);
t('備註拿掉：OutOfStock → NULL', $o === [['format_id' => 11, 'old' => 'OutOfStock', 'new' => null]], json_encode($o));
$o = run('elim', '在愛裏建造', [12 => pf('Discontinued')]);
t('備註拿掉：Discontinued → NULL（不寫 InStock）', $o === [['format_id' => 12, 'old' => 'Discontinued', 'new' => null]], json_encode($o));
$o = run('mezu', '火魚(中英對照)--缺貨', [13 => pf(null)]);
t('新加備註：NULL → OutOfStock', $o === [['format_id' => 13, 'old' => null, 'new' => 'OutOfStock']], json_encode($o));
$o = run('elim', '(已斷版)佳美腳蹤 3', [14 => pf('OutOfStock')]);
t('缺貨改斷版：OutOfStock → Discontinued', $o === [['format_id' => 14, 'old' => 'OutOfStock', 'new' => 'Discontinued']], json_encode($o));
$o = run('pctpress', '(斷版)上帝之城（中冊）', [15 => pf(null)]);
t('pctpress 走備註這條路', $o === [['format_id' => 15, 'old' => null, 'new' => 'Discontinued']], json_encode($o));

// 沒變就不動、跑兩次第二次 0 筆
t('值一樣：0 筆', run('elim', '火魚--缺貨', [16 => pf('OutOfStock')]) === []);
t('都沒有備註、原本 NULL：0 筆', run('elim', '火魚', [17 => pf(null)]) === []);
$f = [18 => pf('Discontinued')];
$f = apply($f, run('elim', '在愛裏建造', $f));
t('冪等：套用後再跑 0 筆', run('elim', '在愛裏建造', $f) === [] && $f[18]['availability'] === null);

// 規則 1：工具管的來源，重匯一個都不變（小布要求的測試）
foreach (AVAIL_TOOL_SOURCES as $src) {
    $formats = [21 => pf('Discontinued'), 22 => pf('InStock'), 23 => pf(null), 24 => pf('OutOfStock')];
    $changed = 0;
    foreach (['沒有備註的書名', '有備註的書名--缺貨', '(絕版)有備註的書名', '愛是永不絕版'] as $title) {
        $after = apply($formats, run($src, $title, $formats));
        foreach ($formats as $fid => $v) if ($after[$fid]['availability'] !== $v['availability']) $changed++;
    }
    t("工具管的來源 {$src}：重匯後 availability 一個都不變", $changed === 0, "changed={$changed}");
}
t('清單是 cclm、ustiendao', AVAIL_TOOL_SOURCES === ['cclm', 'ustiendao']);
t('pctpress 不在清單（4 筆 Discontinued 是備註寫的）', !in_array('pctpress', AVAIL_TOOL_SOURCES, true));

// 規則 3：hold → 維持原值
$o = run('elim', '愛是永不絕版', [31 => pf('OutOfStock')]);
t('hold（可能是書名本身）：不動', $o === [], json_encode($o));
$o = run('elim', '(絕版特價)某書', [32 => pf('Discontinued')]);
t('hold（括號裡還有別的字）：不動', $o === [], json_encode($o));

// 電子書、非紙本價格列不動
t('電子書紀錄：不動', run('grace', '某書--缺貨', [41 => pf(null, 'ebook')], true) === []);
$o = run('grace', '某本書(絕版)', [42 => pf(null, 'print'), 43 => pf(null, 'ebook')]);
t('只動 print 那一列', $o === [['format_id' => 42, 'old' => null, 'new' => 'Discontinued']], json_encode($o));
t('沒有價格列：0 筆', run('elim', '某本書(絕版)', []) === []);

// 促銷詞在前面也認得到備註（跟 map_record 同順序：先剝促銷再剝庫存）
$o = run('elim', '某本好書--缺貨(特價)', [51 => pf(null)]);
t('促銷詞在尾巴＋缺貨：照樣寫 OutOfStock', $o === [['format_id' => 51, 'old' => null, 'new' => 'OutOfStock']], json_encode($o));
$o = run('elim', '某本好書(新書79折)(絕版)', [52 => pf(null)]);
t('促銷詞在中間＋絕版：照樣寫 Discontinued', $o === [['format_id' => 52, 'old' => null, 'new' => 'Discontinued']], json_encode($o));

echo "\n{$ok} 過、{$bad} 敗\n";
exit($bad ? 1 : 0);
