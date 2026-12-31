# Listing for the Moodle Marketplace

## Name

Psychometrics: item analysis for quizzes

## Short summary

Quiz report for item analysis in Moodle: finds wrong answer keys, unclear questions and weak distractors, shows reliability, difficulty and discrimination, and lets you try a correction before regrading. For Moodle 4.5 to 5.3.

## Description

The results have been online for an hour when the first email arrives: "I think question 5 is wrong." It is a good student. You look at the question, and you are no longer sure either. 420 people have sat this exam.

Psychometrics is a report for the Moodle quiz that helps you in this hour. It looks at how everybody answered, marks each question red, amber or green, and says in plain words what is odd about it. Teachers and exam offices find it in the quiz under Results > Psychometrics.

**Question 5, looked at closely**

The numbers here are from an invented exam with 24 questions. Only 11 percent have solved question 5. That alone could mean that it is hard. But the weak students solve it more often than the strong ones, and most of the strong ones have chosen the same other option. The report says: check answer key.

Now open the simulator, tick the other option as right, and, as a second trial, leave out another question. Nothing is changed yet. You see what would happen: the average goes from 50.5 to 53.6 percent, and at a pass mark of 50 percent, 244 people pass instead of 212. 339 get a better result, and 81 a worse one. That last number is the one to discuss with your colleagues before you press Apply.

**After Apply**

Cron grades all attempts again, which takes a few minutes, and the change is written into a list with name and time. A question that was left out can get its marks back. A new key is saved as a new version of the question, so other quizzes that use the latest version get it too.

You can correct keys for true/false and for multiple choice with one answer. Questions with several right answers can only be left out.

**Is a red question a bad question?**

Not always. Read it again before you decide. With few students, chance alone produces some red ones. The report starts at 10 finished attempts, and below 50 it tells you that all figures are rough.

**Do I need to know statistics?**

Not for the colours and the simulator. If you do know it, you will find Cronbach's alpha, omega, discrimination and measurement error, and a comparison of groups after Mantel and Haenszel. The report can also tell you which questions have become much easier since an earlier exam and may have leaked, and several judges can set a pass mark with the Angoff method.

Everything can be downloaded for R, SPSS, jamovi, JASP and Winsteps. I compared alpha and discrimination with R, and they agree. The files for SPSS were only run in PSPP, and Winsteps has not been tried.

**A big exam**

10,000 students with 100 questions took less than a minute on my computer. Large quizzes are calculated by cron. The simulator goes up to 400,000 answers, for example 4,000 students with 100 questions.

**What the administrator has to do**

Install it and make sure that cron runs. It needs no other plugin and no settings. There is an optional worker, a small Python program for item response models (2PL, not 3PL). It runs on the same server or in Docker, and you set it up under Site administration > Plugins > Activity modules > Quiz > Psychometrics. If you do not know what 2PL means, you do not need it.

Teachers can view the report. Exporting answers and changing the scoring is for editing teachers and managers. With separate groups, teachers see the results of their own groups only.

**Names and codes**

The report itself shows questions and totals. The download has the answers of each student under a code. Together with other information, a code can still lead to a person, so handle these files like exam papers.

Without the worker, no data leave Moodle. With it, the worker gets marks, chosen options and a group number, no names, and stores nothing. The Privacy API covers the list of changes and the estimates of the judges. Neither is part of a course backup.

## Pictures

The first picture is the header drawing of the README as a still PNG. The others are screenshots of a running Moodle, in this order:

1. Psychometrics. The best students say B. The key says C. In question 14, 82% of the best students chose B and only 9% the option that is marked as right. The report says: check answer key.
2. The report of an exam with 420 students: reliability, measurement error, and a list of the questions with the ones that need attention marked.
3. The details of a problematic question: strong students choose option B, so the answer key should be checked.
4. Two charts of the exam: how the results are spread, and for which ability the exam measures best.
5. The simulator: what happens to reliability, average and passes if a question does not count or another answer is right.

## Tags

quiz report, item analysis, psychometrics, reliability, distractor analysis, item response theory, assessment quality, exam

## Links

- Source code: https://fliega.github.io/#plugin=moodle-quiz_psychometrics
- Documentation: https://github.com/Fliega/moodle-quiz_psychometrics#readme
- Issue tracker: https://github.com/Fliega/moodle-quiz_psychometrics/issues
