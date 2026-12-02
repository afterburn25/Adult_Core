"""Real loopback PHP HTTP test for public-host proxy TLS spoofing.

A trusted local development server may serve HTTP only to literal loopback
Host names. This fixture bypasses the global license gate specifically to
exercise both controllers' credential-entry boundaries before any database,
session or installed-site files exist. No production site is contacted.
"""
import http.client
import pathlib
import socket
import subprocess
import tempfile
import time

SOURCE = pathlib.Path(__file__).resolve().parents[1]


def main():
    with tempfile.TemporaryDirectory(prefix="ac-https-entry-") as tmp:
        base = pathlib.Path(tmp)
        site = base / "site"
        site.mkdir()
        (site / "storage").mkdir()
        (site / "config").mkdir()
        router = base / "router.php"
        autoload = str(SOURCE / "src" / "Support" / "Autoload.php").replace("\\", "\\\\").replace("'", "\\'")
        sitepath = str(site).replace("\\", "\\\\").replace("'", "\\'")
        router.write_text(
            "<?php\nrequire '" + autoload + "';\n"
            "$root='" + sitepath + "';\n"
            "$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);\n"
            "if($path==='/admin/login'){(new \\AdultCore\\Http\\AdminController($root))->handle($path,'GET');return true;}\n"
            "if($path==='/members/login'){(new \\AdultCore\\Http\\MemberController($root))->handle($path,'GET');return true;}\n"
            "if($path==='/media/1'){(new \\AdultCore\\Http\\PrivateMediaController($root))->handle($path,'GET');return true;}\n"
            "if(str_starts_with($path,'/video/')){(new \\AdultCore\\Http\\PrivateVideoController($root))->handle($path,$_SERVER['REQUEST_METHOD']);return true;}\n"
            "if($path==='/webhooks/verification'){(new \\AdultCore\\Http\\VerificationWebhookController($root))->handle('POST');return true;}\n"
            "if($path==='/webhooks/media-scan'){(new \\AdultCore\\Http\\MediaScanWebhookController($root))->handle('POST');return true;}\n"
            "http_response_code(404);echo 'not found';return true;\n",
            encoding="utf-8",
        )
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        server = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(base), str(router)],
            cwd=base, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )
        checks = 0

        def get(path, headers, method="GET"):
            conn = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
            try:
                conn.request(method, path,
                             body=b"{}" if method == "POST" else None,
                             headers=headers)
                resp = conn.getresponse()
                return resp.status, resp.read().decode("utf-8", errors="replace")
            finally:
                conn.close()

        try:
            for _ in range(40):
                try:
                    get("/not-found", {"Host": "127.0.0.1"})
                    break
                except (OSError, ConnectionError):
                    time.sleep(0.1)
            else:
                raise RuntimeError("PHP loopback server did not start")

            for path, hint, method in (
                ("/admin/login", "Administrator access requires HTTPS", "GET"),
                ("/members/login", "Membership accounts require HTTPS", "GET"),
                ("/media/1", "", "GET"),
                ("/video/1/master.m3u8", "", "GET"),
                ("/webhooks/verification", "secure transport required", "POST"),
                ("/webhooks/media-scan", "secure transport required", "POST"),
            ):
                for host in ("staging.example.test", "localhost.attacker.example", "127.0.0.1.attacker.example"):
                    status, body = get(path, {
                        "Host": host,
                        "X-Forwarded-Proto": "https",
                        "Forwarded": "for=127.0.0.1;proto=https",
                        "HTTPS": "on",  # Untrusted HTTP header is not PHP HTTPS=on.
                    }, method=method)
                    if status != 403 or hint not in body:
                        raise AssertionError(f"{path} permitted proxied public HTTP Host {host}: {status}")
                    checks += 1

            # The literal local hostname is still available for the local
            # development fixture. It may return another error because there
            # is deliberately no MySQL or signed installation in this test.
            for path in ("/admin/login", "/members/login"):
                status, body = get(path, {"Host": f"127.0.0.1:{port}"})
                if status == 403 and "requires HTTPS" in body:
                    raise AssertionError(f"{path} improperly refused legitimate loopback development")
                checks += 1

            # Real protected-HLS endpoint explicitly refuses unsupported
            # methods/ranges and anonymous loopback access without private bytes.
            for method, headers, expected in (
                ("HEAD", {"Host": f"127.0.0.1:{port}"}, 405),
                ("GET", {"Host": f"127.0.0.1:{port}", "Range": "bytes=0-1"}, 400),
                ("GET", {"Host": f"127.0.0.1:{port}"}, 404),
            ):
                status, body = get("/video/1/master.m3u8", headers, method=method)
                if status != expected or body != "":
                    raise AssertionError(f"Protected HLS {method} negative response leaked bytes: {status}")
                checks += 1

            # None of the spoofed requests was able to produce a signed site,
            # alter a private configuration, or initiate normal login.
            if list((site / "config").iterdir()):
                raise AssertionError("Spoofed proxy request created configuration")
            print(f"Passed {checks} public-host proxy TLS admission checks.")
        finally:
            server.terminate()
            try:
                server.wait(timeout=3)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=3)


if __name__ == "__main__":
    main()
