<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-dark.svg"><img src="docs/images/hero-light.svg" width="100%" alt="Psychometrics. The best students say B. The key says C. In question 14, 82% of the best students chose B and only 9% the option that is marked as right. The report says: check answer key."></picture>

<p align="center">
<a href="https://github.com/Fliega/moodle-quiz_psychometrics/releases"><img src="docs/images/button-download.svg" width="124" alt="Download"></a>
<a href="docs/GUIDE.md#findings"><img src="docs/images/button-findings.svg" width="124" alt="All findings"></a>
<a href="docs/GUIDE.md#how-the-figures-are-calculated"><img src="docs/images/button-formulas.svg" width="190" alt="How it is calculated"></a>
</p>

Somebody ticked the wrong box when the question was written, and 420 people have already sat the exam. This quiz report for
Moodle 4.5 to 5.3 finds such questions, says in words what is odd about them, and lets you try the correction first.

<table>
<tr>
<td width="55%" valign="top">
<img src="docs/screenshots/simulator.png" alt="The simulator with reliability, average and students who pass, now and after the change">
</td>
<td width="45%" valign="top">

**Accept B, and what happens?**

The simulator shows reliability, measurement error, average and passes, now and after. You can also leave a question out. In
the picture, somebody tries both.

*Apply* grades all attempts again and writes the change into a log. A question that was left out can get its marks back. A
changed key is a new version of the question, so other quizzes that use the latest version get it too.

</td>
</tr>
</table>

A finding is a reason to read the question again, not a verdict. The report needs 10 finished attempts, and below 50 students
all figures are rough. With few students, chance alone produces some findings.

<details>
<summary><b>What else it looks at</b>: groups, earlier exams, pass marks, guessing</summary>

<br>

- Questions that are harder for one course group at the same overall result, with at least 50 students in each group
- Questions that have become much easier since earlier quizzes, and may have leaked
- Students close to the pass mark, and the Angoff method with several judges
- Attempts that were answered faster than one can read

The [guide](docs/GUIDE.md) explains every page.

</details>

<details>
<summary><b>Taking the data to R, SPSS, jamovi, JASP or Winsteps</b></summary>

<br>

One download has the scored and raw answers, a script for R (psych, mirt), SPSS syntax and a PDF report. Students
appear under codes, but answers can still point to a person: treat the files as personal data.

</details>

<details>
<summary><b>Do I need the Python worker?</b> Only for item response models and very large exams.</summary>

<br>

Everything else is calculated in Moodle, and no data leaves it. The [worker](docs/GUIDE.md#statistics-worker) runs on your
server or in Docker. It gets marks, chosen options and a number for the group, but no names. There is no 3PL model.

</details>

**Install:** upload the ZIP under *Site administration > Plugins > Install plugins* (folder `mod/quiz/report/psychometrics`, from
Moodle 5.1 `public/mod/quiz/report/psychometrics`). Cron has to run. Then open a quiz and choose *Results > Psychometrics*.

## Quality

<details>
<summary>10,000 students with 100 questions analysed in under a minute, results compared with R. Not tried in SPSS, Winsteps or Safari.</summary>

<br>

| What | How much (version 1.0.3; the rows marked * were measured with 1.0.1 or 1.0.0) |
|---|---|
| Unit tests | 72 tests with 2,160 checks, on Moodle 4.5 and 5.3, each on PostgreSQL 17 and MariaDB 11.4 |
| Tests of the worker * | 7 tests, on Python 3.10 and 3.13 |
| Browser tests | 7 scenarios with 118 steps, in Chrome on Moodle 4.5 and 5.3, with accessibility checks |
| JavaScript tests | 29 tests, also with a server that refuses, hangs or has ended the login |
| Large exams * | 10,000 students with 100 questions and 5,000 with 300: 28 to 48 seconds, less than 5 MB of additional memory |
| Comparison with R * | alpha and discrimination equal to psych; slopes at most 0.017 apart from mirt (420 students, 24 questions) |
| Failures * | worker refused, unknown host, no answer, 503, wrong token, unusable answer, wrong path: the report works without it |
| Appearance * | 390 to 1920 pixels wide, light and dark mode |

The calculation is the same since 1.0.0, apart from pass marks with a decimal. Version 1.0.1 was also tried in Firefox and with MySQL 8.4. The SPSS syntax was run in PSPP. Also not tested: the tables in the windows of
jamovi and JASP, and screen readers with real users. Try it on your own site first; the [test plan](docs/TEST_PLAN.md) shows how.

</details>

---

[Reference](docs/reference.md) | [Changes](CHANGELOG.md) | [Help](SUPPORT.md) | [Security](SECURITY.md) | [Contribute](CONTRIBUTING.md) | [GPL v3 or later](LICENSE), by [Fliega](http://fliega.com), no warranty
