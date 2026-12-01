#!/usr/bin/env python3
"""協会サイトのウェブページを取り込む (kb_build.py の前に使う)。

サイトマップ (WordPress の page-sitemap.xml) からページの一覧を取り、本文 (<article>) を html/ に保存して、
docs.json の web の項目 (kind=web) を作り直す。PDF の項目はそのまま残す。

使い方:
  python3 kb_web.py docs.json 保存するフォルダ

入れないページ (EXCLUDE): 会員限定・寄付・会員サービス (商品の案内) など。2026-12-01 TARO 決定「協会が作った情報だけ」。
"""
import json
import re
import sys
import time
import html as H
import urllib.request

SITE = 'https://beekeeping.or.jp'
SITEMAP = SITE + '/page-sitemap.xml'
EXCLUDE = re.compile(r'/(membersonly|membersservices|donation|r8_kumamoto_donation|blog)/|/council/manual/council/downloadform/')
UA = {'User-Agent': 'HPX-note-kb/1.0 (+https://hiveplusx.com)'}
MIN_CHARS = 150   # 本文がこれより短いページ (リンクだけのページなど) は入れない


def get(url):
    req = urllib.request.Request(url, headers=UA)
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read().decode('utf-8', 'replace')


def body_text(s):
    m = re.search(r'<article[^>]*>(.*?)</article>', s, re.S)
    b = m.group(1) if m else s
    b = re.sub(r'(?s)<(script|style|noscript|nav|form)[^>]*>.*?</\1>', '', b)
    b = re.sub(r'(?i)<br\s*/?>|</(p|div|h[1-6]|li|tr|table|dd|dt)>', '\n', b)
    b = re.sub(r'(?i)</t[dh]>', ' ', b)
    b = H.unescape(re.sub(r'<[^>]+>', '', b))
    b = '\n'.join(x.strip() for x in b.splitlines() if x.strip())
    return b


def title_of(s):
    m = re.search(r'<h1[^>]*>(.*?)</h1>', s, re.S) or re.search(r'<title>(.*?)</title>', s, re.S)
    t = H.unescape(re.sub(r'<[^>]+>', '', m.group(1))) if m else ''
    return re.split(r'\s*[|｜]\s*', t.strip())[0].strip()


def main():
    docs_json, out = sys.argv[1], sys.argv[2]
    meta = json.load(open(docs_json, encoding='utf-8'))
    sm = get(SITEMAP)
    pages = re.findall(r'<loc>([^<]+)</loc>\s*<lastmod>([^<]+)</lastmod>', sm)
    web = []
    for i, (url, mod) in enumerate(pages, 1):
        if EXCLUDE.search(url):
            continue
        s = get(url)
        time.sleep(1)   # 協会のサーバーに負担をかけないように
        t = body_text(s)
        ls = t.split('\n')
        if title_of(s) in ls:   # 先頭のパンくず (ホーム > …) を外す
            t = '\n'.join(ls[ls.index(title_of(s)):])
        if len(''.join(t.split())) < MIN_CHARS:
            continue
        name = 'w%03d.html' % i
        open(f'{out}/{name}', 'w', encoding='utf-8').write(t)
        web.append({'id': 'w%03d' % i, 'kind': 'web', 'file': name, 'title': title_of(s), 'year': int(mod[:4]),
                    'updated': mod[:10], 'url': url, 'from': url})
        print(name, title_of(s), mod[:10], len(t), file=sys.stderr)
    meta['docs'] = [d for d in meta['docs'] if d.get('kind') != 'web'] + web
    json.dump(meta, open(docs_json, 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
    print(f'web {len(web)} ページ', file=sys.stderr)


if __name__ == '__main__':
    main()
