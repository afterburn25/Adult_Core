"""Verify the actual release ZIP reaches licensed setup without a seeded storage directory."""
import http.client
import re
import socket
import stat
import subprocess
import tempfile
import time
import urllib.parse
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def require(ok, reason):
    if not ok:
        raise RuntimeError(reason)


def verify(site, port):
    cookie = ""

    def request(fields=None, host=None):
        nonlocal cookie
        headers = {"Cookie": cookie, "Content-Type": "application/x-www-form-urlencoded"}
        if host:
            headers["Host"] = host
        client = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
        try:
            body = None if fields is None else urllib.parse.urlencode(fields)
            client.request("GET" if fields is None else "POST", "/install/", body, headers)
            result = client.getresponse()
            if result.getheader("Set-Cookie"):
                cookie = result.getheader("Set-Cookie").split(";", 1)[0]
            return result.status, result.getheader("Location"), result.read().decode()
        finally:
            client.close()

    storage = site / "storage"
    require(not storage.exists(), "Test must begin with the untouched release layout")
    status, _, page = request()
    require(status == 200 and "data-prepare-storage" in page and "data-install-wizard" not in page,
            "Fresh ZIP must show a separate preparation form")
    require(not storage.exists(), "GET must not mutate the site")
    token = re.search(r'name="csrf" value="([a-f0-9]{64})"', page).group(1)
    action = {"csrf": token, "prepare_storage": "1"}
    for fields, host in [(dict(action, csrf="invalid"), None), (action, "unsafe.example"),
                         (dict(action, db_host="localhost"), None), (dict(action, prepare_storage="0"), None)]:
        status, _, page = request(fields, host)
        require(status != 303 and not storage.exists(), "Invalid request prepared private storage")

    target = site.parent / "unrelated"
    target.mkdir(mode=0o700)
    storage.symlink_to(target, target_is_directory=True)
    require(request(action)[0] == 503 and storage.is_symlink() and not list(target.iterdir()),
            "Storage symlink was accepted")
    storage.unlink()
    marker = site / "config" / "app-key.php"
    with marker.open("xb") as f:
        f.write(b"partial")
    require(request(action)[0] == 503 and not storage.exists(), "Partial installation was reinitialized")
    marker.unlink()

    status, location, _ = request(action)
    require((status, location) == (303, "/install/"), "Expected a redirect after storage preparation")
    require(storage.is_dir() and not storage.is_symlink() and stat.S_IMODE(storage.stat().st_mode) == 0o700,
            "Storage is not a real owner-only directory")
    before = storage.stat().st_ino
    status, _, wizard = request()
    require(status == 200 and "data-install-wizard" in wizard and "data-prepare-storage" not in wizard
            and token not in wizard, "Normal wizard or CSRF rotation missing")
    new_token = re.search(r'name="csrf" value="([a-f0-9]{64})"', wizard).group(1)
    require(request(dict(action, csrf=new_token))[0] != 303 and storage.stat().st_ino == before
            and not list(storage.iterdir()), "Existing storage was changed")
    require(not any((site / "config" / name).exists() for name in ("app-key.php", "database.php", "license.php")),
            "Storage preparation created installation secrets")
    print("PASS: clean ZIP, HTTPS/CSRF controls, partial state, symlink, mode 0700, replay and wizard entry")


def main():
    with tempfile.TemporaryDirectory() as work:
        archive = Path(work) / "release.zip"
        subprocess.run(["php", "scripts/build-release.php", str(archive)], cwd=ROOT, check=True)
        site = Path(work) / "site"
        with zipfile.ZipFile(archive) as package:
            package.extractall(site)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", "public"],
                                  cwd=site, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(100):
                require(server.poll() is None, "HTTP server failed to start")
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=1):
                        break
                except OSError:
                    time.sleep(.1)
            verify(site, port)
        finally:
            server.terminate()
            server.wait(timeout=15)


if __name__ == "__main__":
    main()
