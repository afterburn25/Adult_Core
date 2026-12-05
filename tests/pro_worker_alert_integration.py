"""Disposable Pro install, database and real SMTP worker-alert acceptance."""

import http.cookiejar
import html
import json
import os
import pathlib
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

from smtp_delivery_integration import Server as SmtpServer, State as SmtpState

SOURCE = pathlib.Path(__file__).resolve().parents[1]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, new_url):
        return None


def main():
    if os.environ.get('AC_TEST_DB_CONFIRM') != 'YES_THIS_IS_A_DISPOSABLE_DATABASE':
        raise SystemExit('Refusing worker alert integration without disposable DB confirmation.')
    with tempfile.TemporaryDirectory(prefix='adult-core-pro-worker-alert-') as tmp:
        root = pathlib.Path(tmp) / 'Adult_Core'
        shutil.copytree(SOURCE, root)
        # Exercise the same admission path as an installed Pro package: private
        # media storage plus a live token-authenticated loopback capability agent.
        (root / 'storage').chmod(0o700)
        agent_token = secrets.token_urlsafe(42)
        env = dict(os.environ, AFTERBURN_PRO_AGENT_TOKEN=agent_token)
        agent = subprocess.Popen(
            [sys.executable, str(root / 'scripts' / 'pro-agent-demo.py')], env=env,
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        fixture = ['php', 'tests/mysql_http_fixture.php']
        smtp = None
        thread = None
        server = None
        setup = False
        try:
            for _ in range(50):
                if agent.poll() is not None:
                    raise AssertionError('Pro fixture agent exited')
                try:
                    request = urllib.request.Request(
                        'http://127.0.0.1:8787/v1/status',
                        headers={'Authorization': 'Bearer ' + agent_token})
                    with urllib.request.urlopen(request, timeout=0.3) as response:
                        if json.load(response).get('status') == 'ok':
                            break
                except OSError:
                    time.sleep(0.1)
            else:
                raise AssertionError('Authenticated Pro fixture agent unavailable')
            subprocess.check_call(fixture + ['setup-pro'], cwd=root, env=env)
            setup = True
            with socket.socket() as sock:
                sock.bind(('127.0.0.1', 0))
                port = sock.getsockname()[1]
            server = subprocess.Popen(
                ['php', '-S', f'127.0.0.1:{port}', '-t', 'public', 'public/router.php'],
                cwd=root, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            opener = urllib.request.build_opener(
                NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

            def request(path, data=None):
                payload = urllib.parse.urlencode(data).encode() if data is not None else None
                try:
                    response = opener.open(f'http://127.0.0.1:{port}{path}', data=payload, timeout=8)
                except urllib.error.HTTPError as error:
                    response = error
                with response:
                    return response.status, response.read().decode('utf-8', errors='replace')

            for _ in range(50):
                try:
                    code, login = request('/admin/login')
                    if code == 200:
                        break
                except OSError:
                    time.sleep(0.1)
            else:
                raise AssertionError('Disposable Pro HTTP server did not start')
            token = re.search(r'name="csrf" value="([a-f0-9]{64})"', login)
            ensure(token is not None, 'Pro login must include CSRF')
            code, _ = request('/admin/login', {'csrf': token.group(1),
                'email': 'owner@example.test', 'password': 'strong-example-admin-password'})
            ensure(code == 303, 'Pro owner must authenticate')
            code, setup_page = request('/admin/setup')
            setup_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', setup_page)
            ensure(code == 200 and setup_token is not None,
                   'Installed Pro setup must expose an authenticated migration action')
            code, setup_result = request('/admin/setup', {'csrf': setup_token.group(1)})
            setup_main = re.search(r'<main[^>]*>(.*?)</main>', setup_result, re.DOTALL)
            setup_detail = html.unescape(re.sub(
                r'\s+', ' ', re.sub(r'<[^>]+>', ' ', setup_main.group(1) if setup_main else setup_result)
            )).strip()[:1000]
            ensure(code == 303,
                   'Installed Pro administrator setup must apply migrations; '
                   f'HTTP {code}: {setup_detail}')

            state = SmtpState()
            smtp = SmtpServer(('127.0.0.1', 0), state)
            thread = threading.Thread(target=smtp.serve_forever, daemon=True)
            thread.start()
            smtp_port = smtp.server_address[1]
            email = root / 'config' / 'email.php'
            email.write_text(
                "<?php return ['enabled'=>true,'base_url'=>'https://members.example.test',"
                "'from'=>'accounts@example.test','transport'=>'smtp','worker_alerts'=>["
                "'enabled'=>true,'minimum_interval_seconds'=>300],'smtp'=>["
                f"'host'=>'127.0.0.1','port'=>{smtp_port},'encryption'=>'none',"
                "'username'=>'fixture-user','password'=>'fixture-password','timeout'=>3]];",
                encoding='utf-8')
            email.chmod(0o600)

            subprocess.check_call(
                ['php', 'tests/pro_worker_alert_fixture.php', 'fail'], cwd=root, env=env)
            warning = json.loads(subprocess.check_output(
                ['php', 'scripts/check-creator-video-worker-alert.php', '--dispatch'], cwd=root,
                env=env, text=True))
            ensure(warning.get('attempted') is True and warning.get('accepted') is True
                   and warning.get('kind') == 'warning' and warning.get('diagnostic_state') == 'failed',
                   'Production alert CLI must deliver a retained warning; safe result: '
                   + json.dumps(warning, sort_keys=True))
            warning_mail = wait_for_mail(state, 'Adult Core Pro video worker needs attention', 0)
            ensure('To: owner@example.test' in warning_mail
                   and 'Diagnostic state: failed' in warning_mail
                   and 'Consecutive worker failures: 1' in warning_mail
                   and '/admin/pro-video-worker' in warning_mail
                   and 'fixture-user' not in warning_mail and 'fixture-password' not in warning_mail,
                   'Warning mail must be redacted and addressed only to an active manager')
            before = message_count(state)
            repeated = json.loads(subprocess.check_output(
                ['php', 'scripts/check-creator-video-worker-alert.php', '--dispatch'], cwd=root,
                env=env, text=True))
            ensure(repeated.get('suppressed') is True and repeated.get('attempted') is False
                   and message_count(state) == before,
                   'Unchanged warning must be suppressed during the configured cooldown')
            persisted = json.loads(subprocess.check_output(
                ['php', 'tests/pro_worker_alert_fixture.php', 'state'], cwd=root, env=env, text=True))
            ensure(persisted.get('active') is True and persisted.get('last_result') == 'accepted'
                   and persisted.get('last_accepted_at') is not None
                   and persisted.get('delivery_failures') == 0,
                   'Accepted warning state must persist in the installed database')

            code, page = request('/admin/pro-video-worker')
            ensure(code == 200 and 'Email alerts' in page and 'Warning currently retained' in page
                   and 'accepted' in page and 'owner@example.test' not in page
                   and '127.0.0.1' not in page and 'fixture-user' not in page
                   and 'fixture-password' not in page,
                   'Administrator diagnostics must expose only redacted persisted alert state')
            code, exported = request('/admin/pro-video-worker?format=json')
            report = json.loads(exported) if code == 200 else {}
            ensure(report.get('alert_delivery', {}).get('warning_active') is True
                   and report.get('alert_delivery', {}).get('provider_delivery_verified') is False
                   and 'owner@example.test' not in exported and '127.0.0.1' not in exported
                   and 'fixture-user' not in exported and 'fixture-password' not in exported,
                   'Redacted JSON must retain limitations and exclude recipients and SMTP credentials')

            subprocess.check_call(
                ['php', 'tests/pro_worker_alert_fixture.php', 'recover'], cwd=root, env=env)
            recovery_start = message_count(state)
            recovery = json.loads(subprocess.check_output(
                ['php', 'scripts/check-creator-video-worker-alert.php', '--dispatch'], cwd=root,
                env=env, text=True))
            ensure(recovery.get('attempted') is True and recovery.get('accepted') is True
                   and recovery.get('kind') == 'recovery' and recovery.get('diagnostic_state') == 'idle_recent',
                   'Recovered local state must send one bounded recovery message')
            recovery_mail = wait_for_mail(state, 'Adult Core Pro video worker recovered', recovery_start)
            ensure('Diagnostic state: idle_recent' in recovery_mail
                   and 'production readiness' in recovery_mail.lower(),
                   'Recovery message must remain explicit about its local-only scope')
            persisted = json.loads(subprocess.check_output(
                ['php', 'tests/pro_worker_alert_fixture.php', 'state'], cwd=root, env=env, text=True))
            ensure(persisted.get('active') is False and persisted.get('fingerprint') is None
                   and persisted.get('last_recovery_at') is not None,
                   'Accepted recovery must close the persisted warning state')
        finally:
            if server is not None:
                server.terminate()
                try:
                    server.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    server.kill()
            if smtp is not None:
                smtp.shutdown()
                smtp.server_close()
            if thread is not None:
                thread.join(timeout=2)
            if setup:
                subprocess.call(fixture + ['cleanup'], cwd=root, env=env)
            agent.terminate()
            try:
                agent.wait(timeout=3)
            except subprocess.TimeoutExpired:
                agent.kill()
                agent.wait(timeout=3)


def message_count(state):
    with state.lock:
        return len(state.messages)


def wait_for_mail(state, fragment, start):
    deadline = time.time() + 4
    while time.time() < deadline:
        with state.lock:
            messages = list(state.messages[start:])
        for item in messages:
            body = item[2].decode('utf-8', errors='replace')
            if fragment in body:
                return body
        time.sleep(0.02)
    raise AssertionError('Timed out waiting for SMTP message: ' + fragment)


def ensure(condition, label):
    if not condition:
        raise AssertionError(label)


if __name__ == '__main__':
    main()
    print('Passed installed Pro worker warning, cooldown, persistence, redaction and recovery SMTP checks.')
