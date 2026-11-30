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
