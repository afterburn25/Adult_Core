"""Exact-source Professional Theme installed HTTP/Chromium evidence.

This is disposable CI evidence only. It signs the six deterministic publisher
source candidates with one ephemeral test key, installs the exact resulting
ZIPs through the real administrator HTTP route and uploads only screenshots
plus a redacted identity manifest. No package, signature or private key enters
the evidence directory.
"""

from __future__ import annotations

import hashlib
import html
import http.cookiejar
import json
import os
import pathlib
import re
import shutil
import socket
import struct
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile
import zlib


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
CREATOR_LIFECYCLE_VIEWPORTS = tuple(
    viewport for viewport in VIEWPORTS if viewport[0] in ('desktop', 'mobile')
)
SOURCE_VERSION = '1.7.0'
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
        if identity['publisher'] != 'adult-core-studio' or identity['version'] != SOURCE_VERSION:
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
        for viewport, width, height in CREATOR_LIFECYCLE_VIEWPORTS:
            for state in ('public-creator-cutout-present',
                          'public-creator-cutout-removed',
                          'public-creator-cutout-replacement'):
                expected.add((theme_id, 'home', viewport, width, height, state))

    actual = set()
    files = set()
    canonical_captures = []
    route_by_page = dict(PUBLIC_ROUTES)
    for capture in captures:
        required = {'theme_id', 'route', 'page', 'viewport', 'width', 'height',
                    'creator_cutout_state', 'screenshot', 'screenshot_sha256',
                    'screenshot_bytes', 'generation_id', 'creator_asset_sha256'}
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
        creator_digest = capture['creator_asset_sha256']
        if capture['creator_cutout_state'] in {
                'public-creator-cutout-present', 'public-creator-cutout-replacement'}:
            if not isinstance(creator_digest, str) or HASH.fullmatch(creator_digest) is None:
                raise ValueError('Assigned creator evidence lacks its exact asset digest.')
        elif creator_digest is not None:
            raise ValueError('Non-assigned creator evidence cannot claim a creator asset digest.')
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
                           key=lambda item: (item['theme_id'], item['page'], item['viewport'],
                                             item['creator_cutout_state'], item['screenshot'])),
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


def request_bytes(opener, origin: str, path: str,
                  timeout: int = 30) -> tuple[int, dict[str, str], bytes]:
    try:
        response = opener.open(origin + path, timeout=timeout)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.status, dict(response.headers.items()), response.read()


def response_alert(body: str) -> str:
    match = re.search(r'<p role="alert"[^>]*>(.*?)</p>', body, re.S | re.I)
    if match is None:
        return 'no bounded alert returned'
    text = re.sub(r'<[^>]+>', ' ', match.group(1))
    return ' '.join(html.unescape(text).split())[:500]


def selected_form_value(card: str, name: str) -> str | None:
    escaped = re.escape(name)
    select = re.search(r'<select[^>]*name="' + escaped + r'"[^>]*>(.*?)</select>',
                       card, re.S)
    if select is not None:
        selected = re.search(r'<option value="([^"]*)"[^>]* selected>', select.group(1))
        return html.unescape(selected.group(1)) if selected is not None else None
    field = re.search(r'<input[^>]*name="' + escaped + r'"[^>]*value="([^"]*)"', card)
    return html.unescape(field.group(1)) if field is not None else None


def studio_creator_facts(code: int, body: str,
                         background_fields: dict[str, str]) -> dict[str, object]:
    revision = re.search(r'name="revision" value="([1-9][0-9]*)"', body)
    published = re.search(r'Published customization revision ([1-9][0-9]*)\.', body)
    creator_card = re.search(
        r'<article[^>]*data-slot-role="hero_cutout_primary"[^>]*'
        r'data-slot-index="0"[^>]*>.*?</article>', body, re.S)
    background_card = re.search(
        r'<article[^>]*data-slot-role="hero_background"[^>]*'
        r'data-slot-index="0"[^>]*>.*?</article>', body, re.S)
    creator_html = creator_card.group(0) if creator_card is not None else ''
    background_html = background_card.group(0) if background_card is not None else ''
    return {
        'http_code': code,
        'revision': int(revision.group(1)) if revision is not None else None,
        'published_revision': int(published.group(1)) if published is not None else None,
        'creator_role_index_present': creator_card is not None,
        'source_kind': selected_form_value(
            creator_html, 'slots[hero_cutout_primary][0][source_kind]'),
        'design_asset': selected_form_value(
            creator_html, 'slots[hero_cutout_primary][0][design_asset]'),
        'background_role_index_present': background_card is not None,
        'background_fields': {
            name: selected_form_value(background_html, name)
            for name in sorted(background_fields)
        },
    }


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


def fixture_cutout_png(first: tuple[int, int, int],
                       second: tuple[int, int, int]) -> bytes:
    """Build a non-explicit, visibly transparent RGBA acceptance cutout."""
    width, height = 180, 300
    rows = []
    for y in range(height):
        row = bytearray([0])
        for x in range(width):
            blend = (x + y) / (width + height - 2)
            rgb = tuple(round(first[channel] * (1 - blend) + second[channel] * blend)
                        for channel in range(3))
            nx = (x - (width - 1) / 2) / (width * .36)
            ny = (y - (height - 1) / 2) / (height * .47)
            alpha = 245 if nx * nx + ny * ny <= 1 else 0
            row.extend((*rgb, alpha))
        rows.append(bytes(row))

    def chunk(name: bytes, data: bytes) -> bytes:
        return (struct.pack('>I', len(data)) + name + data
                + struct.pack('>I', zlib.crc32(name + data) & 0xffffffff))

    header = struct.pack('>IIBBBBB', width, height, 8, 6, 0, 0, 0)
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', header)
            + chunk(b'IDAT', zlib.compress(b''.join(rows), 9)) + chunk(b'IEND', b''))


def upload_creator_cutout(opener, origin: str, csrf: str, theme_id: str,
                           image: bytes, label: str) -> str:
    boundary = 'ACExactCutout' + os.urandom(16).hex()
    fields = {
        'csrf': csrf,
        'theme_id': theme_id,
        'slot_role': 'hero_cutout_primary',
        'slot_index': '0',
        'public_use_confirm': '1',
    }
    parts = []
    for name, value in fields.items():
        parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"'
                      f'\r\n\r\n{value}\r\n').encode())
    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="creator_cutout"; '
                  f'filename="{label}.png"\r\nContent-Type: image/png\r\n\r\n').encode()
                 + image + b'\r\n')
    parts.append(f'--{boundary}--\r\n'.encode())
    req = urllib.request.Request(
        origin + '/admin/design/theme-slots/upload', data=b''.join(parts),
        headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
    try:
        response = opener.open(req, timeout=30)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        code = response.status
        location = response.headers.get('Location', '')
        body = response.read().decode('utf-8', errors='replace')
    match = re.search(r'(?:[?&])uploaded_asset=([1-9][0-9]*)(?:&|$)', location)
    if code != 303 or match is None:
        raise AssertionError(
            f'{theme_id} {label} creator upload failed: {code} {location!r} {body[:200]!r}')
    return match.group(1)


def creator_slot_fields(source_kind: str, asset_id: str | None = None) -> dict[str, str]:
    prefix = 'slots[hero_cutout_primary][0]'
    fields = {prefix + '[source_kind]': source_kind}
    if source_kind == 'none':
        return fields
    if source_kind != 'design' or asset_id is None or re.fullmatch(r'[1-9][0-9]*', asset_id) is None:
        raise ValueError('Creator lifecycle assignment requires one design asset.')
    fields[prefix + '[design_asset]'] = asset_id
    for breakpoint in ('desktop', 'tablet', 'mobile'):
        fields.update({
            prefix + f'[{breakpoint}_x]': '0',
            prefix + f'[{breakpoint}_y]': '0',
            prefix + f'[{breakpoint}_scale]': '100',
            prefix + f'[{breakpoint}_layer]': '2',
            prefix + f'[{breakpoint}_alignment]': 'center',
            prefix + f'[{breakpoint}_visible]': '1',
        })
    fields.update({
        prefix + '[opacity]': '100',
        prefix + '[brightness]': '100',
        prefix + '[contrast]': '100',
        prefix + '[shadow]': 'soft',
        prefix + '[glow]': 'none',
        prefix + '[outline]': 'none',
        prefix + '[soft_fade]': 'none',
    })
    return fields


def background_slot_contract(root: pathlib.Path, theme_id: str) \
        -> tuple[dict[str, str], dict[str, object]]:
    path = root / 'storage' / 'packages' / 'themes' / theme_id / 'payload' / 'theme.json'
    blueprint = json.loads(path.read_text(encoding='utf-8'))
    slots = blueprint.get('slots') if isinstance(blueprint, dict) else None
    matches = [slot for slot in slots if isinstance(slot, dict)
               and slot.get('role') == 'hero_background'] if isinstance(slots, list) else []
    if len(matches) != 1:
        raise AssertionError(f'{theme_id} installed blueprint lacks one hero background.')
    slot = matches[0]
    asset = slot.get('asset')
    layer = slot.get('layer')
    responsive = slot.get('responsive')
    effects = slot.get('effects')
    if slot.get('type') != 'background' or not isinstance(asset, dict) \
            or not isinstance(asset.get('path'), str) \
            or asset.get('demo') is not False or asset.get('public_default') is not True \
            or not isinstance(layer, dict) or isinstance(layer.get('z_index'), bool) \
            or not isinstance(layer.get('z_index'), int) or not isinstance(responsive, dict) \
            or not isinstance(effects, dict):
        raise AssertionError(f'{theme_id} installed hero background contract is invalid.')
    prefix = 'slots[hero_background][0]'
    fields = {
        prefix + '[source_kind]': 'package',
        prefix + '[package_asset]': asset['path'],
    }
    geometry = {}
    for breakpoint in ('desktop', 'tablet', 'mobile'):
        transform = responsive.get(breakpoint)
        if not isinstance(transform, dict) or any(
                isinstance(transform.get(key), bool) or not isinstance(transform.get(key), int)
                for key in ('x', 'y', 'scale')) \
                or transform.get('alignment') not in ('start', 'center', 'end') \
                or not isinstance(transform.get('visible'), bool):
            raise AssertionError(
                f'{theme_id} installed hero background {breakpoint} geometry is invalid.')
        geometry[breakpoint] = {
            'x': transform['x'], 'y': transform['y'], 'scale': transform['scale'],
            'layer': layer['z_index'], 'alignment': transform['alignment'],
            'visible': transform['visible'],
        }
        fields.update({
            prefix + f'[{breakpoint}_x]': str(transform['x']),
            prefix + f'[{breakpoint}_y]': str(transform['y']),
            prefix + f'[{breakpoint}_scale]': str(transform['scale']),
            prefix + f'[{breakpoint}_layer]': str(layer['z_index']),
            prefix + f'[{breakpoint}_alignment]': transform['alignment'],
            prefix + f'[{breakpoint}_visible]': '1' if transform['visible'] else '0',
        })
    effect_contract = {
        'opacity': effects.get('opacity'), 'brightness': 100, 'contrast': 100,
        'shadow': effects.get('shadow'), 'glow': effects.get('glow'),
        'outline': effects.get('outline'), 'soft_fade': 'none',
    }
    if isinstance(effect_contract['opacity'], bool) \
            or not isinstance(effect_contract['opacity'], int) \
            or any(not isinstance(effect_contract[key], str)
                   for key in ('shadow', 'glow', 'outline')):
        raise AssertionError(f'{theme_id} installed hero background effects are invalid.')
    fields.update({
        prefix + f'[{key}]': str(value)
        for key, value in effect_contract.items()
    })
    return fields, {
        'package_asset': asset['path'],
        'responsive': geometry,
        'effects': effect_contract,
    }


def publish_creator_state(opener, origin: str, csrf: str, theme_id: str,
                          revision: int, source_kind: str,
                          background_fields: dict[str, str],
                          asset_id: str | None = None) -> int:
    fields = {
        'csrf': csrf,
        'theme_id': theme_id,
        'theme_slot_action': 'save',
        'revision': str(revision),
    }
    fields.update(background_fields)
    fields.update(creator_slot_fields(source_kind, asset_id))
    code, body = request(opener, origin, '/admin/design/theme-slots', fields)
    if code != 303:
        raise AssertionError(
            f'{theme_id} creator lifecycle draft revision {revision} failed: '
            f'{code} {response_alert(body)!r}')
    next_revision = revision + 1
    code, body = request(opener, origin, '/admin/design/theme-slots', {
        'csrf': csrf,
        'theme_id': theme_id,
        'theme_slot_action': 'publish',
        'revision': str(next_revision),
        'confirm_publication': '1',
    })
    if code != 303:
        raise AssertionError(
            f'{theme_id} creator lifecycle publish revision {next_revision} failed: '
            f'{code} {response_alert(body)!r}')
    code, studio = request(
        opener, origin, f'/admin/design/theme-slots?theme={theme_id}&page=home')
    facts = studio_creator_facts(code, studio, background_fields)
    expected_asset = asset_id if source_kind == 'design' else None
    if facts != {
            'http_code': 200,
            'revision': next_revision,
            'published_revision': next_revision,
            'creator_role_index_present': True,
            'source_kind': source_kind,
            'design_asset': expected_asset,
            'background_role_index_present': True,
            'background_fields': dict(sorted(background_fields.items())),
    }:
        raise AssertionError(
            f'{theme_id} creator lifecycle state did not persist after publication: '
            + json.dumps(facts, sort_keys=True, separators=(',', ':')))
    return next_revision


def browser_receipt(root: pathlib.Path, payload: dict[str, object], timeout: int = 300) -> dict[str, object]:
    result = subprocess.run(
        ['node', str(root / 'tests/exact_theme_install_browser.mjs')],
        input=json.dumps(payload), cwd=root, text=True, capture_output=True,
        timeout=timeout, check=False)
    if result.returncode != 0:
        diagnostic = (result.stderr or result.stdout or 'no browser diagnostic').strip()
        raise AssertionError(
            f"{payload.get('theme', 'unknown')} {payload.get('mode', 'unknown')} "
            f'browser acceptance failed: {diagnostic[-4000:]}')
    receipt = json.loads(result.stdout)
    if not isinstance(receipt, dict) or receipt.get('checks', 0) < 1 \
            or not isinstance(receipt.get('captures'), list):
        raise AssertionError('Exact-theme browser receipt is invalid.')
    return receipt


def build_exact_package(root: pathlib.Path, delivery: pathlib.Path, theme_id: str,
                        private_key: pathlib.Path, trust_dir: pathlib.Path) -> tuple[pathlib.Path, dict[str, object]]:
    source = root / 'themes' / theme_id
    output = delivery / theme_id
    output.mkdir(mode=0o700)
    candidate = output / 'candidate'
    signature = output / 'package.sig'
    package = output / f'{theme_id}-{SOURCE_VERSION}-ci-ephemeral.zip'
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
            public_opener = urllib.request.build_opener(NoRedirect)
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
            present_cutout = fixture_cutout_png((236, 0, 185), (74, 181, 255))
            replacement_cutout = fixture_cutout_png((255, 204, 75), (202, 35, 81))
            for theme_id in THEMES:
                package, identity = build_exact_package(root, delivery, theme_id, key, trust)
                code, body = upload_package(opener, origin, csrf, package)
                if code != 303:
                    raise AssertionError(
                        f'{theme_id} exact source package HTTP install failed: {code} {body[:300]!r}')
                verify_installed_exact(root, theme_id, root / 'themes' / theme_id / 'payload', identity)
                background_fields, background_contract = background_slot_contract(root, theme_id)
                code, _ = request(opener, origin, '/admin/packages', {
                    'csrf': csrf, 'type': 'theme', 'id': theme_id, 'action': 'enable',
                })
                if code != 303:
                    raise AssertionError(f'{theme_id} exact installed generation could not activate.')
                code, home = request(opener, origin, '/')
                if code != 200 or f'theme-package-{theme_id}' not in home \
                        or 'demo-creator-cutout' in home:
                    raise AssertionError(f'{theme_id} exact installed public renderer mismatch.')
                common_browser = {
                    'origin': origin,
                    'theme': theme_id,
                    'version': identity['version'],
                    'generationId': identity['generation_id'],
                    'artifactDir': str(artifact_dir),
                }
                receipt = browser_receipt(root, {
                    **common_browser,
                    'mode': 'baseline',
                    'cookies': browser_cookies(opener),
                    'routes': [{'page': page, 'path': path} for page, path in PUBLIC_ROUTES],
                    'viewports': [{'name': name, 'width': width, 'height': height}
                                  for name, width, height in VIEWPORTS],
                    'creatorAssetSha256': None,
                })
                captures.extend(receipt['captures'])

                present_asset = upload_creator_cutout(
                    opener, origin, csrf, theme_id, present_cutout, 'present-fixture')
                replacement_asset = upload_creator_cutout(
                    opener, origin, csrf, theme_id, replacement_cutout, 'replacement-fixture')
                for unassigned_asset in (present_asset, replacement_asset):
                    code, _, public_asset = request_bytes(
                        public_opener, origin,
                        f'/theme-public-asset/hero_cutout_primary/{unassigned_asset}')
                    if code != 404 or public_asset:
                        raise AssertionError(
                            f'{theme_id} fresh unassigned creator asset was publicly authorized.')
                lifecycle = (
                    ('public-creator-cutout-present', 'design', present_asset,
                     present_cutout),
                    ('public-creator-cutout-removed', 'none', None, None),
                    ('public-creator-cutout-replacement', 'design', replacement_asset,
                     replacement_cutout),
                )
                revision = 0
                for state, source_kind, asset_id, expected_asset in lifecycle:
                    revision = publish_creator_state(
                        opener, origin, csrf, theme_id, revision, source_kind,
                        background_fields, asset_id)
                    asset_digest = None
                    if asset_id is not None and expected_asset is not None:
                        code, headers, public_asset = request_bytes(
                            public_opener, origin,
                            f'/theme-public-asset/hero_cutout_primary/{asset_id}')
                        if code != 200 or not headers.get('Content-Type', '').startswith('image/png') \
                                or public_asset != expected_asset:
                            raise AssertionError(
                                f'{theme_id} published creator asset differs from its private upload.')
                        asset_digest = sha256_bytes(public_asset)
                    else:
                        code, _, public_asset = request_bytes(
                            public_opener, origin,
                            f'/theme-public-asset/hero_cutout_primary/{present_asset}')
                        if code != 404 or public_asset:
                            raise AssertionError(
                                f'{theme_id} removed creator asset remained publicly authorized.')
                    if state == 'public-creator-cutout-replacement':
                        code, _, old_asset = request_bytes(
                            public_opener, origin,
                            f'/theme-public-asset/hero_cutout_primary/{present_asset}')
                        if code != 404 or old_asset:
                            raise AssertionError(
                                f'{theme_id} replaced creator asset retained public authorization.')
                    receipt = browser_receipt(root, {
                        **common_browser,
                        'mode': 'creator-lifecycle',
                        'cookies': [],
                        'routes': [{'page': 'home', 'path': '/'}],
                        'viewports': [
                            {'name': name, 'width': width, 'height': height}
                            for name, width, height in CREATOR_LIFECYCLE_VIEWPORTS
                        ],
                        'creatorCutoutState': state,
                        'creatorAssetId': asset_id,
                        'creatorAssetSha256': asset_digest,
                        'heroBackground': background_contract,
                    }, timeout=180)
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
