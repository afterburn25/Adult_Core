"""Exercise the Cajun Web Pro cURL transport with a disposable TLS server."""

import http.server
import json
import pathlib
import shutil
import ssl
import subprocess
import tempfile
import threading


ROOT = pathlib.Path(__file__).resolve().parents[1]
PAYLOAD = '{"license_key":"SYNTHETIC-TEST-KEY","domain":"licensed.example","product_id":"SOFTWARE-ADULT-CORE-LITE"}'


class Issuer(http.server.BaseHTTPRequestHandler):
    calls = []

    def do_POST(self):
        self.calls.append((self.path, self.headers["Content-Type"], self.headers["Accept"],
                           self.rfile.read(int(self.headers["Content-Length"])).decode()))
        status, body = {
            "/valid": (200, b'{"authorized":true}'),
            "/limited": (429, b'{"authorized":false}'),
            "/redirect": (307, b"redirect"),
            "/limit": (200, b"x" * 4096),
            "/oversized": (200, b"x" * 4097),
        }[self.path]
        self.send_response(status)
        if status == 307:
            self.send_header("Location", "/valid")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *_):
        pass


def php(script, *args, ca=None, streams=False, disable_curl=False):
    command = ["php", "-d", f"allow_url_fopen={int(streams)}"]
    if disable_curl:
        command += ["-d", "disable_functions=curl_exec"]
    if ca is not None:
        command += ["-d", f"curl.cainfo={ca}"]
    return subprocess.run(command + ["-r", script, *args], cwd=ROOT, check=True,
                          capture_output=True, text=True, timeout=10).stdout


def installer_preflight():
    script = r"""
require 'src/Support/Autoload.php';
$fixture = $argv[1];
$report = (new \AdultCore\Capability\DeploymentPreflight($fixture))
    ->inspect($fixture . '/public', 'lite', 'preinstall');
$checks = array_column($report['checks'], 'pass', 'id');
$calls = 0;
$client = new \AdultCore\Licensing\CajunWebClient(static function () use (&$calls): array {
    $calls++;
    return ['status' => 200, 'body' => '{"authorized":false}'];
});
$error = null;
try {
    (new \AdultCore\Installer\InstallService($fixture, $client))->install([
        'license_key' => 'SYNTHETIC-TEST-KEY', 'license_domain' => 'licensed.example',
        'db_host' => 'localhost', 'db_port' => 3306, 'db_name' => 'disposable',
        'db_user' => 'fixture', 'db_password' => 'unused', 'site_name' => 'Test site',
        'admin_email' => 'admin@example.test', 'admin_password' => 'synthetic-long-password',
    ]);
} catch (RuntimeException $exception) {
    $error = $exception->getMessage();
}
$_SERVER['DOCUMENT_ROOT'] = getcwd() . '/public';
$_SERVER['HTTP_HOST'] = 'licensed.example';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require 'install/index.php';
$html = ob_get_clean();
echo json_encode([
    'transport' => \AdultCore\Licensing\CajunWebClient::httpsTransport(),
    'cli_check' => $checks['host_license_issuer_https_transport'],
    'issuer_requests' => $calls, 'service_error' => $error,
    'browser_check' => str_contains($html, 'License issuer HTTPS transport'),
    'browser_form' => str_contains($html, '<form method="post" action="/install/"'),
], JSON_THROW_ON_ERROR);
"""
    with tempfile.TemporaryDirectory() as temporary:
        root = pathlib.Path(temporary)
        for directory in ("public", "storage", "install", "config/editions"):
            (root / directory).mkdir(parents=True)
        for path in ("public/index.php", "public/router.php", "public/.htaccess",
                     "config/editions/lite.json", "config/editions/pro.json"):
            shutil.copyfile(ROOT / path, root / path)

        unavailable = json.loads(php(script, str(root), disable_curl=True))
        assert unavailable == {
            "transport": None, "cli_check": False, "issuer_requests": 0,
            "service_error": "Cajun Web Pro license validation requires PHP HTTPS streams or PHP cURL with HTTPS support.",
            "browser_check": True, "browser_form": False,
        }
        available = json.loads(php(script, str(root)))
        assert available["transport"] == "curl" and available["cli_check"]
        assert available["issuer_requests"] == 6 and available["browser_form"]
        with_streams = json.loads(php(script, str(root), streams=True))
        assert with_streams["transport"] == "stream" and with_streams["cli_check"]
        assert with_streams["issuer_requests"] == 6 and with_streams["browser_form"]
        for path in ("config/database.php", "config/license.php", "storage/install-state.json"):
            assert not (root / path).exists(), path


def main():
    # Confirm public dispatch chooses cURL with URL wrappers disabled and
    # validates the issuer URL before attempting to open any connection.
    selection = r"""
namespace AdultCore\Licensing {
    function curl_init(string $url): false { echo $url; return false; }
}
namespace {
    require 'src/Support/Autoload.php';
    try { \AdultCore\Licensing\CajunWebClient::postToEndpoint($argv[1], '{}'); }
    catch (\InvalidArgumentException) { echo ' refused'; }
    catch (\RuntimeException) { echo ' unavailable'; }
}
"""
    endpoint = "https://cajunwebpro.com/api/validate.php"
    assert php(selection, endpoint) == endpoint + " unavailable"
    assert php(selection, "https://localhost/api/validate.php") == " refused"
    installer_preflight()

    script = r"""
require 'src/Support/Autoload.php';
$method = new ReflectionMethod(\AdultCore\Licensing\CajunWebClient::class, 'postWithCurl');
try { echo json_encode($method->invoke(null, $argv[1], $argv[2]), JSON_THROW_ON_ERROR); }
catch (RuntimeException) { echo 'null'; }
"""
    with tempfile.TemporaryDirectory() as temporary:
        cert = pathlib.Path(temporary) / "tls.crt"
        key = pathlib.Path(temporary) / "tls.key"
        subprocess.run(["openssl", "req", "-x509", "-nodes", "-newkey", "rsa:2048",
                        "-days", "1", "-subj", "/CN=localhost",
                        "-addext", "subjectAltName=DNS:localhost",
                        "-keyout", str(key), "-out", str(cert)],
                       check=True, capture_output=True, timeout=15)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cert, key)
        with http.server.ThreadingHTTPServer(("127.0.0.1", 0), Issuer) as server:
            server.socket = context.wrap_socket(server.socket, server_side=True)
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                port = server.server_port

                def post(path, host="localhost", ca=cert):
                    return json.loads(php(script, f"https://{host}:{port}{path}", PAYLOAD, ca=ca))

                assert post("/valid") == {"status": 200, "body": '{"authorized":true}'}
                assert post("/limited") == {"status": 429, "body": '{"authorized":false}'}
                assert post("/redirect") == {"status": 307, "body": "redirect"}
                assert post("/limit") == {"status": 200, "body": "x" * 4096}
                assert post("/oversized") is None
                assert post("/valid", ca=None) is None
                assert post("/valid", host="127.0.0.1") is None
                assert Issuer.calls == [
                    (path, "application/json", "application/json", PAYLOAD)
                    for path in ("/valid", "/limited", "/redirect", "/limit", "/oversized")
                ]
            finally:
                server.shutdown()
                thread.join(timeout=5)
    print("Cajun Web Pro cURL fallback, TLS, response bounds and redirect checks passed.")


if __name__ == "__main__":
    main()
