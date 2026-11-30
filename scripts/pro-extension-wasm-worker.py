#!/usr/bin/env python3
"""Experimental offline Pro guest worker; not wired to the web application."""
import base64
import json
import sys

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
        response = execute(request)
        print(json.dumps(response, separators=(",", ":")))
        return 0
    except Exception:
        # Never reflect guest text, runtime paths, exception traces, or input.
        print("Extension worker refused request.", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
