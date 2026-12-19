"""Direct HTTP contract for InstallService hostname enforcement.

Uses an isolated synthetic installation and a mock denying license authority.
Never accesses Cajun Web Pro or a real MySQL database.
"""
import os
import pathlib
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

SOURCE = pathlib.Path(__file__).resolve().parents[1]

ROUTER = r"""<?php
declare(strict_types=1);
require getenv('AC_TEST_SOURCE') . '/src/Support/Autoload.php';

$root = (string) getenv('AC_TEST_ROOT');
$mode = (string) ($_GET['case'] ?? '');
if ($mode === 'insecure' || $mode === 'secure') {
    // Model a non-loopback browser request independently of the local socket.
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $_SERVER['HTTPS'] = $mode === 'secure' ? 'on' : 'off';
}
if ($mode === 'misbound') {
    // A development listener exposed on all interfaces must never use
    // the loopback HTTP exception merely because its client is local.
    $_SERVER['SERVER_NAME'] = '0.0.0.0';
}
$fields = [
    'license_key' => 'ABCD-EF12-3456-7890',
    'license_domain' => $mode === 'proxied' ? 'staging.example.test'
        : (in_array($mode, ['match', 'misbound', 'insecure', 'secure', 'bad_dsn', 'unsafe'], true) ? '127.0.0.1' : 'wrong.example.test'),
    'db_host' => $mode === 'bad_dsn' ? 'localhost;dbname=other' : 'localhost',
    'db_port' => 3306,
    'db_name' => 'disposable_db',
    'db_user' => 'disposable_user',
    'db_password' => 'fixture-password',
    'site_name' => 'Disposable Test Site',
    'admin_email' => 'owner@example.test',
    'admin_password' => 'example-long-install-password',
];
$issuer = new \AdultCore\Licensing\CajunWebClient(static function (string $body) use ($root): array {
    file_put_contents($root . '/storage/issuer-called', '1');
    return ['status' => 200, 'body' => '{"authorized":false}'];
});
try {
    (new \AdultCore\Installer\InstallService($root, $issuer))->install($fields);
    http_response_code(500);
    echo 'UNEXPECTED_INSTALL';
} catch (\InvalidArgumentException $error) {
    http_response_code(422);
    echo str_contains($error->getMessage(), 'HTTPS is required') ? 'HTTPS_REJECTED'
        : (str_contains($error->getMessage(), 'hostname') ? 'HOST_REJECTED' : 'INPUT_REJECTED');
} catch (\RuntimeException $error) {
    http_response_code(409);
    echo str_contains($error->getMessage(), 'License not authorized')
        ? 'ISSUER_DENIED' : (str_contains($error->getMessage(), 'Unsafe installation lock file')
            ? 'LOCK_REJECTED' : (str_contains($error->getMessage(), 'Unsafe web document root')
                ? 'LAYOUT_REJECTED' : (str_contains($error->getMessage(), 'Unsafe or unwritable private storage')
                    ? 'PRIVATE_DIRECTORY_REJECTED' : 'UNEXPECTED_ERROR')));
}
"""


def fetch(url, headers=None):
    request = urllib.request.Request(url, headers=headers or {})
    try:
        response = urllib.request.urlopen(request, timeout=3)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.status, response.read().decode('utf-8', errors='replace')


def run():
    with tempfile.TemporaryDirectory(prefix='adult-core-service-http-') as directory:
        root = pathlib.Path(directory)
        for path in ('storage', 'config', 'install', 'public'):
            (root / path).mkdir()
        for name in ('index.php', 'router.php', '.htaccess'):
            shutil.copyfile(SOURCE / 'public' / name, root / 'public' / name)
        router = root / 'router.php'
        router.write_text(ROUTER, encoding='utf-8')
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        env = dict(os.environ, AC_TEST_ROOT=str(root), AC_TEST_SOURCE=str(SOURCE))
        server = subprocess.Popen(
            ['php', '-S', f'127.0.0.1:{port}', '-t', str(root / 'public'), str(router)],
            cwd=SOURCE,
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        try:
            for _ in range(50):
                try:
                    status, body = fetch(f'http://127.0.0.1:{port}/?case=wrong')
                    break
                except OSError:
                    if server.poll() is not None:
                        raise AssertionError('PHP fixture server exited unexpectedly')
                    time.sleep(0.1)
            else:
                raise AssertionError('PHP fixture server did not start')
            assert (status, body) == (422, 'HOST_REJECTED'), (status, body)
            assert not (root / 'storage' / 'issuer-called').exists(), 'Vendor called before rejecting hostname'
            assert not (root / 'storage' / 'install-state.json').exists(), 'Rejected hostname wrote completion state'
            assert not (root / 'config' / 'license.php').exists(), 'Rejected hostname wrote license config'

            status, body = fetch(f'http://127.0.0.1:{port}/?case=bad_dsn')
            assert (status, body) == (422, 'INPUT_REJECTED'), (status, body)
            assert not (root / 'storage' / 'issuer-called').exists(), 'Malformed DB DSN reached vendor'

            status, body = fetch(f'http://127.0.0.1:{port}/?case=insecure')
            assert (status, body) == (422, 'HTTPS_REJECTED'), (status, body)
            assert not (root / 'storage' / 'issuer-called').exists(), 'Insecure request reached vendor'

            # A reverse proxy can connect to PHP from loopback while the
            # browser still sends a public-domain Host. Forwarded headers
            # must never turn an insecure request into a credential submission.
            status, body = fetch(f'http://127.0.0.1:{port}/?case=proxied',
                                 {'Host': 'staging.example.test', 'X-Forwarded-Proto': 'https'})
            assert (status, body) == (422, 'HTTPS_REJECTED'), (status, body)
            assert not (root / 'storage' / 'issuer-called').exists(), 'Proxy loopback bypass reached issuer'

            status, body = fetch(f'http://127.0.0.1:{port}/?case=misbound')
            assert (status, body) == (422, 'HTTPS_REJECTED'), (status, body)
            assert not (root / 'storage' / 'issuer-called').exists(), 'Non-loopback bound development server reached issuer'

            # A perfectly matching HTTP document root is still unsafe when
            # someone has placed executable source beside the front controller.
            exposed = root / 'public' / 'exposed.phtml'
            exposed.write_text('<?php echo "should-never-run";', encoding='utf-8')
            status, body = fetch(f'http://127.0.0.1:{port}/?case=unsafe')
            assert (status, body) == (409, 'LAYOUT_REJECTED'), (status, body)
            assert not (root / 'storage' / 'issuer-called').exists(), 'Unsafe layout reached issuer'
            assert not (root / 'storage' / 'install-state.json').exists(), 'Unsafe layout created install marker'
            exposed.unlink()

            # Exercise the pre-issuer check with the existing lock file still
            # writable. World-writable directories are rejected by an earlier gate.
            for directory in ('config', 'storage'):
                private = root / directory
                original_mode = private.stat().st_mode & 0o777
                private.chmod(0o555)
                try:
                    if os.access(private, os.W_OK):
                        continue  # A privileged test process can still write here.
                    status, body = fetch(f'http://127.0.0.1:{port}/?case=match')
                    assert (status, body) == (409, 'PRIVATE_DIRECTORY_REJECTED'), (directory, status, body)
                    assert not (root / 'storage' / 'issuer-called').exists(), f'Unsafe {directory} reached issuer'
                    assert not (root / 'storage' / 'install-state.json').exists()
                    assert not (root / 'config' / 'license.php').exists()
                finally:
                    private.chmod(original_mode)

            # An attacker-controlled filesystem alias must never be
            # opened as the installer mutex before the vendor boundary.
            lock = root / 'storage' / '.installation.lock'
            target = root / 'external-sentinel'
            target.write_text('SENTINEL-CONTENT', encoding='utf-8')
            if lock.exists() or lock.is_symlink():
                lock.unlink()
            lock.symlink_to(target)
            try:
                status, body = fetch(f'http://127.0.0.1:{port}/?case=match')
                assert (status, body) == (409, 'LOCK_REJECTED'), (status, body)
                assert not (root / 'storage' / 'issuer-called').exists(), 'Symlinked mutex reached issuer'
                assert target.read_text(encoding='utf-8') == 'SENTINEL-CONTENT', 'Symlink target changed'
            finally:
                lock.unlink()
            os.link(target, lock)
            try:
                status, body = fetch(f'http://127.0.0.1:{port}/?case=match')
                assert (status, body) == (409, 'LOCK_REJECTED'), (status, body)
                assert not (root / 'storage' / 'issuer-called').exists(), 'Hardlinked mutex reached issuer'
                assert target.read_text(encoding='utf-8') == 'SENTINEL-CONTENT', 'Hardlink target changed'
            finally:
                lock.unlink()
            target.unlink()

            status, body = fetch(f'http://127.0.0.1:{port}/?case=secure')
            assert (status, body) == (409, 'ISSUER_DENIED'), (status, body)
            assert (root / 'storage' / 'issuer-called').exists(), 'Secure external request never reached issuer'
            (root / 'storage' / 'issuer-called').unlink()

            status, body = fetch(f'http://127.0.0.1:{port}/?case=match')
            assert (status, body) == (409, 'ISSUER_DENIED'), (status, body)
            assert (root / 'storage' / 'issuer-called').exists(), 'Matching hostname never reached issuer'
            assert not (root / 'storage' / 'install-state.json').exists(), 'Rejected license wrote install marker'
            print('Passed direct HTTP installation service hostname and issuer-boundary checks.')
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=5)


if __name__ == '__main__':
    run()
