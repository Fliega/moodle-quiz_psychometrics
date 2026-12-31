# Psychometrics for Moodle quizzes

A quiz report that shows how reliable an exam is and which questions need attention. It finds wrong answer keys, lets teachers try
corrections before grades change, compares groups and earlier exams, and exports the answers for R, SPSS, jamovi, JASP and Winsteps.

[![CI](https://github.com/Fliega/moodle-quiz_psychometrics/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-quiz_psychometrics/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-quiz_psychometrics?include_prereleases&label=release)](https://github.com/Fliega/moodle-quiz_psychometrics/releases)
![Moodle 4.5 to 5.3](https://img.shields.io/badge/Moodle-4.5%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Installation](#installation) · [Guide](docs/GUIDE.md) ·
[Changelog](CHANGELOG.md) · [Support](SUPPORT.md)

![Questions of an exam with difficulty, discrimination and findings](docs/screenshots/questions.png)

Everything is calculated in Moodle. An optional worker in Python adds item response models and takes over large exams.

## Features

- **Findings in plain words:** wrong key, ambiguous wording, dead options, extreme difficulty, possible bias, possibly leaked
- **Reliability:** Cronbach's alpha, McDonald's omega, measurement error, and alpha without each question
- **Options:** who chose what among the best and the weakest students
- **Simulator:** leave a question out or accept another answer, see the effect on reliability, average and passes, then apply it.
  Every change is logged, and a question that was left out can get its marks back.
- **Fairness:** compares students with the same result across course groups, or across profile fields that an administrator allows
- **Drift:** compares each question with earlier quizzes of the site
- **Pass mark:** students close to a pass mark, and the Angoff method with several judges
- **Rapid guessing:** leaves out attempts that were answered faster than one can read
- **Export:** scored and raw answers with a ready script for R (psych, mirt), SPSS syntax, tables for jamovi and JASP, a Winsteps
  control file, and a PDF report. Students appear under codes.
- **With the worker:** 2PL and graded response models, item and test information, option curves, logistic regression for groups

## Screenshots

| One question | Simulator |
| --- | --- |
| ![Findings and options of a question with a wrong key](docs/screenshots/question.png) | ![Effect of a corrected key on reliability and passes](docs/screenshots/simulator.png) |

![Distribution of the results and precision by ability](docs/screenshots/curves.png)

<img src="docs/screenshots/phone.png" alt="Report on a phone in dark mode" width="270">

## Compatibility

| | |
| --- | --- |
| Component | `quiz_psychometrics` |
| Install path | `mod/quiz/report/psychometrics` (`public/mod/quiz/report/psychometrics` in Moodle 5.1 and later) |
| Moodle | 4.5 LTS to 5.3 LTS |
| PHP | 8.1 or later, as required by the Moodle release |
| Databases | PostgreSQL, MariaDB and MySQL (tested) |
| Worker (optional) | Python 3.10 or later with NumPy and SciPy, or Docker |
| Release | 1.0.1 (stable) |

## Quality

Figures of version 1.0.1. The large exams and the comparison with R were measured with 1.0.0, whose calculation is the same.

| What | How much |
| --- | --- |
| Unit tests | 59 tests with 2,110 checks, on Moodle 4.5 (PostgreSQL 17) and 5.3 (PostgreSQL 17, MariaDB 11.4, MySQL 8.4) |
| Tests of the worker | 7 tests, on Python 3.10 and 3.13 |
| Browser tests | 5 scenarios with 91 steps, in Chrome on Moodle 4.5 and in Firefox on 5.3, with accessibility checks (axe) |
| Large exams | 10,000 students with 100 questions and 5,000 with 300: analysed in 28 to 48 seconds, with less than 5 MB of additional memory |
| Comparison with R | Alpha and discrimination equal to psych; slopes of the response model at most 0.017 apart from mirt (420 students, 24 questions) |
| Failures | Worker refused, unknown host, no answer, 503, wrong token, unusable answer, wrong path: the report works without it |
| Appearance | Pages looked at from 390 to 1920 pixels wide, light and dark mode |

Not tested: Winsteps, SPSS itself (its syntax was run in PSPP), the tables in the windows of jamovi and JASP, Safari, and screen
readers with real users. The figures do not replace a trial on your own site. How to repeat the tests is described in the
[test plan](docs/TEST_PLAN.md).

## Installation

1. Download the ZIP file from the [releases page](https://github.com/Fliega/moodle-quiz_psychometrics/releases) and upload it under
   *Site administration > Plugins > Install plugins*. Alternatively, copy the plugin to the install path above.
2. Open *Site administration > Notifications* and complete the installation.
3. Open a quiz with at least 10 finished attempts and choose *Results > Psychometrics*.

Cron has to run. Setting up the worker is described in the [guide](docs/GUIDE.md#statistics-worker).

## Configuration

*Site administration > Plugins > Activity modules > Quiz > Psychometrics*

| Setting | Default | Purpose |
| --- | --- | --- |
| Worker | None | Web service, or program on this server |
| Limit for immediate results | 25,000 | Students times questions. Larger quizzes are calculated by cron |
| Analyse closed quizzes | On | Results are there before the first teacher looks |
| Keep analyses | 365 days | Unused analyses are deleted. The history of the questions stays |
| Findings | See the settings page | Limits from which a question is marked red or amber |
| Rapid guessing | 3 seconds, 90% | Only used when somebody chooses the filter |
| Comparison of groups | None | Profile data that teachers may use, for example language |

## Capabilities

| Capability | Default roles | Purpose |
| --- | --- | --- |
| `quiz/psychometrics:view` | Teachers, manager | See the report |
| `quiz/psychometrics:rate` | Teachers, manager | Rate questions as a judge |
| `quiz/psychometrics:export` | Editing teacher, manager | Download the answers |
| `quiz/psychometrics:regrade` | Editing teacher, manager | Leave questions out and change right answers |

Changes also need the capabilities of the quiz and the question bank, and with separate groups the right to see all groups.

## Security and privacy

- The report shows questions and totals, not the names or answers of single students.
- Exports contain the answers of each student under a code. Nobody can calculate it without the secret of the site, but answers can
  point to a person together with other data. Treat the files as personal data.
- With separate groups, teachers see the results of their own groups only.
- The worker gets marks, chosen options and a number for the group, but no names and no codes. It stores nothing.
- Changes to the scoring and estimates of judges are part of privacy exports. After a deletion, a change stays without the name.
- Without the worker, no data leaves Moodle.

## Backup and restore

Results are calculated again after a restore. Estimates of judges and the log of changes are not part of a backup, because Moodle has
no backup for quiz reports of this kind.

## Known limitations

- One attempt of each student counts. With the grading method *Average grade*, it is the first.
- Questions with several right answers can be left out, but their key cannot be changed from the report.
- Random questions can only be left out in the simulator, not in the quiz.
- The simulator works up to 400,000 answers, for example 4,000 students with 100 questions.
- There is no model with a guessing parameter (3PL), and models with several dimensions need R.
- The report is in English. Other languages can be added through the Moodle language packs.

## Support and contributing

- Questions, bug reports and feature requests: [SUPPORT.md](SUPPORT.md)
- Security problems: [SECURITY.md](SECURITY.md)
- Development and pull requests: [CONTRIBUTING.md](CONTRIBUTING.md)
- Tests: [test plan](docs/TEST_PLAN.md)
- Version history: [CHANGELOG.md](CHANGELOG.md)

## License

Copyright 2026 [Fliega](http://fliega.com). Licensed under the [GNU General Public License v3](LICENSE) or later. Use at your
own risk.
