#!/usr/bin/env python3
"""Stage an isolated iPad input memory build, or run it on a paired iPad."""
import argparse
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import time

ROOT = Path(__file__).resolve().parents[1]
FIXTURE = ROOT / 'tests/ipad-soak'
BUNDLE = json.loads((ROOT / 'myphp.json').read_text())['identifier']
MODES = ('held', 'churn')


def stage():
    project = Path(subprocess.check_output(['sh', ROOT / 'scripts/stage-ipad.sh'], text=True).strip())
    try:
        entry = project / 'app.php'
        text = entry.read_text()
        for before, after in (
            ("require __DIR__ . '/WebKitPreview.php';", """require __DIR__ . '/WebKitPreview.php';

$run = getenv('AGC_INPUT_MEMORY_ID');
if (!is_string($run) || preg_match('/\\A[a-f0-9]{24}\\z/', $run) !== 1) {
    throw new RuntimeException('Launch this isolated build with the input memory driver.');
}"""),
            ('$root = App::path(MyPHP\\PathName::UserData);',
             "$root = sys_get_temp_dir() . '/agc-input-' . getenv('AGC_INPUT_MEMORY_ID');"),
            ("            $state->startWebKitWorkspace();\n            if ($ticket === '' && !$state->tabs->items && !$state->showError && $state->allowsWebNavigation()) {\n                $state->startLikeArc();\n            }",
             """            $state->startWebKitWorkspace();
            App::after(1, static fn() => (require __DIR__ . '/InputMemory.php')($state, $root));"""),
        ):
            if text.count(before) != 1:
                raise ValueError('iPad startup changed; review input memory staging')
            text = text.replace(before, after)
        entry.write_text(text)
        shutil.copyfile(FIXTURE / 'InputMemory.php', project / 'InputMemory.php')
        native = project / 'ios/native'
        native.mkdir()
        for source in ('native/Input.m', 'native/Metrics.m', 'native/Scene.m', 'KeyboardPresentation.m'):
            source = FIXTURE / source
            (native / source.name).write_text('#define AGC_INPUT_MEMORY_FIXTURE 1\n' + source.read_text())
    except BaseException:
        shutil.rmtree(project)
        raise
    return project


def validate(path, mode, rounds):
    rows = [json.loads(line) for line in path.read_text().splitlines()]
    if any('error' in row for row in rows):
        raise ValueError(f'{mode}: {next(row["error"] for row in rows if "error" in row)}')
    schedule = [('warmup', 0), ('baseline', 0), *(('round', i) for i in range(1, rounds + 1)),
                ('idle30', rounds), ('idle60', rounds)]
    if len(rows) != len(schedule) + 1 or rows[-1].get('done') != rounds:
        raise ValueError(f'{mode}: incomplete run')
    previous = 0
    pid = rows[0].get('pid')
    if type(pid) is not int or pid <= 0:
        raise ValueError(f'{mode}: invalid process')
    for row in rows:
        if row.get('mode') != mode or row.get('pid') != pid or type(row.get('timeNs')) is not int or row['timeNs'] <= previous:
            raise ValueError(f'{mode}: mixed process, mode or timestamps')
        previous = row['timeNs']
    for row, (phase, step) in zip(rows, schedule):
        n = 1 if step == 0 else (step + 1 if mode == 'churn' else 2)
        shown = mode == 'held' and phase == 'round' and step < rounds
        expected = (phase, step, n, n - int(shown), shown)
        if tuple(row.get(k) for k in ('phase', 'step', 'presentations', 'dismissals', 'visible')) != expected:
            raise ValueError(f'{mode}: unexpected checkpoint or presentation count at {phase} {step}')
        if any(type(row.get(k)) is not int or row[k] <= 0 for k in ('physical', 'mallocUsed', 'showNotifications')):
            raise ValueError(f'{mode}: missing memory or keyboard telemetry')
        if (row.get('keyboardHeight', 0) >= 100) != shown or row['showNotifications'] < n:
            raise ValueError(f'{mode}: keyboard frame or notification evidence missing')
    origin = rows[1]['timeNs']
    for row, offset in zip(rows[1:-1], [0, *(5 * i for i in range(1, rounds + 1)), 5 * rounds + 30, 5 * rounds + 60]):
        if abs((row['timeNs'] - origin) / 1e9 - offset) > 0.75:
            raise ValueError(f'{mode}: checkpoint cadence mismatch')
    if not 29.9 <= (origin - rows[0]['timeNs']) / 1e9 <= 30.75:
        raise ValueError(f'{mode}: missing baseline idle period')
    return rows[1], rows[-4], rows[-3], rows[-2]


def report(output, rounds):
    checkpoints = {mode: validate(output / f'{mode}.jsonl', mode, rounds) for mode in MODES}
    if len({rows[0]['pid'] for rows in checkpoints.values()}) != len(MODES):
        raise ValueError('The two arms must use different processes')
    lines = ['# iPad input memory probe', '', f'{rounds} completed synthetic edits per arm (+ one warm-up).',
             'Matched closed-keyboard checkpoints. Browser task only; memory values in bytes.', '',
             '| Mode | Checkpoint | Physical footprint | Change from baseline | Malloc used |',
             '|---|---|---:|---:|---:|']
    for mode, rows in checkpoints.items():
        for name, row in zip(('baseline', 'returned', 'idle30', 'idle60'), rows):
            physical = row['physical']
            lines.append(f"| {mode} | {name} | {physical} | {physical - rows[0]['physical']:+} | {row['mallocUsed']} |")
    lines.extend(['', 'This probe drives the app responder, not a human touch or an IME provider.'])
    return '\n'.join(lines) + '\n'


def collect(device, run_id, target, not_before, deadline, log):
    # Do not poll CoreDevice while the app is taking memory measurements.
    time.sleep(max(0, not_before - time.monotonic()))
    while True:
        try:
            result = subprocess.run(['xcrun', 'devicectl', 'device', 'copy', 'from', '--device', device,
                                     '--domain-type', 'appDataContainer', '--domain-identifier', BUNDLE,
                                     '--source', f'tmp/agc-input-{run_id}/input-memory.jsonl',
                                     '--destination', target, '--timeout', '8'],
                                    stdout=log, stderr=subprocess.STDOUT, timeout=12)
            if result.returncode == 0:
                return
        except subprocess.TimeoutExpired:
            pass
        # Each run publishes the final pathname atomically; a failed transfer may leave a local partial copy.
        target.unlink(missing_ok=True)
        if time.monotonic() >= deadline:
            raise TimeoutError(f'{target.stem}: completed evidence was not available; see the run log')
        time.sleep(2)


def record(device, output, rounds, trace):
    output.mkdir(mode=0o700)
    limit = 125 + 5 * rounds
    for mode in MODES:
        run_id = secrets.token_hex(12)
        env = {'AGC_INPUT_MEMORY_ID': run_id, 'AGC_INPUT_MEMORY_MODE': mode, 'AGC_INPUT_MEMORY_ROUNDS': str(rounds)}
        if trace:
            command = ['xcrun', 'xctrace', 'record', '--template', 'Allocations', '--device', device,
                       '--time-limit', f'{limit}s', '--output', str(output / f'{mode}.trace')]
            for key, value in env.items():
                command.extend(['--env', f'{key}={value}'])
            command.extend(['--launch', '--', BUNDLE])
        else:
            command = ['xcrun', 'devicectl', 'device', 'process', 'launch', '--device', device, '--terminate-existing',
                       '--environment-variables', json.dumps(env), BUNDLE]
        target = output / f'{mode}.jsonl'
        with (output / f'{mode}.log').open('x') as log:
            start = time.monotonic()
            subprocess.run(command, stdout=log, stderr=subprocess.STDOUT, check=True, timeout=limit + 45 if trace else 30)
            collect(device, run_id, target, start + 90 + 5 * rounds, start + limit, log)
        validate(target, mode, rounds)
    (output / 'summary.md').write_text(report(output, rounds))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    action = parser.add_subparsers(dest='action', required=True)
    action.add_parser('stage', help='Stage the fixture; does not sign, install or launch')
    run = action.add_parser('record', help='Run the installed diagnostic build on a paired iPad')
    run.add_argument('device')
    run.add_argument('--trace', action='store_true', help='Also record Instruments Allocations from launch')
    verify = action.add_parser('verify', help='Validate and summarize previously collected evidence')
    for sub in (run, verify):
        sub.add_argument('output', type=Path)
        sub.add_argument('--rounds', type=int, choices=range(1, 31), default=30, metavar='1–30')
    args = parser.parse_args()
    try:
        if args.action == 'stage':
            print(stage())
        elif args.action == 'record':
            record(args.device, args.output.resolve(), args.rounds, args.trace)
            print(args.output / 'summary.md')
        else:
            print(report(args.output, args.rounds), end='')
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        parser.exit(1, f'Input memory probe failed: {error}\n')


if __name__ == '__main__':
    main()
