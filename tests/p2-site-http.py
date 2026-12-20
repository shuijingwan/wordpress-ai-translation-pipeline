#!/usr/bin/env python3
"""Verify the isolated frontend through real Host-specific HTTP requests."""
import argparse
import http.client
import json
from pathlib import Path
import re
from urllib.parse import quote, urlsplit
from xml.etree import ElementTree


def check(condition, label):
    if not condition:
        raise AssertionError(label)
    print('PASS', label)


def locations(body):
    root = ElementTree.fromstring(body)
    # Image extension loc elements legitimately use the shared media Host.
    namespace = 'http://www.sitemaps.org/schemas/sitemap/0.9'
    return [node.text for node in root.findall(f'./*/{{{namespace}}}loc')]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('manifest_log')
    parser.add_argument('--port', default=8765, type=int)
    parser.add_argument('--evidence-directory', type=Path)
    args = parser.parse_args()
    manifest = json.loads(next(line[9:] for line in
                          Path(args.manifest_log).read_text().splitlines()
                          if line.startswith('MANIFEST ')))
    hosts = {'zh': 'www.swq-p2.test', 'en': 'en.swq-p2.test', 'ja': 'ja.swq-p2.test'}
    labels = {'zh': ('zh-CN', 'zh_CN', '关于我', '中文页脚', '永夜', '搜索'),
              'en': ('en-US', 'en_US', 'About', 'English footer', 'Yongye', 'Search'),
              'ja': ('ja', 'ja_JP', 'プロフィール', '日本語フッター', '永夜', '検索')}

    def fetch(lang, path, label):
        conn = http.client.HTTPConnection('127.0.0.1', args.port, timeout=20)
        conn.request('GET', path, headers={'Host': hosts[lang]})
        response = conn.getresponse()
        body = response.read().decode('utf-8')
        status = response.status
        conn.close()
        check(status == 200, f'{lang} {label} HTTP 200 (got {status})')
        if args.evidence_directory:
            (args.evidence_directory / f'http-{lang}-{label}.html').write_text(body)
        return body

    def page(lang, path, label, other_languages=True):
        body = fetch(lang, path, label)
        html_lang, og, menu, footer, title, search = labels[lang]
        check(f'<html lang="{html_lang}"' in body and
              f'property="og:locale" content="{og}"' in body, f'{lang} {label} locale')
        check(menu in body and footer in body and title in body and search in body and
              all(labels[other][3] not in body for other in hosts if other != lang),
              f'{lang} {label} localized navigation/footer/title/search')
        if lang == 'ja':
            check('aria-label="言語"' in body and 'aria-label="Languages"' not in body,
                  f'{lang} {label} switcher accessibility label localized')
        if label != 'search':
            check(f'rel="canonical" href="http://{hosts[lang]}{path}"' in body,
                  f'{lang} {label} self-canonical')
        if other_languages:
            for other in hosts:
                check(re.search(r'rel="alternate" href="http://' + re.escape(hosts[other]) +
                                r'/[^"]*" hreflang="' + other + '"', body),
                      f'{lang} {label} hreflang {other}')
                if other != lang and label in {'home', 'article', 'about', 'privacy'}:
                    check('tepll-pll-language-switcher-item-' + other in body,
                          f'{lang} {label} actual switcher links {other}')
        return body

    for lang in hosts:
        page(lang, '/', 'home')
        page(lang, f'/about-{lang}/', 'about')
        page(lang, f'/privacy-{lang}/', 'privacy')
        term = {'zh': '系列', 'en': 'Series', 'ja': 'シリーズ'}[lang]
        body = page(lang, '/?s=' + quote(term), 'search')
        check(f'{term} 1' in body and f'{term} 2' in body, f'{lang} search returns localized articles')
        index = locations(fetch(lang, '/sitemap_index.xml', 'sitemap'))
        check(all(urlsplit(u).hostname == hosts[lang] for u in index), f'{lang} sitemap index host isolation')
        for entry in ['post', 'page', 'category', 'post_tag', 'series', 'series_group']:
            endpoint = f'/{entry}-sitemap.xml'
            check('http://' + hosts[lang] + endpoint in index, f'{lang} sitemap includes {entry}')
            sitemap_body = fetch(lang, endpoint, entry + '-sitemap')
            urls = locations(sitemap_body)
            check(all(urlsplit(u).hostname == hosts[lang] for u in urls), f'{lang} {entry} sitemap host isolation')
            if entry == 'post':
                image_urls = ElementTree.fromstring(sitemap_body).findall(
                    './/{http://www.google.com/schemas/sitemap-image/1.1}loc')
                check(any(urlsplit(node.text).hostname == 'media.swq-p2.test' for node in image_urls),
                      f'{lang} image sitemap uses shared media domain')
                article_id = manifest['articles']['1'][lang]
                article_url = next(u for u in urls if u.endswith(f'/{article_id}/'))
                article = page(lang, urlsplit(article_url).path, 'article')
                check(f'{term} 1' in article, f'{lang} article body')
                check('http://media.swq-p2.test/wp-content/uploads/p2-public-fixture.png' in article,
                      f'{lang} actual featured image shares public media Host')
                if lang == 'ja':
                    check('alt="手動設定の画像"' in article, 'Japanese manual media alternative text')
            elif entry in {'category', 'post_tag', 'series'}:
                relevant = [u for u in urls if urlsplit(u).path not in ('/', '/category/uncategorized/')]
                check(bool(relevant), f'{lang} {entry} archive present')
                # WordPress may encode non-ASCII paths.
                fetch(lang, quote(urlsplit(relevant[-1]).path, safe='/%'), entry + '-archive')
    untranslated = page('zh', f'/2026/12/01/{manifest["untranslated"]}/', 'untranslated', False)
    check('hreflang="ja"' not in untranslated and 'hreflang="en"' not in untranslated,
          'untranslated post has no incorrect alternates')
    check('tepll-pll-language-switcher-item-ja' not in untranslated and
          'tepll-pll-language-switcher-item-en' not in untranslated,
          'untranslated post hides unavailable language links')
    untranslated_ja = page('ja', f'/2026/12/01/{manifest["untranslated_ja"]}/', 'untranslated-ja', False)
    check('このページの翻訳はありません。' in untranslated_ja and
          'hreflang="zh"' not in untranslated_ja and 'hreflang="en"' not in untranslated_ja,
          'Japanese unavailable-translation message and alternates localized')
    media = http.client.HTTPConnection('127.0.0.1', args.port, timeout=20)
    media.request('GET', '/wp-content/uploads/p2-public-fixture.png',
                  headers={'Host': 'media.swq-p2.test'})
    response = media.getresponse()
    body = response.read()
    media.close()
    check(response.status == 200 and body.startswith(b'\x89PNG\r\n\x1a\n'),
          'shared media Host serves actual image bytes')


if __name__ == '__main__':
    main()
