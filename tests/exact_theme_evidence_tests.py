"""Pure deterministic-manifest checks for exact installed theme evidence."""

import pathlib
import tempfile

from exact_theme_install_acceptance import (
    CREATOR_LIFECYCLE_VIEWPORTS,
    PUBLIC_ROUTES,
    SOURCE_VERSION,
    THEMES,
    VIEWPORTS,
    build_evidence_manifest,
    sha256_file,
)


checks = 0


def check(label, condition):
    global checks
    if not condition:
        raise AssertionError(label)
    checks += 1


def fixtures(directory: pathlib.Path):
    identities = []
    captures = []
    digest_keys = (
        'source_manifest_sha256', 'source_payload_tree_sha256',
        'candidate_receipt_sha256', 'manifest_sha256', 'signature_sha256',
        'generation_id', 'zip_sha256',
    )
    for theme_index, theme_id in enumerate(THEMES):
        identity = {
            'theme_id': theme_id,
            'display_name': 'Fixture ' + theme_id,
            'version': SOURCE_VERSION,
            'publisher': 'adult-core-studio',
            'zip_bytes': 1000 + theme_index,
            'installed_via': 'authenticated-admin-http-multipart',
            'signing_authority': 'ci-ephemeral-test-only',
            'rights_review_status': 'publisher_review_required',
            'commercial_approval': False,
        }
        for digest_index, key in enumerate(digest_keys):
            identity[key] = f'{theme_index + digest_index + 1:064x}'[-64:]
        identities.append(identity)
        for page, route in PUBLIC_ROUTES:
            for viewport, width, height in VIEWPORTS:
                state = ('core-protected-no-theme-art' if page == 'signin'
                         else 'public-backgrounds-without-creator-cutout')
                filename = f'{theme_id}-{page}-{viewport}.png'
                path = directory / filename
                path.write_bytes(f'{theme_id}\0{page}\0{viewport}'.encode())
                captures.append({
                    'theme_id': theme_id, 'route': route, 'page': page,
                    'viewport': viewport, 'width': width, 'height': height,
                    'creator_cutout_state': state, 'screenshot': filename,
                    'screenshot_sha256': sha256_file(path),
                    'screenshot_bytes': path.stat().st_size,
                    'generation_id': identity['generation_id'],
                    'creator_asset_sha256': None,
                })
        for viewport, width, height in VIEWPORTS:
            filename = f'{theme_id}-design-studio-{viewport}.png'
            path = directory / filename
            path.write_bytes(f'{theme_id}\0studio\0{viewport}'.encode())
            captures.append({
                'theme_id': theme_id,
                'route': (f'/admin/design/theme-slots?theme={theme_id}'
                          '&page=home&onboarding=creator-images&preview_cutouts=with'),
                'page': 'design_studio', 'viewport': viewport,
                'width': width, 'height': height,
                'creator_cutout_state': 'authenticated-preview-only-demo-cutouts',
                'screenshot': filename, 'screenshot_sha256': sha256_file(path),
                'screenshot_bytes': path.stat().st_size,
                'generation_id': identity['generation_id'],
                'creator_asset_sha256': None,
            })
        for viewport, width, height in CREATOR_LIFECYCLE_VIEWPORTS:
            for state_index, state in enumerate((
                    'public-creator-cutout-present',
                    'public-creator-cutout-removed',
                    'public-creator-cutout-replacement')):
                filename = f'{theme_id}-home-{viewport}-{state}.png'
                path = directory / filename
                path.write_bytes(f'{theme_id}\0{viewport}\0{state}'.encode())
                captures.append({
                    'theme_id': theme_id, 'route': '/', 'page': 'home',
                    'viewport': viewport, 'width': width, 'height': height,
                    'creator_cutout_state': state, 'screenshot': filename,
                    'screenshot_sha256': sha256_file(path),
                    'screenshot_bytes': path.stat().st_size,
                    'generation_id': identity['generation_id'],
                    'creator_asset_sha256': (
                        None if state == 'public-creator-cutout-removed'
                        else f'{theme_index + state_index + 50:064x}'[-64:]),
                })
    return identities, captures


with tempfile.TemporaryDirectory(prefix='ac-exact-theme-evidence-unit-') as temporary:
    directory = pathlib.Path(temporary)
    identities, captures = fixtures(directory)
    first = build_evidence_manifest(directory, identities, captures, '1' * 40)
    second = build_evidence_manifest(directory, list(reversed(identities)),
                                     list(reversed(captures)), '1' * 40)
    check('Manifest topology covers six exact themes', len(first['themes']) == 6)
    check('Manifest topology covers every public, sign-in and Studio viewport',
          len(first['captures']) == 216)
    check('Manifest ordering is deterministic across input order', first == second)
    check('Manifest keeps production and rights claims false',
          first['claims']['production_publisher_signed'] is False
          and first['claims']['rights_approved'] is False
          and first['claims']['commercial_gates_closed'] == 0)
    assigned = next(capture for capture in captures
                    if capture['creator_cutout_state'] == 'public-creator-cutout-present')
    assigned_digest = assigned['creator_asset_sha256']
    assigned['creator_asset_sha256'] = None
    try:
        build_evidence_manifest(directory, identities, captures, '1' * 40)
    except ValueError as error:
        check('Assigned creator evidence requires its exact asset digest',
              'lacks its exact asset digest' in str(error))
    else:
        raise AssertionError('Assigned creator evidence without an asset digest was accepted')
    assigned['creator_asset_sha256'] = assigned_digest
    captures[0]['route'] = '/wrong-route'
    try:
        build_evidence_manifest(directory, identities, captures, '1' * 40)
    except ValueError as error:
        check('Route and page identities cannot be separated', 'route differs' in str(error))
    else:
        raise AssertionError('Wrong screenshot route was accepted')
    captures[0]['route'] = dict(PUBLIC_ROUTES)[captures[0]['page']]
    changed = directory / captures[0]['screenshot']
    changed.write_bytes(b'tampered')
    try:
        build_evidence_manifest(directory, identities, captures, '1' * 40)
    except ValueError as error:
        check('Changed screenshot bytes are rejected', 'differ' in str(error))
    else:
        raise AssertionError('Changed screenshot bytes were accepted')

with tempfile.TemporaryDirectory(prefix='ac-exact-theme-evidence-secret-') as temporary:
    directory = pathlib.Path(temporary)
    identities, captures = fixtures(directory)
    (directory / 'forbidden-private.pem').write_text('not a real key', encoding='utf-8')
    try:
        build_evidence_manifest(directory, identities, captures, '2' * 40)
    except ValueError as error:
        check('Key material is rejected from the evidence directory', 'cannot enter' in str(error))
    else:
        raise AssertionError('Key material was accepted in browser evidence')

print(f'Passed {checks} exact theme evidence manifest checks.')
