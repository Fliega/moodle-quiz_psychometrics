"""Statistics worker of the Moodle quiz report "Psychometrics".

Reads a gzip file with one JSON document per line. The first line describes the questions, every other line holds one student:

    {"format": 1, "items": [{"max": 1.0, "fractions": [1.0, 0.0, 0.0], "single": true}, ...]}
    {"g": "Group A", "x": [1.0, null, 0.5], "o": [[0], null, []]}

x is the share of the marks for each question, null when the student did not get it. o holds the numbers of the chosen options.

The result has the structure of ctt_calculator::run() in the plugin, plus the item response model. Run it by hand with

    python3 analyze.py request.ndjson.gz result.json

Copyright 2026 Fliega (http://fliega.com), GNU GPL v3 or later.
"""

import gzip
import json
import math
import sys

import numpy as np
from scipy import stats

VERSION = "1.0.0"

MIN_STUDENTS = 10
MIN_OPTIONS = 20
MIN_GROUP = 50
MIN_2PL = 100
MIN_NRM = 150
MIN_GRM = 200
EXTREME = 0.27
STRATA = 10
MAX_GROUPS = 5
MAX_CATEGORIES = 5
MAX_LINE = 50_000_000

# Abilities at which curves are returned, and the grid for the integration over the ability of the students.
THETA = np.round(np.linspace(-4, 4, 41), 2)
NODES = np.linspace(-6, 6, 61)


class BadRequest(ValueError):
    """The input does not have the expected form."""


def read_request(stream):
    """Reads the lines into a header and arrays. Memory grows with the number of answers, 8 bytes each."""
    lines = iter(lambda: stream.readline(MAX_LINE), b"")
    try:
        header = json.loads(next(lines))
        items = header["items"]
        if header.get("format") != 1 or not isinstance(items, list):
            raise BadRequest("unknown format")
        k = len(items)
        rows, groups, chosen = [], [], []
        for line in lines:
            row = json.loads(line)
            if len(row["x"]) != k or len(row["o"]) != k:
                raise BadRequest("wrong number of answers in a row")
            rows.append(np.array([np.nan if x is None else float(x) for x in row["x"]], dtype=np.float64))
            groups.append(None if row.get("g") is None else str(row["g"]))
            chosen.append(row["o"])
    except (StopIteration, KeyError, TypeError, json.JSONDecodeError) as error:
        raise BadRequest(f"unreadable request: {type(error).__name__}") from error
    scores = np.vstack(rows) if rows else np.empty((0, k))
    if np.isinf(scores).any():
        raise BadRequest("infinite marks")
    return items, scores, groups, chosen


def option_matrices(items, chosen):
    """One matrix of 0 and 1 (students by options) for each question with options."""
    result = {}
    for j, item in enumerate(items):
        count = len(item.get("fractions") or [])
        if not count:
            continue
        matrix = np.zeros((len(chosen), count), dtype=np.float64)
        for i, row in enumerate(chosen):
            for number in row[j] or ():
                if 0 <= number < count:
                    matrix[i, number] = 1
        result[j] = matrix
    return result


def correlation(x, y):
    """Correlation, None when one side does not vary."""
    if len(x) < 3:
        return None
    dx, dy = x - x.mean(), y - y.mean()
    vx, vy = (dx * dx).sum(), (dy * dy).sum()
    if vx < 1e-9 or vy < 1e-9:
        return None
    return float(np.clip((dx * dy).sum() / math.sqrt(vx * vy), -1, 1))


def alpha_from_sums(squares, cells, products, pairs, length):
    """Cronbach's alpha from the average variance and covariance, valid when students got different questions."""
    if length < 2 or pairs < 1 or squares < 1e-9:
        return None
    variance, covariance = squares / cells, products / pairs
    total = variance + (length - 1) * covariance
    return float(length * covariance / total) if total > 1e-12 else None


def omega(z, seen):
    """McDonald's omega of a model with one factor, by iterated principal axes."""
    k = z.shape[1]
    if k < 3:
        return None
    pairs = seen.T.astype(np.float64) @ seen
    if pairs.min() < MIN_STUDENTS:
        return None
    covariance = (z.T @ z) / (pairs - 1)
    used = np.diag(covariance) > 1e-9
    covariance = covariance[np.ix_(used, used)]
    if len(covariance) < 3:
        return None
    sd = np.sqrt(np.diag(covariance))
    r = covariance / np.outer(sd, sd)
    loading = np.full(len(r), 0.5)
    for _ in range(200):
        communality = loading ** 2 if _ else np.full(len(r), 0.25)
        step = r @ loading + (communality - np.diag(r)) * loading
        eigen = (step @ loading) / (loading @ loading)
        length = step @ step
        if eigen <= 0 or length < 1e-12:
            return None
        new = np.clip(step * math.sqrt(eigen / length), -0.999, 0.999)
        change = np.abs(new - loading).max()
        loading = new
        if change < 1e-6:
            break
    # Like alpha, this describes a quiz of the length a student really had, not of the whole pool.
    share = float(seen.mean())
    common = ((loading * sd).sum() * share) ** 2
    unique = ((1 - loading ** 2) * sd ** 2).sum() * share
    return float(common / (common + unique))


def classical(items, scores, options):
    """Classical test theory. Follows ctt_calculator.php step by step, see there for the formulas."""
    n, k = scores.shape
    weight = np.array([float(item["max"]) for item in items])
    seen = ~np.isnan(scores)
    x = np.where(seen, scores, 0.0)
    earned = x @ weight
    possible = seen @ weight
    percent = np.where(possible > 0, earned / np.where(possible > 0, possible, 1) * 100, 0.0)
    summary = {"n": n, "k": k, "alpha": None, "omega": None, "sem": None, "mean": None, "sd": None,
               "histogram": [0] * 101, "length": None}
    if n < MIN_STUDENTS or not k:
        return summary, [], percent

    bins = np.clip(np.floor(percent + 1e-9), 0, 100).astype(int)
    summary["histogram"] = np.bincount(bins, minlength=101).tolist()
    summary["mean"] = float(percent.mean())
    summary["sd"] = float(percent.std(ddof=1))
    counts = seen.sum(axis=0)
    summary["length"] = float(counts.sum() / n)

    means = x.sum(axis=0) / np.maximum(counts, 1)
    z = np.where(seen, (scores - means) * weight, 0.0)
    total = z.sum(axis=1)
    size = seen.sum(axis=1)
    squares = float((z * z).sum())
    products = float((total ** 2).sum() - squares)
    cells, pairs = int(size.sum()), int((size * (size - 1)).sum())
    summary["alpha"] = alpha_from_sums(squares, cells, products, pairs, summary["length"])
    if summary["alpha"] is not None:
        summary["sem"] = summary["sd"] * math.sqrt(max(0.0, 1 - summary["alpha"]))
    summary["omega"] = omega(z, seen)

    order = np.sort(percent)
    extreme = max(1, int(math.floor(n * EXTREME + 0.5)))
    lower, upper = order[extreme - 1], order[n - extreme]
    top = percent >= upper if upper > lower else np.zeros(n, bool)
    bottom = percent <= lower if upper > lower else np.zeros(n, bool)

    result = []
    for j in range(k):
        rest = possible - weight[j]
        use = seen[:, j] & (rest > 0)
        y = (earned[use] - x[use, j] * weight[j]) / rest[use]
        own = z[:, j]
        entry = {
            "n": int(counts[j]),
            "facility": float(means[j]) if counts[j] else None,
            "sd": float(scores[seen[:, j], j].std(ddof=1)) if counts[j] > 1 else None,
            "pbis": correlation(x[use, j], y),
            "alphadel": alpha_from_sums(
                squares - float((own * own).sum()),
                cells - int(counts[j]),
                products - float((2 * own * (total - own)).sum()),
                pairs - int((2 * (size[seen[:, j]] - 1)).sum()),
                (cells - int(counts[j])) / n,
            ),
            "omitted": 0,
            "options": [],
        }
        if j in options:
            picked = options[j][use]
            entry["omitted"] = int((picked.sum(axis=1) == 0).sum())
            if use.sum() >= MIN_OPTIONS:
                istop, isbottom = top[use], bottom[use]
                entry["options"] = [{
                    "share": float(column.mean()),
                    "top": float(column[istop].mean()) if istop.any() else None,
                    "bottom": float(column[isbottom].mean()) if isbottom.any() else None,
                    "pbis": correlation(column, y),
                } for column in picked.T]
        result.append(entry)
    return summary, result, percent


def mantel_haenszel(solved, focal, strata):
    """Mantel-Haenszel test. solved, focal and strata have one entry per student of the two groups."""
    if focal.sum() < MIN_GROUP or (~focal).sum() < MIN_GROUP:
        return None
    up = down = observed = expected = variance = 0.0
    for stratum in np.unique(strata):
        here = strata == stratum
        a = float((solved & ~focal & here).sum())
        b = float((~solved & ~focal & here).sum())
        c = float((solved & focal & here).sum())
        d = float((~solved & focal & here).sum())
        if a + b == 0 or c + d == 0:
            continue
        total = a + b + c + d
        up += a * d / total
        down += b * c / total
        observed += a
        expected += (a + b) * (a + c) / total
        variance += (a + b) * (c + d) * (a + c) * (b + d) / (total ** 2 * max(1, total - 1))
    if up <= 0 or down <= 0 or variance <= 0:
        return None
    delta = -2.35 * math.log(up / down)
    p = float(stats.chi2.sf(max(0.0, abs(observed - expected) - 0.5) ** 2 / variance, 1))
    size = abs(delta)
    kind = "A" if p >= 0.05 or size < 1 else ("C" if size >= 1.5 and p < 0.01 else "B")
    return {"delta": delta, "p": p, "class": kind}


def logistic_deviance(design, y):
    """Deviance of a logistic regression, None when it does not converge."""
    beta = np.zeros(design.shape[1])
    for _ in range(30):
        eta = np.clip(design @ beta, -30, 30)
        p = 1 / (1 + np.exp(-eta))
        w = np.maximum(p * (1 - p), 1e-9)
        try:
            step = np.linalg.solve(design.T @ (design * w[:, None]), design.T @ (y - p))
        except np.linalg.LinAlgError:
            return None
        beta += np.clip(step, -5, 5)
        if np.abs(step).max() < 1e-7:
            eta = design @ beta
            return float(2 * (np.logaddexp(0, eta) - y * eta).sum())
    return None


def logistic_dif(solved, focal, ability):
    """Probability that group and group by ability add nothing. Also finds bias that changes direction with ability."""
    y = solved.astype(np.float64)
    sd = ability.std()
    if y.std() == 0 or sd == 0:
        return None
    level = (ability - ability.mean()) / sd
    one = np.ones_like(level)
    small = logistic_deviance(np.column_stack([one, level]), y)
    large = logistic_deviance(np.column_stack([one, level, focal, focal * level]), y)
    if small is None or large is None:
        return None
    return float(stats.chi2.sf(max(0.0, small - large), 2))


def compare_groups(scores, groups, percent):
    """Differential item functioning of each group against the largest one."""
    sizes = {}
    for group in groups:
        if group is not None:
            sizes[group] = sizes.get(group, 0) + 1
    if not sizes:
        return None
    result = {"sizes": sizes, "reference": None, "focal": [], "items": {}}
    large = sorted((g for g in sizes if sizes[g] >= MIN_GROUP), key=lambda g: (-sizes[g], g.encode()))[:MAX_GROUPS + 1]
    if len(large) < 2:
        return result
    result["reference"], result["focal"] = large[0], large[1:]
    order = np.sort(percent)
    limits = np.unique([order[len(order) * i // STRATA] for i in range(1, STRATA)])
    strata = np.searchsorted(limits, percent, side="right")
    names = np.array([g if g is not None else "" for g in groups], dtype=object)
    known = np.array([g is not None for g in groups])
    for j in range(scores.shape[1]):
        tests = []
        for group in large[1:]:
            use = known & ~np.isnan(scores[:, j]) & ((names == group) | (names == large[0]))
            solved, focal = scores[use, j] >= 0.5, (names[use] == group)
            test = mantel_haenszel(solved, focal, strata[use])
            if test:
                tests.append({"group": group, **test, "logistic": logistic_dif(solved, focal, percent[use])})
        if tests:
            result["items"][j] = tests
    return result


def categories(column):
    """Ordered categories 0, 1, ... for the marks of a question, at most MAX_CATEGORIES.

    Returns the category of each student (-1 when the question was not presented) and the mean mark of each category. Rare
    categories are joined with their neighbour, because a threshold cannot be estimated from a handful of answers.
    """
    seen = ~np.isnan(column)
    values = np.round(column[seen], 4)
    levels = np.unique(values)
    if len(levels) < 2:
        return None, None
    if len(levels) > MAX_CATEGORIES:
        low, high = levels[0], levels[-1]
        group = np.minimum(((values - low) / (high - low) * MAX_CATEGORIES).astype(int), MAX_CATEGORIES - 1)
    else:
        group = np.searchsorted(levels, values)
    needed = max(5, 0.01 * len(values))
    while True:
        names, group = np.unique(group, return_inverse=True)
        size = np.bincount(group)
        if len(names) <= 2 or size.min() >= needed:
            break
        smallest = int(size.argmin())
        neighbour = smallest + 1 if smallest == 0 else smallest - 1
        if 0 < smallest < len(size) - 1 and size[smallest + 1] < size[smallest - 1]:
            neighbour = smallest + 1
        group = np.where(group == smallest, neighbour, group)
    if len(names) < 2:
        return None, None
    result = np.full(len(column), -1)
    result[seen] = group
    marks = np.array([values[group == c].mean() for c in range(len(names))])
    return result, marks


def graded_probabilities(a, d, nodes):
    """Graded response model. a: (items), d: (items, thresholds), result: (items, nodes, categories), and the cumulative curves."""
    eta = a[:, None, None] * nodes[None, :, None] + d[:, None, :]
    star = 1 / (1 + np.exp(-np.clip(eta, -35, 35)))
    ones = np.ones(star.shape[:2] + (1,))
    cumulative = np.concatenate([ones, star, 0 * ones], axis=2)
    return np.maximum(cumulative[:, :, :-1] - cumulative[:, :, 1:], 1e-12), cumulative


def maximise(a, d, counts, nodes):
    """One round of Fisher scoring for all questions with the same number of categories.

    counts: expected number of students (items, nodes, categories). Weak normal priors keep questions that everybody solved,
    or that separate perfectly, from running to infinity. They allow negative slopes: those are the miskeyed questions.
    """
    thresholds = d.shape[1]
    size = 1 + thresholds
    for _ in range(4):
        p, cumulative = graded_probabilities(a, d, nodes)
        slope = cumulative * (1 - cumulative)
        # Derivative of each category by a and by each threshold.
        by = np.zeros(p.shape + (size,))
        by[..., 0] = (slope[:, :, :-1] - slope[:, :, 1:]) * nodes[None, :, None]
        for t in range(thresholds):
            by[:, :, t + 1, t + 1] = slope[:, :, t + 1]
            by[:, :, t, t + 1] = -slope[:, :, t + 1]
        gradient = np.einsum("iqc,iqcs->is", counts / p, by)
        total = counts.sum(axis=2)
        information = np.einsum("iqcs,iqct->ist", by * (total[:, :, None] / p)[..., None], by)
        prior = np.concatenate([[1 / 9.0], np.full(thresholds, 1 / 100.0)])
        gradient[:, 0] -= (a - 1) * prior[0]
        gradient[:, 1:] -= d * prior[1]
        information += np.diag(prior)[None]
        step = np.linalg.solve(information, gradient[..., None])[..., 0]
        step = np.clip(step, -1, 1)
        new_d = d + step[:, 1:]
        # Thresholds have to stay in order. A step that would swap them is halved.
        for _half in range(12):
            wrong = (np.diff(new_d, axis=1) > -1e-3).any(axis=1) if thresholds > 1 else np.zeros(len(a), bool)
            if not wrong.any():
                break
            step[wrong] /= 2
            new_d = d + step[:, 1:]
        a, d = np.clip(a + step[:, 0], -8, 8), new_d
        if np.abs(step).max() < 1e-4:
            break
    return a, d


def calibrate(items, scores, options, nominal=True):
    """Two-parameter and graded response model with marginal maximum likelihood (EM algorithm).

    Questions a student did not get do not enter the likelihood, which is what makes quizzes with random questions comparable.
    """
    n, k = scores.shape
    if n < MIN_2PL:
        return None
    usable = {}
    for j in range(k):
        category, marks = categories(scores[:, j])
        if category is None:
            continue
        presented = int((category >= 0).sum())
        needed = MIN_2PL if len(marks) == 2 else MIN_GRM
        if presented >= needed:
            usable[j] = (category, marks)
        elif presented >= MIN_2PL:
            # Too few students for several thresholds: right or wrong from half of the marks on.
            solved = np.where(category >= 0, (scores[:, j] >= 0.5).astype(int), -1)
            counts = np.bincount(solved[solved >= 0], minlength=2)
            if counts.min() >= 5:
                usable[j] = (solved, np.array([scores[solved == c, j].mean() for c in (0, 1)]))
    if len(usable) < 3:
        return None

    blocks = {}
    for j, (category, marks) in usable.items():
        blocks.setdefault(len(marks), []).append(j)
    state = []
    for size, members in blocks.items():
        onehot = np.zeros((n, len(members), size), dtype=np.float32)
        for position, j in enumerate(members):
            category = usable[j][0]
            present = np.flatnonzero(category >= 0)
            onehot[present, position, category[present]] = 1
        share = onehot.sum(axis=0)
        above = np.clip(1 - np.cumsum(share, axis=1)[:, :-1] / share.sum(axis=1, keepdims=True), 0.005, 0.995)
        state.append({
            "members": members,
            "onehot": onehot.reshape(n, -1),
            "a": np.ones(len(members)),
            "d": np.log(above / (1 - above)) - np.arange(size - 1) * 1e-2,
        })

    prior = stats.norm.logpdf(NODES)
    prior -= np.log(np.exp(prior).sum())
    converged = False
    previous = None
    for _ in range(300):
        loglik = np.tile(prior, (n, 1))
        for block in state:
            p, _c = graded_probabilities(block["a"], block["d"], NODES)
            loglik += block["onehot"] @ np.log(p).transpose(0, 2, 1).reshape(-1, len(NODES))
        peak = loglik.max(axis=1, keepdims=True)
        posterior = np.exp(loglik - peak)
        mass = posterior.sum(axis=1, keepdims=True)
        posterior /= mass
        likelihood = float((peak[:, 0] + np.log(mass[:, 0])).sum())
        change = 0.0
        for block in state:
            size = block["d"].shape[1] + 1
            counts = (block["onehot"].T @ posterior).reshape(len(block["members"]), size, len(NODES)).transpose(0, 2, 1)
            a, d = maximise(block["a"], block["d"], counts, NODES)
            change = max(change, np.abs(a - block["a"]).max(), np.abs(d - block["d"]).max())
            block["a"], block["d"] = a, d
        if change < 1e-3 or (previous is not None and abs(likelihood - previous) < 1e-5 * n):
            converged = True
            break
        previous = likelihood

    result = [None] * k
    information = np.zeros(len(THETA))
    expected = np.zeros(len(THETA))
    possible = 0.0
    # A curve for the whole test only makes sense per student: random questions count with the share who got them.
    for block in state:
        p, cumulative = graded_probabilities(block["a"], block["d"], THETA)
        slope = cumulative * (1 - cumulative)
        derivative = (slope[:, :, :-1] - slope[:, :, 1:]) * block["a"][:, None, None]
        item_information = (derivative ** 2 / p).sum(axis=2)
        for position, j in enumerate(block["members"]):
            category, marks = usable[j]
            share = float((category >= 0).mean())
            weight = float(items[j]["max"])
            score = p[position] @ marks
            information += share * item_information[position]
            expected += share * weight * score
            possible += share * weight
            a = float(block["a"][position])
            slopes = a if abs(a) > 1e-3 else math.copysign(1e-3, a or 1.0)
            result[j] = {
                "a": a,
                "b": [float(-t / slopes) for t in block["d"][position]],
                "marks": marks.tolist(),
                "score": np.round(score, 4).tolist(),
                "information": np.round(item_information[position], 4).tolist(),
                "categories": np.round(p[position].T, 4).tolist() if len(marks) > 2 else None,
                "options": None,
            }
            if nominal and items[j].get("single") and j in options and (category >= 0).sum() >= MIN_NRM:
                result[j]["options"] = nominal_curves(options[j], category >= 0, posterior)
    kinds = {len(block["d"][0]) > 1 for block in state}
    return {
        "model": "2PL+GRM" if len(kinds) == 2 else ("GRM" if True in kinds else "2PL"),
        "converged": converged,
        "calibrated": len(usable),
        "theta": THETA.tolist(),
        "information": np.round(information, 4).tolist(),
        "expected": np.round(expected / possible * 100, 3).tolist(),
        "items": result,
    }


def nominal_curves(matrix, seen, posterior):
    """Nominal response model for the options of one question.

    The ability of the students is taken from the model for the marks, so the options cannot change what ability means. Options
    that fewer than five students chose are left out. The result holds one curve per option.
    """
    answered = seen & (matrix.sum(axis=1) == 1)
    counts = matrix[answered].T @ posterior[answered]
    used = np.flatnonzero(counts.sum(axis=1) >= 5)
    if len(used) < 2:
        return None
    r = counts[used].T
    total = r.sum(axis=1)
    free = len(used) - 1
    beta = np.zeros((2, free))
    design = np.column_stack([np.ones_like(NODES), NODES])
    for _ in range(50):
        eta = np.column_stack([np.zeros(len(NODES)), design @ beta])
        p = np.exp(eta - eta.max(axis=1, keepdims=True))
        p /= p.sum(axis=1, keepdims=True)
        gradient = design.T @ (r[:, 1:] - total[:, None] * p[:, 1:]) - 0.01 * beta
        information = np.zeros((2 * free, 2 * free))
        for a in range(free):
            for b in range(free):
                w = total * (p[:, a + 1] * ((a == b) - p[:, b + 1]))
                information[2 * a:2 * a + 2, 2 * b:2 * b + 2] = design.T @ (design * w[:, None])
        information += 0.01 * np.eye(2 * free)
        step = np.linalg.solve(information, gradient.T.reshape(-1)).reshape(free, 2).T
        beta += np.clip(step, -2, 2)
        if np.abs(step).max() < 1e-5:
            break
    eta = np.column_stack([np.zeros(len(THETA)), beta[0] + np.outer(THETA, beta[1])])
    p = np.exp(eta - eta.max(axis=1, keepdims=True))
    p /= p.sum(axis=1, keepdims=True)
    curves = [None] * matrix.shape[1]
    for position, number in enumerate(used):
        curves[number] = np.round(p[:, position], 4).tolist()
    return curves


def finite(value):
    """Replaces NaN and infinity, which JSON does not know."""
    if isinstance(value, dict):
        return {str(key): finite(entry) for key, entry in value.items()}
    if isinstance(value, (list, tuple)):
        return [finite(entry) for entry in value]
    if isinstance(value, float) and not math.isfinite(value):
        return None
    return value


def analyse(stream):
    """Everything for one request, ready for json.dumps()."""
    items, scores, groups, chosen = read_request(stream)
    options = option_matrices(items, chosen)
    del chosen
    summary, figures, percent = classical(items, scores, options)
    result = {"version": VERSION, "summary": summary, "items": figures, "dif": None, "irt": None}
    if figures:
        result["dif"] = compare_groups(scores, groups, percent)
        result["irt"] = calibrate(items, scores, options)
    return finite(result)


def main():
    """Command line."""
    if len(sys.argv) != 3:
        sys.exit("usage: analyze.py request.ndjson.gz result.json")
    try:
        with gzip.open(sys.argv[1], "rb") as stream:
            result = analyse(stream)
    except (BadRequest, OSError) as error:
        sys.exit(f"{error}")
    with open(sys.argv[2], "w", encoding="utf-8") as handle:
        json.dump(result, handle, separators=(",", ":"))


if __name__ == "__main__":
    main()
