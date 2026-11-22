"""Read-only Compose regression matrix; never creates services.

Run: python3 -m unittest discover -s tests/Deployment -p 'test_*.py' -v
Requires Docker Compose v2 (config only; no Engine access needed).
"""
import itertools
import json
import os
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[2]
FILES = ('compose.yaml', 'compose.prod.yaml', 'compose.local.yaml')
REQUIRED = '/run/commerce-hub/admin-auth-required'
ALLOWED = '/run/commerce-hub/local-admin-open'


class AdminAuthComposeTest(unittest.TestCase):
    def test_all_file_orders(self):
        env = os.environ.copy()
        env.update(ADMIN_USER='matrix-admin', ADMIN_PASSWORD_HASH='matrix-placeholder',
                   SYMFONY_DECRYPTION_SECRET='matrix-placeholder',
                   POSTGRES_USER='matrix', POSTGRES_PASSWORD='matrix', POSTGRES_DB='matrix')
        for count in range(1, len(FILES) + 1):
            for files in itertools.permutations(FILES, count):
                with self.subTest(files=files):
                    command = ['docker', 'compose', '--project-directory', str(ROOT),
                               '--env-file', '/dev/null']
                    for name in files:
                        command.extend(('-f', str(ROOT / name)))
                    result = subprocess.run(command + ['config', '--format', 'json'],
                                            env=env, capture_output=True, text=True, timeout=30)
                    if files == ('compose.prod.yaml',):
                        self.assertNotEqual(0, result.returncode)
                        continue
                    # Do not print resolved environment/configuration on failure.
                    self.assertEqual(0, result.returncode, 'Compose model invalid')
                    services = json.loads(result.stdout)['services']
                    app = services['app']
                    if files == ('compose.yaml', 'compose.prod.yaml'):
                        # Only supported production order: base, then production.
                        self.assertEqual('prod', app['environment']['APP_ENV'])
                        self.assertEqual('0', app['environment']['APP_DEBUG'])
                        self.assertEqual('protected', app['environment']['ADMIN_AUTH_MODE'])
                        self.assertFalse(services['postgres'].get('ports'))
                    if files == ('compose.prod.yaml', 'compose.yaml'):
                        # Authentication stays closed, but this is NOT production.
                        self.assertEqual('dev', app['environment']['APP_ENV'])
                    mounts = {mount['target']: mount for mount in app.get('volumes', [])}
                    protected = any(name != 'compose.local.yaml' for name in files)
                    self.assertEqual(protected, REQUIRED in mounts)
                    if protected:
                        self.assertTrue(mounts[REQUIRED]['read_only'])
                        self.assertEqual('bind', mounts[REQUIRED]['type'])
                        self.assertEqual(str(ROOT / 'docker/admin-auth-required'), mounts[REQUIRED]['source'])
                        self.assertTrue((ROOT / 'docker/admin-auth-required').is_file())
                    else:
                        self.assertEqual('local-open', app['environment']['ADMIN_AUTH_MODE'])
                        self.assertTrue(mounts[ALLOWED]['read_only'])
                    if files[-1] == 'compose.local.yaml' and protected:
                        # Hostile merge remains local-open: deny marker must survive it.
                        self.assertEqual('local-open', app['environment']['ADMIN_AUTH_MODE'])
                        self.assertIn(REQUIRED, mounts)


if __name__ == '__main__':
    unittest.main()
