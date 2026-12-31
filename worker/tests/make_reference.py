# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
"""Writes tests/fixtures/reference.json: invented answers and the results of the worker for them.

The unit tests of the plugin compare the PHP calculation with it. Run it after every change to the formulas:

    python3 worker/tests/make_reference.py
"""

import io
import json
import pathlib
import sys

import numpy as np

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "worker"))

import analyze  # noqa: E402


def make_case(students, questions, missing, seed):
    """Students with groups and options, the last question with partial marks."""
    random = np.random.default_rng(seed)
    ability = random.normal(size=students)
    group = ["A" if i % 3 else "B" for i in range(students)]
    slope = random.uniform(0.5, 1.8, questions)
    location = random.normal(size=questions)
    items = [{"max": float(1 + j % 2), "fractions": [1.0, 0.0, 0.0, 0.0], "single": True} for j in range(questions)]
    items[-1] = {"max": 3.0, "fractions": [], "single": False}
    rows = []
    for i in range(students):
        x, o = [], []
        for j in range(questions):
            harder = 1.5 if j == 2 and group[i] == "B" else 0.0
            chance = 1 / (1 + np.exp(-slope[j] * (ability[i] - location[j] - harder)))
            if random.random() < missing:
                x.append(None)
                o.append(None)
            elif j == questions - 1:
                x.append(round(float(random.binomial(4, chance)) / 4, 5))
                o.append(None)
            else:
                chosen = 0 if random.random() < chance else int(random.integers(1, 4))
                empty = random.random() < 0.03
                x.append(0.0 if empty or chosen else 1.0)
                o.append([] if empty else [chosen])
        rows.append({"g": group[i], "x": x, "o": o})
    return items, rows


def calculate(items, rows):
    lines = [json.dumps({"format": 1, "items": items})] + [json.dumps(row) for row in rows]
    return analyze.analyse(io.BytesIO("\n".join(lines).encode()))


if __name__ == "__main__":
    cases = {}
    for name, arguments in {"complete": (180, 8, 0.0, 7), "sparse": (240, 9, 0.35, 11)}.items():
        items, rows = make_case(*arguments)
        result = calculate(items, rows)
        cases[name] = {"items": items, "rows": rows, "result": {key: result[key] for key in ("summary", "items", "dif")}}
    path = ROOT / "tests" / "fixtures" / "reference.json"
    path.write_text(json.dumps(cases, separators=(",", ":")))
    print(path, path.stat().st_size)
