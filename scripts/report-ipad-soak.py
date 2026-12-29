#!/usr/bin/env python3
"""Validate and summarize one complete 50-round input/background/recovery trace."""
import argparse
import json
import math
from pathlib import Path
from statistics import median

ROUNDS = 50
RECOVERY = ('idle60', 'idle300', 'resumed')
SIZES = ('physical', 'mallocUsed', 'mallocCapacity', 'php', 'reserved')
COUNTS = ('mallocBlocks', 'glyphs', 'lines', 'layouts', 'primaryFonts', 'nativeFonts', 'runFonts', 'atlasResets', 'gc')


def require(ok, why):
    if not ok:
        raise ValueError(why)


def validate(rows):
    phases = [(n, phase) for n in range(ROUNDS + 1) for phase in ('full', 'return')]
    phases.extend((ROUNDS, phase) for phase in RECOVERY)
    require(len(rows) == len(phases) + 1, 'Wrong sample count')
    pid = rows[0]['pid']
    require(type(pid) is int and pid > 0, 'Invalid PID')
    require(rows[-1] == {'pid': pid, 'done': ROUNDS, 'mode': 'input'}, 'Missing completion marker')
    previous = 0
    frames = 0
    for row, (n, phase) in zip(rows[:-1], phases):
        require(row['pid'] == pid and row['mode'] == 'input' and 'error' not in row, 'Invalid process or mode')
        require((row['round'], row['phase']) == (n, phase), 'Missing or reordered checkpoint')
        require(row['trips'] == n + (phase != 'full') + (phase == 'resumed'), 'Wrong scene count')
        expected = 12 if phase == 'full' else 1
        require(all(row[k] == expected for k in ('mounted', 'views', 'pages')), 'Unexpected survivors')
        require(math.isfinite(row['time']) and row['time'] > previous, 'Time did not advance')
        previous = row['time']
        require(row['frames'] >= frames + (phase not in RECOVERY), 'Frame count did not advance')
        frames = row['frames']
        for key in SIZES + COUNTS:
            require(type(row[key]) is int and row[key] >= 0, f'Invalid {key}')
        require(all(row[k] > 0 for k in SIZES), 'Missing memory sample')
        if phase != 'full':
            dirty = row['dirty']
            require(any(k.startswith('Malloc ') for k in dirty), 'Missing allocator regions')
            require(all(type(v) is int and v >= 0 for v in dirty.values()), 'Invalid dirty size')
    for row, seconds in zip(rows[-4:-2], (60, 300)):
        require(seconds - 0.1 <= row['time'] - rows[-5]['time'] <= seconds + 20, 'Wrong idle interval')


def report(rows):
    validate(rows)
    samples = rows[3:-4:2]  # Skip the warm-up pair and each full workspace.
    print('# iPad simulator: native input, background and recovery\n')
    print('One process; 50 measured rounds after warm-up, 561 HTTPS closes and 52 scene returns including recovery.')
    print('Browser task only. Bytes except counts. Dirty VM, allocator and PHP measures overlap; do not sum them.\n')
    print('| Return | First | Last | Delta | Max | Last ten range |')
    print('|---|---:|---:|---:|---:|---:|')
    regions = sorted(set().union(*(r['dirty'] for r in samples)))
    for key in SIZES + COUNTS + tuple(regions):
        values = [r['dirty'].get(key, 0) if key in regions else r[key] for r in samples]
        last = values[-10:]
        label = 'Dirty: ' + key if key in regions else key
        print(f'| {label} | {values[0]} | {values[-1]} | {values[-1]-values[0]:+} | {max(values)} | {max(last)-min(last)} |')
    print('\nAn absent region contributes zero reported dirty bytes. Max covers return checkpoints, not peak usage between samples.')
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
    try:
        with parser.parse_args().trace.open() as f:
            report([json.loads(line) for line in f])
    except (ValueError, TypeError, KeyError, OSError, AttributeError) as exc:
        parser.error(str(exc))
