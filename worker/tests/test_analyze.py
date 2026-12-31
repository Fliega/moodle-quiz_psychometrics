# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
"""Tests of the statistics worker: python3 -m unittest discover -s worker/tests"""

import gzip
import io
import json
import os
import pathlib
import subprocess
import sys
import tempfile
import unittest

import numpy as np

WORKER = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(WORKER))
sys.path.insert(0, str(WORKER / "tests"))

import analyze  # noqa: E402
from make_reference import calculate, make_case  # noqa: E402


def binary(scores):
    """Rows of the request for a matrix of marks."""
    return [{"g": None, "x": [None if np.isnan(v) else float(v) for v in row], "o": [None] * len(row)} for row in scores]


class ClassicalTest(unittest.TestCase):
    def test_textbook_values(self):
        """Alpha and discrimination against their definitions, written in another way."""
        random = np.random.default_rng(3)
        ability = random.normal(size=300)
        scores = (random.random((300, 12)) < 1 / (1 + np.exp(-(ability[:, None] - np.linspace(-1, 1, 12))))).astype(float)
        result = calculate([{"max": 1.0, "fractions": [], "single": False}] * 12, binary(scores))
        total = scores.sum(axis=1)
        alpha = 12 / 11 * (1 - scores.var(axis=0).sum() / total.var())
        self.assertAlmostEqual(result["summary"]["alpha"], alpha, places=2)
        for j in range(12):
            expected = np.corrcoef(scores[:, j], total - scores[:, j])[0, 1]
            self.assertAlmostEqual(result["items"][j]["pbis"], expected, places=6)

    def test_too_few_students(self):
        result = calculate([{"max": 1.0, "fractions": [], "single": False}] * 2, binary(np.zeros((4, 2))))
        self.assertIsNone(result["summary"]["alpha"])
        self.assertEqual(result["items"], [])


class ModelTest(unittest.TestCase):
    def test_recovers_parameters(self):
        random = np.random.default_rng(5)
        ability = random.normal(size=2000)
        slope, location = random.uniform(0.7, 2.0, 25), random.uniform(-1.5, 1.5, 25)
        scores = (random.random((2000, 25)) < 1 / (1 + np.exp(-slope * (ability[:, None] - location)))).astype(float)
        scores[random.random(scores.shape) < 0.4] = np.nan
        result = calculate([{"max": 1.0, "fractions": [], "single": False}] * 25, binary(scores))["irt"]
        self.assertTrue(result["converged"])
        found_a = [item["a"] for item in result["items"]]
        found_b = [item["b"][0] for item in result["items"]]
        self.assertGreater(np.corrcoef(found_b, location)[0, 1], 0.98)
        self.assertGreater(np.corrcoef(found_a, slope)[0, 1], 0.85)
        self.assertLess(np.abs(np.array(found_b) - location).mean(), 0.15)

    def test_small_group_has_no_model(self):
        items, rows = make_case(60, 6, 0.0, 1)
        self.assertIsNone(calculate(items, rows)["irt"])


class FairnessTest(unittest.TestCase):
    def test_finds_the_planted_difference(self):
        items, rows = make_case(1500, 12, 0.0, 2)
        tests = calculate(items, rows)["dif"]["items"]
        self.assertEqual(tests["2"][0]["class"], "C")
        self.assertLess(tests["2"][0]["delta"], 0)
        self.assertLess(tests["2"][0]["logistic"], 0.01)
        others = [entry[0]["class"] for j, entry in tests.items() if j != "2"]
        self.assertNotIn("C", others)


class InputTest(unittest.TestCase):
    def test_damaged_requests(self):
        for text in (b"", b"{}", b"nonsense", b'{"format": 2, "items": []}', b'{"format": 1, "items": [{"max": 1}]}\n{"x": [1, 2], "o": [null]}'):
            with self.assertRaises(analyze.BadRequest):
                analyze.read_request(io.BytesIO(text))

    def test_command_line(self):
        items, rows = make_case(40, 5, 0.1, 4)
        with tempfile.TemporaryDirectory() as folder:
            source, target = os.path.join(folder, "in.gz"), os.path.join(folder, "out.json")
            with gzip.open(source, "wt") as handle:
                handle.write("\n".join([json.dumps({"format": 1, "items": items})] + [json.dumps(row) for row in rows]))
            subprocess.run([sys.executable, str(WORKER / "analyze.py"), source, target], check=True)
            with open(target, encoding="utf-8") as handle:
                self.assertEqual(json.load(handle)["summary"]["n"], 40)


if __name__ == "__main__":
    unittest.main()
