#!/usr/bin/env python3
"""Exercise the Nginx staging example with disposable Nginx and PHP-FPM."""
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import tempfile
import time

from apache_preinstall_smoke import check, request, run_command

SOURCE = Path(__file__).resolve().parents[1]
APP_MOUNT = "/srv/adult-core"
FPM_SOCKET = "/run/adult-core/php.sock"


def main():
    private_state = ("config/license.php", "config/database.php",
                     "config/app-key.php", "storage/install-state.json")
    if any((SOURCE / path).exists() or (SOURCE / path).is_symlink() for path in private_state):
        raise RuntimeError("Run the Nginx fixture from a fresh source checkout")
    with tempfile.TemporaryDirectory(prefix="adultcore-nginx-disposable-") as directory:
        fixture = Path(directory)
        app = fixture / "application"
        shutil.copytree(SOURCE, app, ignore=shutil.ignore_patterns(".git", "__pycache__"))
        # The container worker must be able to read the shipped edition manifests.
        # The fixture has no installed credentials and is mounted read-only.
        for private in ("storage", "config"):
            (app / private).chmod(0o755)

        socket_dir = fixture / "socket"
        socket_dir.mkdir(mode=0o755)
        fpm_config = fixture / "pool.conf"
        # The shared socket is confined to a fixture directory and two containers.
        fpm_config.write_text(
            f"[www]\nlisten = {FPM_SOCKET}\nlisten.mode = 0666\n", encoding="utf-8"
        )
        php_route = (SOURCE / "examples/nginx/staging-php-location.conf").read_text(
            encoding="utf-8"
        ).replace("/run/php/REPLACE-WITH-EXISTING-STAGING-POOL.sock", FPM_SOCKET)
        nginx_config = fixture / "site.conf"
        nginx_config.write_text(
            "server {\n    listen 80;\n    server_name localhost;\n"
            f"    root {APP_MOUNT}/public;\n    index index.php;\n"
            "    location ^~ /.well-known/acme-challenge/ { try_files $uri =404; }\n"
            "    location / { try_files $uri $uri/ /index.php?$query_string; }\n"
            "    location ~ /\\. { deny all; }\n"
            f"{php_route}\n}}\n",
            encoding="utf-8",
        )
        public = app / "public"
        challenge = public / ".well-known" / "acme-challenge"
        challenge.mkdir(parents=True)
        (challenge / "fixture-token").write_text("TEST-ACME-TOKEN", encoding="ascii")
        (public / "assets" / "private-fixture.php").write_text("TEST-PHP-FILE", encoding="ascii")
        (public / "assets" / ".fixture-meta").write_text("TEST-METADATA", encoding="ascii")
        suffix = secrets.token_hex(8)
        source_mount = f"type=bind,src={app},dst={APP_MOUNT},readonly"
        socket_mount = f"type=bind,src={socket_dir},dst=/run/adult-core"
        containers = []
        try:
            containers.append(run_command([
                "docker", "run", "--rm", "-d", "--network", "none",
                "--name", "ac-nginx-fpm-" + suffix,
                "--mount", source_mount, "--mount", socket_mount,
                "--mount", f"type=bind,src={fpm_config},dst=/usr/local/etc/php-fpm.d/zzzz-ac.conf,readonly",
                "php:8.3-fpm",
            ], timeout=240))
            run_command([
                "docker", "exec", "--user", "www-data", containers[-1], "php", "-r",
                f'exit(is_readable("{APP_MOUNT}/config/editions/lite.json") ? 0 : 1);',
            ])
            containers.append(run_command([
                "docker", "run", "--rm", "-d", "--name", "ac-nginx-" + suffix,
                "-p", "127.0.0.1::80", "--mount", source_mount, "--mount", socket_mount,
                "--mount", f"type=bind,src={nginx_config},dst=/etc/nginx/conf.d/default.conf,readonly",
                "nginx:stable-alpine", "sh", "-c", "nginx -t && exec nginx -g 'daemon off;'",
            ], timeout=240))
            port_match = re.fullmatch(
                r"127\.0\.0\.1:(\d+)", run_command(["docker", "port", containers[-1], "80/tcp"])
            )
            check("Nginx binds only to host loopback", port_match is not None)
            port = int(port_match.group(1))
            for _ in range(80):
                try:
                    status, headers, _ = request(port, "/")
                    if status != 502:
                        break
                except (ConnectionError, OSError):
                    pass
                time.sleep(0.25)
            else:
                raise AssertionError("Disposable Nginx/PHP-FPM did not become ready")

            check("The front controller applies the preinstall redirect",
                  status == 302 and headers.get("location") == "/install/")
            status, headers, body = request(port, "/install/")
            check(f"The installer returns HTTP 200 (received {status})", status == 200)
            check("The front controller renders the installer", b"Install Adult Core" in body)
            check("The installer retains its no-store header",
                  "no-store" in headers.get("cache-control", ""))
            status, headers, _ = request(port, "/assets/style.css")
            check("Static CSS remains available",
                  status == 200 and headers.get("content-type", "").startswith("text/css"))
            status, _, body = request(port, "/.well-known/acme-challenge/fixture-token")
            check("The certificate challenge directory stays available",
                  status == 200 and body == b"TEST-ACME-TOKEN")
            for path in ("/router.php", "/assets/private-fixture.php", "/assets/.fixture-meta"):
                status, _, body = request(port, path)
                check("Nginx protects " + path, status in (403, 404) and b"TEST-" not in body)
            check("The fixture did not write installation state or license credentials",
                  not (app / "storage" / "install-state.json").exists()
                  and not (app / "config" / "license.php").exists())
            print("Passed 11 disposable Nginx preinstall and routing checks.")
        finally:
            for container in reversed(containers):
                subprocess.run(["docker", "rm", "-f", container], capture_output=True, timeout=30)


if __name__ == "__main__":
    main()
