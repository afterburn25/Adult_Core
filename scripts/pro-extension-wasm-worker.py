#!/usr/bin/env python3
"""Experimental offline Pro guest worker; not wired to the web application."""
import base64
import hashlib
import hmac
import json
import os
import re
import sys
import time
import stat
import fcntl

MAX_MODULE = 32_768
MAX_REQUEST = 46_000
FUEL = 50_000
MAX_RECEIPTS = 4096
REPLAY_RETENTION = 300


def unique_pairs(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("duplicate key")
        result[key] = value
    return result


def authenticate(request, key):
    if type(request) is not dict or set(request) != {"schema", "id", "issued_at", "module", "args", "mac"}:
        raise ValueError("invalid authenticated envelope")
    if type(request["id"]) is not str or not re.fullmatch(r"[a-f0-9]{32}", request["id"]):
        raise ValueError("invalid request id")
    if type(request["issued_at"]) is not int or abs(time.time() - request["issued_at"]) > 60:
        raise ValueError("expired request")
    if type(request["module"]) is not str or type(request["args"]) is not list or len(request["args"]) != 4:
        raise ValueError("invalid request input")
    if any(type(x) is not int or not 0 <= x <= 7 for x in request["args"]):
        raise ValueError("invalid enum indexes")
    message = "\n".join(["adult-core-pro-guest-request-v1", request["id"], str(request["issued_at"]),
                         request["module"], ",".join(map(str, request["args"]))])
    expected = hmac.new(key, message.encode(), hashlib.sha256).hexdigest()
    if type(request["mac"]) is not str or not hmac.compare_digest(expected, request["mac"]):
        raise ValueError("invalid request authentication")
    return {k: request[k] for k in ("schema", "module", "args")}


def reserve_request(request, key):
    """Persist a consumed request ID before execution, across worker restarts.

    The operator supplies an already provisioned private directory, outside
    the application tree. Serialize admission and bounded expiry on its inode.
    No failure (including a guest trap) releases a consumed request.
    """
    path = os.environ.pop("AC_PRO_GUEST_REPLAY_DIR", "")
    if not os.path.isabs(path) or os.path.realpath(path) != path:
        raise ValueError("private canonical replay directory required")
    directory = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        info = os.fstat(directory)
        if info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o700:
            raise ValueError("unsafe replay directory")
        fcntl.flock(directory, fcntl.LOCK_EX | fcntl.LOCK_NB)
        now = int(time.time())
        # Check freshness again under the lock before any reservation.
        if abs(now - request["issued_at"]) > 60:
            raise ValueError("expired request")
        scope = hmac.new(key, b"adult-core-pro-guest-replay-v1", hashlib.sha256).hexdigest()[:32]
        name = scope + "-" + request["id"]
        active = 0
        scanned = 0
        for entry in os.scandir(directory):
            scanned += 1
            if scanned > MAX_RECEIPTS * 2:
                raise ValueError("replay directory exceeds scan limit")
            if not re.fullmatch(r"[a-f0-9]{32}-[a-f0-9]{32}", entry.name):
                raise ValueError("unexpected replay record")
            info = entry.stat(follow_symlinks=False)
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                    or stat.S_IMODE(info.st_mode) != 0o600 or info.st_nlink != 1
                    or info.st_size != 0 or info.st_mtime > now + 60):
                raise ValueError("unsafe replay record")
            if info.st_mtime < now - REPLAY_RETENTION:
                os.unlink(entry.name, dir_fd=directory)
            else:
                active += 1
        if active >= MAX_RECEIPTS:
            raise ValueError("replay capacity exhausted")
        receipt = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                          0o600, dir_fd=directory)
        try:
            os.fsync(receipt)
        finally:
            os.close(receipt)
        os.fsync(directory)
    finally:
        os.close(directory)


def authenticate_result(request, response, key):
    result = response["result"]
    message = "\n".join(["adult-core-pro-guest-result-v1", request["id"], request["mac"],
                         "1" if result else "0"])
    return {"schema": response["schema"], "id": request["id"], "request_mac": request["mac"],
            "result": result, "mac": hmac.new(key, message.encode(), hashlib.sha256).hexdigest()}


def execute(request):
    import wasmtime

    if type(request) is not dict or set(request) != {"schema", "module", "args"}:
        raise ValueError("invalid request")
    if request["schema"] != "adult-core-pro-extension-wasm-v1":
        raise ValueError("invalid schema")
    encoded, args = request["module"], request["args"]
    if type(encoded) is not str or len(encoded) > 44_000:
        raise ValueError("invalid module")
    module_bytes = base64.b64decode(encoded, validate=True)
    if not 8 <= len(module_bytes) <= MAX_MODULE or module_bytes[:8] != b"\0asm\x01\0\0\0":
        raise ValueError("binary WebAssembly v1 required")
    if type(args) is not list or len(args) != 4 or any(type(x) is not int or not 0 <= x <= 7 for x in args):
        raise ValueError("invalid enum indexes")
    config = wasmtime.Config()
    config.consume_fuel = True
    config.wasm_threads = False
    engine = wasmtime.Engine(config)
    module = wasmtime.Module(engine, module_bytes)
    if module.imports:
        raise ValueError("guest imports are prohibited")
    exports = module.exports
    if len(exports) != 1 or exports[0].name != "evaluate":
        raise ValueError("exactly one evaluate export required")
    signature = exports[0].type
    if not isinstance(signature, wasmtime.FuncType) or list(signature.params) != [wasmtime.ValType.i32()] * 4 or list(signature.results) != [wasmtime.ValType.i32()]:
        raise ValueError("invalid guest ABI")
    store = wasmtime.Store(engine)
    store.set_limits(memory_size=0, table_elements=0, instances=1, tables=0, memories=0)
    store.set_fuel(FUEL)
    instance = wasmtime.Instance(store, module, [])
    result = instance.exports(store)["evaluate"](store, *args)
    if type(result) is not int or result not in (0, 1):
        raise ValueError("guest must return boolean")
    return {"schema": "adult-core-pro-extension-wasm-result-v1", "result": bool(result)}


def main():
    try:
        # Linux process-level CPU limit also covers module compilation.
        import resource
        resource.setrlimit(resource.RLIMIT_CPU, (2, 3))
        raw = sys.stdin.buffer.read(MAX_REQUEST + 1)
        if len(raw) > MAX_REQUEST:
            raise ValueError("request too large")
        request = json.loads(raw, object_pairs_hook=unique_pairs)
        credentials = os.environ.get("CREDENTIALS_DIRECTORY")
        if credentials:
            # systemd credentials are outside the website and not in process argv.
            with open(os.path.join(credentials, "guest-protocol"), "rb") as secret:
                key_hex = secret.read(66).decode("ascii").strip()
        else:
            key_hex = os.environ.pop("AC_PRO_GUEST_PROTOCOL_KEY", "")
        if not re.fullmatch(r"[a-f0-9]{64}", key_hex):
            raise ValueError("worker key required")
        key = bytes.fromhex(key_hex)
        authenticated = authenticate(request, key)
        reserve_request(request, key)
        response = execute(authenticated)
        print(json.dumps(authenticate_result(request, response, key), separators=(",", ":")))
        return 0
    except Exception:
        # Never reflect guest text, runtime paths, exception traces, or input.
        print("Extension worker refused request.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
