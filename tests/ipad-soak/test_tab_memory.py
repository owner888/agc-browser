"""Check strict tab-soak evidence and the CoreDevice scene handshake."""
import json
from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest
from unittest.mock import patch

probe = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/ipad-tab-memory.py'))


def sample(smoke):
    rounds = 3 if smoke else 25
    rows = []
    for i in range(rounds + 1):
        for phase, trips, count, second in [('full', i, 12, i * 60 + 8), ('return', i + 1, 1, i * 60 + 18)]:
            rows.append(dict(pid=333, smoke=smoke, timeNs=second * 10**9, phase=phase, round=i, trips=trips,
                             mounted=count, views=count, pages=count, physical=10_000_000 + i,
                             mallocUsed=5_000_000, frames=len(rows) + 1, keyboardShows=0))
    end = rows[-1]
    short, long = (3, 8) if smoke else (60, 300)
    for phase, seconds, trips in [('idleStart', 1, rounds + 1), ('idle60', short + 1, rounds + 1),
                                 ('idle300', long + 1, rounds + 1), ('resumed', long + 6, rounds + 2)]:
        rows.append(dict(end, phase=phase, timeNs=end['timeNs'] + seconds * 10**9, trips=trips))
    rows.append(dict(pid=333, smoke=smoke, done=rounds, timeNs=rows[-1]['timeNs'] + 10**9))
    return rows


def save(path, rows):
    path.write_text('\n'.join(map(json.dumps, rows)))


class TabMemoryTest(unittest.TestCase):
    def test_long_report_does_not_admit_smoke(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / 'events.jsonl'
            save(path, sample(False))
            self.assertIn('286 closes, 27 verified scene returns', probe['report'](path, False))
            save(path, sample(True))
            self.assertIn('Setup smoke only', probe['report'](path, True))
            with self.assertRaises(ValueError):
                probe['validate'](path, False)

    def test_reject_unverified_workload_or_recovery(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / 'events.jsonl'
            for index, change in [(0, {'views': 11}), (1, {'trips': 0}), (2, {'pid': 444}),
                                  (2, {'keyboardShows': 1}), (3, {'timeNs': 70 * 10**9}),
                                  (4, {'frames': 2}), (-3, {'timeNs': 1680 * 10**9}), (-1, {'done': 24})]:
                rows = sample(False)
                rows[index].update(change)
                save(path, rows)
                with self.subTest(change=change), self.assertRaises(ValueError):
                    probe['validate'](path, False)

    def test_idle_start_is_not_a_completed_smoke(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / 'events.jsonl'
            rows = sample(True)
            past_idle_start = next(i for i, row in enumerate(rows) if row.get('phase') == 'idleStart') + 1
            save(path, rows[:past_idle_start])
            with self.assertRaisesRegex(ValueError, 'Incomplete tab soak'):
                probe['validate'](path, True)

    def test_coredevice_switch_and_ack_never_relaunch_browser(self):
        with tempfile.TemporaryDirectory() as temp:
            output = Path(temp) / 'evidence'
            calls = []
            prefix = ''

            def run(cmd, **_):
                nonlocal prefix
                self.assertNotIn('--console', cmd)
                if cmd[3:5] == ['process', 'launch']:
                    initial = '--terminate-existing' in cmd
                    if initial:
                        env = json.loads(cmd[cmd.index('--environment-variables') + 1])
                        prefix = 'tmp/' + env['AGC_SOAK_ID'] + '/'
                    calls.append(('launch', cmd[-1], initial))
                else:
                    self.assertEqual(cmd[3], 'copy')
                    source, dest = cmd[cmd.index('--source') + 1], cmd[cmd.index('--destination') + 1]
                    if cmd[4] == 'from':
                        self.assertTrue(source.startswith(prefix))
                        key = source.removeprefix(prefix)
                        calls.append(('fetch', key))
                        if key == 'finished.jsonl':
                            save(dest, sample(True))
                        else:
                            dest.write_text('ready\n')
                    else:
                        self.assertEqual(dest, prefix + source.name)
                        self.assertEqual(source.read_text(), 'resume\n')
                        calls.append(('ack', source.name))
                return subprocess.CompletedProcess(cmd, 0)

            with patch.object(probe['subprocess'], 'run', side_effect=run), patch.object(probe['time'], 'sleep', side_effect=lambda seconds: calls.append(('sleep', seconds))):
                probe['record']('fixture-device', output, True, False)
            bundle = probe['BUNDLE']
            self.assertEqual(calls.pop(0), ('launch', bundle, True))
            for key in ('0-full', '1-full', '2-full', '3-full', '3-idle300'):
                if key == '3-idle300':
                    self.assertEqual(calls[:3], [('fetch', 'ready-3-return'), ('ack', '3-return'), ('sleep', 9)])
                    del calls[:3]
                self.assertEqual(calls[:5], [('fetch', 'ready-' + key), ('launch', 'com.apple.Preferences', False),
                                             ('sleep', 2), ('launch', bundle, False), ('ack', key)])
                del calls[:5]
            self.assertEqual(calls, [('fetch', 'finished.jsonl')])


if __name__ == '__main__':
    unittest.main()
