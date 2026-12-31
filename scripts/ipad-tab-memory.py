#!/usr/bin/env python3
"""Run a paced iPad tab lifecycle and memory diagnostic without XCTest."""
import argparse
import json
import os
from pathlib import Path
import secrets
import shutil
import statistics
import subprocess
import time

ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / 'tests/ipad-soak'
BUNDLE = json.loads((ROOT / 'myphp.json').read_text())['identifier']
SETTINGS = 'com.apple.Preferences'


def stage():
    project = Path(subprocess.check_output(['sh', ROOT / 'scripts/stage-ipad.sh'], text=True).strip())
    try:
        entry = project / 'app.php'
        source = entry.read_text()
        for before, after in (
            ("require __DIR__ . '/WebKitPreview.php';", """require __DIR__ . '/WebKitPreview.php';

$run = getenv('AGC_SOAK_ID');
if (!is_string($run) || preg_match('/\\Atabs-[a-f0-9]{24}\\z/', $run) !== 1 || getenv('AGC_TAB_MEMORY') !== '1') {
    throw new RuntimeException('Launch this isolated build with the tab memory driver.');
}"""),
            ('$root = App::path(MyPHP\\PathName::UserData);', "$root = sys_get_temp_dir() . '/' . getenv('AGC_SOAK_ID');"),
            ("            $state->startWebKitWorkspace();\n            if ($ticket === '' && !$state->tabs->items && !$state->showError && $state->allowsWebNavigation()) {\n                $state->startLikeArc();\n            }",
             """            $state->startWebKitWorkspace();
            App::after(1, static fn() => (require __DIR__ . '/Soak.php')($state));"""),
        ):
            if source.count(before) != 1:
                raise ValueError('Review the tab memory fixture: iPad startup changed')
            source = source.replace(before, after)
        entry.write_text(source)
        shutil.copyfile(FIXTURE / 'Soak.php', project / 'Soak.php')
        native = project / 'ios/native'
        native.mkdir()
        for name in ('native/Input.m', 'native/Metrics.m', 'native/Scene.m', 'KeyboardPresentation.m'):
            source = FIXTURE / name
            (native / source.name).write_text('#define AGC_INPUT_MEMORY_FIXTURE 1\n' + source.read_text())
    except BaseException:
        shutil.rmtree(project)
        raise
    return project


def validate(path, smoke):
    rows = [json.loads(line) for line in path.read_text().splitlines()]
    rounds = 3 if smoke else 25
    if any('error' in row for row in rows):
        raise ValueError(next(row['error'] for row in rows if 'error' in row))
    order = [(i, phase, trips) for i in range(rounds + 1) for phase, trips in (('full', i), ('return', i + 1))]
    order += [(rounds, phase, rounds + 1) for phase in ('idleStart', 'idle60', 'idle300')]
    order.append((rounds, 'resumed', rounds + 2))
    if len(rows) != len(order) + 1 or rows[-1].get('done') != rounds:
        raise ValueError('Incomplete tab soak')
    pid, last = rows[0].get('pid'), 0
    if type(pid) is not int or pid <= 0:
        raise ValueError('Invalid process')
    for row in rows:
        if row.get('pid') != pid or row.get('smoke') is not smoke or type(row.get('timeNs')) is not int or row['timeNs'] <= last:
            raise ValueError('Mixed process, acceptance tier or time')
        last = row['timeNs']
    returns = []
    frames = 0
    for row, (round_no, phase, trips) in zip(rows, order):
        if (row.get('round'), row.get('phase'), row.get('trips')) != (round_no, phase, trips):
            raise ValueError('Unexpected checkpoint or unconfirmed scene transition')
        count = 12 if phase == 'full' else 1
        if any(row.get(name) != count for name in ('mounted', 'views', 'pages')) or row.get('keyboardShows') != 0:
            raise ValueError('Unexpected tab/wrapper count or keyboard presentation')
        if any(type(row.get(name)) is not int or row[name] <= 0 for name in ('physical', 'mallocUsed', 'frames')):
            raise ValueError('Missing memory or render evidence')
        if phase in ('full', 'return'):
            if row['frames'] <= frames:
                raise ValueError('Workspace did not render between workload checkpoints')
            frames = row['frames']
        if phase == 'return':
            if not smoke and returns and row['timeNs'] - returns[-1]['timeNs'] < 59_500_000_000:
                raise ValueError('Missing full cycle pacing')
            returns.append(row)
    idle_start = rows[-5]['timeNs']
    for row, seconds in zip(rows[-4:-2], (3, 8) if smoke else (60, 300)):
        if not seconds - 0.1 <= (row['timeNs'] - idle_start) / 1e9 <= seconds + 3:
            raise ValueError('Missing undisturbed idle checkpoint')
    return rows, returns


def report(path, smoke):
    rows, returns = validate(path, smoke)
    baseline = returns[0]['physical']
    rounds = len(returns) - 1
    timespan = (rows[-2]['timeNs'] - rows[0]['timeNs']) / 1e9
    lines = ['# iPad tab memory diagnostic', '',
             'Setup smoke only; not the long-run gate.' if smoke else 'Full paced tab workload.',
             f'{rounds} measured rounds plus warm-up, {11 * (rounds + 1)} closes, {rounds + 2} verified scene returns. '
             f'{timespan:.1f} s from the first full checkpoint to final resume.',
             'Browser process only. Checkpoints are sampled, not maximum memory between samples.', '',
             '| Checkpoint | Physical MiB | From warm-up MiB | Malloc used MiB |', '|---|---:|---:|---:|']
    def add(label, physical, malloc):
        lines.append(f'| {label} | {physical / 2**20:.2f} | {(physical - baseline) / 2**20:+.2f} | {malloc / 2**20:.2f} |')
    add('Warm-up return', baseline, returns[0]['mallocUsed'])
    for index in range(1, len(returns), 5):
        group = returns[index:index + 5]
        add(f'Returns {index}–{index + len(group) - 1} median',
            statistics.median(r['physical'] for r in group), statistics.median(r['mallocUsed'] for r in group))
    labels = ('Final return', 'Idle baseline', 'Idle short', 'Idle long', 'After final scene return')
    for label, row in zip(labels, [returns[-1], *rows[-5:-1]]):
        add(label, row['physical'], row['mallocUsed'])
    lines.extend(['', f"Peak at sampled checkpoints: {max(r['physical'] for r in rows[:-1]) / 2**20:.2f} MiB.",
                  'A complete workload is not evidence of a memory plateau or of WebContent process memory.'])
    return '\n'.join(lines) + '\n'


def record(device, output, smoke, simulator):
    output.mkdir(mode=0o700)
    run_id = 'tabs-' + secrets.token_hex(12)
    rounds = 3 if smoke else 25
    env = dict(AGC_TAB_MEMORY='1', AGC_TAB_MEMORY_SMOKE=str(int(smoke)), AGC_SOAK_ID=run_id,
               AGC_SOAK_ROUNDS=str(rounds), AGC_SOAK_MODE='direct', AGC_SOAK_BACKGROUND='1', AGC_SOAK_RECOVERY='1')
    with (output / 'host.log').open('x') as log:
        core = ['xcrun', 'devicectl', 'device']
        domain = ['--device', device, '--domain-type', 'appDataContainer', '--domain-identifier', BUNDLE]
        remote = f'tmp/{run_id}'
        local = None
        if simulator:
            data = subprocess.check_output(['xcrun', 'simctl', 'get_app_container', device, BUNDLE, 'data'], text=True).strip()
            local = Path(data) / remote

        def run(command, **kw):
            return subprocess.run(command, stdout=log, stderr=subprocess.STDOUT, **kw)

        def launch(bundle, initial=False):
            if simulator:
                launch_env = dict(os.environ, **{f'SIMCTL_CHILD_{key}': value for key, value in env.items()}) if initial else None
                run(['xcrun', 'simctl', 'launch', *(['--terminate-running-process'] if initial else []), device, bundle],
                    env=launch_env, check=True, timeout=20)
            else:
                options = ['--terminate-existing', '--environment-variables', json.dumps(env)] if initial else []
                run([*core, 'process', 'launch', '--device', device, *options, bundle], check=True, timeout=30)

        def fetch(name, dest):
            if local is not None:
                source = local / name
                if not source.is_file():
                    return False
                shutil.copyfile(source, dest)
                return True
            try:
                result = run([*core, 'copy', 'from', *domain, '--source', f'{remote}/{name}',
                              '--destination', dest, '--timeout', '8'], timeout=12)
                if result.returncode == 0:
                    return dest.is_file()
            except subprocess.TimeoutExpired:
                pass
            dest.unlink(missing_ok=True)
            return False

        def wait(name, dest, timeout):
            deadline = time.monotonic() + timeout
            while not fetch(name, dest):
                if time.monotonic() >= deadline:
                    if name != 'finished.jsonl' and fetch('finished.jsonl', output / 'events.jsonl'):
                        validate(output / 'events.jsonl', smoke)
                    raise TimeoutError(f'Missing {name}; inspect host.log')
                time.sleep(0.25 if simulator else 2)

        def acknowledge(checkpoint, switch_scene):
            marker = output / f'ready-{checkpoint}'
            wait(marker.name, marker, 210)
            if marker.read_text() != 'ready\n':
                raise ValueError('Invalid scene marker')
            if switch_scene:
                launch(SETTINGS)
                time.sleep(2)
                launch(BUNDLE)
            ack = output / checkpoint
            ack.write_text('resume\n')
            if local is not None:
                shutil.copyfile(ack, local / checkpoint)
            else:
                run([*core, 'copy', 'to', *domain, '--source', ack,
                     '--destination', f'{remote}/{checkpoint}', '--timeout', '10'], check=True, timeout=15)

        launch(BUNDLE, initial=True)
        for step in range(rounds + 1):
            acknowledge(f'{step}-full', switch_scene=True)
        acknowledge(f'{rounds}-return', switch_scene=False)
        # This acknowledgement starts the idle clock; no host file transfers through the interval.
        time.sleep(9 if smoke else 301)
        acknowledge(f'{rounds}-idle300', switch_scene=True)
        wait('finished.jsonl', output / 'events.jsonl', 40)
    (output / 'summary.md').write_text(report(output / 'events.jsonl', smoke))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='action', required=True)
    sub.add_parser('stage', help='Stage the diagnostic app without signing or installing')
    run = sub.add_parser('record', help='Run the already installed signed diagnostic app')
    run.add_argument('device')
    run.add_argument('--simulator', action='store_true', help='Use simctl and a disposable simulator instead of CoreDevice')
    verify = sub.add_parser('verify', help='Validate and summarize previously collected JSONL')
    for action in (run, verify):
        action.add_argument('output', type=Path)
        action.add_argument('--smoke', action='store_true', help='Three rounds with short idle intervals; never a long-run pass')
    args = parser.parse_args()
    try:
        if args.action == 'stage':
            print(stage())
        elif args.action == 'record':
            record(args.device, args.output.resolve(), args.smoke, args.simulator)
            print(args.output / 'summary.md')
        else:
            print(report(args.output, args.smoke), end='')
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        parser.exit(1, f'Tab memory diagnostic failed: {error}\n')


if __name__ == '__main__':
    main()
