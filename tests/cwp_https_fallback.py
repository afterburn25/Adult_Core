"""Exercise the Cajun Web Pro cURL transport with a disposable TLS server."""

import http.server
import json
import pathlib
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


def php(script, *args, ca=None):
    command = ["php", "-d", "allow_url_fopen=0"]
    if ca is not None:
        command += ["-d", f"curl.cainfo={ca}"]
    return subprocess.run(command + ["-r", script, *args], cwd=ROOT, check=True,
                          capture_output=True, text=True, timeout=10).stdout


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
