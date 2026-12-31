# Listing for the Moodle Marketplace

## Name

Psychometrics: item analysis for quizzes

## Short summary

Quiz report for item analysis in Moodle: finds wrong answer keys, unclear questions and weak distractors, shows reliability, difficulty and discrimination, and lets you try a correction before regrading. For Moodle 4.5 to 5.3.

## Description

`Quiz report` `mod/quiz/report/psychometrics`

"I think question 5 is wrong." This quiz report tells you if the student is right. Psychometrics checks every question of a Moodle quiz and says in plain words what is odd about it. It needs no other plugin.

**Highlights**

- **Red, amber, green**: a finding for each question, with the reason
- **Wrong answer key**: strong students choose another option? The report points to it
- **Try it first**: see how marks and passes would change, then apply the correction or not
- **Weak answers**: options that nobody chooses or that mislead good students
- **How reliable**: a figure for the whole exam, with an explanation
- **Fair for all groups**: and a comparison with earlier exams, to find questions that leaked
- **Pass mark**: several judges can set it together (Angoff)
- **Export**: for R, SPSS, jamovi, JASP and Winsteps, and a report as PDF

*Limits: Starts at 10 finished attempts; below 50, all figures are rough. Questions with several right answers can be left out but not corrected. Winsteps is not yet tried.*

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
