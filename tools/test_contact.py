"""Local PHP + SMTP integration tests. Never connects to an external mail server.
Run: python tools/test_contact.py --php C:/path/to/php.exe
Sandbox and PHP temp files live in the active Hermes profile scratch directory.
"""
import argparse
import email
import email.policy
import http.client
import json
import os
from pathlib import Path
import shutil
import socket
import socketserver
import subprocess
import tempfile
import threading
import time
import unittest
from urllib.parse import urlencode

ROOT = Path(__file__).resolve().parents[1]
SCRATCH = Path.home() / 'AppData/Local/hermes/profiles/great-britain/cache/scratch'
CAPTURE = []
REJECT = False

class Sink(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b'220 localhost test-only SMTP\r\n')
        envelope = []
        while True:
            line = self.rfile.readline()
            if not line:
                break
            command = line.upper()
            if command.startswith(b'DATA'):
                if REJECT:
                    self.wfile.write(b'550 test-only rejection\r\n')
                    continue
                self.wfile.write(b'354 End with dot\r\n')
                data = []
                while True:
                    chunk = self.rfile.readline()
                    if chunk in (b'.\r\n', b'', b'.\n'):
                        break
                    data.append(chunk[1:] if chunk.startswith(b'..') else chunk)
                CAPTURE.append({'envelope': envelope[:], 'data': b''.join(data).decode('utf-8', 'replace')})
                self.wfile.write(b'250 captured locally\r\n')
            elif command.startswith(b'QUIT'):
                self.wfile.write(b'221 bye\r\n')
                break
            else:
                envelope.append(line.decode().strip())
                self.wfile.write(b'250 OK\r\n')

class ContactTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        SCRATCH.mkdir(parents=True, exist_ok=True)
        cls.sandbox = Path(tempfile.mkdtemp(prefix='pro-wrenchers-contact-', dir=SCRATCH))
        for name in ('contact.php', 'config.sample.php', 'thanks.html'):
            if (ROOT / name).exists():
                shutil.copy2(ROOT / name, cls.sandbox / name)
        cls.sink = socketserver.ThreadingTCPServer(('127.0.0.1', 0), Sink)
        cls.sink.daemon_threads = True
        threading.Thread(target=cls.sink.serve_forever, daemon=True).start()
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            cls.port = sock.getsockname()[1]
        cls.log = open(cls.sandbox / 'php.log', 'w', encoding='utf-8')
        env = os.environ.copy()
        env.update(TMPDIR=str(cls.sandbox), TEMP=str(cls.sandbox), TMP=str(cls.sandbox))
        cls.process = subprocess.Popen([PHP, '-n', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'SMTP=127.0.0.1', '-d', 'smtp_port='+str(cls.sink.server_address[1]), '-d', 'sys_temp_dir='+str(cls.sandbox), '-S', '127.0.0.1:'+str(cls.port), '-t', str(cls.sandbox)], stdout=cls.log, stderr=cls.log, env=env)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', cls.port), timeout=.1):
                    break
            except OSError:
                time.sleep(.05)
        else:
            raise RuntimeError('PHP server did not start')

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate()
        cls.process.wait(timeout=10)
        cls.sink.shutdown()
        cls.sink.server_close()
        cls.log.close()
        (ROOT / 'tools/contact-sink-capture.json').write_text(json.dumps(CAPTURE, indent=2), encoding='utf-8')
        print('Sandbox logs:', cls.sandbox)

    def setUp(self):
        global REJECT
        REJECT = False
        CAPTURE.clear()
        for p in self.sandbox.glob('pw-contact-*'):
            p.unlink()
        self.config()

    def config(self, to='quotes@example.test', sender='forms@example.test', limit=20):
        (self.sandbox / 'config.php').write_text("<?php return " + "['MAIL_TO'=>" + repr(to) + ",'MAIL_FROM'=>" + repr(sender) + ",'MAIL_FROM_NAME'=>'Pro Wrenchers','SUBJECT_PREFIX'=>'Website quote','RATE_LIMIT_PER_HOUR'=>" + str(limit) + '];', encoding='utf-8')

    def request(self, method='POST', accept='application/json', **changes):
        fields = dict(name='Local Test', email='customer@example.test', phone='705-259-2101', vehicle='2018 Honda Civic', service='Brake service', message='Please quote brake inspection.\nLocal sink test only.', website='', ts=str(int(time.time())-10))
        fields.update(changes)
        conn = http.client.HTTPConnection('127.0.0.1', self.port, timeout=10)
        conn.request(method, '/contact.php', urlencode(fields) if method == 'POST' else None, {'Accept': accept, 'Content-Type': 'application/x-www-form-urlencoded'})
        res = conn.getresponse()
        result = (res.status, dict(res.getheaders()), res.read().decode())
        conn.close()
        return result

    def test_01_missing_config_fails_closed(self):
        (self.sandbox / 'config.php').unlink()
        status, _, body = self.request()
        self.assertEqual(status, 503)
        self.assertIn('(705) 259-2101', body)
        self.assertFalse(json.loads(body)['ok'])
        self.assertEqual(CAPTURE, [])

    def test_02_sample_empty_addresses_fail_closed(self):
        shutil.copy2(ROOT / 'config.sample.php', self.sandbox / 'config.php')
        self.assertEqual(self.request()[0], 503)
        self.assertEqual(CAPTURE, [])

    def test_03_get_rejected(self):
        status, headers, _ = self.request(method='GET')
        self.assertEqual(status, 405)
        self.assertEqual(headers['Allow'], 'POST')
        self.assertEqual(CAPTURE, [])

    def test_04_valid_request_captured_locally(self):
        status, _, body = self.request()
        self.assertEqual(status, 200)
        self.assertTrue(json.loads(body)['ok'])
        self.assertEqual(len(CAPTURE), 1)
        msg = email.message_from_string(CAPTURE[0]['data'], policy=email.policy.default)
        self.assertEqual(msg['To'], 'quotes@example.test')
        self.assertEqual(str(msg['From']), 'Pro Wrenchers <forms@example.test>')
        self.assertEqual(msg['Reply-To'], 'customer@example.test')
        self.assertEqual(str(msg['Subject']), 'Website quote')
        self.assertIsNone(msg['Bcc'])
        self.assertEqual(msg.get_content_type(), 'text/plain')
        payload = msg.get_content()
        for value in ('Name: Local Test', 'Phone: 705-259-2101', 'Vehicle: 2018 Honda Civic', 'Service: Brake service', 'Local sink test only.'):
            self.assertIn(value, payload)
        self.assertTrue(any('MAIL FROM:<forms@example.test>' in item for item in CAPTURE[0]['envelope']))
        self.assertTrue(any('RCPT TO:<quotes@example.test>' in item for item in CAPTURE[0]['envelope']))

    def test_05_invalid_email_no_capture(self):
        self.assertEqual(self.request(email='not-an-email')[0], 422)
        self.assertEqual(CAPTURE, [])

    def test_06_honeypot_fake_success_no_capture(self):
        self.assertEqual(self.request(website='spam.example')[0], 200)
        self.assertEqual(CAPTURE, [])

    def test_07_too_fast_fake_success_no_capture(self):
        self.assertEqual(self.request(ts=str(int(time.time())))[0], 200)
        self.assertEqual(CAPTURE, [])

    def test_08_name_injection_stays_in_body(self):
        self.assertEqual(self.request(name='Alice\r\nBcc: victim@example.test')[0], 200)
        self.assertEqual(len(CAPTURE), 1)
        msg = email.message_from_string(CAPTURE[0]['data'], policy=email.policy.default)
        self.assertIsNone(msg['Bcc'])
        self.assertIn('Name: Alice Bcc: victim@example.test', msg.get_content())
        self.assertEqual(sum('RCPT TO:' in x for x in CAPTURE[0]['envelope']), 1)

    def test_09_email_injection_rejected(self):
        self.assertEqual(self.request(email='customer@example.test\r\nBcc: victim@example.test')[0], 422)
        self.assertEqual(CAPTURE, [])

    def test_10_no_js_redirect_after_local_capture(self):
        status, headers, _ = self.request(accept='text/html')
        self.assertEqual(status, 303)
        self.assertEqual(headers['Location'], 'thanks.html')
        self.assertEqual(len(CAPTURE), 1)

    def test_11_missing_required_fields(self):
        for field in ('name', 'email', 'phone', 'message'):
            with self.subTest(field=field):
                self.assertEqual(self.request(**{field: ''})[0], 422)
        self.assertEqual(CAPTURE, [])

    def test_12_limits_and_array_input(self):
        for changes in ({'name': 'n'*121}, {'message': 'm'*5001}, {'phone': 'bad-phone'}, {'name[]': 'array'}):
            with self.subTest(changes=str(changes)[:30]):
                self.assertEqual(self.request(**changes)[0], 422)
        self.assertEqual(CAPTURE, [])

    def test_13_rate_limit(self):
        self.config(limit=1)
        self.assertEqual(self.request()[0], 200)
        status, headers, _ = self.request()
        self.assertEqual(status, 429)
        self.assertEqual(headers['Retry-After'], '3600')
        self.assertEqual(len(CAPTURE), 1)

    def test_14_transport_failure_is_honest(self):
        global REJECT
        REJECT = True
        status, _, body = self.request()
        self.assertEqual(status, 503)
        self.assertFalse(json.loads(body)['ok'])
        self.assertEqual(CAPTURE, [])

    def test_15_config_header_or_envelope_injection(self):
        for value in ('forms@example.test -Xattack', 'forms@example.test\r\nBcc: victim@example.test', '-attack@example.test'):
            self.config(sender=value)
            self.assertEqual(self.request()[0], 503)
        self.assertEqual(CAPTURE, [])

    def test_16_no_js_failure_is_not_redirect(self):
        shutil.copy2(ROOT / 'config.sample.php', self.sandbox / 'config.php')
        status, headers, body = self.request(accept='text/html')
        self.assertEqual(status, 503)
        self.assertNotIn('Location', headers)
        self.assertIn('tel:+17052592101', body)
        self.assertEqual(CAPTURE, [])

    def test_17_no_timestamp_supports_plain_html(self):
        self.assertEqual(self.request(ts='')[0], 200)
        self.assertEqual(len(CAPTURE), 1)

if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--php', required=True)
    args, remaining = parser.parse_known_args()
    PHP = args.php
    unittest.main(argv=[__file__] + remaining, verbosity=2)
