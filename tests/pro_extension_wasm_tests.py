"""Synthetic guest programs only. Never run against a customer installation."""
import base64
import json
import pathlib
import subprocess
import sys

import wasmtime

WORKER = pathlib.Path(__file__).resolve().parents[1] / "scripts/pro-extension-wasm-worker.py"


def run(wat, args=None):
    request = {"schema": "adult-core-pro-extension-wasm-v1",
               "module": base64.b64encode(wasmtime.wat2wasm(wat)).decode(),
               "args": [1, 0, 0, 0] if args is None else args}
    return subprocess.run([sys.executable, "-I", str(WORKER)],
                          input=json.dumps(request), text=True,
                          capture_output=True, timeout=8)


def denied(wat, args=None):
    result = run(wat, args)
    assert result.returncode != 0 and result.stdout == "", result


abi = '(func (export "evaluate") (param i32 i32 i32 i32) (result i32) '
valid = "(module " + abi + "local.get 0 i32.const 1 i32.eq))"
yes = run(valid)
assert yes.returncode == 0, yes.stderr
assert json.loads(yes.stdout)["result"] is True
no = run(valid, [0, 0, 0, 0])
assert no.returncode == 0 and json.loads(no.stdout)["result"] is False
denied('(module (import "wasi_snapshot_preview1" "fd_write" (func)) ' + abi + 'i32.const 1))')
denied('(module (memory 1) ' + abi + 'i32.const 1))')
denied('(module (table 1 funcref) ' + abi + 'i32.const 1))')
denied('(module ' + abi + 'i32.const 2))')
denied('(module ' + abi + 'unreachable))')
denied('(module ' + abi + '(loop $again br $again) i32.const 1))')
denied('(module (func (export "evaluate") (result i64) i64.const 1))')
denied('(module ' + abi + 'i32.const 1) (func (export "extra")))')
denied(valid, [True, 0, 0, 0])
denied(valid, [8, 0, 0, 0])
print("Passed isolated WebAssembly worker ABI, import, resource and trap tests.")
