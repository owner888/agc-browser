"""Check the complete two-arm input memory evidence protocol."""
import json
from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest
from unittest.mock import patch

probe = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/ipad-input-memory.py'))


def fixture(mode):
    rows = []
    pid = 123 if mode == 'held' else 456
    for phase, step, seconds in [('warmup', 0, 1), ('baseline', 0, 31), ('round', 1, 36),
                                 ('round', 2, 41), ('idle30', 2, 71), ('idle60', 2, 101)]:
        shown = mode == 'held' and phase == 'round' and step == 1
        sessions = 1 if not step else (step + 1 if mode == 'churn' else 2)
        rows.append(dict(pid=pid, mode=mode, timeNs=seconds * 10**9, phase=phase, step=step,
                         visible=shown, keyboardHeight=400 if shown else 0, presentations=sessions,
                         dismissals=sessions - shown, showNotifications=sessions * 2,
                         physical=1000 + seconds, mallocUsed=100 + seconds))
    rows.append(dict(pid=pid, mode=mode, timeNs=102 * 10**9, done=2))
    return rows


class InputMemoryTest(unittest.TestCase):
    def test_complete_pair(self):
        with tempfile.TemporaryDirectory() as new:
            folder = Path(new)
            for mode in ('held', 'churn'):
                (folder / f'{mode}.jsonl').write_text('\n'.join(map(json.dumps, fixture(mode))))
            output = probe['report'](folder, 2)
            self.assertIn('| held | returned | 1041 | +10 | 141 |', output)
            self.assertIn('| churn | idle60 | 1101 | +70 | 201 |', output)
            rows = [dict(row, pid=123) for row in fixture('churn')]
            (folder / 'churn.jsonl').write_text('\n'.join(map(json.dumps, rows)))
            with self.assertRaisesRegex(ValueError, 'different processes'):
                probe['report'](folder, 2)

    def test_host_advances_without_waiting_for_console_eof(self):
        with tempfile.TemporaryDirectory() as new:
            folder = Path(new) / 'capture'
            launches = []
            transfers = {}

            def run(cmd, **kwargs):
                if cmd[3:5] == ['process', 'launch']:
                    self.assertNotIn('--console', cmd)
                    self.assertIn('--terminate-existing', cmd)
                    env = json.loads(cmd[cmd.index('--environment-variables') + 1])
                    launches.append(env)
                    return subprocess.CompletedProcess(cmd, 0)
                self.assertEqual(cmd[2:5], ['device', 'copy', 'from'])
                env = launches[-1]
                run_id = env['AGC_INPUT_MEMORY_ID']
                self.assertEqual(cmd[cmd.index('--source') + 1], f'tmp/agc-input-{run_id}/input-memory.jsonl')
                target = cmd[cmd.index('--destination') + 1]
                self.assertFalse(target.exists())
                transfers[run_id] = transfers.get(run_id, 0) + 1
                if transfers[run_id] == 1:
                    target.write_text('failed copy')
                    return subprocess.CompletedProcess(cmd, 1)
                target.write_text('\n'.join(map(json.dumps, fixture(env['AGC_INPUT_MEMORY_MODE']))))
                return subprocess.CompletedProcess(cmd, 0)

            with patch.object(probe['subprocess'], 'run', side_effect=run), patch.object(probe['time'], 'sleep') as sleep:
                probe['record']('test-device', folder, 2, False)
            self.assertGreater(sleep.call_args_list[0].args[0], 98)
            self.assertEqual([env['AGC_INPUT_MEMORY_MODE'] for env in launches], ['held', 'churn'])
            self.assertEqual(list(transfers.values()), [2, 2])
            self.assertTrue((folder / 'summary.md').is_file())

    def test_reject_incomplete_or_mixed_evidence(self):
        with tempfile.TemporaryDirectory() as new:
            path = Path(new) / 'input.jsonl'
            for index, patch in [(0, {'physical': 0}), (2, {'pid': 123}), (2, {'visible': True}),
                                 (3, {'presentations': 2}), (3, {'showNotifications': 0}),
                                 (4, {'timeNs': 45 * 10**9}), (-1, {'done': 1})]:
                rows = fixture('churn')
                rows[index].update(patch)
                path.write_text('\n'.join(map(json.dumps, rows)))
                with self.subTest(patch=patch), self.assertRaises(ValueError):
                    probe['validate'](path, 'churn', 2)
            path.write_text('\n'.join(map(json.dumps, fixture('held')[:-1])))
            with self.assertRaises(ValueError):
                probe['validate'](path, 'held', 2)


if __name__ == '__main__':
    unittest.main()
