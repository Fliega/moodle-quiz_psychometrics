# Psychometrics: reference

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

## Compatibility

| | |
| --- | --- |
| Component | `quiz_psychometrics` |
| Install path | `mod/quiz/report/psychometrics` (`public/mod/quiz/report/psychometrics` in Moodle 5.1 and later) |
| Moodle | 4.5 LTS to 5.3 LTS |
| PHP | 8.1 or later, as required by the Moodle release |
| Databases | PostgreSQL, MariaDB and MySQL (tested) |
| Worker (optional) | Python 3.10 or later with NumPy and SciPy, or Docker |
| Release | 1.0.4 (stable) |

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
