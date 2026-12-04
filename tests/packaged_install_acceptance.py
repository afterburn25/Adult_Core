#!/usr/bin/env python3
"""Install the SAME built ZIP for each of the six synthetic license grants.

CI-only disposable SQL and loopback capability demo. No real issuer,
merchant, customer records, cPanel certification or external Pro service.
"""
import hashlib
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import time
import urllib.request
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PRODUCTS = [
    "SOFTWARE-ADULT-CORE-LITE",
    "SOFTWARE-ADULT-CORE-LITE-MONTH",
    "SOFTWARE-ADULT-CORE-LITE-YEAR",
    "SOFTWARE-ADULT-CORE-PRO",
    "SOFTWARE-ADULT-CORE-PRO-MONTH",
    "SOFTWARE-ADULT-CORE-PRO-YEAR",
]

def main():
    if (os.environ.get("AC_TEST_DB_CONFIRM") != "YES_THIS_IS_A_DISPOSABLE_DATABASE"
            or os.environ.get("AC_TEST_DB_HOST") != "127.0.0.1"
            or os.environ.get("AC_TEST_DB_NAME") != "adultcore_ci"):
        raise SystemExit("Requires the explicitly disposable local CI database.")
    with tempfile.TemporaryDirectory(prefix="ac-package-acceptance-") as tmp:
        folder = Path(tmp)
        archive = folder / "unified.zip"
        subprocess.run(["php", str(ROOT / "scripts/build-release.php"), str(archive)], check=True, timeout=120)
        digest = hashlib.sha256(archive.read_bytes()).hexdigest()
        assert (folder / "unified.zip.sha256").read_text() == digest + "  unified.zip\n"
        token = secrets.token_urlsafe(42)
        env = dict(os.environ, AFTERBURN_PRO_AGENT_TOKEN=token)
        agent = subprocess.Popen([sys.executable, str(ROOT / "scripts/pro-agent-demo.py")],
                                 env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(50):
                if agent.poll() is not None:
                    raise AssertionError("Disposable agent exited.")
                try:
                    request = urllib.request.Request("http://127.0.0.1:8787/v1/status",
                                                     headers={"Authorization": "Bearer " + token})
                    with urllib.request.urlopen(request, timeout=0.3) as response:
                        if json.load(response)["status"] == "ok":
                            break
                except OSError:
                    time.sleep(0.1)
            else:
                raise AssertionError("Authenticated loopback agent unavailable.")
            results = []
            for sku in PRODUCTS:
                site = folder / sku
                site.mkdir(mode=0o700)
                with zipfile.ZipFile(archive) as package:
                    package.extractall(site)  # trusted, locally built fixture, never user uploads
                (site / "storage").mkdir(mode=0o700)
                assert not (site / "config/license.php").exists()
                proc = subprocess.run(["php", str(ROOT / "tests/packaged_install_acceptance.php"), sku, str(site)],
                                      env=env, check=True, capture_output=True, text=True, timeout=90)
                result = json.loads(proc.stdout)
                assert result["sku"] == sku and result["installed"] is True
                results.append(result)
                print("PASS packaged installation " + sku, flush=True)
            assert hashlib.sha256(archive.read_bytes()).hexdigest() == digest
            print(json.dumps({"suite": "unified-package-six-skus", "package_sha256": digest,
                              "results": results, "real_issuer_verified": False,
                              "production_host_verified": False, "production_ready": False}))
        finally:
            agent.terminate()
            try:
                agent.wait(timeout=5)
            except subprocess.TimeoutExpired:
                agent.kill()
                agent.wait(timeout=5)

if __name__ == "__main__":
    main()
