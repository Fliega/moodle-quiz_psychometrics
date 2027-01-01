# Guide

- [Reading the report](#reading-the-report)
- [Findings](#findings)
- [Correcting the scoring](#correcting-the-scoring)
- [Comparing groups and quizzes](#comparing-groups-and-quizzes)
- [Setting a pass mark](#setting-a-pass-mark)
- [Using the export](#using-the-export)
- [Statistics worker](#statistics-worker)
- [How the figures are calculated](#how-the-figures-are-calculated)

## Reading the report

Open a quiz and choose *Results > Psychometrics*. At least 10 finished attempts are needed. Below 50 students, all figures are
rough estimates, and the page says so.

| Figure | Meaning |
| --- | --- |
| Quiz health | 0 to 100. One half comes from the reliability, the other half from the share of questions without findings |
| Reliability (alpha) | How well the result would hold with a similar quiz. Exams should reach 0.80 |
| Omega | The same without the assumption that all questions measure equally well |
| Measurement error | About two of three results lie within this distance of the result a student would get on average |

*Attempt of each student* decides which attempt counts: the one that is graded, the first, the last or the best. *Leave out rapid
guessing* removes attempts with many answers that were too fast to have been read. The time is measured for a page and divided by
its questions, so it is a rough value for quizzes with many questions on a page.

Click on a question for its options, curves and history.

## Findings

| Finding | Colour | Reason |
| --- | --- | --- |
| Check answer key | Red | Weak students solve the question more often than strong ones, and strong students choose a wrong option |
| Negative discrimination | Red | As above, but no single option stands out |
| Ambiguous wording | Red | Discrimination below 0.15, and at least 30% of the best students chose the same wrong option |
| Possible bias | Red | Clearly harder or easier for one group at the same overall result |
| Possibly leaked | Red | Much easier than in earlier quizzes, and the discrimination has dropped |
| Difficulty has changed | Amber | At least 20 percentage points away from earlier quizzes |
| Weak discrimination | Amber | Discrimination below 0.15 |
| Dead option | Amber | Less than 5% chose the option |
| Extreme difficulty | Amber | More than 95% or less than 15% of the marks |
| No differences | Amber | All students got the same marks |
| Healthy, Acceptable | Green | No problem found |

An administrator can change the limits. A finding is a reason to read the question again, not a verdict: chance alone produces some
findings, above all with few students.

## Correcting the scoring

The simulator shows what happens to the reliability, the average and the number of students who pass when a question does not
count, or when other options are right. Nothing changes until you press *Apply* and confirm.

- **Leave out** sets the marks of the question to 0. *Give marks back* in the list *Changes made* takes it back.
- **Right answers** saves a new version of the question and grades all attempts again. Other quizzes that use the latest version get
  it too. It works for multiple choice with one answer and for true/false. The change cannot be taken back with one click, but the
  old key can be set again in the same way.

The change is made by cron, so it takes a few minutes. The list shows who changed what and when. Random questions can be tried, but
only their right answers can be changed.

## Comparing groups and quizzes

*Fairness and drift* compares students with the same overall result. If a question is still harder for one group, look for wording,
examples or content that this group could not know. Each group needs at least 50 students. The largest group is the reference.
With separate groups, comparing course groups needs the right to see all groups, because it names the other groups and their sizes.

The second part compares each question with earlier quizzes of the same site that used it and had at least 20 students. Names of
other quizzes are shown only to people who may see the reports there.

## Setting a pass mark

Enter a pass mark to see how many students would pass and how many lie within the measurement error of it. The page does not change
the pass mark in the gradebook.

For the **Angoff method**, several judges estimate for each question how many of 100 students who just deserve to pass would solve
it. The average of all judges is the suggested pass mark. A judge sees the average of the others and the real difficulty of a
question only after rating it. Every question needs at least one estimate.

## Using the export

*Export > Download everything* gives a ZIP file with the current filters.

| Folder | Program | How to open |
| --- | --- | --- |
| `R_Analysis` | R with psych and mirt | `Rscript run_psychometrics.R`, or open the script in RStudio. The first start installs missing packages |
| `SPSS_Stata` | SPSS, PSPP | Open `import_and_label.sps` in the same folder and run it. Stata reads `spss_data.csv`, missing values are -99 |
| `jamovi_JASP` | jamovi, JASP | Open `tidy_wide_matrix.csv` |
| `Winsteps_Rasch` | Winsteps | Open `winsteps_control.ctl` |
| `Audit_Dossier` | PDF reader | `Exam_Report.pdf` with all findings and changes |
| `Raw` | Own scripts | One line of JSON for each student |

`items.csv` explains the codes of the questions. An empty value or `NA` means that a student did not get the question; a question
without an answer has 0 marks.

Students appear under codes. The same student has the same code in all exports of a site, and nobody can calculate the code without
the secret of the site. Together with other data, answers can still point to a person. Treat the files as personal data.

## Statistics worker

Without the worker, everything works except the item response model, its curves and the second test for groups. Choose one of two
ways under *Site administration > Plugins > Activity modules > Quiz > Psychometrics*, then press *Test the worker*.

**On the same server.** Python 3.10 or later with NumPy and SciPy (see `worker/requirements.txt`), and the path to Python under
*Server > System paths*.

**As a web service**, on another machine:

```bash
docker build -t psychometrics-worker worker
docker run -d --restart unless-stopped -p 127.0.0.1:8000:8000 \
  -e PSYCHOMETRICS_TOKEN="$(openssl rand -hex 32)" --name psychometrics psychometrics-worker
```

Put a web server with HTTPS in front of it, and enter address and token in Moodle. An address without HTTPS is refused, except when
it is fixed in `config.php`, for a network that only your servers can reach:

```php
$CFG->forced_plugin_settings['quiz_psychometrics'] = [
    'workermode' => 'http',
    'workerurl' => 'http://stats.internal:8000',
    'workertoken' => '...',
];
```

Moodle blocks internal addresses and unusual ports by default. Addresses that are fixed in `config.php` are exempt; for others see
*Security > HTTP security*.

With HTTPS, the server has to trust the certificate of the worker, also when the address is fixed in `config.php`. Otherwise nothing is
sent, and *Test the worker* says "SSL certificate problem". With a certificate authority of your own, set `curl.cainfo` in the `php.ini`
of the web server and of the command line to a file that holds the usual authorities and your own.

The worker gets marks, chosen options and a number for the group. It gets no names, no codes of students and no texts, and it stores
nothing. If it does not answer, the plugin calculates everything else itself.

## How the figures are calculated

- **Marks** are shares of the maximum mark of each question.
- **Discrimination** is the correlation between a question and the rest of the quiz, without the question itself.
- **Alpha** with random questions uses the pairs of questions that were answered by the same students.
- **Omega** comes from a model with one factor.
- **Best and weakest students** are the upper and the lower 27%.
- **Comparison of groups:** Mantel-Haenszel with ten levels of the overall result, on the delta scale of the Educational Testing
  Service. The worker adds a logistic regression.
- **Item response model:** two parameters for questions that are right or wrong, a graded model for partial marks, at least 100
  students. Values agree with the R package mirt. For option curves, a nominal model with at least 150 students.
- **Earlier quizzes:** a change is reported when it is at least 20 points and not explained by chance (1%). *Possibly leaked* also needs a
  loss of discrimination of 0.10.

For models with more than one dimension there is `worker/bridge_mirt.R`, which is started by hand with the exported matrix.
