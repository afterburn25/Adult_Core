"""Synthetic signed data-only package acceptance through real admin HTTP routes.

Invoked from mysql_http_auth.py against its temporary installation only.
No persistent publisher keys, real issuer calls, executable code or customer data.
"""
import base64
import hashlib
import json
import pathlib
import re
import secrets
import subprocess
import tempfile
import urllib.error
import urllib.request
import zipfile


def exercise_packages(root, port, opener, req, ensure):
    root = pathlib.Path(root)
    store = root / 'storage/packages'
    installed = store / 'modules/http-acceptance'
    prior = store / '.previous-modules-http-acceptance'
    registry = store / 'registry.json'
    anchor = root / 'config/trusted-publishers/http-fixture-publisher.pem'
    ensure('Package fixture starts with no matching package or trust anchor',
           not installed.exists() and not prior.exists() and not anchor.exists())
    anchor.parent.mkdir(mode=0o700, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='ac-http-package-signing-') as tmp:
        directory = pathlib.Path(tmp)
        key = directory / 'private.pem'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA',
                        '-pkeyopt', 'rsa_keygen_bits:2048', '-out', str(key)],
                       check=True, capture_output=True, timeout=15)
        key.chmod(0o600)
        public = subprocess.check_output(['openssl', 'pkey', '-in', str(key), '-pubout'], timeout=10)
        anchor.write_bytes(public)
        anchor.chmod(0o600)

        def build(version, payload, editions=None):
            manifest = {
                'id': 'http-acceptance', 'name': 'HTTP package fixture',
                'type': 'module', 'publisher': 'http-fixture-publisher',
                'version': version, 'minimum_core_version': '0.1.0',
                'editions': editions or ['lite', 'pro'],
                'required_capabilities': ['fileinfo'], 'dependencies': [],
                'files': [{'path': 'readme.txt', 'sha256': hashlib.sha256(payload).hexdigest()}],
            }
            raw = json.dumps(manifest, separators=(',', ':')).encode()
            signature = subprocess.run(['openssl', 'dgst', '-sha256', '-sign', str(key)],
                                       input=raw, capture_output=True, check=True, timeout=10).stdout
            path = directory / (version + '-' + secrets.token_hex(4) + '.zip')
            with zipfile.ZipFile(path, 'w', compression=zipfile.ZIP_STORED) as archive:
                archive.writestr('package.json', raw)
                archive.writestr('package.sig', base64.b64encode(signature))
                archive.writestr('payload/readme.txt', payload)
            return path.read_bytes()

        base = build('1.0.0', b'original fixture')
        update = build('1.1.0', b'replacement fixture')
        other = build('1.1.0', b'different signed bytes')
        pro = build('1.2.0', b'pro only', ['pro'])

        def upload(fields, content, browser=opener):
            boundary = 'ACFixture' + secrets.token_hex(16)
            parts = []
            for name, value in fields.items():
                parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"'
                              f'\r\n\r\n{value}\r\n').encode())
            parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="package"; '
                          'filename="fixture.zip"\r\nContent-Type: application/zip\r\n\r\n').encode()
                         + content + b'\r\n')
            parts.append(f'--{boundary}--\r\n'.encode())
            request = urllib.request.Request(f'http://127.0.0.1:{port}/admin/packages',
                       data=b''.join(parts), headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
            try:
                response = browser.open(request, timeout=12)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, response.read().decode('utf-8', errors='replace')

        code, page = req('/admin/packages')
        token = re.search(r'name="csrf" value="([a-f0-9]{64})"', page)
        ensure('Authenticated package manager has CSRF', code == 200 and token is not None)
        csrf = token.group(1)
        # No cookie jar and no redirect following for an anonymous upload.
        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, request, fp, code, msg, headers, new_url):
                return None
        anonymous = urllib.request.build_opener(NoRedirect())
        code, _ = upload({'csrf': csrf, 'action': 'install'}, base, anonymous)
        ensure('Anonymous signed upload refused without writing package', code in (302, 303, 401, 403) and not installed.exists())
        code, _ = upload({'csrf': 'wrong', 'action': 'install'}, base)
        ensure('Bad upload CSRF refused without writing package', code == 403 and not installed.exists())
        code, _ = upload({'csrf': csrf, 'action': 'install'}, base)
        ensure('Signed package installs via real multipart POST', code == 303 and (installed / 'payload/readme.txt').read_bytes() == b'original fixture')
        original = registry.read_bytes()
        ensure('Fresh package disabled', json.loads(original)['modules']['http-acceptance']['enabled'] is False)
        code, _ = upload({'csrf': csrf, 'action': 'preview_update'}, pro)
        ensure('Pro-only update preview denied on Lite', code == 422 and registry.read_bytes() == original)
        code, preview = upload({'csrf': csrf, 'action': 'preview_update'}, update)
        ensure('Preview uses actual uploaded ZIP without mutation', code == 200 and 'Nothing was installed or changed.' in preview
               and registry.read_bytes() == original and not prior.exists())
        expected = {}
        for field in ['id', 'type', 'publisher', 'current_version', 'proposed_version', 'archive_sha256']:
            match = re.search(r'name="' + field + r'" value="([^"]+)"', preview)
            ensure('Preview exposes exact confirmation field ' + field, match is not None)
            expected[field] = match.group(1)
        ensure('Preview binds archive and versions', expected == {
            'id': 'http-acceptance', 'type': 'module', 'publisher': 'http-fixture-publisher',
            'current_version': '1.0.0', 'proposed_version': '1.1.0',
            'archive_sha256': hashlib.sha256(update).hexdigest()})
        apply = dict(expected, csrf=csrf, action='apply_update')
        code, _ = upload(apply, update)
        ensure('Missing confirmation refuses update', code == 422 and registry.read_bytes() == original)
        apply['confirm_change'] = '1'
        code, _ = upload(dict(apply, csrf='wrong'), update)
        ensure('Apply requires valid CSRF', code == 403 and registry.read_bytes() == original)
        code, _ = upload(apply, other)
        ensure('Different valid signed ZIP rejected', code == 422 and registry.read_bytes() == original and not prior.exists())
        code, _ = upload(apply, update)
        ensure('Confirmed exact ZIP actually replaces package', code == 303
               and (installed / 'payload/readme.txt').read_bytes() == b'replacement fixture'
               and (prior / 'payload/readme.txt').read_bytes() == b'original fixture')
        updated = registry.read_bytes()
        state = json.loads(updated)['modules']['http-acceptance']
        ensure('Registry new version stays disabled', state['version'] == '1.1.0' and state['enabled'] is False)
        code, _ = upload(apply, update)
        ensure('Replayed update refuses mutation', code == 422 and registry.read_bytes() == updated)
        code, page = req('/admin/packages')
        ensure('Rollback shown for retained previous version', code == 200
               and 'name="action" value="rollback_update"' in page
               and 'name="previous_version" value="1.0.0"' in page)
        rollback = {'csrf': csrf, 'action': 'rollback_update', 'type': 'module',
                    'id': 'http-acceptance', 'current_version': '1.1.0', 'previous_version': '1.0.0'}
        code, _ = req('/admin/packages', rollback)
        ensure('Rollback requires confirmation', code == 422 and registry.read_bytes() == updated)
        rollback['confirm_change'] = '1'
        code, _ = req('/admin/packages', dict(rollback, current_version='1.9.0'))
        ensure('Stale rollback refuses mutation', code == 422 and registry.read_bytes() == updated)
        code, _ = req('/admin/packages', dict(rollback, csrf='bad'))
        ensure('Rollback requires CSRF', code == 403 and registry.read_bytes() == updated)
        code, _ = req('/admin/packages', rollback)
        ensure('Confirmed rollback restores original bytes and registry', code == 303
               and registry.read_bytes() == original and not prior.exists()
               and (installed / 'payload/readme.txt').read_bytes() == b'original fixture')
        code, _ = req('/admin/packages', rollback)
        ensure('Replayed rollback cannot mutate package', code == 422 and registry.read_bytes() == original)
        code, _, = req('/storage/packages/modules/http-acceptance/payload/readme.txt')
        ensure('Private package payload never served by public router', code in (403, 404))
