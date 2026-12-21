"""Tecman（新加坡）爬蟲的簡轉繁與簡繁標記（Asana 1221580339963112，小芯 12/22 回 R-faye-1218-03）
用法（在 crawler/ 目錄）：python3 ../tests/test_tecman_parse.py   全過 exit 0；沒裝 OpenCC 時 exit 1
不連網：直接餵字串給 common.to_tw()／tecman_crawler.apply_script()。"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import common
import tecman_crawler as t

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"：得到 {got!r}，應為 {want!r}"))
    fail += not ok

if common._CC is None:
    print("  ✗ 沒裝 OpenCC，簡轉繁測不了")
    sys.exit(1)

print("共用函式搬到 common（小芯：不要 import ccsg_crawler，它一載入就建 session）")
for fn in ("looks_hans", "fix_surname_fan", "s2t", "to_tw"):
    check(f"common.{fn} 存在", callable(getattr(common, fn, None)), True)
import ccsg_crawler as c
check("ccsg_crawler.to_tw 就是 common.to_tw（只留一份）", c.to_tw is common.to_tw, True)
check("tecman_crawler.to_tw 就是 common.to_tw", t.to_tw is common.to_tw, True)

def rec_of(name):
    r = {"name_raw": name}
    if t.HAN.search(name):
        r["title"] = name
    return t.apply_script(r)

print("商品名稱的簡繁標記決定 is_hans")
check("SIMP（拼音書名）⇒ 簡體", rec_of("CUV CHINESE BIBLE 793 SIMP BLUE")["is_hans"], True)
check("Simplif 截斷 ⇒ 簡體", rec_of("CUV Chinese Study Bible Qi Dao Ben Simplif 820")["is_hans"], True)
check("(Simplified Script) ⇒ 簡體", rec_of("CUV (Simplified Script), NIV, Chinese/English Bilingual Bible")["is_hans"], True)
check("TRAD ⇒ 繁體", rec_of("CUV GIANT TRAD HC CROSS REF CSB112-LR  QI DAO BEN FORMAT")["is_hans"], False)
check("Traditional ⇒ 繁體", rec_of("CUV Qi Dao Index Traditional 520")["is_hans"], False)
check("SIMP、TRAD 都有 ⇒ 不靠標記（拼音轉不到字 ⇒ 否）", rec_of("CUV SIMP TRAD PARALLEL")["is_hans"], False)
check("TRADE 不算 TRAD", rec_of("CUV CHINESE BIBLE TRADE EDITION")["is_hans"], False)
check("SIMPLE 不算 SIMP", rec_of("SIMPLE CHINESE PRAYERS")["is_hans"], False)

print("有漢字的書名照 ccsg 規則轉繁，原文存 hans")
r = rec_of("圣经．新普及译本．新旧约全书．精装．简体 Chinese Hardcover Bible")
check("簡體書名轉繁", r["title"], "聖經．新普及譯本．新舊約全書．精裝．簡體 Chinese Hardcover Bible")
check("原文存 hans", r.get("hans", {}).get("title"), "圣经．新普及译本．新旧约全书．精装．简体 Chinese Hardcover Bible")
check("「简体」標記 ⇒ 簡體", r["is_hans"], True)
check("name_raw 保留原文不轉", r["name_raw"], "圣经．新普及译本．新旧约全书．精装．简体 Chinese Hardcover Bible")
r = rec_of("标 竿人生 RICK WARREN THE PURPOSE DRIVEN LIFE (CHINESE)")
check("沒標記但書名簡體 ⇒ 轉繁", r["title"], "標 竿人生 RICK WARREN THE PURPOSE DRIVEN LIFE (CHINESE)")
check("沒標記但書名簡體 ⇒ 簡體", r["is_hans"], True)
r = rec_of("怎麼辦? - Billy Graham 葛培理 (Paperback)")
check("繁體書名不動", r["title"], "怎麼辦? - Billy Graham 葛培理 (Paperback)")
check("繁體書名 ⇒ 不是簡體", r["is_hans"], False)
check("繁體書名不留 hans", "hans" in r, False)

print("拼音書名沒標記：原樣留著")
r = rec_of("HUN YIN DE YI YI TIMOTHY KELLER MEANING OF MARRIAGE")
check("沒有 title", "title" in r, False)
check("不是簡體", r["is_hans"], False)

print(f"\n{'全過' if not fail else f'失敗 {fail} 項'}")
sys.exit(1 if fail else 0)
