#!/usr/bin/env python3
"""Actual W3TC Disk Enhanced cache / translated visibility in the marked fixture."""
import argparse
import http.client
import json
from pathlib import Path
import subprocess
import time
from urllib.parse import urlsplit


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('php')
    p.add_argument('fixture')
    p.add_argument('--port', type=int, default=8765)
    args = p.parse_args()
    root = Path(args.fixture).resolve()
    script = Path(__file__).with_name('p2-cache-transition.php').resolve()

    def command(mode, source=None):
        cmd = [args.php, str(script), str(root), mode]
        if source is not None:
            cmd.append(str(source))
        return json.loads(subprocess.check_output(cmd, text=True))

    def cache_file(url):
        parts = urlsplit(url)
        return (root / 'wp-content/cache/page_enhanced' / parts.hostname /
                parts.path.strip('/') / '_index_slash.html')

    def fetch(url, ja):
        parts = urlsplit(url)
        conn = http.client.HTTPConnection('127.0.0.1', args.port, timeout=20)
        conn.request('GET', parts.path, headers={'Host': parts.hostname})
        response = conn.getresponse()
        body = response.read().decode()
        conn.close()
        assert response.status == 200, (response.status, url)
        assert ('hreflang="ja"' in body) == ja, ('stale public alternate', url, ja)
        assert 'hreflang="zh"' in body and 'hreflang="en"' in body, url
        cached = cache_file(url)
        assert cached.exists(), ('actual Disk Enhanced cache missing', url)
        assert ('hreflang="ja"' in cached.read_text()) == ja, ('stale disk page', url, ja)
        print('PASS', url, 'Japanese public alternate:', ja, 'actual disk page')

    def verify_purge(site, expected):
        peers = [site[lang] for lang in ('zh', 'en')]
        for url in peers:
            cached = cache_file(url)
            assert not cached.exists(), ('active translated page not purged', url)
            print('PASS exact active cache purged', url, flush=True)
        # Disk Enhanced intentionally serves _old bytes for up to 30 seconds.
        # Wait only for this native grace period, never force a full purge.
        deadline = time.monotonic() + 40
        while True:
            old_paths = [Path(str(cache_file(url)) + '_old') for url in peers]
            if all(not path.exists() or time.time() - path.stat().st_mtime >= 31
                   for path in old_paths):
                break
            assert time.monotonic() < deadline, 'W3TC old-page grace did not expire'
            time.sleep(1)
        for url in peers:
            fetch(url, expected)

    site = command('create')
    source = site['source']
    for lang in ('zh', 'en'):
        fetch(site[lang], False)
    command('draft', source)
    verify_purge(site, False)
    target = command('publish', source)
    verify_purge(site, True)
    fetch(target['ja'], True)
    command('withdraw', source)
    verify_purge(site, False)


if __name__ == '__main__':
    main()
