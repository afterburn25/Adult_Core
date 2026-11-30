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

MAX_MODULE = 32_768
MAX_REQUEST = 46_000
FUEL = 50_000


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
        key_hex = os.environ.pop("AC_PRO_GUEST_PROTOCOL_KEY", "")
        if not re.fullmatch(r"[a-f0-9]{64}", key_hex):
            raise ValueError("worker key required")
        key = bytes.fromhex(key_hex)
        response = execute(authenticate(request, key))
        print(json.dumps(authenticate_result(request, response, key), separators=(",", ":")))
        return 0
    except Exception:
        # Never reflect guest text, runtime paths, exception traces, or input.
        print("Extension worker refused request.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
