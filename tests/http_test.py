"""HTTP checks use no database, API credentials, or real user data."""
import http.cookiejar
import os
import re
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request
import urllib.parse

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None

class HttpChecks(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        cls.url = f'http://127.0.0.1:{port}'
        cls.log = tempfile.TemporaryFile()
        env = {k: v for k, v in os.environ.items() if not k.startswith('DB_')}
        cls.server = subprocess.Popen([PHP, '-S', f'127.0.0.1:{port}', 'tools/dev-router.php'], cwd=ROOT, env=env, stdout=cls.log, stderr=cls.log)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=.2): return
            except OSError:
                if cls.server.poll() is not None: break
                time.sleep(.05)
        cls.server.terminate()
        cls.server.wait(timeout=5)
        cls.log.close()
        raise RuntimeError('PHP development server failed to start')

    @classmethod
    def tearDownClass(cls):
        cls.server.terminate()
        cls.server.wait(timeout=5)
        cls.log.close()

    def request(self, path, data=None):
        opener = urllib.request.build_opener(NoRedirect())
        try:
            response = opener.open(self.url + path, data=data, timeout=5)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.code, response.headers, response.read().decode()

    def test_repository_data_is_not_served(self):
        for path in ['/.git/config', '/.env', '/.env.example', '/users.json', '/synote.sql', '/config/database.php', '/lib/csrf.php', '/README.md']:
            with self.subTest(path=path):
                status, _, _ = self.request(path)
                self.assertEqual(status, 404)

    def test_post_without_csrf_is_rejected_before_database_access(self):
        path = '/login.php' if ROOT.name == 'BATTY-NOTE' else '/index.php'
        status, _, body = self.request(path, b'username=test&password=test')
        self.assertEqual(status, 403)
        self.assertIn('Invalid form token', body)

    def test_unauthenticated_access(self):
        path = '/dashboard.php' if ROOT.name == 'BATTY-NOTE' else '/admin_dashboard.php' if ROOT.name == 'Code-Hub' else '/hod_check_defaulter.php'
        status, headers, _ = self.request(path)
        self.assertEqual(status, 302)
        self.assertIn(headers['Location'], ['login.php', 'index.php'])

    def test_login_or_configuration_failure(self):
        cookies = http.cookiejar.CookieJar()
        client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies))
        with client.open(self.url + '/index.php') as response:
            body = response.read().decode()
            self.assertEqual(response.code, 200)
        token = re.search(r'name="csrf_token" value="([^"]+)"', body).group(1)
        data = urllib.parse.urlencode({'csrf_token': token, 'username': 'test',
                                      'password': 'test', 'role': 'admin'}).encode()
        with self.assertRaises(urllib.error.HTTPError) as error:
            client.open(self.url + '/index.php', data=data)
        self.assertEqual(error.exception.code, 503)
        message = error.exception.read().decode()
        self.assertNotIn('Stack trace', message)
        self.assertNotIn('DB_PASSWORD', message)

if __name__ == '__main__':
    unittest.main(verbosity=2)
