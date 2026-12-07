"""Synthetic signed data-only package acceptance through real admin HTTP routes.

Invoked from mysql_http_auth.py against its temporary installation only.
No persistent publisher keys, real issuer calls, executable code or customer data.
"""
import base64
import hashlib
import json
import os
import pathlib
import re
import secrets
import struct
import subprocess
import tempfile
import urllib.error
import urllib.parse
import urllib.request
import zipfile
import zlib
from html.parser import HTMLParser


class SectionArtParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.sections = {}
        self.section_sources = {}
        self.global_roles = []
        self._section = None
        self._section_depth = 0
        self._global_depth = 0

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        classes = values.get('class', '').split()
        if tag == 'div' and 'theme-public-scene' in classes:
            self._global_depth = 1
        elif self._global_depth and tag == 'div':
            self._global_depth += 1
        if tag == 'div' and 'data-theme-section-art' in values:
            self._section = values['data-theme-section-art']
            self._section_depth = 1
            self.sections[self._section] = []
            self.section_sources[self._section] = []
        elif self._section_depth and tag == 'div':
            self._section_depth += 1
        if tag == 'img' and 'data-theme-role' in values:
            if self._section is not None:
                self.sections[self._section].append(values['data-theme-role'])
                self.section_sources[self._section].append(values.get('src', ''))
            elif self._global_depth:
                self.global_roles.append(values['data-theme-role'])

    def handle_endtag(self, tag):
        if tag != 'div':
            return
        if self._section_depth:
            self._section_depth -= 1
            if self._section_depth == 0:
                self._section = None
        if self._global_depth:
            self._global_depth -= 1


class PublicCatalogSurfaceParser(HTMLParser):
    """Inspect only the public-catalog DOM, not unrelated themed shell copy."""
    _void = {'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
             'link', 'meta', 'param', 'source', 'track', 'wbr'}

    def __init__(self):
        super().__init__()
        self.catalogs = 0
        self.depth = 0
        self.text = []
        self.attributes = []
        self.structured = []
        self._structured_depth = 0

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if self.depth == 0 and tag == 'section' and 'data-public-catalog' in values:
            self.catalogs += 1
            self.depth = 1
        elif self.depth and tag not in self._void:
            self.depth += 1
        if self.depth:
            self.attributes.extend((name, value or '') for name, value in attrs)
            if tag == 'script' and values.get('type', '').lower() in {
                    'application/ld+json', 'application/json'}:
                self._structured_depth = self.depth

    def handle_data(self, data):
        if self.depth:
            self.text.append(data)
            if self._structured_depth:
                self.structured.append(data)

    def handle_endtag(self, tag):
        if not self.depth or tag in self._void:
            return
        if self._structured_depth == self.depth and tag == 'script':
            self._structured_depth = 0
        self.depth -= 1


def section_art(html):
    parser = SectionArtParser()
    parser.feed(html)
    return parser.sections, parser.global_roles


def fixture_png(width, height, first, second, transparent_cutout=False):
    """Build a small, fully decodable RGBA PNG without external fixture tooling."""
    rows = []
    for y in range(height):
        row = bytearray([0])
        for x in range(width):
            blend = (x + y) / max(1, width + height - 2)
            rgb = tuple(round(first[channel] * (1 - blend) + second[channel] * blend)
                        for channel in range(3))
            alpha = 255
            if transparent_cutout:
                nx = (x - (width - 1) / 2) / max(1, width * .36)
                ny = (y - (height - 1) / 2) / max(1, height * .47)
                alpha = 245 if nx * nx + ny * ny <= 1 else 0
            row.extend((*rgb, alpha))
        rows.append(bytes(row))

    def chunk(name, data):
        return (struct.pack('>I', len(data)) + name + data
                + struct.pack('>I', zlib.crc32(name + data) & 0xffffffff))

    header = struct.pack('>IIBBBBB', width, height, 8, 6, 0, 0, 0)
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', header)
            + chunk(b'IDAT', zlib.compress(b''.join(rows), 9)) + chunk(b'IEND', b''))


VISIBLE_RGBA_CUTOUT_PNG = base64.b64decode(
    'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAYAAAAf8/9hAAAAMUlEQVR42mNgGDzgzv87JGFsBvy/'
    'pPH/v8aC/4Ro3AYQoRlEj7pg1AV4XUBZUh4oAADSD5ag2gM7AAAAAABJRU5ErkJggg=='
)


def exercise_theme_member_shells(root, port, opener, req, ensure):
    """Exercise already-installed stable themes around an authenticated member shell."""
    root = pathlib.Path(root)
    code, package_page = req('/admin/packages')
    token = re.search(r'name="csrf" value="([a-f0-9]{64})"', package_page)
    ensure('Theme member-shell acceptance retains an authenticated administrator session',
           code == 200 and token is not None)
    csrf = token.group(1)
    directions = {
        'midnight-luxury': 'midnight', 'red-velvet': 'red-room', 'neon-nights': 'neon',
        'pink-obsession': 'obsession', 'monochrome': 'chaos', 'cyber-afterdark': 'cinema',
    }
    browser_cookies = [
        {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
        for handler in opener.handlers
        if isinstance(handler, urllib.request.HTTPCookieProcessor)
        for cookie in handler.cookiejar
        if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
    ]
    for theme_id, family in directions.items():
        code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme', 'id': theme_id,
                                          'action': 'enable'})
        ensure(f'{theme_id} selects before authenticated member-shell acceptance', code == 303)
        code, dashboard = req('/members')
        ensure(f'{theme_id} safely wraps the authenticated dashboard without package presentation data',
               code == 200 and 'member-dashboard-page' in dashboard
               and 'data-member-account-dashboard' in dashboard and 'member-theme' in dashboard
               and f'theme-package-{theme_id}' in dashboard and f'theme-family-{family}' in dashboard
               and 'Protected core access' in dashboard
               and '/theme.css' not in dashboard and '/theme-public.css' not in dashboard
               and 'theme-public-layer' not in dashboard)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': browser_cookies, 'mode': 'theme-member-dashboard',
                                  'theme': theme_id, 'family': family}),
                text=True, cwd=root, timeout=120, check=True)
    code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme', 'id': 'cyber-afterdark',
                                      'action': 'disable'})
    ensure('Theme member-shell acceptance leaves no Professional Theme active', code == 303)


def exercise_packages(root, port, opener, req, ensure):
    root = pathlib.Path(root)
    store = root / 'storage/packages'
    installed = store / 'modules/http-acceptance'
    prior = store / '.previous-modules-http-acceptance'
    registry = store / 'registry.json'
    anchor = root / 'config/trusted-publishers/http-fixture-publisher.pem'
    studio_anchor = root / 'config/trusted-publishers/adult-core-studio.pem'
    foreign_studio_anchor = root / 'config/trusted-publishers/other-trusted-studio.pem'
    def post_with_location(path, fields):
        request = urllib.request.Request(
            f'http://127.0.0.1:{port}{path}',
            data=urllib.parse.urlencode(fields).encode(), method='POST')
        try:
            response = opener.open(request, timeout=12)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return (response.status, response.headers.get('Location', ''),
                    response.read().decode('utf-8', errors='replace'))
    ensure('Package fixture starts with no matching package or trust anchor',
           not installed.exists() and not prior.exists() and not anchor.exists()
           and not studio_anchor.exists() and not foreign_studio_anchor.exists())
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
        studio_anchor.write_bytes(public)
        studio_anchor.chmod(0o600)
        foreign_key = directory / 'foreign-private.pem'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA',
                        '-pkeyopt', 'rsa_keygen_bits:2048', '-out', str(foreign_key)],
                       check=True, capture_output=True, timeout=15)
        foreign_key.chmod(0o600)
        foreign_public = subprocess.check_output(
            ['openssl', 'pkey', '-in', str(foreign_key), '-pubout'], timeout=10)
        foreign_studio_anchor.write_bytes(foreign_public)
        foreign_studio_anchor.chmod(0o600)

        def build(version, payload, editions=None, package_id='http-acceptance', dependencies=None, panel=False, settings=None, migration=None, guest=False, package_type='module'):
            payload_path = 'assets/theme.css' if package_type == 'theme' else 'readme.txt'
            manifest = {
                'id': package_id, 'name': 'HTTP package fixture',
                'type': package_type, 'publisher': 'http-fixture-publisher',
                'version': version, 'minimum_core_version': '0.1.0',
                'editions': editions or ['lite', 'pro'],
                'required_capabilities': ['fileinfo'], 'dependencies': dependencies or [],
                'files': [{'path': payload_path, 'sha256': hashlib.sha256(payload).hexdigest()}],
            }
            if guest:
                manifest['pro_guest_api'] = 'pro-wasm-boolean-v1'
                manifest['required_capabilities'].append('pro_guest_wasm')
                manifest['files'][0]['path'] = 'guest.wasm'
            if panel:
                manifest['extension_api'] = 'admin-info-v1'
                manifest['files'][0]['path'] = 'extension.json'
            if settings is not None:
                manifest['admin_info_settings'] = settings
            if migration is not None:
                manifest['admin_info_migration'] = migration
            raw = json.dumps(manifest, separators=(',', ':')).encode()
            signature = subprocess.run(['openssl', 'dgst', '-sha256', '-sign', str(key)],
                                       input=raw, capture_output=True, check=True, timeout=10).stdout
            path = directory / (version + '-' + secrets.token_hex(4) + '.zip')
            with zipfile.ZipFile(path, 'w', compression=zipfile.ZIP_STORED) as archive:
                archive.writestr('package.json', raw)
                archive.writestr('package.sig', base64.b64encode(signature))
                archive.writestr('payload/' + manifest['files'][0]['path'], payload)
            return path.read_bytes()

        def blueprint_v2(source):
            profiles = {
                'home': 'showcase', 'galleries': 'catalog', 'videos': 'streaming',
                'about': 'profile', 'updates': 'journal', 'membership': 'access',
                'contact': 'support', 'legal_safety': 'policy',
                'signin': 'protected', 'member_dashboard': 'protected',
            }
            assets = {
                'home': 'hero_background', 'galleries': 'gallery_banner_background',
                'videos': 'section_backgrounds', 'about': 'section_backgrounds',
                'updates': 'section_backgrounds', 'membership': 'membership_banner_background',
                'contact': 'section_backgrounds', 'legal_safety': 'footer_background_optional',
            }
            source['schema'] = 'adult-core-theme-blueprint-v2'
            for page in source['pages']:
                page_id = page['id']
                page['profile'] = profiles[page_id]
                if page_id in ('signin', 'member_dashboard'):
                    page['sections'] = []
                    continue
                page['sections'] = [
                    {'id': 'lead', 'component': 'hero',
                     'variant': 'split' if page_id == 'home' else 'centered',
                     'asset_key': assets[page_id],
                     'text_tokens': ['page_eyebrow', 'page_title', 'theme_name'],
                     'actions': ['join', 'signin']},
                    {'id': 'published', 'component': 'owner-content', 'variant': 'panel',
                     'asset_key': None, 'text_tokens': ['content_heading', 'page_body'],
                     'actions': []},
                ]
                if page_id == 'home':
                    page['sections'].append(
                        {'id': 'highlights', 'component': 'highlights', 'variant': 'grid',
                         'asset_key': 'gallery_preview_backgrounds',
                         'text_tokens': ['content_heading', 'published_highlights'],
                         'actions': []})
                if page_id == 'membership':
                    page['sections'].append(
                        {'id': 'access', 'component': 'callout', 'variant': 'ticket',
                         'asset_key': 'membership_banner_background',
                         'text_tokens': ['content_heading', 'site_name'],
                         'actions': ['join', 'signin']})
                if page_id == 'legal_safety':
                    page['sections'].append(
                        {'id': 'safety', 'component': 'safety-links', 'variant': 'stacked',
                         'asset_key': 'footer_background_optional',
                         'text_tokens': ['safety_summary'],
                         'actions': ['privacy', 'terms', 'support']})
            return source

        def blueprint_v1(source):
            source['schema'] = 'adult-core-theme-blueprint-v1'
            v2_only_roles = {
                'decorative_overlays', 'lighting_overlays', 'texture_overlays',
                'theme_decorations', 'section_transitions',
            }
            source['slots'] = [slot for slot in source['slots']
                               if slot['role'] not in v2_only_roles]
            for page in source['pages']:
                page.pop('profile', None)
                page.pop('sections', None)
                page['slots'] = [role for role in page['slots'] if role not in v2_only_roles]
            return source

        def build_art_theme(package_id='midnight-luxury', source_theme='midnight-luxury',
                            blueprint_version=2, invalid_v2_component=False,
                            two_gallery_defaults=False, strip_demo_cutouts=False,
                            preview_descriptor_mismatch=False,
                            publisher='adult-core-studio', signing_key=None):
            source_payload = root / f'themes/{source_theme}/payload'
            blueprint = json.loads((source_payload / 'theme.json').read_text())
            if blueprint_version == 1:
                blueprint = blueprint_v1(blueprint)
            elif blueprint_version == 2 and blueprint.get('schema') != 'adult-core-theme-blueprint-v2':
                blueprint = blueprint_v2(blueprint)
            if invalid_v2_component:
                # Keep the archive and signature valid while proving that admission rejects
                # package-selected executable/unknown component vocabulary.
                home = next(page for page in blueprint['pages'] if page['id'] == 'home')
                home['sections'][0]['component'] = 'iframe'
            if strip_demo_cutouts:
                for slot in blueprint['slots']:
                    if slot['type'] == 'creator_cutout':
                        slot['asset'] = None
            source_manifest = json.loads((root / f'themes/{source_theme}/manifest.json').read_text())
            payloads = {
                str(path.relative_to(source_payload)).replace('\\', '/'): path.read_bytes()
                for path in source_payload.rglob('*') if path.is_file()
            }
            palette = [tuple(bytes.fromhex(color.removeprefix('#'))) for color
                       in source_manifest['theme_catalog']['palette']]
            # The source-art suites verify every exact catalog byte. The real HTTP fixture uses
            # smaller decoded images so PHP's common 2 MiB multipart default cannot discard the
            # request before Adult Core's independent 8 MiB signed-package boundary sees it.
            opaque = fixture_png(320, 180, palette[0], palette[2])
            gallery_second = fixture_png(320, 180, palette[1], palette[-1])
            alpha = fixture_png(180, 300, palette[2], palette[-1], True)
            payloads['assets/hero-background.png'] = opaque
            payloads['assets/demo-creator-cutout.png'] = alpha
            active_background = payloads['assets/backgrounds/hero-environment-v2.webp']
            preview_payloads = {
                'desktop': ('assets/previews/desktop.png', opaque),
                'tablet': ('assets/previews/tablet.png', alpha),
                'mobile': ('assets/previews/mobile.png', alpha),
                'backgrounds_only': ('assets/previews/backgrounds-only.png', opaque),
            }
            for _, (preview_path, preview_bytes) in preview_payloads.items():
                payloads[preview_path] = preview_bytes
            if two_gallery_defaults:
                payloads['assets/gallery-preview-second.png'] = gallery_second
                gallery_slot = next(slot for slot in blueprint['slots']
                                    if slot['role'] == 'gallery_preview_backgrounds')
                gallery_slot['assets'].append({
                    'path': 'assets/gallery-preview-second.png',
                    'demo': False,
                    'public_default': True,
                })
            payloads['theme.json'] = json.dumps(blueprint, separators=(',', ':')).encode()
            catalog = dict(source_manifest['theme_catalog'])
            catalog['previews'] = {
                variant: {'path': preview_path,
                          'sha256': hashlib.sha256(preview_bytes + (
                              b'not-the-signed-file' if preview_descriptor_mismatch and variant == 'desktop'
                              else b'')).hexdigest()}
                for variant, (preview_path, preview_bytes) in preview_payloads.items()
            }
            manifest = {
                'id': package_id, 'name': source_manifest['name'], 'type': 'theme',
                'publisher': publisher, 'version': source_manifest['version'],
                'minimum_core_version': source_manifest['minimum_core_version'], 'editions': ['lite', 'pro'],
                'required_capabilities': ['fileinfo', 'image_normalization'], 'dependencies': [],
                'theme_catalog': catalog,
                'theme_blueprint': {'schema': f'theme-blueprint-v{blueprint_version}', 'path': 'theme.json',
                                    'asset_mode': 'packaged'},
                'files': [{'path': name, 'sha256': hashlib.sha256(value).hexdigest()}
                          for name, value in payloads.items()],
            }
            raw = json.dumps(manifest, separators=(',', ':')).encode()
            signature = subprocess.run(['openssl', 'dgst', '-sha256', '-sign',
                                        str(signing_key or key)],
                                       input=raw, capture_output=True, check=True, timeout=10).stdout
            path = directory / ('art-' + secrets.token_hex(4) + '.zip')
            with zipfile.ZipFile(path, 'w', compression=zipfile.ZIP_STORED) as archive:
                archive.writestr('package.json', raw)
                archive.writestr('package.sig', base64.b64encode(signature))
                for name, value in payloads.items():
                    archive.writestr('payload/' + name, value)
            return path.read_bytes(), alpha, opaque, active_background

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

        def public_membership_state():
            result = subprocess.run(
                ['php', 'tests/mysql_http_fixture.php', 'public-membership-state'],
                cwd=root, timeout=20, check=True, capture_output=True, text=True)
            return json.loads(result.stdout)

        seeded = subprocess.run(
            ['php', 'tests/mysql_http_fixture.php', 'seed-public-membership'],
            cwd=root, timeout=20, check=True, capture_output=True, text=True)
        public_tier_ids = json.loads(seeded.stdout)
        founders_id = str(public_tier_ids['Founders <Circle>'])
        night_id = str(public_tier_ids['Night Pass'])
        inactive_id = str(public_tier_ids['Private Draft 999'])
        code, tier_admin = req('/admin/tiers')
        ensure('Installed public membership editor distinguishes active and inactive labels',
               code == 200 and 'Founders &lt;Circle&gt;' in tier_admin and 'Night Pass' in tier_admin
               and 'Private Draft 999' in tier_admin
               and re.search(r'name="tier_ids\[\]" value="' + re.escape(inactive_id)
                             + r'" disabled', tier_admin) is not None)
        pristine_public_membership = public_membership_state()
        code, _ = req('/admin/tiers', {
            'csrf': 'wrong', 'action': 'public_save', 'revision': '0',
            'tier_ids[0]': night_id, f'position[{night_id}]': '1'})
        ensure('Public membership draft rejects bad CSRF without mutation',
               code == 403 and public_membership_state() == pristine_public_membership)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_save', 'revision': '0',
            'tier_ids[0]': inactive_id, f'position[{inactive_id}]': '1'})
        ensure('Inactive tier cannot enter a public membership draft',
               code == 422 and public_membership_state() == pristine_public_membership)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_save', 'revision': '0',
            'tier_ids[0]': night_id, 'tier_ids[1]': founders_id,
            f'position[{night_id}]': '1', f'position[{founders_id}]': '2'})
        saved_public_membership = public_membership_state()
        ensure('Ordered public tier-name draft persists privately through real HTTP',
               code == 303 and saved_public_membership['revision'] == 1
               and json.loads(saved_public_membership['draft_json']) == [int(night_id), int(founders_id)]
               and saved_public_membership['published_json'] is None)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_save', 'revision': '0',
            'tier_ids[0]': founders_id, f'position[{founders_id}]': '1'})
        ensure('Stale public membership draft revision is refused',
               code == 422 and public_membership_state() == saved_public_membership)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_publish', 'revision': '1',
            'confirmation': 'publish membership names'})
        ensure('Public tier-name publication requires exact typed confirmation',
               code == 422 and public_membership_state() == saved_public_membership)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_publish', 'revision': '1',
            'confirmation': 'PUBLISH MEMBERSHIP NAMES'})
        published_public_membership = public_membership_state()
        ensure('Explicit manager publication creates only the ordered tier-name snapshot',
               code == 303 and published_public_membership['revision'] == 2
               and published_public_membership['published_revision'] == 2
               and json.loads(published_public_membership['published_json']) == [
                   {'id': int(night_id), 'name': 'Night Pass'},
                   {'id': int(founders_id), 'name': 'Founders <Circle>'}])

        def public_teaser_state(section):
            result = subprocess.run(
                ['php', 'tests/mysql_http_fixture.php', 'public-teaser-state', section],
                cwd=root, timeout=20, check=True, capture_output=True, text=True)
            return json.loads(result.stdout)

        teaser_copy = {
            'galleries': ('Studio public preview', 'An editorial preview selected for public visitors.'),
            'videos': ('Featured public preview', 'A public preview selected by the site owner.'),
            'updates': ('New public preview', 'A new public note from the site owner.'),
        }
        code, teaser_admin = req('/admin/public-teasers?section=galleries')
        ensure('Installed public teaser editor is private and exposes all three explicit sections',
               code == 200 and 'Public teasers' in teaser_admin
               and all(label in teaser_admin for label in ['Galleries', 'Videos', 'Updates']))
        for section, (title, summary) in teaser_copy.items():
            pristine = public_teaser_state(section)
            fields = {'csrf': csrf, 'action': 'save', 'section': section, 'revision': '0'}
            for index in range(8):
                fields[f'title[{index}]'] = title if index == 0 else ''
                fields[f'summary[{index}]'] = summary if index == 0 else ''
                fields[f'asset_id[{index}]'] = ''
            bad = dict(fields); bad['csrf'] = 'wrong'
            code, _ = req('/admin/public-teasers', bad)
            ensure(f'{section} teaser draft rejects bad CSRF without mutation',
                   code == 403 and public_teaser_state(section) == pristine)
            if section == 'galleries':
                invalid_section = dict(fields); invalid_section['section'] = 'home'
                code, _ = req('/admin/public-teasers', invalid_section)
                ensure('Public teaser mutation refuses a non-editor section without mutation',
                       code == 422 and public_teaser_state(section) == pristine)
                bad_return = dict(fields)
                bad_return.update({'return_context': 'https://attacker.example/next',
                                   'theme_id': 'midnight-luxury'})
                code, _ = req('/admin/public-teasers', bad_return)
                ensure('Public teaser mutation refuses an arbitrary return context without mutation',
                       code == 422 and public_teaser_state(section) == pristine)
                bad_theme_return = dict(fields)
                bad_theme_return.update({'return_context': 'theme-studio',
                                         'theme_id': '../admin'})
                code, _ = req('/admin/public-teasers', bad_theme_return)
                ensure('Public teaser mutation refuses a path-bearing Studio theme target without mutation',
                       code == 422 and public_teaser_state(section) == pristine)
                overflow = dict(fields); overflow['asset_id[0]'] = '9999999999999999999'
                code, _ = req('/admin/public-teasers', overflow)
                ensure('Overflowing public teaser asset identity is refused before integer coercion',
                       code == 422 and public_teaser_state(section) == pristine)
            code, _ = req('/admin/public-teasers', fields)
            saved = public_teaser_state(section)
            ensure(f'{section} teaser draft persists privately through installed HTTP',
                   code == 303 and saved['revision'] == 1 and saved['published_json'] is None
                   and json.loads(saved['draft_json']) == [{
                       'title': title, 'summary': summary, 'preview_asset_id': None,
                       'preview_asset_sha256': None}])
            code, _ = req('/admin/public-teasers', fields)
            ensure(f'{section} stale teaser revision is refused',
                   code == 422 and public_teaser_state(section) == saved)
            code, _ = req('/admin/public-teasers', {
                'csrf': csrf, 'action': 'publish', 'section': section, 'revision': '1',
                'confirmation': 'publish public teasers'})
            ensure(f'{section} teaser publication requires exact typed confirmation',
                   code == 422 and public_teaser_state(section) == saved)
            code, _ = req('/admin/public-teasers', {
                'csrf': csrf, 'action': 'publish', 'section': section, 'revision': '1',
                'confirmation': 'PUBLISH PUBLIC TEASERS'})
            published = public_teaser_state(section)
            ensure(f'{section} explicit publication creates only its bounded public snapshot',
                   code == 303 and published['revision'] == 2
                   and published['published_revision'] == 2
                   and json.loads(published['published_json']) == [{
                       'title': title, 'summary': summary, 'preview_asset_id': None,
                       'preview_asset_sha256': None}])

        def public_catalog_state(section):
            result = subprocess.run(
                ['php', 'tests/mysql_http_fixture.php', 'public-catalog-state', section],
                cwd=root, timeout=20, check=True, capture_output=True, text=True)
            return json.loads(result.stdout)

        catalog_copy = {
            'galleries': {'key': 'gallery-public', 'title': 'Gallery Public Preview',
                          'category': 'Editorial',
                          'description': 'A deliberately public gallery description selected by the site owner.',
                          'locked': 'public', 'entry_action': 'none'},
            'videos': {'key': 'video-public', 'title': 'Video Public Preview',
                       'category': 'Studio Notes',
                       'description': 'A deliberately public video description with protected viewing boundaries.',
                       'locked': 'locked', 'entry_action': 'member_library'},
        }

        def catalog_fields(section, revision, asset=''):
            first = catalog_copy[section]
            fields = {'csrf': csrf, 'action': 'save', 'section': section,
                      'revision': str(revision)}
            for index in range(48):
                fields[f'key[{index}]'] = first['key'] if index == 0 else ''
                fields[f'title[{index}]'] = first['title'] if index == 0 else ''
                fields[f'category[{index}]'] = first['category'] if index == 0 else ''
                fields[f'description[{index}]'] = first['description'] if index == 0 else ''
                fields[f'locked[{index}]'] = first['locked'] if index == 0 else 'public'
                fields[f'entry_action[{index}]'] = first['entry_action'] if index == 0 else 'none'
                fields[f'asset_id[{index}]'] = asset if index == 0 else ''
            return fields

        def catalog_fields_from_items(section, revision, items):
            fields = {'csrf': csrf, 'action': 'save', 'section': section,
                      'revision': str(revision)}
            for index in range(48):
                item = items[index] if index < len(items) else {}
                asset_id = item.get('preview_asset_id')
                fields[f'key[{index}]'] = str(item.get('key', ''))
                fields[f'title[{index}]'] = str(item.get('title', ''))
                fields[f'category[{index}]'] = str(item.get('category', ''))
                fields[f'description[{index}]'] = str(item.get('description', ''))
                fields[f'locked[{index}]'] = 'locked' if item.get('locked') is True else 'public'
                fields[f'entry_action[{index}]'] = str(item.get('entry_action', 'none'))
                fields[f'asset_id[{index}]'] = str(asset_id) if isinstance(asset_id, int) else ''
            return fields

        code, catalog_admin = req('/admin/public-catalogs?section=galleries')
        ensure('Installed public catalog editor is private and exposes both explicit sections',
               code == 200 and 'Public catalogs' in catalog_admin
               and 'Galleries' in catalog_admin and 'Videos' in catalog_admin)
        for section in ('galleries', 'videos'):
            pristine = public_catalog_state(section)
            fields = catalog_fields(section, 0)
            bad = dict(fields); bad['csrf'] = 'wrong'
            code, _ = req('/admin/public-catalogs', bad)
            ensure(f'{section} catalog draft rejects bad CSRF without mutation',
                   code == 403 and public_catalog_state(section) == pristine)
            code, _ = req('/admin/public-catalogs', fields)
            saved = public_catalog_state(section)
            published_item = {
                'key': catalog_copy[section]['key'], 'title': catalog_copy[section]['title'],
                'category': catalog_copy[section]['category'],
                'description': catalog_copy[section]['description'],
                'locked': catalog_copy[section]['locked'] == 'locked',
                'entry_action': catalog_copy[section]['entry_action'],
                'preview_asset_id': None, 'preview_asset_sha256': None}
            ensure(f'{section} catalog draft persists privately through installed HTTP',
                   code == 303 and saved['revision'] == 1 and saved['published_json'] is None
                   and json.loads(saved['draft_json']) == [published_item])
            code, _ = req('/admin/public-catalogs', fields)
            ensure(f'{section} stale catalog revision is refused',
                   code == 422 and public_catalog_state(section) == saved)
            code, _ = req('/admin/public-catalogs', {
                'csrf': csrf, 'action': 'publish', 'section': section, 'revision': '1',
                'confirmation': 'publish public catalog'})
            ensure(f'{section} catalog publication requires exact typed confirmation',
                   code == 422 and public_catalog_state(section) == saved)
            code, _ = req('/admin/public-catalogs', {
                'csrf': csrf, 'action': 'publish', 'section': section, 'revision': '1',
                'confirmation': 'PUBLISH PUBLIC CATALOG'})
            published = public_catalog_state(section)
            ensure(f'{section} explicit publication creates only its closed catalog snapshot',
                   code == 303 and published['revision'] == 2
                   and published['published_revision'] == 2
                   and json.loads(published['published_json']) == [published_item])
        code, private_membership_route = req('/p/membership')
        ensure('Published names do not bypass the private membership page lifecycle',
               code == 404 and 'Night Pass' not in private_membership_route
               and 'Founders &lt;Circle&gt;' not in private_membership_route
               and public_membership_state() == published_public_membership)
        ensure('Package manager exposes visual overview and discovery controls',
               'class="package-summary"' in page and 'id="package-search"' in page
               and 'id="package-status"' in page and 'id="package-install"' in page)
        ensure('Installed marketplace shows six distinct professional theme directions',
               'id="professional-themes"' in page
               and page.count('class="theme-market-card ') == 6
               and all(name in page for name in ['Midnight Temptation', 'Neon After Hours', 'Red Room',
                                                  'Private Obsession', 'Beautiful Chaos', 'Velvet Cinema'])
               and 'Free' in page and 'Premium' in page)
        code, catalog_preview = req('/admin/theme-catalog-preview?id=midnight-luxury')
        ensure('Authenticated bundled direction preview is visibly non-active',
               code == 200 and 'BUNDLED CATALOG PREVIEW — NOT INSTALLED OR ACTIVE' in catalog_preview
               and '/admin/theme-catalog-preview.css?id=midnight-luxury' in catalog_preview)
        code, catalog_css = req('/admin/theme-catalog-preview.css?id=midnight-luxury')
        ensure('Bundled catalog preview serves only local data-only CSS',
               code == 200 and 'Midnight Temptation' in catalog_css
               and '@import' not in catalog_css and 'url(' not in catalog_css)
        code, _ = req('/admin/theme-catalog-preview?id=unknown-theme')
        ensure('Unknown marketplace direction fails closed', code == 404)
        code, _ = req('/admin/theme-catalog-preview?id=midnight-luxury', {})
        ensure('Marketplace preview refuses state-changing request methods', code == 405)
        ensure('Executable extensions remain visible but blocked in package manager',
               'Pro Version Only' in page and 'Executable worker unavailable' in page
               and 'name="action" value="pro_guest_grant"' not in page)
        guest = build('1.0.0', bytes.fromhex('0061736d01000000'), ['pro'],
                      package_id='http-wasm', guest=True)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, guest)
        ensure('Real browser signed executable upload remains unavailable',
               code == 422 and not (store / 'modules/http-wasm').exists())
        code, _ = req('/admin/packages', {'csrf': csrf, 'action': 'pro_guest_grant',
                       'id': 'http-wasm', 'confirm_change': '1'})
        ensure('Forged browser executable approval action refused', code == 422)
        # No cookie jar and no redirect following for an anonymous upload.
        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, request, fp, code, msg, headers, new_url):
                return None
        anonymous = urllib.request.build_opener(NoRedirect())
        anonymous_teaser_before = public_teaser_state('galleries')
        anonymous_teaser_request = urllib.request.Request(
            f'http://127.0.0.1:{port}/admin/public-teasers',
            data=urllib.parse.urlencode({
                'csrf': csrf, 'action': 'publish', 'section': 'galleries',
                'revision': str(anonymous_teaser_before['revision']),
                'confirmation': 'PUBLISH PUBLIC TEASERS'}).encode(), method='POST')
        try:
            anonymous_teaser_response = anonymous.open(anonymous_teaser_request, timeout=12)
        except urllib.error.HTTPError as error:
            anonymous_teaser_response = error
        with anonymous_teaser_response:
            anonymous_teaser_code = anonymous_teaser_response.status
            anonymous_teaser_response.read()
        ensure('Anonymous public teaser mutation is refused before state access',
               anonymous_teaser_code in (302, 303, 401, 403)
               and public_teaser_state('galleries') == anonymous_teaser_before)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, base, anonymous)
        ensure('Anonymous signed upload refused without writing package', code in (302, 303, 401, 403) and not installed.exists())
        code, _ = upload({'csrf': 'wrong', 'action': 'install'}, base)
        ensure('Bad upload CSRF refused without writing package', code == 403 and not installed.exists())
        theme_css = b'.site-frame{--http-theme-preview:verified}'
        theme = build('1.0.0', theme_css, package_id='http-theme', package_type='theme')
        theme_path = store / 'themes/http-theme/payload/assets/theme.css'
        code, _ = upload({'csrf': csrf, 'action': 'install'}, theme)
        ensure('Signed CSS theme installs disabled through real multipart POST',
               code == 303 and theme_path.read_bytes() == theme_css
               and json.loads(registry.read_bytes())['themes']['http-theme']['enabled'] is False)
        preview_state = registry.read_bytes()
        code, page = req('/admin/packages')
        ensure('Package manager links disabled compatible theme to private preview',
               code == 200 and '/admin/theme-preview?id=http-theme' in page
               and '>1 shown<' in page)
        code, filtered = req('/admin/packages?type=theme&status=disabled&q=http-theme')
        ensure('Installed browser package catalog combines safe GET filters',
               code == 200 and 'HTTP package fixture' in filtered and '>1 shown<' in filtered
               and 'name="q" maxlength="80" value="http-theme"' in filtered)
        code, filtered = req('/admin/packages?type=module&status=enabled&q=does-not-exist')
        ensure('Installed browser package catalog has a clear empty-filter state',
               code == 200 and 'No matching packages' in filtered and '>0 shown<' in filtered)
        code, page = req('/admin/theme-preview?id=http-theme')
        html_preview_ok = (code == 200 and 'PRIVATE SIGNED THEME PREVIEW' in page
                           and '/admin/theme-preview.css?id=http-theme' in page
                           and registry.read_bytes() == preview_state)
        if not html_preview_ok:
            raise AssertionError('Authenticated HTML theme preview contract failed: '
                                 f'status={code}, body={page[:500]!r}')
        ensure('Authenticated HTML theme preview uses isolated signed stylesheet', True)
        code, css = req('/admin/theme-preview.css?id=http-theme')
        ensure('Authenticated theme preview serves exact signed CSS without activation',
               code == 200 and css.encode() == theme_css and registry.read_bytes() == preview_state)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            browser_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': browser_cookies, 'mode': 'theme-preview',
                                  'theme': 'http-theme'}),
                text=True, cwd=root, timeout=120, check=True)
            ensure('Chromium theme preview interaction does not mutate registry',
                   registry.read_bytes() == preview_state)
        code, _ = req('/theme.css')
        ensure('Private preview never activates the public theme route',
               code == 404 and registry.read_bytes() == preview_state)
        code, _ = req('/admin/theme-preview?id=http-theme', {})
        ensure('Theme preview refuses state-changing request methods',
               code == 405 and registry.read_bytes() == preview_state)
        v1_theme, _, _, _ = build_art_theme(
            package_id='v1-blueprint-regression', blueprint_version=1)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, v1_theme)
        ensure('Signed Theme Blueprint v1 remains installable after publisher-source conversion',
               code == 303 and (store / 'themes/v1-blueprint-regression').exists())
        no_demo_theme, _, _, _ = build_art_theme(
            package_id='no-demo-regression', strip_demo_cutouts=True)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, no_demo_theme)
        code_no_demo, no_demo_studio = req(
            '/admin/design/theme-slots?theme=no-demo-regression&preview_cutouts=with')
        ensure('Theme without a signed demo fallback never claims transient demo artwork',
               code == 303 and code_no_demo == 200
               and 'data-demo-preview-notice' not in no_demo_studio
               and 'data-demo-preview=' not in no_demo_studio)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            no_demo_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': no_demo_cookies, 'mode': 'theme-cutout-demo',
                                  'theme': 'no-demo-regression', 'expectDemo': False}),
                text=True, cwd=root, timeout=120, check=True)

        foreign_reserved_theme, _, _, _ = build_art_theme(
            publisher='other-trusted-studio', signing_key=foreign_key)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, foreign_reserved_theme)
        registry_themes = (json.loads(registry.read_bytes()).get('themes', {})
                           if registry.exists() else {})
        ensure('Correctly signed foreign trusted publisher cannot occupy a reserved Professional Theme ID',
               code == 422 and not (store / 'themes/midnight-luxury').exists()
               and 'midnight-luxury' not in registry_themes)
        code, rejected_runtime = req('/members/login')
        ensure('Rejected reserved-ID upload cannot select core credential chrome or public runtime',
               code == 200 and 'theme-package-midnight-luxury' not in rejected_runtime
               and 'Midnight Temptation</span> · Protected core access' not in rejected_runtime)

        invalid_v2_theme, _, _, _ = build_art_theme(
            blueprint_version=2, invalid_v2_component=True)
        code, invalid_body = upload({'csrf': csrf, 'action': 'install'}, invalid_v2_theme)
        ensure('Signed v2 package with non-core component is rejected before installation',
               code == 422 and not (store / 'themes/midnight-luxury').exists()
               and 'iframe' not in invalid_body)

        invalid_preview_theme, _, _, _ = build_art_theme(
            package_id='bad-preview-digest', preview_descriptor_mismatch=True)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, invalid_preview_theme)
        ensure('Signed preview metadata cannot disagree with the signed file descriptor',
               code == 422 and not (store / 'themes/bad-preview-digest').exists())

        art_theme, alpha_png, opaque_png, active_background = build_art_theme(
            blueprint_version=2, two_gallery_defaults=True)
        replacement_png = fixture_png(180, 300, (236, 0, 185), (74, 181, 255), True)
        ensure('Decoded artwork HTTP fixture stays below common PHP multipart defaults',
               len(art_theme) < 2_000_000)
        code, install_body = upload({'csrf': csrf, 'action': 'install'}, art_theme)
        if (code != 303 or not registry.exists()
                or json.loads(registry.read_bytes())['themes']['midnight-luxury']['enabled'] is not False):
            raise AssertionError('Signed decoded artwork theme did not install through real HTTP: '
                                 f'status={code}, bytes={len(art_theme)}, body={install_body[:500]!r}')
        ensure('Signed decoded artwork theme installs disabled through real HTTP', True)

        code, marketplace = req('/admin/packages')
        ensure('Installed marketplace exposes only freshly verified creator onboarding',
               code == 200 and 'Verified installed generation' in marketplace
               and 'Preview with creator cutouts' in marketplace
               and 'Preview backgrounds only' in marketplace
               and '/admin/theme-preview-image/desktop?id=midnight-luxury' in marketplace
               and '/admin/theme-preview-image/tablet?id=midnight-luxury' in marketplace
               and '/admin/theme-preview-image/mobile?id=midnight-luxury' in marketplace
               and '/admin/theme-preview-image/backgrounds-only?id=midnight-luxury' in marketplace
               and '/admin/design/theme-slots/creator-wizard?theme=midnight-luxury' in marketplace)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            preview_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': preview_cookies,
                                  'mode': 'theme-marketplace-images'}),
                text=True, cwd=root, timeout=120, check=True)

        studio_path = '/admin/design/theme-slots?theme=midnight-luxury'
        code, studio = req(studio_path)
        studio_ok = (code == 200 and 'Replaceable creator images' in studio
                     and 'Background and environment artwork' in studio
                     and 'Preview without creator cutouts' in studio
                     and 'Replace Creator Images' in studio)
        if not studio_ok:
            raise AssertionError('Installed signed blueprint theme-slot editor failed: '
                                 f'status={code}, body={studio[:1200]!r}')
        ensure('Installed signed blueprint exposes the private theme-slot editor', True)
        ensure('Installed theme-slot editor exposes a separate contextual background-art source workspace',
               'data-background-inspector' in studio
               and 'data-inspector-source-kind' in studio
               and 'data-inspector-package-asset' in studio
               and 'data-inspector-design-asset' in studio
               and 'Creator cutouts and decorative overlays are unchanged.' in studio
               and '/admin/design#design-image-upload' in studio)
        code, demo_studio = req(
            studio_path + '&onboarding=creator-images&preview_cutouts=with')
        ensure('Installed authenticated preview materializes signed demo cutouts without assignment',
               code == 200 and 'data-initial-cutouts="with"' in demo_studio
               and 'data-demo-preview="/admin/design/theme-slots/package-asset/demo-' in demo_studio
               and 'class="theme-demo-preview-notice"' in demo_studio
               and 'Preview-only demo; no creator image is assigned to the private draft.' in demo_studio)
        ensure('Every signed list default is materialized as a distinct stable editor control',
               'name="slots[gallery_preview_backgrounds][0][source_kind]"' in studio
               and 'name="slots[gallery_preview_backgrounds][1][source_kind]"' in studio
               and 'id="slot-gallery-preview-backgrounds-0"' in studio
               and 'id="slot-gallery-preview-backgrounds-1"' in studio
               and studio.count('Signed theme default at this stable list position') >= 2)
        studio_pages = ('home', 'galleries', 'videos', 'about', 'updates', 'membership',
                        'contact', 'legal_safety')
        for studio_page in studio_pages:
            page_query = (f'/admin/design/theme-slots?theme=midnight-luxury'
                          f'&page={studio_page}')
            code, page_studio = req(page_query)
            ensure(f'Installed private canvas exposes the closed {studio_page} page selection',
                   code == 200
                   and f'<option value="{studio_page}" selected>' in page_studio
                   and (f'/admin/design/theme-slots/canvas?theme=midnight-luxury&amp;page='
                        f'{studio_page}') in page_studio
                   and 'data-theme-page-canvas' in page_studio
                   and 'srcdoc=' not in page_studio)
            code, private_canvas = req(
                f'/admin/design/theme-slots/canvas?theme=midnight-luxury&page={studio_page}')
            canvas_facts = {
                'status': code,
                'private_body': 'theme-studio-canvas-page' in private_canvas,
                'schema': 'data-theme-schema="v2"' in private_canvas,
                'blueprint': f'data-theme-blueprint="midnight-luxury-{studio_page}-v2"' in private_canvas,
                'component': 'data-theme-component=' in private_canvas,
                'bridge': 'src="/assets/theme-slot-canvas.js"' in private_canvas,
                'private_css': (f'href="/admin/design/theme-slots/canvas.css?theme=midnight-luxury&amp;page='
                                f'{studio_page}"') in private_canvas,
                'package_css': '/theme.css' in private_canvas,
                'public_customization_css': '/theme-public.css' in private_canvas,
                'publisher_markup': '<iframe' in private_canvas or 'srcdoc=' in private_canvas,
            }
            ensure(f'Installed {studio_page} canvas is core-rendered from the signed v2 composition',
                   canvas_facts == {
                       'status': 200, 'private_body': True, 'schema': True, 'blueprint': True,
                       'component': True, 'bridge': True, 'private_css': True,
                       'package_css': False, 'public_customization_css': False,
                       'publisher_markup': False,
                   })
        code, private_canvas_css = req(
            '/admin/design/theme-slots/canvas.css?theme=midnight-luxury&page=home')
        ensure('Installed private canvas CSS is generated only from canonical slot controls',
               code == 200
               and re.search(r'\.theme-public-layer\[data-theme-layer="hero_background-[0-9]+"\]\{',
                             private_canvas_css) is not None
               and '<style' not in private_canvas_css and 'url(http' not in private_canvas_css)
        code, signin_studio = req('/admin/design/theme-slots?theme=midnight-luxury&page=signin')
        ensure('Private Design Studio exposes a separate core-owned Sign In shell canvas',
               code == 200 and '<option value="signin" selected>' in signin_studio
               and 'CORE SHELL / INERT PREVIEW' in signin_studio
               and 'no theme-slot mutation' in signin_studio
               and 'sandbox="allow-same-origin"' in signin_studio
               and 'sandbox="allow-same-origin allow-forms"' not in signin_studio
               and 'id="theme-slot-form"' not in signin_studio)
        code, signin_canvas = req('/admin/design/theme-slots/canvas?theme=midnight-luxury&page=signin')
        ensure('Installed Sign In canvas is inert fixed core chrome without package presentation data',
               code == 200 and 'inert data-theme-studio-shell-preview' in signin_canvas
               and 'Private inert preview' in signin_canvas
               and 'Midnight Temptation</span> · Protected core access' in signin_canvas
               and '<form' not in signin_canvas and 'name="password"' not in signin_canvas
               and '/theme.css' not in signin_canvas and '/theme-public.css' not in signin_canvas
               and '/theme-asset/' not in signin_canvas and 'theme-public-layer' not in signin_canvas
               and 'demo-creator' not in signin_canvas)
        code, footer_studio = req('/admin/design/theme-slots?theme=midnight-luxury&page=global_footer')
        ensure('Private Design Studio exposes the existing shared-footer authority as a shell canvas',
               code == 200 and '<option value="global_footer" selected>' in footer_studio
               and '/admin/design?layout_region=footer#visual-layout' in footer_studio
               and 'Shared footer layout' in footer_studio
               and 'id="theme-slot-form"' not in footer_studio)
        code, footer_canvas = req('/admin/design/theme-slots/canvas?theme=midnight-luxury&page=global_footer')
        ensure('Installed global-footer canvas retains the fixed safety shell without package artwork',
               code == 200 and 'data-global-footer-draft-preview' in footer_canvas
               and 'inert data-theme-studio-shell-preview' in footer_canvas
               and all(label in footer_canvas for label in ['>18+</span>', '>Privacy</a>', '>Terms</a>',
                                                        '>Support</a>', '>Report content</a>'])
               and '/theme.css' not in footer_canvas and '/theme-public.css' not in footer_canvas
               and '/theme-asset/' not in footer_canvas and '<form' not in footer_canvas)
        code, _ = req('/admin/design/theme-slots?theme=midnight-luxury&page=member_dashboard')
        ensure('Private Design Studio still rejects unimplemented pages outside its closed canvas enum', code == 422)
        code, _ = req('/admin/design/theme-slots/canvas?theme=midnight-luxury&page=home',
                      {'unexpected': 'mutation'})
        ensure('Private canvas endpoint is GET-only and cannot become a mutation surface', code == 405)
        for shell_page in ('signin', 'global_footer'):
            code, _ = req(f'/admin/design/theme-slots/canvas?theme=midnight-luxury&page={shell_page}',
                          {'unexpected': 'mutation'})
            ensure(f'{shell_page} shell canvas is independently GET-only', code == 405)
            code, _ = req(f'/admin/design/theme-slots/canvas.css?theme=midnight-luxury&page={shell_page}')
            ensure(f'{shell_page} shell canvas has no package presentation stylesheet endpoint', code == 422)
            code, _ = req('/admin/design/theme-slots', {
                'csrf': csrf, 'theme_id': 'midnight-luxury', 'canvas_page': shell_page,
                'theme_slot_action': 'save', 'revision': '0'})
            ensure(f'{shell_page} shell page cannot enter the m40 theme-slot mutation path', code == 422)
        code, onboarding = req('/admin/design/theme-slots?theme=midnight-luxury&onboarding=creator-images&preview_cutouts=without&replace_role=about_cutout&replace_index=0')
        ensure('Guided creator onboarding enumerates verified slots and honors background-only preview',
               code == 200 and 'GUIDED SETUP' in onboarding
               and onboarding.count('Replace this image') == 4
               and 'data-initial-cutouts="without"' in onboarding
               and 'class="theme-slot-workspace hide-creator-cutouts"' in onboarding
               and 'data-demo-preview-notice hidden' in onboarding
               and '<option value="about_cutout" data-cardinality="single" selected>' in onboarding
               and 'Open five-step batch replacement wizard' in onboarding
               and 'Publication remains a separate confirmed action and never happens automatically.' in onboarding
               and onboarding.count('<li><strong>') >= 5)
        try:
            denied = anonymous.open(f'http://127.0.0.1:{port}{studio_path}', timeout=12)
        except urllib.error.HTTPError as error:
            denied = error
        with denied:
            denied_code = denied.status
        ensure('Anonymous theme-slot editor access is refused', denied_code in (302, 303, 401, 403))
        try:
            canvas_denied = anonymous.open(
                f'http://127.0.0.1:{port}/admin/design/theme-slots/canvas?theme=midnight-luxury&page=home',
                timeout=12)
        except urllib.error.HTTPError as error:
            canvas_denied = error
        with canvas_denied:
            canvas_denied_code = canvas_denied.status
        ensure('Anonymous private page-canvas access is refused',
               canvas_denied_code in (302, 303, 401, 403))
        for shell_page in ('signin', 'global_footer'):
            try:
                shell_denied = anonymous.open(
                    f'http://127.0.0.1:{port}/admin/design/theme-slots/canvas?theme=midnight-luxury&page={shell_page}',
                    timeout=12)
            except urllib.error.HTTPError as error:
                shell_denied = error
            with shell_denied:
                shell_denied_code = shell_denied.status
            ensure(f'Anonymous {shell_page} shell-canvas access is refused',
                   shell_denied_code in (302, 303, 401, 403))
        code, _ = req('/admin/design/theme-slots', {
            'csrf': 'wrong', 'theme_id': 'midnight-luxury', 'theme_slot_action': 'save',
            'revision': '0', 'slots[hero_cutout_primary][0][source_kind]': 'none'})
        ensure('Theme-slot mutation rejects invalid CSRF', code == 403)

        def slot_fields(role, kind, source_name=None, source_value=None, desktop_x=0,
                        slot_index=0):
            prefix = f'slots[{role}][{slot_index}]'
            fields = {prefix + '[source_kind]': kind}
            if source_name is not None:
                fields[prefix + '[' + source_name + ']'] = str(source_value)
            if kind == 'none':
                return fields
            for breakpoint in ('desktop', 'tablet', 'mobile'):
                fields.update({
                    prefix + f'[{breakpoint}_x]': str(desktop_x if breakpoint == 'desktop' else 0),
                    prefix + f'[{breakpoint}_y]': '0',
                    prefix + f'[{breakpoint}_scale]': '100',
                    prefix + f'[{breakpoint}_layer]': '2' if role == 'hero_cutout_primary' else '0',
                    prefix + f'[{breakpoint}_alignment]': 'center',
                    prefix + f'[{breakpoint}_visible]': '1',
                })
            fields.update({prefix + '[opacity]': '100', prefix + '[brightness]': '100',
                           prefix + '[contrast]': '100', prefix + '[shadow]': 'soft',
                           prefix + '[glow]': 'none', prefix + '[outline]': 'none',
                           prefix + '[soft_fade]': 'none'})
            return fields

        draft = {'csrf': csrf, 'theme_id': 'midnight-luxury',
                 'theme_slot_action': 'save', 'revision': '0'}
        draft.update(slot_fields('hero_background', 'package', 'package_asset',
                                 'assets/backgrounds/hero-environment-v2.webp'))
        draft.update(slot_fields('hero_cutout_primary', 'package', 'package_asset',
                                 'assets/demo-creator-cutout.png', desktop_x=12))
        for role in ('hero_cutout_secondary', 'about_cutout', 'callout_cutout'):
            draft.update(slot_fields(role, 'package', 'package_asset',
                                     'assets/demo-creator-cutout.png'))
        code, draft_response = req('/admin/design/theme-slots', draft)
        if code != 303:
            alert = re.search(r'<p role="alert">(.*?)</p>', draft_response, re.S)
            raise AssertionError('Real theme-slot draft save failed: '
                                 f'status={code}, alert={(alert.group(1) if alert else "missing")!r}')
        ensure('Real theme-slot POST persists package background and cutout independently', True)
        code, saved = req(studio_path)
        ensure('Persisted slot draft reloads with optimistic revision and transforms',
               code == 200 and 'name="revision" value="1"' in saved
               and 'name="slots[hero_cutout_primary][0][desktop_x]"' in saved
               and 'value="12"' in saved)
        code, assigned_demo_studio = req(
            studio_path + '&onboarding=creator-images&preview_cutouts=with')
        ensure('Demo notice is hidden when every signed demo-capable creator slot is assigned',
               code == 200 and 'data-demo-preview-notice hidden' in assigned_demo_studio
               and assigned_demo_studio.count('data-demo-preview=') == 4)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            assigned_demo_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': assigned_demo_cookies,
                                  'mode': 'theme-demo-assigned-reload',
                                  'theme': 'midnight-luxury'}),
                text=True, cwd=root, timeout=120, check=True)
        code, _ = req('/admin/design/theme-slots', {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'theme_slot_action': 'save',
            'revision': '1', 'slots[gallery_preview_backgrounds][1][source_kind]': 'none'})
        code_after_sparse, after_sparse = req(studio_path)
        ensure('Sparse nonzero-first slot positions are rejected without reindexing or draft mutation',
               code == 422 and code_after_sparse == 200
               and 'name="revision" value="1"' in after_sparse
               and 'name="slots[hero_cutout_primary][0][desktop_x]"' in after_sparse
               and 'value="12"' in after_sparse)
        code, _ = req('/admin/design/theme-slots', {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'theme_slot_action': 'save',
            'revision': '0', **slot_fields('hero_cutout_primary', 'none')})
        ensure('Stale optimistic theme-slot revision is rejected', code == 422)
        code, _ = req('/admin/design/theme-slots', {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'theme_slot_action': 'publish',
            'revision': '1', 'confirm_publication': '1'})
        ensure('Saved theme customization snapshot publishes through real HTTP', code == 303)
        code, published = req(studio_path)
        ensure('Published customization revision is visible without activating the signed theme',
               code == 200 and 'Published customization revision 1.' in published
               and 'bounded public presentation consumes only this immutable snapshot' in published)

        def upload_cutout(fields, image):
            boundary = 'ACCutout' + secrets.token_hex(16)
            parts = []
            for name, value in fields.items():
                parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"'
                              f'\r\n\r\n{value}\r\n').encode())
            parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="creator_cutout"; '
                          'filename="creator.png"\r\nContent-Type: image/png\r\n\r\n').encode()
                         + image + b'\r\n')
            parts.append(f'--{boundary}--\r\n'.encode())
            request = urllib.request.Request(
                f'http://127.0.0.1:{port}/admin/design/theme-slots/upload', data=b''.join(parts),
                headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
            try:
                response = opener.open(request, timeout=12)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, response.headers.get('Location', ''), response.read().decode(errors='replace')

        code, replacement_location, _ = upload_cutout({
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'slot_role': 'hero_cutout_primary',
            'slot_index': '0', 'public_use_confirm': '1'}, replacement_png)
        ensure('Transparent creator PNG uploads privately for explicit slot replacement',
               code == 303 and replacement_location.startswith('/admin/design/theme-slots?theme=midnight-luxury'))
        asset_match = re.search(r'uploaded_asset=([1-9][0-9]*)', replacement_location)
        ensure('Cutout upload redirects with a stable local asset identity', asset_match is not None)
        asset_id = asset_match.group(1)
        cutout_files = {path.name: path.read_bytes() for path in (root / 'storage/design-assets').iterdir()
                        if path.is_file()}
        ensure('Cutout upload creates one retained private design asset', len(cutout_files) > 0)
        catalog_asset_paths = [path for path in (root / 'storage/design-assets').iterdir()
                               if path.is_file() and path.read_bytes() == replacement_png]
        ensure('Uploaded catalog preview has one exact retained local pathname', len(catalog_asset_paths) == 1)
        catalog_asset_path = catalog_asset_paths[0]
        gallery_title, gallery_summary = teaser_copy['galleries']
        teaser_asset_fields = {
            'csrf': csrf, 'action': 'save', 'section': 'galleries', 'revision': '2'}
        for index in range(8):
            teaser_asset_fields[f'title[{index}]'] = gallery_title if index == 0 else ''
            teaser_asset_fields[f'summary[{index}]'] = gallery_summary if index == 0 else ''
            teaser_asset_fields[f'asset_id[{index}]'] = asset_id if index == 0 else ''
        code, _ = req('/admin/public-teasers', teaser_asset_fields)
        ensure('Installed gallery teaser accepts only the approved Design Studio preview reference', code == 303)
        code, _ = req('/admin/public-teasers', {
            'csrf': csrf, 'action': 'publish', 'section': 'galleries', 'revision': '3',
            'confirmation': 'PUBLISH PUBLIC TEASERS'})
        ensure('Approved gallery preview requires a fresh explicit public snapshot', code == 303)
        code, _ = req('/admin/public-catalogs', catalog_fields('galleries', 2, asset_id))
        ensure('Installed gallery catalog accepts only the approved Design Studio preview reference', code == 303)
        code, _ = req('/admin/public-catalogs', {
            'csrf': csrf, 'action': 'publish', 'section': 'galleries', 'revision': '3',
            'confirmation': 'PUBLISH PUBLIC CATALOG'})
        ensure('Approved gallery catalog preview requires a fresh explicit public snapshot', code == 303)
        code, replaced = req(replacement_location)
        ensure('Replacement preview preserves saved transforms before draft save',
               code == 200 and f'value="{asset_id}"' in replaced
               and 'name="slots[hero_cutout_primary][0][desktop_x]"' in replaced
               and 'value="12"' in replaced)
        replacement = {'csrf': csrf, 'theme_id': 'midnight-luxury',
                       'theme_slot_action': 'save', 'revision': '1'}
        replacement.update(slot_fields('hero_background', 'package', 'package_asset',
                                       'assets/backgrounds/hero-environment-v2.webp'))
        replacement.update(slot_fields('hero_cutout_primary', 'design', 'design_asset',
                                       asset_id, desktop_x=12))
        replacement.update(slot_fields('about_cutout', 'design', 'design_asset',
                                       asset_id, desktop_x=64))
        replacement.update(slot_fields('gallery_preview_backgrounds', 'design', 'design_asset',
                                       asset_id, slot_index=0))
        replacement.update(slot_fields('gallery_preview_backgrounds', 'none', slot_index=1))
        code, _ = req('/admin/design/theme-slots', replacement)
        ensure('Uploaded cutout replacement persists without flattening the background', code == 303)
        code, list_saved = req(studio_path)
        ensure('Index-zero list override reloads without suppressing the later signed default',
               code == 200
               and re.search(r'name="slots\[gallery_preview_backgrounds\]\[0\]\[source_kind\]"[^>]*>.*?'
                             r'<option value="design" selected>', list_saved, re.S) is not None
               and f'name="slots[gallery_preview_backgrounds][0][design_asset]"' in list_saved
               and f'<option value="{asset_id}"' in list_saved
               and 'name="slots[gallery_preview_backgrounds][1][source_kind]"' in list_saved
               and 'id="slot-gallery-preview-backgrounds-1"' in list_saved
               and 'Signed theme default at this stable list position' in list_saved)
        code, list_canvas = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=home')
        ensure('Saved private canvas keeps override index zero and signed-default index one isolated',
               code == 200
               and re.search(r'data-theme-role="gallery_preview_backgrounds"[^>]*'
                             r'data-canvas-slot-index="0"', list_canvas) is not None
               and re.search(r'data-theme-role="gallery_preview_backgrounds"[^>]*'
                             r'data-canvas-slot-index="1"', list_canvas) is not None
               and f'src="/admin/design/asset/{asset_id}"' in list_canvas
               and ('src="/admin/design/theme-slots/package-asset/'
                    'gallery_preview_backgrounds-2?theme=midnight-luxury"') in list_canvas)
        code, _ = req('/admin/design/theme-slots', {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'theme_slot_action': 'publish',
            'revision': '2', 'confirm_publication': '1'})
        ensure('Public-safe transparent local cutout passes real snapshot publication checks', code == 303)

        # This package exercise intentionally runs before the broader page
        # lifecycle publishes the homepage. Publish the existing draft through
        # its real guarded HTTP editor only for public-renderer acceptance, then
        # restore the original draft before returning to the wider fixture.
        code, page_list = req('/admin/pages')
        home_match = re.search(
            r'<td>home</td><td>draft</td><td><a href="/admin/page\?id=([1-9][0-9]*)"',
            page_list)
        ensure('Public theme acceptance locates the existing private homepage draft',
               code == 200 and home_match is not None)
        home_id = home_match.group(1)
        code, home_form = req('/admin/page?id=' + home_id)
        home_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', home_form)
        ensure('Public theme acceptance binds the exact homepage revision',
               code == 200 and home_revision is not None)
        code, _ = req('/admin/page?id=' + home_id, {
            'csrf': csrf, 'revision': home_revision.group(1), 'slug': 'home',
            'title': 'Theme fixture home', 'body': 'Signed public theme acceptance.',
            'status': 'published', 'show_in_menu': '1', 'nav_position': '100'})
        ensure('Public theme acceptance publishes through the real guarded page editor', code == 303)

        code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme',
                                          'id': 'v1-blueprint-regression', 'action': 'enable'})
        ensure('Installed Theme Blueprint v1 selects through the guarded administrator action',
               code == 303)
        code, v1_home = req('/')
        ensure('Installed Theme Blueprint v1 retains the real public core compatibility renderer',
               code == 200 and 'data-theme-schema="v1"' in v1_home
               and 'data-theme-blueprint="v1-blueprint-regression-home-v1"' in v1_home
               and 'data-theme-profile=' not in v1_home
               and 'src="/theme-asset/hero_background"' in v1_home)
        code, v1_studio = req(
            '/admin/design/theme-slots?theme=v1-blueprint-regression&page=videos')
        code_canvas, v1_canvas = req(
            '/admin/design/theme-slots/canvas?theme=v1-blueprint-regression&page=videos')
        ensure('Installed v1 theme uses the safe core fallback layer tree and private page canvas',
               code == 200 and 'Neutral page composition' in v1_studio
               and '<option value="videos" selected>' in v1_studio
               and code_canvas == 200 and 'theme-studio-canvas-page' in v1_canvas
               and 'data-theme-schema="v1"' in v1_canvas
               and 'src="/assets/theme-slot-canvas.js"' in v1_canvas
               and '/theme.css' not in v1_canvas and 'srcdoc=' not in v1_canvas)
        code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme',
                                          'id': 'v1-blueprint-regression', 'action': 'disable'})
        ensure('Installed v1 regression theme is explicitly disabled before v2 activation',
               code == 303)

        def artwork_request(path, method='GET', browser=opener):
            request = urllib.request.Request(f'http://127.0.0.1:{port}{path}', method=method)
            try:
                response = browser.open(request, timeout=12)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, dict(response.headers.items()), response.read()

        code, _, hidden_teaser_asset = artwork_request(
            f'/public-teaser-asset/galleries/{asset_id}', browser=anonymous)
        ensure('Public teaser preview remains hidden until its CMS page is independently published',
               code == 404 and hidden_teaser_asset == b'')
        code, _, hidden_catalog_asset = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', browser=anonymous)
        ensure('Public catalog preview remains hidden until its CMS page is independently published',
               code == 404 and hidden_catalog_asset == b'')

        code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme', 'id': 'midnight-luxury',
                                          'action': 'enable'})
        ensure('Published artwork theme can be selected through guarded admin action', code == 303)
        code, public_theme = req('/')
        home_section_art, home_global_roles = section_art(public_theme)
        expected_global_art = ['lighting_overlays', 'theme_decorations']
        expected_home_art = {
            'lead': ['hero_background', 'hero_cutout_primary'],
            'previews': ['gallery_preview_backgrounds', 'gallery_preview_backgrounds'],
            'membership': ['membership_banner_backgrounds'],
            'about': ['about_cutout'],
            'updates': ['section_backgrounds'],
        }
        public_facts = {
            'status': code,
            'professional': 'professional-theme' in public_theme,
            'package': 'theme-package-midnight-luxury' in public_theme,
            'layout': 'theme-layout-editorial-split' in public_theme,
            'background': 'src="/theme-asset/hero_background"' in public_theme,
            'cutout': f'src="/theme-public-asset/hero_cutout_primary/{asset_id}"' in public_theme,
            'schema': 'data-theme-schema="v2"' in public_theme,
            'profile': 'data-theme-profile="editorial"' in public_theme,
            'sections': re.findall(r'data-theme-component="([^"]+)"', public_theme)
                        == ['hero', 'gallery-collections', 'membership-comparison',
                            'biography', 'update-journal'],
            'section_art': (home_section_art == expected_home_art
                            and home_global_roles == expected_global_art),
            'component_css': 'href="/assets/theme-public-components.css"' in public_theme,
            'demo_key': 'demo-hero_cutout_primary' in public_theme,
            'demo_path': 'assets/demo-creator-cutout.png' in public_theme,
        }
        if public_facts != {'status': 200, 'professional': True, 'package': True, 'layout': True,
                            'background': True, 'cutout': True, 'schema': True, 'profile': True,
                            'sections': True, 'section_art': True, 'component_css': True,
                            'demo_key': False, 'demo_path': False}:
            raise AssertionError('Installed public homepage composition mismatch: '
                                 + json.dumps(public_facts, sort_keys=True)
                                 + ' body=' + repr(public_theme[:1200]))
        ensure('Installed public homepage composes signed background and explicitly published cutout', True)
        ensure('Installed public professional-theme footer exposes required safety navigation',
               all(label in public_theme for label in ['>18+</span>', '>Privacy</a>', '>Terms</a>',
                                                        '>Support</a>', '>Report content</a>']))
        code, headers, public_css = artwork_request('/theme-public.css?page=home')
        ensure('Public placement CSS is bounded normalized data without publisher URLs or markup',
               code == 200 and headers.get('Content-Type') == 'text/css; charset=UTF-8'
               and b'left:12%;' in public_css and b'url(' not in public_css
               and b'assets/' not in public_css and b'</style>' not in public_css)
        code, headers, body = artwork_request(
            f'/theme-public-asset/hero_cutout_primary/{asset_id}')
        ensure('Exact-role published cutout delivery rechecks the immutable public snapshot',
               code == 200 and body == replacement_png and headers.get('Content-Type') == 'image/png'
               and headers.get('X-Content-Type-Options') == 'nosniff')
        code, _, about_body = artwork_request(f'/theme-public-asset/about_cutout/{asset_id}')
        ensure('Explicitly published about cutout is authorized only for its signed role',
               code == 200 and about_body == replacement_png)
        code, _, _ = artwork_request(f'/theme-public-asset/callout_cutout/{asset_id}')
        ensure('Published cutout cannot be replayed under an unpublished signed role', code == 404)
        code, headers, body = artwork_request(
            f'/theme-public-asset/hero_cutout_primary/{asset_id}', 'HEAD')
        ensure('Exact-role published cutout HEAD is bodyless with verified length',
               code == 200 and body == b'' and headers.get('Content-Length') == str(len(replacement_png)))
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': [],
                                  'mode': 'theme-public-shell', 'theme': 'midnight-luxury',
                                  'assetId': asset_id}),
                text=True, cwd=root, timeout=120, check=True)

        inner_pages = {
            'galleries': ('Galleries', {'lead': ['gallery_banner_background'], 'collections': ['gallery_preview_backgrounds']}),
            'videos': ('Videos', {'lead': ['section_backgrounds'], 'featured': ['section_backgrounds'], 'collections': ['section_backgrounds']}),
            'about': ('About', {'lead': ['about_cutout']}),
            'updates': ('Updates', {'lead': ['section_backgrounds'], 'journal': ['section_backgrounds']}),
            'membership': ('Membership', {'lead': ['membership_banner_background'], 'comparison': ['membership_banner_backgrounds']}),
            'contact': ('Contact', {'lead': ['section_backgrounds'], 'safety': ['footer_background_optional']}),
            'privacy': ('Privacy', {'lead': ['footer_background_optional'], 'safety': ['footer_background_optional']}),
            'terms': ('Terms', {'lead': ['footer_background_optional'], 'safety': ['footer_background_optional']}),
            'support': ('Support', {'lead': ['footer_background_optional'], 'safety': ['footer_background_optional']}),
            'legal-safety': ('Legal and safety', {'lead': ['footer_background_optional'], 'safety': ['footer_background_optional']}),
            'report-content': ('Report content', {'lead': ['footer_background_optional'], 'safety': ['footer_background_optional']}),
        }
        inner_page_ids = {}
        for position, (slug, (title, sections)) in enumerate(inner_pages.items(), 1):
            code, _ = req('/admin/page', {
                'csrf': csrf, 'slug': slug, 'title': title,
                'body': f'Installed signed {title.lower()} page acceptance.',
                'status': 'published', 'show_in_menu': '1', 'nav_position': str(position)})
            ensure(f'Installed inner page {slug} publishes through the guarded editor', code == 303)
            code, inner_html = req('/p/' + slug)
            page_id = 'legal_safety' if slug in ('privacy', 'terms', 'support', 'legal-safety', 'report-content') else slug
            actual_sections, global_roles = section_art(inner_html)
            expected_sections = ({**sections,
                                  'collections': ['gallery_preview_backgrounds',
                                                  'gallery_preview_backgrounds']}
                                 if slug == 'galleries' else sections)
            section_roles = [role for roles in expected_sections.values() for role in roles]
            ensure(f'Installed inner page {slug} binds only signed v2 section artwork',
                   code == 200 and 'data-theme-schema="v2"' in inner_html
                   and f'theme-page-{page_id}' in inner_html
                   and 'href="/assets/theme-public-components.css"' in inner_html
                   and actual_sections == expected_sections
                   and global_roles == expected_global_art
                   and 'demo-creator-cutout' not in inner_html
                   and '/members/library/' not in inner_html and '$9.99' not in inner_html)
            if slug == 'membership':
                ensure('Installed membership page renders the exact escaped published name order only',
                       inner_html.count('data-public-membership-options') == 1
                       and inner_html.index('Night Pass') < inner_html.index('Founders &lt;Circle&gt;')
                       and 'Private Draft 999' not in inner_html
                       and 'data-public-membership-empty' not in inner_html
                       and all(value not in inner_html for value in [
                           '$9.99', '/month', '/ month', 'benefit', '/members/library/',
                           'member count', 'content count', 'Buy now', 'Subscribe']))
            if slug in catalog_copy:
                entry = catalog_copy[slug]
                ensure(f'Installed {slug} page renders exactly one explicit public catalog snapshot',
                       inner_html.count(f'data-public-catalog="{slug}"') == 1
                       and entry['title'] in inner_html and entry['description'] in inner_html
                       and 'data-public-catalog-empty' not in inner_html
                       and 'data-public-teaser-snapshot' not in inner_html
                       and all(value not in inner_html for value in [
                           '$9.99', '/month', '/ month', '/members/library/',
                           'member count', 'content count', 'Buy now', 'Subscribe']))
                if slug == 'galleries':
                    ensure('Installed gallery catalog binds the approved preview to its exact public entry key',
                           f'/public-catalog-asset/galleries/gallery-public/{asset_id}' in inner_html)
                if slug == 'videos':
                    ensure('Installed video catalog links only to the existing protected member library shell',
                           'href="/members/library"' in inner_html
                           and '/members/library/' not in inner_html
                           and '/stream/' not in inner_html and '/downloads/' not in inner_html)
            elif slug in teaser_copy:
                teaser_title, teaser_summary = teaser_copy[slug]
                ensure(f'Installed {slug} page renders exactly one explicit public teaser snapshot',
                       inner_html.count(f'data-public-teaser-snapshot="{slug}"') == 1
                       and teaser_title in inner_html and teaser_summary in inner_html
                       and 'data-public-teaser-empty' not in inner_html
                       and all(value not in inner_html for value in [
                           '$9.99', '/month', '/ month', '/members/library/',
                           'member count', 'content count', 'Buy now', 'Subscribe']))
                if slug == 'galleries':
                    ensure('Installed gallery route binds the approved preview to the route-scoped public controller',
                           f'/public-teaser-asset/galleries/{asset_id}' in inner_html)
        code, inner_list = req('/admin/pages')
        ensure('Installed inner-page publication is persisted in the real database',
               code == 200 and all(f'<td>{slug}</td><td>published</td>' in inner_list
                                   for slug in inner_pages))
        for slug in inner_pages:
            match = re.search(rf'<td>{re.escape(slug)}</td><td>published</td><td><a href="/admin/page\?id=([1-9][0-9]*)"', inner_list)
            ensure(f'Installed inner page {slug} retains an editable persisted identity', match is not None)
            inner_page_ids[slug] = match.group(1)

        code, filtered_gallery = req('/p/galleries?category=Editorial&q=Gallery')
        code_empty, empty_gallery = req('/p/galleries?q=Video%20Public%20Preview')
        code_cross, cross_video = req('/p/videos?q=Gallery%20Public%20Preview')
        catalog_surfaces = []
        for body in [filtered_gallery, empty_gallery, cross_video]:
            surface = PublicCatalogSurfaceParser()
            surface.feed(body)
            catalog_surfaces.append(surface)
        filtered_surface, empty_surface, cross_surface = catalog_surfaces
        ensure('Installed catalog combines its exact public category and search filters',
               code == 200 and 'Gallery Public Preview' in filtered_gallery
               and ('data-public-catalog-entry', 'gallery-public') in filtered_surface.attributes
               and 'data-public-catalog-empty' not in filtered_gallery)
        ensure('Installed catalog unmatched search returns a truthful empty result',
               code_empty == 200
               and not any(name == 'data-public-catalog-entry' for name, _ in empty_surface.attributes)
               and 'data-public-catalog-empty' in empty_gallery)
        ensure('Installed catalog search cannot borrow a public entry from another route',
               code_cross == 200 and cross_surface.catalogs == 1
               and 'Gallery Public Preview' not in ' '.join(cross_surface.text)
               and not any(name == 'data-public-catalog-entry' for name, _ in cross_surface.attributes)
               and 'data-public-catalog-empty' in cross_video)
        ensure('Installed public catalog DOM exposes no visible or structured total/count',
               all(surface.catalogs == 1
                   and re.search(r'\b(?:total|count)\b', ' '.join(surface.text), re.I) is None
                   and re.search(r'\b(?:total|count)\b', ' '.join(surface.structured), re.I) is None
                   and all(re.search(r'\b(?:total|count)\b', name, re.I) is None
                           and re.search(r'\b(?:total|count)\b', value, re.I) is None
                           for name, value in surface.attributes)
                   for surface in catalog_surfaces))
        malformed_snapshot = public_catalog_state('galleries')
        for suffix in ['category%5B%5D=Editorial', 'q%5B%5D=Gallery',
                       'category=' + ('x' * 41), 'category=%00', 'category=%FF',
                       'q=' + ('x' * 81), 'q=%00', 'q=%FF',
                       'page%5B%5D=1', 'page=0', 'page=51', 'page=abc']:
            bad_path = '/p/galleries?' + suffix
            bad_code, _, bad_body = artwork_request(bad_path, browser=anonymous)
            bad_head, bad_headers, bad_head_body = artwork_request(bad_path, 'HEAD', anonymous)
            ensure('Malformed catalog query fails closed without publishing or mutating state: ' + suffix,
                   bad_code == 200 and b'Gallery Public Preview' not in bad_body
                   and b'data-public-catalog-empty' in bad_body
                   and bad_head == 200 and bad_head_body == b''
                   and bad_headers.get('Content-Type', '').startswith('text/html')
                   and public_catalog_state('galleries') == malformed_snapshot)

        public_snapshot_before_reads = public_membership_state()
        code, _, anonymous_membership = artwork_request('/p/membership', browser=anonymous)
        head_code, head_headers, head_body = artwork_request('/p/membership', 'HEAD', anonymous)
        ensure('Anonymous GET and HEAD reveal only the published tier-name snapshot without mutation',
               code == 200 and b'Night Pass' in anonymous_membership
               and b'Founders &lt;Circle&gt;' in anonymous_membership
               and b'Private Draft 999' not in anonymous_membership
               and head_code == 200 and head_body == b''
               and head_headers.get('Content-Type', '').startswith('text/html')
               and public_membership_state() == public_snapshot_before_reads)
        for section, entry in catalog_copy.items():
            before = public_catalog_state(section)
            code, _, body = artwork_request('/p/' + section, browser=anonymous)
            head_code, head_headers, head_body = artwork_request('/p/' + section, 'HEAD', anonymous)
            ensure(f'Anonymous GET and HEAD reveal only the explicit {section} catalog without mutation',
                   code == 200 and entry['title'].encode() in body
                   and b'data-public-teaser-snapshot' not in body
                   and head_code == 200 and head_body == b''
                   and head_headers.get('Content-Type', '').startswith('text/html')
                   and public_catalog_state(section) == before)
        for section in ('updates',):
            teaser_title, _ = teaser_copy[section]
            before = public_teaser_state(section)
            code, _, body = artwork_request('/p/' + section, browser=anonymous)
            head_code, head_headers, head_body = artwork_request('/p/' + section, 'HEAD', anonymous)
            ensure(f'Anonymous GET and HEAD reveal only the explicit {section} snapshot without mutation',
                   code == 200 and teaser_title.encode() in body
                   and head_code == 200 and head_body == b''
                   and head_headers.get('Content-Type', '').startswith('text/html')
                   and public_teaser_state(section) == before)
        code, asset_headers, teaser_asset_body = artwork_request(
            f'/public-teaser-asset/galleries/{asset_id}', browser=anonymous)
        head_code, head_headers, head_body = artwork_request(
            f'/public-teaser-asset/galleries/{asset_id}', 'HEAD', anonymous)
        ensure('Anonymous gallery preview GET and HEAD serve only the approved exact bytes',
               code == 200 and teaser_asset_body == replacement_png
               and asset_headers.get('Content-Type') == 'image/png'
               and head_code == 200 and head_body == b''
               and head_headers.get('Content-Length') == str(len(replacement_png)))
        post_code, _, post_body = artwork_request(
            f'/public-teaser-asset/galleries/{asset_id}', 'POST', anonymous)
        wrong_code, _, wrong_body = artwork_request(
            f'/public-teaser-asset/videos/{asset_id}', browser=anonymous)
        overflow_code, _, overflow_body = artwork_request(
            '/public-teaser-asset/galleries/9999999999999999999', browser=anonymous)
        ensure('Public teaser asset controller refuses mutation and cross-route asset reuse',
               post_code == 405 and post_body == b'' and wrong_code == 404 and wrong_body == b''
               and overflow_code == 404 and overflow_body == b'')
        code, catalog_asset_headers, catalog_asset_body = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', browser=anonymous)
        head_code, head_headers, head_body = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', 'HEAD', anonymous)
        post_code, _, post_body = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', 'POST', anonymous)
        wrong_section, _, wrong_section_body = artwork_request(
            f'/public-catalog-asset/videos/gallery-public/{asset_id}', browser=anonymous)
        wrong_key, _, wrong_key_body = artwork_request(
            f'/public-catalog-asset/galleries/video-public/{asset_id}', browser=anonymous)
        ensure('Catalog preview route serves exact approved bytes and refuses mutation or binding replay',
               code == 200 and catalog_asset_body == replacement_png
               and catalog_asset_headers.get('Content-Type') == 'image/png'
               and head_code == 200 and head_body == b''
               and head_headers.get('Content-Length') == str(len(replacement_png))
               and post_code == 405 and post_body == b''
               and wrong_section == 404 and wrong_section_body == b''
               and wrong_key == 404 and wrong_key_body == b'')
        code, _ = req('/admin/public-catalogs', {
            'csrf': csrf, 'action': 'unpublish', 'section': 'videos',
            'published_revision': '2', 'confirmation': 'UNPUBLISH PUBLIC CATALOG'})
        code_empty, unpublished_video = req('/p/videos')
        ensure('Installed typed unpublish removes only the public Video snapshot',
               code == 303 and code_empty == 200
               and 'Video Public Preview' not in unpublished_video
               and 'data-public-catalog-empty' in unpublished_video
               and json.loads(public_catalog_state('videos')['draft_json'])[0]['key'] == 'video-public')
        code, _ = req('/admin/public-catalogs', {
            'csrf': csrf, 'action': 'publish', 'section': 'videos', 'revision': '3',
            'confirmation': 'PUBLISH PUBLIC CATALOG'})
        code_restored, restored_video = req('/p/videos')
        ensure('Installed catalog republishes only the retained private draft after explicit confirmation',
               code == 303 and code_restored == 200 and 'Video Public Preview' in restored_video)
        for tier_id in (night_id, founders_id):
            subprocess.run(['php', 'tests/mysql_http_fixture.php', 'set-public-membership-active',
                            tier_id, '0'], cwd=root, timeout=20, check=True, capture_output=True)
        code, inactive_membership = req('/p/membership')
        ensure('Deactivated published tiers disappear immediately into a truthful empty state',
               code == 200 and 'Night Pass' not in inactive_membership
               and 'Founders &lt;Circle&gt;' not in inactive_membership
               and 'data-public-membership-empty' in inactive_membership)
        for tier_id in (night_id, founders_id):
            subprocess.run(['php', 'tests/mysql_http_fixture.php', 'set-public-membership-active',
                            tier_id, '1'], cwd=root, timeout=20, check=True, capture_output=True)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_publish', 'revision': '2',
            'confirmation': 'PUBLISH MEMBERSHIP NAMES'})
        code_after_publish, restored_membership = req('/p/membership')
        ensure('Manager can republish the retained private draft after eligibility recovery',
               code == 303 and code_after_publish == 200
               and restored_membership.index('Night Pass')
                   < restored_membership.index('Founders &lt;Circle&gt;'))

        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            subprocess.run(
                ['node', str(root / 'tests/theme_section_art_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'artifactPrefix': 'midnight-installed',
                                  'legacyBodyClass': 'theme-rose-ivory', 'routes': [
                    {'path': '/p/' + slug,
                     'page': ('legal_safety' if slug == 'privacy' else slug),
                     'sections': ({**sections,
                                   'collections': ['gallery_preview_backgrounds',
                                                   'gallery_preview_backgrounds']}
                                  if slug == 'galleries' else sections),
                     'globals': expected_global_art,
                     **({'membershipNames': ['Night Pass', 'Founders <Circle>']}
                        if slug == 'membership' else {}),
                     **({'catalog': {'section': slug, 'title': catalog_copy[slug]['title']}}
                        if slug in catalog_copy else {}),
                      **({'videoFeature': {'title': catalog_copy['videos']['title']}}
                         if slug == 'videos' else {}),
                     **({'teaser': {'section': slug, 'title': teaser_copy[slug][0]}}
                        if slug == 'updates' else {})}
                    for slug, (_, sections) in inner_pages.items()
                    if slug in ('galleries', 'videos', 'about', 'updates', 'membership', 'contact', 'privacy')
                ]}),
                text=True, cwd=root, timeout=180, check=True)

        code, pre_revocation_about = req('/p/about')
        pre_parser = SectionArtParser()
        pre_parser.feed(pre_revocation_about)
        ensure('Installed revocation proof starts from the exact published about cutout binding',
               code == 200
               and pre_parser.sections == {'lead': ['about_cutout']}
               and pre_parser.section_sources == {
                   'lead': [f'/theme-public-asset/about_cutout/{asset_id}']}
               and pre_parser.global_roles == expected_global_art)
        subprocess.run(['php', 'tests/mysql_http_fixture.php', 'set-design-public-ok',
                        str(asset_id), '0'], cwd=root, timeout=20, check=True,
                       capture_output=True)
        code, revoked_about = req('/p/about')
        revoked_parser = SectionArtParser()
        revoked_parser.feed(revoked_about)
        ensure('Installed public_ok revocation removes local section art on a fresh page request',
               code == 200
               and 'data-theme-section="lead"' in revoked_about
               and 'data-theme-asset-key="about_cutout"' in revoked_about
               and revoked_parser.sections == {}
               and revoked_parser.section_sources == {}
               and revoked_parser.global_roles == expected_global_art
               and f'/theme-public-asset/about_cutout/{asset_id}' not in revoked_about)
        code, _, _ = artwork_request(f'/theme-public-asset/about_cutout/{asset_id}')
        ensure('Installed public_ok revocation immediately refuses exact-role byte re-request', code == 404)
        code, _, revoked_catalog_asset = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', browser=anonymous)
        code_page, revoked_gallery_page = req('/p/galleries')
        ensure('Catalog preview revocation removes bytes without borrowing or removing safe public copy',
               code == 404 and revoked_catalog_asset == b'' and code_page == 200
               and 'Gallery Public Preview' in revoked_gallery_page
               and f'/public-catalog-asset/galleries/gallery-public/{asset_id}' not in revoked_gallery_page)
        subprocess.run(['php', 'tests/mysql_http_fixture.php', 'set-design-public-ok',
                        str(asset_id), '1'], cwd=root, timeout=20, check=True,
                       capture_output=True)
        code, _, restored_about = artwork_request(f'/theme-public-asset/about_cutout/{asset_id}')
        ensure('Disposable revocation proof restores only the pre-existing public-safe fixture state',
               code == 200 and restored_about == replacement_png)
        code, _, restored_catalog_asset = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', browser=anonymous)
        ensure('Catalog preview returns only after the approved asset row and retained bytes recover',
               code == 200 and restored_catalog_asset == replacement_png)
        try:
            catalog_asset_path.write_bytes(b'\0' * len(replacement_png))
            code_page, stale_gallery_page = req('/p/galleries')
            stale_code, _, stale_body = artwork_request(
                f'/public-catalog-asset/galleries/gallery-public/{asset_id}', browser=anonymous)
            stale_head, _, stale_head_body = artwork_request(
                f'/public-catalog-asset/galleries/gallery-public/{asset_id}', 'HEAD', anonymous)
            ensure('Installed stale catalog preview bytes suppress page image and fail closed for GET and HEAD',
                   code_page == 200 and 'Gallery Public Preview' in stale_gallery_page
                   and f'/public-catalog-asset/galleries/gallery-public/{asset_id}' not in stale_gallery_page
                   and stale_code == 404 and stale_body == b''
                   and stale_head == 404 and stale_head_body == b'')
        finally:
            catalog_asset_path.write_bytes(replacement_png)
        code, _, recovered_catalog_asset = artwork_request(
            f'/public-catalog-asset/galleries/gallery-public/{asset_id}', browser=anonymous)
        ensure('Installed stale-byte proof restores the exact approved disposable fixture',
               code == 200 and recovered_catalog_asset == replacement_png)

        for slug, page_id in inner_page_ids.items():
            if slug in ('membership', 'galleries', 'videos', 'about', 'updates', 'contact'):
                continue
            code, form = req('/admin/page?id=' + page_id)
            revision = re.search(r'name="revision" value="([1-9][0-9]*)"', form)
            ensure(f'Installed inner page {slug} reloads before cleanup', code == 200 and revision is not None)
            title = inner_pages[slug][0]
            code, _ = req('/admin/page?id=' + page_id, {
                'csrf': csrf, 'revision': revision.group(1), 'slug': slug, 'title': title,
                'body': f'Installed signed {title.lower()} page acceptance.',
                'status': 'draft', 'show_in_menu': '1', 'nav_position': '100'})
            ensure(f'Installed inner page {slug} returns to draft after acceptance', code == 303)

        release_directions = {
            'midnight-luxury': ('editorial-split', 'midnight', 'invitation', 'editorial', 'gilded', 'editorial'),
            'red-velvet': ('cinema-panel', 'red-room', 'crimson-bar', 'lounge', 'cinema', 'showcase'),
            'neon-nights': ('neon-stage', 'neon', 'neon-pills', 'club-stage', 'glow-grid', 'showcase'),
            'pink-obsession': ('playful-grid', 'obsession', 'script-line', 'diary', 'polaroid', 'editorial'),
            'monochrome': ('gallery-grid', 'chaos', 'torn-strip', 'collage', 'zine', 'showcase'),
            'cyber-afterdark': ('asymmetric-console', 'cinema', 'marquee', 'screening', 'reel', 'showcase'),
        }
        home_components = {
            'midnight-luxury': ['hero', 'gallery-collections', 'membership-comparison',
                                'biography', 'update-journal'],
            'red-velvet': ['hero', 'gallery-collections', 'biography',
                           'membership-comparison', 'video-collections'],
            'neon-nights': ['hero', 'video-collections', 'gallery-collections',
                            'membership-comparison', 'biography'],
            'pink-obsession': ['hero', 'gallery-collections', 'update-journal',
                               'biography', 'membership-comparison'],
            'monochrome': ['hero', 'gallery-collections', 'video-collections',
                           'biography', 'membership-comparison'],
            'cyber-afterdark': ['hero', 'video-feature', 'video-collections',
                                'biography', 'membership-comparison'],
        }
        home_supporting_art = {
            'midnight-luxury': {
                'previews': ['gallery_preview_backgrounds', 'gallery_preview_backgrounds'],
                'membership': ['membership_banner_backgrounds'], 'about': ['about_cutout'],
                'updates': ['section_backgrounds']},
            'red-velvet': {'latest': ['gallery_preview_backgrounds'],
                           'membership': ['membership_banner_backgrounds'],
                           'explore': ['section_backgrounds']},
            'neon-nights': {'videos': ['section_backgrounds'],
                            'galleries': ['gallery_preview_backgrounds'],
                            'membership': ['membership_banner_backgrounds']},
            'pink-obsession': {'galleries': ['gallery_preview_backgrounds'],
                               'updates': ['section_backgrounds'],
                               'membership': ['membership_banner_backgrounds']},
            'monochrome': {'galleries': ['gallery_preview_backgrounds'],
                           'videos': ['section_backgrounds'],
                           'membership': ['membership_banner_backgrounds']},
            'cyber-afterdark': {'featured': ['section_backgrounds'],
                                'videos': ['gallery_preview_backgrounds'],
                                'membership': ['membership_banner_backgrounds']},
        }
        creator_geometry = {
            'midnight-luxury': {
                'desktop': {'x': 78, 'y': 54, 'scale': 78, 'alignment': 'end'},
                'tablet': {'x': 70, 'y': 55, 'scale': 68, 'alignment': 'end'},
                'mobile': {'x': 50, 'y': 58, 'scale': 60, 'alignment': 'center'}},
            'red-velvet': {
                'desktop': {'x': 28, 'y': 53, 'scale': 98, 'alignment': 'start'},
                'tablet': {'x': 34, 'y': 55, 'scale': 84, 'alignment': 'start'},
                'mobile': {'x': 50, 'y': 60, 'scale': 72, 'alignment': 'center'}},
            'neon-nights': {
                'desktop': {'x': 75, 'y': 52, 'scale': 96, 'alignment': 'end'},
                'tablet': {'x': 69, 'y': 54, 'scale': 82, 'alignment': 'end'},
                'mobile': {'x': 50, 'y': 60, 'scale': 72, 'alignment': 'center'}},
            'pink-obsession': {
                'desktop': {'x': 25, 'y': 52, 'scale': 92, 'alignment': 'start'},
                'tablet': {'x': 32, 'y': 54, 'scale': 80, 'alignment': 'start'},
                'mobile': {'x': 50, 'y': 58, 'scale': 70, 'alignment': 'center'}},
            'monochrome': {
                'desktop': {'x': 27, 'y': 51, 'scale': 100, 'alignment': 'start'},
                'tablet': {'x': 34, 'y': 53, 'scale': 86, 'alignment': 'start'},
                'mobile': {'x': 50, 'y': 59, 'scale': 76, 'alignment': 'center'}},
            'cyber-afterdark': {
                'desktop': {'x': 24, 'y': 54, 'scale': 94, 'alignment': 'start'},
                'tablet': {'x': 31, 'y': 56, 'scale': 82, 'alignment': 'start'},
                'mobile': {'x': 50, 'y': 61, 'scale': 70, 'alignment': 'center'}},
        }
        studio_cookies = [
            {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
            for handler in opener.handlers
            if isinstance(handler, urllib.request.HTTPCookieProcessor)
            for cookie in handler.cookiejar
            if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
        ]
        for theme_id, (layout, family, navigation, hero, cards, profile) in release_directions.items():
            if theme_id != 'midnight-luxury':
                fixture, _, _, _ = build_art_theme(theme_id, theme_id)
                code, _ = upload({'csrf': csrf, 'action': 'install'}, fixture)
                ensure(f'{theme_id} signed composition fixture installs through real HTTP', code == 303)
            for canvas_page in ('home', 'videos', 'membership'):
                code, theme_canvas = req(
                    f'/admin/design/theme-slots/canvas?theme={theme_id}&page={canvas_page}')
                ensure(f'{theme_id} {canvas_page} private canvas re-verifies and renders its signed composition',
                       code == 200
                       and f'data-theme-blueprint="{theme_id}-{canvas_page}-v2"' in theme_canvas
                       and 'data-theme-schema="v2"' in theme_canvas
                       and 'theme-studio-canvas-page' in theme_canvas
                       and 'src="/assets/theme-slot-canvas.js"' in theme_canvas
                       and '/theme.css' not in theme_canvas
                       and 'srcdoc=' not in theme_canvas)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': studio_cookies, 'mode': 'theme-cutout-demo',
                                      'theme': theme_id,
                                      'geometryRole': ('callout_cutout' if theme_id == 'midnight-luxury'
                                                       else 'about_cutout'),
                                      'geometry': creator_geometry[theme_id]}),
                    text=True, cwd=root, timeout=120, check=True)
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': studio_cookies, 'mode': 'theme-shell-preview',
                                      'theme': theme_id, 'family': family}),
                    text=True, cwd=root, timeout=120, check=True)
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'cookies': studio_cookies, 'mode': 'theme-teaser-editor',
                                      'theme': theme_id, 'family': family}),
                    text=True, cwd=root, timeout=120, check=True)
            code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme', 'id': theme_id,
                                              'action': 'enable'})
            ensure(f'{theme_id} selects through the guarded administrator action', code == 303)
            code, themed_home = req('/')
            initial_state = 'replacement' if theme_id == 'midnight-luxury' else 'removed'
            blueprint_version = 2
            home_art = {
                'lead': (['hero_background', 'hero_cutout_primary']
                         if initial_state == 'replacement' else ['hero_background']),
                **home_supporting_art[theme_id],
            }
            ensure(f'{theme_id} renders its installed core-owned full-page composition',
                   code == 200 and f'theme-package-{theme_id}' in themed_home
                   and f'theme-layout-{layout}' in themed_home
                   and f'theme-family-{family}' in themed_home
                   and f'theme-nav-{navigation}' in themed_home
                   and f'theme-cards-{cards}' in themed_home
                   and f'theme-hero-{hero}' in themed_home
                   and f'data-theme-blueprint="{theme_id}-home-v{blueprint_version}"' in themed_home
                   and f'data-theme-schema="v{blueprint_version}"' in themed_home
                   and f'data-theme-profile="{profile}"' in themed_home
                   and 'src="/theme-asset/hero_background"' in themed_home
                   and ((f'/theme-public-asset/hero_cutout_primary/{asset_id}' in themed_home)
                        if initial_state == 'replacement' else ('/theme-public-asset/' not in themed_home))
                   and 'demo-creator-cutout' not in themed_home
                   and '$9.99' not in themed_home)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                home_catalog_sections = {
                    'gallery-collections': 'galleries',
                    'video-collections': 'videos',
                }
                home_catalogs = [
                    {'section': home_catalog_sections[component],
                     'title': catalog_copy[home_catalog_sections[component]]['title']}
                    for component in home_components[theme_id]
                    if component in home_catalog_sections
                ]
                subprocess.run(
                    ['node', str(root / 'tests/theme_section_art_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                      'artifactPrefix': theme_id,
                                      'legacyBodyClass': 'theme-rose-ivory', 'routes': [
                        {'path': '/', 'page': 'home', 'sections': {
                            **home_art}, 'globals': expected_global_art,
                         'membershipNames': ['Night Pass', 'Founders <Circle>'],
                         'catalogs': home_catalogs,
                         **({'videoFeature': {'title': catalog_copy['videos']['title']}}
                            if 'video-feature' in home_components[theme_id] else {}),
                         **({'teaser': {'section': 'updates',
                                        'title': teaser_copy['updates'][0]}}
                            if 'update-journal' in home_components[theme_id] else {})},
                        {'path': '/p/membership', 'page': 'membership',
                         'sections': inner_pages['membership'][1], 'globals': expected_global_art,
                         'membershipNames': ['Night Pass', 'Founders <Circle>']},
                        *[{'path': '/p/' + section, 'page': section,
                           'sections': ({}
                                        if section == 'about' and theme_id != 'midnight-luxury'
                                        else ({**inner_pages[section][1],
                                               'collections': ['gallery_preview_backgrounds',
                                                               'gallery_preview_backgrounds']}
                                              if theme_id == 'midnight-luxury' and section == 'galleries'
                                              else inner_pages[section][1])),
                           'globals': expected_global_art,
                           **({'catalog': {'section': section, 'title': catalog_copy[section]['title']}}
                              if section in catalog_copy else {}),
                            **({'videoFeature': {'title': catalog_copy['videos']['title']}}
                               if section == 'videos' else {}),
                           **({'teaser': {'section': section, 'title': teaser_copy[section][0]}}
                              if section == 'updates' else {})}
                          for section in ('galleries', 'videos', 'about', 'updates', 'contact')],
                    ]}),
                    text=True, cwd=root, timeout=180, check=True)
            code, member_login = req('/members/login')
            ensure(f'{theme_id} safely wraps the installed credential shell with core identity only',
                   code == 200 and 'member-theme' in member_login
                   and f'theme-package-{theme_id}' in member_login
                   and f'theme-family-{family}' in member_login
                   and 'Protected core access' in member_login
                   and '/theme.css' not in member_login and '/theme-public.css' not in member_login
                   and 'theme-public-layer' not in member_login)
            if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                subprocess.run(
                    ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                    input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': [],
                                      'mode': 'theme-composition', 'theme': theme_id,
                                      'layout': layout, 'family': family, 'navigation': navigation,
                                      'hero': hero, 'cards': cards, 'cutoutState': initial_state,
                                      'assetId': asset_id, 'blueprintVersion': blueprint_version,
                                      'profile': profile,
                                      'sections': home_components[theme_id]}),
                    text=True, cwd=root, timeout=120, check=True)
            if theme_id != 'midnight-luxury':
                replacement = {'csrf': csrf, 'theme_id': theme_id,
                               'theme_slot_action': 'save', 'revision': '0'}
                replacement.update(slot_fields('hero_background', 'package', 'package_asset',
                                               'assets/backgrounds/hero-environment-v2.webp'))
                replacement.update(slot_fields('hero_cutout_primary', 'design', 'design_asset',
                                               asset_id, desktop_x=12))
                code, _ = req('/admin/design/theme-slots', replacement)
                ensure(f'{theme_id} replacement cutout persists independently from its background', code == 303)
                code, _ = req('/admin/design/theme-slots', {
                    'csrf': csrf, 'theme_id': theme_id, 'theme_slot_action': 'publish',
                    'revision': '1', 'confirm_publication': '1'})
                ensure(f'{theme_id} explicit replacement publication succeeds', code == 303)
                code, replaced_home = req('/')
                ensure(f'{theme_id} publishes the replacement without exposing its demo cutout',
                       code == 200 and 'src="/theme-asset/hero_background"' in replaced_home
                       and f'/theme-public-asset/hero_cutout_primary/{asset_id}' in replaced_home
                       and 'demo-creator-cutout' not in replaced_home)
                if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
                    subprocess.run(
                        ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                        input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': [],
                                          'mode': 'theme-composition', 'theme': theme_id,
                                          'layout': layout, 'family': family, 'navigation': navigation,
                                          'hero': hero, 'cards': cards, 'cutoutState': 'replacement',
                                          'assetId': asset_id, 'blueprintVersion': blueprint_version,
                                          'profile': profile,
                                          'sections': home_components[theme_id]}),
                        text=True, cwd=root, timeout=120, check=True)
                code, _ = req('/admin/design/theme-slots', {
                    'csrf': csrf, 'theme_id': theme_id, 'theme_slot_action': 'unpublish',
                    'published_revision': '1', 'confirm_publication': '1'})
                ensure(f'{theme_id} replacement can be safely unpublished', code == 303)

        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_unpublish', 'published_revision': '3',
            'confirmation': 'remove public tier names'})
        retained_public_membership = public_membership_state()
        ensure('Public membership unpublish requires exact typed confirmation',
               code == 422 and retained_public_membership['published_json'] is not None)
        code, _ = req('/admin/tiers', {
            'csrf': csrf, 'action': 'public_unpublish', 'published_revision': '3',
            'confirmation': 'UNPUBLISH MEMBERSHIP NAMES'})
        code_after_unpublish, unpublished_membership = req('/p/membership')
        unpublished_state = public_membership_state()
        ensure('Explicit unpublish removes public names but preserves the private ordered draft',
               code == 303 and code_after_unpublish == 200
               and 'data-public-membership-empty' in unpublished_membership
               and 'Night Pass' not in unpublished_membership
               and unpublished_state['published_json'] is None
               and json.loads(unpublished_state['draft_json']) == [int(night_id), int(founders_id)])
        for retained_section in ('galleries', 'videos', 'about', 'updates', 'contact'):
            retained_page_id = inner_page_ids[retained_section]
            code, retained_form = req('/admin/page?id=' + retained_page_id)
            retained_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', retained_form)
            ensure(f'{retained_section} page reloads after installed six-theme acceptance',
                   code == 200 and retained_revision is not None)
            code, _ = req('/admin/page?id=' + retained_page_id, {
                'csrf': csrf, 'revision': retained_revision.group(1), 'slug': retained_section,
                'title': inner_pages[retained_section][0],
                'body': f'Installed signed {retained_section} page acceptance.',
                'status': 'draft', 'show_in_menu': '1', 'nav_position': '100'})
            ensure(f'{retained_section} page returns to private draft after installed acceptance', code == 303)

        membership_page_id = inner_page_ids['membership']
        code, membership_form = req('/admin/page?id=' + membership_page_id)
        membership_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', membership_form)
        ensure('Membership page reloads after installed six-theme acceptance',
               code == 200 and membership_revision is not None)
        code, _ = req('/admin/page?id=' + membership_page_id, {
            'csrf': csrf, 'revision': membership_revision.group(1), 'slug': 'membership',
            'title': 'Membership', 'body': 'Installed signed membership page acceptance.',
            'status': 'draft', 'show_in_menu': '1', 'nav_position': '100'})
        ensure('Membership page returns to private draft after installed acceptance', code == 303)
        code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme', 'id': 'midnight-luxury',
                                          'action': 'enable'})
        ensure('Synthetic cutout theme is reselected before publication-revocation checks', code == 303)
        code, _ = req('/admin/design/theme-slots', {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'theme_slot_action': 'restore',
            'revision': '2', 'source_revision': '1', 'confirm_restore': '1'})
        ensure('Theme-slot history restore creates a new private revision', code == 303)
        code, _ = req('/admin/design/theme-slots', {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'theme_slot_action': 'unpublish',
            'published_revision': '2', 'confirm_publication': '1'})
        ensure('Unpublish removes only the immutable publication assignment', code == 303)
        code, public_theme = req('/')
        ensure('Unpublishing removes the creator cutout while retaining signed environment artwork',
               code == 200 and 'src="/theme-asset/hero_background"' in public_theme
               and f'/theme-public-asset/hero_cutout_primary/{asset_id}' not in public_theme)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': [],
                                  'mode': 'theme-composition', 'theme': 'midnight-luxury',
                                  'layout': 'editorial-split', 'family': 'midnight',
                                  'navigation': 'invitation', 'hero': 'editorial', 'cards': 'gilded',
                                  'cutoutState': 'removed', 'assetId': asset_id,
                                  'blueprintVersion': 2, 'profile': 'editorial',
                                  'sections': home_components['midnight-luxury']}),
                text=True, cwd=root, timeout=120, check=True)
        code, _, _ = artwork_request(f'/theme-public-asset/hero_cutout_primary/{asset_id}')
        ensure('Unpublished creator cutout immediately loses public delivery authorization', code == 404)
        code, home_form = req('/admin/page?id=' + home_id)
        home_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', home_form)
        ensure('Public theme acceptance reloads the advanced homepage revision',
               code == 200 and home_revision is not None)
        code, _ = req('/admin/page?id=' + home_id, {
            'csrf': csrf, 'revision': home_revision.group(1), 'slug': 'home',
            'title': 'Welcome', 'body': 'Your membership website is being prepared.',
            'status': 'draft', 'show_in_menu': '1', 'nav_position': '100'})
        ensure('Public theme acceptance restores the original private homepage state', code == 303)
        removal = {'csrf': csrf, 'theme_id': 'midnight-luxury',
                   'theme_slot_action': 'save', 'revision': '3'}
        removal.update(slot_fields('hero_background', 'package', 'package_asset',
                                   'assets/backgrounds/hero-environment-v2.webp'))
        removal.update(slot_fields('hero_cutout_primary', 'none'))
        code, _ = req('/admin/design/theme-slots', removal)
        ensure('Creator removal saves without deleting the independent background assignment', code == 303)
        code, removed = req(studio_path)
        background_card = re.search(r'data-slot-role="hero_background".*?</article>', removed, re.S)
        cutout_card = re.search(r'data-slot-role="hero_cutout_primary".*?</article>', removed, re.S)
        ensure('Removed cutout canonicalizes away while background artwork remains assigned',
               code == 200 and 'name="revision" value="4"' in removed
               and background_card is not None and re.search(
                   r'value="assets/backgrounds/hero-environment-v2\.webp"[^>]* selected',
                   background_card.group(0)) is not None
               and cutout_card is not None and '<option value="none" selected>' in cutout_card.group(0))
        ensure('Creator assignment removal does not delete uploaded bytes',
               all((root / 'storage/design-assets' / name).read_bytes() == value
                   for name, value in cutout_files.items()))
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            videos_page_id = inner_page_ids.get('videos')
            if videos_page_id is None:
                publish_code, _ = req('/admin/page', {
                    'csrf': csrf, 'slug': 'videos', 'title': 'Videos',
                    'body': 'Installed private-theme draft isolation fixture.',
                    'status': 'published', 'show_in_menu': '0', 'nav_position': '50'})
                if publish_code == 303:
                    list_code, videos_page_list = req('/admin/pages')
                    videos_match = re.search(
                        r'<td>videos</td><td>published</td><td><a href="/admin/page\?id=([1-9][0-9]*)"',
                        videos_page_list)
                    ensure('Slot-studio mutation proof lists the newly persisted Videos page',
                           list_code == 200 and videos_match is not None)
                    videos_page_id = videos_match.group(1) if videos_match is not None else None
            else:
                code, videos_form = req('/admin/page?id=' + videos_page_id)
                videos_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', videos_form)
                ensure('Slot-studio mutation proof reloads the exact persisted Videos page',
                       code == 200 and videos_revision is not None)
                publish_code, _ = req('/admin/page?id=' + videos_page_id, {
                    'csrf': csrf, 'revision': videos_revision.group(1),
                    'slug': 'videos', 'title': 'Videos',
                    'body': 'Installed private-theme draft isolation fixture.',
                    'status': 'published', 'show_in_menu': '0', 'nav_position': '50'})
            ensure('Slot-studio mutation proof publishes the exact core Videos route first',
                   publish_code == 303)
            ensure('Slot-studio mutation proof retains an exact persisted Videos identity',
                   videos_page_id is not None)
            # The browser mutates section_backgrounds. Exercise /p/videos because that
            # exact list role is consumed there; comparing / would be causally
            # insensitive because the bounded home presentation does not read it.
            unpublished_section_marker = (b'left:31%;top:-12%;transform:translate(-50%,-50%) '
                                          b'scale(1.43);z-index:11;')
            code, public_before_slot_studio = req('/p/videos')
            ensure('Slot-studio mutation proof captures a public route that consumes the tested list role',
                   code == 200 and 'data-theme-layer="section_backgrounds-0"' in public_before_slot_studio)
            code, css_headers_before_slot_studio, public_css_before_slot_studio = artwork_request(
                '/theme-public.css?page=videos')
            ensure('Slot-studio mutation proof captures the consumed role placement CSS before editing',
                   code == 200
                   and css_headers_before_slot_studio.get('Content-Type') == 'text/css; charset=UTF-8'
                   and b'data-theme-layer="section_backgrounds-0"' in public_css_before_slot_studio
                   and unpublished_section_marker not in public_css_before_slot_studio)
            design_asset_bytes_before_slot_studio = {
                path.name: path.read_bytes()
                for path in (root / 'storage/design-assets').iterdir()
                if path.is_file()
            }
            studio_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': studio_cookies, 'mode': 'theme-slot-studio',
                                  'theme': 'midnight-luxury'}),
                # This mode captures the full Studio page, exercises persisted
                # layer mutations and closes Chromium before returning. Hosted
                # runners have twice completed all assertions just under 120s
                # and then been killed during browser cleanup. Keep a finite
                # mode-specific budget without weakening any assertion.
                text=True, cwd=root, timeout=180, check=True)
            code, public_after_slot_studio = req('/p/videos')
            css_code_after_slot_studio, _, public_css_after_slot_studio = artwork_request(
                '/theme-public.css?page=videos')
            design_asset_bytes_after_slot_studio = {
                path.name: path.read_bytes()
                for path in (root / 'storage/design-assets').iterdir()
                if path.is_file()
            }
            ensure('Private duplicate, delete and draft persistence leave the published presentation byte-identical',
                   code == 200 and public_after_slot_studio == public_before_slot_studio
                   and css_code_after_slot_studio == 200
                   and public_css_after_slot_studio == public_css_before_slot_studio
                   and unpublished_section_marker not in public_css_after_slot_studio)
            ensure('Private duplicate, delete and draft persistence leave every stored design asset byte-identical',
                   design_asset_bytes_after_slot_studio == design_asset_bytes_before_slot_studio)
            code, videos_form = req('/admin/page?id=' + videos_page_id)
            videos_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', videos_form)
            ensure('Slot-studio mutation proof reloads Videos after public causal acceptance',
                   code == 200 and videos_revision is not None)
            code, _ = req('/admin/page?id=' + videos_page_id, {
                'csrf': csrf, 'revision': videos_revision.group(1),
                'slug': 'videos', 'title': 'Videos',
                'body': 'Installed private-theme draft isolation fixture.',
                'status': 'draft', 'show_in_menu': '0', 'nav_position': '50'})
            ensure('Slot-studio mutation proof restores Videos to a private draft', code == 303)

        galleries_page_id = inner_page_ids['galleries']
        code, galleries_form = req('/admin/page?id=' + galleries_page_id)
        galleries_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', galleries_form)
        ensure('Contextual catalog proof reloads the exact persisted Galleries page',
               code == 200 and galleries_revision is not None)
        code, _ = req('/admin/page?id=' + galleries_page_id, {
            'csrf': csrf, 'revision': galleries_revision.group(1),
            'slug': 'galleries', 'title': 'Galleries',
            'body': 'Installed contextual public catalog acceptance fixture.',
            'status': 'published', 'show_in_menu': '0', 'nav_position': '40'})
        ensure('Contextual catalog proof publishes the owning core route first', code == 303)
        catalog_studio_path = ('/admin/design/theme-slots?theme=midnight-luxury'
                               '&page=galleries&core_editor=public-catalogs')
        code, contextual_catalog_studio = req(catalog_studio_path)
        ensure('Installed Studio exposes the core-owned Galleries catalog inspector without framing admin UI',
               code == 200 and 'data-core-editor-panel="public-catalogs"' in contextual_catalog_studio
               and 'data-core-editor-section="galleries"' in contextual_catalog_studio
               and 'data-select-core-editor="public-catalogs"' in contextual_catalog_studio
               and 'name="return_context" value="theme-studio"' in contextual_catalog_studio
               and 'name="theme_id" value="midnight-luxury"' in contextual_catalog_studio
               and '<iframe src="/admin/public-catalogs' not in contextual_catalog_studio
               and 'data-core-editor-panel="public-teasers"' not in contextual_catalog_studio)
        code, catalog_canvas_before = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=galleries')
        public_code, catalog_public_before = req('/p/galleries')
        catalog_before = public_catalog_state('galleries')
        ensure('Contextual catalog proof captures the current explicit authoritative snapshot',
               code == 200 and public_code == 200
               and 'Gallery Public Preview' in catalog_canvas_before
               and 'Gallery Public Preview' in catalog_public_before
               and catalog_before['published_revision'] is not None
               and 'data-public-catalog="galleries"' in catalog_canvas_before)

        contextual_catalog_fields = catalog_fields('galleries', catalog_before['revision'])
        contextual_catalog_fields.update({
            'return_context': 'theme-studio', 'theme_id': 'midnight-luxury',
            'title[0]': 'Featured Gallery Public Preview',
            'description[0]': 'A new deliberately public gallery description selected by the site owner.'})
        bad_catalog_return = dict(contextual_catalog_fields)
        bad_catalog_return['return_context'] = 'https://attacker.example/return'
        code, _, _ = post_with_location('/admin/public-catalogs', bad_catalog_return)
        ensure('Contextual catalog refuses arbitrary return targets without mutation',
               code == 422 and public_catalog_state('galleries') == catalog_before)
        code, location, _ = post_with_location('/admin/public-catalogs', contextual_catalog_fields)
        saved_contextual_catalog = public_catalog_state('galleries')
        ensure('Contextual Studio catalog save returns by exact same-origin 303 and changes only its private draft',
               code == 303
               and location == ('/admin/design/theme-slots?theme=midnight-luxury&page=galleries'
                                 '&core_editor=public-catalogs&catalog_result=draft'
                                 '#theme-studio-core-editor')
               and saved_contextual_catalog['revision'] == catalog_before['revision'] + 1
               and saved_contextual_catalog['published_revision'] == catalog_before['published_revision']
               and saved_contextual_catalog['published_json'] == catalog_before['published_json'])
        code, catalog_canvas_draft = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=galleries')
        public_code, catalog_public_draft = req('/p/galleries')
        ensure('Private contextual catalog save leaves installed canvas and public route byte-identical',
               code == 200 and public_code == 200
               and catalog_canvas_draft == catalog_canvas_before
               and catalog_public_draft == catalog_public_before)
        code, _, _ = post_with_location('/admin/public-catalogs', contextual_catalog_fields)
        ensure('Contextual Studio catalog stale revision is refused without draft or publication changes',
               code == 422 and public_catalog_state('galleries') == saved_contextual_catalog)

        code, location, _ = post_with_location('/admin/public-catalogs', {
            'csrf': csrf, 'action': 'publish', 'section': 'galleries',
            'revision': str(saved_contextual_catalog['revision']),
            'confirmation': 'PUBLISH PUBLIC CATALOG', 'return_context': 'theme-studio',
            'theme_id': 'midnight-luxury'})
        published_contextual_catalog = public_catalog_state('galleries')
        ensure('Explicit contextual catalog publication returns exactly to Studio and advances the snapshot',
               code == 303
               and location == ('/admin/design/theme-slots?theme=midnight-luxury&page=galleries'
                                 '&core_editor=public-catalogs&catalog_result=published'
                                 '#theme-studio-core-editor')
               and published_contextual_catalog['published_revision'] == published_contextual_catalog['revision']
               and published_contextual_catalog['published_json'] == saved_contextual_catalog['draft_json'])
        code, catalog_canvas_published = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=galleries')
        public_code, catalog_public_published = req('/p/galleries')
        ensure('Explicit catalog publication propagates to installed Studio canvas and public route',
               code == 200 and public_code == 200
               and catalog_canvas_published != catalog_canvas_before
               and catalog_public_published != catalog_public_before
               and 'Featured Gallery Public Preview' in catalog_canvas_published
               and 'Featured Gallery Public Preview' in catalog_public_published)
        code, returned_catalog_studio = req(location)
        ensure('Post-publication Studio return reselects catalog inspector and reports the outcome',
               code == 200 and 'data-initial-core-editor="public-catalogs"' in returned_catalog_studio
               and 'Public catalog snapshot published.' in returned_catalog_studio)

        code, location, _ = post_with_location('/admin/public-catalogs', {
            'csrf': csrf, 'action': 'unpublish', 'section': 'galleries',
            'published_revision': str(published_contextual_catalog['published_revision']),
            'confirmation': 'UNPUBLISH PUBLIC CATALOG', 'return_context': 'theme-studio',
            'theme_id': 'midnight-luxury'})
        unpublished_contextual_catalog = public_catalog_state('galleries')
        ensure('Explicit contextual catalog unpublish retains draft and removes only public snapshot',
               code == 303
               and location == ('/admin/design/theme-slots?theme=midnight-luxury&page=galleries'
                                 '&core_editor=public-catalogs&catalog_result=unpublished'
                                 '#theme-studio-core-editor')
               and unpublished_contextual_catalog['draft_json'] == saved_contextual_catalog['draft_json']
               and unpublished_contextual_catalog['published_revision'] is None
               and unpublished_contextual_catalog['published_json'] is None)
        code, catalog_canvas_unpublished = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=galleries')
        public_code, catalog_public_unpublished = req('/p/galleries')
        ensure('Explicit catalog unpublish propagates truthful empty catalog to canvas and public route',
               code == 200 and public_code == 200
               and 'data-public-catalog-empty' in catalog_canvas_unpublished
               and 'data-public-catalog-empty' in catalog_public_unpublished
               and 'Featured Gallery Public Preview' not in catalog_canvas_unpublished
               and 'Featured Gallery Public Preview' not in catalog_public_unpublished)
        original_catalog_published = json.loads(catalog_before['published_json'])
        original_catalog_draft = json.loads(catalog_before['draft_json'])
        restore_published_fields = catalog_fields_from_items(
            'galleries', unpublished_contextual_catalog['revision'], original_catalog_published)
        code, _, _ = post_with_location('/admin/public-catalogs', restore_published_fields)
        restore_published_draft = public_catalog_state('galleries')
        ensure('Contextual catalog proof restores the retained public entries through the typed draft authority',
               code == 303
               and restore_published_draft['draft_json'] == catalog_before['published_json']
               and restore_published_draft['published_json'] is None)
        code, _, _ = post_with_location('/admin/public-catalogs', {
            'csrf': csrf, 'action': 'publish', 'section': 'galleries',
            'revision': str(restore_published_draft['revision']),
            'confirmation': 'PUBLISH PUBLIC CATALOG'})
        restored_catalog_publication = public_catalog_state('galleries')
        ensure('Contextual catalog proof republishes the exact retained public snapshot',
               code == 303
               and restored_catalog_publication['published_json'] == catalog_before['published_json'])
        restore_draft_fields = catalog_fields_from_items(
            'galleries', restored_catalog_publication['revision'], original_catalog_draft)
        code, _, _ = post_with_location('/admin/public-catalogs', restore_draft_fields)
        restored_catalog = public_catalog_state('galleries')
        code, catalog_canvas_restored = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=galleries')
        public_code, catalog_public_restored = req('/p/galleries')
        ensure('Contextual catalog proof restores exact draft/public JSON and installed rendered surfaces',
               code == 200 and public_code == 200
               and restored_catalog['draft_json'] == catalog_before['draft_json']
               and restored_catalog['published_json'] == catalog_before['published_json']
               and catalog_canvas_restored == catalog_canvas_before
               and catalog_public_restored == catalog_public_before)
        code, galleries_form = req('/admin/page?id=' + galleries_page_id)
        galleries_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', galleries_form)
        ensure('Contextual catalog proof reloads Galleries after public acceptance',
               code == 200 and galleries_revision is not None)
        code, _ = req('/admin/page?id=' + galleries_page_id, {
            'csrf': csrf, 'revision': galleries_revision.group(1),
            'slug': 'galleries', 'title': 'Galleries',
            'body': 'Installed contextual public catalog acceptance fixture.',
            'status': 'draft', 'show_in_menu': '0', 'nav_position': '40'})
        ensure('Contextual catalog proof restores Galleries to private draft', code == 303)

        updates_page_id = inner_page_ids['updates']
        code, updates_form = req('/admin/page?id=' + updates_page_id)
        updates_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', updates_form)
        ensure('Contextual teaser proof reloads the exact persisted Updates page',
               code == 200 and updates_revision is not None)
        code, _ = req('/admin/page?id=' + updates_page_id, {
            'csrf': csrf, 'revision': updates_revision.group(1),
            'slug': 'updates', 'title': 'Updates',
            'body': 'Installed contextual public teaser acceptance fixture.',
            'status': 'published', 'show_in_menu': '0', 'nav_position': '60'})
        ensure('Contextual teaser proof publishes the owning core route first', code == 303)
        teaser_studio_path = ('/admin/design/theme-slots?theme=midnight-luxury'
                              '&page=updates&core_editor=public-teasers')
        code, contextual_studio = req(teaser_studio_path)
        ensure('Installed Studio exposes the core-owned Updates teaser inspector without framing admin UI',
               code == 200 and 'data-core-editor-panel="public-teasers"' in contextual_studio
               and 'data-core-editor-section="updates"' in contextual_studio
               and 'data-select-core-editor="public-teasers"' in contextual_studio
               and 'name="return_context" value="theme-studio"' in contextual_studio
               and 'name="theme_id" value="midnight-luxury"' in contextual_studio
               and '<iframe src="/admin/public-teasers' not in contextual_studio)
        code, teaser_canvas_before = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=updates')
        public_code, teaser_public_before = req('/p/updates')
        teaser_before = public_teaser_state('updates')
        ensure('Contextual teaser proof captures the current explicit public snapshot',
               code == 200 and public_code == 200
               and 'New public preview' in teaser_canvas_before
               and 'New public preview' in teaser_public_before
               and teaser_before['published_revision'] is not None)

        contextual_fields = {
            'csrf': csrf, 'action': 'save', 'section': 'updates',
            'revision': str(teaser_before['revision']), 'return_context': 'theme-studio',
            'theme_id': 'midnight-luxury'}
        for index in range(8):
            contextual_fields[f'title[{index}]'] = 'Featured public preview' if index == 0 else ''
            contextual_fields[f'summary[{index}]'] = ('A public preview selected by the site owner.'
                                                       if index == 0 else '')
            contextual_fields[f'asset_id[{index}]'] = ''
        code, location, _ = post_with_location('/admin/public-teasers', contextual_fields)
        saved_contextual = public_teaser_state('updates')
        ensure('Contextual Studio save returns by exact same-origin 303 and changes only the private teaser draft',
               code == 303
               and location == ('/admin/design/theme-slots?theme=midnight-luxury&page=updates'
                                 '&core_editor=public-teasers&teaser_result=draft'
                                 '#theme-studio-core-editor')
               and saved_contextual['revision'] == teaser_before['revision'] + 1
               and saved_contextual['published_revision'] == teaser_before['published_revision']
               and saved_contextual['published_json'] == teaser_before['published_json'])
        code, teaser_canvas_draft = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=updates')
        public_code, teaser_public_draft = req('/p/updates')
        ensure('Private contextual teaser save leaves installed canvas and public route byte-identical',
               code == 200 and public_code == 200
               and teaser_canvas_draft == teaser_canvas_before
               and teaser_public_draft == teaser_public_before)
        code, _, _ = post_with_location('/admin/public-teasers', contextual_fields)
        ensure('Contextual Studio stale revision is refused without changing draft or publication',
               code == 422 and public_teaser_state('updates') == saved_contextual)

        code, location, _ = post_with_location('/admin/public-teasers', {
            'csrf': csrf, 'action': 'publish', 'section': 'updates',
            'revision': str(saved_contextual['revision']),
            'confirmation': 'PUBLISH PUBLIC TEASERS', 'return_context': 'theme-studio',
            'theme_id': 'midnight-luxury'})
        published_contextual = public_teaser_state('updates')
        ensure('Explicit contextual publication returns exactly to Studio and advances the public snapshot',
               code == 303
               and location == ('/admin/design/theme-slots?theme=midnight-luxury&page=updates'
                                 '&core_editor=public-teasers&teaser_result=published'
                                 '#theme-studio-core-editor')
               and published_contextual['published_revision'] == published_contextual['revision']
               and published_contextual['published_json'] == saved_contextual['draft_json'])
        code, teaser_canvas_published = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=updates')
        public_code, teaser_public_published = req('/p/updates')
        ensure('Explicit teaser publication propagates to both installed Studio canvas and public route',
               code == 200 and public_code == 200
               and teaser_canvas_published != teaser_canvas_before
               and teaser_public_published != teaser_public_before
               and 'Featured public preview' in teaser_canvas_published
               and 'Featured public preview' in teaser_public_published)
        code, returned_studio = req(location)
        ensure('Post-publication Studio return reselects the inspector and reports the explicit outcome',
               code == 200 and 'data-initial-core-editor="public-teasers"' in returned_studio
               and 'Public teaser snapshot published.' in returned_studio)

        code, location, _ = post_with_location('/admin/public-teasers', {
            'csrf': csrf, 'action': 'unpublish', 'section': 'updates',
            'published_revision': str(published_contextual['published_revision']),
            'confirmation': 'UNPUBLISH PUBLIC TEASERS', 'return_context': 'theme-studio',
            'theme_id': 'midnight-luxury'})
        unpublished_contextual = public_teaser_state('updates')
        ensure('Explicit contextual unpublish retains the draft and removes only the public snapshot',
               code == 303
               and location == ('/admin/design/theme-slots?theme=midnight-luxury&page=updates'
                                 '&core_editor=public-teasers&teaser_result=unpublished'
                                 '#theme-studio-core-editor')
               and unpublished_contextual['draft_json'] == saved_contextual['draft_json']
               and unpublished_contextual['published_revision'] is None
               and unpublished_contextual['published_json'] is None)
        code, teaser_canvas_unpublished = req(
            '/admin/design/theme-slots/canvas?theme=midnight-luxury&page=updates')
        public_code, teaser_public_unpublished = req('/p/updates')
        ensure('Explicit teaser unpublish propagates the truthful empty state to canvas and public route',
               code == 200 and public_code == 200
               and 'data-public-teaser-empty' in teaser_canvas_unpublished
               and 'data-public-teaser-empty' in teaser_public_unpublished
               and 'Featured public preview' not in teaser_canvas_unpublished
               and 'Featured public preview' not in teaser_public_unpublished)
        code, updates_form = req('/admin/page?id=' + updates_page_id)
        updates_revision = re.search(r'name="revision" value="([1-9][0-9]*)"', updates_form)
        ensure('Contextual teaser proof reloads Updates after public acceptance',
               code == 200 and updates_revision is not None)
        code, _ = req('/admin/page?id=' + updates_page_id, {
            'csrf': csrf, 'revision': updates_revision.group(1),
            'slug': 'updates', 'title': 'Updates',
            'body': 'Installed contextual public teaser acceptance fixture.',
            'status': 'draft', 'show_in_menu': '0', 'nav_position': '60'})
        ensure('Contextual teaser proof restores Updates to a private draft', code == 303)

        code, wizard_baseline = req(studio_path)
        wizard_baseline_match = re.search(r'name="revision" value="([1-9][0-9]*)"', wizard_baseline)
        ensure('Batch wizard acceptance captures its immediate private and publication baseline',
               code == 200 and wizard_baseline_match is not None
               and 'No customization snapshot is published.' in wizard_baseline)
        wizard_baseline_revision = int(wizard_baseline_match.group(1))

        def wizard_post(fields, files=None):
            if files is None:
                data = urllib.parse.urlencode(fields).encode()
                request = urllib.request.Request(
                    f'http://127.0.0.1:{port}/admin/design/theme-slots/creator-wizard', data=data)
            else:
                boundary = 'ACCreatorBatch' + secrets.token_hex(16)
                parts = []
                for field, value in fields.items():
                    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"'
                                  f'\r\n\r\n{value}\r\n').encode())
                for index, image in enumerate(files):
                    parts.append((f'--{boundary}\r\nContent-Disposition: form-data; '
                                  'name="creator_cutouts[]"; '
                                  f'filename="creator-{index + 1}.png"\r\n'
                                  'Content-Type: image/png\r\n\r\n').encode()
                                 + image + b'\r\n')
                parts.append(f'--{boundary}--\r\n'.encode())
                request = urllib.request.Request(
                    f'http://127.0.0.1:{port}/admin/design/theme-slots/creator-wizard',
                    data=b''.join(parts), headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
            try:
                response = opener.open(request, timeout=12)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                return response.status, response.headers.get('Location', ''), response.read().decode(errors='replace')

        signed_background_path = (store / 'themes/midnight-luxury/payload/assets/backgrounds/'
                                  'hero-environment-v2.webp')
        signed_background_before = signed_background_path.read_bytes()
        code, wizard_start = req('/admin/design/theme-slots/creator-wizard?theme=midnight-luxury')
        ensure('Installed signed theme exposes a real five-step batch replacement entry',
               code == 200 and 'FIVE-STEP PRIVATE WORKFLOW' in wizard_start
               and 'Start private replacement wizard' in wizard_start)
        code, wizard_location, _ = wizard_post({
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'wizard_action': 'start'})
        ensure('Wizard starts from the exact optimistic private revision',
               code == 303 and re.fullmatch(
                   r'/admin/design/theme-slots/creator-wizard\?theme=midnight-luxury&wizard=[a-f0-9]{32}&step=1',
                   wizard_location) is not None)
        wizard_token = re.search(r'wizard=([a-f0-9]{32})', wizard_location).group(1)
        code, wizard_upload = req(wizard_location)
        ensure('Step 1 is a no-JavaScript-safe multi-upload form without a draft save action',
               code == 200 and '1. Upload creator images' in wizard_upload
               and 'name="creator_cutouts[]"' in wizard_upload and 'multiple required' in wizard_upload
               and 'name="wizard_action" value="upload"' in wizard_upload)
        code, assignment_location, _ = wizard_post({
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'wizard': wizard_token,
            'wizard_action': 'upload', 'public_use_confirm': '1'},
            [VISIBLE_RGBA_CUTOUT_PNG, VISIBLE_RGBA_CUTOUT_PNG])
        ensure('Step 1 accepts multiple transparent PNGs through private DesignImages controls',
               code == 303 and assignment_location.endswith('&step=2'))
        code, unchanged = req(studio_path)
        ensure('Uploading a batch does not save or publish theme customization',
               code == 200 and f'name="revision" value="{wizard_baseline_revision}"' in unchanged
               and 'No customization snapshot is published.' in unchanged)
        code, assignment_page = req(assignment_location)
        batch_ids = list(dict.fromkeys(re.findall(r'value="design:([1-9][0-9]*)"', assignment_page)))
        ensure('Step 2 lists only the two retained batch image identities and four declared creator roles',
               code == 200 and len(batch_ids) == 2
               and assignment_page.count('name="assignments[') == 4
               and 'assignments[hero_background]' not in assignment_page)
        assignments = {
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'wizard': wizard_token,
            'wizard_action': 'assign',
            'assignments[hero_cutout_primary][0]': 'design:' + batch_ids[0],
            'assignments[hero_cutout_secondary][0]': 'none',
            'assignments[about_cutout][0]': 'design:' + batch_ids[1],
            'assignments[callout_cutout][0]': 'none',
        }
        code, adjustment_location, _ = wizard_post(assignments)
        ensure('Step 2 assigns only blueprint-declared creator roles without saving the draft',
               code == 303 and adjustment_location.endswith('&step=3'))
        code, adjustment_page = req(adjustment_location)
        ensure('Step 3 exposes labelled desktop tablet and mobile transforms for every assigned cutout',
               code == 200 and adjustment_page.count('data-wizard-adjustment') == 2
               and all(f'name="cutouts[hero_cutout_primary][0][{device}_x]"' in adjustment_page
                       for device in ('desktop', 'tablet', 'mobile')))

        def wizard_adjustments(role, x):
            fields = {}
            prefix = f'cutouts[{role}][0]'
            for device in ('desktop', 'tablet', 'mobile'):
                fields.update({prefix + f'[{device}_x]': str(x), prefix + f'[{device}_y]': '6',
                               prefix + f'[{device}_scale]': '88', prefix + f'[{device}_layer]': '22',
                               prefix + f'[{device}_alignment]': 'center',
                               prefix + f'[{device}_visible]': '1'})
            fields.update({prefix + '[opacity]': '96', prefix + '[brightness]': '105',
                           prefix + '[contrast]': '110', prefix + '[shadow]': 'soft',
                           prefix + '[glow]': 'none', prefix + '[outline]': 'accent',
                           prefix + '[soft_fade]': 'soft'})
            return fields

        adjustment = {'csrf': csrf, 'theme_id': 'midnight-luxury', 'wizard': wizard_token,
                      'wizard_action': 'adjust'}
        adjustment.update(wizard_adjustments('hero_cutout_primary', 44))
        adjustment.update(wizard_adjustments('about_cutout', 33))
        code, preview_location, _ = wizard_post(adjustment)
        ensure('Step 3 validates bounded responsive controls and advances to private preview',
               code == 303 and preview_location.endswith('&step=4'))
        code, preview_page = req(preview_location)
        ensure('Step 4 renders all desktop tablet and mobile candidates without persisting demos',
               code == 200 and preview_page.count('data-wizard-static-preview') == 6
               and 'data-x="44"' in preview_page and 'data-x="33"' in preview_page
               and 'demo-creator-cutout' not in preview_page)
        code, unchanged = req(studio_path)
        ensure('Assignment and responsive preview still leave the optimistic draft untouched',
               code == 200
               and f'name="revision" value="{wizard_baseline_revision}"' in unchanged
               and 'No customization snapshot is published.' in unchanged)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            wizard_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}', 'cookies': wizard_cookies,
                                  'mode': 'theme-creator-wizard', 'wizardPath': preview_location}),
                text=True, cwd=root, timeout=120, check=True)
        code, review_location, _ = wizard_post({
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'wizard': wizard_token,
            'wizard_action': 'review'})
        ensure('Step 4 review remains a non-persisting server transition',
               code == 303 and review_location.endswith('&step=5'))
        code, review_page = req(review_location)
        ensure('Step 5 truthfully identifies the only private draft write and separate publication boundary',
               code == 200 and 'This is the only step that writes m40 customization state.' in review_page
               and 'Do not publish or activate anything.' in review_page)
        code, final_location, _ = wizard_post({
            'csrf': csrf, 'theme_id': 'midnight-luxury', 'wizard': wizard_token,
            'wizard_action': 'save', 'confirm_private_save': '1'})
        ensure('Final confirmation performs one optimistic private draft save',
               code == 303 and final_location.endswith('result=wizard-saved'))
        code, wizard_saved = req(final_location)
        background_card = re.search(r'data-slot-role="hero_background".*?</article>', wizard_saved, re.S)
        ensure('Saved batch increments exactly once while retaining background assignment and publication state',
               code == 200
               and f'name="revision" value="{wizard_baseline_revision + 1}"' in wizard_saved
               and 'No customization snapshot is published.' in wizard_saved
               and background_card is not None
               and 'assets/backgrounds/hero-environment-v2.webp' in background_card.group(0)
               and f'value="{batch_ids[0]}"' in wizard_saved and 'value="44"' in wizard_saved)
        ensure('Batch replacement leaves signed background package bytes unchanged',
               signed_background_path.read_bytes() == signed_background_before)

        code, headers, body = artwork_request(
            '/admin/theme-preview-asset/demo-hero_cutout_primary?id=midnight-luxury')
        ensure('Authenticated preview resolves only the signed logical cutout key',
               code == 200 and body == alpha_png and headers.get('Content-Type') == 'image/png'
               and headers.get('X-Content-Type-Options') == 'nosniff'
               and headers.get('Cache-Control') == 'private, no-store, max-age=0')
        code, headers, body = artwork_request(
            '/admin/theme-preview-asset/demo-hero_cutout_primary?id=midnight-luxury', 'HEAD')
        ensure('Authenticated artwork HEAD returns exact metadata without bytes',
               code == 200 and body == b'' and headers.get('Content-Length') == str(len(alpha_png))
               and headers.get('X-Content-Type-Options') == 'nosniff')
        preview_expectations = {
            'desktop': opaque_png, 'tablet': alpha_png, 'mobile': alpha_png,
            'backgrounds-only': opaque_png,
        }
        for variant, expected in preview_expectations.items():
            route = f'/admin/theme-preview-image/{variant}?id=midnight-luxury'
            code, headers, body = artwork_request(route)
            ensure(f'Authenticated {variant} marketplace preview returns exact signed local bytes',
                   code == 200 and body == expected and headers.get('Content-Type') == 'image/png'
                   and headers.get('Cache-Control') == 'private, no-store, max-age=0'
                   and headers.get('Cross-Origin-Resource-Policy') == 'same-origin')
            code, headers, body = artwork_request(route, 'HEAD')
            ensure(f'Authenticated {variant} marketplace preview supports bodyless HEAD',
                   code == 200 and body == b''
                   and headers.get('Content-Length') == str(len(expected)))
        code, _, _ = artwork_request(
            '/admin/theme-preview-image/desktop?id=midnight-luxury', browser=anonymous)
        ensure('Marketplace preview images require an authenticated package manager',
               code in (302, 303, 401, 403))
        code, _, _ = artwork_request('/admin/theme-preview-image/arbitrary?id=midnight-luxury')
        ensure('Marketplace preview route cannot address arbitrary variants or package paths', code == 404)
        signed_preview_path = store / 'themes/midnight-luxury/payload/assets/previews/desktop.png'
        signed_preview_path.write_bytes(alpha_png)
        code, _, _ = artwork_request('/admin/theme-preview-image/desktop?id=midnight-luxury')
        ensure('Marketplace preview delivery rechecks the exact signed generation after byte tampering',
               code == 404)
        signed_preview_path.write_bytes(opaque_png)
        code, _, _ = artwork_request('/admin/theme-preview-asset/..%2Fpackage.json?id=midnight-luxury')
        ensure('Artwork preview route refuses encoded traversal instead of accepting a package path', code == 404)
        code, _, _ = artwork_request(
            '/admin/theme-preview-asset/demo-hero_cutout_primary?id=midnight-luxury', browser=anonymous)
        ensure('Artwork preview route requires an authenticated package manager', code in (302, 303, 401, 403))
        code, headers, body = artwork_request('/theme-asset/hero_background')
        ensure('Public active artwork route emits verified bytes with bounded cache and nosniff',
               code == 200 and body == active_background
               and headers.get('Content-Type') == 'image/webp'
               and headers.get('Cache-Control') == 'public, max-age=300, must-revalidate'
               and headers.get('X-Content-Type-Options') == 'nosniff')
        code, headers, body = artwork_request('/theme-asset/hero_background', 'HEAD')
        ensure('Public artwork HEAD is bodyless and retains verified length and cache policy',
               code == 200 and body == b''
               and headers.get('Content-Length') == str(len(active_background))
               and headers.get('Cache-Control') == 'public, max-age=300, must-revalidate')
        code, headers, _ = artwork_request('/theme-asset/hero_background', 'POST')
        ensure('Public artwork route permits only GET and HEAD',
               code == 405 and headers.get('Allow') == 'GET, HEAD')
        code, _, _ = artwork_request('/theme-asset/assets_theme_css')
        ensure('Public artwork route cannot address arbitrary signed package files', code == 404)
        code, _, _ = artwork_request('/theme-asset/demo-hero_cutout_primary')
        ensure('Public artwork route never serves a signed demo creator cutout', code == 404)
        art_path = (store / 'themes/midnight-luxury/payload/assets/backgrounds/'
                    'hero-environment-v2.webp')
        art_path.write_bytes(b'tampered')
        code, _, _ = artwork_request('/theme-asset/hero_background')
        ensure('Public artwork route fails closed after signed hash tampering', code == 404)
        art_path.write_bytes(active_background)
        code, _ = req('/admin/packages', {'csrf': csrf, 'type': 'theme', 'id': 'midnight-luxury',
                                          'action': 'disable'})
        ensure('Artwork fixture can be disabled without changing its signed generation', code == 303)
        tamper_state = registry.read_bytes()
        theme_path.write_bytes(b'tampered')
        code, _ = req('/admin/theme-preview.css?id=http-theme')
        ensure('Real HTTP theme preview fails closed after payload tampering',
               code == 404 and registry.read_bytes() == tamper_state)
        theme_path.write_bytes(theme_css)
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

        # A second update frees the previous-version slot by retirement,
        # rather than rolling back. Exercise actual administrative POSTs.
        code, _ = upload(apply, update)
        ensure('Second verified update can be applied after rollback', code == 303 and prior.exists())
        updated = registry.read_bytes()
        code, page = req('/admin/packages')
        ensure('Retirement form advertises loss of rollback availability',
               code == 200 and 'name="action" value="retire_previous"' in page
               and 'ends rollback availability' in page)
        retire = dict(rollback, action='retire_previous')
        code, _ = req('/admin/packages', dict(retire, confirm_change='0'))
        ensure('Retirement requires explicit confirmation', code == 422 and prior.exists())
        code, _ = req('/admin/packages', dict(retire, csrf='bad'))
        ensure('Retirement requires valid CSRF', code == 403 and prior.exists())
        code, _ = req('/admin/packages', dict(retire, previous_version='0.9.0'))
        ensure('Stale retirement denied', code == 422 and prior.exists())
        remove = {'csrf': csrf, 'action': 'remove_package', 'type': 'module',
                  'id': 'http-acceptance', 'current_version': '1.1.0', 'confirm_change': '1'}
        code, _ = req('/admin/packages', remove)
        ensure('Removal blocked while previous version retained',
               code == 422 and prior.exists() and registry.read_bytes() == updated)
        existing_retired = set(store.glob('.retired-*'))
        code, _ = req('/admin/packages', retire)
        retired = set(store.glob('.retired-*')) - existing_retired
        ensure('Retirement retains exact previous bytes and frees rollback slot',
               code == 303 and not prior.exists() and len(retired) == 1
               and next(iter(retired)).joinpath('payload/readme.txt').read_bytes() == b'original fixture'
               and registry.read_bytes() == updated)
        code, _ = req('/admin/packages', retire)
        ensure('Replayed retirement cannot create another archive',
               code == 422 and set(store.glob('.retired-*')) == existing_retired | retired)
        code, page = req('/admin/packages')
        ensure('Removal control appears after retirement', code == 200
               and 'name="action" value="remove_package"' in page
               and 'retain private archive' in page and 'does not cancel billing' in page)
        toggle = {'csrf': csrf, 'type': 'module', 'id': 'http-acceptance', 'action': 'enable'}
        code, _ = req('/admin/packages', toggle)
        ensure('Updated data package can be enabled', code == 303)
        code, _ = req('/admin/packages', remove)
        ensure('Enabled package removal denied', code == 422 and installed.exists())
        dependent = build('1.0.0', b'dependent fixture', package_id='http-dependent',
                          dependencies=['http-acceptance'])
        code, _ = upload({'csrf': csrf, 'action': 'install'}, dependent)
        ensure('Signed dependent installed disabled', code == 303
               and not json.loads(registry.read_bytes())['modules']['http-dependent']['enabled'])
        code, _ = req('/admin/packages', dict(toggle, action='disable'))
        ensure('Current package can be disabled', code == 303)
        before_removal = registry.read_bytes()
        code, _ = req('/admin/packages', remove)
        ensure('Even disabled installed dependent prevents removal',
               code == 422 and registry.read_bytes() == before_removal and installed.exists())
        code, _ = req('/admin/packages', dict(remove, id='http-dependent', current_version='1.0.0'))
        ensure('Dependent can be removed first', code == 303
               and 'http-dependent' not in json.loads(registry.read_bytes())['modules'])
        before_removal = registry.read_bytes()
        for changed, status in [({'confirm_change': '0'}, 422), ({'csrf': 'bad'}, 403),
                                ({'current_version': '1.0.0'}, 422)]:
            code, _ = req('/admin/packages', dict(remove, **changed))
            ensure('Unsafe removal denied ' + next(iter(changed)),
                   code == status and installed.exists() and registry.read_bytes() == before_removal)
        existing_removed = set(store.glob('.removed-*'))
        code, _ = req('/admin/packages', remove)
        removed = set(store.glob('.removed-*')) - existing_removed
        ensure('Confirmed removal archives exact signed bytes and drops registry entry',
               code == 303 and not installed.exists() and len(removed) == 1
               and next(iter(removed)).joinpath('payload/readme.txt').read_bytes() == b'replacement fixture'
               and 'http-acceptance' not in json.loads(registry.read_bytes())['modules'])
        code, _ = req('/admin/packages', remove)
        ensure('Replayed removal cannot create another archive',
               code == 422 and set(store.glob('.removed-*')) == existing_removed | removed)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, base)
        ensure('Removed identifier can be reinstalled disabled using signed ZIP',
               code == 303 and (installed / 'payload/readme.txt').read_bytes() == b'original fixture'
               and not json.loads(registry.read_bytes())['modules']['http-acceptance']['enabled'])

        descriptor = json.dumps({'schema': 'admin-info-v1', 'title': 'Fixture <info>',
                                 'items': [{'label': 'Example', 'value': '<script>fixture</script>'}]}).encode()
        settings = [{'key': 'display_mode', 'label': 'Display mode', 'choices': ['Compact', 'Detailed'], 'default': 'Compact'}]
        info = build('1.0.0', descriptor, package_id='http-info', panel=True, settings=settings)
        code, _ = upload({'csrf': csrf, 'action': 'install'}, info)
        ensure('Signed information extension installs', code == 303)
        code, _ = req('/admin/packages', dict(toggle, id='http-info'))
        ensure('Information extension enables', code == 303)
        code, page = req('/admin/packages')
        digest = re.search(r'name="manifest_sha256" value="([a-f0-9]{64})"', page)
        ensure('Unapproved panel is hidden and permission form binds manifest', code == 200
               and 'Fixture &lt;info&gt;' not in page and digest is not None)
        grant = {'csrf': csrf, 'action': 'admin_info_grant', 'id': 'http-info',
                 'current_version': '1.0.0', 'manifest_sha256': digest.group(1),
                 'allow': '1', 'confirm_change': '1'}
        code, _ = req('/admin/packages', dict(grant, csrf='bad'))
        ensure('Panel permission CSRF enforced', code == 403)
        code, _ = req('/admin/packages', dict(grant, manifest_sha256='0'*64))
        ensure('Stale panel permission refused', code == 422)
        code, _ = req('/admin/packages', grant)
        ensure('Explicit permission succeeds', code == 303)
        code, page = req('/admin/packages')
        ensure('Panel rendered safely through actual admin HTTP',
               code == 200 and 'Fixture &lt;info&gt;' in page
               and '&lt;script&gt;fixture&lt;/script&gt;' in page and '<script>fixture</script>' not in page)
        code, _ = req('/admin/packages', dict(grant, allow='0'))
        ensure('Permission revocation succeeds', code == 303)
        code, page = req('/admin/packages')
        ensure('Revoked panel is hidden despite enabled module', code == 200 and 'Fixture &lt;info&gt;' not in page
               and json.loads(registry.read_bytes())['modules']['http-info']['enabled'])

        code, _ = req('/admin/packages', grant)
        ensure('Reapprove extension', code == 303)
        code, page = req('/admin/packages')
        ensure('Approved configurable extension links to dedicated visual workspace',
               code == 200 and '/admin/packages/configure?id=http-info' in page
               and 'Setup required' in page and 'name="settings[display_mode]"' not in page)
        code, _ = req('/admin/packages/configure?id=bad%2Fid')
        ensure('Malformed configuration identity is rejected before package lookup', code == 422)
        code, _ = req('/admin/packages/configure?id=http-acceptance')
        ensure('Package without approved signed settings has no configuration workspace', code == 404)
        code, _ = req('/admin/packages/configure?id=http-info', {'csrf': csrf})
        ensure('Configuration workspace is read-only; saves use guarded package action', code == 405)
        code, page = req('/admin/packages/configure?id=http-info')
        revision = re.search(r'name="settings_revision" value="([a-f0-9]{32})"', page)
        ensure('Dedicated settings workspace binds signed generation and safe choices',
               code == 200 and revision is not None and 'ADD-ON CONFIGURATION' in page
               and 'name="settings[display_mode]"' in page and 'type="password"' not in page)
        config = dict(grant, action='admin_info_settings', settings_revision=revision.group(1),
                      configuration_return='http-info')
        config.pop('allow')
        config['settings[display_mode]'] = 'Detailed'
        code, _ = req('/admin/packages', dict(config, **{'settings[display_mode]': 'Invalid'}))
        ensure('Unknown setting rejected over HTTP', code == 422)
        code, _ = req('/admin/packages', config)
        ensure('Settings saved over HTTP', code == 303)
        code, configured_page = req('/admin/packages/configure?id=http-info')
        ensure('Saved add-on configuration is visible and retains selected choice',
               code == 200 and 'Current configuration is saved.' in configured_page
               and '<option value="Detailed" selected>' in configured_page)
        code, catalog = req('/admin/packages?status=configured')
        ensure('Configured catalog filter distinguishes explicit choices from defaults',
               code == 200 and 'HTTP package fixture' in catalog and 'Configured' in catalog)
        if os.environ.get('AC_TEST_GATE8_BROWSER') == '1':
            configuration_cookies = [
                {'name': cookie.name, 'value': cookie.value, 'path': cookie.path}
                for handler in opener.handlers
                if isinstance(handler, urllib.request.HTTPCookieProcessor)
                for cookie in handler.cookiejar
                if cookie.domain in ('127.0.0.1', '127.0.0.1.local')
            ]
            subprocess.run(
                ['node', str(root / 'tests/gate8_authenticated_browser.mjs')],
                input=json.dumps({'origin': f'http://127.0.0.1:{port}',
                                  'cookies': configuration_cookies,
                                  'mode': 'addon-configuration', 'addon': 'http-info'}),
                text=True, cwd=root, timeout=120, check=True)
        code, _ = req('/admin/packages', config)
        ensure('Stale settings revision rejected over HTTP', code == 422)
        code, _ = req('/admin/packages', dict(toggle, id='http-info', action='disable'))
        ensure('Extension disabled before migration', code == 303)
        next_info = build('1.1.0', descriptor, package_id='http-info', panel=True, settings=settings,
                          migration={'from_version': '1.0.0', 'preserve': ['display_mode']})
        code, preview = upload({'csrf': csrf, 'action': 'preview_update'}, next_info)
        ensure('Migration preview succeeds', code == 200)
        expected = {}
        for field in ['id', 'type', 'publisher', 'current_version', 'proposed_version', 'archive_sha256']:
            match = re.search(r'name="' + field + r'" value="([^"]+)"', preview)
            ensure('Migration preview binds ' + field, match is not None)
            expected[field] = match.group(1)
        code, _ = upload(dict(expected, csrf=csrf, action='apply_update', confirm_change='1'), next_info)
        migrated = json.loads(registry.read_bytes())['modules']['http-info']
        ensure('HTTP update preserves signed compatible settings but clears permission',
               code == 303 and migrated['version'] == '1.1.0' and not migrated['enabled']
               and 'admin_info_grant' not in migrated
               and migrated['admin_info_settings']['values'] == {'display_mode': 'Detailed'})

        # Exercise the new mapping through genuine upload/update routes.
        code, _ = req('/admin/packages', dict(retire, id='http-info',
                       current_version='1.1.0', previous_version='1.0.0'))
        ensure('Retire prior generation before mapped settings update', code == 303)
        mapped_settings = [{'key': 'display_mode', 'label': 'Display mode',
                            'choices': ['Compact', 'Expanded'], 'default': 'Compact'}]
        mapped = build('1.2.0', descriptor, package_id='http-info', panel=True,
                       settings=mapped_settings, migration={'from_version': '1.1.0',
                       'preserve': [], 'map_choices': [{'key': 'display_mode',
                       'label': 'Display mode', 'from': 'Detailed', 'to': 'Expanded'}]})
        code, preview = upload({'csrf': csrf, 'action': 'preview_update'}, mapped)
        ensure('Mapped migration preview is nonmutating', code == 200
               and json.loads(registry.read_bytes())['modules']['http-info'] == migrated)
        expected = {}
        for field in ['id', 'type', 'publisher', 'current_version', 'proposed_version', 'archive_sha256']:
            match = re.search(r'name="' + field + r'" value="([^"]+)"', preview)
            ensure('Mapped migration preview binds ' + field, match is not None)
            expected[field] = match.group(1)
        code, _ = upload(dict(expected, csrf=csrf, action='apply_update', confirm_change='1'), mapped)
        updated = json.loads(registry.read_bytes())['modules']['http-info']
        ensure('Confirmed mapped update transforms only explicit setting and clears permission',
               code == 303 and updated['version'] == '1.2.0' and not updated['enabled']
               and 'admin_info_grant' not in updated
               and updated['admin_info_settings']['values'] == {'display_mode': 'Expanded'})
        code, _ = req('/admin/packages', dict(toggle, id='http-info'))
        ensure('Mapped generation enables', code == 303)
        code, page = req('/admin/packages')
        ensure('Mapped generation does not inherit extension permission',
               code == 200 and 'Fixture &lt;info&gt;' not in page)
        digest = hashlib.sha256((store / 'modules/http-info/package.json').read_bytes()).hexdigest()
        code, _ = req('/admin/packages', dict(grant, current_version='1.2.0',
                                             manifest_sha256=digest))
        ensure('Mapped generation can be independently approved', code == 303)
        code, page = req('/admin/packages')
        ensure('Mapped choice is rendered after independent approval', code == 200
               and 'Fixture &lt;info&gt;' in page and 'Expanded' in page)
