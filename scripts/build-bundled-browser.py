#!/usr/bin/env python3
"""Build a signed, local macOS arm64 candidate. No publishing or profile access."""
import argparse
import hashlib
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
from urllib.request import urlopen
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parent.parent
SOURCE = 'https://codeload.github.com/gorhill/uBlock/zip/refs/tags/1.78.0'
SOURCE_SHA256 = 'f96ebd9316a7d0debaa96bd4c7dfa0920e9341592b5e5217264e3206f206a4c8'


def run(*args, **kwargs):
    subprocess.run(args, check=True, **kwargs)


def build(args):
    cli = args.myphp.resolve(strict=True) / 'bin/myphp'
    sdk = args.sdk.resolve(strict=True)
    out = args.output.resolve()
    out.mkdir(mode=0o700, parents=True, exist_ok=False)
    with tempfile.TemporaryDirectory(prefix='agc-browser-build-') as tmp:
        project = Path(tmp) / 'browser'
        project.mkdir()
        for folder in ['assets', 'src', 'resources', 'locales']:
            shutil.copytree(ROOT / folder, project / folder, ignore=shutil.ignore_patterns('.DS_Store'))
        for file in ['myphp.json', 'app.php', 'boot.php', 'view.php', 'settings.php']:
            shutil.copyfile(ROOT / file, project / file)
        resources = project / 'resources/darwin'
        stage = ROOT / 'scripts/stage-bundled-blocker.py'
        run('python3', stage, resources, *(['--archive', args.archive] if args.archive else []))
        source = resources / 'uBlock-Origin-Source'
        source.mkdir()
        upstream = source / 'uBlock-1.78.0-source.zip'
        if args.source:
            shutil.copyfile(args.source, upstream)
        else:
            with urlopen(SOURCE, timeout=60) as response:
                if not response.url.startswith('https://'):
                    raise ValueError('Insecure source download')
                upstream.write_bytes(response.read(16 * 1024 * 1024))
        if hashlib.sha256(upstream.read_bytes()).hexdigest() != SOURCE_SHA256:
            raise ValueError('Incorrect uBO corresponding source archive')
        with ZipFile(upstream) as z:
            if z.testzip() or 'uBlock-1.78.0/src/js/start.js' not in z.namelist():
                raise ValueError('Invalid uBO source')
        shutil.copyfile(stage, source / stage.name)
        env = dict(os.environ, MYPHP_CEF_CODECS5_ARCHIVE=str(sdk))
        run('php', cli, 'build', '-platform', 'darwin/arm64', '-skip-dmg', '-sign', args.sign,
            '-o', out, project, env=env)
        bundle = out / 'darwin-arm64/AGC Browser.app'
        contents = bundle / 'Contents'
        run('codesign', '--verify', '--deep', '--strict', bundle)
        library = contents / 'Frameworks/Chromium Embedded Framework.framework/Chromium Embedded Framework'
        symbols = subprocess.check_output(['nm', '-gU', library], text=True)
        for name in ['load_bundled_blocker', 'blocker_policy', 'webstore_install', 'webstore_items', 'webstore_manage']:
            if '_myphp_cef_bridge_' + name + '\n' not in symbols:
                raise ValueError('Missing CEF capability: ' + name)
        for folder in ['AGCBundledUBlockOrigin', 'uBlock-Origin-Source']:
            for file in (resources / folder).rglob('*'):
                if file.is_file() and file.read_bytes() != (contents / 'Resources' / file.relative_to(resources)).read_bytes():
                    raise ValueError('Component changed during packaging')
        archive = out / 'AGC-Browser-macOS-arm64-codecs-5-candidate.zip'
        run('ditto', '-c', '-k', '--sequesterRsrc', '--keepParent', bundle, archive)
        run('ditto', '-x', '-k', archive, Path(tmp) / 'check')
        run('codesign', '--verify', '--deep', '--strict', Path(tmp) / 'check' / bundle.name)
        print(hashlib.sha256(archive.read_bytes()).hexdigest(), archive)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('myphp', type=Path)
    parser.add_argument('sdk', type=Path, help='Pinned codecs-5 minimal SDK archive')
    parser.add_argument('output', type=Path, help='New output directory')
    parser.add_argument('--archive', type=Path, help='Local pinned uBO Chromium ZIP')
    parser.add_argument('--source', type=Path, help='Local pinned uBO source ZIP')
    parser.add_argument('--sign', default='-', help='Local signing identity, ad hoc by default')
    build(parser.parse_args())
