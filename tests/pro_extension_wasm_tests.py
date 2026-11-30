"""Synthetic guest programs only. Never run against a customer installation."""
import base64
import json
import os
import pathlib
import secrets
import subprocess
import sys
import tempfile
import concurrent.futures
import socket
import threading

import wasmtime

WORKER = pathlib.Path(__file__).resolve().parents[1] / "scripts/pro-extension-wasm-worker.py"


KEY = secrets.token_hex(32)
PHP = r'''
require $argv[1].'/src/Support/Autoload.php';
$key=getenv('AC_PRO_GUEST_PROTOCOL_KEY');
$data=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
if($argv[2]==='request'){
    echo json_encode(\AdultCore\Package\ProGuestProtocol::request(base64_decode($data['module'],true),$data['args'],$key,$data['now']??null),JSON_THROW_ON_ERROR);
}else{
    echo json_encode(\AdultCore\Package\ProGuestProtocol::verifyResult($data['request'],$data['result'],$key),JSON_THROW_ON_ERROR);
}
'''
REPLAY = tempfile.TemporaryDirectory(prefix='ac-guest-replay-')
ENV = dict(os.environ, AC_PRO_GUEST_PROTOCOL_KEY=KEY,
           AC_PRO_GUEST_REPLAY_DIR=REPLAY.name)


def php(mode, data):
    return subprocess.run(["php", "-r", PHP, str(WORKER.parents[1]), mode],
                          input=json.dumps(data), text=True, capture_output=True, timeout=5, env=ENV)


def request_for(wat, args=None, now=None):
    data = {"module": base64.b64encode(wasmtime.wat2wasm(wat)).decode(),
            "args": [1, 0, 0, 0] if args is None else args, "now": now}
    result = php("request", data)
    return json.loads(result.stdout) if result.returncode == 0 else None


def send(request, env=ENV):
    return subprocess.run([sys.executable, "-I", str(WORKER)],
                          input=json.dumps(request), text=True,
                          capture_output=True, timeout=8, env=env)


def run(wat, args=None):
    request = request_for(wat, args)
    if request is None:
        return subprocess.CompletedProcess([], 1, "", "invalid PHP request")
    response = send(request)
    if response.returncode == 0:
        checked = php("verify", {"request": request, "result": response.stdout})
        assert checked.returncode == 0, checked.stderr
        assert json.loads(checked.stdout) == json.loads(response.stdout)["result"]
    return response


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
request = request_for(valid)
assert send(dict(request, mac="0"*64)).returncode != 0
assert send(dict(request, args=[0, 0, 0, 0])).returncode != 0
assert send(request_for(valid, now=1)).returncode != 0
assert send(request, dict(ENV, AC_PRO_GUEST_PROTOCOL_KEY=secrets.token_hex(32))).returncode != 0
response = send(request)
assert response.returncode == 0
changed = json.loads(response.stdout)
changed["result"] = not changed["result"]
assert php("verify", {"request": request, "result": json.dumps(changed)}).returncode != 0
assert php("verify", {"request": request_for(valid), "result": response.stdout}).returncode != 0
assert send(request).returncode != 0, "Replay after process restart accepted"
race = request_for(valid)
with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
    outcomes = list(pool.map(send, [race, race]))
assert sorted(x.returncode == 0 for x in outcomes) == [False, True]
trap = request_for('(module ' + abi + 'unreachable))')
assert send(trap).returncode != 0
assert send(trap).returncode != 0
assert len(list(pathlib.Path(REPLAY.name).glob("*-" + trap["id"]))) == 1
unsafe = pathlib.Path(REPLAY.name) / "unsafe-link"
unsafe.symlink_to("/dev/null")
assert send(request_for(valid)).returncode != 0
unsafe.unlink()
assert send(request_for(valid), dict(ENV, AC_PRO_GUEST_REPLAY_DIR="/tmp")).returncode != 0
assert send(request_for(valid)).returncode == 0
# Exercise PHP's real Unix socket transport with a separate worker subprocess.
# The fixture is not a systemd/UID isolation test.
with tempfile.TemporaryDirectory(prefix="ac-guest-socket-") as directory:
    socket_path = str(pathlib.Path(directory) / "worker.sock")
    server = socket.socket(socket.AF_UNIX)
    server.bind(socket_path)
    os.chmod(socket_path, 0o660)
    server.listen(1)
    server.settimeout(5)
    def serve():
        conn, _ = server.accept()
        with conn:
            conn.settimeout(5)
            proc = subprocess.run([sys.executable, "-I", str(WORKER)],
                                  stdin=conn, stdout=conn, stderr=subprocess.PIPE,
                                  timeout=8, env=ENV)
            assert proc.returncode == 0, proc.stderr
    request = request_for(valid)
    code = r'''
require $argv[1].'/src/Support/Autoload.php';
$request=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
$transport=new \AdultCore\Package\ProGuestSocketTransport($argv[2]);
echo json_encode(\AdultCore\Package\ProGuestProtocol::verifyResult($request,$transport($request),getenv('AC_PRO_GUEST_PROTOCOL_KEY')));
'''
    with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
        pending = pool.submit(serve)
        result = subprocess.run(["php", "-r", code, str(WORKER.parents[1]), socket_path],
                                input=json.dumps(request), text=True, capture_output=True, timeout=10, env=ENV)
        pending.result(timeout=10)
    assert result.returncode == 0 and result.stdout == "true", result.stderr
    probe_code = r'''
require $argv[1].'/src/Support/Autoload.php';
$transport=new \AdultCore\Package\ProGuestSocketTransport($argv[2]);
echo json_encode(\AdultCore\Package\ProGuestCapabilityProbe::inspect(getenv('AC_PRO_GUEST_PROTOCOL_KEY'),$transport));
'''
    def serve_twice():
        serve()
        serve()
    with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
        pending = pool.submit(serve_twice)
        checked = subprocess.run(["php", "-r", probe_code, str(WORKER.parents[1]), socket_path],
                                 text=True, capture_output=True, timeout=18, env=ENV)
        pending.result(timeout=18)
    report = json.loads(checked.stdout)
    assert checked.returncode == 0 and report["authenticated_runtime_verified"] is True, checked
    assert report["os_isolation_verified"] is False and report["production_ready"] is False
    assert report["production_capability_advertised"] is False
    server.close()
    os.unlink(socket_path)
    pathlib.Path(socket_path).symlink_to("/dev/null")
    refused = subprocess.run(["php", "-r", code, str(WORKER.parents[1]), socket_path],
                             input=json.dumps(request_for(valid)), text=True, capture_output=True, timeout=5, env=ENV)
    assert refused.returncode != 0
    missing = subprocess.run(["php", "-r", probe_code, str(WORKER.parents[1]), socket_path],
                             text=True, capture_output=True, timeout=5, env=ENV)
    assert json.loads(missing.stdout)["authenticated_runtime_verified"] is False
REPLAY.cleanup()
print("Passed authenticated guest execution, persistent replay denial, concurrent reservation and unsafe-directory tests.")
