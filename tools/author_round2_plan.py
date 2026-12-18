# -*- coding: utf-8 -*-
"""作者欄第二輪：同一本書同一作者位置掛兩個以上名字 → 產「保留計畫」（Asana 1221186469359288，2026-12-18）。

只讀資料庫副本，不改任何東西，也不產正式庫 SQL（方案等熊叔叔決定，見 review 資料夾 README）。
分類沿用 review/20261213-author-round2/author_round2_classify.py（五類分流），再加小雙 12/14 票上的 4 項守門：
  守門① 貨號／出版雜訊（SRCCB77GTI4.605、SR77bible、Publisher:／Size:、「288頁」）：不能當保留名、不能進 name_en；
         位置裡有雜訊就整個位置轉人工審。
  守門② 同組出現不相交的中文基底名（黃錫木總 對 約翰弗蘭克）、家族／多人稱呼（布克比父子、桑得福夫婦）、
         作者生平句（一九五七年二月十八日出生於高雄市）→ 轉人工審。
  守門③ 中文多人串接（馬有藻．張西平、舒瑞允.沈有方、華爾頓.麥修斯、等共16位、等42位）→ 轉人工審；
         西方音譯的中間點（提摩太．凱勒、亨利．布克比、馬丁．路德）不算。
  守門④ 中文名對英文名：只有「同一對中英名在別本書的同一位置也出現」（跨書驗證）才自動，其餘人工審。

決定：自動留一個／人工審／不動（一格多人、可能不同人 照小雙分流維持不自動）。
保留哪一個：不是雜訊的名字裡，先挑沒黏角色字的、再挑有中文的，最後取最早匯入（book_person_id 最小）。

用法（cora-lab）：python3 tools/author_round2_plan.py books_prod1218 輸出資料夾
"""
import collections
import csv
import os
import re
import subprocess
import sys

# ---- 以下五個函式照抄 review/20261213-author-round2/author_round2_classify.py（分流要跟 12/13 那份一致） ----
LABEL = re.compile(r'^\s*(作者|譯者|繪圖|繪者|編者|主編|著|編著|文|圖)[：:]\s*')
ROLE = re.compile(r'(導讀|導賞|繪圖|繪者|插畫|插圖|審訂|校訂|主編|編著|編譯|攝影|口述|整理|撰文|圖[：:]|文[：:]|譯者?|編者?|著|繪)')
CJK = re.compile(r'[㐀-鿿]')
TITLE = re.compile(r'(?<![A-Za-z])(?:ph\.?\s?d|th\.?\s?d|d\.?\s?min|dr|rev|prof|mr|mrs|ms|jr|sr|ed|eds|editor|trans|translator|author)(?![A-Za-z])\.?', re.I)


def has_role(name):
    return bool(LABEL.match(name) or ROLE.search(re.sub(r'[\(（].*?[\)）]', '', name)))


def multi(name):
    if '\\n' in name or '\n' in name:
        return True
    base = re.sub(r'[\(（].*?[\)）]', '', LABEL.sub('', name))
    if re.search(r'[&＆/／]|與|和|合著', base):
        return True
    if len([x for x in re.split(r'[,，、]', base) if CJK.search(x)]) >= 2:
        return True
    segs = [x for x in re.split(r'[.・．‧·]', base) if x.strip()]
    return len(segs) >= 3 and all(2 <= len(CJK.findall(x)) <= 4 and not re.search(r'[A-Za-z]', x) for x in segs)


def zh_core(name):
    n = re.sub(r'[\(（].*?[\)）]', '', LABEL.sub('', name))
    n = ROLE.sub('', n)
    return ''.join(CJK.findall(n))


def en_core(name, name_en=''):
    out = set()
    for s in [name, name_en]:
        s = TITLE.sub(' ', s or '')
        w = [x for x in re.findall(r'[A-Za-z]+', s) if len(x) > 1]
        if len(w) >= 1 and sum(len(x) for x in w) >= 4:
            out.add(''.join(w).lower())
    return out


def linked(a, b):
    za, zb = a['zh'], b['zh']
    if za and zb and min(len(za), len(zb)) >= 2 and (za in zb or zb in za):
        return True
    return bool(a['en'] & b['en'])
# ---- 照抄結束 ----


def classify(rows):
    """rows: [{'name','zh','en',...}] → 五類之一（跟 12/13 分流同一套判斷）"""
    names = [r['name'] for r in rows]
    if any(multi(n) for n in names):
        return '一格多人'
    parent = list(range(len(rows)))

    def find(i):
        while parent[i] != i:
            parent[i] = parent[parent[i]]
            i = parent[i]
        return i
    for i in range(len(rows)):
        for j in range(i + 1, len(rows)):
            if linked(rows[i], rows[j]):
                parent[find(i)] = find(j)
    one = len({find(i) for i in range(len(rows))}) == 1
    role = any(has_role(n) for n in names)
    zh_vs_en = (not one and any(r['zh'] and not r['en'] for r in rows)
                and any(r['en'] and not r['zh'] for r in rows))
    if role:
        return '帶角色字・同人' if one else '帶角色字・待看'
    return '同人多寫法' if one else '中文名對英文名' if zh_vs_en else '可能不同人'


# ---- 守門① 貨號／出版雜訊 ----
NOISE_KW = re.compile(r'publisher\s*[:：]|publication\s*date|size\s*[:：]|isbn|\d+\s*頁|\d+\s*pages?\b|出版日期|定價|裝訂', re.I)
# 沒有空白、英文字母和數字混在一起的一串（SRCCB77GTI4.605、SR77bible、SR37ARZ4.601）
NOISE_CODE = re.compile(r'(?<![A-Za-z0-9])(?=[A-Za-z0-9.\-]*[A-Za-z])(?=[A-Za-z0-9.\-]*\d)[A-Za-z0-9][A-Za-z0-9.\-]{3,}(?![A-Za-z0-9])')


def is_noise(name):
    return bool(NOISE_KW.search(name) or NOISE_CODE.search(name))


# ---- 守門② 不相交中文基底名、家族／多人稱呼、生平句 ----
GROUP_WORD = re.compile(r'父子|父女|母子|母女|夫婦|夫妻|兄弟|姊妹|姐妹|兄妹|姐弟|夫人與|伉儷|一家')
BIO_WORD = re.compile(r'出生|生於|畢業|現任|曾任|任教|牧養|[。；;]|[一二三四五六七八九〇零十百千]{2,}年|\d{4}\s*年')


def is_bio_or_group(name):
    z = zh_core(name)
    return bool(GROUP_WORD.search(name) or BIO_WORD.search(name) or len(z) > 12)


def disjoint_bases(rows):
    """同一位置裡有兩個中文基底名（各 ≥2 字）連一個字都不共用 → 混進別人"""
    zs = [r['zh'] for r in rows if len(r['zh']) >= 2]
    for i in range(len(zs)):
        for j in range(i + 1, len(zs)):
            if not set(zs[i]) & set(zs[j]):
                return True
    return False


# 12/18 抽樣補的（同屬守門②「混進別人／不是名字」）：
# 書名號／引號（《根基．親子》雜誌編輯部）、英文 and（Kevin Xiyi YAO and SONG Jun）
QUOTE_AND = re.compile(r'[《》〈〉「」『』“”"]|(?<![A-Za-z])and(?![A-Za-z])|叢書|系列', re.I)
HONOR = re.compile(r'牧師|長老|博士|教授|師母|傳道|院長|醫師|醫生|先生|女士|老師|神父|修女|主教|會督|弟兄|姊妹')
ROLE_LEFTOVER = set('寫作文圖等原著編譯繪者')


def en_conflict(rows):
    """兩列都有英文名、卻沒有一對互相包含（金·華爾頓 Kim Walton 對 金．華爾頓 John Walton）→ 不同人"""
    es = [r['en'] for r in rows if r['en']]
    for i in range(len(es)):
        for j in range(i + 1, len(es)):
            if not any(a in b or b in a for a in es[i] for b in es[j]):
                return True
    return False


def role_residue(rows):
    """黏角色字的那列，扣掉同位置乾淨名字後還剩 ≥2 個中文字（狄更斯  蒙特羅插圖、傑克.海福德著 呂妙芬譯）→ 黏著別人"""
    clean = [r['zh'] for r in rows if not has_role(r['name']) and len(r['zh']) >= 2]
    for r in rows:
        if not has_role(r['name']):
            continue
        inside = [c for c in clean if c in r['zh']]
        if not inside:
            continue
        rest = r['zh'].replace(max(inside, key=len), '', 1)
        rest = ''.join(ch for ch in HONOR.sub('', rest) if ch not in ROLE_LEFTOVER)
        if len(rest) >= 2:
            return True
    return False


def mixed_in(rows):
    return (disjoint_bases(rows) or en_conflict(rows) or role_residue(rows)
            or any(is_bio_or_group(r['name']) or QUOTE_AND.search(r['name']) for r in rows))


# ---- 守門③ 中文多人串接 ----
SURNAMES = set('王李張劉陳楊黃趙吳周徐孫馬朱胡郭何高林羅鄭梁謝宋唐許韓馮鄧曹彭曾蕭田董袁潘于蔣蔡余杜葉程蘇魏呂丁任沈姚盧姜崔鍾譚陸汪范金石廖賈夏韋方白鄒孟熊秦邱江尹薛閻段侯龍陶黎賀顧毛郝龔邵萬錢嚴覃武孔向湯麥舒華駱溫鄺岑翁區冼歐勞伍甘關莊游傅凌巫藍洪施詹賴簡卓連')
MANY_WORD = re.compile(r'等等|等人|等\s*\d+\s*位|共\s*\d+\s*位|\d+\s*位.{0,6}(作者|寫作人|作家)|等合著|等著|等編')


TEXT_PIC = re.compile(r'[\(（]\s*文\s*[\)）].*[\(（]\s*圖\s*[\)）]|[\(（]\s*圖\s*[\)）].*[\(（]\s*文\s*[\)）]|文\s*[：:].*圖\s*[：:]|圖\s*[：:].*文\s*[：:]')


PAREN = re.compile(r'[\(（]([^\)）]*)[\)）]?')
PAREN_MULTI = re.compile(r'[&＆、,，/／]|(?<![A-Za-z])and(?![A-Za-z])', re.I)


def _all_cn_names(segs):
    return len(segs) >= 2 and all(not re.search(r'[A-Za-z]', s) and 2 <= len(CJK.findall(s)) <= 4
                                  and len(CJK.findall(s)) == len(s) and s[0] in SURNAMES for s in segs)


def is_cn_multi(name):
    # 反斜線分隔（陸可鐸(文)\\隆．迪西安尼(圖)）、文／圖兩人一格、「及／暨」（華理克及但以理小組）（12/18 抽樣補）
    if MANY_WORD.search(name) or '\\' in name or TEXT_PIC.search(name) or re.search(r'[及暨]', name):
        return True
    # 括號裡好幾個人（丁康黛 (Andrew Root & Kenda Creasy Dean)、古普塔主編 (Scot McKnight、Nijay K. Gupta)）
    if any(PAREN_MULTI.search(p) for p in PAREN.findall(name)):
        return True
    base = re.sub(r'[\(（].*?[\)）]', '', LABEL.sub('', name))
    # 中間點或空白隔開的幾個華人名字（馬有藻．張西平、黃英杰 朱世平）
    return (_all_cn_names([x.strip() for x in re.split(r'[.・．‧·]+', base) if x.strip()])
            or _all_cn_names(base.split()))


# ---- 守門④ 中文名對英文名要跨書驗證 ----
def pairs_in_position(rows):
    """一個位置裡出現的（中文基底, 英文鍵）對：同一列同時有中英，或不同列一中一英"""
    out = set()
    for r in rows:
        if len(r['zh']) >= 2:
            for e in r['en']:
                out.add((r['zh'], e))
    zs = [r['zh'] for r in rows if len(r['zh']) >= 2]
    es = [e for r in rows for e in r['en']]
    for z in zs:
        for e in es:
            out.add((z, e))
    return out


def build_pair_books(positions):
    """positions: {(book_id, order): rows}（全部作者位置，含只有一個名字的）→ {(zh, en): {book_id,...}}"""
    pb = collections.defaultdict(set)
    for (book_id, _order), rows in positions.items():
        for p in pairs_in_position(rows):
            pb[p].add(book_id)
    return pb


def cross_validated(book_id, rows, pair_books):
    """只有中文的列、只有英文的列，都要各自在「別本書」找到同一對中英名；有一列找不到就不自動"""
    zh_only = [r for r in rows if len(r['zh']) >= 2 and not r['en']]
    en_only = [r for r in rows if r['en'] and not r['zh']]
    if not zh_only or not en_only:
        return False

    def ok(z, e):
        return bool(pair_books.get((z, e), set()) - {book_id})
    for r in zh_only:
        if not any(ok(r['zh'], e) for x in en_only for e in x['en']):
            return False
    for x in en_only:
        if not any(ok(r['zh'], e) for r in zh_only for e in x['en']):
            return False
    return True


AUTO_CATS = ('同人多寫法', '帶角色字・同人', '中文名對英文名')


def guards(book_id, rows, cat, pair_books):
    """回傳擋下的守門清單（空＝都過）"""
    hit = []
    if any(is_noise(r['name']) for r in rows):
        hit.append('守門①雜訊')
    if mixed_in(rows):
        hit.append('守門②混人')
    if any(is_cn_multi(r['name']) for r in rows):
        hit.append('守門③多人串接')
    if cat == '中文名對英文名' and not cross_validated(book_id, rows, pair_books):
        hit.append('守門④沒跨書驗證')
    return hit


def pick_keeper(rows):
    cand = [r for r in rows if not is_noise(r['name'])] or rows
    def unbalanced(n):
        return n.count('(') + n.count('（') != n.count(')') + n.count('）')
    cand.sort(key=lambda r: (has_role(r['name']), not CJK.search(r['name']), bool(HONOR.search(r['name'])),
                             unbalanced(r['name']), int(r['bpid'])))
    return cand[0]


def decide(book_id, rows, pair_books):
    """→ (分類, 決定, 守門, 保留列 or None, 理由)"""
    cat = classify(rows)
    if cat in ('一格多人', '可能不同人'):
        return cat, '不動', [], None, '照 12/16 分流：不自動合，等顯示層方案'
    if cat == '帶角色字・待看':
        return cat, '人工審', [], None, '帶角色字且連不成一組'
    hit = guards(book_id, rows, cat, pair_books)
    if hit:
        return cat, '人工審', hit, None, '、'.join(hit)
    k = pick_keeper(rows)
    why = '最早匯入' if int(k['bpid']) == min(int(r['bpid']) for r in rows) else '最早匯入那個黏角色字／只有英文／帶稱謂，改留下一個'
    if cat == '中文名對英文名':
        why += '；中英名在別本書同位置出現過（跨書驗證）'
    return cat, '自動留一個', [], k, why


def load(db):
    sql = ("SELECT bp.book_id, bp.role_order, bp.book_person_id, bp.person_id, p.name, IFNULL(p.name_en,'') "
           "FROM book_persons bp JOIN persons p USING(person_id) WHERE bp.role='author' "
           "ORDER BY bp.book_id, bp.role_order, bp.book_person_id")
    raw = subprocess.run(['sudo', '-n', 'mariadb', '--default-character-set=utf8mb4', '-N', '-B', db, '-e', sql],
                         capture_output=True, text=True, check=True).stdout
    pos = collections.OrderedDict()
    for line in raw.splitlines():
        book_id, order, bpid, pid, name, name_en = (line.split('\t') + [''] * 6)[:6]
        pos.setdefault((book_id, order), []).append({'bpid': bpid, 'pid': pid, 'name': name, 'name_en': name_en,
                                                     'zh': zh_core(name), 'en': en_core(name, name_en)})
    return pos


CATS = ['同人多寫法', '帶角色字・同人', '帶角色字・待看', '中文名對英文名', '可能不同人', '一格多人']


def main(db, out_dir):
    os.makedirs(out_dir, exist_ok=True)
    pos = load(db)
    pair_books = build_pair_books(pos)
    plan = []
    for (book_id, order), rows in pos.items():
        if len(rows) < 2:
            continue
        cat, dec, hit, keep, why = decide(book_id, rows, pair_books)
        others = [r for r in rows if keep is None or r['bpid'] != keep['bpid']]
        plan.append([book_id, 'author', order, cat, dec, '、'.join(hit),
                     keep['bpid'] if keep else '', keep['pid'] if keep else '', keep['name'] if keep else '',
                     ' ｜ '.join(f"{r['bpid']}:{r['pid']}:{r['name']}" for r in others), why])
    with open(os.path.join(out_dir, 'plan.tsv'), 'w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f, delimiter='\t')
        w.writerow(['book_id', 'role', 'role_order', '分類', '決定', '守門', '保留_book_person_id', '保留_person_id',
                    '保留名字', '其他寫法(book_person_id:person_id:名字)', '理由'])
        w.writerows(plan)

    books_all = {r[0] for r in plan}
    auto_books = {r[0] for r in plan if r[4] == '自動留一個'}
    left_books = {r[0] for r in plan if r[4] != '自動留一個'}
    lines = [f'資料庫 {db}；作者位置掛 2 個以上名字：位置 {len(plan)}、書 {len(books_all)}', '',
             '分類\t位置\t書\t自動留一個\t人工審\t不動']
    for c in CATS:
        rs = [r for r in plan if r[3] == c]
        n = collections.Counter(r[4] for r in rs)
        lines.append(f"{c}\t{len(rs)}\t{len({r[0] for r in rs})}\t{n['自動留一個']}\t{n['人工審']}\t{n['不動']}")
    g = collections.Counter(h for r in plan for h in r[5].split('、') if h)
    lines += ['', '守門擋下（一個位置可能中好幾項）'] + [f'{k}\t{v}' for k, v in sorted(g.items())]
    lines += ['', f'顯示上會變的書（至少一個位置自動留一個）\t{len(auto_books)}',
              f'套用前：有並列名字的書\t{len(books_all)}',
              f'套用後：還有並列名字的書（剩人工審／不動的位置）\t{len(left_books)}',
              f"保留的不是最早匯入那個的位置\t{sum(1 for r in plan if r[4] == '自動留一個' and r[10].startswith('最早匯入那個'))}"]
    with open(os.path.join(out_dir, 'summary.txt'), 'w', encoding='utf-8') as f:
        f.write('\n'.join(lines) + '\n')
    print('\n'.join(lines))


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
