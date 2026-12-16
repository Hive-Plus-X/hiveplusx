# 資料に聞く (server/kb.php) のデータを作る

HPX-note の「資料に聞く」は、`hpx/data/kb/kb.json` の中だけから答えます。
このフォルダの `kb_web.py` と `kb_build.py` で、日本養蜂協会のウェブサイトのページと PDF から `kb.json` を作ります。

入れる範囲 (2026-12-01 TARO 決定「協会が作った情報だけ」): 一般向けのウェブページ、養蜂マニュアル・手引書、講習会資料・質疑応答、
養蜂振興法と農林水産省の通知、薬剤の留意事項 (国の通知)、協会の調査報告書など。
入れないもの: 会員限定のページ、名簿 (個人の名前があるため)、申込書・様式、商品の案内・カタログ・メーカーの資料、
古い版 (同じ手引書の前の年度の版)、ほかのサイトの PDF。

- `docs.json` … 取り込む資料の一覧 (資料名・年・PDF の URL)。資料を足すときはここに1つ足す。
  - `year` は発行の年 (表紙・奥付の年月から)。答えで「新しい資料を優先」するのに使います。
  - `title` は出典にそのまま出ます。
- `kb_web.py` … 協会サイトのページ一覧 (サイトマップ) から本文を保存し、docs.json の web の項目 (kind=web) を作り直す。入れないページは EXCLUDE。
- `kb_build.py` … PDF を1ページずつ文章にして、資料名・年・ページ番号を付ける。文字が画像のページは tesseract (日本語) で読み取る。

## 作り方

```sh
pip install pymupdf
# 文字が画像の PDF (養蜂マニュアルⅡなど) も読むなら: apt install tesseract-ocr tesseract-ocr-jpn
mkdir pdf
# docs.json の url の PDF を pdf/ に file の名前 (01.pdf など) で保存する
mkdir web
python3 kb_web.py docs.json web            # ウェブページ (1ページ1秒ずつ間をあけて取る)
python3 kb_build.py docs.json pdf kb.json ocr_cache web
```

できた `kb.json` をサーバーの `hpx/data/kb/kb.json` にアップロードします。

## 気をつけること

- PDF と `kb.json` (PDF の文章) は協会の著作物なので、GitHub には入れません。
- 協会のサイトは更新されるので、ときどき作り直す (新しい PDF は docs.json に足す)。
- 協会のサイト: 養蜂マニュアル https://beekeeping.or.jp/council/manual/ ・手引書 https://beekeeping.or.jp/council/tebikisho/
- 文字が画像のページの読み取り (OCR) には読みまちがいがあります。答えの出典のページで確かめてください。

## GitHub に入れない資料を足す (docs_extra.json)

公開されていない資料 (会報など、発行元の了解を得て使うもの) は、`docs.json` とは別の一覧 `docs_extra.json` に書きます。
この一覧と PDF は GitHub に入れず、作る人の手元だけに置きます。

```json
{
 "publisher": "発行元の名前",
 "docs": [
  {"id": "k01", "file": "k01.pdf", "title": "〇〇会報 No.1", "year": 2018, "url": "", "from": "", "page_offset": 0}
 ]
}
```

- `url` を空にすると、答えの出典は「〇〇会報 No.1（2018年）5ページ」の文字だけになり、PDF へのリンクは出ません (PDF の中身は見せない)。
- `page_offset` を書くと、印刷のページ番号を「PDF の何枚目 + page_offset」にします (表紙が1ページ目なら 0)。書かなければページの端の数字から読み取ります。
- `id` は docs.json の資料と重ならない名前にします。
- 一覧のいちばん外に `"intro": "…"` を書くと、「質問をする」の上の説明文がその文になります (資料の名前を説明文に出したいとき)。

```sh
python3 kb_build.py docs.json,docs_extra.json pdf kb.json ocr_cache web
```
