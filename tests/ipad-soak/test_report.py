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
