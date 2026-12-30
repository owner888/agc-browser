#!/usr/bin/env python3
"""Validate one 50-round input or direct navigation trace with background and recovery."""
import argparse
import json
import math
from pathlib import Path
from statistics import median

ROUNDS = 50
RECOVERY = ('idle60', 'idle300', 'resumed')
SIZES = ('physical', 'mallocUsed', 'mallocCapacity', 'php', 'reserved')
COUNTS = ('mallocBlocks', 'glyphs', 'lines', 'layouts', 'primaryFonts', 'nativeFonts', 'runFonts', 'atlasResets', 'gc')


EXTRA = ('defaultUsed', 'defaultBlocks', 'keyboardShows', 'minHeight', 'maxHeight')


def require(ok, why):
    if not ok:
        raise ValueError(why)


def validate(rows, mode='input'):
    require(mode in ('input', 'direct'), 'Unsupported mode')
    phases = [(n, phase) for n in range(ROUNDS + 1) for phase in ('full', 'return')]
    phases.extend((ROUNDS, phase) for phase in RECOVERY)
    require(len(rows) == len(phases) + 1, 'Wrong sample count')
    pid = rows[0]['pid']
    require(type(pid) is int and pid > 0, 'Invalid PID')
    require(rows[-1] == {'pid': pid, 'done': ROUNDS, 'mode': mode}, 'Missing completion marker')
    previous = 0
    frames = 0
    # Historic traces predate these counters. Do not infer a hidden keyboard from missing data.
    extra = tuple(k for k in EXTRA if any(k in row for row in rows[:-1]))
    keyboard = 'keyboardShows' in extra
    if mode == 'direct':
        require(keyboard and rows[-2]['keyboardShows'] == 0, 'Direct control requires zero keyboard shows')
    if any(k in extra for k in EXTRA[2:]):
        require(all(k in extra for k in EXTRA[2:]), 'Incomplete keyboard evidence')
    shows = high = 0
    low = None
    for row, (n, phase) in zip(rows[:-1], phases):
        require(row['pid'] == pid and row['mode'] == mode and 'error' not in row, 'Invalid process or mode')
        require((row['round'], row['phase']) == (n, phase), 'Missing or reordered checkpoint')
        require(row['trips'] == n + (phase != 'full') + (phase == 'resumed'), 'Wrong scene count')
        expected = 12 if phase == 'full' else 1
        require(all(row[k] == expected for k in ('mounted', 'views', 'pages')), 'Unexpected survivors')
        require(math.isfinite(row['time']) and row['time'] > previous, 'Time did not advance')
        previous = row['time']
        require(row['frames'] >= frames + (phase not in RECOVERY), 'Frame count did not advance')
        frames = row['frames']
        for key in SIZES + COUNTS + extra:
            require(type(row.get(key)) is int and row[key] >= 0, f'Invalid {key}')
        if keyboard:
            count, small, large = (row[k] for k in EXTRA[2:])
            require(count >= shows and large >= high and small <= large, 'Invalid keyboard counters')
            if count == shows:
                require((small, large) == (low or 0, high), 'Keyboard range changed without an event')
            if low is not None:
                require(small <= low, 'Lost keyboard frame minimum')
            shows, low, high = count, small if count else None, large
        require(all(row[k] > 0 for k in SIZES), 'Missing memory sample')
        if phase != 'full':
            dirty = row['dirty']
            require(any(k.startswith('Malloc ') for k in dirty), 'Missing allocator regions')
            require(all(type(v) is int and v >= 0 for v in dirty.values()), 'Invalid dirty size')
    for row, seconds in zip(rows[-4:-2], (60, 300)):
        require(seconds - 0.1 <= row['time'] - rows[-5]['time'] <= seconds + 20, 'Wrong idle interval')


def report(rows, mode='input'):
    validate(rows, mode)
    samples = rows[3:-4:2]  # Skip the warm-up pair and each full workspace.
    label = 'native input' if mode == 'input' else 'direct navigation control'
    print(f'# iPad simulator: {label}, background and recovery\n')
    print('One process; 50 measured rounds after warm-up, 561 HTTPS closes and 52 scene returns including recovery.')
    print('Browser task only. Bytes except counts. Dirty VM, allocator and PHP measures overlap; do not sum them.\n')
    print('| Return | First | Last | Delta | Max | Last ten range |')
    print('|---|---:|---:|---:|---:|---:|')
    regions = sorted(set().union(*(r['dirty'] for r in samples)))
    for key in SIZES + COUNTS + tuple(k for k in EXTRA[:2] if k in samples[0]) + tuple(regions):
        values = [r['dirty'].get(key, 0) if key in regions else r[key] for r in samples]
        last = values[-10:]
        label = 'Dirty: ' + key if key in regions else key
        print(f'| {label} | {values[0]} | {values[-1]} | {values[-1]-values[0]:+} | {max(values)} | {max(last)-min(last)} |')
    print('\nAn absent region contributes zero reported dirty bytes. Max covers return checkpoints, not peak usage between samples.')
    if 'keyboardShows' in rows[-2]:
        last = rows[-2]
        print(f"\nKeyboard did-show notifications (including warm-up): {last['keyboardShows']}.")
        if last['keyboardShows']:
            print(f"Reported end-frame heights: {last['minHeight']}–{last['maxHeight']} pt.")
        print('Events are not keystrokes. Default zone counters overlap all-zone totals.')
    else:
        print('\nKeyboard frame telemetry not recorded.')
    print('\n| Rounds | Median physical | Median malloc used | Median PHP |')
    print('|---|---:|---:|---:|')
    for start in range(0, ROUNDS, 5):
        group = samples[start:start + 5]
        cells = [str(median(r[k] for r in group)) for k in ('physical', 'mallocUsed', 'php')]
        print(f'| {start+1}–{start+5} | ' + ' | '.join(cells) + ' |')
    print('\n| Phase | Seconds from last return | Physical | Malloc used | PHP |')
    print('|---|---:|---:|---:|---:|')
    for row in rows[-5:-1]:
        elapsed = row['time'] - samples[-1]['time']
        print(f"| {row['phase']} | {elapsed:.2f} | {row['physical']} | {row['mallocUsed']} | {row['php']} |")


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('trace', type=Path)
    parser.add_argument('--direct', action='store_true', help='Only accept direct control runs with no keyboard shows')
    args = parser.parse_args()
    try:
        with args.trace.open() as f:
            report([json.loads(line) for line in f], 'direct' if args.direct else 'input')
    except (ValueError, TypeError, KeyError, OSError, AttributeError) as exc:
        parser.error(str(exc))
