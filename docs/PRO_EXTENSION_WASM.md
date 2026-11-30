# Experimental Pro WebAssembly extension worker

The existing Lite/Pro signed package rule engine remains the supported in-app extension API. This separate experimental worker is the next step toward a Pro executable guest capability; it is NOT an installed package admission path or a production service. No uploaded PHP is executed.

The worker accepts bounded JSON on stdin with schema adult-core-pro-extension-wasm-v1, a base64 raw WebAssembly v1 binary (32 KiB maximum), and four integer enum indexes (0–7). Exactly one export, evaluate(i32,i32,i32,i32)->i32, returns 0 or 1. All imports, WASI, guest memories, tables and threads are prohibited; no linker or host callbacks are provided. Fuel bounds execution, including start functions; Linux process CPU limits also cover compilation. Errors are generic and never echo guest data. Synthetic CI uses Wasmtime 51.0.0.

This CLI is a disposable execution fixture, not an authorization boundary. Do not expose it to HTTP or send customer secrets, credentials or personal data. Before any integration, deploy a dedicated unprivileged Pro worker with independently enforced process memory, wall-clock and network limits and no access to the site tree; pin and audit the runtime distribution. Add signed manifest/guest identity binding, edition, entitlement and operator-grant checks and an authenticated job protocol; verify deny-by-default behavior and deployment on a real VPS. Keep arbitrary native code and PHP extensions unsupported. Gate 7 remains open.

## Signed guest package envelope

A guest ZIP may declare `pro_guest_api: pro-wasm-boolean-v1`, with exact `editions: ["pro"]`, `required_capabilities` including `pro_guest_wasm`, and one signed `guest.wasm` file. The verifier requires a bounded binary v1 header and exact signed hash, and rejects guest files without a declaration, incompatible editions, other WASM paths, and mixed administrative hook declarations. This is only envelope validation: the host does not advertise `pro_guest_wasm`, and guest modules cannot install through normal administration until a separately verified worker capability exists. The worker must independently validate the ABI/imports/resources before executing. Tests run in the existing PHP checks workflow using a disposable Python virtual environment.


## One-shot authenticated guest protocol

PHP `ProGuestProtocol` builds an HMAC-SHA256 authenticated request with random 128-bit request ID, UTC epoch issue time, exact base64 guest and four enum indexes. The worker requires an independently provisioned 64-hex `AC_PRO_GUEST_PROTOCOL_KEY` environment value, accepts requests only within 60 seconds, verifies authentication before guest execution, and returns a MAC-bound boolean response referencing the request ID and MAC. PHP verifies the matching response before use. The key is not included in request data or guest arguments. Cross-language CI exercises real PHP-to-Python requests and response verification, tampering, stale requests and wrong keys. This one-shot protocol does not provide persistent replay prevention or a deployed service; production dispatch, per-manifest owner approval and isolated service configuration are still required. The dedicated guest private reader supports 32 KiB without widening the generic 4 KiB capture helper.


## Persistent one-shot replay reservation

Provision a separate canonical owner-only 0700 directory and set `AC_PRO_GUEST_REPLAY_DIR` for the worker. After HMAC verification and before compilation, each request ID is reserved in a key-scoped exclusive-create 0600 receipt; the receipt and directory are fsynced. Directory flock serializes bounded admission and expiry. Failed/trapping guests still consume their request ID. Receipts expire after five minutes, exceeding the 60-second request window; unsafe entries, contention or a full store deny admission. The tests exercise process restarts, simultaneous duplicate requests, trapped guests, malformed directory contents and unsafe directory modes. This local single-host store is not distributed replay protection, and filesystem durability depends on the deployment. Do not reset it while a key remains active. Production dispatch and operator authorization remain unimplemented.


## Operator grant and authorized dispatch boundary

`PackageStore::setProGuestGrant()` is CLI-only and binds an enabled compatible module to its exact signed manifest SHA-256. Allow requires a READY signed Pro installation and valid Pro core/domain license, current dependencies and paid module entitlement. Disable, update, rollback and interrupted recovery erase the grant. Revocation removes permission without executing code. `evaluateProGuest()` holds local maintenance and package locks, verifies current signed guest bytes and authorization, constructs an authenticated request, calls an explicitly supplied trusted transport and verifies the response. It checks authorization again before returning the boolean. The synthetic test transport is not a real deployed worker; normal administration still cannot advertise the guest capability. No HTTP execution route is exposed. A production transport and OS-level isolation remain outstanding.


## Local socket deployment template

`ProGuestSocketTransport` uses a bounded CLI-only Unix socket request/response with a total eight-second deadline and fixed default endpoint `/run/adult-core-guest/worker.sock`. It rejects unsafe paths, world-accessible sockets and oversized responses. `examples/pro-guest/` contains systemd socket activation and one-process-per-connection service templates. The service uses a distinct static unprivileged worker account, private network, restricted address families, no new privileges, read-only system paths, an operator-provisioned dedicated root filesystem, CPU/memory/task/time limits and a private persistent replay directory. The shared MAC key is passed via systemd credentials, not command line. The operator must prepare and verify the root filesystem, worker account, client group, credential file, runtime wheel provenance and replay directory; do not copy the website or its secrets into the guest root. The worker capability is still not advertised by host detection. CI tests the real socket protocol using a disposable local socket, not actual systemd confinement or a commercial VPS.

The signed ZIP stores the instance service as `adult-core-guest-instance.service.template` to preserve the strict archive path allowlist. Install its reviewed contents on the host as `/etc/systemd/system/adult-core-guest@.service`; do not relax the source archive path policy.


## Administrator visibility

The package manager displays executable extension availability in both editions, labels it Pro Version Only, and keeps browser activation unavailable. If a signed guest is already present, its exact-generation local grant is displayed separately from production availability. A local grant does not imply an independently certified deployment. No executable approval or execution HTTP action exists. Real HTTP regression tests cover refused signed guest uploads and forged grant actions; package tests cover the grant/availability distinction.


## Authenticated live worker capability probe

On a READY licensed Pro site, run `php scripts/probe-pro-guest.php /absolute/installed-root < protocol-key-file` as the authorized nonroot site operator with socket access. The file is a private 64-hex protocol key, not the core license key. The probe sends two fresh MAC-authenticated built-in WebAssembly challenges with different expected boolean results through the fixed Unix socket; it verifies both responses and reports only redacted booleans. It does not run customer modules or grant permissions. `authenticated_runtime_verified` means the worker returned correct authenticated results, not that it is isolated. OS isolation, capability advertisement and production readiness remain false until independently verified. The probe does not modify the package registry; normal HTTP host inspection does not advertise the experimental executable capability. CI exercises actual PHP-to-worker socket challenges and fail-closed missing/unsafe socket behavior.
