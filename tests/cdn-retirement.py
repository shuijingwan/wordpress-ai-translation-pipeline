#!/usr/bin/env python3
"""Run in a disposable offline checkout. No real WP-Cron, provider SDK or credentials."""
import ast
import fcntl
import json
import os
from pathlib import Path
import shlex
import subprocess
import sys
import tempfile
import unittest

TOOLS = Path(__file__).resolve().parents[1] / 'tools'


class Retirement(unittest.TestCase):
    def test_cron_and_old_entrypoints(self):
        with tempfile.TemporaryDirectory() as tmp:
            ops = Path(tmp)
            (ops / 'history-cdn-purge.py').write_text("raise RuntimeError('retired consumer invoked')\n")
            for mode in ('history', 'auto'):
                prefix = mode + '-cdn'
                (ops / (prefix + '-state.json')).write_text('{"offset":0}')
                for pos, state in enumerate(('sent', 'success', 'prepared', 'submitted')):
                    batch = {'offset': pos, 'providers': {'cloudflare': {'state': state}}}
                    (ops / ('%s-batch-%04d.json' % (prefix, pos))).write_text(json.dumps(batch))

            # Only the site root and interpreter are substituted. Leave the wrapper logic intact.
            source = (TOOLS / 'history-cron-wrapper.sh').read_text()
            self.assertNotRegex(source.lower(), 'cdn|python|purge|curl|wget')
            site = ops / 'fixture'
            site.mkdir()
            php = site / 'php'
            php.write_text('#!/bin/sh\n[ "$#" = 1 ] && [ "$1" = wp-cron.php ] || exit 89\n'
                           'umask >> calls\nexit "$CRON_STATUS"\n')
            php.chmod(0o700)
            source = source.replace('/data/wwwroot/www.shuijingwanwq.com', shlex.quote(str(site)))
            self.assertIn('exec /usr/local/php/bin/php wp-cron.php', source)
            wrapper = ops / 'wrapper'
            wrapper.write_text(source.replace('/usr/local/php/bin/php', shlex.quote(str(php))))
            lock = ops / 'cron.lock'
            lock.touch()
            launch = ['flock', '-n', str(lock), 'bash', str(wrapper)]

            def inventory():
                return {p.name: (p.stat().st_mtime_ns, p.read_bytes()) for p in ops.iterdir() if p.is_file()}

            before = inventory()
            with lock.open() as held:
                fcntl.flock(held, fcntl.LOCK_EX)
                self.assertNotEqual(0, subprocess.run(launch + [tmp]).returncode)
                self.assertFalse((site / 'calls').exists())
            for status, args in ((0, [tmp]), (31, [tmp]), (0, []), (0, [tmp])):
                result = subprocess.run(launch + args, env=dict(os.environ, CRON_STATUS=str(status)))
                self.assertEqual(status, result.returncode)
            self.assertEqual(['0077'] * 4, (site / 'calls').read_text().splitlines())
            self.assertEqual(before, inventory())

            runner = TOOLS / 'history-cdn-purge.py'
            manifest = TOOLS / 'history-cdn-manifest.php'
            # Never invoke a restored consumer against any real resources.
            self.assertFalse(any(isinstance(node, (ast.Import, ast.ImportFrom))
                                 for node in ast.walk(ast.parse(runner.read_text()))))
            for mode in ([], ['auto'], ['history']):
                for args in ([sys.executable, '-IB', str(runner), tmp, 'xx'] + mode,
                             ['php', '-n', str(manifest), 'xx', '0'] + mode):
                    proc = subprocess.run(args, cwd=tmp, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
                    self.assertNotEqual(0, proc.returncode)
                    self.assertIn(b'RETIRED_BY_POLICY', proc.stderr)
                    self.assertIn(b'NO_BACKFILL', proc.stderr)
                    self.assertFalse(proc.stdout)
            self.assertEqual(before, inventory())


if __name__ == '__main__':
    unittest.main()
