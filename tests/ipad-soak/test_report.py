"""Fail closed on incomplete, spliced or misordered simulator evidence."""
import contextlib
import io
from pathlib import Path
import runpy
import unittest

report = runpy.run_path(str(Path(__file__).resolve().parents[2] / 'scripts/report-ipad-soak.py'))


def fixture():
    rows = []
    for n in range(51):
        for phase, count in [('full', 12), ('return', 1)]:
            row = dict.fromkeys(report['SIZES'] + report['COUNTS'], 1)
            row.update(pid=123, mode='input', round=n, phase=phase, trips=n + (phase == 'return'),
                       mounted=count, views=count, pages=count, physical=n if n and count == 1 else 999,
                       dirty={'Malloc Nano': 100}, frames=len(rows) + 1, time=len(rows) + 1)
            rows.append(row)
    last = rows[-1]
    for phase, seconds in [('idle60', 60), ('idle300', 300), ('resumed', 305)]:
        rows.append(dict(last, phase=phase, time=last['time'] + seconds, trips=52 if phase == 'resumed' else 51))
    return rows + [dict(pid=123, done=50, mode='input')]


class TestSoak(unittest.TestCase):
    def test_return_interval(self):
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            report['report'](fixture())
        self.assertIn('| physical | 1 | 50 | +49 | 50 | 9 |', output.getvalue())
        self.assertIn('| 46–50 | 48 |', output.getvalue())

    def test_optional_keyboard_counters(self):
        rows = fixture()
        for row in rows[:-1]:
            row.update(keyboardShows=11 * (row['round'] + 1), minHeight=367, maxHeight=403,
                       defaultUsed=2048, defaultBlocks=16)
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            report['report'](rows)
        self.assertIn('367–403 pt', output.getvalue())
        self.assertIn('including warm-up): 561.', output.getvalue())
        for patch in [dict(minHeight=369), dict(maxHeight=401), dict(keyboardShows=0), dict(defaultBlocks=-1)]:
            broken = rows.copy()
            broken[6] = dict(rows[6], **patch)
            with self.subTest(patch=patch), self.assertRaises(ValueError):
                report['validate'](broken)
        del rows[1]['keyboardShows']
        with self.assertRaises(ValueError):
            report['validate'](rows)

    def test_direct_control_requires_separate_mode_and_zero_shows(self):
        rows = fixture()
        for row in rows:
            row['mode'] = 'direct'
        with self.assertRaises(ValueError):
            report['validate'](rows, 'direct')
        for row in rows[:-1]:
            row.update(keyboardShows=0, minHeight=0, maxHeight=0)
        report['validate'](rows, 'direct')
        with self.assertRaises(ValueError):
            report['validate'](rows)
        rows[-2].update(keyboardShows=1, minHeight=300, maxHeight=300)
        with self.assertRaises(ValueError):
            report['validate'](rows, 'direct')

    def test_reject_incomplete_or_mixed(self):
        with self.assertRaises(ValueError):
            report['validate'](fixture()[:-1])
        for index, patch in [(5, dict(pid=9)), (1, dict(mode='direct')), (3, dict(frames=1)),
                             (4, dict(round=8)), (5, dict(trips=2)), (1, dict(dirty={})),
                             (1, dict(pages=2)), (-3, dict(time=200)), (-1, dict(done=25))]:
            rows = fixture()
            rows[index].update(patch)
            with self.subTest(patch=patch), self.assertRaises(ValueError):
                report['validate'](rows)


if __name__ == '__main__':
    unittest.main()
