#!/usr/bin/env python3
"""Real loopback Pro-agent probe and safe CLI diagnostics; no production service."""
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
PHP = ["php", str(ROOT / "scripts" / "deployment-preflight.php")]
CHECKS = 0

def check(test, message):
    global CHECKS
    if not test:
        raise AssertionError(message)
    CHECKS += 1


def scan(expected="lite", document_root=None, phase="preinstall", env=None):
    args = PHP + [f"--document-root={document_root or ROOT / 'public'}", f"--expected-edition={expected}", f"--phase={phase}", "--json=1"]
    proc = subprocess.run(args, env=env, capture_output=True, text=True, timeout=15)
    return proc.returncode, json.loads(proc.stdout), proc.stderr


def probe_local_token(project, env):
    proc = subprocess.run([
        "php", "-r",
        'require $argv[1]."/src/Support/Autoload.php";'
        'echo json_encode((new \\AdultCore\\Capability\\ProAgentClient())->detectCapabilities($argv[2]));',
        str(ROOT), str(project),
    ], env=env, capture_output=True, text=True, check=True, timeout=10)
    check(not proc.stderr, "Local token diagnostics remain silent")
    return "pro_agent" in json.loads(proc.stdout)


def check_local_token_custody(token, env):
    without_env_token = dict(env)
    without_env_token.pop("AFTERBURN_PRO_AGENT_TOKEN", None)
    with tempfile.TemporaryDirectory(prefix="adultcore-agent-token-") as directory:
        project = Path(directory)
        config = project / "config"
        config.mkdir(mode=0o700)
        path = config / "pro-agent-secret.php"
        path.write_text(f"<?php return '{token}';", encoding="ascii")
        path.chmod(0o600)
        check(probe_local_token(project, without_env_token), "Private token file authenticates")
        path.chmod(0o640)
        check(not probe_local_token(project, without_env_token), "Group-readable token file refused")
        check(probe_local_token(project, env), "Environment token takes precedence over the file")
        path.chmod(0o600)
        alias = config / ".token-alias"
        os.link(path, alias)
        check(not probe_local_token(project, without_env_token), "Multiply linked token file refused")
        alias.unlink()
        path.rename(alias)
        path.symlink_to(alias.name)
        check(not probe_local_token(project, without_env_token), "Symlinked token file refused")
        path.unlink()
        alias.rename(path)
        config.chmod(0o770)
        check(not probe_local_token(project, without_env_token), "Group-writable token directory refused")
        config.chmod(0o700)
        check(probe_local_token(project, without_env_token), "Restored custody authenticates again")


def main():
    code, lite, err = scan()
    check(code in (0, 2) and not err, "Lite diagnostic emits JSON and stable exit code")
    check(lite["schema"] == "adult-core-deployment-preflight-v1", "Versioned report")
    check(lite["phase"] == "preinstall", "Expected preinstall status")
    check(next(x for x in lite["checks"] if x["id"] == "installation_gate")["pass"], "Installer locked until completed")
    check(lite["external_verification_required"], "Does not claim hosting certification")
    code, wrong, _ = scan(document_root=ROOT)
    check(code == 2 and wrong["result"] == "blocked", "Wrong docroot fails")
    check(not next(x for x in wrong["checks"] if x["id"] == "host_secure_public_document_root")["pass"], "Docroot mismatch explicit")
    bad = subprocess.run(PHP + ["--expected-edition=lite"], capture_output=True, text=True)
    check(bad.returncode == 64, "Missing docroot refused")
    unknown = subprocess.run(PHP + ["--document-root=/tmp", "--expected-edition=lite", "--phase=preinstall", "--extra=value"], capture_output=True, text=True)
    check(unknown.returncode == 64, "Unknown options refused")

    # Pro status must originate from a live token-authenticated loopback service,
    # not an edition flag. This is only the demo and never production certification.
    token = secrets.token_urlsafe(42)
    env = dict(os.environ, AFTERBURN_PRO_AGENT_TOKEN=token)
    server = subprocess.Popen([sys.executable, str(ROOT / "scripts" / "pro-agent-demo.py")],
                              env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        import urllib.request
        alive = False
        for _ in range(40):
            try:
                req = urllib.request.Request("http://127.0.0.1:8787/v1/status", headers={"Authorization": "Bearer " + token})
                with urllib.request.urlopen(req, timeout=0.25) as resp:
                    alive = json.loads(resp.read())["status"] == "ok"
                if alive: break
            except OSError:
                time.sleep(0.1)
        check(alive, "Authenticated loopback demo running")
        _, pro, _ = scan(expected="pro", env=env)
        by_id = {x["id"]: x for x in pro["checks"]}
        check(by_id["host_verified_pro_background_service"]["pass"], "Agent accepted only with matching token")
        capability = by_id["edition_capabilities"]
        check(capability["pass"] or "pro_agent" not in capability["detail"],
              "Pro agent capability satisfied whether all requirements pass or another dependency is missing")
        wrong_env = dict(env, AFTERBURN_PRO_AGENT_TOKEN=secrets.token_urlsafe(42))
        _, badpro, _ = scan(expected="pro", env=wrong_env)
        check(not next(x for x in badpro["checks"] if x["id"] == "host_verified_pro_background_service")["pass"],
              "Wrong Pro agent token refused")
        check("pro_agent" in next(x["detail"] for x in badpro["checks"] if x["id"] == "edition_capabilities"),
              "Pro capability missing with wrong token")
        check("production-supervised" in " ".join(pro["external_verification_required"]),
              "Local demo not treated as production")
        check_local_token_custody(token, env)
    finally:
        server.terminate()
        try: server.wait(timeout=3)
        except subprocess.TimeoutExpired:
            server.kill(); server.wait(timeout=3)
    print(f"Passed {CHECKS} loopback deployment checks.")

if __name__ == "__main__":
    main()
