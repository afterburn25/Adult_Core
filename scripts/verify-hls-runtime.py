#!/usr/bin/env python3
"""Verify and extract the exact upstream HLS.js light build for offline review.

No network access, no archive extraction of arbitrary paths, no installation
into the public root, no production enablement.
"""
import hashlib
import json
import os
import pathlib
import stat
import sys
import zipfile

VERSION = "1.7.4"
ARCHIVE_SIZE = 7767145
ARCHIVE_SHA256 = "933978ce8ec55b80216c2447b22d5c22c388a086612b88ee8382b3f70bd80165"
ENTRY = "dist/hls.light.min.js"
LIMIT = 2 * 1024 * 1024


def verified_bytes(source):
    with open(source, "rb") as stream:
        before = os.fstat(stream.fileno())
        if not stat.S_ISREG(before.st_mode) or before.st_size != ARCHIVE_SIZE:
            raise ValueError("unexpected upstream archive")
        raw = stream.read(ARCHIVE_SIZE + 1)
        after = os.fstat(stream.fileno())
        if len(raw) != ARCHIVE_SIZE or before.st_mtime_ns != after.st_mtime_ns or before.st_ctime_ns != after.st_ctime_ns:
            raise ValueError("upstream archive changed")
    if hashlib.sha256(raw).hexdigest() != ARCHIVE_SHA256:
        raise ValueError("upstream archive digest mismatch")
    import io
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        matches = [entry for entry in archive.infolist() if entry.filename == ENTRY]
        if len(matches) != 1:
            raise ValueError("ambiguous distribution entry")
        info = matches[0]
        if not 1 <= info.file_size <= LIMIT or info.is_dir() or info.flag_bits & 1:
            raise ValueError("unsafe distribution entry")
        mode = info.external_attr >> 16
        if stat.S_IFMT(mode) not in (0, stat.S_IFREG):
            raise ValueError("distribution entry must be a regular file")
        with archive.open(info) as stream:
            payload = stream.read(LIMIT + 1)
        if len(payload) != info.file_size:
            raise ValueError("invalid distribution length")
    return payload


def main():
    if len(sys.argv) != 3:
        raise ValueError("usage: verify-hls-runtime.py upstream-release.zip /private/output-directory")
    directory = pathlib.Path(sys.argv[2])
    if not directory.is_absolute() or directory.resolve() != directory or not directory.is_dir():
        raise ValueError("canonical existing output directory required")
    root = pathlib.Path(__file__).resolve().parents[1]
    if directory == root or root in directory.parents:
        raise ValueError("output must remain outside application source")
    if stat.S_IMODE(directory.stat().st_mode) != 0o700:
        raise ValueError("output directory must be private")
    payload = verified_bytes(sys.argv[1])
    dest = directory / "hls.light.min.js"
    fd = os.open(dest, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, "wb") as output:
            output.write(payload)
            output.flush()
            os.fsync(output.fileno())
    except Exception:
        dest.unlink()
        raise
    print(json.dumps({"schema": "adult-core-hls-runtime-evidence-v1", "version": VERSION,
                      "upstream_archive_sha256": ARCHIVE_SHA256, "runtime_sha256": hashlib.sha256(payload).hexdigest(),
                      "runtime_bytes": len(payload), "production_ready": False}, separators=(",", ":")))


if __name__ == "__main__":
    try:
        main()
    except Exception:
        print("HLS runtime verification refused.", file=sys.stderr)
        sys.exit(1)
