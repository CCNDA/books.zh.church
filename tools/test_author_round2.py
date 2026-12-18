# -*- coding: utf-8 -*-
"""作者欄第二輪保留計畫的守門測試（Asana 1221186469359288，2026-12-18）。

例子都是 review/20261213-author-round2/ 裡的真實列（小雙 12/14 票上點名的那些）。
不連資料庫。用法（repo 根目錄）：python3 tools/test_author_round2.py
陰性對照：設 AR2_MODULE_DIR 指到「拿掉某一項守門」的副本，這支要變紅。
"""
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.environ.get('AR2_MODULE_DIR') or HERE)
import author_round2_plan as P  # noqa: E402

fails = []
count = 0


def check(cond, msg):
    global count
    count += 1
    if not cond:
        fails.append(msg)


def mk(*names, start=1):
    return [{'bpid': str(start + i), 'pid': str(900 + i), 'name': n, 'name_en': '',
             'zh': P.zh_core(n), 'en': P.en_core(n, '')} for i, n in enumerate(names)]


NOPAIR = {}

# ---- 守門① 貨號／出版雜訊 ----
for n in ['SRCCB77GTI4.605', 'SR77bible', 'SR37ARZ4.601',
          '李雋 Publisher: Impression Word Inpress Publication date: 2025-7-15 Size: 150*210*15 mm',
          '君士坦丁‧坎柏（Constantine R. Campbell） 288頁']:
    check(P.is_noise(n), f'守門① 應判雜訊：{n}')
for n in ['John R. Franke', 'Henry T.Blackaby', 'Arthur A. Just Jr', '聖經資源中心', '君士坦丁．坎伯 (Constantine R. Campbell)']:
    check(not P.is_noise(n), f'守門① 不該判雜訊：{n}')
r = mk('SRCCB77GTI4.605', '聖經資源中心')
check(P.pick_keeper(r)['name'] == '聖經資源中心', '守門① 保留名不能是雜訊')
d = P.decide('47183', mk('李雋', '李雋 Publisher: Impression Word Inpress Publication date: 2025-7-15 Size: 150*210*15 mm'), NOPAIR)
check(d[1] == '人工審' and '守門①雜訊' in d[2], f'守門① 47183 要轉人工審，實際 {d[1]} {d[2]}')
d = P.decide('58944', mk('君士坦丁．坎柏', '君士坦丁． 坎伯 (Constantine R. Campbell)', '君士坦丁．坎伯',
                         '君士坦丁‧坎柏（Constantine R. Campbell） 288頁', 'Constantine Campbell'), NOPAIR)
check(d[1] == '人工審' and '守門①雜訊' in d[2], f'守門① 58944（288頁）要轉人工審，實際 {d[1]} {d[2]}')

# ---- 守門② 不相交中文基底名／家族稱呼／生平句 ----
G2_POS = {
    '37668': ('約翰‧R‧弗蘭克', '約翰弗蘭克', '黃錫木 總', '約翰.R.弗蘭克John R. Franke', 'John Franke'),
    '39386': ('小賈斯特', '黃錫木 總', '小賈斯特Arthur A. Just Jr', 'Arthur Just Jr'),
    '38420': ('莊東傑', '莊東傑；一九五七年二月十八日出生於高雄市', '一九五七年二月十八日出生於高雄市'),
    '40824': ('布克比父子', '亨利布克比', 'Henry T.Blackaby', 'HENRY BLACKABY'),
    '42043': ('John and Paula Sandford', '約翰桑得福', '桑得福夫婦', 'John Paula Sandford'),
}
for bid, names in G2_POS.items():
    rows = mk(*names)
    hit = P.disjoint_bases(rows) or any(P.is_bio_or_group(x['name']) for x in rows)
    check(hit, f'守門② {bid} 應擋下')
for names in [('君士坦丁．坎柏', '君士坦丁．坎伯', 'Constantine Campbell'),
              ('亨利．布克比', '布克比', 'Henry Blackaby'),
              ('亨利布克比', 'Henry T.Blackaby', 'HENRY BLACKABY'),
              ('盧雲', '盧雲著 (Henri J.M.Nouwen)', 'Henri Nouwen'),
              ('符明勝', '符明勝牧師 編寫'),
              ('小賈斯特Arthur A. Just Jr', 'Arthur Just Jr')]:
    check(not P.mixed_in(mk(*names)), f'守門② 不該擋：{names}')
d = P.decide('40824', mk(*G2_POS['40824']), NOPAIR)
check(d[1] == '人工審' and '守門②混人' in d[2], f'守門② 40824 要轉人工審，實際 {d[1]} {d[2]}')
# 12/18 抽樣補的守門②：英文名不同人、書名號、英文 and、黏著譯者／繪者
G2_EXTRA = {
    '38131': ('金·華爾頓（Kim Walton）', '金．華爾頓 (John Walton'),
    '65890': ('根基', '《根基．親子》雜誌編輯部'),
    '61979': ('宋軍', '宋軍 主編 (Kevin Xiyi YAO and SONG Jun)'),
    '48263': ('狄更斯', '狄更斯  蒙特羅插圖'),
    '37689': ('傑克.海福德著 呂妙芬譯', '傑克．海福德'),
    '61246': ('艾德‧史福索（Ed Silvoso）', '艾德．史福索 原文作者： Ed Silvoso譯者： 連皓晴', 'Ed Silvoso'),
}
for bid, names in G2_EXTRA.items():
    d = P.decide(bid, mk(*names), NOPAIR)
    check(d[1] == '人工審' and '守門②混人' in d[2], f'守門② {bid} 要轉人工審，實際 {d[0]} {d[1]} {d[2]}')
check(P.en_conflict(mk('金·華爾頓（Kim Walton）', '金．華爾頓 (John Walton')), 'en_conflict Kim／John Walton')
check(not P.en_conflict(mk('Randy L. Maddox', 'Randy Maddox')), 'en_conflict 中間名縮寫不算不同人')

# ---- 守門③ 中文多人串接 ----
for n in ['馬有藻．張西平', '舒瑞允.沈有方', '華爾頓.麥修斯', '何翰庭..等等共16位', '胡燕青.麥樹堅等42位']:
    check(P.is_cn_multi(n), f'守門③ 應判多人串接：{n}')
for n in ['提摩太．凱勒', '亨利．布克比', '馬丁．路德', '君士坦丁．坎柏', '華德．凱瑟', '馬有藻']:
    check(not P.is_cn_multi(n), f'守門③ 不該判多人：{n}')
for n in ['陸可鐸(文)\\隆．迪西安尼(圖)', '陸可鐸(文)隆．迪西安尼(圖) (Max Lucado', '文：陸可鐸 圖：隆．迪西安尼']:
    check(P.is_cn_multi(n), f'守門③ 文／圖兩人一格：{n}')
for n in ['黃英杰 朱世平', '丁康黛 (Andrew Root & Kenda Creasy Dean)', '露易絲·莫爾斯 （Jennifer Bute ， Louise Morse）',
          '古普塔主編 (Scot McKnight、Nijay K. Gupta)', '華理克及但以理小組']:
    check(P.is_cn_multi(n), f'守門③ 12/18 抽樣補的多人：{n}')
for n in ['華理克 (Rick Warren)', '盧雲 Henri J. M. Nouwen', '徐瑞華 編 （Marvis Tsui）', '楊錫儒 牧師', '黃錫木 總',
          '湯姆．史蒂芬 (Tom A. Steffen)', '哈理遜 (R. K. Harrison)']:
    check(not P.is_cn_multi(n), f'守門③ 一個人不算：{n}')
d = P.decide('58412', mk('古倫神父（Anselm Grün）', '古倫神父叢書'), NOPAIR)
check(d[1] == '人工審' and '守門②混人' in d[2], f'守門② 58412 叢書要人工審，實際 {d[1]} {d[2]}')
d = P.decide('42553', mk('Suzanne Stabile)', 'Suzanne Stabile'), NOPAIR)
check(d[3] is not None and d[3]['name'] == 'Suzanne Stabile', f'保留名括號要成對，實際 {d[3] and d[3]["name"]}')
for n in ['陸可鐸', '陸可鐸(文)']:
    check(not P.is_cn_multi(n), f'守門③ 只有一個人不算：{n}')
d = P.decide('46701', mk('陸可鐸(文)\\隆．迪西安尼(圖)', '陸可鐸', '陸可鐸(文)\\隆．迪西安尼(圖) (Max Lucado / Ron DiCianni)'), NOPAIR)
check(d[1] in ('人工審', '不動') and d[3] is None, f'守門③ 46701 不能自動，實際 {d[0]} {d[1]}')
d = P.decide('37635', mk('馬有藻．張西平', '馬有藻'), NOPAIR)
check(d[1] == '人工審' and '守門③多人串接' in d[2], f'守門③ 37635 要轉人工審，實際 {d[1]} {d[2]}')
d = P.decide('44812', mk('何翰庭', '何翰庭..等等共16位'), NOPAIR)
check(d[1] == '人工審' and '守門③多人串接' in d[2], f'守門③ 44812 要轉人工審，實際 {d[1]} {d[2]}')

# ---- 守門④ 中文名對英文名要跨書驗證 ----
rows = mk('邱其玉', 'Randy L. Maddox')
check(P.classify(rows) == '中文名對英文名', '41642 分類應是中文名對英文名')
d = P.decide('41642', rows, NOPAIR)
check(d[1] == '人工審' and '守門④沒跨書驗證' in d[2], f'守門④ 41642 沒有別本書佐證要人工審，實際 {d[1]} {d[2]}')
d = P.decide('37600', mk('阿利亞佐貝爾諾蘭', 'Tim Dowley'), NOPAIR)
check(d[1] == '人工審' and '守門④沒跨書驗證' in d[2], f'守門④ 37600 要人工審，實際 {d[1]} {d[2]}')
only_self = {('小賈斯特', 'arthurjust'): {'12345'}}
d = P.decide('12345', mk('小賈斯特', 'Arthur Just Jr'), only_self)
check(d[1] == '人工審', f'守門④ 只有自己這本出現過不算跨書驗證，實際 {d[1]}')
other = {('小賈斯特', 'arthurjust'): {'12345', '39386'}}
d = P.decide('12345', mk('小賈斯特', 'Arthur Just Jr'), other)
check(d[1] == '自動留一個' and d[3]['name'] == '小賈斯特', f'守門④ 別本書同位置出現過要自動、留中文名，實際 {d[1]}')
other2 = {('馬文布克比', 'melvinblackaby'): {'40824', '50000'}}
d = P.decide('60000', mk('Melvin D.Blackaby', '馬文布克比'), other2)
check(d[1] == '自動留一個' and d[3]['name'] == '馬文布克比', f'守門④ 驗證過、最早匯入是英文也要留中文名，實際 {d[1]}')
pb = P.build_pair_books({('39386', '0'): mk('小賈斯特Arthur A. Just Jr'), ('12345', '0'): mk('小賈斯特', 'Arthur Just Jr')})
check(pb.get(('小賈斯特', 'arthurjust')) == {'39386'}, f'build_pair_books 只收同一列中英、不收跨列配對，實際 {pb.get(("小賈斯特", "arthurjust"))}')
d = P.decide('12345', mk('小賈斯特', 'Arthur Just Jr'), pb)
check(d[1] == '自動留一個', f'守門④ 別本書同一列有中英當證據要自動，實際 {d[1]} {d[2]}')
# 小布 12/18 反例：兩本書都是「王大明」一列＋「Grace Lin」一列（其實兩個人），不能互相驗證
ab = {('70001', '0'): mk('王大明', 'Grace Lin'), ('70002', '0'): mk('王大明', 'Grace Lin', start=11)}
pb2 = P.build_pair_books(ab)
for bid, rows2 in ab.items():
    d = P.decide(bid[0], rows2, pb2)
    check(d[1] == '人工審' and '守門④沒跨書驗證' in d[2], f'守門④ 兩本書跨列互證不算、{bid[0]} 要人工審，實際 {d[1]} {d[2]}')

# ---- 一般規則 ----
d = P.decide('1', mk('布克比', '亨利．布克比'), NOPAIR)
check(d[1] == '自動留一個' and d[3]['bpid'] == '1', '同人多寫法：留最早匯入')
d = P.decide('2', mk('盧雲著 (Henri J.M.Nouwen)', '盧雲'), NOPAIR)
check(d[0] == '帶角色字・同人' and d[1] == '自動留一個' and d[3]['name'] == '盧雲', f'帶角色字・同人：留沒黏角色字的，實際 {d[0]} {d[1]}')
d = P.decide('39545', mk('林永基長老', '林永基'), NOPAIR)
check(d[1] == '自動留一個' and d[3]['name'] == '林永基', f'保留名不帶稱謂，實際 {d[1]} {d[3] and d[3]["name"]}')
d = P.decide('48774', mk('麥樹堅', '麥樹堅和42位年輕寫作人'), NOPAIR)
check(d[0] == '一格多人' and d[1] == '不動', f'一格多人不動，實際 {d[0]} {d[1]}')
d = P.decide('37614', mk('杏樹筆耕小組策劃撰稿', '杏樹枝專欄小組'), NOPAIR)
check(d[1] in ('不動', '人工審') and d[3] is None, f'可能不同人不能自動，實際 {d[0]} {d[1]}')

print(f'{count - len(fails)}/{count} 通過')
for m in fails:
    print('  失敗：', m)
sys.exit(1 if fails else 0)
