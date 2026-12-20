"""Opt-in disposable MySQL + real HTTP session integration test.

Run only with the AC_TEST_DB_* vars in docs/TESTING.md, against a NEW disposable
MySQL database. Sets up a temporary COPY of source; does not change the working
repository. The fixture deletes only its ac_ tables after the test.
"""
import base64
import hashlib
import hmac
import json
import http.cookiejar
import struct
import os
import pathlib
import re
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from package_http_acceptance import exercise_packages, exercise_theme_member_shells
from smtp_delivery_integration import Server as SmtpServer, State as SmtpState

SOURCE = pathlib.Path(__file__).resolve().parents[1]
# Disposable CI hosts can take several seconds to apply 20+ additive schema
# migrations. This is only a test transport deadline, not a production timeout.
HTTP_TIMEOUT = 12


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, new_url):
        return None


def main():
    if os.environ.get('AC_TEST_DB_CONFIRM') != 'YES_THIS_IS_A_DISPOSABLE_DATABASE':
        raise SystemExit('Refusing real MySQL HTTP test: disposable DB confirmation missing.')
    with tempfile.TemporaryDirectory(prefix='adult-core-mysql-http-') as tmp:
        root = pathlib.Path(tmp) / 'Adult_Core'
        shutil.copytree(SOURCE, root)
        php_fixture = ['php', 'tests/mysql_http_fixture.php']
        server = None
        smtp_server = None
        smtp_thread = None
        setup_started = False
        try:
            setup_started = True
            subprocess.check_call(php_fixture + ['setup'], cwd=root)
            smtp_state = SmtpState()
            smtp_server = SmtpServer(('127.0.0.1', 0), smtp_state)
            smtp_thread = threading.Thread(target=smtp_server.serve_forever, daemon=True)
            smtp_thread.start()
            smtp_port = smtp_server.server_address[1]
            config_dir = root / 'config'
            config_dir.chmod(0o700)
            email_config = root / 'config' / 'email.php'
            email_config.write_text(
                "<?php return ['enabled'=>true,'base_url'=>'https://members.example.test',"
                "'from'=>'accounts@example.test','transport'=>'smtp','smtp'=>["
                f"'host'=>'127.0.0.1','port'=>{smtp_port},'encryption'=>'none',"
                "'username'=>'fixture-user','password'=>'fixture-password','timeout'=>3]];",
                encoding='utf-8')
            email_config.chmod(0o600)
            # Observe attempted issuer connections on this disposable PHP server.
            # The test process never sends a synthetic key to the live endpoint.
            issuer_attempts = pathlib.Path(tmp) / 'issuer-attempts.log'
            issuer_guard = pathlib.Path(tmp) / 'issuer-guard.php'
            issuer_guard.write_text(
                "<?php\nnamespace AdultCore\\Licensing;\n"
                "function fopen(string $path, ...$args) {\n"
                "    if ($path === CajunWebClient::ENDPOINT) {\n"
                "        file_put_contents(__DIR__ . '/issuer-attempts.log', \"attempt\\n\", FILE_APPEND | LOCK_EX);\n"
                "        return false;\n"
                "    }\n"
                "    return \\fopen($path, ...$args);\n"
                "}\n"
                "return require __DIR__ . '/Adult_Core/public/router.php';\n",
                encoding='utf-8')
            with socket.socket() as sock:
                sock.bind(('127.0.0.1', 0))
                port = sock.getsockname()[1]
            server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', 'public', str(issuer_guard)],
                                      cwd=root, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            checks = 0

            def req(path, data=None, host=None):
                payload = urllib.parse.urlencode(data).encode() if data is not None else None
                request = urllib.request.Request(f'http://127.0.0.1:{port}{path}', data=payload)
                if host is not None:
                    request.add_header('Host', host)
                try:
                    resp = opener.open(request, timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    resp = err
                with resp:
                    return resp.status, resp.read().decode('utf-8', errors='replace')

            def req_binary(path):
                try:
                    resp = opener.open(f'http://127.0.0.1:{port}{path}', timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    resp = err
                with resp:
                    return (resp.status, resp.headers.get('Content-Type', ''),
                            resp.headers.get('Cache-Control', ''), resp.read())

            def req_headers(path, method='GET'):
                request=urllib.request.Request(f'http://127.0.0.1:{port}{path}',method=method)
                try:
                    resp=opener.open(request,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    resp=err
                with resp:
                    return resp.status,dict(resp.headers.items()),resp.read().decode('utf-8',errors='replace')

            def req_signed_json(path, event, secret_hex, signature_override=None):
                body=json.dumps(event,separators=(',',':')).encode('utf-8')
                timestamp=str(int(time.time()))
                signature='sha256='+hmac.new(bytes.fromhex(secret_hex),
                    timestamp.encode('ascii')+b'.'+body,hashlib.sha256).hexdigest()
                request=urllib.request.Request(f'http://127.0.0.1:{port}{path}',data=body,
                    method='POST',headers={
                        'Content-Type':'application/json',
                        'X-AC-Timestamp':timestamp,
                        'X-AC-Signature':signature_override or signature,
                    })
                try:
                    response=opener.open(request,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    response=err
                with response:
                    return response.status,response.read().decode('utf-8',errors='replace')

            for _ in range(50):
                try:
                    req('/admin/login')
                    break
                except OSError:
                    time.sleep(0.1)
            else:
                raise RuntimeError('PHP development server failed to start')

            def ensure(label, condition):
                nonlocal checks
                if not condition:
                    raise AssertionError(label)
                checks += 1

            def wait_for_email(fragment, start=0):
                deadline = time.time() + 3
                while time.time() < deadline:
                    with smtp_state.lock:
                        messages = list(smtp_state.messages[start:])
                    for item in messages:
                        body = item[2].decode('utf-8', errors='replace')
                        if fragment in body:
                            return body
                    time.sleep(0.02)
                raise AssertionError('Timed out waiting for disposable SMTP message: ' + fragment)

            code, body = req('/admin')
            ensure('Anonymous admin access must redirect', code == 302)
            code, body = req('/admin/marketing/seo')
            ensure('Anonymous SEO administration redirects to sign in', code == 302)
            code, body = req('/admin/login')
            ensure('Real login form loads', code == 200 and 'Sign in' in body)
            code, _, login_cache, _=req_binary('/admin/login')
            ensure('Administrator login and CSRF tokens are not cacheable',
                   code==200 and 'no-store' in login_cache)
            csrf_match = re.search(r'name="csrf" value="([a-f0-9]{64})"', body)
            ensure('Login CSRF hidden field', csrf_match is not None)
            csrf = csrf_match.group(1)
            code, body = req('/admin/login', {'email': 'missing-owner@example.test', 'password': 'bad-password', 'csrf': csrf})
            ensure('Incorrect password rejected', code == 401 and 'Invalid email or password' in body)
            code, body = req('/admin')
            ensure('Failed login cannot view dashboard', code == 302)
            code, body = req('/admin/login', {'email': 'owner@example.test', 'password': 'strong-example-admin-password', 'csrf': csrf})
            ensure('Correct credentials redirect to dashboard', code == 303)
            # PHP session ID cookie is persistent (7-day maximum), HttpOnly
            # and SameSite=Strict. No password is ever in the cookie.
            admin_cookies=[cookie for cookie in opener.handlers if isinstance(cookie,urllib.request.HTTPCookieProcessor)]
            browser_cookies=list(admin_cookies[0].cookiejar) if admin_cookies else []
            session_cookie=next((cookie for cookie in browser_cookies if cookie.name=='adultcore_admin'),None)
            ensure('Admin session cookie survives browser restart and expires',
                   session_cookie is not None and session_cookie.expires is not None
                   and session_cookie.expires>int(time.time())+86400
                   and session_cookie.has_nonstandard_attr('HttpOnly'))
            restart_jar=http.cookiejar.CookieJar()
            for cookie in browser_cookies:
                restart_jar.set_cookie(cookie)
            restart_browser=urllib.request.build_opener(NoRedirect,
                urllib.request.HTTPCookieProcessor(restart_jar))
            try:
                restarted=restart_browser.open(f'http://127.0.0.1:{port}/admin',timeout=HTTP_TIMEOUT)
            except urllib.error.HTTPError as err:
                restarted=err
            with restarted:
                ensure('Recreated browser uses persistent opaque cookie without re-login',
                       restarted.status==200 and b'HTTP Fixture' in restarted.read())
            code, body = req('/admin')
            ensure('Dashboard loads authenticated', code == 200 and 'HTTP Fixture &lt;script&gt;alert(1)&lt;/script&gt;' in body and '<script>alert(1)</script>' not in body)
            ensure('Edition visible', 'LITE' in body)
            code, email_admin = req('/admin/email')
            email_admin_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', email_admin)
            ensure('Owner sees credential-redacted installed SMTP diagnostics',
                   code == 200 and 'Email delivery' in email_admin
                   and 'SMTP' in email_admin and 'Loopback-only local relay' in email_admin
                   and 'Configured (credentials hidden)' in email_admin
                   and '127.0.0.1' not in email_admin and 'fixture-user' not in email_admin
                   and 'fixture-password' not in email_admin and email_admin_csrf is not None)
            smtp_before = len(smtp_state.messages)
            code, email_test = req('/admin/email', {'csrf': email_admin_csrf.group(1)})
            ensure('CSRF-protected installed SMTP diagnostic reports transport acceptance only',
                   code == 200 and 'transport accepted a neutral test message' in email_test
                   and 'not certified' in email_test)
            diagnostic_message = wait_for_email('Adult Core email delivery test', smtp_before)
            ensure('Installed SMTP diagnostic sends only neutral content to signed-in owner',
                   'To: owner@example.test' in diagnostic_message
                   and '/members/' not in diagnostic_message
                   and 'token=' not in diagnostic_message
                   and 'password reset' not in diagnostic_message.lower()
                   and 'confirm your account' not in diagnostic_message.lower()
                   and 'fixture-password' not in diagnostic_message)
            code, limited_email_test = req('/admin/email', {'csrf': email_admin_csrf.group(1)})
            ensure('Installed email diagnostic is limited to one message per minute',
                   code == 429 and 'Wait at least 60 seconds' in limited_email_test)
            code, _ = req('/admin/email', {'csrf': 'invalid'})
            ensure('Installed email diagnostic rejects invalid CSRF before transport use', code == 403)
            code, license_page = req('/admin/license')
            code, _, license_cache, _=req_binary('/admin/license')
            ensure('Private license and edition administration is not cacheable',
                   code==200 and 'no-store' in license_cache)
            ensure('Licensed admin configuration accessible', code == 200 and 'SOFTWARE-ADULT-CORE' in license_page)
            ensure('License key is never shown on admin page', 'ABCD-EF12-3456-7890' not in license_page)
            ensure('License replacement makes billing cancellation responsibilities explicit',
                   'does not cancel an existing monthly or annual subscription' in license_page
                   and 'temporary link to the main site' in license_page)
            ensure('Annual license term and recurring-billing boundary are shown to administrators',
                   'Annual subscription' in license_page
                   and 'Renewals, the paid-through date, cancellation and failed-payment recovery are managed exclusively by Cajun Web Pro' in license_page)
            license_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', license_page)
            ensure('License changes require CSRF', license_csrf is not None)
            ensure('Manual issuer check is a separate CSRF-protected POST',
                   'name="license_action" value="check"' in license_page and 'Check license now' in license_page)
            code, _ = req('/admin/license', {'csrf': 'invalid','license_action':'check'})
            ensure('Manual issuer check rejects invalid CSRF without API call', code == 403)
            code, _ = req('/admin/license', {'csrf': license_csrf.group(1),'license_action':'unknown'})
            ensure('Unknown license mutation rejected before vendor API call', code == 422)
            signed_cache = root / 'storage/license-cache.json'
            saved_cache = signed_cache.read_bytes()
            limiter_file = root / 'storage' / ('.install-attempts-' + hashlib.sha256(b'license:127.0.0.1').hexdigest())
            saved_limiter = limiter_file.read_bytes() if limiter_file.exists() else None
            try:
                subprocess.check_call(php_fixture + ['age-license-cache'], cwd=root)
                issuer_attempts.write_text('', encoding='utf-8')
                code, passive_page = req('/admin/license')
                ensure('A stale signed receipt is displayed without an issuer request',
                       code == 200 and 'Cached approval needs a fresh check.' in passive_page
                       and issuer_attempts.read_text(encoding='utf-8') == '')
                code, _ = req('/admin/license', {'csrf': 'invalid', 'license_action': 'check'})
                ensure('An invalid token cannot trigger a refresh of a stale receipt',
                       code == 403 and issuer_attempts.read_text(encoding='utf-8') == '')
                code, checked_page = req('/admin/license', {'csrf': license_csrf.group(1), 'license_action': 'check'})
                ensure('An explicit authorized check uses one issuer attempt and reports a transport outage',
                       code == 200 and 'Cajun Web Pro could not be reached' in checked_page
                       and issuer_attempts.read_text(encoding='utf-8') == 'attempt\n')
                limiter_file.write_text(json.dumps([int(time.time())] * 5), encoding='utf-8')
                code, limited_page = req('/admin/license', {'csrf': license_csrf.group(1), 'license_action': 'check'})
                ensure('A limited check cannot trigger a refresh while rendering its error',
                       code == 422 and 'Too many installation attempts' in limited_page
                       and issuer_attempts.read_text(encoding='utf-8') == 'attempt\n')
                # This licensed route can serve before the additive page setup.
                code, robot_policy = req('/robots.txt')
                transport_log = issuer_attempts.read_text(encoding='utf-8').splitlines()
                ensure(f'Ordinary site traffic makes one additional issuer attempt (observed {len(transport_log) - 1})',
                       transport_log == ['attempt', 'attempt'])
                ensure(f'Signed outage grace permits the licensed robots response (HTTP {code})',
                       code == 200 and 'User-agent: *' in robot_policy)
            finally:
                signed_cache.write_bytes(saved_cache)
                if saved_limiter is None:
                    limiter_file.unlink(missing_ok=True)
                else:
                    limiter_file.write_bytes(saved_limiter)
            code, upgrade_page = req('/admin/upgrade')
            ensure('Edition upgrade form is authenticated and identifies current Lite edition',
                   code == 200 and 'Upgrade Lite to Pro' in upgrade_page and 'LITE' in upgrade_page)
            ensure('Upgrade requires password and verified backup confirmation',
                   'name="admin_password"' in upgrade_page and 'name="backup_confirm"' in upgrade_page)
            ensure('Purchase placeholder points only to Cajun Web Pro main site',
                   'href="https://cajunwebpro.com"' in upgrade_page)
            code, _ = req('/admin/upgrade', {
                'csrf':'bad', 'pro_license_key':'PRO-MONTH-2026-TEST',
                'admin_password':'strong-example-admin-password','backup_confirm':'1','upgrade_confirm':'UPGRADE'
            })
            ensure('Pro upgrade refuses invalid CSRF', code == 403)
            code, _ = req('/admin/upgrade', {
                'csrf': license_csrf.group(1),'pro_license_key':'PRO-MONTH-2026-TEST',
                'admin_password':'strong-example-admin-password','upgrade_confirm':'UPGRADE'
            })
            ensure('Pro upgrade refuses missing backup acknowledgment', code == 422)
            code, _ = req('/admin/upgrade', {
                'csrf': license_csrf.group(1),'pro_license_key':'PRO-MONTH-2026-TEST',
                'admin_password':'wrong-password','backup_confirm':'1','upgrade_confirm':'UPGRADE'
            })
            ensure('Pro upgrade refuses incorrect password', code == 422)
            code, _ = req('/admin/license', {'csrf': 'invalid','license_key':'ABCD-EF12-3456-7890','license_domain':'127.0.0.1'})
            ensure('Invalid license CSRF rejected', code == 403)
            code, _ = req('/admin/license', {'csrf': license_csrf.group(1),'license_key':'short','license_domain':'127.0.0.1'})
            ensure('Malformed license replacement rejected', code == 422)
            license_files = [root / 'config/license.php', signed_cache, root / 'storage/install-state.json']
            saved_license_files = [path.read_bytes() for path in license_files]
            issuer_attempts.write_text('', encoding='utf-8')
            code, mismatch = req('/admin/license', {
                'csrf': license_csrf.group(1), 'license_action': 'replace',
                'license_key': 'ABCD-EF12-3456-7890', 'license_domain': 'new-site.example',
            })
            ensure('An installed site refuses replacement for a hostname other than the browser host',
                   code == 422 and 'hostname does not match the registered license domain' in mismatch
                   and issuer_attempts.read_text(encoding='utf-8') == '')
            code, mismatch = req('/admin/upgrade', {
                'csrf': license_csrf.group(1), 'pro_license_key': 'PRO-MONTH-2026-TEST',
                'admin_password': 'strong-example-admin-password', 'backup_confirm': '1',
                'upgrade_confirm': 'UPGRADE',
            }, host='localhost')
            ensure('An edition upgrade requires the current registered site hostname',
                   code == 422 and 'hostname does not match the registered license domain' in mismatch
                   and issuer_attempts.read_text(encoding='utf-8') == '')
            holder = subprocess.Popen([
                'php', '-r',
                "require $argv[1].'/src/Support/Autoload.php';"
                "$lock=\\AdultCore\\Release\\SourceHttpRequestLock::enter($argv[1]);"
                "echo \"request active\\n\"; fflush(STDOUT); fgets(STDIN);",
                '--', str(root),
            ], cwd=root, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
            try:
                ensure('Independent PHP worker holds a local request lock',
                       holder.stdout.readline() == 'request active\n')
                code, busy = req('/admin/upgrade', {
                    'csrf': license_csrf.group(1), 'pro_license_key': 'PRO-MONTH-2026-TEST',
                    'admin_password': 'strong-example-admin-password', 'backup_confirm': '1',
                    'upgrade_confirm': 'UPGRADE',
                })
                ensure('A validated upgrade form returns a busy response while another request is active',
                       code == 409 and 'Edition upgrade is busy' in busy
                       and issuer_attempts.read_text(encoding='utf-8') == '')
            finally:
                holder.communicate(input='\n', timeout=HTTP_TIMEOUT)
            ensure('Independent worker released the request lock', holder.returncode == 0)
            code, preflight = req('/admin/upgrade', {
                'csrf': license_csrf.group(1), 'pro_license_key': 'PRO-MONTH-2026-TEST',
                'admin_password': 'strong-example-admin-password', 'backup_confirm': '1',
                'upgrade_confirm': 'UPGRADE',
            })
            ensure('After requests drain, normal upgrade preflight checks the Lite host',
                   code == 422 and 'Pro hosting is not ready' in preflight
                   and issuer_attempts.read_text(encoding='utf-8') == '')
            ensure('Hostname refusals preserve the license, cache and installation state',
                   [path.read_bytes() for path in license_files] == saved_license_files
                   and not (root / 'storage/.license-update-pending').exists()
                   and not (root / 'storage/.edition-upgrade-pending').exists())
            # Removing the private license blocks real authenticated pages, not repair.
            installed_license = root / 'config/license.php'
            private_contents = installed_license.read_bytes()
            installed_license.unlink()
            try:
                code, locked = req('/admin')
                ensure('Authenticated dashboard locks without valid license', code == 503 and 'license authorization required' in locked)
                code, repair = req('/admin/license')
                ensure('Authenticated license repair works while blocked', code == 200 and 'license' in repair.lower())
                code, locked = req('/p/anything')
                ensure('Public content locks without valid license', code == 503)
            finally:
                installed_license.write_bytes(private_contents)

            # Browser-driven additive migration and public page editor.
            code, setup = req('/admin/setup')
            ensure('Authenticated setup page shows missing migrations without claiming readiness',
                   code == 200 and 'Apply additive migrations' in setup
                   and 'Page revision protection' in setup
                   and 'Page navigation settings' in setup
                   and 'Private page revision history' in setup
                   and '<td>Design Image retirement journal</td><td>Pending' in setup
                   and 'Pending' in setup)
            setup_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', setup)
            ensure('Setup has CSRF token', setup_token is not None)
            recovery_path = '/admin/design/image-recovery'
            code, recovery = req(recovery_path)
            ensure('Image recovery waits for the journal migration',
                   code == 503 and 'journal migration' in recovery)
            code, _ = req('/admin/setup', {'csrf': setup_token.group(1)})
            ensure('Schema setup redirects after migrations', code == 303)
            code, recovery = req(recovery_path)
            ensure('Image recovery lists an empty installed journal',
                   code == 200 and 'No recovery records on this page' in recovery)
            storage_directory = root / 'storage'
            storage_directory.chmod(0o700)
            recovery_fixture = json.loads(subprocess.check_output(
                php_fixture + ['seed-design-recovery'], cwd=root, text=True))
            recovery_ids = sorted((item['id'] for item in recovery_fixture['images']), reverse=True)
            code, headers, recovery = req_headers(recovery_path)
            ensure('Manager recovery listing is private and paginates newest first',
                   code == 200 and 'no-store' in headers.get('Cache-Control', '')
                   and 'noindex' in headers.get('X-Robots-Tag', '')
                   and [int(value) for value in re.findall(r'Inspect Image #(\d+)', recovery)] == recovery_ids[:24]
                   and f'?before={recovery_ids[23]}">Older recovery records' in recovery)
            code, recovery = req(f'{recovery_path}?before={recovery_ids[23]}')
            ensure('Older recovery records are reachable without duplicate rows',
                   code == 200 and [int(value) for value in re.findall(r'Inspect Image #(\d+)', recovery)] == recovery_ids[24:]
                   and 'Older recovery records' not in recovery and 'Newest recovery records' in recovery)
            recovery_detail = f'{recovery_path}?image={recovery_ids[0]}'
            code, recovery = req(recovery_detail)
            ensure('Manager can verify retired bytes without disclosing storage identifiers',
                   code == 200 and 'retained bytes match the journal' in recovery
                   and recovery_fixture['sha256'] not in recovery
                   and all(item['filename'] not in recovery for item in recovery_fixture['images'])
                   and f'/admin/design/asset/{recovery_ids[0]}' not in recovery)
            storage_directory.chmod(0o755)
            try:
                code, recovery = req(recovery_detail)
                ensure('Image recovery reports unverified bytes when storage permissions are unsafe',
                       code == 200 and 'retained image bytes could not be verified' in recovery)
            finally:
                storage_directory.chmod(0o700)
            code, _ = req(f'/admin/design/asset/{recovery_ids[0]}')
            ensure('Retired image remains unavailable at its former preview URL', code == 404)
            for invalid_recovery in ('image[]=1', 'before=2&image=1', 'image=0', 'image=9999999999999999999'):
                code, _ = req(f'{recovery_path}?{invalid_recovery}')
                ensure('Recovery rejects an invalid image or cursor query', code == 400)
            code, recovery = req(f'{recovery_path}?image=2147483647')
            ensure('Recovery provides a missing record response for an unknown image', code == 404)
            code, headers, _ = req_headers(recovery_detail, 'POST')
            ensure('Image recovery allows only reads', code == 405 and headers.get('Allow') == 'GET')
            # Signed theme-slot persistence intentionally requires the installed
            # additive schema. Exercise package installation and its private
            # editor and content calendar only after the real setup route has applied m40/m41.
            exercise_packages(root, port, opener, req, ensure)
            code, missing_billing=req('/webhooks/billing')
            ensure('Billing adapter ingress permits POST only',
                   code==405 and 'method' in missing_billing)
            billing_now=int(time.time())
            billing_ids=json.loads(subprocess.check_output(
                php_fixture+['billing-fixture-ids'],cwd=root,text=True))
            payment_secret='ab'*32
            purchase_fields={
                'order_ref':'http-order-1','payment_ref':'http-payment-1',
                'member_id':billing_ids['member_id'],'content_id':billing_ids['content_id'],
                'amount_minor':3499,'currency':'USD','occurred_at':billing_now,
            }
            registration={
                'event_id':'http_purchase_registered_001','type':'purchase.registered',
                **purchase_fields,
            }
            code, missing_billing=req_signed_json('/webhooks/billing',registration,payment_secret)
            ensure('Billing adapter ingress is absent until private configuration exists',
                   code==404 and 'not configured' in missing_billing)
            payment_config=root/'config'/'payment-adapter.php'
            payment_config.write_text(
                "<?php return ['enabled'=>true,'provider'=>'approved_processor',"
                f"'hmac_secret_hex'=>'{payment_secret}'];",encoding='utf-8')
            payment_config.chmod(0o644)
            code, unsafe_billing=req_signed_json('/webhooks/billing',registration,payment_secret)
            ensure('Installed billing adapter refuses non-private configuration custody',
                   code==401 and unsafe_billing=='{"error":"billing event rejected"}')
            payment_config.chmod(0o600)
            try:
                out_of_order={
                    'event_id':'http_purchase_out_of_order_001','type':'payment.confirmed',
                    **purchase_fields,
                }
                code, conflict=req_signed_json('/webhooks/billing',out_of_order,payment_secret)
                ensure('Installed billing adapter redacts authenticated prerequisite conflicts',
                       code==409 and conflict=='{"error":"billing event not applicable"}')
                code, registered=req_signed_json('/webhooks/billing',registration,payment_secret)
                ensure('Installed signed billing adapter registers a pending purchase through real HTTP',
                       code==202 and json.loads(registered)=={'accepted':True,'duplicate':False})
                code, duplicate=req_signed_json('/webhooks/billing',registration,payment_secret)
                ensure('Exact installed billing adapter retry is idempotent',
                       code==200 and json.loads(duplicate)=={'accepted':True,'duplicate':True})
                confirmation={
                    'event_id':'http_purchase_confirmed_001','type':'payment.confirmed',
                    **purchase_fields,
                }
                code, confirmed=req_signed_json('/webhooks/billing',confirmation,payment_secret)
                ensure('Installed signed billing adapter confirms the exact registered purchase',
                       code==202 and json.loads(confirmed)=={'accepted':True,'duplicate':False})
                rejected={
                    'event_id':'http_purchase_forged_001','type':'payment.refunded',
                    **purchase_fields,
                }
                code, bad_signature=req_signed_json('/webhooks/billing',rejected,payment_secret,
                    'sha256='+'0'*64)
                ensure('Installed billing adapter rejects a forged signature without details',
                       code==401 and bad_signature=='{"error":"billing event rejected"}')
                billing_state=json.loads(subprocess.check_output(
                    php_fixture+['billing-state'],cwd=root,text=True))
                ensure('Real HTTP billing registration and confirmation persist exactly two events',
                       billing_state=={'state':'paid','events':2})
                code, configured_health=req('/admin/health?format=json')
                configured_report=json.loads(configured_health) if code==200 else {}
                configured_raw=json.dumps(configured_report)
                ensure('Owner diagnostics report local billing bridge readiness without secrets',
                       code==200 and any(
                           check.get('name')=='Member payment adapter bridge'
                           and check.get('pass') is True
                           for check in configured_report.get('checks',[]))
                       and payment_secret not in configured_raw
                       and 'approved_processor' not in configured_raw)
                refund={
                    'event_id':'http_purchase_refunded_001','type':'payment.refunded',
                    **purchase_fields,
                }
                code, refunded=req_signed_json('/webhooks/billing',refund,payment_secret)
                billing_state=json.loads(subprocess.check_output(
                    php_fixture+['billing-state'],cwd=root,text=True))
                ensure('Installed signed refund revokes paid state and persists its event',
                       code==202 and billing_state=={'state':'refunded','events':3})
            finally:
                payment_config.unlink(missing_ok=True)
            code, branding=req('/admin/site')
            brand_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',branding)
            brand_revision=re.search(r'name="revision" value="(\d+)"',branding)
            ensure('Local owner can edit public branding without a new password',
                   code==200 and 'Site identity' in branding
                   and brand_csrf is not None and brand_revision is not None
                   and 'name="site_name"' in branding
                   and 'name="manager_password"' not in branding)
            code, _=req('/admin/site',{
                'csrf':'bad','revision':brand_revision.group(1),
                'site_name':'Unauthorized brand'
            })
            ensure('Site branding change requires owner session CSRF',code==403)
            code, invalid_brand=req('/admin/site',{
                'csrf':brand_csrf.group(1),'revision':brand_revision.group(1),
                'site_name':'Bad\x00Name'
            })
            ensure('NUL controls in site name are rejected',code==200
                   and 'valid single-line text' in invalid_brand)
            code, _=req('/admin/site',{
                'csrf':brand_csrf.group(1),'revision':brand_revision.group(1),
                'site_name':'Owner <Club> & More'
            })
            ensure('Owner changes local site brand without password re-entry',code==303)
            code, stale_brand=req('/admin/site',{
                'csrf':brand_csrf.group(1),'revision':brand_revision.group(1),
                'site_name':'Stale overwritten brand'
            })
            ensure('Stale owner tab cannot overwrite a newly changed site name',
                   code==200 and 'Site name changed; reload before saving.' in stale_brand)
            code, updated_brand=req('/admin/site')
            ensure('Owner brand form escapes markup and reflects revision',
                   code==200 and 'Owner &lt;Club&gt; &amp; More' in updated_brand
                   and 'name="revision" value="2"' in updated_brand)
            code, health=req('/admin/health')
            ensure('Owner can inspect local health without receiving private data or launch approval',
                   code==200 and 'Local checks:' in health
                   and 'Public webroot isolation' in health
                   and 'HTTPS request transport' in health
                   and 'HTTP loopback testing' in health
                   and 'Monitored additive migrations' in health
                   and 'Local license/edition consistency' in health
                   and 'Member email delivery configuration' in health
                   and 'Encrypted offsite backup vault' in health
                   and 'Remote backup full verification receipt' in health
                   and 'does not prove upload, retention or recovery' in health
                   and 'Configured does not mean email delivery has been tested' in health
                   and 'External bridge setup' in health
                   and 'Independent age/identity verification bridge' in health
                   and 'Private image malware-scanner bridge' in health
                   and 'Private creator-video scanner bridge' in health
                   and 'Member payment adapter bridge' in health
                   and 'POST /webhooks/verification' in health
                   and 'POST /webhooks/billing' in health
                   and 'X-AC-Timestamp and X-AC-Signature' in health
                   and 'contracted adapter and independent acceptance remain required' in health
                   and 'Production release is still blocked' in health
                   and 'password_hash' not in health)
            code, _, health_headers, _=req_binary('/admin/health')
            ensure('Private local diagnostics cannot be browser cached',
                   code==200 and 'no-store' in health_headers)
            code, redacted_json=req('/admin/health?format=json')
            local_report=json.loads(redacted_json) if code==200 else {}
            ensure('Redacted local health JSON export never claims production approval',
                   code==200 and local_report.get('schema')=='adult-core-local-health-v1'
                   and local_report.get('production_ready') is False
                   and isinstance(local_report.get('checks'),list)
                   and any(check.get('name')=='Encrypted offsite backup vault'
                           and check.get('pass') is False
                           and 'makes no provider request' in check.get('detail','')
                           for check in local_report.get('checks',[]))
                   and any(check.get('name')=='Remote backup full verification receipt'
                           and check.get('pass') is False
                           and 'No current authenticated' in check.get('detail','')
                           for check in local_report.get('checks',[]))
                   and any(check.get('name')=='Member email delivery configuration'
                           and check.get('pass') is True
                           for check in local_report.get('checks',[]))
                   and all(any(check.get('name')==name and check.get('pass') is False
                               and 'Not configured' in check.get('detail','')
                               for check in local_report.get('checks',[]))
                           for name in ['Independent age/identity verification bridge',
                                        'Private image malware-scanner bridge',
                                        'Member payment adapter bridge'])
                   and any(check.get('name')=='Private creator-video scanner bridge'
                           and check.get('pass') is True
                           and 'Not applicable to the installed Lite edition' in check.get('detail','')
                           for check in local_report.get('checks',[]))
                   and 'accounts@example.test' not in redacted_json
                   and '127.0.0.1' not in redacted_json
                   and 'fixture-user' not in redacted_json
                   and 'fixture-password' not in redacted_json
                   and 'password_hash' not in redacted_json
                   and 'ABCD-EF12-3456-7890' not in redacted_json
                   and 'owner@example.test' not in redacted_json)
            code, bad_health_format=req('/admin/health?format=provider-approved')
            ensure('Health export forbids unsupported or untrusted report formats',
                   code==422 and 'Invalid diagnostics format' in bad_health_format)
            code, _=req('/admin/health',{'csrf':brand_csrf.group(1)})
            ensure('Read-only local health refuses POST',code==405)
            code, pro_worker=req('/admin/pro-video-worker')
            ensure('Lite installation exposes no Pro worker diagnostics or operational data',
                   code==403 and 'require a Pro license' in pro_worker
                   and '.creator-video-worker-status.json' not in pro_worker
                   and 'adult-core-pro-video-worker-diagnostics-v1' not in pro_worker)
            code, work_dashboard=req('/admin')
            ensure('Owner dashboard reflects only local safe work counters after site setup',
                   code==200 and 'Local work overview' in work_dashboard
                   and 'data-admin-setup-guide' in work_dashboard
                   and 'Finish the essentials' in work_dashboard
                   and 'Review database setup' in work_dashboard
                   and 'Protect your administrator account' in work_dashboard
                   and 'Prepare the public homepage' in work_dashboard
                   and 'Stage membership labels' in work_dashboard
                   and 'Configure account email' in work_dashboard
                   and 'aria-label="Guided setup progress"' in work_dashboard
                   and 'aria-describedby="admin-nav-description-admin-pages"' in work_dashboard
                   and 'Review database setup</h3><span class="setup-step-status">Ready</span>' in work_dashboard
                   and 'Pending local members' in work_dashboard
                   and 'Unpublished website drafts' in work_dashboard
                   and 'Open safety reports' in work_dashboard
                   and 'Submitted private text plans' in work_dashboard
                   and 'A pending member account is not independently age-verified' in work_dashboard
                   and 'password_hash' not in work_dashboard)
            code, migrated_setup=req('/admin/setup')
            ensure('Site setup reports individual page migrations as installed',
                   code==200
                   and '<td>Private member display names</td><td>Installed</td>' in migrated_setup
                   and '<td>Local member suspension audit</td><td>Installed</td>' in migrated_setup
                   and 'All listed local schema migrations have been recorded.' in migrated_setup
                   and '<td>Page revision protection</td><td>Installed</td>' in migrated_setup
                   and '<td>Page navigation settings</td><td>Installed</td>' in migrated_setup
                   and '<td>Private page revision history</td><td>Installed</td>' in migrated_setup
                   and '<td>Local site identity</td><td>Installed</td>' in migrated_setup
                   and '<td>Design Image retirement journal</td><td>Installed</td>' in migrated_setup
                   and '<td>Private creator media intake</td><td>Installed</td>' in migrated_setup
                   and '<td>Retained creator takedown cases</td><td>Installed</td>' in migrated_setup
                   and '<td>Creator takedown notices and appeals</td><td>Installed</td>' in migrated_setup
                   and '<td>Exact-media performer consent scopes</td><td>Installed</td>' in migrated_setup
                   and '<td>Verified billing lifecycle storage</td><td>Installed</td>' in migrated_setup
                   and '<td>Signed exact-byte media scanning and controlled publication</td><td>Installed</td>' in migrated_setup)
            # Two independent staff sessions ensure a suspended-and-restored
            # moderator's OLD cookie stays revoked even without an intervening
            # HTTP request while the database account was suspended.
            code, staff_page = req('/admin/staff')
            staff_token = re.search(r'name="csrf" value="([a-f0-9]{64})"',staff_page)
            ensure('Owner can access CSRF-protected staff management after setup',
                   code == 200 and staff_token is not None
                   and 'Moderation team' in staff_page)
            ensure('Initial login unlocks staff changes without another password',
                   'name="manager_password"' not in staff_page
                   and 'value="create"' in staff_page)
            manager_password='strong-example-admin-password'
            new_staff_email='new-staff@example.test'
            initial_staff_password='first-long-staff-password'
            next_staff_password='restored-long-staff-password'
            code, _=req('/admin/staff',{
                'csrf':'invalid','action':'create','email':new_staff_email,
                'new_password':initial_staff_password,})
            ensure('Staff creation requires manager CSRF',code == 403)
            code, refused=req('/admin/staff',{
                'csrf':staff_token.group(1),'action':'verify',
                'manager_password':'incorrect-manager-password'})
            ensure('Optional once-per-window manager reauthentication refuses wrong password',
                   code == 422 and 'Manager password confirmation failed.' in refused)
            code, _=req('/admin/staff',{
                'csrf':staff_token.group(1),'action':'verify',
                'manager_password':manager_password})
            ensure('Manager can renew the authorization window once',code == 303)
            code, unlocked_page=req('/admin/staff')
            ensure('Renewal permits routine staff changes without password fields',
                   code == 200 and 'name="manager_password"' not in unlocked_page)
            code, _=req('/admin/staff',{
                'csrf':staff_token.group(1),'action':'create','email':new_staff_email,
                'new_password':initial_staff_password,'role':'owner'})
            ensure('Staff can only be provisioned as a restricted moderator',code == 303)
            code, staff_page=req('/admin/staff')
            new_staff_row=re.search(
                r'<tr><td>(\d+)</td><td>new-staff@example.test</td><td>active</td><td>Not enrolled</td>',staff_page)
            ensure('Staff dashboard lists restricted moderator and private create audit',
                   code == 200 and new_staff_row is not None
                   and 'created' in staff_page
                   and initial_staff_password not in staff_page)
            new_staff_id=new_staff_row.group(1)
            def make_staff_browser():
                browser=urllib.request.build_opener(NoRedirect,
                    urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
                def make_req(path,data=None):
                    payload=urllib.parse.urlencode(data).encode() if data is not None else None
                    try:
                        response=browser.open(f'http://127.0.0.1:{port}{path}',data=payload,timeout=HTTP_TIMEOUT)
                    except urllib.error.HTTPError as err:
                        response=err
                    with response:
                        return response.status,response.read().decode('utf-8',errors='replace')
                return make_req
            staff_req=make_staff_browser()
            stale_staff_req=make_staff_browser()
            code, login_form=staff_req('/admin/login')
            csrf_match=re.search(r'name="csrf" value="([a-f0-9]{64})"',login_form)
            ensure('Staff session has independent login CSRF',code == 200 and csrf_match is not None)
            code, _=staff_req('/admin/login',{
                'csrf':csrf_match.group(1),'email':new_staff_email,
                'password':initial_staff_password})
            ensure('Owner-created moderator signs into restricted workspace',code == 303)
            code, staff_queue=staff_req('/admin/moderation')
            ensure('Temporary moderator credentials require personal rotation before review',code == 302)
            code, first_security=staff_req('/admin/security')
            first_change_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',first_security)
            ensure('Temporary moderator can reach own password change only',
                   code == 200 and first_change_token is not None
                   and 'value="change_password"' in first_security)
            first_personal_password='moderator-personal-first-password'
            code, _=staff_req('/admin/security',{
                'csrf':first_change_token.group(1),'action':'change_password',
                'password':initial_staff_password,'new_password':first_personal_password,
                'confirm_password':first_personal_password})
            ensure('Initial temporary credential is rotated before content review',code == 303)
            # Both browsers must sign in afresh with the PERSONAL password;
            # the second browser is kept idle through later suspension.
            for browser_req in (staff_req,stale_staff_req):
                code, login_form=browser_req('/admin/login')
                changed_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',login_form)
                ensure('Temporary sessions do not survive initial rotation',
                       code == 200 and changed_csrf is not None)
                code, _=browser_req('/admin/login',{
                    'csrf':changed_csrf.group(1),'email':new_staff_email,
                    'password':first_personal_password})
                ensure('New personal moderator credentials allow restricted login',code == 303)
            code, staff_queue=staff_req('/admin/moderation')
            ensure('Moderator with personal password gains restricted review permission',code == 200)
            code, _=req('/admin/staff',{
                'csrf':staff_token.group(1),'action':'suspend','staff_id':new_staff_id,
                })
            ensure('Manager can suspend only a moderator',code == 303)
            code, _=staff_req('/admin/moderation')
            ensure('Suspended moderator active session is denied',code == 302)
            # The same old password must NEVER count as a credential reset.
            # Extra failed staff step-up attempts are intentionally omitted
            # here because the endpoint has a strict five-attempt rate bound.
            code, _=req('/admin/staff',{
                'csrf':staff_token.group(1),'action':'restore','staff_id':new_staff_id,
                'new_password':next_staff_password,})
            ensure('Restoring staff rotates password and session revocation epoch',code == 303)
            code, _=stale_staff_req('/admin/moderation')
            ensure('Restoration cannot resurrect pre-suspension session cookie',code == 302)
            code, staff_form=staff_req('/admin/login')
            new_staff_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',staff_form)
            ensure('Restored moderator must perform a fresh sign-in',
                   code == 200 and new_staff_token is not None)
            code, _=staff_req('/admin/login',{
                'csrf':new_staff_token.group(1),'email':new_staff_email,
                'password':initial_staff_password})
            ensure('Restoring moderator invalidated previous password',code == 401)
            code, _=staff_req('/admin/login',{
                'csrf':new_staff_token.group(1),'email':new_staff_email,
                'password':next_staff_password})
            ensure('Restored moderator signs in using only new credential',code == 303)
            code, staff_security=staff_req('/admin/security')
            change_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',staff_security)
            ensure('Moderator can see own password rotation form',
                   code == 200 and change_token is not None
                   and 'value="change_password"' in staff_security)
            code, _=staff_req('/admin/security',{
                'csrf':'invalid','action':'change_password',
                'password':next_staff_password,'new_password':'personal-new-moderator-password',
                'confirm_password':'personal-new-moderator-password'})
            ensure('Moderator password change refuses invalid CSRF',code == 403)
            code, _=staff_req('/admin/security',{
                'csrf':change_token.group(1),'action':'change_password',
                'password':'wrong-current-password','new_password':'personal-new-moderator-password',
                'confirm_password':'personal-new-moderator-password'})
            ensure('Moderator password rotation rejects wrong current password',code == 422)
            code, _=staff_req('/admin/security',{
                'csrf':change_token.group(1),'action':'change_password',
                'password':next_staff_password,'new_password':'personal-new-moderator-password',
                'confirm_password':'personal-new-moderator-password'})
            ensure('Moderator rotates own credentials and signs out',code == 303)
            code, _=staff_req('/admin/moderation')
            ensure('Changing moderator password invalidates current session',code == 302)
            code, staff_page=req('/admin/staff')
            ensure('Staff private audit includes creation, suspension and restoration',
                   code == 200 and all(x in staff_page for x in ('created','suspended','restored'))
                   and next_staff_password not in staff_page)
            subprocess.check_output(php_fixture + ['seed-moderator'],cwd=root)
            # Distinct cookie jar models a second human moderator. Neither
            # browser shares an administrator session or CSRF token.
            mod_opener=urllib.request.build_opener(NoRedirect,
                urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            def mod_req(path, data=None):
                payload=urllib.parse.urlencode(data).encode() if data is not None else None
                try:
                    response=mod_opener.open(f'http://127.0.0.1:{port}{path}',data=payload,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    response=err
                with response:
                    return response.status,response.read().decode('utf-8',errors='replace')
            code, mod_login=mod_req('/admin/login')
            mod_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',mod_login)
            ensure('Moderator sees separate CSRF-protected login',code == 200 and mod_token is not None)
            code, _=mod_req('/admin/login', {
                'csrf':mod_token.group(1),'email':'moderator@example.test',
                'password':'strong-example-moderator-password'
            })
            ensure('Moderator role signs into restricted moderation route',code == 303)
            code, mod_home=mod_req('/admin')
            ensure('Moderator dashboard redirects to restricted review',code == 302)
            code, mod_queue=mod_req('/admin/moderation')
            ensure('Moderator can view protected review queue but not admin navigation',
                   code == 200 and 'Content moderation' in mod_queue
                   and 'name="action" value="new_draft"' in mod_queue
                   and 'href="/admin/security"' in mod_queue
                   and 'href="/admin/tiers"' not in mod_queue
                   and 'href="/admin/upgrade"' not in mod_queue)
            mod_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',mod_queue)
            ensure('Moderator review actions use CSRF',mod_csrf is not None)
            code, _=mod_req('/admin/moderation',{
                'csrf':mod_csrf.group(1),'action':'new_draft',
                'title':'Moderator restricted test draft'
            })
            ensure('Moderator can stage a private-only content draft',code == 303)
            for forbidden in ('/admin/staff','/admin/tiers','/admin/upgrade','/admin/license',
                              '/admin/pages','/admin/site','/admin/health','/admin/email','/admin/marketing/seo',
                              '/admin/members/find','/admin/members/manage?id=1','/admin/packages','/admin/page/preview?id=1'):
                code, _=mod_req(forbidden)
                ensure('Moderator cannot enter privileged admin area '+forbidden,code == 403)
            package_registry = root / 'storage/packages/registry.json'
            prior_package_registry = package_registry.read_bytes()
            code, _ = mod_req('/admin/packages', {
                'csrf': mod_csrf.group(1), 'action': 'rollback_update', 'type': 'module',
                'id': 'http-acceptance', 'current_version': '1.1.0', 'previous_version': '1.0.0',
                'confirm_change': '1'
            })
            ensure('Moderator cannot mutate package versions even with valid CSRF',
                   code == 403 and package_registry.read_bytes() == prior_package_registry)
            code, denied_design=mod_req('/admin/design?frontend=1')
            ensure('Moderator cannot access private front-end editing workspace',
                   code==403 and 'data-visual-layout-editor' not in denied_design)
            code, _=mod_req('/admin/design?frontend=1',{
                'csrf':mod_csrf.group(1),'design_action':'layout_draft',
                'layout_revision':'1','layout_json':'{"version":1,"rows":[]}'})
            ensure('Moderator cannot mutate visual layout even with valid CSRF',code==403)
            code, mod_mfa=mod_req('/admin/security')
            ensure('Moderator may manage their own MFA',code == 200 and 'Two-factor authentication' in mod_mfa)
            subprocess.check_output(php_fixture + ['suspend-owner'],cwd=root)
            code, _ = req('/admin')
            ensure('Suspended administrator loses existing dashboard session',code == 302)
            code, suspended_signin = req('/admin/login')
            suspended_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',suspended_signin)
            ensure('Suspended account must sign in anew',code == 200 and suspended_csrf is not None)
            code, _ = req('/admin/login', {
                'email':'owner@example.test','password':'strong-example-admin-password',
                'csrf':suspended_csrf.group(1)
            })
            ensure('Suspended admin password cannot authenticate',code == 401)
            subprocess.check_output(php_fixture + ['reactivate-owner'],cwd=root)
            code, _ = req('/admin')
            ensure('Restoring account does not resurrect revoked session',code == 302)
            code, restored_login = req('/admin/login')
            restored_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',restored_login)
            ensure('Reactivated administrator gets a fresh login CSRF',restored_csrf is not None)
            code, _ = req('/admin/login', {
                'email':'owner@example.test','password':'strong-example-admin-password',
                'csrf':restored_csrf.group(1)
            })
            ensure('Reactivated administrator can sign in again',code == 303)
            code, tier_page = req('/admin/tiers')
            code, _, private_tier_cache, _=req_binary('/admin/tiers')
            ensure('Owner tier catalog is private and never cacheable',
                   code==200 and 'no-store' in private_tier_cache)
            ensure('Tier catalog loads for authenticated site administrator',
                   code == 200 and 'Create tier label' in tier_page
                   and 'A tier label is not proof of payment' in tier_page)
            tier_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"',tier_page)
            ensure('Tier catalog has CSRF-protected create form',tier_csrf is not None)
            code, _ = req('/admin/tiers', {
                'csrf':'invalid','action':'create','name':'Unsafe tier'
            })
            ensure('Tier creation refuses wrong CSRF',code == 403)
            code, _ = req('/admin/tiers', {
                'csrf':tier_csrf.group(1),'action':'create','name':' '
            })
            ensure('Tier creation rejects empty name',code == 422)
            initial_tier='Founders <script>alert(1)</script>'
            code, _ = req('/admin/tiers', {
                'csrf':tier_csrf.group(1),'action':'create','name':initial_tier
            })
            ensure('Tier label creation redirects without enabling payment',code == 303)
            code, tier_page = req('/admin/tiers')
            ensure('Stored tier labels are escaped in admin UI',
                   code == 200 and 'Founders &lt;script&gt;alert(1)&lt;/script&gt;' in tier_page
                   and 'Disabled (staging only)' in tier_page
                   and initial_tier not in tier_page)
            created_tier=re.search(r'name="tier_id" value="(\d+)"',tier_page)
            ensure('New tier has stable numeric ID',created_tier is not None)
            tier_id=created_tier.group(1)
            code, duplicate_tier = req('/admin/tiers', {
                'csrf':tier_csrf.group(1),'action':'create','name':initial_tier
            })
            ensure('Duplicate tier label refused',code == 422 and 'already exists' in duplicate_tier)
            code, stale_tier = req('/admin/tiers', {
                'csrf':tier_csrf.group(1),'action':'rename','tier_id':tier_id,
                'expected_name':'Old label','name':'Unauthorized overwrite'
            })
            ensure('Stale tier label rename refused',code == 422 and 'reload the catalog' in stale_tier)
            code, _ = req('/admin/tiers', {
                'csrf':tier_csrf.group(1),'action':'rename','tier_id':tier_id,
                'expected_name':initial_tier,'name':'Founders Circle'
            })
            ensure('Tier renamed in-place without changing stable ID',code == 303)
            code, renamed_tier=req('/admin/tiers')
            ensure('Renamed label displayed with original ID',
                   code == 200 and 'Founders Circle' in renamed_tier
                   and f'name="tier_id" value="{tier_id}"' in renamed_tier)
            code, plan_wizard=req('/admin/tiers?view=wizard')
            plan_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',plan_wizard)
            ensure('Guided membership wizard loads with safe four-step boundary',
                   code==200 and plan_csrf is not None and 'STEP 1 OF 4' in plan_wizard
                   and 'Saving does not activate checkout' in plan_wizard
                   and 'Save disabled plan draft' in plan_wizard)
            plan_fields={
                'csrf':plan_csrf.group(1),'action':'create_plan','name':'Sunset VIP',
                'description':'Private weekly releases for supporting members.',
                'benefits':'Weekly gallery\nEarly access','billing_mode':'monthly',
                'amount':'24.95','currency':'usd','duration_days':'30','renewal':'none'
            }
            code, invalid_plan=req('/admin/tiers',plan_fields)
            ensure('Monthly plan refuses missing renewal behavior',
                   code==422 and 'require manual or customer-authorized renewal' in invalid_plan)
            plan_fields['renewal']='customer_authorized_recurring'
            code, _=req('/admin/tiers',plan_fields)
            ensure('Membership wizard persists a disabled provider-neutral draft',code==303)
            code, persisted_plans=req('/admin/tiers')
            ensure('Reloaded catalog renders persisted pricing and benefits without enabling checkout',
                   code==200 and 'Sunset VIP' in persisted_plans and '24.95 USD / month' in persisted_plans
                   and 'Weekly gallery' in persisted_plans and 'Checkout and entitlement activation are unavailable from this workspace.' in persisted_plans
                   and 'DISABLED DRAFT' in persisted_plans)
            paid_tier=re.search(r'<tr><td>(\d+)</td><td>Sunset VIP</td>',persisted_plans)
            ensure('Persisted paid plan exposes only its stable internal tier target to the private promotion workflow',
                   paid_tier is not None)
            code, promotion_wizard=req('/admin/tiers?view=promotion')
            promotion_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',promotion_wizard)
            ensure('Private promotion draft workspace loads with disabled provider boundary',
                   code==200 and promotion_csrf is not None and 'Create promotion draft' in promotion_wizard
                   and 'DISABLED BY DESIGN' in promotion_wizard
                   and 'Saving cannot activate a code' in promotion_wizard
                   and 'Save disabled promotion draft' in promotion_wizard)
            promotion_fields={
                'csrf':promotion_csrf.group(1),'action':'create_promotion','code':'FOUNDERS-15',
                'name':'Founders spring campaign','description':'Bounded private promotion planning for founding members.',
                'tier_id':paid_tier.group(1),'discount_type':'percent','discount_percent':'95',
                'discount_amount':'5.00','currency':'USD','starts_on':'2027-03-01',
                'ends_on':'2027-03-31','max_redemptions':'250'
            }
            code, invalid_promotion=req('/admin/tiers',promotion_fields)
            ensure('Promotion planning refuses an excessive percentage',
                   code==422 and 'require 1–90 percent' in invalid_promotion)
            promotion_fields['discount_type']='fixed'
            promotion_fields['discount_amount']='30.00'
            code, excessive_fixed=req('/admin/tiers',promotion_fields)
            ensure('Fixed promotion cannot equal or exceed the configured plan price',
                   code==422 and 'remain below its configured price' in excessive_fixed)
            promotion_fields['discount_type']='percent'
            promotion_fields['discount_percent']='15'
            code, _=req('/admin/tiers',promotion_fields)
            ensure('Promotion workflow persists a private disabled provider-neutral draft',code==303)
            code, duplicate_promotion=req('/admin/tiers',promotion_fields)
            ensure('Duplicate promotion codes are refused without overwriting the retained draft',
                   code==422 and 'already exists' in duplicate_promotion)
            code, persisted_promotions=req('/admin/tiers')
            ensure('Reloaded catalog renders the escaped disabled campaign without checkout or entitlement controls',
                   code==200 and 'Founders spring campaign' in persisted_promotions
                   and '<code>FOUNDERS-15</code>' in persisted_promotions
                   and '15% off' in persisted_promotions and 'Sunset VIP' in persisted_promotions
                   and 'DISABLED PLANNING DRAFT' in persisted_promotions
                   and 'No activation, redemption, checkout, payment confirmation or entitlement path exists' in persisted_promotions)
            code, tier_guide=req('/admin')
            ensure('Guided setup reflects persisted tier state after reload',
                   code==200 and 'Stage membership labels</h3><span class="setup-step-status">Ready</span>' in tier_guide
                   and 'At least one local tier label exists' in tier_guide)
            code, _ = req('/admin/tiers', {
                'csrf':tier_csrf.group(1),'action':'deactivate','tier_id':tier_id
            })
            ensure('Admin tier catalog does not allow billing-affecting deactivation',code == 422)
            code, pages = req('/admin/pages')
            ensure('Pages admin lists draft homepage', code == 200 and 'Welcome' in pages)
            code, _, private_pages_cache, _=req_binary('/admin/pages')
            ensure('Owner-only saved page list forbids browser/proxy caching',
                   code==200 and 'no-store' in private_pages_cache)
            code, bad_pages=req('/admin/pages?before=not-an-id')
            ensure('Forged page list cursor fails without opening protected drafts',
                   code==422 and 'Invalid page list cursor' in bad_pages)
            code, write_directory=req('/admin/pages',{'csrf':'bad'})
            ensure('Page index never accepts a POST mutation',code==405)
            code, write_members=req('/admin/members',{'csrf':'bad'})
            ensure('Owner member directory remains read-only',code==405)
            code, bad_filter=req('/admin/pages?status=approved')
            ensure('Page status is never an adult-media approval action',
                   code==422 and 'Invalid page status' in bad_filter)
            code, editor = req('/admin/page')
            edit_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', editor)
            ensure('Page editor requires auth and token', code == 200 and edit_csrf is not None)
            ensure('Unsaved page preview is owner-only and visibly not published',
                   'id="page-live-title"' in editor
                   and 'id="page-live-body"' in editor
                   and 'Unsaved text preview' in editor
                   and 'Editing does not save or publish the page' in editor
                   and '<script defer src="/assets/page-editor.js"></script>' in editor)
            code, _ = req('/admin/page', {
                'csrf': edit_csrf.group(1), 'slug': 'safe-page',
                'title': 'Safe page', 'body': 'Hello <script>unsafe()</script>', 'status': 'published'
            })
            ensure('Page editor persists and redirects', code == 303)
            code, public = req('/p/safe-page')
            ensure('Published page escaped in frontend', code == 200 and '&lt;script&gt;' in public and '<script>unsafe()</script>' not in public)
            ensure('Owner-updated site brand is escaped in public page title and header',
                   'Owner &lt;Club&gt; &amp; More' in public
                   and 'Owner <Club> & More' not in public)
            code, seo_editor=req('/admin/marketing/seo')
            seo_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',seo_editor)
            seo_page=re.search(r'<option value="(\d+)">Safe page · safe-page · published</option>',seo_editor)
            ensure('Installed owner SEO editor separates private draft and explicit publication',
                   code==200 and seo_csrf is not None and seo_page is not None
                   and 'Search &amp; social metadata' in seo_editor
                   and 'Private SEO draft saved' not in seo_editor
                   and 'PUBLISH PAGE SEO' in seo_editor)
            seo_page_id=seo_page.group(1)
            code, refused=req('/admin/marketing/seo',{
                'csrf':'bad','action':'save','page_id':seo_page_id,'revision':'0',
                'meta_title':'Creator search home','meta_description':'A bounded public search description for the creator homepage.',
                'social_title':'Creator social home','social_description':'A bounded public social description for sharing the creator homepage.',
                'indexable':'1'})
            ensure('Installed SEO draft mutation requires owner CSRF',code==403)
            seo_draft={
                'csrf':seo_csrf.group(1),'action':'save','page_id':seo_page_id,'revision':'0',
                'meta_title':'Creator search home','meta_description':'A bounded public search description for the creator homepage.',
                'social_title':'Creator social home','social_description':'A bounded public social description for sharing the creator homepage.',
                'indexable':'1'}
            code,_=req('/admin/marketing/seo',seo_draft)
            ensure('Owner saves installed private SEO draft with PRG',code==303)
            code,stale=req('/admin/marketing/seo',seo_draft)
            ensure('Stale installed SEO tab cannot overwrite a newer draft',code==422 and 'changed; reload' in stale)
            code, draft_public=req('/p/safe-page')
            ensure('Private SEO draft does not change public metadata',
                   code==200 and 'Creator search home' not in draft_public
                   and 'A bounded public search description' not in draft_public)
            code, seo_saved=req('/admin/marketing/seo?page='+seo_page_id)
            seo_revision=re.search(r'name="revision" value="(\d+)"',seo_saved)
            ensure('Saved installed SEO draft persists after fresh request',
                   code==200 and seo_revision is not None and seo_revision.group(1)=='1'
                   and 'value="Creator search home"' in seo_saved)
            code,refused=req('/admin/marketing/seo',{
                'csrf':seo_csrf.group(1),'action':'publish','page_id':seo_page_id,
                'revision':'1','confirmation':'publish'})
            ensure('SEO publication requires exact typed confirmation',code==422 and 'confirmation exactly' in refused)
            code,_=req('/admin/marketing/seo',{
                'csrf':seo_csrf.group(1),'action':'publish','page_id':seo_page_id,
                'revision':'1','confirmation':'PUBLISH PAGE SEO'})
            ensure('Installed SEO snapshot publishes with PRG',code==303)
            code, public_headers, published_home=req_headers('/p/safe-page')
            ensure('Published installed page emits bounded SEO, canonical and social metadata',
                   code==200 and public_headers.get('X-Robots-Tag')=='index,follow'
                   and '<title>Creator search home</title>' in published_home
                   and '<meta name="description" content="A bounded public search description for the creator homepage.">' in published_home
                   and '<link rel="canonical" href="https://127.0.0.1/p/safe-page">' in published_home
                   and '<meta property="og:title" content="Creator social home">' in published_home
                   and '<meta property="og:url" content="https://127.0.0.1/p/safe-page">' in published_home
                   and '<meta name="twitter:title" content="Creator social home">' in published_home
                   and '<meta name="twitter:description" content="A bounded public social description for sharing the creator homepage.">' in published_home)
            code, content_type, cache, sitemap_bytes=req_binary('/sitemap.xml')
            sitemap=sitemap_bytes.decode('utf-8',errors='replace')
            ensure('Installed sitemap contains only licensed-domain published page locations',
                   code==200 and content_type.startswith('application/xml') and 'max-age=300' in cache
                   and '<loc>https://127.0.0.1/</loc>' not in sitemap
                   and '<loc>https://127.0.0.1/p/safe-page</loc>' in sitemap
                   and '/admin' not in sitemap and '/members' not in sitemap and 'http://127.0.0.1' not in sitemap)
            code, robots_type, robots_cache, robots_bytes=req_binary('/robots.txt')
            robots=robots_bytes.decode('utf-8',errors='replace')
            ensure('Installed robots policy uses licensed sitemap and covers exact protected roots',
                   code==200 and robots_type.startswith('text/plain') and 'max-age=300' in robots_cache
                   and 'Disallow: /admin\n' in robots and 'Disallow: /members\n' in robots
                   and 'Disallow: /media\n' in robots and 'Sitemap: https://127.0.0.1/sitemap.xml' in robots)
            head_code, head_headers, head_body=req_headers('/sitemap.xml','HEAD')
            ensure('Discovery endpoints support bodyless HEAD requests',
                   head_code==200 and head_body=='' and head_headers.get('Content-Type','').startswith('application/xml'))
            code, seo_published=req('/admin/marketing/seo?page='+seo_page_id)
            published_revision=re.search(r'name="revision" value="(\d+)"',seo_published)
            ensure('Published SEO state persists independently of the private editor request',
                   code==200 and published_revision is not None and published_revision.group(1)=='2'
                   and 'Index and follow' in seo_published)
            noindex_draft={
                'csrf':seo_csrf.group(1),'action':'save','page_id':seo_page_id,'revision':'2',
                'meta_title':'Creator search home','meta_description':'A bounded public search description for the creator homepage.',
                'social_title':'Creator social home','social_description':'A bounded public social description for sharing the creator homepage.'}
            code,_=req('/admin/marketing/seo',noindex_draft)
            ensure('Owner can privately stage a noindex revision',code==303)
            code,_=req('/admin/marketing/seo',{
                'csrf':seo_csrf.group(1),'action':'publish','page_id':seo_page_id,
                'revision':'3','confirmation':'PUBLISH PAGE SEO'})
            ensure('Owner explicitly publishes noindex revision',code==303)
            code, noindex_headers, noindex_home=req_headers('/p/safe-page')
            code_sitemap, _, _, noindex_sitemap_bytes=req_binary('/sitemap.xml')
            noindex_sitemap=noindex_sitemap_bytes.decode('utf-8',errors='replace')
            ensure('Published noindex is enforced in response metadata and sitemap discovery',
                   code==200 and noindex_headers.get('X-Robots-Tag')=='noindex,nofollow'
                   and '<meta name="robots" content="noindex,nofollow">' in noindex_home
                   and code_sitemap==200 and '<loc>https://127.0.0.1/p/safe-page</loc>' not in noindex_sitemap)
            code, seo_noindex=req('/admin/marketing/seo?page='+seo_page_id)
            ensure('Noindex publication remains visible only as bounded manager state',
                   code==200 and 'No index, no follow' in seo_noindex)
            code,_=req('/admin/marketing/seo',{
                'csrf':seo_csrf.group(1),'action':'unpublish','page_id':seo_page_id,
                'published_revision':'4','confirmation':'REMOVE PAGE SEO'})
            ensure('Owner can explicitly remove only the SEO snapshot',code==303)
            code, restored_headers, restored_home=req_headers('/p/safe-page')
            code_sitemap, _, _, restored_sitemap_bytes=req_binary('/sitemap.xml')
            ensure('Removing SEO snapshot restores safe CMS defaults without deleting the draft or page',
                   code==200 and restored_headers.get('X-Robots-Tag')=='index,follow'
                   and 'Creator search home' not in restored_home
                   and code_sitemap==200 and '<loc>https://127.0.0.1/p/safe-page</loc>' in restored_sitemap_bytes.decode('utf-8',errors='replace'))
            # A published page may be intentionally unlisted, but that does
            # not grant secrecy: its direct URL still works, with escaped text.
            code, _=req('/admin/page',{
                'csrf':edit_csrf.group(1),'slug':'unlisted','title':'Unlisted public page',
                'body':'Public even without menu link','status':'published',
                'show_in_menu':'0','nav_position':'7'
            })
            ensure('Site owner can create a published unlisted page',code==303)
            code, unlisted_public=req('/p/unlisted')
            ensure('Unlisted page retains its independently published public URL',
                   code==200 and 'Unlisted public page' in unlisted_public
                   and 'href="/p/unlisted"' not in unlisted_public)
            code, saved_list=req('/admin/pages')
            unlisted_match=re.search(r'Unlisted public page</td><td>unlisted</td><td>published</td>'
                                      r'<td><a href="/admin/page\?id=(\d+)"',saved_list)
            ensure('Owner can reopen the unlisted page',code==200 and unlisted_match is not None)
            unlisted_id=unlisted_match.group(1)
            # An older open editor tab without m17 menu controls cannot
            # silently expose an unlisted link or reset menu ordering.
            code, legacy_edit=req('/admin/page?id='+unlisted_id,{
                'csrf':edit_csrf.group(1),'revision':'1',
                'slug':'unlisted','title':'Unlisted public page',
                'body':'Still public but unlisted','status':'published'
            })
            ensure('Legacy page form preserves menu settings when fields are absent',
                   code==303)
            code, still_unlisted=req('/p/safe-page')
            ensure('Unlisted page is not added to menu by old form',
                   code==200 and 'href="/p/unlisted"' not in still_unlisted)
            code, unlisted_form=req('/admin/page?id='+unlisted_id)
            unlisted_revision=re.search(r'name="revision" value="(\d+)"',unlisted_form)
            ensure('Unlisted page form retains explicit hidden navigation checkbox and order',
                   code==200 and unlisted_revision is not None
                   and 'name="show_in_menu" value="0"' in unlisted_form
                   and 'name="nav_position" type="number" min="0" max="999" value="7"' in unlisted_form)
            code, _=req('/admin/page?id='+unlisted_id,{
                'csrf':edit_csrf.group(1),'revision':unlisted_revision.group(1),
                'slug':'unlisted','title':'Unlisted public page','body':'Now listed',
                'status':'published','show_in_menu':'1','nav_position':'7'
            })
            ensure('Owner can opt page into the public menu without unpublishing',code==303)
            code, public=req('/p/safe-page')
            ensure('Published listed page appears in the public navigation',
                   code==200 and 'href="/p/unlisted"' in public)
            # A saved draft can be previewed under the existing administrator
            # session without making the draft visible to public visitors.
            code, _ = req('/admin/page', {
                'csrf':edit_csrf.group(1), 'slug':'secret-preview',
                'title':'Unpublished <b>preview</b>',
                'body':'Private <script>not_public()</script>',
                'status':'draft'
            })
            ensure('Unpublished draft page saved for admin preview',code == 303)
            code, _ = req('/p/secret-preview')
            ensure('Saved draft cannot be accessed on its public URL',code == 404)
            code, saved_pages = req('/admin/pages')
            draft_saved_match = re.search(
                r'<tr><td>Unpublished &lt;b&gt;preview&lt;/b&gt;</td><td>secret-preview</td><td>draft</td>'
                r'<td><a href="/admin/page\?id=(\d+)"',saved_pages)
            ensure('Saved draft lists private preview control',
                   code == 200 and draft_saved_match is not None
                   and 'Preview saved' in saved_pages)
            saved_draft_id=draft_saved_match.group(1)
            code, saved_preview = req('/admin/page/preview?id='+saved_draft_id)
            ensure('Authenticated saved draft renders safe public-site themed preview',
                   code == 200 and 'ADMIN PREVIEW — SAVED PAGE' in saved_preview
                   and 'Unpublished &lt;b&gt;preview&lt;/b&gt;' in saved_preview
                   and 'Private &lt;script&gt;not_public()&lt;/script&gt;' in saved_preview
                   and '<script>not_public()</script>' not in saved_preview)
            code, _, preview_cache, _=req_binary('/admin/page/preview?id='+saved_draft_id)
            ensure('Private draft preview is not browser/proxy cacheable',
                   code == 200 and 'no-store' in preview_cache)
            code, _ = req('/admin/page/preview?id=not-a-page')
            ensure('Malformed draft preview ID is neutral not-found',code == 404)
            code, _ = req('/admin/page/preview?id='+saved_draft_id,{'csrf':edit_csrf.group(1)})
            ensure('Private draft preview is read-only GET',code == 405)
            # Two page editor tabs cannot silently overwrite each other's saved
            # draft text, status, or public visibility.
            code, draft_form=req('/admin/page?id='+saved_draft_id)
            first_revision=re.search(r'name="revision" value="(\d+)"',draft_form)
            ensure('Existing page editor supplies an opaque monotonic revision',
                   code==200 and first_revision is not None)
            ensure('Unsaved draft preview renders saved private plain text escaped',
                   '<h4 id="page-live-title">Unpublished &lt;b&gt;preview&lt;/b&gt;</h4>' in draft_form
                   and 'Private &lt;script&gt;not_public()&lt;/script&gt;' in draft_form
                   and '<script>not_public()</script>' not in draft_form)
            draft_revision=first_revision.group(1)
            code, _=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'revision':draft_revision,'slug':'secret-preview',
                'title':'Updated safe draft','body':'Author one wins','status':'draft'
            })
            ensure('First page editor tab saves revision',code==303)
            code, stale_page=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'revision':draft_revision,'slug':'secret-preview',
                'title':'Stale public overwrite','body':'Should never publish','status':'published'
            })
            ensure('Stale page revision is refused rather than accidentally published',
                   code==200 and 'Page changed; reload before saving.' in stale_page)
            code, public_draft=req('/p/secret-preview')
            ensure('Concurrent stale publication attempt leaves private page unavailable',
                   code==404)
            code, updated_preview=req('/admin/page/preview?id='+saved_draft_id)
            ensure('Newest page text survives refused stale writer',
                   code==200 and 'Updated safe draft' in updated_preview
                   and 'Stale public overwrite' not in updated_preview)
            code, clone_form=req('/admin/page?id='+saved_draft_id)
            latest_revision=re.search(r'name="revision" value="(\d+)"',clone_form)
            ensure('Saved page exposes private draft duplicate form',
                   code==200 and latest_revision is not None
                   and 'name="action" value="duplicate"' in clone_form)
            code, _=req('/admin/page?id='+saved_draft_id,{
                'csrf':'incorrect','action':'duplicate',
                'revision':latest_revision.group(1),'new_slug':'private-safe-copy'
            })
            ensure('Private duplicate requires administrator CSRF',code==403)
            code, _=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'action':'duplicate',
                'revision':draft_revision,'new_slug':'stale-copy'
            })
            ensure('Private duplicate denies a stale source revision',code==200)
            code, private_copy_resp=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'action':'duplicate',
                'revision':latest_revision.group(1),'new_slug':'private-safe-copy'
            })
            ensure('Fresh duplicate creates an unpublished page only',code==303)
            code, copy_public=req('/p/private-safe-copy')
            ensure('Duplicated private draft cannot be reached on public URL',code==404)
            code, original_preview=req('/admin/page/preview?id='+saved_draft_id)
            ensure('Source page remains unchanged when copied',
                   code==200 and 'Updated safe draft' in original_preview)
            code, revision_form=req('/admin/page?id='+saved_draft_id)
            ensure('Owner may browse private page snapshots after two saves',
                   code==200 and 'Private page revision history' in revision_form
                   and 'name="action" value="restore"' in revision_form
                   and 'name="history_revision" value="1"' in revision_form
                   and 'Preview revision' in revision_form)
            historic_url='/admin/page/history?id='+saved_draft_id+'&revision=1'
            code, historical_text=req(historic_url)
            ensure('Historic snapshot is privately viewable with escaped original text',
                   code==200 and 'PRIVATE SAVED REVISION' in historical_text
                   and 'Unpublished &lt;b&gt;preview&lt;/b&gt;' in historical_text
                   and 'Private &lt;script&gt;not_public()&lt;/script&gt;' in historical_text
                   and '<script>not_public()</script>' not in historical_text)
            code, _, history_cache, _=req_binary(historic_url)
            ensure('Historical page text is marked private and never cacheable',
                   code==200 and 'no-store' in history_cache)
            code, historical_missing=req('/admin/page/history?id='+saved_draft_id+'&revision=999')
            ensure('Unknown historical versions never reveal current page text',code==404)
            code, historical_wrong_method=req(historic_url,{'csrf':edit_csrf.group(1)})
            ensure('Historical snapshot preview is read-only GET',code==405)
            code, _=req('/admin/page?id='+saved_draft_id,{
                'csrf':'bad','action':'restore','revision':'2','history_revision':'1'
            })
            ensure('History restoration must pass administrator CSRF',code==403)
            code, stale_history=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'action':'restore',
                'revision':'1','history_revision':'1'
            })
            ensure('History restoration rejects invalid or replayed versions',
                   code==200 and 'Invalid saved page revision' in stale_history)
            code, _=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'action':'restore',
                'revision':'2','history_revision':'1'
            })
            ensure('Earlier private draft content is restored as new draft revision',
                   code==303)
            code, restored_preview=req('/admin/page/preview?id='+saved_draft_id)
            ensure('Restored historic draft text is safely escaped, not published',
                   code==200 and 'Unpublished &lt;b&gt;preview&lt;/b&gt;' in restored_preview
                   and 'Private &lt;script&gt;not_public()&lt;/script&gt;' in restored_preview
                   and 'Updated safe draft' not in restored_preview)
            code, still_private=req('/p/secret-preview')
            ensure('History restoration cannot accidentally publish a saved draft',code==404)
            code, replay=req('/admin/page?id='+saved_draft_id,{
                'csrf':edit_csrf.group(1),'action':'restore',
                'revision':'2','history_revision':'1'
            })
            ensure('Replaying an old page-restore form does not overwrite newer text',
                   code==200 and 'Page changed; reload before restoring.' in replay)
            # Authenticated Visual Design Studio: correct theme and escaped homepage content.
            code, studio = req('/admin/design')
            ensure('Design Studio available after migration', code == 200 and 'Noir Atelier' in studio and 'Velvet Club' in studio)
            studio_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', studio)
            studio_revision=re.search(r'name="page_revision" value="(\d+)"',studio)
            ensure('Studio has anti-CSRF token and homepage revision',
                   studio_csrf is not None and studio_revision is not None)
            ensure('Owner can edit all three homepage information cards',
                   all(f'name="highlight_{i}_title"' in studio
                       and f'name="highlight_{i}_body"' in studio for i in (1,2,3)))
            ensure('Studio renders all three safely escaped live information-card previews',
                   all(f'id="preview-highlight-title-{i}"' in studio
                       and f'id="preview-highlight-body-{i}"' in studio
                       for i in (1,2,3)))
            ensure('Live drag/resize slider controls are rendered',
                   all(f'name="{field}"' in studio for field in ('cutout_x','cutout_y','cutout_width')))
            code, brand_styles=req('/admin/design?brand_styles=1')
            brand_color_revision=re.search(r'name="colors_revision" value="(\d+)"',brand_styles)
            brand_text_revision=re.search(r'name="styles_revision" value="(\d+)"',brand_styles)
            ensure('Installed design studio exposes four coordinated private brand recipes',
                   code==200 and brand_styles.count('class="brand-style-card ') == 4
                   and 'Noir Atelier' in brand_styles and 'Rose Editorial' in brand_styles
                   and brand_color_revision is not None and brand_text_revision is not None)
            brand_request={
                'csrf':studio_csrf.group(1),'design_action':'brand_style_apply',
                'brand_style_id':'midnight-teal',
                'colors_revision':brand_color_revision.group(1),
                'styles_revision':brand_text_revision.group(1),
            }
            code, _=req('/admin/design',dict(brand_request,csrf='bad',confirm_brand_style='1'))
            ensure('Brand recipe application requires administrator CSRF',code==403)
            code, refused_brand=req('/admin/design',brand_request)
            ensure('Brand recipe application requires explicit replacement confirmation',
                   code==422 and 'Confirm replacing both private style drafts' in refused_brand)
            code, _=req('/admin/design',dict(brand_request,confirm_brand_style='1'))
            ensure('Confirmed brand recipe atomically updates private style drafts',code==303)
            code, brand_styles=req('/admin/design?brand_styles=1&result=brand-style-applied')
            ensure('Installed brand workspace reports private draft application without publication',
                   code==200 and 'Recipe copied to both private style drafts' in brand_styles
                   and 'Published snapshots remain independent' in brand_styles)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                brand_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': brand_cookies, 'mode': 'brand-styles'}),
                    text=True, cwd=root, timeout=120, check=True)
            code, invalid= req('/admin/design', {
                'csrf':studio_csrf.group(1), 'theme':'noir-gold','accent':'#d9ae75',
                'image_side':'right','image_size':'large','hero_asset':'none',
                'cutout_x':'101','cutout_y':'50','cutout_width':'80',
                'title':'Rejected coordinates','body':'Must not save'
            })
            ensure('Out-of-range placement POST is rejected', code == 422)
            code, invalid= req('/admin/design', {
                'csrf':studio_csrf.group(1), 'theme':'noir-gold','accent':'#d9ae75',
                'image_side':'right','image_size':'large','hero_asset':'none',
                'cutout_x':'50','cutout_y':'50','cutout_width':'80%;body{display:none}',
                'title':'CSS injection','body':'Must not save'
            })
            ensure('CSS injection in placement is rejected', code == 422)
            code, bad = req('/admin/design', {
                'csrf':'invalid', 'theme':'noir-gold', 'accent':'#d9ae75',
                'image_side':'right', 'image_size':'large', 'hero_asset':'none',
                'cutout_x':'50','cutout_y':'50','cutout_width':'80',
                'title':'Unsafe', 'body':'should not save'
            })
            ensure('Design Studio POST requires CSRF', code == 403)
            code, _ = req('/admin/design', {
                'csrf':studio_csrf.group(1), 'theme':'rose-ivory', 'accent':'#ae758b',
                'image_side':'left', 'image_size':'medium', 'hero_asset':'none',
                'cutout_x':'24','cutout_y':'70','cutout_width':'61',
                'page_revision':studio_revision.group(1),
                'title':'Hello <studio>', 'body':'A safe and elegant welcome',
                'highlight_1_title':'Owner <welcome>',
                'highlight_1_body':'A & community note',
                'highlight_2_title':'Member accounts',
                'highlight_2_body':'Dedicated account access with privacy-first safeguards.',
                'highlight_3_title':'Made personal',
                'highlight_3_body':'Pages and styling curated by your site administrator.'
            })
            ensure('Valid design saves with redirect', code == 303)
            code, private_home = req('/')
            ensure('Homepage remains draft until published', code == 503)
            code, designcss = req('/design.css')
            ensure(f'Validated custom palette delivered (HTTP {code}, body={designcss[:180]!r})',
                   code == 200 and '#ae758b' in designcss and '--cutout-x:24%' in designcss
                   and '--cutout-y:70%' in designcss and '--cutout-width:61%' in designcss)
            code, noasset = req('/design/asset/12')
            ensure('Unknown or unselected image refused', code == 404)
            # Regular page editor exclusively controls the homepage publishing status.
            code, pages = req('/admin/pages')
            home_match = re.search(r'(?s)<tr><td>Hello &lt;studio&gt;</td><td>home</td><td>draft</td><td><a href="/admin/page\?id=(\d+)"', pages)
            ensure('Design saves escaped homepage but keeps draft', code == 200 and home_match is not None)
            home_id=home_match.group(1)
            code, home_editor=req('/admin/page?id='+home_id)
            home_revision=re.search(r'name="revision" value="(\d+)"',home_editor)
            ensure('Homepage editor carries current revision and locks reserved URL',
                   code==200 and home_revision is not None
                   and 'readonly aria-describedby="page-home-slug-note"' in home_editor)
            code, denied_home_rename=req('/admin/page?id='+home_id,{
                'csrf':studio_csrf.group(1),'revision':home_revision.group(1),
                'slug':'renamed-home','title':'Broken home','body':'Do not relocate homepage',
                'status':'published'
            })
            ensure('Owner may not rename or accidentally publish the homepage under another URL',
                   code==200 and 'homepage URL slug is reserved' in denied_home_rename)
            code, still_private_home=req('/')
            ensure('Rejected homepage rename retains private draft state',
                   code==503 and 'Broken home' not in still_private_home)
            code, _ = req('/admin/page?id='+home_id, {
                'csrf':studio_csrf.group(1),'id':home_id,'slug':'home',
                'revision':home_revision.group(1),
                'title':'Hello <studio>', 'body':'A safe and elegant welcome', 'status':'published'
            })
            ensure('Homepage publishing is separate explicit action', code == 303)
            code, homepage_guide=req('/admin')
            ensure('Guided setup reflects persisted homepage publication after reload',
                   code==200 and 'Prepare the public homepage</h3><span class="setup-step-status">Ready</span>' in homepage_guide
                   and 'homepage currently has a published revision' in homepage_guide)
            code, public_home = req('/')
            ensure('Published homepage uses selected layout and escapes text',
                   code == 200 and 'theme-rose-ivory' in public_home and 'Hello &lt;studio&gt;' in public_home and 'Hello <studio>' not in public_home)
            code, literal_headers, literal_home=req_headers('/')
            ensure('Allowed literal CMS title characters keep canonical metadata and consistent indexing',
                   code==200 and literal_headers.get('X-Robots-Tag')=='index,follow'
                   and '<title>Hello &lt;studio&gt;</title>' in literal_home
                   and '<meta name="robots" content="index,follow">' in literal_home
                   and '<meta property="og:title" content="Hello &lt;studio&gt;">' in literal_home
                   and '<link rel="canonical" href="https://127.0.0.1/">' in literal_home)
            ensure('Custom homepage information cards render as escaped public plain text',
                   'Owner &lt;welcome&gt;' in public_home
                   and 'A &amp; community note' in public_home
                   and 'Owner <welcome>' not in public_home)
            # Real HTTP front-end design lifecycle: existing administrator session,
            # CSRF, revision checks, draft isolation, publishing and reset.
            anon=urllib.request.build_opener(NoRedirect)
            def anonymous(path):
                try:
                    response=anon.open(f'http://127.0.0.1:{port}{path}',timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    response=err
                with response:
                    return response.status,response.headers,response.read().decode('utf-8',errors='replace')
            status, headers, _=anonymous('/?edit=1')
            ensure('Public edit entry requires the administrator authentication gate',
                   status==302 and headers.get('Location')=='/admin/login')
            status, headers, guest_edit=anonymous('/admin/design?frontend=1')
            ensure('Legacy front-end editor entry remains protected',
                   status==302 and headers.get('Location')=='/admin/login'
                   and 'data-visual-layout-editor' not in guest_edit)
            code, themed=req('/?edit=1')
            ensure('Authenticated live editor stays on and renders the actual themed page',
                   code==200 and 'theme-rose-ivory' in themed and 'frontend-edit-main' in themed
                   and 'data-live-page-editor' in themed and 'LIVE PAGE EDITOR' in themed
                   and 'A safe and elegant welcome' in themed
                   and 'action="/admin/design?live=1"' in themed
                   and 'href="/admin/design/live.css"' in themed
                   and '/assets/live-page-editor.js' in themed
                   and 'data-live-workspace-panel="components"' in themed
                   and 'data-live-component="text"' in themed
                   and 'href="/admin/design/image-recovery"' in themed
                   and 'data-live-workspace-panel="styles"' in themed
                   and 'data-live-structure-fields' in themed
                   and 'Open structural builder' not in themed)
            status,nav_headers,_=anonymous('/p/safe-page?edit=1')
            ensure('Anonymous page editor never exposes its private page identity or draft',
                   status==302 and nav_headers.get('Location')=='/admin/login')
            code,safe_page_editor=req('/p/safe-page?edit=1')
            nav_scope=re.search(r'name="layout_page" value="(\d+)"',safe_page_editor)
            ensure('Authenticated page editor binds the public route to a server-owned page identity',
                   code==200 and nav_scope is not None and 'data-live-page-editor' in safe_page_editor)
            navigation_page_id=int(nav_scope.group(1))
            code,navigation_builder=req('/admin/design?navigation=1')
            navigation_revision=re.search(r'name="navigation_revision" value="(\d+)"',navigation_builder)
            navigation_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',navigation_builder)
            ensure('Installed Global Navigation Builder exposes safe draft controls',
                   code==200 and navigation_revision is not None and navigation_csrf is not None
                   and 'Global Navigation Builder' in navigation_builder
                   and 'Validated external link' in navigation_builder
                   and 'Private responsive preview' in navigation_builder
                   and 'Always routes to <code>/members/login</code>' in navigation_builder
                   and 'Billing and entitlement decisions remain server-owned' in navigation_builder)
            navigation_revision_value=int(navigation_revision.group(1))
            navigation_items=[
                {'page_id':navigation_page_id,'label':'Explore safely'},
                {'type':'external','url':'https://support.example.test/help','label':'Support <safe>'}
            ]
            navigation_payload={
                'csrf':navigation_csrf.group(1),'design_action':'navigation_save',
                'navigation_revision':str(navigation_revision_value),'navigation_json':json.dumps(navigation_items),
                'navigation_settings[signin][visible]':'1','navigation_settings[signin][label]':'Secure sign in',
                'navigation_settings[membership][visible]':'1','navigation_settings[membership][label]':'Join VIP',
                'navigation_settings[member][visible]':'1','navigation_settings[member][label]':'My account',
                'navigation_settings[desktop][layout]':'left','navigation_settings[desktop][density]':'compact',
                'navigation_settings[mobile][layout]':'wrap','navigation_settings[mobile][actions]':'stacked',
                'navigation_settings[position]':'overlay',
                'navigation_settings[sticky]':'1','navigation_settings[transparent]':'1'
            }
            code,_=req('/admin/design',{**navigation_payload,'csrf':'invalid'})
            ensure('Global navigation draft mutation requires CSRF',code==403)
            code,_=req('/admin/design',navigation_payload)
            ensure('Validated internal/external navigation draft persists through real HTTP',code==303)
            code,saved_navigation=req('/admin/design?navigation=1')
            ensure('Saved navigation draft reloads with responsive settings and private preview',
                   code==200 and 'Support &lt;safe&gt;' in saved_navigation and 'value="left" selected' in saved_navigation
                   and 'name="navigation_settings[sticky]" value="1" checked' in saved_navigation
                   and 'Private draft history' in saved_navigation)
            code,unsafe_external=req('/admin/design',{**navigation_payload,'navigation_revision':str(navigation_revision_value+1),
                'navigation_json':json.dumps([{'type':'external','url':'javascript:alert(1)','label':'Unsafe'}])})
            ensure('Global navigation rejects script external URL server-side',code==422 and 'HTTPS external URL' in unsafe_external)
            code,_=req('/admin/design',{
                'csrf':navigation_csrf.group(1),'design_action':'navigation_publish',
                'navigation_revision':str(navigation_revision_value+1),'confirm_navigation':'1'})
            ensure('Explicit Global Navigation publication succeeds',code==303)
            status,_,published_navigation=anonymous('/')
            ensure('Published Global Navigation uses fixed routes, escaped external label and bounded classes',
                   status==200 and 'href="https://support.example.test/help"' in published_navigation
                   and 'Support &lt;safe&gt;' in published_navigation and 'Support <safe>' not in published_navigation
                   and 'href="/members/login">Secure sign in</a>' in published_navigation
                   and 'href="/join">Join VIP' in published_navigation
                   and all(value in published_navigation for value in ['nav-desktop-left','nav-density-compact','nav-mobile-wrap','nav-mobile-actions-stacked','nav-position-overlay','nav-sticky','nav-transparent']))
            default_settings={
                'navigation_settings[signin][visible]':'1','navigation_settings[signin][label]':'Sign in',
                'navigation_settings[membership][visible]':'1','navigation_settings[membership][label]':'Get access',
                'navigation_settings[member][visible]':'1','navigation_settings[member][label]':'Member account',
                'navigation_settings[desktop][layout]':'balanced','navigation_settings[desktop][density]':'comfortable',
                'navigation_settings[mobile][layout]':'scroll','navigation_settings[mobile][actions]':'inline',
                'navigation_settings[position]':'standard'
            }
            code,_=req('/admin/design',{'csrf':navigation_csrf.group(1),'design_action':'navigation_save',
                'navigation_revision':str(navigation_revision_value+1),'navigation_json':'[]',**default_settings})
            ensure('New private navigation draft does not mutate published snapshot',code==303)
            status,_,still_published_navigation=anonymous('/')
            ensure('Published navigation snapshot remains immutable after later private save',
                   status==200 and 'Support &lt;safe&gt;' in still_published_navigation and 'nav-sticky' in still_published_navigation)
            code,_=req('/admin/design',{'csrf':navigation_csrf.group(1),'design_action':'navigation_restore',
                'navigation_revision':str(navigation_revision_value+2),'source_revision':str(navigation_revision_value+1)})
            ensure('Navigation history restore creates a new private revision',code==303)
            code, _, cache, _=req_binary('/?edit=1')
            ensure('Live page editor is private and not cacheable',code==200 and 'no-store' in cache)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                editor_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': editor_cookies, 'mode': 'editor'}),
                    text=True, cwd=root, timeout=120, check=True)
                code,themed=req('/?edit=1')
                ensure('Browser draft persisted to actual HTTP editor',
                       code==200 and 'Gate8 browser private draft' in themed)
                status,_,browser_live=anonymous('/')
                ensure('Browser-created draft stays private',
                       status==200 and 'Gate8 browser private draft' not in browser_live)
            layout_revision=re.search(r'name="layout_revision" value="(\d+)"',themed)
            ensure('Themed editor includes saved revision',layout_revision is not None)
            rev=int(layout_revision.group(1))
            doc={'version':1,'rows':[{'columns':[{'width':12,'elements':[
                {'type':'text','text':'Synthetic draft <private>','size':28,'align':'center','color_hex':'#aabbcc'}
            ]}],'gap':12}]}
            payload={'csrf':studio_csrf.group(1),'design_action':'layout_draft',
                     'layout_revision':str(rev),'layout_json':json.dumps(doc)}
            code,_=req('/admin/design?frontend=1',{**payload,'csrf':'invalid'})
            ensure('Front-end draft save requires CSRF',code==403)
            code,_=req('/admin/design?frontend=1',payload)
            ensure('Authenticated front-end draft save succeeds',code==303)
            code,stale=req('/admin/design?frontend=1',payload)
            ensure('Front-end stale draft save refused',code==422 and 'another session' in stale)
            code,saved=req('/?edit=1')
            ensure('Saved private draft remains accessible to administrator',
                   code==200 and 'Synthetic draft &lt;private&gt;' in saved)
            code,private_css=req('/admin/design/live.css')
            ensure('Live editor receives private draft colors only through its authenticated stylesheet',
                   code==200 and 'vl-custom-text-aabbcc' in private_css)
            status,_,live=anonymous('/')
            ensure('Anonymous public page does not show private draft or editor',
                   status==200 and 'Synthetic draft' not in live and 'data-visual-layout-editor' not in live)
            code,css=req('/design.css')
            ensure('Private custom colors are not in public CSS',code==200 and 'vl-custom-text-aabbcc' not in css)
            publish={'csrf':studio_csrf.group(1),'design_action':'layout_publish',
                     'layout_revision':str(rev+1)}
            code,_=req('/admin/design?frontend=1',publish)
            ensure('Publishing requires explicit confirmation',code==422)
            code,_=req('/admin/design?frontend=1',{**publish,'confirm_publication':'1'})
            ensure('Explicit publication makes saved revision live',code==303)
            status,_,live=anonymous('/')
            ensure('Public layout contains escaped published content only',
                   status==200 and 'Synthetic draft &lt;private&gt;' in live
                   and 'Synthetic draft <private>' not in live and 'data-visual-layout-editor' not in live)
            code,css=req('/design.css')
            ensure('Published custom color appears in CSS',code==200 and 'vl-custom-text-aabbcc' in css)
            bundle_request={'csrf':studio_csrf.group(1),'design_action':'site_bundle_export'}
            code,bundle_json=req('/admin/design',bundle_request)
            ensure('Authorized portable bundle includes published layout',code==200 and any(
                entry['scope']=='home' and 'Synthetic draft' in json.dumps(entry['layout'])
                for entry in json.loads(bundle_json)['layouts']))
            code,_=req('/admin/design',{**bundle_request,'csrf':'invalid'})
            ensure('Bundle export requires CSRF',code==403)
            doc['rows'][0]['columns'][0]['elements'][0]['text']='Newer private autosave'
            code,result=req('/admin/design?frontend=1',{**payload,'layout_revision':str(rev+1),
                            'layout_json':json.dumps(doc),'layout_autosave':'1'})
            ensure('Real authenticated autosave returns next revision',
                   code==200 and json.loads(result)=={'saved':True,'revision':rev+2})
            status,_,live=anonymous('/')
            ensure('Autosave cannot modify published snapshot',
                   status==200 and 'Synthetic draft' in live and 'Newer private autosave' not in live)
            code,bundle_json=req('/admin/design',bundle_request)
            ensure('Export omits newer private layout',code==200 and 'Synthetic draft' in bundle_json and 'Newer private autosave' not in bundle_json)
            code,_=req('/admin/design?frontend=1',{'csrf':studio_csrf.group(1),
                'design_action':'layout_unpublish','layout_revision':str(rev+1),'confirm_publication':'1'})
            ensure('Remove published layout restores original theme',code==303)
            status,_,live=anonymous('/')
            ensure('Original public homepage restored without draft exposure',
                   status==200 and 'Owner &lt;welcome&gt;' in live
                   and 'Synthetic draft' not in live and 'Newer private autosave' not in live)
            code,private_page=req('/admin/design?layout_page='+saved_draft_id)
            ensure('Structural builder can open an unpublished CMS page without making it public',
                   code==200 and 'data-visual-layout-editor' in private_page
                   and f'name="layout_page" value="{saved_draft_id}"' in private_page)
            status,headers,unpublished_edit=anonymous('/p/secret-preview?edit=1')
            ensure('Anonymous edit entry cannot distinguish unpublished from published pages',
                   status==302 and headers.get('Location')=='/admin/login'
                   and 'secret-preview' not in unpublished_edit
                   and 'data-live-page-editor' not in unpublished_edit)
            status,headers,_=anonymous('/p/safe-page?edit=1')
            ensure('Published CMS edit entry does not disclose its page ID anonymously',
                   status==302 and headers.get('Location')=='/admin/login')
            safe_page_id=str(navigation_page_id)
            page_edit='/admin/design?layout_page='+safe_page_id
            code,page_editor=req(page_edit)
            page_rev=re.search(r'name="layout_revision" value="(\d+)"',page_editor)
            ensure('CMS front-end editor contains selected page revision',code==200 and page_rev is not None)
            page_revision=int(page_rev.group(1))
            doc['rows'][0]['columns'][0]['elements'][0]['text']='Page-specific visual fixture'
            page_payload={'csrf':studio_csrf.group(1),'design_action':'page_layout_draft',
                          'layout_page':safe_page_id,'layout_revision':str(page_revision),'layout_json':json.dumps(doc)}
            code,_=req('/admin/design?frontend=1',page_payload)
            ensure('CMS page visual draft saves through front-end workspace',code==303)
            status,_,page_live=anonymous('/p/safe-page')
            ensure('CMS page draft remains private',status==200 and 'Page-specific visual fixture' not in page_live)
            page_pub={'csrf':studio_csrf.group(1),'design_action':'page_layout_publish',
                      'layout_page':safe_page_id,'layout_revision':str(page_revision+1),'confirm_publication':'1'}
            code,_=req('/admin/design?frontend=1',page_pub)
            ensure('CMS page visual publication succeeds',code==303)
            status,_,page_live=anonymous('/p/safe-page')
            ensure('Published CMS visual layout uses correct page stylesheet',
                   status==200 and 'Page-specific visual fixture' in page_live
                   and f'/design.css?layout_page={safe_page_id}' in page_live)
            status,_,other=anonymous('/')
            ensure('CMS publication does not change homepage',status==200 and 'Page-specific visual fixture' not in other)
            code,_=req('/admin/design?frontend=1',{**page_pub,'design_action':'page_layout_unpublish'})
            ensure('CMS visual publication can be removed independently',code==303)
            code, stale_studio=req('/admin/design',{
                'csrf':studio_csrf.group(1),'theme':'noir-gold','accent':'#d9ae75',
                'image_side':'right','image_size':'large','hero_asset':'none',
                'cutout_x':'50','cutout_y':'50','cutout_width':'80',
                'page_revision':studio_revision.group(1),
                'title':'Stale studio overwrite','body':'Must not replace newer page'
            })
            ensure('Stale Design Studio form rolls back its theme and homepage text',
                   code==422 and 'Homepage changed; reload Design Studio' in stale_studio)
            code, still_home=req('/')
            ensure('Stale studio POST did not change public page',code==200
                   and 'Hello &lt;studio&gt;' in still_home and 'Stale studio overwrite' not in still_home)
            code, unsigned_asset = req('/admin/design/asset/999')
            ensure('Authorized but missing uploaded image is 404', code == 404)
            # Real multipart uploads: a transparent PNG defaults private, even on a published homepage.
            import struct, zlib
            def sample_png():
                def chunk(name, data):
                    return struct.pack('>I',len(data))+name+data+struct.pack('>I',zlib.crc32(name+data)&0xffffffff)
                return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR',struct.pack('>IIBBBBB',2,2,8,6,0,0,0))
                        + chunk(b'IDAT',zlib.compress(b'\x00'+b'\xff\xaa\x99\x00'*2 + b'\x00'+b'\xff\xaa\x99\x00'*2)) + chunk(b'IEND',b''))
            def upload_design(public_ok, image_bytes=None):
                boundary='ACMultipartTestBoundary'
                items=[('csrf',studio_csrf.group(1))]
                if public_ok: items.append(('public_use_confirm','1'))
                parts=[]
                for key,value in items:
                    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n').encode())
                parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="design_image"; filename="cutout.png"\r\nContent-Type: image/png\r\n\r\n').encode()+(sample_png() if image_bytes is None else image_bytes)+b'\r\n')
                parts.append(f'--{boundary}--\r\n'.encode())
                request=urllib.request.Request(f'http://127.0.0.1:{port}/admin/design/upload',
                    data=b''.join(parts),headers={'Content-Type':f'multipart/form-data; boundary={boundary}'})
                try: resp=opener.open(request,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err: resp=err
                with resp: return resp.status,resp.read().decode('utf-8', errors='replace')
            metadata = b'GPSComment=private'
            meta_chunk = (struct.pack('>I',len(metadata)) + b'tEXt' + metadata
                          + struct.pack('>I',zlib.crc32(b'tEXt'+metadata)&0xffffffff))
            clean_design = sample_png()
            code, _ = upload_design(True, clean_design[:33] + meta_chunk + clean_design[33:])
            ensure('Public decorative upload rejects EXIF/location-style PNG notes', code == 422)
            code, _ = upload_design(False)
            ensure('Private transparent PNG upload accepted', code == 303)
            code, studio = req('/admin/design')
            ids = re.findall(r'name="hero_asset" value="(\d+)"', studio)
            ensure('Private image appears in authenticated library', code == 200 and len(ids)>=1 and 'Private preview only' in studio)
            private_id=ids[0]
            private_revision=re.search(r'name="page_revision" value="(\d+)"',studio)
            ensure('Private image workspace carries refreshed homepage revision',
                   private_revision is not None)
            code, private_image=req('/admin/design/asset/'+private_id)
            ensure('Administrator can preview private image', code == 200 and 'PNG' in private_image)
            code, _ = req('/admin/design', {
                'csrf':studio_csrf.group(1),'theme':'velvet-plum','accent':'#f19ad0',
                'image_side':'right','image_size':'large','hero_asset':private_id,
                'cutout_x':'42','cutout_y':'38','cutout_width':'88',
                'page_revision':private_revision.group(1),
                'title':'Member studio','body':'Private image stays hidden'
            })
            ensure('Private image selected in visual editor', code == 303)
            code, public_home = req('/')
            ensure('Public page does not expose unapproved cutout', code == 200 and f'/design/asset/{private_id}' not in public_home)
            code, hidden_image = req('/design/asset/'+private_id)
            ensure('Unapproved selected cutout refused publicly', code == 404)
            code, _ = upload_design(True)
            ensure('Explicit safe decorative upload accepted', code == 303)
            code, studio = req('/admin/design')
            ids=re.findall(r'name="hero_asset" value="(\d+)"',studio)
            public_id=ids[0]
            public_revision=re.search(r'name="page_revision" value="(\d+)"',studio)
            ensure('Public-safe image workspace carries updated homepage revision',
                   public_revision is not None)
            ensure('Public-safe image is new and listed', code == 200 and public_id != private_id and 'Public-safe asset' in studio)
            code, _=req('/admin/design', {
                'csrf':studio_csrf.group(1),'theme':'noir-gold','accent':'#d9ae75',
                'image_side':'left','image_size':'medium','hero_asset':public_id,
                'cutout_x':'37','cutout_y':'71','cutout_width':'62',
                'page_revision':public_revision.group(1),
                'title':'Private boutique','body':'Design publishing is explicit'
            })
            ensure('Explicit approved image selection saved', code == 303)
            code, public_home = req('/')
            ensure('Public homepage points only to approved selected image',
                   code==200 and f'/design/asset/{public_id}' in public_home and f'/design/asset/{private_id}' not in public_home
                   and 'class="cutout-positioner"' in public_home)
            code, final_css = req('/design.css')
            ensure('Saved drag and resize geometry reaches published site',
                   code == 200 and '--cutout-x:37%' in final_css and '--cutout-y:71%' in final_css
                   and '--cutout-width:62%' in final_css)
            code, public_image = req('/design/asset/'+public_id)
            ensure('Approved selected image served', code == 200 and 'PNG' in public_image)
            code, old_image = req('/design/asset/'+private_id)
            ensure('Old private image stays inaccessible', code == 404)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                image_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': image_cookies,
                                      'mode': 'image-editor', 'assetId': private_id}),
                    text=True, cwd=root, timeout=120, check=True)
                code, _=req('/design/asset/'+private_id)
                ensure('Private design image remains inaccessible after browser draft save',code==404)
            # Authenticated moderation: new content remains draft/private.
            code, moderation = req('/admin/moderation')
            ensure('Admin moderation queue available', code == 200 and 'Create unpublished draft' in moderation)
            code, _, private_moderation_cache, _=req_binary('/admin/moderation')
            ensure('Private reports and performer status cannot be browser/proxy cached',
                   code==200 and 'no-store' in private_moderation_cache)
            moderation_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', moderation)
            ensure('Moderation is CSRF protected', moderation_token is not None)
            code, _ = req('/admin/moderation', {'csrf': 'invalid', 'action': 'new_draft', 'title': 'Hidden safety demo'})
            ensure('Bad moderation CSRF refused', code == 403)
            code, _ = req('/admin/moderation', {'csrf': moderation_token.group(1), 'action': 'new_draft', 'title': 'Hidden safety demo'})
            ensure('Draft creation redirect', code == 303)
            code, moderation = req('/admin/moderation')
            draft_match = re.search(r'<tr><td>(\d+)</td><td>Hidden safety demo</td><td>draft / pending', moderation)
            ensure('Moderation draft is private pending', code == 200 and draft_match is not None)
            draft_id = draft_match.group(1)
            ensure('Draft image uploader offers a named draft selector',
                   f'<option value="{draft_id}">#{draft_id} — Hidden safety demo</option>' in moderation
                   and 'id="draft-image-content"' in moderation)
            ensure('Performer roster selector lists drafts with no roster',
                   f'id="roster-draft"' in moderation
                   and 'Choose a draft without a roster' in moderation)
            ensure('Future tier assignment is staging-only on the draft',
                   'name="assign_draft_tier"' not in moderation
                   and 'value="assign_draft_tier"' in moderation
                   and 'Staging only — no access granted' in moderation)
            code, _ = req('/admin/moderation', {
                'csrf':'bad','action':'assign_draft_tier','content_id':draft_id,
                'expected_tier_id':'','tier_id':tier_id
            })
            ensure('Future tier association requires moderator CSRF',code == 403)
            code, _ = req('/admin/moderation', {
                'csrf':moderation_token.group(1),'action':'assign_draft_tier',
                'content_id':draft_id,'expected_tier_id':'','tier_id':tier_id
            })
            ensure('Private draft accepts only staged future tier association',code == 303)
            code, moderation=req('/admin/moderation')
            ensure('Draft remains pending and the future tier is selected',
                   code == 200 and 'draft / pending' in moderation
                   and f'name="expected_tier_id" value="{tier_id}"' in moderation)
            code, stale_tier = req('/admin/moderation', {
                'csrf':moderation_token.group(1),'action':'assign_draft_tier',
                'content_id':draft_id,'expected_tier_id':'','tier_id':''
            })
            ensure('Stale draft tier association cannot overwrite',
                   code == 422 and 'Draft tier changed; reload' in stale_tier)
            code, invalid_tier = req('/admin/moderation', {
                'csrf':moderation_token.group(1),'action':'assign_draft_tier',
                'content_id':draft_id,'expected_tier_id':tier_id,'tier_id':'999999999'
            })
            ensure('Draft refuses nonexistent tier',
                   code == 422 and 'Choose an existing membership tier' in invalid_tier)
            # Draft edits require administrator CSRF and the exact previously
            # displayed title. A concurrent moderator edit must not overwrite.
            code, _ = req('/admin/moderation', {
                'csrf': 'wrong-token', 'action':'rename_draft',
                'content_id':draft_id,'expected_title':'Hidden safety demo',
                'title':'Unapproved change'
            })
            ensure('Private draft rename rejects invalid CSRF', code == 403)
            marked_title='Hidden safety demo <img src=x onerror=alert(1)>'
            code, _ = req('/admin/moderation', {
                'csrf': moderation_token.group(1),'action':'rename_draft',
                'content_id':draft_id,'expected_title':'Hidden safety demo',
                'title':marked_title
            })
            ensure('Private draft title can be edited without publishing', code == 303)
            code, moderation = req('/admin/moderation')
            ensure('Private title escaped and still unpublished',
                   code == 200 and '&lt;img src=x onerror=alert(1)&gt;' in moderation
                   and '<img src=x onerror=alert(1)>' not in moderation
                   and 'draft / pending' in moderation)
            code, stale_error = req('/admin/moderation', {
                'csrf': moderation_token.group(1),'action':'rename_draft',
                'content_id':draft_id,'expected_title':'Hidden safety demo',
                'title':'Overwritten stale title'
            })
            ensure('Stale draft title edit safely rejected',
                   code == 422 and 'Draft changed; reload the moderation queue' in stale_error)
            code, _ = req('/admin/moderation', {
                'csrf': moderation_token.group(1),'action':'rename_draft',
                'content_id':draft_id,'expected_title':marked_title,
                'title':'Hidden safety demo'
            })
            ensure('Private draft title can be revised with fresh expected title', code == 303)
            # Admin-only multipart upload can stage a private pending image
            # but can never bypass performer consent or moderation gates.
            def upload_draft(csrf_value, data, draft=draft_id):
                boundary='ACPrivateDraftImageBoundary'
                fields=[('csrf',csrf_value),('action','upload_draft_image'),('content_id',draft)]
                parts=[]
                for field,value in fields:
                    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; '
                                  f'name="{field}"\r\n\r\n{value}\r\n').encode())
                parts.append((f'--{boundary}\r\nContent-Disposition: form-data; '
                              'name="draft_image"; filename="pending.png"\r\n'
                              'Content-Type: image/png\r\n\r\n').encode()+data+b'\r\n')
                parts.append(f'--{boundary}--\r\n'.encode())
                request=urllib.request.Request(
                    f'http://127.0.0.1:{port}/admin/moderation',
                    data=b''.join(parts),
                    headers={'Content-Type':f'multipart/form-data; boundary={boundary}'})
                try: response=opener.open(request,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err: response=err
                with response:
                    return response.status,response.read().decode('utf-8',errors='replace')
            code, _ = upload_draft('bad-csrf', sample_png())
            ensure('Pending media upload requires valid admin CSRF', code == 403)
            code, _ = upload_draft(moderation_token.group(1), b'<?php echo "unsafe";')
            ensure('Pending media upload rejects non-image payload bytes', code == 422)
            # Metadata-bearing PNGs are decoded and re-encoded before private
            # storage; no original container bytes may pass through.
            privacy_png = sample_png()
            privacy_chunk = (struct.pack('>I', len(b'GPSComment=private')) + b'tEXt'
                             + b'GPSComment=private'
                             + struct.pack('>I', zlib.crc32(b'tEXtGPSComment=private') & 0xffffffff))
            privacy_png = privacy_png[:33] + privacy_chunk + privacy_png[33:]
            code, _ = upload_draft(moderation_token.group(1), privacy_png)
            ensure('Private draft upload normalizes metadata-bearing PNG without approval',
                   code == 303)
            code, moderation = req('/admin/moderation')
            ensure('Admin queue shows image pending rather than approved',
                   code == 200 and 'Pending images' in moderation
                   and re.search(r'<td>'+re.escape(draft_id)
                       +r'</td><td>Hidden safety demo</td>.*?<td>1 pending / 0 approved</td>',moderation,
                       flags=re.DOTALL) is not None)
            pending_media_id=subprocess.check_output(
                php_fixture+['draft-media-id',draft_id],cwd=root,text=True).strip()
            ensure('Pending image has a private database ID',
                   re.fullmatch(r'[1-9][0-9]*',pending_media_id) is not None)
            code, private_draft = req('/admin/moderation/draft/'+draft_id)
            ensure('Moderator draft detail stays private and never leaks storage keys',
                   code == 200 and 'Private draft review' in private_draft
                   and 'Hidden safety demo' in private_draft
                   and f'href="/admin/moderation/image/{pending_media_id}"' in private_draft
                   and 'private_storage_key' not in private_draft
                   and f'src="/media/{pending_media_id}"' not in private_draft)
            code, restricted_draft = mod_req('/admin/moderation/draft/'+draft_id)
            ensure('Moderation-only account can review private draft but not publish it',
                   code == 200 and 'Private draft review' in restricted_draft
                   and 'approve" type="submit"' not in restricted_draft)
            code, _ = req('/admin/moderation/draft/'+draft_id,{'csrf':moderation_token.group(1)})
            ensure('Private draft detail rejects mutation methods',code == 405)
            code, _ = req('/admin/moderation/draft/999999999')
            ensure('Unknown private draft detail returns neutral 404',code == 404)
            code, moderation = req('/admin/moderation')
            ensure('Moderator sees a guarded preview link rather than a public media URL',
                   code == 200
                   and f'href="/admin/moderation/image/{pending_media_id}"' in moderation
                   and f'src="/media/{pending_media_id}"' not in moderation)
            code, preview_type, preview_cache, private_preview = req_binary(
                '/admin/moderation/image/' + pending_media_id)
            ensure('Moderator can privately inspect pending image with no-store headers',
                   code == 200 and preview_type.startswith('image/png')
                   and 'no-store' in preview_cache
                   and private_preview.startswith(b'\x89PNG\r\n\x1a\n')
                   and b'GPSComment=private' not in private_preview
                   and private_preview != privacy_png)
            # Reject another staged image independently, without deleting its
            # private evidence or affecting this still-pending image.
            code, _ = upload_draft(moderation_token.group(1), sample_png())
            ensure('Additional private draft image can be staged for review', code == 303)
            rejected_media_id=subprocess.check_output(
                php_fixture+['draft-media-id',draft_id],cwd=root,text=True).strip()
            ensure('Additional pending media has separate ID',rejected_media_id != pending_media_id)
            code, _ = req('/admin/moderation', {
                'csrf':'bad-token','action':'reject_draft_image',
                'media_id':rejected_media_id,'note':'Unsafe image reported for review.'
            })
            ensure('Individual media rejection requires CSRF',code == 403)
            code, _ = req('/admin/moderation', {
                'csrf':moderation_token.group(1),'action':'reject_draft_image',
                'media_id':rejected_media_id,'note':'short'
            })
            ensure('Individual media rejection requires meaningful reason',code == 422)
            reason='Pending image rejected <script>alert(1)</script>.'
            code, _ = req('/admin/moderation', {
                'csrf':moderation_token.group(1),'action':'reject_draft_image',
                'media_id':rejected_media_id,'note':reason
            })
            ensure('Moderation can reject only one pending draft image',code == 303)
            code, history = req('/admin/moderation?audit_content='+draft_id)
            ensure('Moderators can review private audited title and image changes',
                   code == 200 and 'draft_renamed' in history and 'image_rejected' in history
                   and 'Private moderation history for content #'+draft_id in history
                   and '&lt;script&gt;alert(1)&lt;/script&gt;' in history
                   and reason not in history)
            code, invalid_history = req('/admin/moderation?audit_content=not-a-number')
            ensure('Malformed private audit filter does not disclose another record',
                   code == 200 and 'Private moderation history for content #' not in invalid_history)
            code, _, _, rejected_binary=req_binary('/admin/moderation/image/'+rejected_media_id)
            ensure('Rejected image preview unavailable to moderator',
                   code == 404 and not rejected_binary.startswith(b'\x89PNG'))
            code, review_after_reject=req('/admin/moderation/draft/'+draft_id)
            ensure('Draft detail lists rejected image but no forbidden preview URL',
                   code == 200 and f'Image #{rejected_media_id}' in review_after_reject
                   and f'href="/admin/moderation/image/{rejected_media_id}"' not in review_after_reject
                   and f'href="/admin/moderation/image/{pending_media_id}"' in review_after_reject)
            code, _, _, retained_preview=req_binary('/admin/moderation/image/'+pending_media_id)
            ensure('Unrelated pending image remains privately previewable',
                   code == 200 and retained_preview.startswith(b'\x89PNG'))
            code, again = req('/admin/moderation', {
                'csrf':moderation_token.group(1),'action':'reject_draft_image',
                'media_id':rejected_media_id,'note':'Second attempt to reject image again.'
            })
            ensure('Rejected image cannot be reviewed twice',
                   code == 422 and 'Pending private draft image not found.' in again)
            code, moderation=req('/admin/moderation')
            ensure('Only one image remains pending in draft queue',
                   code == 200 and re.search(r'<td>'+re.escape(draft_id)
                       +r'</td><td>Hidden safety demo</td>.*?<td>1 pending / 0 approved</td>',moderation,
                       flags=re.DOTALL) is not None)
            code, _, _, missing_preview = req_binary('/admin/moderation/image/99999999')
            ensure('Unknown draft-image preview is unavailable',
                   code == 404 and not missing_preview.startswith(b'\x89PNG'))
            code, _ = req('/admin/moderation/image/' + pending_media_id, {'unsafe': 'POST'})
            ensure('Administrator draft-image preview accepts GET only', code == 405)
            code, _, _, anonymous_pending_media=req_binary('/media/'+pending_media_id)
            ensure('Private pending media cannot be accessed anonymously',
                   code == 403 and not anonymous_pending_media.startswith(b'\x89PNG'))
            csrf_roster = re.search(r'name="csrf" value="([a-f0-9]{64})"', moderation)
            ensure('Performer roster form has CSRF', csrf_roster is not None)
            code, _ = req('/admin/moderation', {
                'csrf': csrf_roster.group(1), 'action': 'declare_performers',
                'content_id': draft_id, 'performer_count': '2'
            })
            ensure('Declaring performer roster redirects', code == 303)
            code, moderation = req('/admin/moderation')
            ensure('Performer records stay pending', code == 200 and 'Performer verification records' in moderation and 'Assertion received' not in moderation)
            ensure('Roster selector no longer offers a draft that already has a roster',
                   f'<option value="{draft_id}">#{draft_id} — Hidden safety demo</option>' in moderation
                   and moderation.split('id="roster-draft"',1)[1].split('</select>',1)[0].find(
                       f'<option value="{draft_id}">') < 0)
            code, _ = req('/admin/moderation', {
                'csrf': csrf_roster.group(1), 'action': 'declare_performers',
                'content_id': draft_id, 'performer_count': '1'
            })
            ensure('Duplicate roster refused', code >= 400)
            # Private catalog never exposes unverified titles without a member session.
            code, anonymous_library = req('/members/library')
            ensure('Anonymous private library redirects to member sign-in',
                   code == 303 and 'Fixture gallery' not in anonymous_library)
            code, anonymous_saved = req('/members/saved')
            ensure('Anonymous saved-content page redirects without metadata',
                   code == 303 and 'Fixture gallery' not in anonymous_saved)
            code, anonymous_viewing_history = req('/members/history')
            ensure('Anonymous viewing history redirects without metadata',
                   code == 303 and 'Recently viewed' not in anonymous_viewing_history)
            code, anonymous_detail = req(f'/members/library/{draft_id}')
            ensure('Anonymous gallery details require an authenticated member',
                   code == 303 and 'Private test draft' not in anonymous_detail)
            # Registration creates a pending member, not a verified adult.
            code, registration = req('/join')
            join_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', registration)
            ensure('Member join available after setup', code == 200 and join_token is not None)
            smtp_before = len(smtp_state.messages)
            code, pending = req('/join', {'csrf': join_token.group(1), 'email': 'member@test.example', 'password': 'strong-example-member-password'})
            ensure('Signup remains pending', code == 200 and 'pending review' in pending)
            confirmation_message = wait_for_email('/members/email/confirm?token=', smtp_before)
            mailed_confirmation = re.search(r'/members/email/confirm\?token=([a-f0-9]{64})', confirmation_message)
            ensure('Signup performs a real SMTP handoff using fixed configured HTTPS origin',
                   mailed_confirmation is not None
                   and 'https://members.example.test/members/email/confirm?token=' in confirmation_message
                   and 'To: member@test.example' in confirmation_message)
            code, member_login = req('/members/login')
            code, _, member_login_cache, _=req_binary('/members/login')
            ensure('Login/session forms are never browser or proxy cacheable',
                   code==200 and 'no-store' in member_login_cache)
            member_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', member_login)
            ensure('Member login CSRF', code == 200 and member_token is not None)
            code, _ = req('/members/login', {'csrf': member_token.group(1), 'email': 'member@test.example', 'password': 'strong-example-member-password'})
            ensure('Member login redirects', code == 303)
            code, member_public_home = req('/')
            ensure('Public navigation revalidates member session and selects only fixed account route',
                   code==200 and 'href="/members">My account</a>' in member_public_home
                   and 'href="/members/login">Secure sign in</a>' not in member_public_home
                   and 'href="/join">Join VIP' not in member_public_home)
            member_snapshot_before=json.loads(subprocess.check_output(
                php_fixture+['public-membership-state'],cwd=root,text=True))
            code,member_private_membership=req('/p/membership')
            member_snapshot_after=json.loads(subprocess.check_output(
                php_fixture+['public-membership-state'],cwd=root,text=True))
            ensure('Authenticated member GET cannot mutate or bypass the private membership page',
                   code==404 and 'Night Pass' not in member_private_membership
                   and member_snapshot_after==member_snapshot_before)
            for teaser_section, teaser_title in {
                    'galleries': 'Studio public preview',
                    'videos': 'Featured public preview',
                    'updates': 'New public preview'}.items():
                teaser_before=json.loads(subprocess.check_output(
                    php_fixture+['public-teaser-state',teaser_section],cwd=root,text=True))
                code,member_private_teaser=req('/p/'+teaser_section)
                teaser_after=json.loads(subprocess.check_output(
                    php_fixture+['public-teaser-state',teaser_section],cwd=root,text=True))
                ensure(f'Authenticated member GET cannot mutate or bypass draft {teaser_section} page',
                       code==404 and teaser_title not in member_private_teaser
                       and teaser_after==teaser_before)
            exercise_theme_member_shells(root, port, opener, req, ensure)
            code, library = req('/members/library')
            ensure('Pending member sees neutral private library, no unverified content',
                   code == 200 and 'No content is currently available' in library
                   and 'Fixture gallery' not in library
                   and '<img' not in library)
            code, pending_saved = req('/members/saved')
            ensure('Pending member saved page contains no unauthorized content metadata',
                   code == 200 and 'No currently authorized content is saved here.' in pending_saved
                   and 'Fixture gallery' not in pending_saved)
            code, history_off = req('/members/history')
            history_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',history_off)
            ensure('Viewing history is private and off by default',
                   code==200 and history_csrf is not None and 'Recording is off' in history_off)
            history_state=json.loads(subprocess.check_output(
                php_fixture+['viewing-history-state'],cwd=root,text=True))
            ensure('Default-off history has no retained rows',history_state=={'enabled':False,'count':0})
            code, _=req('/members/history',{'csrf':'bad','action':'enable'})
            ensure('Viewing-history enable rejects bad CSRF',code==403)
            code, _=req('/members/history',{'csrf':history_csrf.group(1),'action':'unknown'})
            ensure('Viewing-history rejects unknown actions',code==422)
            code, enabled_history=req('/members/history',{'csrf':history_csrf.group(1),'action':'enable'})
            ensure('Member explicitly enables their own history',code==200 and 'Recording is on' in enabled_history)
            code, no_creator = req('/members/creator')
            ensure('Regular member has no automatic creator privileges',
                   code == 403 and 'save_draft' not in no_creator)
            code, rejected_post = req('/members/library', {'test': 'unsafe'})
            ensure('Member library forbids mutating HTTP methods', code == 405)
            code, forbidden_detail = req(f'/members/library/{draft_id}')
            ensure('Pending member does not see draft gallery detail',
                   code == 404 and 'Private test draft' not in forbidden_detail
                   and 'Protected gallery image' not in forbidden_detail)
            code, absent_detail = req('/members/library/999999999')
            ensure('Unknown gallery and denied gallery have identical external response',
                   code == 404 and absent_detail == forbidden_detail)
            code, malformed_detail = req('/members/library/1unsafe')
            ensure('Malformed gallery URL is not interpreted as a valid content ID',
                   code == 404 and 'Private test draft' not in malformed_detail)
            code, method_detail = req(f'/members/library/{draft_id}', {'unsafe': 'POST'})
            ensure('Private gallery detail only allows GET', code == 405)
            code, email_page = req('/members/email')
            ensure('Email settings available', code == 200 and 'Not confirmed' in email_page)
            code, bad_confirm = req('/members/email/confirm?token=invalid')
            ensure('Invalid email token rejected', code == 400)
            code, result = req('/members/email', {'csrf': 'incorrect'})
            ensure('Email resend requires CSRF', code == 403)
            # Real browser email confirmation: GET preview must not consume token.
            disposable_token = mailed_confirmation.group(1)
            ensure('Fixture token is well-formed', re.fullmatch('[a-f0-9]{64}', disposable_token) is not None)
            code, preview = req('/members/email/confirm?token='+disposable_token)
            ensure('Confirmation GET only previews', code == 200 and 'Confirm email address' in preview)
            email_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', preview)
            ensure('Email confirmation has CSRF', email_csrf is not None)
            code, preview2 = req('/members/email/confirm?token='+disposable_token)
            ensure('GET preview is repeatable', code == 200 and 'Confirm email address' in preview2)
            code, bad = req('/members/email/confirm', {'token': disposable_token, 'csrf':'invalid'})
            ensure('Bad confirmation CSRF denied', code == 403)
            code, confirmed = req('/members/email/confirm', {'token': disposable_token, 'csrf': email_csrf.group(1)})
            ensure('Email confirmation succeeds once', code == 200 and 'email address is confirmed' in confirmed)
            code, replay = req('/members/email/confirm', {'token': disposable_token, 'csrf': email_csrf.group(1)})
            ensure('Email confirmation replay blocked', code == 400)
            code, email_page = req('/members/email')
            ensure('Email confirmation state visible', code == 200 and 'Confirmed' in email_page)
            code, portal = req('/members')
            ensure('Member portal reveals pending status only', code == 200 and 'pending' in portal and 'Private content' in portal)
            ensure('Member portal has only this account subscription records',
                   'Membership records' in portal
                   and 'No membership records are linked to this account.' in portal)
            # Lite never serves the optional browser runtime, even with a
            # signed-in local member and a plausible-looking private file.
            runtime_dir=root/'storage/hls-runtime'
            runtime_dir.mkdir(mode=0o700)
            runtime_file=runtime_dir/'hls.light.min.js'
            runtime_file.write_bytes(b'x'*388933)
            runtime_file.chmod(0o600)
            try:
                code,ctype,cache,body=req_binary('/members/hls-runtime.js')
                ensure('Authenticated Lite runtime route returns no script bytes',
                       code==404 and body==b'' and 'no-store' in cache)
                code,_=req('/members/hls-runtime.js',{'action':'activate'})
                ensure('Runtime route rejects POST',code==405)
                code,portal=req('/members')
                ensure('Lite member portal does not load optional runtime',
                       code==200 and '/members/hls-runtime.js' not in portal)
            finally:
                runtime_file.unlink()
                runtime_dir.rmdir()
            # Local owner controls creator tools on THIS installation.
            # No creator application, public approval or vendor signup exists.
            code, creator_admin = req('/admin/creators')
            creator_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',creator_admin)
            ensure('Local website owner sees creator controls after migration',
                   code == 200 and creator_token is not None
                   and 'Local creator accounts' in creator_admin
                   and 'No central creator service' not in creator_admin
                   and 'name="action" value="provision"' in creator_admin)
            code, _=mod_req('/admin/creators')
            ensure('Moderator cannot manage local creator privileges',code == 403)
            code, _=req('/admin/creators',{
                'csrf':'bad','action':'provision','email':'member@test.example',
                'display_name':'Cajun <script>alert(1)</script>'})
            ensure('Creator assignment requires administrator CSRF',code == 403)
            code, _=req('/admin/creators',{
                'csrf':creator_token.group(1),'action':'provision',
                'email':'member@test.example','display_name':'Cajun <script>alert(1)</script>'})
            ensure('Local owner grants private creator tools to confirmed member',code == 303)
            code, creator_admin = req('/admin/creators')
            creator_row=re.search(
                r'<tr><td>(\d+)</td><td>member@test.example</td>'
                r'<td>Cajun &lt;script&gt;alert\(1\)&lt;/script&gt;</td>'
                r'<td>enabled</td><td>0</td>',creator_admin)
            ensure('Creator list escapes user-supplied names and shows local grant',
                   code == 200 and creator_row is not None
                   and '<script>alert(1)</script>' not in creator_admin)
            creator_id=creator_row.group(1)
            code, empty_older=req('/admin/creators?before='+creator_id)
            ensure('Admin creator pagination uses a numeric keyset cursor',
                   code == 200 and '<td>member@test.example</td>' not in empty_older)
            code, member_home=req('/members')
            ensure('Enabled local creator sees draft workspace link',
                   code == 200 and 'href="/members/creator"' in member_home)
            code, creator_home=req('/members/creator')
            creator_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',creator_home)
            ensure('Creator workspace has only private text draft tools',
                   code == 200 and creator_csrf is not None
                   and 'Cajun &lt;script&gt;alert(1)&lt;/script&gt;' in creator_home
                   and 'name="action" value="save_draft"' in creator_home
                   and 'type="file"' not in creator_home
                   and 'Publish' not in creator_home)
            code, _=req('/members/creator',{
                'csrf':'wrong','action':'save_draft','draft_id':'','revision':'',
                'title':'Unsafe draft','summary':'A private creator planning note only.'})
            ensure('Creator draft save requires member CSRF',code == 403)
            draft_title='Private <b>clip</b>'
            draft_summary='This is only a <script>alert(1)</script> private planning note.'
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':'','revision':'','title':draft_title,'summary':draft_summary})
            ensure('Member-created content is text-only and private',code == 303)
            code, creator_home=req('/members/creator')
            private_id_match=re.search(r'name="draft_id" value="(\d+)"',creator_home)
            ensure('Creator can safely view only own escaped drafts',
                   code == 200 and private_id_match is not None
                   and 'Private &lt;b&gt;clip&lt;/b&gt;' in creator_home
                   and '&lt;script&gt;alert(1)&lt;/script&gt;' in creator_home
                   and '<script>alert(1)</script>' not in creator_home)
            ensure('Creator dashboard shows own draft counts and quota',
                   'Workspace overview' in creator_home and '1 of 50 private plan slots used' in creator_home
                   and 'Editable drafts (1)' in creator_home)
            creator_draft_id=private_id_match.group(1)
            ensure('Private creator draft offers pending image intake only after it exists',
                   'enctype="multipart/form-data"' in creator_home
                   and 'name="action" value="upload_image"' in creator_home
                   and 'name="creator_image"' in creator_home
                   and 'Normalize and store privately for moderation' in creator_home)
            def upload_creator_image(csrf_value, data, revision='1'):
                boundary='ACCreatorPrivateImageBoundary'
                fields=[('csrf',csrf_value),('action','upload_image'),
                        ('draft_id',creator_draft_id),('revision',revision)]
                parts=[]
                for field,value in fields:
                    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; '
                                  f'name="{field}"\r\n\r\n{value}\r\n').encode())
                parts.append((f'--{boundary}\r\nContent-Disposition: form-data; '
                              'name="creator_image"; filename="creator-pending.png"\r\n'
                              'Content-Type: image/png\r\n\r\n').encode()+data+b'\r\n')
                parts.append(f'--{boundary}--\r\n'.encode())
                request=urllib.request.Request(
                    f'http://127.0.0.1:{port}/members/creator',data=b''.join(parts),
                    headers={'Content-Type':f'multipart/form-data; boundary={boundary}'})
                try: response=opener.open(request,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err: response=err
                with response:
                    return response.status,response.read().decode('utf-8',errors='replace')
            code, _=upload_creator_image('bad-csrf',sample_png())
            ensure('Creator image intake requires member CSRF',code == 403)
            creator_metadata=b'CreatorGPS=private'
            creator_chunk=(struct.pack('>I',len(creator_metadata))+b'tEXt'+creator_metadata
                           +struct.pack('>I',zlib.crc32(b'tEXt'+creator_metadata)&0xffffffff))
            clean_creator_png=sample_png()
            creator_metadata_png=clean_creator_png[:33]+creator_chunk+clean_creator_png[33:]
            code, _=upload_creator_image(
                creator_csrf.group(1),creator_metadata_png)
            ensure('Creator image intake normalizes embedded private metadata',code == 303)
            code, creator_home=req('/members/creator')
            creator_content_match=re.search(r'Private media moderation record #(\d+)',creator_home)
            ensure('Creator sees pending counts without storage paths or a public image URL',
                   code == 200 and creator_content_match is not None
                   and '1 pending' in creator_home and '/media/' not in creator_home
                   and 'Nothing was approved or published.' not in creator_home)
            creator_content_id=creator_content_match.group(1)
            creator_media_id=subprocess.check_output(
                php_fixture+['draft-media-id',creator_content_id],cwd=root,text=True).strip()
            ensure('Creator image has a private pending database record',
                   re.fullmatch(r'[1-9][0-9]*',creator_media_id) is not None)
            code, creator_moderation=mod_req('/admin/moderation/draft/'+creator_content_id)
            ensure('Moderator can inspect creator-owned pending media with no publish action',
                   code == 200 and 'Private &lt;b&gt;clip&lt;/b&gt;' in creator_moderation
                   and f'href="/admin/moderation/image/{creator_media_id}"' in creator_moderation
                   and 'approve" type="submit"' not in creator_moderation
                   and 'private_storage_key' not in creator_moderation)
            code, creator_preview_type, creator_preview_cache, creator_preview=req_binary(
                '/admin/moderation/image/'+creator_media_id)
            ensure('Creator image preview contains normalized bytes only',
                   code == 200 and creator_preview_type.startswith('image/png')
                   and 'no-store' in creator_preview_cache
                   and creator_metadata not in creator_preview
                   and creator_preview != creator_metadata_png)
            status,_,public_creator_media=anonymous('/media/'+creator_media_id)
            ensure('Creator pending media is denied to an anonymous request',
                   status in (403,404) and public_creator_media == '')
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                # Transfer only disposable loopback session cookies to a fresh
                # Chromium profile over stdin; never print the values.
                fixture_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': fixture_cookies}),
                    text=True, cwd=root, timeout=120, check=True)
            ensure('Creator workspace offers withdrawal only for the owned pending image',
                   f'name="media_id" value="{creator_media_id}"' in creator_home
                   and 'name="action" value="withdraw_image"' in creator_home
                   and 'Withdraw pending image' in creator_home)
            code, _=req('/members/creator',{
                'csrf':'bad','action':'withdraw_image','draft_id':creator_draft_id,
                'media_id':creator_media_id,'revision':'1'})
            ensure('Creator image withdrawal requires member CSRF',code == 403)
            code, stale_withdrawal=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'withdraw_image',
                'draft_id':creator_draft_id,'media_id':creator_media_id,'revision':'999'})
            ensure('Creator image withdrawal rejects a stale plan revision',
                   code == 422 and 'Draft changed; reload your workspace.' in stale_withdrawal)
            code, foreign_media=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'withdraw_image',
                'draft_id':creator_draft_id,'media_id':'999999999','revision':'1'})
            ensure('Creator cannot withdraw an unrelated media identifier',
                   code == 422 and 'Pending private creator image not found.' in foreign_media)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'withdraw_image',
                'draft_id':creator_draft_id,'media_id':creator_media_id,'revision':'1'})
            ensure('Creator can withdraw one owned pending image without deletion',code == 303)
            code, withdrawn_media=req('/members/creator?result=image_withdrawn')
            ensure('Withdrawal is visible as retained rejected evidence with no replay form',
                   code == 200 and '0 pending' in withdrawn_media and '1 rejected' in withdrawn_media
                   and 'private evidence record was retained' in withdrawn_media
                   and f'name="media_id" value="{creator_media_id}"' not in withdrawn_media)
            code, replay_withdrawal=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'withdraw_image',
                'draft_id':creator_draft_id,'media_id':creator_media_id,'revision':'1'})
            ensure('Creator image withdrawal replay is refused',
                   code == 422 and 'Pending private creator image not found.' in replay_withdrawal)
            code, _, _, withdrawn_preview=req_binary('/admin/moderation/image/'+creator_media_id)
            ensure('Withdrawn creator image loses moderator preview immediately',
                   code == 404 and not withdrawn_preview.startswith(b'\x89PNG'))
            code, withdrawn_detail=mod_req('/admin/moderation/draft/'+creator_content_id)
            ensure('Moderator detail retains rejected record but no preview link',
                   code == 200 and 'rejected' in withdrawn_detail
                   and f'href="/admin/moderation/image/{creator_media_id}"' not in withdrawn_detail)
            code, withdrawal_audit=req('/admin/moderation?audit_content='+creator_content_id)
            ensure('Creator withdrawal appends a generic retained moderation audit',
                   code == 200 and 'creator_image_withdrawn' in withdrawal_audit
                   and 'Creator withdrew a pending image' in withdrawal_audit)
            code, takedown_ready=req('/members/creator')
            ensure('Creator-owned content offers an immediate retained takedown case',
                   code == 200 and 'name="action" value="request_takedown"' in takedown_ready
                   and 'Request immediate whole-content takedown' in takedown_ready
                   and 'does not delete files, publish content, or complete' in takedown_ready)
            code, _=req('/members/creator',{
                'csrf':'bad','action':'request_takedown','draft_id':creator_draft_id,
                'revision':'1','reason':'Remove all delivery of this creator-owned content.'})
            ensure('Whole-content creator takedown requires member CSRF',code == 403)
            code, stale_takedown=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'request_takedown',
                'draft_id':creator_draft_id,'revision':'999',
                'reason':'Remove all delivery of this creator-owned content.'})
            ensure('Whole-content creator takedown rejects stale plan ownership state',
                   code == 422 and 'Draft changed; reload your workspace.' in stale_takedown)
            takedown_reason='Remove this <script>alert(1)</script> creator-owned content everywhere.'
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'request_takedown',
                'draft_id':creator_draft_id,'revision':'1','reason':takedown_reason})
            ensure('Creator whole-content request immediately enters retained review',code == 303)
            code, takedown_open=req('/members/creator?result=takedown_requested')
            case_match=re.search(r'Latest retained takedown case #(\d+) · open',takedown_open)
            ensure('Creator sees an open private case and quarantined delivery state',
                   code == 200 and case_match is not None
                   and 'Content state: quarantined / pending' in takedown_open
                   and 'Delivery was blocked immediately' in takedown_open
                   and 'name="action" value="request_takedown"' not in takedown_open)
            takedown_case_id=case_match.group(1)
            code, mod_takedowns=mod_req('/admin/moderation')
            takedown_mod_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',mod_takedowns)
            ensure('Moderator queue shows escaped private reason and restrictive outcomes only',
                   code == 200 and takedown_mod_csrf is not None
                   and f'name="case_id" value="{takedown_case_id}"' in mod_takedowns
                   and 'Remove this &lt;script&gt;alert(1)&lt;/script&gt;' in mod_takedowns
                   and '<script>alert(1)</script>' not in mod_takedowns
                   and 'Retain quarantine' in mod_takedowns
                   and 'Reject content and media' in mod_takedowns
                   and 'Restore' not in mod_takedowns)
            code, _=mod_req('/admin/moderation',{
                'csrf':'bad','action':'resolve_creator_takedown',
                'case_id':takedown_case_id,'decision':'retained',
                'note':'Retain local quarantine while review is completed.'})
            ensure('Creator takedown disposition requires moderator CSRF',code == 403)
            code, permissive_takedown=mod_req('/admin/moderation',{
                'csrf':takedown_mod_csrf.group(1),'action':'resolve_creator_takedown',
                'case_id':takedown_case_id,'decision':'restored',
                'note':'A creator takedown case must never restore content.',
                'notice':'This invalid outcome must not create a creator notice.'})
            ensure('Creator takedown disposition refuses restoration',
                   code == 422 and 'Invalid creator takedown resolution.' in permissive_takedown)
            disposition='Retain quarantine; do not publish or delete the retained evidence.'
            creator_notice='Your request was reviewed; this content remains quarantined while its evidence is retained.'
            code, _=mod_req('/admin/moderation',{
                'csrf':takedown_mod_csrf.group(1),'action':'resolve_creator_takedown',
                'case_id':takedown_case_id,'decision':'retained','note':disposition,
                'notice':creator_notice})
            ensure('Moderator can retain quarantine without restoring content',code == 303)
            code, resolved_takedown=req('/members/creator')
            ensure('Creator sees retained notice but not private disposition while content stays quarantined',
                   code == 200 and f'Latest retained takedown case #{takedown_case_id} · retained' in resolved_takedown
                   and disposition not in resolved_takedown
                   and creator_notice in resolved_takedown
                   and 'name="action" value="submit_takedown_appeal"' in resolved_takedown
                   and 'Content state: quarantined / pending' in resolved_takedown
                   and 'name="action" value="request_takedown"' not in resolved_takedown)
            notice_match=re.search(r'Notice #(\d+) · case #'+re.escape(takedown_case_id),resolved_takedown)
            ensure('Resolved takedown creates one creator-visible retained notice',notice_match is not None)
            code, _=req('/members/creator',{
                'csrf':'bad','action':'submit_takedown_appeal','notice_id':notice_match.group(1),
                'statement':'Please perform a renewed site-local review while delivery remains blocked.'})
            ensure('Creator takedown appeal requires member CSRF',code == 403)
            appeal_statement='Please review this & <appeal> while keeping all delivery unavailable.'
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_takedown_appeal',
                'notice_id':notice_match.group(1),'statement':appeal_statement})
            ensure('Creator can submit one retained takedown appeal',code == 303)
            code, duplicate_appeal=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_takedown_appeal',
                'notice_id':notice_match.group(1),
                'statement':'A duplicate appeal must remain unavailable after submission.'})
            ensure('Creator cannot submit a duplicate appeal',
                   code == 422 and 'already has an appeal' in duplicate_appeal)
            code, appeal_queue=mod_req('/admin/moderation')
            appeal_match=re.search(r'name="appeal_id" value="(\d+)"',appeal_queue)
            appeal_mod_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',appeal_queue)
            ensure('Moderator sees escaped creator appeal with restrictive response only',
                   code == 200 and appeal_match is not None and appeal_mod_csrf is not None
                   and 'Please review this &amp; &lt;appeal&gt;' in appeal_queue
                   and '<appeal>' not in appeal_queue
                   and 'Grant separate renewed review' not in appeal_queue)
            code, denied_review_grant=mod_req('/admin/moderation',{
                'csrf':appeal_mod_csrf.group(1),'action':'resolve_creator_takedown_appeal',
                'appeal_id':appeal_match.group(1),'decision':'review_granted',
                'note':'A moderator must not remove the retained-case review block.'})
            ensure('Moderator cannot grant renewed review',
                   code == 422 and 'Owner or administrator appeal review permission required.' in denied_review_grant)
            code, owner_appeals=req('/admin/moderation')
            owner_appeal_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',owner_appeals)
            ensure('Owner sees renewed-review option for retained quarantined content',
                   code == 200 and owner_appeal_csrf is not None
                   and 'Grant separate renewed review' in owner_appeals)
            appeal_response='A separate renewed review may proceed; this response does not restore or approve content.'
            code, _=req('/admin/moderation',{
                'csrf':owner_appeal_csrf.group(1),'action':'resolve_creator_takedown_appeal',
                'appeal_id':appeal_match.group(1),'decision':'review_granted','note':appeal_response})
            ensure('Owner can grant separate renewed review without restoration',code == 303)
            code, appealed_member=req('/members/creator')
            ensure('Creator sees retained appeal response while content remains quarantined',
                   code == 200 and 'review_granted' in appealed_member
                   and appeal_response in appealed_member
                   and 'Content state: quarantined / pending' in appealed_member
                   and 'does not restore content' in appealed_member)
            code, closed_queue=mod_req('/admin/moderation')
            ensure('Resolved creator takedown leaves the open queue but not its audit',
                   code == 200 and f'name="case_id" value="{takedown_case_id}"' not in closed_queue
                   and 'Resolved creator takedowns' in closed_queue
                   and f'#{takedown_case_id}' in closed_queue
                   and 'Remove this &lt;script&gt;alert(1)&lt;/script&gt;' in closed_queue
                   and disposition in closed_queue)
            code, denied_hold=mod_req('/admin/moderation',{
                'csrf':takedown_mod_csrf.group(1),'action':'place_creator_evidence_hold',
                'content_id':creator_content_id,
                'reason':'A moderator cannot impose this retained evidence hold.'})
            ensure('Moderator cannot control creator evidence retention',
                   code == 422 and 'Owner or administrator retention permission required.' in denied_hold)
            code, owner_retention=req('/admin/moderation')
            owner_retention_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',owner_retention)
            hold_reason='Retain this & <evidence> while external policy is reviewed.'
            code, _=req('/admin/moderation',{
                'csrf':owner_retention_csrf.group(1),'action':'place_creator_evidence_hold',
                'content_id':creator_content_id,'reason':hold_reason})
            ensure('Owner can place one explicit creator evidence hold',code == 303)
            code, held_page=req('/admin/moderation')
            hold_match=re.search(r'Active #(\d+)',held_page)
            ensure('Active hold is visible with escaped private reason and no erasure action',
                   code == 200 and hold_match is not None
                   and 'Retain this &amp; &lt;evidence&gt;' in held_page
                   and 'Release hold only' in held_page and 'Delete' not in held_page)
            code, duplicate_hold=req('/admin/moderation',{
                'csrf':owner_retention_csrf.group(1),'action':'place_creator_evidence_hold',
                'content_id':creator_content_id,
                'reason':'A second simultaneous evidence hold must be refused.'})
            ensure('Duplicate active creator evidence hold is refused',
                   code == 422 and 'Creator evidence is already on hold.' in duplicate_hold)
            code, _=req('/admin/moderation',{
                'csrf':owner_retention_csrf.group(1),'action':'release_creator_evidence_hold',
                'hold_id':hold_match.group(1),
                'note':'Release only the local hold; do not authorize evidence erasure.'})
            ensure('Owner release retains history without exposing deletion',code == 303)
            code, takedown_audit=req('/admin/moderation?audit_content='+creator_content_id)
            ensure('Creator takedown request and disposition are both audited',
                   code == 200 and 'creator_takedown_requested' in takedown_audit
                   and 'creator_takedown_retained' in takedown_audit
                   and 'creator_takedown_appealed' in takedown_audit
                   and 'creator_appeal_review_granted' in takedown_audit
                   and 'creator_evidence_hold_placed' in takedown_audit
                   and 'creator_evidence_hold_released' in takedown_audit)
            code, filtered=req('/members/creator?state=private')
            ensure('Private draft filter retains own escaped plan',
                   code == 200 and 'Private &lt;b&gt;clip&lt;/b&gt;' in filtered
                   and 'href="/members/creator?state=private" aria-current="page"' in filtered)
            code, empty_filter=req('/members/creator?state=archived')
            ensure('Archive filter hides unrelated private plan',
                   code == 200 and 'No private plans match this filter.' in empty_filter
                   and 'Private &lt;b&gt;clip&lt;/b&gt;' not in empty_filter)
            code, invalid_filter=req('/members/creator?state=unknown')
            ensure('Unknown workspace filter fails closed', code == 422)
            code, stale=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':creator_draft_id,'revision':'999',
                'title':'Overwritten stale draft',
                'summary':'A stale revision must not overwrite the creator draft.'})
            ensure('Creator updates reject stale draft revisions',
                   code == 422 and 'Draft changed; reload your workspace.' in stale)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':creator_draft_id,'revision':'1',
                'title':'New private title','summary':'This remains a private text-only plan.'})
            ensure('Creator can edit the original private draft with matching revision',
                   code == 303)
            code, creator_admin=req('/admin/creators')
            ensure('Owner sees only numeric private draft counts, not private text',
                   code == 200 and re.search(
                       r'<td>'+re.escape(creator_id)
                       +r'</td><td>member@test.example</td>.*?<td>enabled</td><td>1</td>',
                       creator_admin,flags=re.DOTALL) is not None
                   and 'New private title' not in creator_admin
                   and f'href="/admin/creators/drafts/{creator_id}"' in creator_admin)
            code, owner_plans=req('/admin/creators/drafts/'+creator_id)
            ensure('Local owner can privately review escaped creator planning text',
                   code == 200 and 'Private creator plans' in owner_plans
                   and 'New private title' in owner_plans
                   and 'Status: private, unpublished.' in owner_plans
                   and '<script>alert(1)</script>' not in owner_plans)
            code, _=mod_req('/admin/creators/drafts/'+creator_id)
            ensure('Moderator cannot inspect local creator owner-only plans',code == 403)
            code, unknown_plans=req('/admin/creators/drafts/999999999')
            ensure('Unknown local creator plans have no metadata leakage',
                   code == 404 and 'New private title' not in unknown_plans)
            code, _=req('/admin/creators/drafts/'+creator_id,{
                'csrf':creator_token.group(1),'draft_id':creator_draft_id})
            ensure('Owner private creator draft inspection is GET-only',code == 405)
            code, _=req('/admin/creators',{
                'csrf':creator_token.group(1),'action':'suspend',
                'creator_id':creator_id,'revision':'1'})
            ensure('Local owner can revoke creator planning access',code == 303)
            code, creator_denied=req('/members/creator')
            ensure('Suspended creator loses access to saved draft text immediately',
                   code == 403 and 'New private title' not in creator_denied)
            code, suspended_owner_plans=req('/admin/creators/drafts/'+creator_id)
            ensure('Site owner retains private plans for review after creator suspension',
                   code == 200 and 'New private title' in suspended_owner_plans
                   and 'suspended' in suspended_owner_plans)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':'','revision':'','title':'Attempt while suspended',
                'summary':'Suspended creator cannot save another private draft.'})
            ensure('Suspended creator cannot write new drafts',code == 403)
            code, _=upload_creator_image(creator_csrf.group(1),sample_png(),revision='2')
            ensure('Suspended creator immediately loses private media intake',code == 403)
            code, stale_status=req('/admin/creators',{
                'csrf':creator_token.group(1),'action':'restore',
                'creator_id':creator_id,'revision':'1'})
            ensure('Stale admin creator status transitions fail closed',
                   code == 422 and 'Creator status changed' in stale_status)
            code, _=req('/admin/creators',{
                'csrf':creator_token.group(1),'action':'restore',
                'creator_id':creator_id,'revision':'2'})
            ensure('Local owner can restore creator planning privileges',code == 303)
            code, restored_creator=req('/members/creator')
            ensure('Restoring creator does not lose private drafts or publish them',
                   code == 200 and 'New private title' in restored_creator
                   and 'Status: private' in restored_creator)
            code, _=req('/admin/creators',{
                'csrf':creator_token.group(1),'action':'rename',
                'creator_id':creator_id,'revision':'2',
                'display_name':'Stale creator name'})
            ensure('Local creator display name stale update safely rejected',code == 422)
            code, _=req('/admin/creators',{
                'csrf':creator_token.group(1),'action':'rename',
                'creator_id':creator_id,'revision':'3',
                'display_name':'Owner renamed <Creator>'})
            ensure('Owner changes local creator label without another password',code == 303)
            code, renamed_creator=req('/members/creator')
            ensure('Local member workspace displays escaped owner-updated creator label',
                   code == 200 and 'Owner renamed &lt;Creator&gt;' in renamed_creator
                   and 'New private title' in renamed_creator
                   and 'Status: private' in renamed_creator)
            # Submission moves only a private TEXT plan to this site's
            # restricted moderation queue. It never publishes media.
            code, initial_review=mod_req('/admin/creator-review')
            review_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',initial_review)
            ensure('Local moderator can enter creator text-review queue',
                   code == 200 and 'No submitted private plans' in initial_review)
            code, invalid_cursor=mod_req('/admin/creator-review?after=invalid*cursor')
            ensure('Malformed text-review pagination cursor is rejected safely',
                   code == 422 and 'Invalid private review queue cursor.' in invalid_cursor)
            code, normal_queue=mod_req('/admin/creator-review')
            ensure('Malformed cursor does not change the regular queue',
                   code == 200 and 'No submitted private plans' in normal_queue)
            code, _=req('/members/creator',{
                'csrf':'bad','action':'submit_review',
                'draft_id':creator_draft_id,'revision':'2'})
            ensure('Creator submission requires member CSRF',code == 403)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_review',
                'draft_id':creator_draft_id,'revision':'2'})
            ensure('Creator submits private text plan for moderator feedback',code == 303)
            code, submitted_creator=req('/members/creator')
            ensure('Submitted creator draft remains unpublished and cannot be edited',
                   code == 200 and 'Status: submitted' in submitted_creator
                   and 'editing is locked' in submitted_creator
                   and 'name="action" value="submit_review"' not in submitted_creator)
            code, locked_edit=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':creator_draft_id,'revision':'3',
                'title':'Tamper with locked plan',
                'summary':'This submitted planning draft should remain immutable.'})
            ensure('Creator cannot edit pending submitted plan',code == 422)
            code, review_queue=mod_req('/admin/creator-review')
            review_token=re.search(r'name="csrf" value="([a-f0-9]{64})"',review_queue)
            ensure('Moderator sees only the submitted local text-plan details',
                   code == 200 and review_token is not None
                   and 'New private title' in review_queue
                   and 'name="decision"' in review_queue
                   and 'value="changes"' in review_queue
                   and 'value="rejected"' in review_queue
                   and 'value="approved"' not in review_queue)
            code, _=mod_req('/admin/creator-review',{
                'csrf':'wrong','draft_id':creator_draft_id,
                'revision':'3','decision':'changes',
                'feedback':'Please improve this private story outline.'})
            ensure('Moderator creator feedback requires CSRF',code == 403)
            code, rejected_approval=mod_req('/admin/creator-review',{
                'csrf':review_token.group(1),'draft_id':creator_draft_id,
                'revision':'3','decision':'approved',
                'feedback':'The reviewer may not approve or publish this plan.'})
            ensure('Moderator cannot approve a creator text plan',
                   code == 422 and 'Invalid creator review decision.' in rejected_approval)
            feedback='Please remove <script>alert(1)</script> from the plan and clarify your story.'
            code, _=mod_req('/admin/creator-review',{
                'csrf':review_token.group(1),'draft_id':creator_draft_id,
                'revision':'3','decision':'changes','feedback':feedback})
            ensure('Moderator requests private creator revisions',code == 303)
            code, changes_page=req('/members/creator')
            ensure('Requested changes show only escaped feedback to creator',
                   code == 200 and 'Status: changes' in changes_page
                   and 'Private moderator feedback' in changes_page
                   and '&lt;script&gt;alert(1)&lt;/script&gt;' in changes_page
                   and '<script>alert(1)</script>' not in changes_page
                   and 'Your private review feedback history' in changes_page)
            code, direct_resubmit=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_review',
                'draft_id':creator_draft_id,'revision':'4'})
            ensure('Changes must be saved before resubmission',code == 422)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':creator_draft_id,'revision':'4',
                'title':'Revised private plan',
                'summary':'This updated plan contains no public media or identity documents.'})
            ensure('Creator can revise text after private feedback',code == 303)
            code, revised_page=req('/members/creator')
            ensure('Saving changed draft returns it to private and clears feedback',
                   code == 200 and 'Status: private' in revised_page
                   and 'Private moderator feedback:' not in revised_page
                   and 'Revised private plan' in revised_page)
            ensure('Review feedback history survives edits without unsafe script rendering',
                   'Your private review feedback history' in revised_page
                   and '&lt;script&gt;alert(1)&lt;/script&gt;' in revised_page
                   and '<script>alert(1)</script>' not in revised_page)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_review',
                'draft_id':creator_draft_id,'revision':'5'})
            ensure('Creator can resubmit revised private plan',code == 303)
            code, second_queue=mod_req('/admin/creator-review')
            ensure('Revised plan is privately queued with no approval affordance',
                   code == 200 and 'Revised private plan' in second_queue
                   and 'value="approved"' not in second_queue)
            code, stale_review=mod_req('/admin/creator-review',{
                'csrf':review_token.group(1),'draft_id':creator_draft_id,
                'revision':'3','decision':'rejected',
                'feedback':'Stale moderator input should not override newer creator text.'})
            ensure('Stale moderator review revisions are rejected',code == 422)
            code, _=mod_req('/admin/creator-review',{
                'csrf':review_token.group(1),'draft_id':creator_draft_id,
                'revision':'6','decision':'rejected',
                'feedback':'Rejected: this private plan needs a different concept.'})
            ensure('Moderator can reject submitted private text',code == 303)
            code, final_creator=req('/members/creator')
            ensure('Rejected creator plan remains private and noneditable',
                   code == 200 and 'Status: rejected' in final_creator
                   and 'Rejected: this private plan' in final_creator
                   and 'Revised private plan' in final_creator
                   and 'name="action" value="submit_review"' not in final_creator)
            ensure('Creator privately sees both past review decisions after rejection',
                   'Your private review feedback history' in final_creator
                   and 'Submitted revision #3' in final_creator
                   and 'Submitted revision #6' in final_creator
                   and '&lt;script&gt;alert(1)&lt;/script&gt;' in final_creator)
            code, rejected_edit=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':creator_draft_id,'revision':'7',
                'title':'Attempt to bypass rejection',
                'summary':'Rejected private plans should not be editable.'})
            ensure('Rejected private creator draft cannot be edited',code == 422)
            code, owner_review=req('/admin/creators/drafts/'+creator_id)
            ensure('Owner retains text, feedback and local numeric review history after rejection',
                   code == 200 and 'Status: rejected, unpublished.' in owner_review
                   and 'Rejected: this private plan' in owner_review
                   and '<h2>Text-review history</h2>' in owner_review
                   and '<td>submitted</td>' in owner_review
                   and '<td>rejected</td>' in owner_review)
            ensure('Owner can review two independent private feedback snapshots',
                   '<h2>Private review feedback history</h2>' in owner_review
                   and 'Submitted revision #3' in owner_review
                   and 'Submitted revision #6' in owner_review
                   and '&lt;script&gt;alert(1)&lt;/script&gt;' in owner_review
                   and '<script>alert(1)</script>' not in owner_review)
            code, none_pending=mod_req('/admin/creator-review')
            ensure('Reviewed plan no longer appears in submitted queue',
                   code == 200 and 'No submitted private plans' in none_pending)
            # A creator may withdraw a new submitted plan before any
            # moderator decision. Other actor and stale changes stay denied.
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':'','revision':'',
                'title':'Withdrawable private plan',
                'summary':'This privately saved plan may be withdrawn before a review decision.'})
            ensure('Member can create another private plan for withdrawal',code == 303)
            code, second_creator_page=req('/members/creator')
            withdraw_match=re.search(r'name="draft_id" value="(\d+)"',second_creator_page)
            ensure('New private plan has a per-account draft ID',
                   code == 200 and withdraw_match is not None)
            withdraw_draft_id=withdraw_match.group(1)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_review',
                'draft_id':withdraw_draft_id,'revision':'1'})
            ensure('New creator plan enters pending private review',code == 303)
            code, withdraw_queue=mod_req('/admin/creator-review')
            ensure('Withdrawal fixture appears only in local moderator queue',
                   code == 200 and 'Withdrawable private plan' in withdraw_queue)
            code, pending_withdraw=req('/members/creator')
            ensure('Submitted creator sees withdrawal action while review is pending',
                   code == 200 and 'name="action" value="withdraw_review"' in pending_withdraw)
            code, _=req('/members/creator',{
                'csrf':'bad','action':'withdraw_review',
                'draft_id':withdraw_draft_id,'revision':'2'})
            ensure('Withdrawal requires member CSRF',code == 403)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'withdraw_review',
                'draft_id':withdraw_draft_id,'revision':'2'})
            ensure('Creator can withdraw undecided private submission',code == 303)
            code, after_withdraw=req('/members/creator')
            ensure('Withdrawn plan is editable, remains private and retains draft text',
                   code == 200 and 'Withdrawable private plan' in after_withdraw
                   and 'Status: private' in after_withdraw
                   and 'Save private changes' in after_withdraw
                   and 'Withdraw submitted text plan' not in after_withdraw)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'withdraw_review',
                'draft_id':withdraw_draft_id,'revision':'3'})
            ensure('Repeated withdrawal is denied',code == 422)
            code, withdrawn_review=mod_req('/admin/creator-review',{
                'csrf':review_token.group(1),'draft_id':withdraw_draft_id,
                'revision':'2','decision':'changes',
                'feedback':'Review must not resume a withdrawn private plan.'})
            ensure('Moderator cannot review a withdrawn private submission',
                   code == 422 and 'Only submitted private plans can be reviewed.' in withdrawn_review)
            # Reversible private archive is not deletion or moderation
            # approval; only this creator can archive an unsent plan.
            code, _=req('/members/creator',{
                'csrf':'wrong','action':'archive_draft',
                'draft_id':withdraw_draft_id,'revision':'3'})
            ensure('Archiving private planning text requires member CSRF',code == 403)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'archive_draft',
                'draft_id':withdraw_draft_id,'revision':'3'})
            ensure('Creator archives a private unsent text plan without deletion',code == 303)
            code, archived_view=req('/members/creator')
            ensure('Archived creator plan stays private and offers restoration',
                   code == 200 and 'Withdrawable private plan' in archived_view
                   and 'Status: archived' in archived_view
                   and 'name="action" value="restore_draft"' in archived_view
                   and 'not deleted' in archived_view)
            code, archived_edit=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'save_draft',
                'draft_id':withdraw_draft_id,'revision':'4',
                'title':'Edit an archived plan',
                'summary':'Archived text content must not be editable until restored.'})
            ensure('Archived draft cannot be directly edited',code == 422)
            code, archived_submit=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'submit_review',
                'draft_id':withdraw_draft_id,'revision':'4'})
            ensure('Archived draft cannot bypass private submission gate',code == 422)
            code, stale_archive=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'restore_draft',
                'draft_id':withdraw_draft_id,'revision':'3'})
            ensure('Stale restore revision fails',code == 422)
            code, _=req('/members/creator',{
                'csrf':creator_csrf.group(1),'action':'restore_draft',
                'draft_id':withdraw_draft_id,'revision':'4'})
            ensure('Creator restores their own archived text for editing',code == 303)
            code, restored_private=req('/members/creator')
            ensure('Restored creator plan is private, not public, and editable',
                   code == 200 and 'Withdrawable private plan' in restored_private
                   and 'Status: private' in restored_private
                   and 'name="action" value="archive_draft"' in restored_private)
            code, owner_events=req('/admin/creators/drafts/'+creator_id)
            ensure('Owner sees retained numeric archived/restored creator event history',
                   code == 200 and '<td>archived</td>' in owner_events
                   and '<td>restored</td>' in owner_events
                   and 'Withdrawable private plan' in owner_events)
            code, _=req('/p/private-clip')
            ensure('Private creator draft has no public page route',code == 404)
            # Anonymous recovery must not disclose accounts and must not consume tokens on GET.
            code, recovery_form = req('/members/recover')
            recover_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', recovery_form)
            ensure('Recovery form and CSRF available', code == 200 and recover_csrf is not None)
            code, reply = req('/members/recover', {'csrf':recover_csrf.group(1),'email':'nobody@test.example'})
            ensure('Unknown email gets neutral response', code == 200 and 'If the address belongs' in reply)
            smtp_before = len(smtp_state.messages)
            code, reply = req('/members/recover', {'csrf':recover_csrf.group(1),'email':'member@test.example'})
            ensure('Known email gets identical neutral response', code == 200 and 'If the address belongs' in reply)
            recovery_message = wait_for_email('/members/recover/reset?token=', smtp_before)
            mailed_recovery = re.search(r'/members/recover/reset\?token=([a-f0-9]{64})', recovery_message)
            ensure('Known confirmed account performs neutral real SMTP recovery handoff',
                   mailed_recovery is not None
                   and 'https://members.example.test/members/recover/reset?token=' in recovery_message
                   and 'To: member@test.example' in recovery_message)
            reset_token = mailed_recovery.group(1)
            ensure('Fixture reset token well formed', re.fullmatch('[a-f0-9]{64}',reset_token) is not None)
            code, reset_form = req('/members/recover/reset?token='+reset_token)
            reset_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', reset_form)
            ensure('Recovery GET shows form without consuming', code == 200 and reset_csrf is not None)
            code, repeat_preview = req('/members/recover/reset?token='+reset_token)
            ensure('Recovery GET does not consume token', code == 200 and 'Choose a new password' in repeat_preview)
            code, invalid_csrf = req('/members/recover/reset', {'csrf':'bad','token':reset_token,'password':'new-strong-example-password','confirm_password':'new-strong-example-password'})
            ensure('Reset POST requires CSRF',code==403)
            code, mismatch = req('/members/recover/reset', {'csrf':reset_csrf.group(1),'token':reset_token,'password':'new-strong-example-password','confirm_password':'different-strong-example'})
            ensure('Password confirmation enforced',code==422)
            code, changed = req('/members/recover/reset', {'csrf':reset_csrf.group(1),'token':reset_token,'password':'new-strong-example-password','confirm_password':'new-strong-example-password'})
            ensure('Reset succeeds',code==200 and 'Password changed' in changed)
            code, stale_csrf = req('/members/recover/reset', {'csrf':reset_csrf.group(1),'token':reset_token,'password':'other-strong-example-password','confirm_password':'other-strong-example-password'})
            ensure('Session rotation invalidated old CSRF',code==403)
            code, preview_after = req('/members/recover/reset?token='+reset_token)
            fresh_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', preview_after)
            ensure('Replay probe obtains fresh CSRF',code==200 and fresh_csrf is not None)
            code, replay = req('/members/recover/reset', {'csrf':fresh_csrf.group(1),'token':reset_token,'password':'other-strong-example-password','confirm_password':'other-strong-example-password'})
            ensure('Reset token single use',code==400)
            code, locked = req('/members')
            ensure('Password reset invalidated old session',code==303)
            code, signin = req('/members/login')
            login_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"',signin)
            code, denied = req('/members/login',{'csrf':login_csrf.group(1),'email':'member@test.example','password':'strong-example-member-password'})
            ensure('Old password no longer accepted',code==400)
            code, permitted = req('/members/login',{'csrf':login_csrf.group(1),'email':'member@test.example','password':'new-strong-example-password'})
            ensure('New password accepted',code==303)
            code, portal = req('/members')
            ensure('Recovered member remains pending',code==200 and 'pending' in portal)
            code, report_form = req('/members/report?id=' + draft_id)
            ensure('Member safety report form', code == 200 and 'Submit safety report' in report_form)
            report_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', report_form)
            ensure('Member report CSRF', report_token is not None)
            code, _ = req('/members/report', {'csrf': 'invalid', 'content_id': draft_id, 'reason': 'Consent review urgently needed'})
            ensure('Bad member report CSRF refused', code == 403)
            code, _ = req('/members/report', {'csrf': report_token.group(1), 'content_id': draft_id, 'reason': 'Consent review urgently needed'})
            ensure('Member report accepted', code == 303)
            code, moderation = req('/admin/moderation')
            ensure('Complaint present in admin queue', code == 200 and 'Consent review urgently needed' in moderation and 'quarantined / pending' in moderation)
            csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', moderation).group(1)
            code, _ = req('/admin/moderation', {'csrf': csrf, 'action': 'reject', 'content_id': draft_id, 'note': 'Reject for further safety review'})
            ensure('Admin rejection recorded', code == 303)
            code, _, _, rejected_preview = req_binary('/admin/moderation/image/' + pending_media_id)
            ensure('Rejecting a draft revokes private administrator preview',
                   code == 404 and not rejected_preview.startswith(b'\x89PNG'))
            code, blocked = upload_draft(moderation_token.group(1), sample_png())
            ensure('Rejected content cannot accept additional private image uploads',
                   code == 422 and 'Only private, unreviewed drafts accept images' in blocked)
            code, moderation = req('/admin/moderation')
            ensure('Rejected content remains blocked', code == 200 and 'rejected / rejected' in moderation)
            # Real authenticated two-factor enrollment, verification, recovery and replay.
            code, security = req('/admin/security')
            ensure('MFA settings available to installed administrator', code == 200 and 'Set up authenticator' in security)
            security_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', security).group(1)
            code, refused = req('/admin/security', {'csrf':'bad','action':'begin','password':'strong-example-admin-password'})
            ensure('MFA enrollment requires CSRF', code == 403)
            code, refused = req('/admin/security', {'csrf':security_csrf,'action':'begin','password':'wrong-password'})
            ensure('MFA enrollment requires correct administrator password', code == 422)
            code, _ = req('/admin/security', {'csrf':security_csrf,'action':'begin','password':'strong-example-admin-password'})
            ensure('Authorized MFA setup redirects', code == 303)
            code, setup = req('/admin/security')
            secret_match = re.search(r'<code>([A-Z2-7]{32})</code>', setup)
            ensure('Setup key displayed privately after password verification',code==200 and secret_match is not None)
            secret = base64.b32decode(secret_match.group(1))
            def totp(secret_bytes):
                counter = int(time.time()//30)
                digest = hmac.new(secret_bytes, struct.pack('>Q',counter),hashlib.sha1).digest()
                offset = digest[-1] & 15
                value = (int.from_bytes(digest[offset:offset+4],'big') & 0x7fffffff) % 1000000
                return f'{value:06d}'
            otp = totp(secret)
            code, _ = req('/admin/security', {'csrf':'bad','action':'confirm','factor':otp})
            ensure('MFA confirmation requires CSRF', code == 403)
            code, recovery_page = req('/admin/security', {'csrf':security_csrf,'action':'confirm','factor':otp})
            pre = re.search(r'<pre class="mfa-recovery-codes">([A-F0-9\n]+)</pre>', recovery_page)
            codes = pre.group(1).splitlines() if pre else []
            ensure('MFA enrollment confirms and displays ten one-time recovery codes',code==200 and len(codes)==10)
            ensure('MFA page does not expose plaintext secret after activation',secret_match.group(1) not in recovery_page)
            recovery_req=make_staff_browser()
            code, recovery_form=recovery_req('/admin/recover')
            recovery_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',recovery_form)
            ensure('Anonymous privileged recovery form states its two-proof boundary',
                   code==200 and recovery_csrf is not None
                   and 'Email alone cannot reset a privileged credential' in recovery_form)
            before_recovery_mail=len(smtp_state.messages)
            code, neutral_unknown=recovery_req('/admin/recover',{
                'csrf':recovery_csrf.group(1),'email':'unknown-privileged@example.test'})
            ensure('Unknown privileged recovery request is neutral',
                   code==200 and 'If that address belongs' in neutral_unknown)
            code, neutral_known=recovery_req('/admin/recover',{
                'csrf':recovery_csrf.group(1),'email':'owner@example.test'})
            ensure('Eligible privileged recovery request remains neutral',
                   code==200 and 'If that address belongs' in neutral_known)
            recovery_mail=wait_for_email('/admin/recover/reset?token=',before_recovery_mail)
            recovery_token_match=re.search(r'/admin/recover/reset\?token=([a-f0-9]{64})',recovery_mail)
            ensure('Installed SMTP carries a fixed-origin privileged recovery link',
                   recovery_token_match is not None
                   and 'existing authenticator or an unused MFA recovery code' in recovery_mail)
            recovery_token=recovery_token_match.group(1)
            code, reset_form=recovery_req('/admin/recover/reset?token='+recovery_token)
            reset_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',reset_form)
            ensure('Privileged recovery link is a non-consuming reset form',
                   code==200 and reset_csrf is not None)
            recovered_password='owner-recovered-example-password'
            code, refused_reset=recovery_req('/admin/recover/reset',{
                'csrf':reset_csrf.group(1),'token':recovery_token,'factor':'000000',
                'new_password':recovered_password,'confirm_password':recovered_password})
            ensure('Email link without valid MFA cannot reset privileged credentials',
                   code==422 and 'invalid or expired' in refused_reset)
            code, _=recovery_req('/admin/recover/reset',{
                'csrf':reset_csrf.group(1),'token':recovery_token,'factor':codes[9],
                'new_password':recovered_password,'confirm_password':recovered_password})
            ensure('Email link plus unused MFA recovery code resets the password',code==303)
            code, _=req('/admin')
            ensure('Privileged recovery revokes an already authenticated browser',code==302)
            code, recovered_login=req('/admin/login')
            recovered_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',recovered_login)
            code, _=req('/admin/login',{
                'csrf':recovered_login_csrf.group(1),'email':'owner@example.test',
                'password':recovered_password})
            ensure('Recovered credential reaches only the MFA challenge',code==303)
            code, recovered_challenge=req('/admin/mfa')
            recovered_challenge_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',recovered_challenge)
            code, _=req('/admin/mfa',{'csrf':recovered_challenge_csrf.group(1),'factor':codes[8]})
            ensure('Recovered account still requires its enrolled MFA',code==303)
            code, recovered_security=req('/admin/security')
            recovered_security_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',recovered_security)
            code, _=req('/admin/security',{
                'csrf':recovered_security_csrf.group(1),'action':'change_password',
                'password':recovered_password,'new_password':'strong-example-admin-password',
                'confirm_password':'strong-example-admin-password'})
            ensure('Known-password rotation restores the disposable owner credential',code==303)
            code, restored_login=req('/admin/login')
            restored_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',restored_login)
            req('/admin/login',{'csrf':restored_login_csrf.group(1),
                'email':'owner@example.test','password':'strong-example-admin-password'})
            code, restored_challenge=req('/admin/mfa')
            restored_challenge_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',restored_challenge)
            code, _=req('/admin/mfa',{'csrf':restored_challenge_csrf.group(1),'factor':codes[7]})
            ensure('Restored fixture credential remains protected by enrolled MFA',code==303)
            # This single long-lived browser suite deliberately performs more
            # successful administrator logins than a normal 15-minute user
            # journey. Isolate the completed recovery scenario from later
            # independent session-revocation cases without changing product
            # limits or deleting any non-test state.
            for rate_file in (root/'storage').glob('.admin-login-*'):
                if rate_file.is_file() or rate_file.is_symlink():
                    rate_file.unlink()
            code, dashboard = req('/admin')
            ensure('Fully verified session retains dashboard access',code==200)
            logout_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"',dashboard).group(1)
            code, _=req('/admin/logout',{'csrf':logout_csrf})
            ensure('MFA enabled administrator can sign out',code==303)
            code, signin = req('/admin/login')
            signin_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',signin).group(1)
            code, _=req('/admin/login',{'csrf':signin_csrf,'email':'owner@example.test','password':'strong-example-admin-password'})
            ensure('MFA enrolled password redirects only to second factor',code==303)
            code, _=req('/admin')
            ensure('Password-only session cannot open dashboard',code==302)
            code, challenge = req('/admin/mfa')
            challenge_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',challenge).group(1)
            ensure('MFA challenge form present',code==200 and 'Complete sign in' in challenge)
            code, _=req('/admin/mfa',{'csrf':'bad','factor':codes[0]})
            ensure('MFA challenge requires CSRF',code==403)
            code, _=req('/admin/mfa',{'csrf':challenge_csrf,'factor':otp})
            ensure('Enrollment TOTP time step cannot be replayed',code==401)
            code, _=req('/admin/mfa',{'csrf':challenge_csrf,'factor':codes[0]})
            ensure('Single-use recovery code completes sign in',code==303)
            code, _=req('/admin')
            ensure('Recovered MFA session reaches dashboard',code==200)
            _,dashboard=req('/admin')
            logout_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',dashboard).group(1)
            req('/admin/logout',{'csrf':logout_csrf})
            code, signin=req('/admin/login')
            signin_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',signin).group(1)
            req('/admin/login',{'csrf':signin_csrf,'email':'owner@example.test','password':'strong-example-admin-password'})
            code, challenge=req('/admin/mfa')
            challenge_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',challenge).group(1)
            code, _=req('/admin/mfa',{'csrf':challenge_csrf,'factor':codes[0]})
            ensure('Consumed recovery code rejected on second login',code==401)
            code, _=req('/admin/mfa',{'csrf':challenge_csrf,'factor':codes[1]})
            ensure('Different unused recovery code signs in',code==303)
            code, security=req('/admin/security')
            security_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',security).group(1)
            ensure('Recovery use is reported without exposing codes',code==200 and 'Remaining recovery codes:</strong> 5' in security)
            code, _=req('/admin/security',{'csrf':security_csrf,'action':'disable','password':'wrong-password','factor':codes[2]})
            ensure('MFA cannot be disabled with wrong password',code==422)
            code, _=req('/admin/security',{'csrf':security_csrf,'action':'disable','password':'strong-example-admin-password','factor':codes[2]})
            ensure('Reauthenticated MFA disable works',code==303)
            code, dashboard=req('/admin')
            ensure('Security settings disable retains admin session',code==200)
            logout_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',dashboard).group(1)
            req('/admin/logout',{'csrf':logout_csrf})
            code, signin=req('/admin/login')
            signin_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',signin).group(1)
            code, _=req('/admin/login',{'csrf':signin_csrf,'email':'owner@example.test','password':'strong-example-admin-password'})
            ensure('Password sign in resumes only after verified MFA disable',code==303)
            code, dashboard=req('/admin')
            ensure('Dashboard recovered after disabling MFA',code==200)
            stale_owner_req=make_staff_browser()
            code, stale_owner_login=stale_owner_req('/admin/login')
            stale_owner_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',stale_owner_login)
            ensure('Second owner browser gets an independent login session',
                   code==200 and stale_owner_csrf is not None)
            code, _=stale_owner_req('/admin/login',{
                'csrf':stale_owner_csrf.group(1),'email':'owner@example.test',
                'password':'strong-example-admin-password'})
            ensure('Second owner browser signs in before password rotation',code==303)

            # End-to-end navigation of >50 pages using the actual authenticated
            # owner UI; no fixture draft is published or available publicly.
            subprocess.check_output(php_fixture+['seed-pages'],cwd=root)
            code, first_pages=req('/admin/pages')
            older_link=re.search(r'href="/admin/pages\?before=(\d+)"',first_pages)
            ensure('Owner page dashboard exposes next-page link with 51 private drafts',
                   code==200 and older_link is not None
                   and 'Bulk fixture page 50' in first_pages)
            code, older_pages=req('/admin/pages?before='+older_link.group(1))
            ensure('Owner can reach older saved pages and return to newest',
                   code==200 and 'Back to newest pages' in older_pages
                   and '<td>home</td>' in older_pages
                   and 'Bulk fixture page 00' in older_pages)
            code, still_draft=req('/p/bulk-fixture-00')
            ensure('Paginated private synthetic page remains unpublished',
                   code==404)
            code, bad_cursor=req('/admin/pages?before=0')
            ensure('Zero numeric page cursor refused without browsing content',
                   code==422 and 'Invalid page list cursor' in bad_cursor)
            code, found_pages=req('/admin/pages?q=Bulk%20fixture%20page%2000')
            ensure('Owner page search locates one matching private title only',
                   code==200 and 'Bulk fixture page 00' in found_pages
                   and 'Bulk fixture page 01' not in found_pages)
            code, draft_filtered=req('/admin/pages?status=draft')
            draft_next=re.search(r'href="/admin/pages\?before=(\d+)&amp;status=draft"',draft_filtered)
            ensure('Owner draft-status filter preserves private paging',
                   code==200 and draft_next is not None
                   and 'Bulk fixture page 50' in draft_filtered
                   and '<td>safe-page</td>' not in draft_filtered)
            code, all_search=req('/admin/pages?q=Bulk%20fixture%20page')
            filtered_next=re.search(r'href="/admin/pages\?before=(\d+)&amp;q=Bulk%20fixture%20page"',all_search)
            ensure('Private text search preserves filter in paginated navigation',
                   code==200 and filtered_next is not None)
            code, filtered_tail=req('/admin/pages?before='+filtered_next.group(1)
                                    +'&q=Bulk%20fixture%20page')
            ensure('Filtered second page reaches final saved draft',
                   code==200 and 'Bulk fixture page 00' in filtered_tail)
            code, invalid_search=req('/admin/pages?q=%00')
            ensure('Control characters in local page search are refused',
                   code==422 and 'Invalid page search' in invalid_search)

            subprocess.check_output(php_fixture+['seed-members'],cwd=root)
            code, member_list=req('/admin/members')
            older_members=re.search(r'href="/admin/members\?before=(\d+)"',member_list)
            ensure('Owner can paginate read-only directory beyond 50 member accounts',
                   code==200 and older_members is not None
                   and 'bulk-member-50@example.test' in member_list
                   and 'password_hash' not in member_list)
            email_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',member_list)
            ensure('Owner email lookup is private CSRF POST, not a GET query',
                   code==200 and email_csrf is not None
                   and 'method="post" action="/admin/members/find"' in member_list)
            code, denied_email_get=req('/admin/members/find')
            ensure('Private member email search refuses GET requests',code==405)
            code, denied_email_csrf=req('/admin/members/find',{
                'csrf':'invalid','email':'bulk-member-50@example.test'})
            ensure('Private member email search requires CSRF',code==403)
            code, matched_email=req('/admin/members/find',{
                'csrf':email_csrf.group(1),'email':'BULK-MEMBER-50@EXAMPLE.TEST'})
            ensure('Exact email POST finds only a local member, with no credential disclosure',
                   code==200 and 'bulk-member-50@example.test' in matched_email
                   and 'Review account safety' in matched_email
                   and 'password_hash' not in matched_email)
            code, missing_email=req('/admin/members/find',{
                'csrf':email_csrf.group(1),'email':'unknown-local-member@example.test'})
            ensure('Unknown member email returns safe empty lookup result',
                   code==200 and 'No local member account matched' in missing_email)
            code, invalid_email=req('/admin/members/find',{
                'csrf':email_csrf.group(1),'email':'bad\x00@example.test'})
            ensure('Malformed email lookup is refused',code==422 and 'Invalid email lookup' in invalid_email)
            sample_id=re.search(r'<tr><td>(\d+)</td><td>bulk-member-50@example\.test</td>',member_list)
            ensure('Read-only owner member directory exposes numeric local IDs',
                   sample_id is not None)
            code, exact_member=req('/admin/members?member_id='+sample_id.group(1))
            ensure('Owner can find one exact local account without scanning every page',
                   code==200 and 'bulk-member-50@example.test' in exact_member
                   and 'bulk-member-49@example.test' not in exact_member
                   and 'Back to all local members' in exact_member)
            code, default_member_search=req('/admin/members?status=all&member_id=')
            ensure('Submitting empty optional account ID keeps all-member directory usable',
                   code==200 and 'bulk-member-50@example.test' in default_member_search)
            code, wrong_local_status=req('/admin/members?member_id='+sample_id.group(1)
                                         +'&status=suspended')
            ensure('Exact local ID search respects status filter',
                   code==200 and 'bulk-member-50@example.test' not in wrong_local_status)
            code, bad_lookup=req('/admin/members?member_id=0')
            ensure('Zero account ID rejected',code==422 and 'Invalid numeric member lookup' in bad_lookup)
            code, mixed_lookup=req('/admin/members?member_id='+sample_id.group(1)
                                   +'&before=2')
            ensure('Member lookup cannot mix exact ID with cursor',code==422)
            code, older_list=req('/admin/members?before='+older_members.group(1))
            ensure('Owner reaches older local members via numeric cursor',
                   code==200 and 'bulk-member-00@example.test' in older_list
                   and 'Back to newest members' in older_list)
            code, suspended_list=req('/admin/members?status=suspended')
            ensure('Owner status filter includes locally suspended accounts only',
                   code==200 and 'bulk-member-49@example.test' in suspended_list
                   and 'bulk-member-50@example.test' not in suspended_list)
            code, bad_member_cursor=req('/admin/members?before=0')
            ensure('Invalid member cursor rejected',code==422
                   and 'Invalid directory cursor' in bad_member_cursor)
            code, bad_member_filter=req('/admin/members?status=verified')
            ensure('Unverified account cannot be represented as certified member',
                   code==422 and 'Invalid member filter' in bad_member_filter)
            # Owner-manageable local member account state is NOT age, performer
            # consent or paid entitlement. A strong manager step-up is separate
            # from the normal long-lived encrypted administrator session.
            member_manage='/admin/members/manage?id='+sample_id.group(1)
            code, safety_page=req(member_manage)
            safety_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"', safety_page)
            ensure('Owner can review only one local member safety record',
                   code==200 and safety_csrf is not None
                   and 'bulk-member-50@example.test' in safety_page
                   and 'Private safety audit' in safety_page
                   and 'Local account status:' in safety_page
                   and 'name="action" value="activate"' not in safety_page
                   and 'name="action" value="approve"' not in safety_page)
            # Separate member browser, with its own member-only cookie jar.
            # The owner browser's admin cookie is never shared with members.
            member_test_jar=http.cookiejar.CookieJar()
            member_test_opener=urllib.request.build_opener(NoRedirect,
                urllib.request.HTTPCookieProcessor(member_test_jar))
            def independent_member_req(path, data=None, browser=None):
                payload=urllib.parse.urlencode(data).encode() if data is not None else None
                opener_for_member=browser if browser is not None else member_test_opener
                try:
                    response=opener_for_member.open(
                        f'http://127.0.0.1:{port}{path}',
                        data=payload,timeout=HTTP_TIMEOUT)
                except urllib.error.HTTPError as err:
                    response=err
                with response:
                    return response.status,response.read().decode('utf-8',errors='replace')
            code, member_login_form=independent_member_req('/members/login')
            member_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',member_login_form)
            ensure('Separate local member browser can authenticate pending account',
                   code==200 and member_login_csrf is not None)
            code, _=independent_member_req('/members/login',{
                'csrf':member_login_csrf.group(1),
                'email':'bulk-member-50@example.test',
                'password':'disposable-fixture-long-password'
            })
            ensure('Synthetic pending local member signs in without gaining adult media',
                   code==303)
            code, initial_member_account=independent_member_req('/members')
            ensure('Pending account session is active before owner safety action',
                   code==200 and 'bulk-member-50@example.test' in initial_member_account
                   and 'Account status: <strong>pending</strong>' in initial_member_account)
            ensure('Installed member home presents account state and task navigation',
                   'data-member-account-dashboard' in initial_member_account
                   and 'Account at a glance' in initial_member_account
                   and 'What would you like to do?' in initial_member_account
                   and 'Membership and billing' in initial_member_account
                   and 'class="member-site member-dashboard-page"' in initial_member_account)
            ensure('Installed member home links only to guarded member workflows',
                   all(f'href="{route}"' in initial_member_account for route in (
                       '/members/library','/members/profile','/members/email',
                       '/members/password','/members/sessions','/members/report'))
                   and 'href="/members/creator"' not in initial_member_account)
            ensure('Member home never conflates local state with access evidence',
                   'not age, payment or content approval' in initial_member_account
                   and 'Email confirmation does not verify age or grant membership access.'
                       in initial_member_account
                   and 'A recorded state never replaces age, consent, moderation or entitlement checks.'
                       in initial_member_account)
            ensure('Only signed-in members can open own local private profile',
                   'href="/members/profile"' in initial_member_account
                   and 'Private display name: <strong>Not set</strong>' in initial_member_account)
            code, profile_form=independent_member_req('/members/profile')
            profile_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',profile_form)
            ensure('Private profile starts with revision zero and own member CSRF',
                   code==200 and profile_csrf is not None
                   and 'name="revision" value="0"' in profile_form)
            code, _=independent_member_req('/members/profile',{
                'csrf':'bad','revision':'0','display_name':'Cannot bypass CSRF'})
            ensure('Member profile save cannot bypass own CSRF',code==403)
            code, invalid_profile=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'revision':'0',
                'display_name':'Unsafe\x00Name'})
            ensure('Control bytes in private display name are refused',
                   code==422 and 'single-line display name' in invalid_profile)
            code, _=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'revision':'0',
                'display_name':'Private <Pixie> & Co'})
            ensure('Local member can create their own private display name',code==303)
            code, profile_saved=independent_member_req('/members/profile')
            ensure('Private member name is escaped and revisioned',
                   code==200 and 'Private &lt;Pixie&gt; &amp; Co' in profile_saved
                   and 'name="revision" value="1"' in profile_saved
                   and 'Your private display name was saved.' in profile_saved
                   and 'Private <Pixie> & Co' not in profile_saved)
            code, repeated_profile=independent_member_req('/members/profile?saved=1')
            ensure('Private profile save notice cannot be replayed by a GET parameter',
                   code==200 and 'Your private display name was saved.' not in repeated_profile)
            code, stale_profile=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'revision':'0',
                'display_name':'Stale nickname overwrite'})
            ensure('Stale member tab cannot overwrite private profile revision',
                   code==422 and 'Member profile changed; reload before saving.' in stale_profile)
            code, member_profile_account=independent_member_req('/members')
            ensure('Member account shows only own escaped private display name',
                   code==200 and 'Private &lt;Pixie&gt; &amp; Co' in member_profile_account
                   and 'Private <Pixie> & Co' not in member_profile_account
                   and 'Account status: <strong>pending</strong>' in member_profile_account)
            code, deny_clear=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'action':'clear','revision':'0'})
            ensure('Old open browser tab cannot clear a newer private nickname',
                   code==422)
            code, bad_action=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'action':'publish','revision':'1'})
            ensure('Private nickname form has no publishing action',
                   code==422 and 'Invalid private profile action' in bad_action)
            code, _=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'action':'clear','revision':'1'})
            ensure('Member can clear their own optional private display name',
                   code==303)
            code, cleared_name=independent_member_req('/members/profile')
            ensure('Cleared private name keeps revision to reject older tabs',
                   code==200 and 'name="revision" value="2"' in cleared_name
                   and 'Private &lt;Pixie&gt; &amp; Co' not in cleared_name
                   and 'value="clear"' not in cleared_name)
            code, cleared_account=independent_member_req('/members')
            ensure('Private nickname removal displays Not set without changing account status',
                   code==200 and 'Private display name: <strong>Not set</strong>' in cleared_account
                   and 'Account status: <strong>pending</strong>' in cleared_account)
            code, _=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'revision':'1',
                'display_name':'Stale name after clear'})
            ensure('Stale save cannot recreate a cleared nickname',code==422)
            code, _=independent_member_req('/members/profile',{
                'csrf':profile_csrf.group(1),'revision':'2',
                'display_name':'New local private nickname'})
            ensure('Member may add a different private name after clearing',code==303)
            code, absent_private_public=req('/p/private-pixie')
            ensure('Private member nickname never creates a public page',code==404)

            # Save old cookie to replay AFTER the owner restores the account;
            # visiting while suspended may itself revoke an active session.
            stale_member_jar=http.cookiejar.CookieJar()
            for old_cookie in member_test_jar:
                stale_member_jar.set_cookie(old_cookie)
            stale_member_browser=urllib.request.build_opener(NoRedirect,
                urllib.request.HTTPCookieProcessor(stale_member_jar))
            code, no_token=req(member_manage,{
                'csrf':'bad','member_id':sample_id.group(1),
                'action':'suspend','expected_status':'pending',
                'reason':'Potential local account security issue'
            })
            ensure('Changing member safety status requires CSRF', code==403)
            code, mismatch=req(member_manage,{
                'csrf':safety_csrf.group(1),'member_id':'9999999',
                'action':'suspend','expected_status':'pending',
                'reason':'Member ID mismatch must be refused'
            })
            ensure('Member safety form cannot target a different member ID',code==422)
            code, _=req(member_manage,{
                'csrf':safety_csrf.group(1),'member_id':sample_id.group(1),
                'action':'verify','manager_password':'strong-example-admin-password'
            })
            ensure('One manager password verification opens a short safety window',
                   code==303)
            code, unlocked=req(member_manage)
            unlocked_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"', unlocked)
            ensure('Manager may suspend pending local account without repeated passwords',
                   code==200 and unlocked_csrf is not None
                   and 'name="action" value="suspend"' in unlocked
                   and 'name="manager_password"' not in unlocked)
            code, _=req(member_manage,{
                'csrf':unlocked_csrf.group(1),'member_id':sample_id.group(1),
                'action':'suspend','expected_status':'pending',
                'reason':'Policy concern <script>private()</script> pending review'
            })
            ensure('Owner suspension succeeds only through protected POST',code==303)
            code, suspended=req(member_manage)
            ensure('Owner sees escaped private suspension reason and pending-only restoration',
                   code==200 and '&lt;script&gt;private()&lt;/script&gt;' in suspended
                   and '<script>private()</script>' not in suspended
                   and 'name="action" value="restore_pending"' in suspended
                   and 'name="expected_status" value="suspended"' in suspended)
            code, kicked_member=independent_member_req('/members')
            ensure('Suspending member immediately invalidates authenticated member account session',
                   code==303 and 'bulk-member-50@example.test' not in kicked_member)
            code, private_suspended=independent_member_req('/members/profile')
            ensure('Suspended member cannot access private profile editor',
                   code==303 and 'Private &lt;Pixie&gt; &amp; Co' not in private_suspended)
            code, stale_member=req(member_manage,{
                'csrf':unlocked_csrf.group(1),'member_id':sample_id.group(1),
                'action':'suspend','expected_status':'pending',
                'reason':'A stale member status cannot be overwritten'
            })
            ensure('Stale member safety form rejected without lost status audit',
                   code==422 and 'Member account changed; reload before continuing.' in stale_member)
            code, _=req(member_manage,{
                'csrf':unlocked_csrf.group(1),'member_id':sample_id.group(1),
                'action':'restore_pending','expected_status':'suspended',
                'reason':'Restore account only to pending for follow-up'
            })
            ensure('Suspended local member can return only to pending state',code==303)
            code, restored=req(member_manage)
            ensure('Both local safety decisions remain audited without activation',
                   code==200 and '<td>pending</td><td>suspended</td>' in restored
                   and '<td>suspended</td><td>pending</td>' in restored
                   and 'name="action" value="suspend"' in restored
                   and 'name="expected_status" value="pending"' in restored)
            code, old_cookie_after_restore=independent_member_req(
                '/members',browser=stale_member_browser)
            ensure('Old pre-suspension cookie cannot revive after pending-only restore',
                   code==303 and 'bulk-member-50@example.test' not in old_cookie_after_restore)
            code, restored_old_profile=independent_member_req(
                '/members/profile',browser=stale_member_browser)
            ensure('Restoring pending status cannot revive old private profile cookie',
                   code==303 and 'Private &lt;Pixie&gt; &amp; Co' not in restored_old_profile)
            code, twice=req(member_manage,{
                'csrf':unlocked_csrf.group(1),'member_id':sample_id.group(1),
                'action':'restore_pending','expected_status':'suspended',
                'reason':'Repeated restoration should not activate member'
            })
            ensure('Replayed restore may not promote or alter pending member',
                   code==422 and 'Member account changed; reload before continuing.' in twice)
            extra_audit_member=subprocess.check_output(
                php_fixture+['seed-member-safety-audit'],cwd=root,text=True).strip()
            ensure('Private safety fixture uses the same local member ID',
                   extra_audit_member==sample_id.group(1))
            code, long_audit=req(member_manage)
            older_audit=re.search(r'id='+sample_id.group(1)
                                  +r'&amp;audit_before=(\d+)',long_audit)
            ensure('Old local member security actions remain accessible after 20 changes',
                   code==200 and older_audit is not None
                   and 'Disposable security review 10' in long_audit
                   and 'Policy concern &lt;script&gt;private()&lt;/script&gt;' not in long_audit)
            code, old_audit=req(member_manage+'&audit_before='+older_audit.group(1))
            ensure('Owner can navigate to original escaped suspension reason',
                   code==200 and 'Back to newest member safety actions' in old_audit
                   and 'Policy concern &lt;script&gt;private()&lt;/script&gt;' in old_audit)
            code, denied_audit=req(member_manage+'&audit_before=invalid')
            ensure('Invalid local member safety audit cursor denied',
                   code==422 and 'Invalid member safety audit cursor' in denied_audit)

            # Signed-in members can rotate their own password; neither site
            # ownership nor age/payment entitlement is inferred by signing in.
            code, rotated_login=independent_member_req('/members/login')
            rotated_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',rotated_login)
            ensure('Restored pending member can sign in anew using own credentials',
                   code==200 and rotated_login_csrf is not None)
            code, _=independent_member_req('/members/login',{
                'csrf':rotated_login_csrf.group(1),
                'email':'bulk-member-50@example.test',
                'password':'disposable-fixture-long-password'
            })
            ensure('Restored member must authenticate again after suspended cookie revocation',
                   code==303)
            code, personal_account=independent_member_req('/members')
            ensure('Local member profile offers password security without entitlement grant',
                   code==200 and 'href="/members/password"' in personal_account
                   and 'Account status: <strong>pending</strong>' in personal_account)
            old_rotation_jar=http.cookiejar.CookieJar()
            for session_cookie_before_rotation in member_test_jar:
                old_rotation_jar.set_cookie(session_cookie_before_rotation)
            old_rotation_browser=urllib.request.build_opener(NoRedirect,
                urllib.request.HTTPCookieProcessor(old_rotation_jar))
            code, password_form=independent_member_req('/members/password')
            password_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',password_form)
            ensure('Self-service password form requires signed-in member session',
                   code==200 and password_csrf is not None
                   and 'name="current_password"' in password_form
                   and 'name="confirm_password"' in password_form)
            code, _=independent_member_req('/members/password',{
                'csrf':'invalid','current_password':'disposable-fixture-long-password',
                'new_password':'disposable-member-rotated-password',
                'confirm_password':'disposable-member-rotated-password'
            })
            ensure('Member password security refuses missing CSRF',code==403)
            code, denied_rotation=independent_member_req('/members/password',{
                'csrf':password_csrf.group(1),
                'current_password':'incorrect-member-password',
                'new_password':'disposable-member-rotated-password',
                'confirm_password':'disposable-member-rotated-password'
            })
            ensure('Member cannot rotate password without knowing current credentials',
                   code==422 and 'Current member password is incorrect.' in denied_rotation)
            code, same_rotation=independent_member_req('/members/password',{
                'csrf':password_csrf.group(1),
                'current_password':'disposable-fixture-long-password',
                'new_password':'disposable-fixture-long-password',
                'confirm_password':'disposable-fixture-long-password'
            })
            ensure('Reusing exact member password is refused',
                   code==422 and 'Choose a different member password.' in same_rotation)
            code, _=independent_member_req('/members/password',{
                'csrf':password_csrf.group(1),
                'current_password':'disposable-fixture-long-password',
                'new_password':'disposable-member-rotated-password',
                'confirm_password':'disposable-member-rotated-password'
            })
            ensure('Own-account password rotation signs out all prior sessions',
                   code==303)
            code, signed_out=independent_member_req('/members')
            ensure('Successful member password change revokes current cookie',code==303)
            code, stale_password_session=independent_member_req(
                '/members',browser=old_rotation_browser)
            ensure('Old member cookie cannot revive after password rotation',code==303)
            code, new_login=independent_member_req('/members/login')
            new_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',new_login)
            ensure('Member sees one-time signed-in session password change confirmation',
                   code==200 and new_login_csrf is not None
                   and 'Your member password was updated.' in new_login)
            code, repeat_login=independent_member_req('/members/login?changed=1')
            ensure('Forged success URL cannot replay one-time password change confirmation',
                   code==200 and 'Your member password was updated.' not in repeat_login)
            code, old_password_denied=independent_member_req('/members/login',{
                'csrf':new_login_csrf.group(1),
                'email':'bulk-member-50@example.test',
                'password':'disposable-fixture-long-password'
            })
            ensure('Old member credential is rejected after rotation',code==400)
            code, _=independent_member_req('/members/login',{
                'csrf':new_login_csrf.group(1),
                'email':'bulk-member-50@example.test',
                'password':'disposable-member-rotated-password'
            })
            ensure('New credential authenticates same pending local member',code==303)
            code, updated_member=independent_member_req('/members')
            ensure('Self-service rotation does not grant verified/paid adult access',
                   code==200 and 'Account status: <strong>pending</strong>' in updated_member
                   and 'Private content and paid access remain unavailable' in updated_member)
            ensure('Account offers member-controlled all-device sign-out',
                   'href="/members/sessions"' in updated_member)
            separate_device_jar=http.cookiejar.CookieJar()
            separate_device_browser=urllib.request.build_opener(NoRedirect,
                urllib.request.HTTPCookieProcessor(separate_device_jar))
            code, device_login_form=independent_member_req(
                '/members/login',browser=separate_device_browser)
            separate_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',device_login_form)
            ensure('Independent second member device has its own login session',
                   code==200 and separate_csrf is not None)
            code, _=independent_member_req('/members/login',{
                'csrf':separate_csrf.group(1),
                'email':'bulk-member-50@example.test',
                'password':'disposable-member-rotated-password'
            },browser=separate_device_browser)
            ensure('Local member can sign in separately on another device',code==303)
            code, other_authenticated=independent_member_req(
                '/members',browser=separate_device_browser)
            ensure('Other device is independently signed in before revocation',
                   code==200 and 'Account status: <strong>pending</strong>' in other_authenticated)
            code, sessions_form=independent_member_req('/members/sessions')
            sessions_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',sessions_form)
            ensure('Only signed-in member sees current-password device security form',
                   code==200 and sessions_csrf is not None
                   and 'name="current_password"' in sessions_form
                   and 'Sign out all member sessions' in sessions_form)
            code, _=independent_member_req('/members/sessions',{
                'csrf':'invalid','current_password':'disposable-member-rotated-password'})
            ensure('All-device member session revocation requires CSRF',code==403)
            code, wrong_device_password=independent_member_req('/members/sessions',{
                'csrf':sessions_csrf.group(1),'current_password':'not-current-password'})
            ensure('All-device member revocation refuses incorrect password',
                   code==422 and 'Current member password is incorrect.' in wrong_device_password)
            code, still_signed_in=independent_member_req(
                '/members',browser=separate_device_browser)
            ensure('Denied device action leaves independently authenticated browser active',
                   code==200)
            code, _=independent_member_req('/members/sessions',{
                'csrf':sessions_csrf.group(1),
                'current_password':'disposable-member-rotated-password'})
            ensure('Verified all-device sign-out succeeds without a password change',
                   code==303)
            code, self_signed_out=independent_member_req('/members')
            code_other, other_signed_out=independent_member_req(
                '/members',browser=separate_device_browser)
            ensure('Session generation revokes current and separate signed-in browsers',
                   code==303 and code_other==303)
            code, device_success_login=independent_member_req('/members/login')
            device_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',
                                        device_success_login)
            ensure('A one-use server notice confirms actual device revocation',
                   code==200 and device_login_csrf is not None
                   and 'All existing member sessions were signed out.' in device_success_login
                   and 'Your password was not changed.' in device_success_login)
            code, replay_device_notice=independent_member_req('/members/login?signed_out=1')
            ensure('GET parameters and a second view cannot forge session revocation',
                   code==200 and 'All existing member sessions were signed out.' not in replay_device_notice)
            code, _=independent_member_req('/members/login',{
                'csrf':device_login_csrf.group(1),
                'email':'bulk-member-50@example.test',
                'password':'disposable-member-rotated-password'})
            ensure('All-device signout preserved existing member password',code==303)
            code, back_pending=independent_member_req('/members')
            ensure('All-device signout does not verify age or grant paid adult access',
                   code==200 and 'Account status: <strong>pending</strong>' in back_pending
                   and 'Private content and paid access remain unavailable' in back_pending)

            subprocess.check_output(php_fixture+['seed-content-queue'],cwd=root)
            code, content_library=req('/admin/content')
            content_library_next=re.search(r'href="/admin/content\?[^\"]*before%3D(\d+)',content_library)
            if content_library_next is None:
                content_library_next=re.search(r'before=(\d+)',content_library)
            ensure('Installed owner content library exposes bounded retained records',
                   code==200 and content_library_next is not None
                   and 'Bulk moderation 50' in content_library
                   and 'private_storage_key' not in content_library
                   and 'input_key' not in content_library)
            code, filtered_content=req('/admin/content?q=Bulk+moderation+00&status=draft&review=pending&media=empty&source=site')
            ensure('Installed content library combines private search and operational filters',
                   code==200 and 'Bulk moderation 00' in filtered_content
                   and 'Bulk moderation 01' not in filtered_content
                   and 'No active video work' in filtered_content)
            code, malformed_content=req('/admin/content?media%5B%5D=image')
            ensure('Malformed content library filter fails without content disclosure',
                   code==422 and 'Invalid content library filters' in malformed_content
                   and 'Bulk moderation 00' not in malformed_content)
            content_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',filtered_content)
            content_card=re.search(r'<article class="content-library-card" data-content-id="(\d+)"',filtered_content)
            ensure('Owner content schedule controls have CSRF and retained content identity',
                   content_csrf is not None and content_card is not None and 'Schedule publication' in filtered_content)
            scheduled_at=time.strftime('%Y-%m-%dT%H:%M',time.gmtime(time.time()+3600))
            code, _=req('/admin/content',{'csrf':content_csrf.group(1),'action':'schedule',
                'content_id':content_card.group(1),'revision':'0','expected_title':'Bulk moderation 00',
                'visibility':'members','scheduled_at':scheduled_at,
                'note':'Disposable installed HTTP scheduled publication acceptance.'})
            ensure('Owner stores a private future publication schedule through real HTTP',code==303)
            code, scheduled_content=req('/admin/content?q=Bulk+moderation+00')
            ensure('Stored schedule persists into the installed private calendar',
                   code==200 and 'Publication schedule:' in scheduled_content and 'Cancel schedule' in scheduled_content)
            subprocess.check_output(php_fixture+['make-content-schedule-due'],cwd=root)
            due_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',scheduled_content)
            code, _=req('/admin/content',{'csrf':due_csrf.group(1),'action':'process_due'})
            ensure('Owner executes a bounded due batch through installed HTTP',code==303)
            code, refused_content=req('/admin/content?q=Bulk+moderation+00')
            ensure('Final publication authority refuses incomplete scheduled content and keeps it private',
                   code==200 and 'Publication schedule:</strong> failed' in refused_content
                   and 'private · review pending' in refused_content and 'Reschedule publication' in refused_content)
            code, invalid_schedule=req('/admin/content',{'csrf':'0'*64,'action':'process_due'})
            ensure('Scheduled publication mutation rejects invalid CSRF',code==403)
            code, moderator_content=mod_req('/admin/content')
            ensure('Active moderator receives the same read-only content operations view',
                   code==200 and 'Content library' in moderator_content
                   and 'name="action"' not in moderator_content)
            code, moderator_schedule=mod_req('/admin/content',{'csrf':'0'*64,'action':'process_due'})
            ensure('Restricted moderator cannot execute scheduled publication',code==403)
            code, recovery = mod_req(recovery_detail)
            ensure('Restricted moderator cannot see image recovery records',
                   code == 403 and 'retained bytes match' not in recovery)
            code, headers, recovery = anonymous(recovery_detail)
            ensure('Anonymous image recovery requests redirect without custody details',
                   code == 302 and headers.get('Location') == '/admin/login'
                   and 'retained bytes match' not in recovery)
            anonymous_code,anonymous_headers,anonymous_content=anonymous('/admin/content')
            ensure('Anonymous content operations request redirects without private metadata',
                   anonymous_code==302 and anonymous_headers.get('Location')=='/admin/login'
                   and 'Bulk moderation' not in anonymous_content)
            code, content_first=req('/admin/moderation')
            content_next=re.search(r'href="/admin/moderation\?before_content=(\d+)"',content_first)
            ensure('Moderation dashboard can reach beyond 50 private content records',
                   code==200 and content_next is not None
                   and 'Bulk moderation 50' in content_first)
            code, content_older=req('/admin/moderation?before_content='+content_next.group(1))
            ensure('Older private moderation drafts remain visible for local review',
                   code==200 and 'Bulk moderation 00' in content_older
                   and 'Back to newest content records' in content_older)
            code, content_public=req('/p/bulk-moderation-00')
            ensure('Moderation pagination does not create a public page',code==404)
            code, content_invalid=req('/admin/moderation?before_content=not-an-id')
            ensure('Forged moderation content cursor fails without changing review state',
                   code==422 and 'Invalid moderation queue cursor' in content_invalid)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                content_browser_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': content_browser_cookies,
                                      'mode': 'content-library'}),
                    text=True, cwd=root, timeout=120, check=True)
            subprocess.check_output(php_fixture+['seed-reports'],cwd=root)
            code, report_first=req('/admin/moderation')
            report_next=re.search(r'href="/admin/moderation\?report_after=(0%3A\d+)"',report_first)
            ensure('Open reports are first and older ones remain reachable',
                   code==200 and report_next is not None
                   and 'Disposable open report 50' in report_first
                   and 'Disposable resolved report' not in report_first)
            code, report_older=req('/admin/moderation?report_after='+report_next.group(1))
            ensure('Oldest open report and resolved report survive priority ordering',
                   code==200 and 'Disposable open report 00' in report_older
                   and 'Disposable resolved report' in report_older
                   and 'Back to newest reports' in report_older)
            code, report_invalid=req('/admin/moderation?report_after=1%3A0')
            ensure('Malformed report queue cursor denied without changing report state',
                   code==422 and 'Invalid private report queue cursor' in report_invalid)
            subprocess.check_output(php_fixture+['seed-performers'],cwd=root)
            code, performer_first=req('/admin/moderation')
            performer_next=re.search(r'href="/admin/moderation\?performer_before=(\d+)"',performer_first)
            ensure('Local moderator can paginate pending performer summaries',
                   code==200 and performer_next is not None
                   and 'Older performer records' in performer_first)
            code, performer_second=req('/admin/moderation?performer_before='+performer_next.group(1))
            ensure('Oldest performer summary remains reachable without any approval',
                   code==200 and 'Back to newest performer records' in performer_second
                   and 'Assertion received' not in performer_second
                   and 'Pending' in performer_second)
            code, performer_invalid=req('/admin/moderation?performer_before=not-a-number')
            ensure('Invalid performer cursor fails closed',code==422
                   and 'Invalid performer summary cursor' in performer_invalid)
            binary_ids=subprocess.check_output(php_fixture+['seed-images'],cwd=root,text=True).strip()
            ids_match=re.fullmatch(r'([1-9][0-9]*):([1-9][0-9]*)',binary_ids)
            ensure('51 private pending test images created with numeric references only',
                   ids_match is not None)
            first_image,last_image=ids_match.groups()
            code, images_first=req('/admin/moderation')
            image_next=re.search(r'href="/admin/moderation\?image_before=(\d+)"',images_first)
            ensure('Pending private images list has authenticated older-page link',
                   code==200 and image_next is not None
                   and f'href="/admin/moderation/image/{last_image}"' in images_first
                   and f'href="/admin/moderation/image/{first_image}"' not in images_first)
            code, images_second=req('/admin/moderation?image_before='+image_next.group(1))
            ensure('Oldest unapproved image is still reachable for authenticated moderation',
                   code==200 and f'href="/admin/moderation/image/{first_image}"' in images_second
                   and 'Back to newest pending images' in images_second)
            code, invalid_image_cursor=req('/admin/moderation?image_before=invalid')
            ensure('Malformed pending-image cursor fails closed',
                   code==422 and 'Invalid pending image queue cursor' in invalid_image_cursor)
            audit_fixture_id=subprocess.check_output(php_fixture+['seed-audit'],
                                                     cwd=root,text=True).strip()
            ensure('Synthetic private moderation audit has numeric content ID',
                   re.fullmatch(r'[1-9][0-9]*',audit_fixture_id) is not None)
            audit_path='/admin/moderation?audit_content='+audit_fixture_id
            code, audit_first=req(audit_path)
            audit_next=re.search(r'Older audit actions</a>',audit_first)
            audit_cursor=re.search(r'audit_content='+audit_fixture_id
                                   +r'&amp;audit_before=(\d+)',audit_first)
            ensure('Local moderation audit includes older-page navigation',
                   code==200 and audit_next is not None
                   and audit_cursor is not None
                   and 'Disposable moderator audit 50' in audit_first
                   and 'Disposable moderator audit 00' not in audit_first)
            code, audit_older=req(audit_path+'&audit_before='+audit_cursor.group(1))
            ensure('Historical private moderator notes remain accessible after 50 entries',
                   code==200 and 'Disposable moderator audit 00' in audit_older
                   and 'Back to newest audit actions' in audit_older)
            code, audit_invalid=req(audit_path+'&audit_before=0')
            ensure('Forged moderation audit cursor is rejected',
                   code==422 and 'Invalid audit history cursor' in audit_invalid)
            private_history_id=subprocess.check_output(php_fixture+['seed-page-history'],
                                                       cwd=root,text=True).strip()
            ensure('Private history test fixture returns a numeric page ID',
                   re.fullmatch(r'[1-9][0-9]*',private_history_id) is not None)
            history_path='/admin/page?id='+private_history_id
            code, versions_first=req(history_path)
            history_cursor=re.search(r'Older page revisions</a>',versions_first)
            history_next=re.search(r'id='+private_history_id
                                   +r'&amp;history_before=(\d+)',versions_first)
            ensure('Private page history continues beyond its first 20 saved versions',
                   code==200 and history_cursor is not None and history_next is not None
                   and '<td>History version 23</td>' in versions_first
                   and '<td>History version 1</td>' not in versions_first)
            code, versions_older=req(history_path+'&history_before='+history_next.group(1))
            ensure('Oldest editable page revision remains inspectable to owner',
                   code==200 and '<td>History version 1</td>' in versions_older
                   and 'Back to latest page revisions' in versions_older
                   and 'history_revision" value="1"' in versions_older)
            code, invalid_versions=req(history_path+'&history_before=bad')
            ensure('Invalid page history cursor is denied',
                   code==422 and 'Invalid page history cursor' in invalid_versions)
            current_history_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',versions_older)
            ensure('Older-version restore uses current authenticated owner CSRF token',
                   current_history_csrf is not None)
            code, _=req(history_path,{
                'csrf':current_history_csrf.group(1),'action':'restore',
                'revision':'23','history_revision':'1'
            })
            ensure('Owner can restore oldest private text after 23 saves',code==303)
            code, restored_history=req(history_path)
            ensure('Oldest revision restored as a new private draft, never auto-published',
                   code==200 and 'History version 1' in restored_history
                   and 'name="revision" value="24"' in restored_history
                   and 'Restore is always a new unpublished draft' in restored_history)
            code, public_history=req('/p/long-history-fixture')
            ensure('Restored old draft is never public',code==404)

            # The independently authenticated owner browser remained idle. It
            # must work before rotation and fail immediately afterwards.
            code, _=stale_owner_req('/admin')
            ensure('Idle second administrator browser is active before password rotation',code==200)
            code, owner_security=req('/admin/security')
            owner_change_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',owner_security)
            ensure('Owner sees installed password rotation with confirmation',
                   code==200 and owner_change_csrf is not None
                   and 'value="change_password"' in owner_security
                   and 'name="confirm_password"' in owner_security)
            owner_rotated_password='owner-rotated-example-password'
            code, _=req('/admin/security',{
                'csrf':owner_change_csrf.group(1),'action':'change_password',
                'password':'strong-example-admin-password',
                'new_password':owner_rotated_password,
                'confirm_password':'different-confirmation-password'})
            ensure('Owner password rotation rejects mismatched confirmation',code==422)
            code, _=req('/admin/security',{
                'csrf':owner_change_csrf.group(1),'action':'change_password',
                'password':'strong-example-admin-password',
                'new_password':owner_rotated_password,
                'confirm_password':owner_rotated_password})
            ensure('Owner rotates own password and is signed out',code==303)
            code, _=req('/admin')
            ensure('Password rotation invalidates initiating administrator session',code==302)
            code, _=stale_owner_req('/admin')
            ensure('Password rotation invalidates idle administrator browser session',code==302)
            code, owner_login=req('/admin/login')
            owner_login_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',owner_login)
            ensure('Rotated owner receives a fresh login form',code==200 and owner_login_csrf is not None)
            code, _=req('/admin/login',{
                'csrf':owner_login_csrf.group(1),'email':'owner@example.test',
                'password':owner_rotated_password})
            ensure('Rotated owner credential signs in through real HTTP',code==303)
            code, _=req('/admin')
            ensure('Rotated owner reaches installed administrator dashboard',code==200)

            code, body = req('/admin/logout')
            ensure('GET cannot sign out', code == 405)
            csrf_match = re.search(r'name="csrf" value="([a-f0-9]{64})"', body)
            # GET /admin/logout never includes the dashboard form, so fetch fresh token.
            _, dashboard = req('/admin')
            csrf_match = re.search(r'name="csrf" value="([a-f0-9]{64})"', dashboard)
            ensure('Logout CSRF hidden field', csrf_match is not None)
            code, body = req('/admin/logout', {'csrf': 'invalid'})
            ensure('Bad logout CSRF rejected', code == 403)
            code, body = req('/admin')
            ensure('Bad logout does not revoke session', code == 200)
            code, body = req('/admin/logout', {'csrf': csrf_match.group(1)})
            ensure('Valid logout redirects', code == 303)
            code, body = req('/admin')
            ensure('Logged-out session denied', code == 302)
            code, anonymous_page_preview = req('/admin/page/preview?id='+saved_draft_id)
            ensure('Logged-out administrator cannot view private saved drafts',
                   code == 302 and 'not_public()' not in anonymous_page_preview)
            code, anonymous_history=req('/admin/page/history?id='+saved_draft_id+'&revision=1')
            ensure('Logged-out historical text preview remains private',
                   code==302 and 'not_public()' not in anonymous_history)
            code, _, _, logged_out_preview = req_binary('/admin/moderation/image/' + pending_media_id)
            ensure('Logged-out administrator cannot retrieve pending image bytes',
                   code == 302 and not logged_out_preview.startswith(b'\x89PNG'))
            code, anonymous_draft = req('/admin/moderation/draft/'+draft_id)
            ensure('Logged-out administrator cannot view private draft details',
                   code == 302 and 'Hidden safety demo' not in anonymous_draft)

            # Disposable test only: seed an independently guarded approved
            # gallery, confirm real binary delivery, then revoke consent.
            # This is NOT a real verification provider or public uploader.
            gallery_fixture = subprocess.check_output(
                php_fixture + ['stage-gallery'], cwd=root, text=True).strip()
            gallery_ids = re.fullmatch(r'([1-9][0-9]*):([1-9][0-9]*)', gallery_fixture)
            ensure('Disposable entitled gallery fixture created', gallery_ids is not None)
            gallery_id, media_id = gallery_ids.groups()
            code, member_records = req('/members')
            ensure('Member can view their own synthetic subscription record without payment claim',
                   code == 200 and 'Staged fixture membership' in member_records
                   and 'Disabled for access' in member_records
                   and 'not proof of a completed payment' in member_records
                   and '<dt>Recorded period</dt>' in member_records
                   and '<dt>Starts (UTC)</dt>' in member_records
                   and '<dt>Ends (UTC)</dt>' in member_records)
            code, approved_catalog = req('/members/library')
            ensure('Authorized member sees only approved gallery title',
                   code == 200 and 'Approved local fixture album' in approved_catalog
                   and f'href="/members/library/{gallery_id}"' in approved_catalog)
            member_saved_csrf = re.search(r'name="csrf" value="([a-f0-9]{64})"', approved_catalog)
            ensure('Authorized library exposes CSRF-bound favorite controls',
                   member_saved_csrf is not None and 'name="action" value="favorite"' in approved_catalog
                   and 'aria-pressed="false"' in approved_catalog)
            code, _ = req('/members/saved', {
                'csrf': 'invalid', 'action': 'favorite', 'content_id': gallery_id,
                'return': 'library'})
            ensure('Saved-content mutation rejects invalid member CSRF', code == 403)
            code, _ = req('/members/saved', {
                'csrf': member_saved_csrf.group(1), 'action': 'favorite',
                'content_id': gallery_id, 'return': 'library'})
            ensure('Authorized member favorite persists through guarded POST', code == 303)
            code, _ = req('/members/saved', {
                'csrf': member_saved_csrf.group(1), 'action': 'create_collection',
                'name': 'HTTP saved list'})
            ensure('Authorized member can create a private named collection', code == 303)
            code, saved_page = req('/members/saved')
            saved_collection = re.search(
                r'name="action" value="rename_collection"><input type="hidden" name="collection_id" value="([1-9][0-9]*)"',
                saved_page)
            ensure('Saved page reloads persisted favorite and escaped collection UI',
                   code == 200 and saved_collection is not None
                   and 'Approved local fixture album' in saved_page
                   and 'HTTP saved list' in saved_page
                   and 'Only content you are authorized to open right now is shown' in saved_page)
            code, _ = req('/members/saved', {
                'csrf': member_saved_csrf.group(1), 'action': 'add_collection',
                'collection_id': saved_collection.group(1), 'content_id': gallery_id})
            ensure('Authorized content can be persisted in the member-owned collection', code == 303)
            code, _ = req('/members/saved', {
                'csrf': member_saved_csrf.group(1), 'action': 'favorite',
                'content_id': '999999999', 'return': 'library'})
            ensure('Unavailable saved-content mutation is a uniform metadata-free 404', code == 404)
            code, approved_detail = req('/members/library/' + gallery_id)
            ensure('Authorized member can open guarded gallery detail',
                   code == 200 and 'Approved local fixture album' in approved_detail
                   and f'src="/media/{media_id}"' in approved_detail
                   and 'Protected gallery image' in approved_detail)
            code, notification_settings=req('/members/notifications')
            notification_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',notification_settings)
            ensure('Installed member notification settings are private and off by default',
                   code==200 and notification_csrf is not None
                   and 'On-site new-content notices are currently off.' in notification_settings
                   and 'name="revision" value="0"' in notification_settings
                   and 'No email, push message, provider contact or public activity feed' in notification_settings)
            code, _=req('/members/notifications',{
                'csrf':'bad','action':'save','revision':'0','new_content':'1'})
            ensure('Member notification preferences require the member CSRF token',code==403)
            code, _=req('/members/notifications',{
                'csrf':notification_csrf.group(1),'action':'save','revision':'0','new_content':'1'})
            ensure('Member can opt into private on-site notices through POST only',code==303)
            code, notification_enabled=req('/members/notifications')
            ensure('Opt-in persists without inventing historical notifications',
                   code==200 and 'name="new_content" value="1" checked' in notification_enabled
                   and 'name="revision" value="1"' in notification_enabled
                   and 'There are no unread authorized content notices.' in notification_enabled)
            code, stale_notification=req('/members/notifications',{
                'csrf':notification_csrf.group(1),'action':'save','revision':'0'})
            ensure('Stale notification form cannot overwrite a newer preference',
                   code==422 and 'Notification preferences changed; reload before saving.'
                       in stale_notification)
            notification_id=subprocess.check_output(
                php_fixture+['stage-notification'],cwd=root,text=True).strip()
            ensure('Disposable publication event returns a numeric content identifier',
                   re.fullmatch(r'[1-9][0-9]*',notification_id) is not None)
            code, notification_feed=req('/members/notifications')
            ensure('Fresh publication appears only as escaped currently authorized metadata',
                   code==200 and 'Fresh &lt;notification&gt; fixture' in notification_feed
                   and 'Fresh <notification> fixture' not in notification_feed
                   and f'href="/members/library/{notification_id}"' in notification_feed
                   and 'name="action" value="mark_read"' in notification_feed
                   and 'name="revision" value="1"' in notification_feed)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                notification_browser_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': notification_browser_cookies,
                                      'mode': 'member-notifications'}),
                    text=True, cwd=root, timeout=120, check=True)
            code, _=req('/members/notifications',{
                'csrf':notification_csrf.group(1),'action':'mark_read','revision':'1'})
            ensure('Member can mark current on-site notices read with revision protection',code==303)
            code, notification_read=req('/members/notifications')
            ensure('Read cursor persists while retaining the enabled preference',
                   code==200 and 'There are no unread authorized content notices.' in notification_read
                   and 'name="revision" value="2"' in notification_read)
            code, stale_read=req('/members/notifications',{
                'csrf':notification_csrf.group(1),'action':'mark_read','revision':'1'})
            ensure('Replayed mark-read request cannot overwrite the current cursor',
                   code==422 and 'Notification preferences changed; reload before continuing.' in stale_read)
            history_state=json.loads(subprocess.check_output(
                php_fixture+['viewing-history-state'],cwd=root,text=True))
            code, recorded_history=req('/members/history')
            recorded_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',recorded_history)
            ensure('Authorized detail is retained and rendered after reauthorization',
                   history_state=={'enabled':True,'count':1} and code==200
                   and recorded_csrf is not None and 'Approved local fixture album' in recorded_history
                   and f'href="/members/library/{gallery_id}"' in recorded_history)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                history_browser_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': history_browser_cookies,
                                      'mode': 'member-history'}),
                    text=True, cwd=root, timeout=120, check=True)
            code, cleared_history=req('/members/history',{
                'csrf':recorded_csrf.group(1),'action':'clear'})
            history_state=json.loads(subprocess.check_output(
                php_fixture+['viewing-history-state'],cwd=root,text=True))
            ensure('Clear erases rows while preserving the enabled preference',
                   code==200 and history_state=={'enabled':True,'count':0}
                   and 'Viewing history was cleared' in cleared_history)
            code, _=req('/members/library/' + gallery_id)
            history_state=json.loads(subprocess.check_output(
                php_fixture+['viewing-history-state'],cwd=root,text=True))
            ensure('A later authorized view can be retained after clear',
                   code==200 and history_state=={'enabled':True,'count':1})
            subprocess.check_output(php_fixture+['stage-library-pagination'],cwd=root)
            code, first_library_page=req('/members/library')
            older_library_link=re.search(r'href="/members/library\?before=([1-9][0-9]*)"',first_library_page)
            ensure('Member library first page scans past unauthorized rows without leaking them',
                   code==200 and older_library_link is not None
                   and 'HTTP authorized page 29' in first_library_page
                   and 'HTTP authorized page 06' in first_library_page
                   and 'HTTP authorized page 05' not in first_library_page
                   and 'HTTP unauthorized noise' not in first_library_page)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                library_browser_cookies = [
                    {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                    for handler in opener.handlers
                    if isinstance(handler, urllib.request.HTTPCookieProcessor)
                    for cookie in handler.cookiejar
                    if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
                ]
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': library_browser_cookies,
                                      'mode': 'member-library'}),
                    text=True, cwd=root, timeout=120, check=True)
            code, searched_library=req('/members/library?q=page+05&access=members')
            ensure('Authorized title search finds an older entitled item without leaking newer noise',
                   code==200 and 'HTTP authorized page 05' in searched_library
                   and 'HTTP authorized page 06' not in searched_library
                   and 'HTTP unauthorized noise' not in searched_library
                   and 'value="page 05"' in searched_library
                   and 'value="members" selected' in searched_library)
            code, hidden_title_search=req('/members/library?q=noise+259&access=members')
            ensure('Search matching only unauthorized titles returns a neutral empty result',
                   code==200 and 'No approved content matches this search and access filter'
                       in hidden_title_search
                   and 'HTTP unauthorized noise 259' not in hidden_title_search
                   and '/members/library/' not in hidden_title_search)
            code, broad_library_search=req(
                '/members/library?q=HTTP+authorized+page&access=members')
            searched_older_link=re.search(
                r'href="/members/library\?q=HTTP%20authorized%20page&amp;access=members&amp;before=([1-9][0-9]*)"',
                broad_library_search)
            ensure('Filtered library preserves search and access state in keyset continuation',
                   code==200 and searched_older_link is not None
                   and 'HTTP authorized page 29' in broad_library_search
                   and 'HTTP authorized page 06' in broad_library_search
                   and 'HTTP authorized page 05' not in broad_library_search
                   and 'HTTP unauthorized noise' not in broad_library_search)
            code, broad_library_older=req(
                '/members/library?q=HTTP+authorized+page&access=members&before='
                +searched_older_link.group(1))
            ensure('Filtered keyset continuation returns remaining authorized matches once',
                   code==200 and 'HTTP authorized page 05' in broad_library_older
                   and 'HTTP authorized page 00' in broad_library_older
                   and 'HTTP authorized page 06' not in broad_library_older
                   and 'HTTP unauthorized noise' not in broad_library_older
                   and 'Newest matching content' in broad_library_older)
            code, paid_library_filter=req('/members/library?access=paid')
            ensure('Access-type organization excludes differently entitled member galleries',
                   code==200 and 'No approved content matches this search and access filter'
                       in paid_library_filter
                   and 'HTTP authorized page' not in paid_library_filter
                   and 'HTTP unauthorized noise' not in paid_library_filter)
            code, escaped_library_search=req('/members/library?q=%3Cscript%3Ealert%281%29%3C%2Fscript%3E')
            ensure('Member title search is reflected only as escaped form state',
                   code==200 and '&lt;script&gt;alert(1)&lt;/script&gt;' in escaped_library_search
                   and '<script>alert(1)</script>' not in escaped_library_search)
            code, second_library_page=req('/members/library?before='+older_library_link.group(1))
            ensure('Member library older page returns each remaining authorized gallery once',
                   code==200 and 'HTTP authorized page 05' in second_library_page
                   and 'HTTP authorized page 00' in second_library_page
                   and 'Approved local fixture album' in second_library_page
                   and 'HTTP authorized page 06' not in second_library_page
                   and 'HTTP unauthorized noise' not in second_library_page
                   and 'Newest approved content' in second_library_page
                   and 'Older approved content' not in second_library_page)
            code, invalid_library_page=req('/members/library?before=0')
            ensure('Invalid member library cursor is a neutral client error',
                   code==422 and 'Return to the newest approved content' in invalid_library_page
                   and 'HTTP authorized page' not in invalid_library_page)
            code, array_library_page=req('/members/library?before%5B%5D=1')
            ensure('Array member library cursor is refused without private metadata',
                   code==422 and 'HTTP authorized page' not in array_library_page)
            code, array_library_search=req('/members/library?q%5B%5D=page')
            ensure('Array member library search is refused without private metadata',
                   code==422 and 'HTTP authorized page' not in array_library_search
                   and 'HTTP unauthorized noise' not in array_library_search)
            code, invalid_library_filter=req('/members/library?access=purchase')
            ensure('Unavailable Lite purchase filter fails closed without catalog metadata',
                   code==422 and 'HTTP authorized page' not in invalid_library_filter
                   and 'HTTP unauthorized noise' not in invalid_library_filter)
            subprocess.check_output(php_fixture+['clear-library-pagination'],cwd=root)
            code, content_type, cache_control, png_bytes = req_binary('/media/' + media_id)
            ensure('Protected image bytes delivered with private non-cacheable headers',
                   code == 200 and content_type.startswith('image/png')
                   and 'no-store' in cache_control
                   and png_bytes.startswith(b'\x89PNG\r\n\x1a\n'))
            replaced_id=subprocess.check_output(
                php_fixture+['replace-gallery-bytes'],cwd=root,text=True).strip()
            ensure('Disposable safe replacement targeted the protected image',replaced_id==media_id)
            code, _, _, replaced_bytes=req_binary('/media/'+media_id)
            ensure('Safe but unscanned replacement bytes are denied on every delivery',
                   code==404 and replaced_bytes==b'')
            restored_id=subprocess.check_output(
                php_fixture+['restore-gallery-bytes'],cwd=root,text=True).strip()
            code, restored_type, _, restored_bytes=req_binary('/media/'+media_id)
            ensure('Restored exact scanned bytes recover protected delivery',
                   restored_id==media_id and code==200 and restored_type.startswith('image/png')
                   and restored_bytes==png_bytes)
            lite_video_id=subprocess.check_output(php_fixture+['stage-lite-hls'],cwd=root,text=True).strip()
            ensure('Disposable Lite HLS metadata staged',re.fullmatch(r'[1-9][0-9]*',lite_video_id) is not None)
            code, lite_gallery=req('/members/library/'+gallery_id)
            ensure('Active entitled Lite member sees image but no Pro video control',
                   code==200 and f'src="/media/{media_id}"' in lite_gallery
                   and 'data-private-hls' not in lite_gallery and '/video/'+lite_video_id+'/' not in lite_gallery)
            for relative in ('master.m3u8','low/index.m3u8','low/seg-00000.ts'):
                code, _, cache, body=req_binary('/video/'+lite_video_id+'/'+relative)
                ensure('Lite HLS candidate refuses private delivery',code==404 and body==b'' and 'no-store' in cache)
            code, _, _, pending_image_bytes = req_binary('/media/'+pending_media_id)
            ensure('Even verified active members cannot retrieve unreviewed draft images',
                   code == 404 and not pending_image_bytes.startswith(b'\x89PNG'))

            subprocess.check_output(php_fixture + ['revoke-gallery', gallery_id], cwd=root)
            code, revoked_catalog = req('/members/library')
            ensure('Revoked performer consent removes gallery from member library',
                   code == 200 and 'Approved local fixture album' not in revoked_catalog)
            code, revoked_detail = req('/members/library/' + gallery_id)
            ensure('Quarantined gallery detail fails closed without revealing title',
                   code == 404 and 'Approved local fixture album' not in revoked_detail)
            code, revoked_saved = req('/members/saved')
            ensure('Revocation immediately hides saved title and ID while retaining member collection',
                   code == 200 and 'Approved local fixture album' not in revoked_saved
                   and f'/members/library/{gallery_id}' not in revoked_saved
                   and 'HTTP saved list' in revoked_saved)
            code, revoked_history=req('/members/history')
            ensure('Revoked content leaks no title, link or identifier through history',
                   code==200 and 'Approved local fixture album' not in revoked_history
                   and f'/members/library/{gallery_id}' not in revoked_history
                   and '>Recently viewed<' not in revoked_history)
            revoked_csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',revoked_history)
            code, disabled_history=req('/members/history',{
                'csrf':revoked_csrf.group(1),'action':'disable'})
            history_state=json.loads(subprocess.check_output(
                php_fixture+['viewing-history-state'],cwd=root,text=True))
            ensure('Turning history off erases retained member rows',
                   code==200 and history_state=={'enabled':False,'count':0}
                   and 'Recording is off' in disabled_history)
            code, _, _, revoked_image = req_binary('/media/' + media_id)
            ensure('Revocation also immediately denies direct private media HTTP requests',
                   code == 404 and not revoked_image.startswith(b'\x89PNG'))
            print(f'Passed {checks} real MySQL HTTP authentication checks.')
        finally:
            if server is not None:
                server.terminate()
                try:
                    server.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    server.kill()
                    server.wait(timeout=3)
            if smtp_server is not None:
                smtp_server.shutdown()
                smtp_server.server_close()
            if smtp_thread is not None:
                smtp_thread.join(timeout=2)
            if setup_started:
                subprocess.check_call(php_fixture + ['cleanup'], cwd=root)


if __name__ == '__main__':
    main()
