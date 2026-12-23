#!/usr/bin/env python3
"""Stage the reviewed upstream uBlock Origin component before signing Resources."""

import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import shutil
import stat
import tempfile
from urllib.request import urlopen
from zipfile import ZipFile

VERSION = "1.78.0"
SOURCE = f"https://github.com/gorhill/uBlock/tree/{VERSION}"
URL = f"https://github.com/gorhill/uBlock/releases/download/{VERSION}/uBlock0_{VERSION}.chromium.zip"
DIGEST = "7f2eed1dd9ad6e8d50b7dedfd483c476afa4ae7284cf1dac00472f6460eeb50e"
# Public identity from the independently checksum-pinned upstream Chromium CRX.
KEY = (
    "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAsgdkJHEX8xHAytYy3Rihqn5FoU/cbPKhoorkCCsgF8HR2y2OSWGM1Ojrmnr0ebgM9WA1pl1hr1CmOH7DjgQVKRhzBjK7/Zb6RVJNPVGEQvV9CdCUwOTKsu1qQGRbjm9Z/DkYxgu6B2sLo0ZpQ/IBsmBvs+FGR4CqrWra8GZPwn7n3FibeoxcArWiAx85N2Oyiaef2Geytoog4hS+I5Fs3ymKkEeTYM3tzeC0U5nZ010LCnlQe0cQ3UDOro8VzLosuhaxAsrPFErIOfIUfvV3sNhQJrySqgii9Xv6RWT8TI3pHL1yjevKKTxNb2VbPlTOi5MyzPowWV8hHJEOkwq2dQIDAQAB"
)
MAX_ARCHIVE = 16 * 1024 * 1024
MAX_EXPANDED = 64 * 1024 * 1024


def stage(resources: Path, archive: Path | None) -> None:
    destination = resources / "AGCBundledUBlockOrigin"
    if not resources.is_dir() or destination.exists() or destination.is_symlink():
        raise ValueError("Choose an existing Resources directory without a staged blocker")
    with tempfile.TemporaryDirectory(prefix=".agc-blocker-", dir=resources) as scratch:
        scratch = Path(scratch)
        if archive is None:
            archive = scratch / "upstream.zip"
            with urlopen(URL, timeout=30) as response:
                if not response.url.startswith("https://"):
                    raise ValueError("uBlock Origin archive must be downloaded over HTTPS")
                archive.write_bytes(response.read(MAX_ARCHIVE + 1))
        if archive.stat().st_size > MAX_ARCHIVE or hashlib.sha256(archive.read_bytes()).hexdigest() != DIGEST:
            raise ValueError("uBlock Origin archive does not match the pinned SHA-256")
        root = scratch / "component"
        root.mkdir()
        with ZipFile(archive) as upstream:
            entries = upstream.infolist()
            if len(entries) > 3000 or sum(e.file_size for e in entries) > MAX_EXPANDED:
                raise ValueError("uBlock Origin archive exceeds the staging limits")
            for entry in entries:
                path = PurePosixPath(entry.filename)
                mode = stat.S_IFMT(entry.external_attr >> 16)
                if not path.parts or path.parts[0] != "uBlock0.chromium" or ".." in path.parts or "\\" in entry.filename:
                    raise ValueError("Unexpected uBlock Origin archive path")
                if mode not in (0, stat.S_IFDIR, stat.S_IFREG):
                    raise ValueError("Unexpected uBlock Origin archive entry type")
                target = root.joinpath(*path.parts[1:])
                if entry.is_dir():
                    target.mkdir(parents=True, exist_ok=True)
                else:
                    target.parent.mkdir(parents=True, exist_ok=True)
                    with upstream.open(entry) as source, target.open("xb") as dest:
                        shutil.copyfileobj(source, dest)
        manifest_path = root / "manifest.json"
        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
        if (manifest.get("manifest_version"), manifest.get("version")) != (2, VERSION):
            raise ValueError("Expected the pinned full Chromium extension, not Lite")
        if "key" in manifest or "update_url" in manifest or "<all_urls>" not in manifest.get("permissions", []):
            raise ValueError("Unexpected upstream permission or update metadata")
        # A trusted component needs a stable ID, not access to privileged internal URLs.
        manifest["key"] = KEY
        manifest["permissions"].remove("<all_urls>")
        manifest["permissions"].extend(["http://*/*", "https://*/*", "ws://*/*", "wss://*/*"])
        manifest_path.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        # Do not signal on registration, startup reload or a failed list load.
        # CEF observes only the fixed background host, never a web tab's title.
        startup = root / "js/start.js"
        source = startup.read_text(encoding="utf-8")
        hook = "    webRequest.start({ discard: suspended !== true });"
        if source.count(hook) != 1:
            raise ValueError("Missing unique post-filter startup hook")
        policy = r"""
    // AGC Browser integration, GPL-3.0, 2026-12-23. Data only, no page IPC.
    if ( µb.staticNetFilteringEngine.getFilterCount() > 0 &&
         agcCosmeticEngine.getFilterCount() > 0 ) {
        const original = µb.trustedSites.toLines();
        window.addEventListener('message', event => {
            if (!event.isTrusted || event.source !== null ||
                event.origin !== location.origin || typeof event.data !== 'string') return;
            const token = event.data.slice(0, 32);
            if (!/^[0-9a-f]{32}$/.test(token) || event.data[32] !== '\n') return;
            const { enabled, hosts } = JSON.parse(event.data.slice(33));
            if (typeof enabled !== 'boolean' || !Array.isArray(hosts) ||
                !hosts.every(h => typeof h === 'string' && /^[a-z0-9._:\[\]-]{1,253}$/.test(h))) return;
            µb.trustedSites.fromLines([...original, ...hosts, ...(enabled ? [] : ['/^(?:https?|wss?):\\/\\//'])]);
            document.title = 'AGC:' + token;
        });
        document.title = 'AGC:ready';
    }
"""
        startup.write_text(
            source.replace(hook, hook + policy) + "\nimport agcCosmeticEngine from './cosmetic-filtering.js';\n",
            encoding="utf-8",
        )
        if not (root / "LICENSE.txt").is_file():
            raise ValueError("Missing upstream license")
        (root / "AGC-NOTICE.txt").write_text(
            f"uBlock Origin {VERSION}, Raymond Hill and contributors, separately distributed under GPL-3.0.\n"
            f"Corresponding upstream source: {SOURCE}\n"
            "AGC Browser changes (2026-12-23): component identity, restricted host permissions, readiness and trusted-site policy.\n"
            "Reproduce with https://github.com/owner888/agc-browser/blob/main/scripts/stage-bundled-blocker.py\n"
            f"Upstream archive: {URL}\nSHA-256: {DIGEST}\n"
            "The extension and filter assets retain their upstream notices.\n",
            encoding="utf-8",
        )
        root.rename(destination)


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("resources", type=Path)
    cli.add_argument("--archive", type=Path, help="Use a previously downloaded copy of the pinned archive")
    options = cli.parse_args()
    stage(options.resources, options.archive)
