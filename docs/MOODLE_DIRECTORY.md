# Listing for the Moodle Marketplace

## Name

Psychometrics: item analysis for quizzes

## Short summary

Quiz report for item analysis: reliability, difficulty, discrimination, wrong answer keys, distractors, fairness and drift. Try corrections before regrading and export to R, SPSS, jamovi, JASP and Winsteps. For Moodle 4.5 to 5.3.

## Description

After an exam, two questions come up: can the result be trusted, and which questions were bad? This quiz report answers both. It shows the reliability of the quiz and marks each question red, amber or green, with the reason in plain words. No knowledge of statistics is needed to read it, and people with that knowledge find the figures and the data behind it.

It adds a page to the results of every Moodle quiz. The calculation runs inside of Moodle, without an outside service.

### What it finds

- Wrong answer keys: strong students choose another option than the one marked as right.
- Ambiguous questions, dead options, and questions that are too easy or too hard.
- Questions that weak students solve more often than strong ones.
- Questions that are harder for one group at the same overall result.
- Questions that have become much easier than in earlier exams and may be known.

### For teachers

- See how the best and the weakest students answered, option by option.
- Leave a question out or accept another answer in a simulator, and see how reliability, average and the number of passes change.
- Apply the correction with a confirmation. Attempts are graded again, the change is logged, and a question that was left out can get its marks back.
- See how many students are within the measurement error of the pass mark.
- Set a pass mark with several judges (Angoff method).
- Download a PDF report for the exam file.

### For psychometricians and researchers

- Cronbach's alpha, McDonald's omega, corrected item-total correlation, standard error of measurement.
- Mantel-Haenszel comparison of groups on the delta scale.
- Export with scored and raw answers, a script for the R packages psych and mirt, SPSS syntax, tables for jamovi and JASP, and a Winsteps control file.
- With the optional worker: two-parameter and graded response models, item and test information, option curves, logistic regression for groups.

### For administrators

- Works after the installation without any setting. Cron has to run.
- Quizzes are analysed when they close. Large quizzes are calculated in the background.
- The optional worker is a small Python program that comes with the plugin. It runs on the same server or as a container on another machine.
- Separate groups are respected, and four capabilities control viewing, rating, exporting and regrading.

### Privacy

The report shows questions and totals, not single students. Exports contain the answers of each student under a code that cannot be calculated without a secret of the site; they should still be treated as personal data. The worker, if you use it, gets marks, chosen options and a number for the group, without names or codes, and stores nothing. The Privacy API covers the log of changes and the estimates of judges.

### Setting up

1. Install the plugin.
2. Open a quiz with at least 10 finished attempts and choose Results > Psychometrics.
3. Optional: set up the worker and test it in the settings.

### Limits

- Figures from fewer than 50 students are rough, and the page says so. A finding is a reason to read the question again, not a verdict.
- Keys can be changed for multiple choice with one answer and for true/false.
- The simulator works up to 400,000 answers.
- Estimates of judges and the log of changes are not part of course backups.

### Tests

Version 1.0.0 was checked with 59 unit tests on Moodle 4.5 and 5.3 (PostgreSQL, MariaDB and MySQL), 5 browser scenarios with accessibility checks, and exams with up to 10,000 students. Reliability and discrimination agree with the R package psych. These figures do not replace a trial on your own site.

## Tags

quiz report, item analysis, psychometrics, reliability, distractor analysis, item response theory, assessment quality, exam

## Links

- Source code: https://fliega.github.io/#plugin=moodle-quiz_psychometrics
- Documentation: https://github.com/Fliega/moodle-quiz_psychometrics#readme
- Issue tracker: https://github.com/Fliega/moodle-quiz_psychometrics/issues
