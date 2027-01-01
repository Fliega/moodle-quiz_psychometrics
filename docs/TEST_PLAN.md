# Test plan

How to repeat the tests of the psychometrics report, take over testing, or find the cause of a fault.

| Tester | Date | Plugin version | Moodle, PHP, database | Browser and device | Site |
| --- | --- | --- | --- | --- | --- |
| | | | | | |

Boxes in the repository stay empty. Copy the file and tick your own copy.

- [Setup](#setup)
- [Test data](#test-data)
- [Automatic tests](#automatic-tests)
- [Smoke test](#smoke-test)
- [Cases](#cases)
- [Trial with large exams](#trial-with-large-exams)
- [Figures](#figures)
- [Finding the cause of a fault](#finding-the-cause-of-a-fault)

## Setup

- Moodle 4.5 (lowest version) and 5.3 (highest version), PHP 8.3, PostgreSQL 17; unit tests also on MariaDB 11.4 and MySQL 8.4.
- The packages of Moodle for PHPUnit (`composer install`). The script for the test data needs them too.
- Developer debugging on. Cron every minute, or by hand: `php admin/cli/adhoc_task.php --execute`.
- Chrome and Firefox, one window at 390 pixels or a phone.
- For the worker: Docker, see the [guide](GUIDE.md#statistics-worker). Test every case for the worker with the web service and with the
  program on the server.
- For the export: R 4.4 or later, SPSS or PSPP, jamovi or JASP.

## Test data

```bash
php mod/quiz/report/psychometrics/tests/manual/exam.php --password=...
```

The script is part of the repository, not of the installable package. It creates one course on a test site:

| What | Details |
| --- | --- |
| Tara Example (`teacher1`) | Editing teacher |
| Theo Example (`tutor1`) | Non-editing teacher, in no group |
| *Group A & B*, *Evening class* | 210 students each |
| *Final exam, summer* | 180 students, 24 questions, closed 200 days ago |
| *Final exam, winter* | 420 students, the same questions, with four faults |
| Question 5, *Oxygen transport* | The key is A (Albumin), the good students chose B (Haemoglobin) |
| Question 9, *Insulin* | Nearly everybody knew the answer |
| Question 14, *Blood groups* | Answered at random |
| Question 17, *Knee-jerk reflex* | Harder than in summer |
| Questions 1 and 2 | Two right answers each |
| Six students | Answered every question within a moment |
| *Short test* | 7 attempts |
| *Not started yet* | No attempts |

## Automatic tests

From the root of Moodle, with [PHPUnit](https://moodledev.io/general/development/tools/phpunit) and
[Behat](https://moodledev.io/general/development/tools/behat) set up:

```bash
vendor/bin/phpunit --testsuite quiz_psychometrics_testsuite
vendor/bin/phpunit --filter test_wrong_key_from_finding_to_new_grades mod/quiz/report/psychometrics/tests/workflow_test.php
php admin/tool/behat/cli/run.php --tags=@quiz_psychometrics
```

The JavaScript tests need Node 22.15 or newer and no Moodle. From the folder of the plugin:

```bash
node --test 'tests/js/*.test.mjs'
```

The worker, from the folder of the plugin:

```bash
python3 -m unittest discover -s worker/tests
```

A pass ends with `OK` and with all scenarios passed; a run with skipped tests is not a pass. Static checks run with
[moodle-plugin-ci](https://moodlehq.github.io/moodle-plugin-ci/), see `.github/workflows/ci.yml`.

PHP and Python calculate the classical figures independently. `tests/fixtures/reference.json` holds the results of Python, and
`statistics_test.php` compares them with those of PHP to four decimals.

Cases marked **(auto)** have an automatic test for the main path. Try them by hand too before a release.

## Smoke test

About 15 minutes, as Tara unless something else is said.

- [ ] *Final exam, winter > Results > Psychometrics* shows 420 students and an alpha of 0.82.
- [ ] Question 5 is red with *Check answer key: B*. Question 9 is red with *Possibly leaked*.
- [ ] A click on question 5 shows B with 78% of the best and 39% of the weakest students.
- [ ] *Act now* above the table shows the red questions only.
- [ ] *Simulator*: right answer of question 5 from A to B. Alpha rises, and the text below the table counts better and worse results.
- [ ] *Reset* brings back the old figures.
- [ ] *Fairness and drift*: compare the course groups. Both groups appear with their names, *Group A & B* with a plain "&".
- [ ] *Pass mark*: 50 shows how many students pass.
- [ ] *Export*: the ZIP file opens, and `Exam_Report.pdf` names question 5.
- [ ] *Short test* says that there are too few attempts. *Not started yet* says that there are none.
- [ ] Theo sees the report, but no *Export* and no button *Apply*.
- [ ] A student who opens the address of the report is refused.

## Cases

### Reading the report

- [ ] **TP-01 Attempts of a student (auto).** Allow two attempts in *Short test* and let one student take it twice, wrong first and right
  then. *First*, *Last* and *Best* change the average, *As graded* follows the grading method of the quiz.
- [ ] **TP-02 Rapid guessing (auto).** Winter exam, tick *Leave out rapid guessing*, *Apply*. 414 students stay, and the page says that 6
  were left out.
- [ ] **TP-03 New attempt.** Finish another attempt in *Short test* and open the report again. The number of students has gone up
  without a click on *Calculate again*.
- [ ] **TP-04 Question in several versions (auto).** Correct a typing error in a question that has attempts. The report still shows one
  question, with the answers of both versions.
- [ ] **TP-05 Deleted question (auto).** The report opens, and the question has the name of the last analysis or *missing type*.
- [ ] **TP-06 Essay question.** Attempts that wait for a grade do not break the page. After grading, the question has figures.
- [ ] **TP-07 Difficult texts (auto).** A question named `<b>Ann</b> & "p<0.05"` is *Ann & "p<0.05"* in table, dialogue, simulator and
  PDF, and nothing is bold.
- [ ] **TP-08 Phone.** At 390 pixels, each question is a block with its figures below each other, and nothing scrolls sideways except
  the row of tabs.
- [ ] **TP-09 Keyboard.** Tab reaches filters, tabs, sorting and questions. Enter opens the dialogue, Escape closes it, and the focus is
  back on the question.
- [ ] **TP-10 Dark mode (5.3).** Texts, colours of the findings and charts can be read.
- [ ] **TP-11 Waiting for results (auto).** Send the calculation to the background, keep the page open and run cron. The results appear
  without a reload. When older results are shown meanwhile, a button offers the new ones.
- [ ] **TP-12 Waiting during an outage (auto).** Stop the server for a minute, or end the login, while the page waits. No window and no
  login page opens by itself.
- [ ] **TP-13 Comparisons in options (auto).** The option *Reject, because p<0.05 and n>30* is complete in dialogue, simulator and
  `items.csv`.
- [ ] **TP-14 Survey (auto).** A quiz whose questions all have 0 marks: the page says that no question has marks.
- [ ] **TP-15 Mark changed by hand.** Correct the mark of an essay in the quiz. The figures follow at the next visit.

### Correcting the scoring

- [ ] **TP-20 Wrong key (auto).** Set question 5 to B, *Apply*, confirm. The list says *Waiting*; after cron it says *Done*. The grade of
  a student who chose B is higher, also in the gradebook. The question bank has a new version of the question.
- [ ] **TP-21 Leave out and give back (auto).** Leave question 14 out. After cron the quiz has 23 marks, and the question is gone from the
  table. *Give marks back*, cron: 24 marks and the old grades.
- [ ] **TP-22 Same question twice (auto).** Open the simulator in two windows and leave question 14 out in both. The second window shows
  *Another change to this question is still waiting*. Then leave out question 14 together with question 9: none of them is queued.
- [ ] **TP-23 Rearranged quiz (auto).** Queue leaving out question 3, move it to another place, run cron. The change ends with an error,
  no marks have changed.
- [ ] **TP-24 Rights taken away (auto).** Queue a change as Tara, take away her role, run cron. The change ends with an error.
- [ ] **TP-25 Random question (auto).** A quiz with a random question: the simulator works, *Apply* explains why the question cannot be
  left out.
- [ ] **TP-26 Two windows.** Apply different changes in two windows. Both are in the list, and both are done after cron.
- [ ] **TP-27 Outage (auto).** Stop the server and change a key in the simulator. A plain sentence says that it did not work, the choice
  stays, and it works again afterwards.

### Fairness, drift, pass mark

- [ ] **TP-30 Course groups (auto).** 210 against 210 students. The larger group is the reference.
- [ ] **TP-31 Small groups (auto).** With 60 students in three groups of 20, the page says that the groups are too small. Groups with fewer
  than 10 students are not listed with their size.
- [ ] **TP-32 Profile field.** Only fields that are allowed in the settings can be chosen, also when the address is changed by hand.
- [ ] **TP-33 Earlier quiz (auto).** Question 9 shows the figures of the summer exam. A teacher without access to that quiz does not see
  its name.
- [ ] **TP-34 Judges (auto).** Tara and Theo rate all questions. Theo does not see the average of a question before rating it. The
  suggested pass mark is the average of both.
- [ ] **TP-35 Wrong estimates.** The browser refuses 120 and -5, and takes no letters. An empty field deletes the estimate.
- [ ] **TP-36 Pass mark with a decimal (auto).** A student has 66.67 %. With a pass mark of 66.6 this is a pass, with 66.7 it is not.

### Export

- [ ] **TP-40 R.** `Rscript run_psychometrics.R` ends without an error, also in a folder with a blank in its name. Alpha is the same as in
  the report.
- [ ] **TP-41 SPSS or PSPP.** `import_and_label.sps` reads 420 cases with labels. Alpha is the same.
- [ ] **TP-42 jamovi or JASP.** `tidy_wide_matrix.csv` opens with numbers as numbers.
- [ ] **TP-43 Winsteps.** `winsteps_control.ctl` runs, with 420 persons and 24 items.
- [ ] **TP-44 Codes (auto).** The same student has the same code in summer and winter. No file contains a name, an address or a user id.
- [ ] **TP-45 Formulas (auto).** A question named `=1+1` arrives in the table as text.

### Worker

- [ ] **TP-50 Connection.** *Test the worker* in the settings shows the version of the worker.
- [ ] **TP-51 Curves (auto).** After cron, *Curves* shows precision and expected result, and the dialogue of a question shows its curves.
- [ ] **TP-52 Worker is off.** Stop it and choose *Calculate again*. After cron there are results without curves, and a note says that
  the worker could not be reached.
- [ ] **TP-53 Worker hangs.** Something that accepts the connection and never answers: the calculation goes on without the worker after
  the time limit.
- [ ] **TP-54 503, a page of HTML, wrong token.** *Test the worker* names each problem. Markup of the other side is not shown.
- [ ] **TP-55 Address without HTTPS (auto).** Refused, unless it is fixed in `config.php`.
- [ ] **TP-56 Wrong path to Python.** *Test the worker* reports an error, without a warning of PHP.
- [ ] **TP-57 Unknown certificate (auto).** Put a web server with a self-signed certificate in front of the worker. *Test the worker* says
  "SSL certificate problem", and the log of the worker has no request. After cron there are results without curves. Name the certificate
  in `curl.cainfo` and restart PHP: the test shows the version.

### Rights and administration

- [ ] **TP-60 Separate groups (auto).** Theo in *Evening class*: he sees 210 students, and no other group through the address. In no group
  he is refused, or sees no results.
- [ ] **TP-66 Group for messages (auto).** Theo shares a group without participation with students of another class: he does not see them.
- [ ] **TP-61 Closed quiz (auto).** A quiz that closed 15 minutes ago has results after cron, without anybody opening the report.
- [ ] **TP-62 Privacy (auto).** The data export of Tara has her estimates and changes. After her deletion, the change is still in the list,
  without a name.
- [ ] **TP-63 Deleted quiz (auto).** Its results are gone, the history of the questions is still there.
- [ ] **TP-64 Uninstall.** No tables, settings or tasks are left. The plugin can be installed again.
- [ ] **TP-65 Restore.** Restore a backup with attempts into another course. The report calculates the same figures.
- [ ] **TP-66 Comparison in separate groups (auto).** Set the quiz to separate groups and put some students of the tutor into a second
  group. The tutor opens *Fairness and drift*: *Course groups* is not in the menu, also with `dif=groups` in the address. An editing
  teacher still has it.

## Trial with large exams

For a test site only, one after the other:

```bash
php mod/quiz/report/psychometrics/tests/manual/exam.php --students=5000 --questions=300
php mod/quiz/report/psychometrics/tests/manual/exam.php --students=10000 --questions=100
php mod/quiz/report/psychometrics/tests/manual/exam.php --measure=<course module>
php mod/quiz/report/psychometrics/tests/manual/exam.php --measure=<course module> --worker
```

The scripts of Moodle need `php -d max_input_vars=5000`. The database needs about 4 GB for both exams.

1. Measure both exams with and without the worker. A pass is an analysis in less than a minute with less than 25 MB of additional memory.
2. Open every tab of the exam with 300 questions. Each page answers in less than two seconds, without a warning. The simulator says that
   the exam is too large for it.
3. Question 7 is red with *Check answer key*, question 20 with *Negative discrimination*.
4. *Calculate again*: the page says that new results are being calculated, and shows them when cron is done.
5. Download everything. The file is complete in less than a minute.
6. Stop the worker during the calculation. The results come without curves.

## Figures

Version 1.0.0, 31 December 2026, Apple M-series with 10 cores, Docker, PostgreSQL 17, PHP 8.3, other programs running.

| Exam | Reading | Calculation in PHP | Calculation by the worker | Additional memory |
| --- | --- | --- | --- | --- |
| 420 students, 24 questions | 0.2 s | below 0.1 s | 0.1 s | 4 MB |
| 10,000 students, 100 questions | 24 to 26 s | 3.6 s | 8 s | 4 MB |
| 5,000 students, 300 questions | 21 to 35 s | 1.4 s | 13 s | 4 MB |

Pages of the exam with 5,000 students and 300 questions: 0.2 to 0.9 s. Complete export: 26 to 37 s, 6.5 MB. PDF alone: 2 s.

### Compared with other programs

Winter exam, 420 students and 24 questions, of which two have partial marks.

| Figure | Report | Other program |
| --- | --- | --- |
| Alpha | 0.8228 | 0.8228 (psych 2.4.12, PSPP 2.0.1) |
| Discrimination of each question | Same to three decimals | psych, `r.drop` |
| Omega | 0.832 | 0.837 (psych) |
| Slopes of the model | At most 0.017 apart | mirt 1.49 |
| Locations of the model | At most 0.041 apart, 0.10 for the question answered at random | mirt 1.49 |

## Finding the cause of a fault

| What is seen | Where to look |
| --- | --- |
| *New results are being calculated* does not go away | *Site administration > Server > Tasks > Ad hoc tasks*, `run_irt_analysis`. Cron does not run, or the task has failed |
| No curves | Fewer than 100 students, no worker, or a note about the worker on the page. Then *Test the worker* in the settings |
| A change ends with an error | The list in the simulator has the reason, the log of the task `apply_adjustment` the details |
| Figures differ from the statistics report of the quiz | That report uses other attempts by default and includes the question itself in the discrimination |
| Question missing | It has 0 marks, or nobody got it |
| Nothing happens after a click | Console of the browser, then the answer of `lib/ajax/service.php` |

Tables: `quiz_psychometrics_runs` (one row for each quiz and filter, with status and error), `_items` (figures of each question), `_history`,
`_actions`, `_ratings`.

A bug report needs the versions of the plugin, Moodle, PHP and the database, the number of students and questions, the question types, the
way the worker is connected, and the text of the error. Do not attach exports of real exams.
