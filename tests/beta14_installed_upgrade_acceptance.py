#!/usr/bin/env python3
"""Disposable installed beta.13 -> signed beta.14 upgrade acceptance.

The private release assets must already have passed detached-signature and
release-set verification. This fixture never contacts a real issuer, deploys
to a host, or changes either draft release.
"""

import http.cookiejar
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile

ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / "tests/beta14_upgrade_acceptance_fixture.php"
TIMEOUT = 15
THEME_SOURCE_PREFIX = "themes/midnight-luxury/"
THEME_SOURCE_SHA256 = "e40014fd8ef48bd5f3b4d88ee3aac73c15eebcccbc3bf5a7a72f29f56b8df2d6"
DATABASE_VERSION_PREFIXES = {"mysql": "8.0.", "mariadb": "10.11."}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, new_url):
        return None


@contextmanager
def pro_agent_fixture(edition):
    if edition == "lite":
        yield
        return

    variable = "AFTERBURN_PRO_AGENT_TOKEN"
    previous = os.environ.get(variable)
    token = secrets.token_urlsafe(42)
    agent = subprocess.Popen(
        [sys.executable, str(ROOT / "scripts/pro-agent-demo.py")],
        cwd=ROOT, env=dict(os.environ, AFTERBURN_PRO_AGENT_TOKEN=token),
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    try:
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect)
        request = urllib.request.Request(
            "http://127.0.0.1:8787/v1/status",
            headers={"Authorization": "Bearer " + token},
        )
        for _ in range(50):
            if agent.poll() is not None:
                raise AssertionError("Disposable Pro agent stopped before probing.")
            try:
                with opener.open(request, timeout=0.3) as response:
                    status = json.load(response)
                if status.get("service") == "adult-core-pro-agent" and status.get("status") == "ok":
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise AssertionError("Authenticated disposable Pro agent is unavailable.")
        os.environ[variable] = token
        yield
    finally:
        if previous is None:
            os.environ.pop(variable, None)
        else:
            os.environ[variable] = previous
        if agent.poll() is None:
            agent.terminate()
            try:
                agent.wait(timeout=5)
            except subprocess.TimeoutExpired:
                agent.kill()
                agent.wait(timeout=5)


def fixture_failure(action, returncode, stderr):
    lines = [line.strip() for line in stderr.replace("\r", "\n").splitlines() if line.strip()]
    headline = next(
        (line for line in lines if "Fatal error:" in line or "Parse error:" in line),
        "fixture returned no bounded PHP diagnostic",
    )
    headline = re.sub(r"\s+in\s+.+(?::\d+| on line \d+)$", "", headline)
    headline = re.sub(
        r"(?i)\b(password|license_key|secret|token)\b(\s*[:=]\s*)\S+",
        r"\1\2[redacted]",
        headline,
    )
    return f"PHP fixture action {action} failed ({returncode}): {headline[:600]}"


def php(action, site, *args):
    result = subprocess.run(
        ["php", str(FIXTURE), action, str(site), *map(str, args)],
        cwd=ROOT, check=False, capture_output=True, text=True, timeout=1800,
    )
    if result.returncode != 0:
        raise RuntimeError(fixture_failure(action, result.returncode, result.stderr))
    return json.loads(result.stdout)


def extract_signed_package(archive, destination):
    with zipfile.ZipFile(archive) as package:
        for item in package.infolist():
            path = PurePosixPath(item.filename)
            if path.is_absolute() or ".." in path.parts or item.is_dir():
                raise AssertionError("Signed package contains an unexpected path type")
        package.extractall(destination)
    for folder, dirs, files in os.walk(destination):
        os.chmod(folder, 0o755)
        for name in dirs:
            os.chmod(Path(folder) / name, 0o755)
        for name in files:
            os.chmod(Path(folder) / name, 0o644)
    (destination / "storage").mkdir(mode=0o700, exist_ok=True)
    os.chmod(destination / "storage", 0o700)


def extract_signed_theme_source(archive, destination):
    destination.mkdir(mode=0o700)
    files = {}
    with zipfile.ZipFile(archive) as package:
        for item in package.infolist():
            if not item.filename.startswith(THEME_SOURCE_PREFIX):
                continue
            relative_name = item.filename[len(THEME_SOURCE_PREFIX):]
            relative = PurePosixPath(relative_name)
            if (not relative_name or item.is_dir() or relative.is_absolute()
                    or ".." in relative.parts or "" in relative.parts
                    or "//" in relative_name or "\\" in relative_name
                    or item.file_size < 1 or item.file_size > 4_194_304
                    or relative_name in files):
                raise AssertionError("Signed beta.14 theme source contains an unsafe entry")
            payload = package.read(item)
            if len(payload) != item.file_size:
                raise AssertionError("Signed beta.14 theme source changed while reading")
            target = destination.joinpath(*relative.parts)
            target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            with target.open("xb") as output:
                output.write(payload)
            os.chmod(target, 0o600)
            files[relative_name] = payload
    required = {"manifest.json", "payload/theme.json", "payload/assets/theme.css",
                "payload/assets/provenance.json"}
    if len(files) != 16 or not required.issubset(files):
        raise AssertionError("Signed beta.14 Midnight source pack is incomplete")
    ledger = b"".join(
        path.encode("utf-8") + b"\0" + hashlib.sha256(files[path]).hexdigest().encode("ascii") + b"\n"
        for path in sorted(files)
    )
    digest = hashlib.sha256(ledger).hexdigest()
    if digest != THEME_SOURCE_SHA256:
        raise AssertionError("Signed beta.14 Midnight source pack identity is unexpected")
    return digest


def start_server(site):
    with socket.socket() as probe:
        probe.bind(("127.0.0.1", 0))
        port = probe.getsockname()[1]
    process = subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{port}", "-t", "public", "public/router.php"],
        cwd=site, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True,
    )
    origin = f"http://127.0.0.1:{port}"
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError("Installed PHP server exited: " + (process.stderr.read() if process.stderr else ""))
        try:
            urllib.request.urlopen(origin + "/admin/login", timeout=0.5)
            break
        except urllib.error.HTTPError:
            break
        except OSError:
            time.sleep(0.1)
    else:
        process.terminate()
        raise RuntimeError("Installed PHP server did not start")
    return process, origin


def stop_server(process):
    if process is None or process.poll() is not None:
        return
    process.terminate()
    try:
        process.wait(timeout=5)
    except subprocess.TimeoutExpired:
        process.kill()
        process.wait(timeout=5)


def request(opener, origin, path, data=None):
    payload = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        response = opener.open(origin + path, data=payload, timeout=TIMEOUT)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        return response.status, response.read().decode("utf-8", errors="replace")


def csrf(body):
    match = re.search(r'name="csrf" value="([a-f0-9]{64})"', body)
    if not match:
        raise AssertionError("CSRF token missing from installed page")
    return match.group(1)


def login(origin, email, password, jar=None):
    jar = jar or http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(jar))
    status, body = request(opener, origin, "/admin/login")
    assert status == 200 and "Sign in" in body
    status, _ = request(opener, origin, "/admin/login", {
        "email": email, "password": password, "csrf": csrf(body),
    })
    assert status == 303
    return opener, jar


def main():
    if (os.environ.get("AC_TEST_DB_CONFIRM") != "YES_THIS_IS_A_DISPOSABLE_DATABASE"
            or os.environ.get("AC_TEST_DB_HOST") != "127.0.0.1"
            or os.environ.get("AC_TEST_DB_NAME") != "adultcore_ci"):
        raise SystemExit("Requires the explicitly disposable local CI database.")
    if len(sys.argv) != 3:
        raise SystemExit("Usage: beta14_installed_upgrade_acceptance.py ASSET_ROOT EVIDENCE_DIR")
    expected_engine = os.environ.get("AC_UPGRADE_DATABASE_ENGINE", "mysql")
    if expected_engine not in DATABASE_VERSION_PREFIXES:
        raise SystemExit("Unsupported disposable upgrade database engine.")
    edition = os.environ.get("AC_UPGRADE_LICENSE_EDITION", "lite")
    if edition not in ("lite", "pro"):
        raise SystemExit("Unsupported disposable upgrade license edition.")
    assets = Path(sys.argv[1]).resolve()
    evidence = Path(sys.argv[2]).resolve()
    beta13 = assets / "beta.13"
    beta14 = assets / "beta.14"
    if not beta13.is_dir() or not beta14.is_dir():
        raise SystemExit("Verified beta.13 and beta.14 asset directories are required.")
    evidence.mkdir(parents=True, exist_ok=True)
    server = None
    checks = []

    def check(label, condition):
        if not condition:
            raise AssertionError(label)
        checks.append(label)

    with pro_agent_fixture(edition), tempfile.TemporaryDirectory(prefix="adult-core-beta14-upgrade-") as temp:
        private = Path(temp)
        os.chmod(private, 0o700)
        site = private / "installed-beta13"
        site.mkdir(mode=0o755)
        database = php("database", site)
        check("disposable database is the requested engine and version",
              database.get("engine") == expected_engine
              and database.get("version", "").startswith(DATABASE_VERSION_PREFIXES[expected_engine]))
        try:
            extract_signed_package(beta13 / "adult-core-1.0.0-beta.13.zip", site)
            installed = php("install", site)
            check("preserved beta.13 package installed", installed["version"] == "1.0.0-beta.13")
            check("license authority selected the intended edition", installed.get("edition") == edition)
            check("installer cleanup is initially required", (site / "install").is_dir())
            shutil.rmtree(site / "install")
            check("browser installer removed before normal access", not (site / "install").exists())

            server, origin = start_server(site)
            anonymous = urllib.request.build_opener(NoRedirect)
            status, _ = request(anonymous, origin, "/admin")
            check("anonymous administrator access redirects", status == 302)
            owner, owner_jar = login(origin, "owner@example.test", "strong-example-admin-password")
            status, setup = request(owner, origin, "/admin/setup")
            check("beta.13 additive setup loads through authenticated HTTP", status == 200 and "Site setup" in setup)
            status, _ = request(owner, origin, "/admin/setup", {"csrf": csrf(setup)})
            check("beta.13 additive setup persists through CSRF-protected HTTP", status == 303)
            stop_server(server)
            server = None

            php("seed", site)
            before = php("snapshot", site)
            check("beta.13 persistence fixture exists", any(
                row["setting_key"] == "acceptance_beta13_persistence"
                and row["setting_value"] == "preserve-this-value" for row in before["settings"]
            ))

            server, origin = start_server(site)
            owner = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(owner_jar))
            status, body = request(owner, origin, "/admin")
            check("beta.13 administrator dashboard works before upgrade", status == 200 and "Signed beta.13 upgrade fixture" in body)
            status, body = request(owner, origin, "/admin/license")
            check("beta.13 administrator settings permission works", status == 200 and "ABCD-EF12-3456-7890" not in body)
            moderator, moderator_jar = login(origin, "moderator@example.test", "strong-example-moderator-password")
            status, _ = request(moderator, origin, "/admin")
            check("beta.13 moderator is routed away from the owner dashboard", status == 302)
            status, body = request(moderator, origin, "/admin/moderation")
            check("beta.13 moderator reaches only the bounded moderation workspace",
                  status == 200 and "Content moderation" in body)
            status, _ = request(moderator, origin, "/admin/license")
            check("beta.13 moderator lacks site settings authority", status == 403)
            stop_server(server)
            server = None

            transition_private = private / "transition"
            transition_private.mkdir(mode=0o700)
            transition = php("transition", site, beta13, beta14, transition_private)
            (evidence / "signed-transition.json").write_text(
                json.dumps(transition, indent=2, sort_keys=True) + "\n", encoding="utf-8"
            )
            check("exact signed beta.14 candidate runtime observed", transition["exact_candidate_runtime_observed"] is True)
            check("rollback material and inverse rehearsal verified", transition["rollback_material_verified"] is True
                  and transition["disposable_inverse_rehearsal_verified"] is True
                  and transition["installed_source_inverse_verified"] is True)
            check("acceptance does not claim production readiness", transition["production_ready"] is False
                  and transition["ready_for_activation"] is False
                  and transition["rollback_implemented"] is False)

            after_source = php("snapshot", site)
            check("source cutover leaves database and private installed state byte-for-byte unchanged",
                  before["persistence_sha256"] == after_source["persistence_sha256"])
            check("signed runtime version advanced", (site / "VERSION").read_text(encoding="utf-8").strip() == "1.0.0-beta.14")
            check("upgrade did not recreate the browser installer", not (site / "install").exists())

            server, origin = start_server(site)
            status, body = request(owner, origin, "/admin")
            check("pre-upgrade administrator session survives restart and signed upgrade", status == 200
                  and "Signed beta.13 upgrade fixture" in body)
            status, setup = request(owner, origin, "/admin/setup")
            check("beta.14 additive setup loads through the preserved administrator session",
                  status == 200 and "Site setup" in setup)
            status, _ = request(owner, origin, "/admin/setup", {"csrf": csrf(setup)})
            check("beta.14 additive schema applies through the authenticated CSRF boundary", status == 303)
            migrated = php("snapshot", site)
            check("paid membership, pending draft, private media bytes and permissions survived migration",
                  migrated["membership_content_sha256"] == after_source["membership_content_sha256"]
                  == before["membership_content_sha256"])
            check("beta.14 adds exactly the signed m46 and m47 migrations",
                  set(migrated["migrations"]) == set(after_source["migrations"]) | {
                      "m46_public_page_seo_v1", "m47_design_image_retirement_journal_v1"
                  } and len(migrated["migrations"]) == len(after_source["migrations"]) + 2)
            check("administrator and moderator identities survive additive migration",
                  migrated["users"] == after_source["users"])
            check("private installation files survive additive migration",
                  migrated["private_file_sha256"] == after_source["private_file_sha256"])
            check("licensed edition persists through the upgrade and migrations",
                  migrated["edition"] == before["edition"] == edition)
            check("baseline setting survives additive migration", any(
                row["setting_key"] == "acceptance_beta13_persistence"
                and row["setting_value"] == "preserve-this-value" for row in migrated["settings"]
            ))
            stop_server(server)
            server = None
            theme_private = private / "theme-install"
            theme_private.mkdir(mode=0o700)
            theme_source = theme_private / "verified-beta14-source"
            source_digest = extract_signed_theme_source(
                beta14 / "adult-core-1.0.0-beta.14.zip", theme_source
            )
            theme = php("install-theme", site, theme_private, theme_source)
            check("exact beta.14 Midnight source pack installs with a CI-only ephemeral publisher key",
                  theme["theme_installed"] is True
                  and theme["theme_id"] == "midnight-luxury"
                  and theme["source_tree_sha256"] == source_digest
                  and theme["publisher_key"] == "ephemeral_ci_only"
                  and theme["commercial_approval"] is False
                  and theme["production_ready"] is False)

            server, origin = start_server(site)
            owner = urllib.request.build_opener(
                NoRedirect, urllib.request.HTTPCookieProcessor(owner_jar)
            )
            moderator = urllib.request.build_opener(
                NoRedirect, urllib.request.HTTPCookieProcessor(moderator_jar)
            )
            status, body = request(owner, origin, "/admin/design/theme-slots?theme=midnight-luxury")
            check("beta.14 replaceable creator-image studio is installed",
                  status == 200 and "Replace Creator Images" in body)
            status, _ = request(moderator, origin, "/admin")
            check("moderator remains routed away from the owner dashboard after upgrade", status == 302)
            status, body = request(moderator, origin, "/admin/moderation")
            check("moderator retains bounded moderation access after upgrade",
                  status == 200 and "Content moderation" in body)
            status, _ = request(moderator, origin, "/admin/license")
            check("moderator remains denied after upgrade", status == 403)
            status, _ = request(anonymous, origin, "/admin")
            check("anonymous boundary remains closed after upgrade", status == 302)

            browser = os.environ.get("CHROMIUM_BIN")
            if browser:
                subprocess.run([
                    "node", str(ROOT / "tests/beta14_upgrade_browser_acceptance.mjs"), origin,
                    str(evidence / "beta14-installed-admin-dashboard.png"),
                ], check=True, timeout=90, env=dict(os.environ, CHROMIUM_BIN=browser))
                check("real Chromium administrator login and dashboard screenshot", (evidence / "beta14-installed-admin-dashboard.png").is_file())

            final_snapshot = php("snapshot", site)
            check("browser/HTTP verification did not change persisted application data",
                  migrated["persistence_sha256"] == final_snapshot["persistence_sha256"])
            summary = {
                "schema": "adult-core-beta13-beta14-installed-http-acceptance-v1",
                "checks": checks,
                "check_count": len(checks),
                "membership_content_sha256": before["membership_content_sha256"],
                "baseline_persistence_sha256": before["persistence_sha256"],
                "source_cutover_persistence_sha256": after_source["persistence_sha256"],
                "post_migration_persistence_sha256": migrated["persistence_sha256"],
                "synthetic_license_issuer": True,
                "license_edition": edition,
                "synthetic_pro_agent": edition == "pro",
                "ephemeral_theme_publisher": True,
                "theme_commercial_approval": False,
                "disposable_mysql": database["engine"] == "mysql",
                "disposable_mariadb": database["engine"] == "mariadb",
                "disposable_database": database,
                "real_http": True,
                "real_chromium": bool(browser),
                "real_host_verified": False,
                "production_ready": False,
            }
            (evidence / "installed-upgrade-summary.json").write_text(
                json.dumps(summary, indent=2, sort_keys=True) + "\n", encoding="utf-8"
            )
            print(json.dumps(summary, sort_keys=True))
        finally:
            stop_server(server)
            try:
                php("cleanup", site)
            except Exception as error:
                print("Disposable database cleanup failed: " + str(error), file=sys.stderr)
                raise


if __name__ == "__main__":
    main()
