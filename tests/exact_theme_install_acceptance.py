"""Exact-source Professional Theme installed HTTP/Chromium evidence.

This is disposable CI evidence only. It signs the six deterministic publisher
source candidates with one ephemeral test key, installs the exact resulting
ZIPs through the real administrator HTTP route and uploads only screenshots
plus a redacted identity manifest. No package, signature or private key enters
the evidence directory.
"""

from __future__ import annotations

import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile


SOURCE = pathlib.Path(__file__).resolve().parents[1]
THEMES = (
    'cyber-afterdark',
    'midnight-luxury',
    'monochrome',
    'neon-nights',
    'pink-obsession',
    'red-velvet',
)
PUBLIC_ROUTES = (
    ('home', '/'),
    ('galleries', '/p/galleries'),
    ('videos', '/p/videos'),
    ('about', '/p/about'),
    ('updates', '/p/updates'),
    ('membership', '/p/membership'),
    ('contact', '/p/contact'),
    ('legal_safety', '/p/privacy'),
    ('signin', '/members/login'),
)
VIEWPORTS = (
    ('desktop', 1440, 1100),
    ('tablet', 820, 1180),
    ('mobile', 390, 844),
)
HASH = re.compile(r'^[a-f0-9]{64}$')
COMMIT = re.compile(r'^[a-f0-9]{40}$')
ID = re.compile(r'^[a-z][a-z0-9-]{1,63}$')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, new_url):
        return None


def sha256_bytes(value: bytes) -> str:
    return hashlib.sha256(value).hexdigest()


def sha256_file(path: pathlib.Path) -> str:
    digest = hashlib.sha256()
    with path.open('rb') as handle:
        while chunk := handle.read(1024 * 1024):
            digest.update(chunk)
    return digest.hexdigest()


def source_tree_identity(payload: pathlib.Path) -> tuple[str, list[dict[str, object]]]:
    files = []
    for path in sorted((item for item in payload.rglob('*') if item.is_file()),
                       key=lambda item: item.relative_to(payload).as_posix()):
        relative = path.relative_to(payload).as_posix()
        files.append({'path': relative, 'sha256': sha256_file(path), 'bytes': path.stat().st_size})
    encoded = json.dumps(files, ensure_ascii=False, separators=(',', ':'),
                         sort_keys=True).encode('utf-8')
    return sha256_bytes(encoded), files


def installed_generation_identity(package: pathlib.Path) -> dict[str, object]:
    with zipfile.ZipFile(package, 'r') as archive:
        names = archive.namelist()
        if names.count('package.json') != 1 or names.count('package.sig') != 1:
            raise RuntimeError('Exact theme ZIP lacks one signed identity.')
        raw = archive.read('package.json')
        signature = archive.read('package.sig')
        manifest = json.loads(raw)
    return {
        'manifest': manifest,
        'manifest_sha256': sha256_bytes(raw),
        'signature_sha256': sha256_bytes(signature),
        'generation_id': sha256_bytes(raw + b'\0' + signature),
        'zip_sha256': sha256_file(package),
        'zip_bytes': package.stat().st_size,
    }


def verify_installed_exact(root: pathlib.Path, theme_id: str, source_payload: pathlib.Path,
                           identity: dict[str, object]) -> None:
    installed = root / 'storage' / 'packages' / 'themes' / theme_id
    if not installed.is_dir() or installed.is_symlink():
        raise AssertionError(f'{theme_id} exact signed generation was not installed.')
    raw = (installed / 'package.json').read_bytes()
    signature = (installed / 'package.sig').read_bytes()
    if sha256_bytes(raw) != identity['manifest_sha256']:
        raise AssertionError(f'{theme_id} installed manifest differs from uploaded ZIP.')
    if sha256_bytes(signature) != identity['signature_sha256']:
        raise AssertionError(f'{theme_id} installed signature differs from uploaded ZIP.')
    if sha256_bytes(raw + b'\0' + signature) != identity['generation_id']:
        raise AssertionError(f'{theme_id} installed generation identity changed.')
    source_paths = sorted(item.relative_to(source_payload).as_posix()
                          for item in source_payload.rglob('*') if item.is_file())
    installed_payload = installed / 'payload'
    installed_paths = sorted(item.relative_to(installed_payload).as_posix()
                             for item in installed_payload.rglob('*') if item.is_file())
    if source_paths != installed_paths:
        raise AssertionError(f'{theme_id} installed payload inventory differs from source pack.')
    for relative in source_paths:
        if sha256_file(source_payload / relative) != sha256_file(installed_payload / relative):
            raise AssertionError(f'{theme_id} installed payload byte changed: {relative}')


def build_evidence_manifest(artifact_dir: pathlib.Path, identities: list[dict[str, object]],
                            captures: list[dict[str, object]], source_commit: str) -> dict[str, object]:
    """Validate complete capture topology and return canonical redacted evidence."""
    if COMMIT.fullmatch(source_commit) is None:
        raise ValueError('Evidence source commit must be exact lowercase Git SHA-1.')
    by_theme = {str(item.get('theme_id')): item for item in identities}
    if tuple(sorted(by_theme)) != THEMES or len(identities) != len(THEMES):
        raise ValueError('Evidence must identify each exact Professional Theme once.')
    safe_identity_keys = {
        'theme_id', 'display_name', 'version', 'publisher', 'source_manifest_sha256',
        'source_payload_tree_sha256', 'candidate_receipt_sha256', 'manifest_sha256',
        'signature_sha256', 'generation_id', 'zip_sha256', 'zip_bytes',
        'installed_via', 'signing_authority', 'rights_review_status', 'commercial_approval',
    }
    for theme_id, identity in by_theme.items():
        if set(identity) != safe_identity_keys or not ID.fullmatch(theme_id):
            raise ValueError('Theme evidence identity contains an unexpected field.')
        for key in ('source_manifest_sha256', 'source_payload_tree_sha256',
                    'candidate_receipt_sha256', 'manifest_sha256', 'signature_sha256',
                    'generation_id', 'zip_sha256'):
            if not isinstance(identity[key], str) or HASH.fullmatch(identity[key]) is None:
                raise ValueError(f'Invalid exact theme evidence digest: {theme_id}/{key}')
        if identity['publisher'] != 'adult-core-studio' or identity['version'] != '1.4.0':
            raise ValueError('Evidence package identity differs from the fixed source set.')
        if identity['installed_via'] != 'authenticated-admin-http-multipart':
            raise ValueError('Exact package must be installed through real administrator HTTP.')
        if identity['signing_authority'] != 'ci-ephemeral-test-only':
            raise ValueError('Synthetic signing boundary is not explicit.')
        if identity['rights_review_status'] != 'publisher_review_required' \
                or identity['commercial_approval'] is not False:
            raise ValueError('Evidence cannot upgrade publisher rights declarations.')
        if not isinstance(identity['zip_bytes'], int) or identity['zip_bytes'] < 1:
            raise ValueError('Invalid exact theme ZIP byte count.')

    expected = set()
    for theme_id in THEMES:
        for page, _ in PUBLIC_ROUTES:
            for viewport, width, height in VIEWPORTS:
                state = ('core-protected-no-theme-art' if page == 'signin'
                         else 'public-backgrounds-without-creator-cutout')
                expected.add((theme_id, page, viewport, width, height, state))
        for viewport, width, height in VIEWPORTS:
            expected.add((theme_id, 'design_studio', viewport, width, height,
                          'authenticated-preview-only-demo-cutouts'))

    actual = set()
    files = set()
    canonical_captures = []
    route_by_page = dict(PUBLIC_ROUTES)
    for capture in captures:
        required = {'theme_id', 'route', 'page', 'viewport', 'width', 'height',
                    'creator_cutout_state', 'screenshot', 'screenshot_sha256',
                    'screenshot_bytes', 'generation_id'}
        if set(capture) != required:
            raise ValueError('Screenshot evidence contains an unexpected field.')
        theme_id = str(capture['theme_id'])
        page = str(capture['page'])
        if theme_id not in by_theme:
            raise ValueError('Screenshot evidence references an unknown theme.')
        expected_route = (f'/admin/design/theme-slots?theme={theme_id}'
                          '&page=home&onboarding=creator-images&preview_cutouts=with'
                          if page == 'design_studio' else route_by_page.get(page))
        if expected_route is None or capture['route'] != expected_route:
            raise ValueError('Screenshot evidence route differs from its page identity.')
        key = (theme_id, str(capture['page']), str(capture['viewport']),
               capture['width'], capture['height'], str(capture['creator_cutout_state']))
        if key in actual:
            raise ValueError('Duplicate installed theme screenshot evidence.')
        actual.add(key)
        filename = str(capture['screenshot'])
        if pathlib.PurePath(filename).name != filename or not filename.endswith('.png'):
            raise ValueError('Screenshot evidence path is unsafe.')
        if filename in files:
            raise ValueError('Screenshot evidence filename is duplicated.')
        files.add(filename)
        path = artifact_dir / filename
        if not path.is_file() or path.is_symlink():
            raise ValueError('Screenshot evidence file is missing or unsafe.')
        if not isinstance(capture['screenshot_sha256'], str) \
                or HASH.fullmatch(capture['screenshot_sha256']) is None \
                or not isinstance(capture['screenshot_bytes'], int) \
                or capture['screenshot_bytes'] < 1:
            raise ValueError('Screenshot evidence digest or byte count is invalid.')
        if sha256_file(path) != capture['screenshot_sha256'] \
                or path.stat().st_size != capture['screenshot_bytes']:
            raise ValueError('Screenshot evidence bytes differ from the browser receipt.')
        if capture['generation_id'] != by_theme[theme_id]['generation_id']:
            raise ValueError('Screenshot is not bound to its installed signed generation.')
        canonical_captures.append(dict(capture))
    if actual != expected:
        missing = sorted(expected - actual)
        extra = sorted(actual - expected)
        raise ValueError(f'Incomplete exact theme screenshot matrix; missing={missing[:2]}, extra={extra[:2]}')
    actual_pngs = {path.name for path in artifact_dir.glob('*.png') if path.is_file()}
    if actual_pngs != files:
        raise ValueError('Evidence directory PNG inventory is not exactly represented.')
    forbidden = [path.name for path in artifact_dir.iterdir()
                 if path.suffix.lower() in {'.zip', '.pem', '.key', '.sig'}]
    if forbidden:
        raise ValueError('Package, signature or key material cannot enter browser evidence.')

    return {
        'schema': 'adult-core-exact-theme-installed-evidence-v1',
        'source_commit': source_commit,
        'environment': {
            'hosting': 'github-actions-disposable-loopback',
            'database': 'disposable-mysql-8',
            'http': 'php-built-in-server',
            'browser': 'hosted-headless-chromium',
            'publisher_signature': 'ci-ephemeral-test-only',
        },
        'claims': {
            'exact_source_payload_installed': True,
            'package_archives_uploaded': False,
            'private_keys_uploaded': False,
            'production_publisher_signed': False,
            'rights_approved': False,
            'real_cpanel_verified': False,
            'real_vps_verified': False,
            'commercially_complete': False,
            'commercial_gates_closed': 0,
        },
        'themes': sorted((dict(item) for item in identities), key=lambda item: item['theme_id']),
        'captures': sorted(canonical_captures,
                           key=lambda item: (item['theme_id'], item['page'], item['viewport'])),
    }


def request(opener, origin: str, path: str, data: dict[str, str] | None = None,
            timeout: int = 30) -> tuple[int, str]:
    payload = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        response = opener.open(origin + path, data=payload, timeout=timeout)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.status, response.read().decode('utf-8', errors='replace')


def upload_package(opener, origin: str, csrf: str, package: pathlib.Path) -> tuple[int, str]:
    boundary = 'ACExactTheme' + os.urandom(16).hex()
    head = (f'--{boundary}\r\nContent-Disposition: form-data; name="csrf"\r\n\r\n{csrf}\r\n'
            f'--{boundary}\r\nContent-Disposition: form-data; name="action"\r\n\r\ninstall\r\n'
            f'--{boundary}\r\nContent-Disposition: form-data; name="package"; '
            f'filename="{package.name}"\r\nContent-Type: application/zip\r\n\r\n').encode()
    body = head + package.read_bytes() + f'\r\n--{boundary}--\r\n'.encode()
    req = urllib.request.Request(origin + '/admin/packages', data=body,
                                 headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
    try:
        response = opener.open(req, timeout=60)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.status, response.read().decode('utf-8', errors='replace')


def build_exact_package(root: pathlib.Path, delivery: pathlib.Path, theme_id: str,
                        private_key: pathlib.Path, trust_dir: pathlib.Path) -> tuple[pathlib.Path, dict[str, object]]:
    source = root / 'themes' / theme_id
    output = delivery / theme_id
    output.mkdir(mode=0o700)
    candidate = output / 'candidate'
    signature = output / 'package.sig'
    package = output / f'{theme_id}-1.4.0-ci-ephemeral.zip'
    commands = (
        ['php', 'scripts/build-signed-package.php', 'candidate',
         str(source / 'manifest.json'), str(source / 'payload'), str(candidate)],
        ['php', 'scripts/build-signed-package.php', 'sign',
         str(candidate), str(private_key), str(signature)],
        ['php', 'scripts/build-signed-package.php', 'assemble',
         str(candidate), str(signature), str(trust_dir), str(package)],
    )
    for command in commands:
        subprocess.run(command, cwd=root, timeout=180, check=True, capture_output=True)
    identity = installed_generation_identity(package)
    source_manifest = json.loads((source / 'manifest.json').read_text(encoding='utf-8'))
    manifest = identity['manifest']
    if not isinstance(manifest, dict) or any(manifest.get(key) != source_manifest.get(key)
                                              for key in source_manifest):
        raise AssertionError(f'{theme_id} candidate metadata differs from its source manifest.')
    payload_tree, _ = source_tree_identity(source / 'payload')
    return package, {
        'theme_id': theme_id,
        'display_name': str(manifest['name']),
        'version': str(manifest['version']),
        'publisher': str(manifest['publisher']),
        'source_manifest_sha256': sha256_file(source / 'manifest.json'),
        'source_payload_tree_sha256': payload_tree,
        'candidate_receipt_sha256': sha256_file(candidate / 'candidate.json'),
        'manifest_sha256': identity['manifest_sha256'],
        'signature_sha256': identity['signature_sha256'],
        'generation_id': identity['generation_id'],
        'zip_sha256': identity['zip_sha256'],
        'zip_bytes': identity['zip_bytes'],
        'installed_via': 'authenticated-admin-http-multipart',
        'signing_authority': 'ci-ephemeral-test-only',
        'rights_review_status': 'publisher_review_required',
        'commercial_approval': False,
    }


def fixture_page_id(root: pathlib.Path, slug: str) -> str:
    if ID.fullmatch(slug) is None:
        raise ValueError('Unsafe disposable page slug.')
    script = (
        '$h=getenv("AC_TEST_DB_HOST")?:"127.0.0.1";'
        '$p=(int)(getenv("AC_TEST_DB_PORT")?:3306);'
        '$n=getenv("AC_TEST_DB_NAME");$u=getenv("AC_TEST_DB_USER");'
        '$w=getenv("AC_TEST_DB_PASSWORD");'
        '$d=new PDO("mysql:host={$h};port={$p};dbname={$n};charset=utf8mb4",$u,$w);'
        '$q=$d->prepare("SELECT id FROM ac_pages WHERE slug=? LIMIT 1");'
        '$q->execute([$argv[1]]);$id=$q->fetchColumn();'
        'if(!(is_int($id)&&$id>0)'
        '&&!((is_string($id)&&preg_match("/^[1-9][0-9]*$/D",$id)===1)))'
        '{fwrite(STDERR,"Missing disposable page.\\n");exit(2);}echo $id;'
    )
    result = subprocess.check_output(['php', '-r', script, slug], cwd=root, text=True,
                                     timeout=20).strip()
    if re.fullmatch(r'[1-9][0-9]*', result) is None:
        raise RuntimeError('Disposable page ID lookup returned invalid output.')
    return result


def publish_pages(opener, origin: str, csrf: str, root: pathlib.Path) -> None:
    home_id = fixture_page_id(root, 'home')
    code, form = request(opener, origin, '/admin/page?id=' + home_id)
    revision = re.search(r'name="revision" value="([1-9][0-9]*)"', form)
    if code != 200 or revision is None:
        raise AssertionError('Exact-theme acceptance could not bind the homepage revision.')
    code, _ = request(opener, origin, '/admin/page?id=' + home_id, {
        'csrf': csrf, 'revision': revision.group(1), 'slug': 'home',
        'title': 'Exact theme acceptance home',
        'body': 'Disposable exact-source installed theme evidence.',
        'status': 'published', 'show_in_menu': '1', 'nav_position': '1',
    })
    if code != 303:
        raise AssertionError('Exact-theme acceptance could not publish home.')
    pages = (
        ('galleries', 'Galleries'), ('videos', 'Videos'), ('about', 'About'),
        ('updates', 'Updates'), ('membership', 'Membership'), ('contact', 'Contact'),
        ('privacy', 'Privacy'),
    )
    for position, (slug, title) in enumerate(pages, 2):
        code, _ = request(opener, origin, '/admin/page', {
            'csrf': csrf, 'slug': slug, 'title': title,
            'body': f'Exact installed {title.lower()} theme evidence.',
            'status': 'published', 'show_in_menu': '1', 'nav_position': str(position),
        })
        if code != 303:
            raise AssertionError(f'Exact-theme acceptance could not publish {slug}.')


def browser_cookies(opener) -> list[dict[str, str]]:
    return [
        {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
        for handler in opener.handlers
        if isinstance(handler, urllib.request.HTTPCookieProcessor)
        for cookie in handler.cookiejar
        if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
    ]


def apply_additive_schema(opener, origin: str) -> None:
    code, setup = request(opener, origin, '/admin/setup')
    token = re.search(r'name="csrf" value="([a-f0-9]{64})"', setup)
    if code != 200 or token is None or 'Apply additive migrations' not in setup:
        raise AssertionError('Exact-theme acceptance could not inspect installation upgrades.')
    code, _ = request(opener, origin, '/admin/setup', {'csrf': token.group(1)})
    if code != 303:
        raise AssertionError('Exact-theme acceptance could not apply installation upgrades.')


def main() -> None:
    if os.environ.get('AC_TEST_DB_CONFIRM') != 'YES_THIS_IS_A_DISPOSABLE_DATABASE':
        raise SystemExit('Refusing exact theme acceptance without disposable DB confirmation.')
    artifact_value = os.environ.get('AC_THEME_EVIDENCE_DIR', '')
    chromium = os.environ.get('CHROMIUM_BIN', '')
    if not artifact_value or not chromium:
        raise SystemExit('Exact theme acceptance requires evidence directory and Chromium.')
    artifact_dir = pathlib.Path(artifact_value).resolve()
    if artifact_dir.exists() and any(artifact_dir.iterdir()):
        raise SystemExit('Exact theme evidence directory must start empty.')
    artifact_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
    source_commit = subprocess.check_output(
        ['git', 'rev-parse', 'HEAD'], cwd=SOURCE, text=True, timeout=10).strip()
    if COMMIT.fullmatch(source_commit) is None:
        raise RuntimeError('Could not identify exact source commit.')

    with tempfile.TemporaryDirectory(prefix='adult-core-exact-theme-http-') as temporary:
        root = pathlib.Path(temporary) / 'Adult_Core'
        shutil.copytree(SOURCE, root)
        server = None
        setup = False
        try:
            subprocess.run(['php', 'tests/mysql_http_fixture.php', 'setup'], cwd=root,
                           timeout=180, check=True, capture_output=True)
            setup = True
            with socket.socket() as sock:
                sock.bind(('127.0.0.1', 0))
                port = sock.getsockname()[1]
            origin = f'http://127.0.0.1:{port}'
            server = subprocess.Popen(
                ['php', '-d', 'upload_max_filesize=8M', '-d', 'post_max_size=10M',
                 '-S', f'127.0.0.1:{port}', '-t', 'public', 'public/router.php'],
                cwd=root, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            opener = urllib.request.build_opener(
                NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            for _ in range(100):
                try:
                    code, login = request(opener, origin, '/admin/login')
                    if code == 200:
                        break
                except OSError:
                    pass
                time.sleep(0.1)
            else:
                raise RuntimeError('Disposable exact-theme HTTP server failed to start.')
            token = re.search(r'name="csrf" value="([a-f0-9]{64})"', login)
            if token is None:
                raise AssertionError('Exact-theme login CSRF is missing.')
            code, _ = request(opener, origin, '/admin/login', {
                'csrf': token.group(1), 'email': 'owner@example.test',
                'password': 'strong-example-admin-password',
            })
            if code != 303:
                raise AssertionError('Exact-theme administrator login failed.')
            apply_additive_schema(opener, origin)
            code, package_page = request(opener, origin, '/admin/packages')
            csrf_match = re.search(r'name="csrf" value="([a-f0-9]{64})"', package_page)
            if code != 200 or csrf_match is None:
                raise AssertionError('Exact-theme package manager session failed.')
            csrf = csrf_match.group(1)
            publish_pages(opener, origin, csrf, root)

            delivery = pathlib.Path(temporary) / 'private-delivery'
            delivery.mkdir(mode=0o700)
            key = delivery / 'ephemeral-private.pem'
            subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA',
                            '-pkeyopt', 'rsa_keygen_bits:2048', '-out', str(key)],
                           timeout=30, check=True, capture_output=True)
            key.chmod(0o600)
            public = subprocess.check_output(
                ['openssl', 'pkey', '-in', str(key), '-pubout'], timeout=20)
            trust = root / 'config' / 'trusted-publishers'
            trust.mkdir(mode=0o700, exist_ok=True)
            anchor = trust / 'adult-core-studio.pem'
            anchor.write_bytes(public)
            anchor.chmod(0o600)

            identities = []
            captures = []
            for theme_id in THEMES:
                package, identity = build_exact_package(root, delivery, theme_id, key, trust)
                code, body = upload_package(opener, origin, csrf, package)
                if code != 303:
                    raise AssertionError(
                        f'{theme_id} exact source package HTTP install failed: {code} {body[:300]!r}')
                verify_installed_exact(root, theme_id, root / 'themes' / theme_id / 'payload', identity)
                code, _ = request(opener, origin, '/admin/packages', {
                    'csrf': csrf, 'type': 'theme', 'id': theme_id, 'action': 'enable',
                })
                if code != 303:
                    raise AssertionError(f'{theme_id} exact installed generation could not activate.')
                code, home = request(opener, origin, '/')
                if code != 200 or f'theme-package-{theme_id}' not in home \
                        or 'demo-creator-cutout' in home:
                    raise AssertionError(f'{theme_id} exact installed public renderer mismatch.')
                result = subprocess.run(
                    ['node', str(root / 'tests/exact_theme_install_browser.mjs')],
                    input=json.dumps({
                        'origin': origin, 'theme': theme_id,
                        'version': identity['version'], 'generationId': identity['generation_id'],
                        'artifactDir': str(artifact_dir), 'cookies': browser_cookies(opener),
                        'routes': [{'page': page, 'path': path} for page, path in PUBLIC_ROUTES],
                        'viewports': [{'name': name, 'width': width, 'height': height}
                                      for name, width, height in VIEWPORTS],
                    }),
                    cwd=root, text=True, capture_output=True, timeout=300, check=True)
                receipt = json.loads(result.stdout)
                if not isinstance(receipt, dict) or receipt.get('checks', 0) < 1 \
                        or not isinstance(receipt.get('captures'), list):
                    raise AssertionError(f'{theme_id} browser receipt is invalid.')
                captures.extend(receipt['captures'])
                identities.append(identity)

            manifest = build_evidence_manifest(artifact_dir, identities, captures, source_commit)
            target = artifact_dir / 'adult-core-exact-theme-installed-evidence.json'
            target.write_text(json.dumps(manifest, ensure_ascii=False, indent=2,
                                         sort_keys=True) + '\n', encoding='utf-8')
            print(f'Exact source Professional Theme installed acceptance: '
                  f'{len(identities)} themes, {len(captures)} screenshots.')
        finally:
            if server is not None:
                server.terminate()
                try:
                    server.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    server.kill()
                    server.wait(timeout=5)
            if setup:
                subprocess.run(['php', 'tests/mysql_http_fixture.php', 'cleanup'], cwd=root,
                               timeout=120, check=True, capture_output=True)


if __name__ == '__main__':
    main()
