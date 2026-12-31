# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow
[Semantic Versioning](https://semver.org/).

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
