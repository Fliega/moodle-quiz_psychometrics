# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow
[Semantic Versioning](https://semver.org/).

## [1.0.4] - 2027-01-01

### Fixed

- The certificate of the statistics worker was not checked, so somebody between the servers could have read the access token or changed
  the results. A certificate that the server does not trust is refused now, and the figures are calculated without the worker. Sites
  with a certificate authority of their own have to make it known to PHP with `curl.cainfo`.
- *Test the worker* gives the technical reason when the worker cannot be reached.

## [1.0.3] - 2027-01-01

### Fixed

- In separate groups, a tutor could compare the own students by course group and so read the names and sizes of other groups these
  students are in. This comparison now needs the right to see all groups.

## [1.0.2] - 2027-01-01

### Fixed

- The page that waits for a calculation in the background never noticed that the results were ready. It now shows them by itself.
- A pass mark with a decimal was compared with whole percentages: with 66.6, a student with 66.67 counted as failed. Stored results are
  calculated again when the report is opened.
- The text of an option and the name of a question ended at the "<" of "p<0.05".
- A quiz whose questions have no marks was said to have too few attempts.
- When the server cannot be reached, the simulator and the details of a question say so in plain words and can be used again.

## [1.0.1] - 2026-12-31

### Fixed

- A second change to a question whose first change still waits is refused with a message instead of an error page. When several
  changes are applied together, none is queued if one of them is refused.

## [1.0.0] - 2026-12-31

### Added

- Quiz report with reliability (alpha, omega), measurement error, a health score and findings for each question
- Difficulty, discrimination, analysis of wrong options and reliability without the question
- Simulator that shows the effect of leaving questions out or changing right answers, and applies it with a log
- Comparison of groups (Mantel-Haenszel, logistic regression) and comparison with earlier quizzes
- Pass marks: effect of a pass mark, and the Angoff method with several judges
- Filter for rapid guessing
- Export for R, SPSS, jamovi, JASP and Winsteps, raw data, and a report as PDF
- Optional statistics worker in Python for item response models, option curves and large quizzes
- Analysis of closed quizzes in the background

[1.0.1]: https://github.com/Fliega/moodle-quiz_psychometrics/releases/tag/v1.0.1
[1.0.0]: https://github.com/Fliega/moodle-quiz_psychometrics/releases/tag/v1.0.0
