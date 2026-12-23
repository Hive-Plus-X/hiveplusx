#!/usr/bin/env python3
"""「質問をする」(server/kb.php) で使う Hive Plus X 自身の資料のデータを作る。

情報サイト (site/) のページと、よくある質問 (site/help_knowledge.md) を、見出しごとに区切った文章にして
server/kb/hpx_kb.json に書き出す。HPX の資料は自分たちで作ったもの (CC BY) なので GitHub に入れ、
HPX-Server に最初から入れて配る。サーバーの data/kb/kb.json (養蜂の資料、配布しない) とは別のファイル。

使い方 (リポジトリのいちばん上のフォルダで):
  pip install beautifulsoup4
  python3 tools/kb/kb_hpx.py site server/kb/hpx_kb.json

サイトのページを直したら、これを実行して server/kb/hpx_kb.json も作り直し、一緒に PR に入れる。
"""
import json
import re
import sys
import unicodedata
from datetime import datetime, timezone
from pathlib import Path

from bs4 import BeautifulSoup, NavigableString, Tag

SITE_URL = 'https://hiveplusx.com/'
# 取り込むページ (ファイル, 資料名)。資料名は出典にそのまま出る
PAGES = [
    ('index.html', 'Hive Plus X トップ'),
    ('system.html', 'HPX のしくみ'),
    ('app.html', '養蜂管理アプリ HPX-note の紹介・使い方ガイド'),
    ('install.html', '導入ガイド'),
    ('app-setup.html', 'アプリ導入マニュアル'),
    ('sensor-setup.html', 'センサー導入マニュアル'),
    ('server.html', 'サーバー導入マニュアル'),
    ('devices.html', '機器をつくる'),
    ('device-core.html', 'HPX-Core の作り方'),
    ('device-w.html', 'HPX-W の作り方'),
    ('device-th.html', 'HPX-TH の作り方'),
    ('device-f.html', 'HPX-F の作り方'),
    ('device-cam.html', 'HPX-CAM の作り方'),
    ('device-commercial.html', '市販のセンサー'),
    ('policy.html', 'オープンソース方針'),
]
FAQ_MD = ('help_knowledge.md', 'よくある質問', 'faq.html')   # (ファイル, 資料名, リンク先のページ)
CHUNK_MAX = 3000   # 1つの区切りの長さの上限 (長い節は分ける)
CHUNK_MIN = 120    # これより短い区切りは前の区切りにつなげる
DROP = ['script', 'style', 'svg', 'header', 'footer', 'nav', 'noscript', 'template', 'form', 'button', 'iframe']
HEADS = {'h1', 'h2', 'h3', 'h4', 'summary'}
BLOCKS = {'p', 'li', 'tr', 'div', 'section', 'details', 'table', 'ul', 'ol', 'dl', 'dt', 'dd', 'figcaption', 'pre', 'br'}


def norm(s: str) -> str:
    s = unicodedata.normalize('NFKC', s)
    s = re.sub(r'[ \t\u3000]+', ' ', s)
    s = re.sub(r' *\n[ \n]*', '\n', s)
    return s.strip()


def split_long(t: str) -> list:
    """長い文章を、行の切れ目で CHUNK_MAX までに分ける"""
    if len(t) <= CHUNK_MAX:
        return [t]
    out, cur = [], ''
    for line in t.split('\n'):
        if cur and len(cur) + len(line) + 1 > CHUNK_MAX:
            out.append(cur)
            cur = ''
        cur = (cur + '\n' + line) if cur else line
    if cur:
        out.append(cur)
    return out


def chunks_html(path: Path) -> list:
    """ページを見出し (h1〜h4・details の summary) ごとに区切る。[(節の名前, リンクの #id, 文章), ...]"""
    soup = BeautifulSoup(path.read_text(encoding='utf-8'), 'html.parser')
    for tag in soup.find_all(DROP):
        tag.decompose()
    for tag in soup.find_all(attrs={'hidden': True}):
        tag.decompose()
    for tag in soup.find_all(attrs={'aria-hidden': 'true'}):
        tag.decompose()
    body = soup.body or soup
    out = []
    cur = {'s': '', 'a': '', 't': []}
    last_id = ['']

    def flush():
        t = norm(''.join(cur['t']))
        if t:
            out.append([cur['s'], cur['a'], t])

    def walk(n):
        if isinstance(n, NavigableString):
            if n.__class__.__name__ == 'NavigableString':
                cur['t'].append(re.sub(r'\s+', ' ', str(n)))
            return
        if not isinstance(n, Tag):
            return
        if n.get('id'):
            last_id[0] = n['id']
        name = n.name.lower()
        if name in HEADS:
            flush()
            title = norm(n.get_text(' '))
            anchor = n.get('id') or (n.parent.get('id') if name == 'summary' and n.parent is not None else '') or last_id[0]
            cur['s'], cur['a'], cur['t'] = title, anchor or '', [title + '\n']
            return
        if name in ('td', 'th'):
            cur['t'].append(' | ')
        for c in n.children:
            walk(c)
        if name in BLOCKS:
            cur['t'].append('\n')

    walk(body)
    flush()
    return merge(out)


def merge(out: list) -> list:
    res = []
    for s, a, t in out:
        if res and len(t) < CHUNK_MIN:
            res[-1][2] += '\n' + t
            continue
        res.append([s, a, t])
    final = []
    for s, a, t in res:
        for part in split_long(t):
            final.append((s, a, part))
    return final


def chunks_md(path: Path) -> list:
    """help_knowledge.md を「## 」「### 」の見出しごとに区切る (<!-- --> の説明は除く)"""
    text = re.sub(r'<!--.*?-->', '', path.read_text(encoding='utf-8'), flags=re.S)
    out = []
    cur = None
    for line in text.split('\n'):
        m = re.match(r'^#{2,3}\s+(.*)', line)
        if m:
            if cur:
                out.append(cur)
            title = re.sub(r'^Q\.\s*', '', m.group(1).strip())
            cur = [title, '', title + '\n']
            continue
        if cur is None:
            cur = ['', '', '']
        cur[2] += line + '\n'
    if cur:
        out.append(cur)
    return merge([[s, a, norm(t)] for s, a, t in out if norm(t)])


def main():
    if len(sys.argv) < 3:
        print(__doc__)
        sys.exit(1)
    site = Path(sys.argv[1])
    dst = Path(sys.argv[2])
    year = datetime.now(timezone.utc).year
    docs, pages = [], []

    def add(did, title, url, chunks):
        for i, (s, a, t) in enumerate(chunks, 1):
            pages.append({'d': did, 'p': i, 'n': '', 's': s, 'a': a, 't': t})
        docs.append({'id': did, 'kind': 'hpx', 'title': title, 'year': year, 'url': url, 'pages': len(chunks)})

    for f, title in PAGES:
        p = site / f
        if not p.is_file():
            print('ない:', p, file=sys.stderr)
            continue
        add('hpx-' + p.stem, title, SITE_URL + f, chunks_html(p))
    f, title, link = FAQ_MD
    if (site / f).is_file():
        add('hpx-faq', title, SITE_URL + link, chunks_md(site / f))
    kb = {
        'built': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'publisher': 'Hive Plus X',
        'docs': docs,
        'pages': pages,
    }
    dst.parent.mkdir(parents=True, exist_ok=True)
    dst.write_text(json.dumps(kb, ensure_ascii=False, separators=(',', ':')), encoding='utf-8')
    print(f'{dst}: 資料 {len(docs)}・区切り {len(pages)}・{dst.stat().st_size // 1024} KB')


if __name__ == '__main__':
    main()
