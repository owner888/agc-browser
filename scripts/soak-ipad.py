#!/usr/bin/env python3
"""Run the workspace in a disposable iPad simulator, without an XCTest driver."""
import argparse
import json
import os
from pathlib import Path
import plistlib
import re
import shutil
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / 'tests/ipad-soak'


def run(*args, **kw):
    return subprocess.check_output(args, text=True, **kw).strip()


def build(project, sdk, output):
    cfg = json.loads((project / 'myphp.json').read_text())
    entry = project / 'app.php'
    source = entry.read_text()
    for anchor, replacement in [
        ('$root = App::path(MyPHP\\PathName::UserData);', "$root = sys_get_temp_dir() . '/' . getenv('AGC_SOAK_ID');"),
        ('$state->startWebKitWorkspace();', """$state->startWebKitWorkspace();
            App::after(1, static fn() => (require __DIR__ . '/Soak.php')($state));
            return;"""),
    ]:
        if source.count(anchor) != 1:
            raise ValueError('Workspace startup changed; review the fixture')
        source = source.replace(anchor, replacement)
    entry.write_text(source)
    shutil.copy(FIXTURE / 'Soak.php', project)
    shutil.copytree(FIXTURE / 'native', project / 'ios/native')
    ios = cfg['ios']
    env = dict(os.environ, MYPHP_IOS_SDK='iphonesimulator', MYPHP_IOS_RELEASE='1',
               MYPHP_IOS_MINIMUM=ios['minimumVersion'], MYPHP_IOS_INFO_PLIST=json.dumps(ios['infoPlist']))
    run('bash', sdk / 'scripts/package-ios-app.sh', entry, cfg['identifier'], 'agc-browser',
        output, cfg['version'] + '+1', cfg['name'], env=env)
    app = output / 'agc-browser.app'
    run('php', 'scripts/check-ipad-location.php', app)
    info = plistlib.loads((app / 'Info.plist').read_bytes())
    if not info['MyPHPProduction'] or 'platform IOSSIMULATOR' not in run('xcrun', 'vtool', '-show-build', app / 'agc-browser'):
        raise ValueError('Expected a simulator Release package')
    return app


def uikit_control(app, minimum):
    # Keep the staged identity, scene manifest and resources but link a standalone control.
    binary = app / 'agc-browser'
    native = FIXTURE / 'native'
    run('xcrun', '--sdk', 'iphonesimulator', 'clang', '-target', f'arm64-apple-ios{minimum}-simulator',
        '-Os', '-fobjc-arc', '-framework', 'UIKit', '-framework', 'WebKit', '-framework', 'Foundation',
        '-framework', 'CoreGraphics', FIXTURE / 'UIKitControl.m', native / 'Metrics.m', native / 'Scene.m', '-o', binary)
    run('codesign', '--force', '--sign', '-', app)
    run('php', 'scripts/check-ipad-location.php', app)
    if 'myphp_app_blob' in run('xcrun', 'nm', '-g', binary):
        raise ValueError('Unexpected PHP bundle in native control')


def dirty_regions(pid):
    # These are dirty VM bytes, not live objects or the allocator's size_in_use.
    text = run('footprint', '--swapped', '-f', 'bytes', '-p', str(pid), timeout=12)
    if f'agc-browser [{pid}]' not in text:
        raise ValueError('Unexpected footprint process')
    rows = re.findall(r'^\s*(\d+) B\s+\d+ B\s+\d+ B\s+\d+ B\s+\d+\s+(.+)$', text, re.M)
    result = {key.strip(): int(size) for size, key in rows if key.startswith(
        ('Malloc ', 'WebKit Malloc', 'CoreAnimation', 'IOSurface', 'Metal', 'App-Specific Tag 11'))}
    if not any(k.startswith('Malloc ') for k in result):
        raise ValueError('No allocator categories')
    return result


def drive(args, sim, bundle):
    data = Path(sim('get_app_container', bundle, 'data'))
    with tempfile.TemporaryDirectory(prefix='soak-', dir=data / 'tmp') as tmp:
        try:
            collect(args, sim, bundle, Path(tmp))
        finally:
            subprocess.run(['xcrun', 'simctl', 'terminate', args.udid, bundle], capture_output=True)


def collect(args, sim, bundle, folder):
    log = folder / 'events.jsonl'
    launch = sim('launch', bundle, env=dict(os.environ, SIMCTL_CHILD_AGC_SOAK_ROUNDS=str(args.rounds),
                                            SIMCTL_CHILD_AGC_SOAK_MODE=args.mode, SIMCTL_CHILD_AGC_SOAK_ID=folder.name,
                                            SIMCTL_CHILD_AGC_SOAK_BACKGROUND=str(int(args.background)),
                                            SIMCTL_CHILD_AGC_SOAK_RECOVERY=str(int(args.recovery))))
    pid = int(launch.split(':')[-1])
    expected = [(n, phase) for n in range(args.rounds + 1) for phase in ('full', 'return')]
    if args.recovery:
        expected.extend((args.rounds, phase) for phase in ('idle60', 'idle300', 'resumed'))
    trips = 0
    pos = 0
    frames = 0
    deadline = time.monotonic() + 90
    with args.output.open('x') as dest:
        while time.monotonic() < deadline:
            time.sleep(0.15)
            if not log.exists():
                continue
            with log.open() as f:
                f.seek(pos)
                line = f.readline()
                if not line.endswith('\n'):
                    continue
                pos = f.tell()
            row = json.loads(line)
            if row['pid'] != pid or 'error' in row:
                raise RuntimeError(row)
            if expected:
                if row['trips'] != trips:
                    raise RuntimeError('Missing or unexpected background transition')
                if not args.uikit:
                    if row['frames'] <= frames and row['phase'] in ('full', 'return'):
                        raise RuntimeError('Workspace did not render between checkpoints')
                    frames = row['frames']
                if (row['round'], row['phase']) != expected.pop(0):
                    raise ValueError('Missing or reordered sample')
            elif row.get('done') != args.rounds:
                raise ValueError('Missing completion marker')
            phase = row.get('phase')
            if phase and phase != 'full':
                row['dirty'] = dirty_regions(pid)
            if phase == 'idle300' or phase == 'full' and args.background:
                sim('launch', 'com.apple.Preferences', timeout=10)
                time.sleep(2)
                if sim('launch', bundle, timeout=10) != launch:
                    raise RuntimeError('Browser relaunched instead of resuming')
                trips += 1
            if phase and (phase != 'full' or args.background):
                (folder / f"{row['round']}-{phase}").touch(exist_ok=False)
            dest.write(json.dumps(dict(row, mode='uikit-' + args.mode if args.uikit else args.mode)) + '\n')
            dest.flush()
            if 'done' in row:
                print(f'PASS: {args.rounds} measured {args.mode} rounds plus warm-up, pid {pid}')
                return
            idle = {'idle60': 60, 'idle300': 240}.get(expected[0][1], 0) if expected else 0
            deadline = time.monotonic() + 90 + idle
    raise TimeoutError('Timed out awaiting a complete checkpoint')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('sdk', type=Path)
    parser.add_argument('udid', help='Booted disposable iPad with a restorable AGC Browser installation')
    parser.add_argument('output', type=Path)
    parser.add_argument('--rounds', type=int, default=50)
    parser.add_argument('--mode', default='address',
                        choices=['direct', 'address', 'input', 'render', 'draft', 'idle', 'held', 'reload'],
                        help='held and reload are draft controls available only with --uikit')
    parser.add_argument('--background', action='store_true', help='Switch to Settings and back at each full checkpoint')
    parser.add_argument('--recovery', action='store_true', help='Check after 60 and 300 seconds idle, then resume')
    parser.add_argument('--uikit', action='store_true', help='Standalone UIKit + WebKit control; no PHP runtime')
    args = parser.parse_args()
    if args.mode in ('held', 'reload') and not args.uikit:
        parser.error('Held and reload controls require --uikit')
    if args.uikit and (args.mode not in ('direct', 'draft', 'input', 'held', 'reload') or args.background or args.recovery):
        parser.error('Use direct, draft, input, held or reload without background or recovery for UIKit')
    args.sdk = args.sdk.resolve()
    args.output = args.output.resolve()
    if not 1 <= args.rounds <= 100 or args.output.exists():
        parser.error('Specify 1-100 rounds and a new output file')
    os.chdir(ROOT)
    devices = json.loads(run('xcrun', 'simctl', 'list', 'devices', '-j'))['devices']
    device, = [d for items in devices.values() for d in items if d['udid'] == args.udid]
    if device['state'] != 'Booted' or '.iPad-' not in device['deviceTypeIdentifier']:
        parser.error('A booted iPad simulator is required')
    bundle = json.loads((ROOT / 'myphp.json').read_text())['identifier']

    def sim(command, *params, **kw):
        return run('xcrun', 'simctl', command, args.udid, *params, **kw)

    original = Path(sim('get_app_container', bundle))
    if not args.output.parent.is_dir():
        parser.error('Output directory does not exist')
    run('php', 'scripts/check-ipad-location.php', original)
    project = Path(run('sh', 'scripts/stage-ipad.sh'))
    if project.parent != ROOT / '.myphp' or not project.name.startswith('ipad.'):
        raise ValueError('Unexpected staging path')
    try:
        with tempfile.TemporaryDirectory() as folder:
            app = build(project, args.sdk, Path(folder))
            if args.uikit:
                uikit_control(app, json.loads((project / 'myphp.json').read_text())['ios']['minimumVersion'])
            backup = project / 'original.app'
            run('ditto', original, backup)
            try:
                sim('install', app)
                drive(args, sim, bundle)
            finally:
                sim('install', backup)
                restored = Path(sim('get_app_container', bundle))
                run('cmp', backup / 'agc-browser', restored / 'agc-browser')
                shutil.rmtree(backup)
    finally:
        if (project / 'original.app').exists():
            print(f'Restore not verified. Saved original in {project}')
        else:
            shutil.rmtree(project)


if __name__ == '__main__':
    main()
