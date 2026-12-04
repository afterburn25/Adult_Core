#!/usr/bin/env python3
"""Real loopback SMTP protocol acceptance; never contacts an external provider."""

import base64
import os
import pathlib
import shutil
import socketserver
import ssl
import subprocess
import threading
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]


class State:
    def __init__(self):
        self.messages = []
        self.commands = []
        self.lock = threading.Lock()


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        authenticated = False
        encrypted = False
        sender = None
        recipient = None
        self.wfile.write(b"220 fixture.example.test ESMTP\r\n")
        while True:
            raw = self.rfile.readline(8192)
            if not raw:
                return
            line = raw.decode("utf-8", errors="replace").rstrip("\r\n")
            command = line.split(" ", 1)[0].upper()
            with self.server.state.lock:
                self.server.state.commands.append(command)
            if command == "EHLO":
                if self.server.tls_context is not None and not encrypted:
                    self.wfile.write(b"250-fixture.example.test\r\n250-STARTTLS\r\n250 SIZE 65536\r\n")
                else:
                    # AUTH= form is valid ESMTP syntax and exercises client compatibility.
                    self.wfile.write(b"250-fixture.example.test\r\n250-AUTH=PLAIN LOGIN\r\n250 SIZE 65536\r\n")
            elif command == "STARTTLS" and self.server.tls_context is not None and not encrypted:
                self.wfile.write(b"220 2.0.0 begin TLS\r\n")
                self.wfile.flush()
                self.connection = self.server.tls_context.wrap_socket(self.connection, server_side=True)
                self.rfile = self.connection.makefile("rb", self.rbufsize)
                # StreamRequestHandler normally uses an unbuffered writer.
                # Preserve that contract after STARTTLS so EHLO/auth replies
                # are visible without an extra explicit flush per command.
                self.wfile = self.connection.makefile("wb", self.wbufsize)
                encrypted = True
            elif command == "AUTH" and line.upper().startswith("AUTH PLAIN "):
                token = line.split(" ", 2)[2]
                try:
                    decoded = base64.b64decode(token, validate=True)
                except Exception:
                    decoded = b""
                authenticated = decoded == b"\x00fixture-user\x00fixture-password"
                self.wfile.write(b"235 2.7.0 authenticated\r\n" if authenticated else b"535 5.7.8 denied\r\n")
            elif command == "MAIL" and authenticated:
                sender = line
                self.wfile.write(b"250 2.1.0 sender accepted\r\n")
            elif command == "RCPT" and authenticated:
                recipient = line
                self.wfile.write(b"250 2.1.5 recipient accepted\r\n")
            elif command == "DATA" and authenticated and sender and recipient:
                self.wfile.write(b"354 end with dot\r\n")
                data = []
                while True:
                    part = self.rfile.readline(8192)
                    if not part:
                        return
                    if part in (b".\r\n", b".\n"):
                        break
                    if part.startswith(b".."):
                        part = part[1:]
                    data.append(part)
                with self.server.state.lock:
                    self.server.state.messages.append((sender, recipient, b"".join(data)))
                self.wfile.write(b"250 2.0.0 queued\r\n")
                sender = recipient = None
            elif command == "QUIT":
                self.wfile.write(b"221 2.0.0 bye\r\n")
                return
            else:
                self.wfile.write(b"530 5.7.0 refused\r\n")


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True

    def __init__(self, address, state, tls_context=None):
        self.state = state
        self.tls_context = tls_context
        super().__init__(address, Handler)


def run(mode, port, cafile=None):
    env = dict(os.environ, AC_TEST_SMTP_PORT=str(port))
    command = ["php"]
    if cafile is not None:
        command += ["-d", f"openssl.cafile={cafile}"]
    command += ["tests/smtp_delivery_fixture.php", mode]
    return subprocess.run(
        command,
        cwd=ROOT, env=env, capture_output=True, text=True, timeout=20,
    )


def main():
    state = State()
    with Server(("127.0.0.1", 0), state) as server:
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        port = server.server_address[1]
        good = run("good", port)
        if good.returncode != 0:
            raise RuntimeError(f"good SMTP fixture failed: {good.stdout} {good.stderr}")
        bad = run("bad-auth", port)
        if bad.returncode != 0 or "refusal observed" not in bad.stdout:
            raise RuntimeError(f"SMTP auth refusal was not fail-closed: {bad.stdout} {bad.stderr}")
        starttls = run("starttls-required", port)
        if starttls.returncode != 0 or "refusal observed" not in starttls.stdout:
            raise RuntimeError(f"missing STARTTLS was not refused: {starttls.stdout} {starttls.stderr}")
        deadline = time.time() + 2
        while len(state.messages) < 4 and time.time() < deadline:
            time.sleep(0.02)
        server.shutdown()
        thread.join(timeout=2)

    if len(state.messages) != 4:
        raise AssertionError(f"expected 4 accepted messages, received {len(state.messages)}")
    bodies = [item[2].decode("utf-8", errors="strict") for item in state.messages]
    if "https://members.example.test/members/email/confirm?token=" + "a" * 64 not in bodies[0]:
        raise AssertionError("confirmation message did not use the fixed configured HTTPS origin")
    if "https://members.example.test/members/recover/reset?token=" + "b" * 64 not in bodies[1]:
        raise AssertionError("password recovery message did not use the fixed configured HTTPS origin")
    if "https://members.example.test/admin/recover/reset?token=" + "c" * 64 not in bodies[2]:
        raise AssertionError("administrator recovery message did not use the fixed configured HTTPS origin")
    if "existing authenticator or an unused MFA recovery code" not in bodies[2]:
        raise AssertionError("administrator recovery email omitted its two-proof requirement")
    if "\r\n.first line\r\n" not in bodies[3] or "\r\n..already dotted\r\n" not in bodies[3]:
        raise AssertionError("SMTP DATA dot-stuffing round trip failed")
    combined = "\n".join(bodies)
    if "fixture-password" in combined or "fixture-user" in combined:
        raise AssertionError("SMTP credentials leaked into delivered message")
    if "STARTTLS" not in state.commands:
        # It must not be sent when absent; the required-STARTTLS attempt should
        # fail immediately after capability inspection.
        pass
    else:
        raise AssertionError("client attempted STARTTLS when server did not advertise it")

    tls_verified = False
    openssl = shutil.which("openssl")
    if openssl:
        with tempfile.TemporaryDirectory(prefix="adult-core-smtp-tls-") as tmp:
            cert = pathlib.Path(tmp) / "cert.pem"
            key = pathlib.Path(tmp) / "key.pem"
            subprocess.check_call([
                openssl, "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                "-keyout", str(key), "-out", str(cert), "-subj", "/CN=127.0.0.1",
                "-addext", "subjectAltName=IP:127.0.0.1",
            ], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            context.load_cert_chain(certfile=cert, keyfile=key)
            tls_state = State()
            with Server(("127.0.0.1", 0), tls_state, context) as tls_server:
                tls_thread = threading.Thread(target=tls_server.serve_forever, daemon=True)
                tls_thread.start()
                result = run("starttls-good", tls_server.server_address[1], cert)
                tls_server.shutdown()
                tls_thread.join(timeout=2)
            if result.returncode != 0:
                raise RuntimeError(f"verified STARTTLS fixture failed: {result.stdout} {result.stderr}")
            if len(tls_state.messages) != 1 or "STARTTLS" not in tls_state.commands:
                raise AssertionError("verified STARTTLS SMTP handoff was not observed")
            tls_verified = True
    suffix = " including certificate-verified STARTTLS" if tls_verified else " (STARTTLS handshake skipped: openssl CLI unavailable)"
    print("Passed real loopback SMTP auth, delivery, dot-stuffing and refusal checks" + suffix + ".")


if __name__ == "__main__":
    main()
