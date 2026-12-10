# Student exams: server timer, saved answers, automatic submission

## Data (one additive migration)
- `student_exams.clock_started_at` datetime null: when the exam clock started. Set at start only if the exam has a duration. Null = not timed (no duration, or opened before this change): behaves as before.
- `student_exams.time_ended` boolean default false: submitted because time ended. Separate from `auto_ended` (exit limit).
- `student_answers.revision` unsigned bigint default 0: order of saves.

## Deadline
`StudentExam::deadline()` = earlier of `clock_started_at + duration_minutes` and `end_time`; null when the clock or the duration is null. Computed, so a teacher who extends the exam extends open attempts. Replaces the unused `getRemainingTime()` / `isTimeUp()`.
`StudentExam::GRACE_SECONDS = 10`: saves and the final submit are accepted until deadline + grace. Overdue = later than that.

## `App\Services\ExamAttempts` (the only writer of answers and submission)
Every method opens a transaction and locks the attempt row FIRST, then reads. `submitted_at` set → nothing is written.
- `save(int $attemptId, string $token, array $answers, array $revisions): string` → `saved` | `submitted` | `superseded` (the controller adds `closed` with a message when the exam is unpublished, cancelled, or untimed and past its end). Overdue → finishes, returns `submitted`. Token must equal `session_token`. Unknown question ids and non-scalar values are ignored. An answer is written only if its revision is greater than the stored one; a question that was not sent is never touched.
- `submit(int $attemptId, ?string $token, array $answers, array $revisions): string` → `submitted` | `superseded`. Already submitted → `submitted`, no change. Overdue → what was sent is ignored, saved answers count. With a token: the sent answers go through the same rule as `save` (a sent answer without a revision takes stored + 1), then finish. Without a token (a page opened before this change): accepted only if the clock is null and no answer has a revision; then all answers are replaced as before, missing = null.
- finishing (shared, inside the lock): every question gets an answer row and is graded as before, the attempt is submitted once and scored. `time_ended` = now >= deadline and not the exit limit; then `submitted_at` = the deadline, otherwise now. Points hook as before (it already waits for the commit).
- `logExit(...)`: saves the pending answers sent with the event, counts, and finishes at the limit, under the same lock.
- `finishOverdue(?int $examId, ?int $studentId): int`: open attempts with a clock, filtered in PHP by `deadline()`, each finished.

## Who finishes
Page at zero, button, exit limit, `exams:finish-overdue` every minute, and lazily: student show/start/submit/save/heartbeat/exit/result and teacher results page.

Overdue attempts are finished BEFORE `guard()`, because `guard()` sends the student away once `end_time` has passed. For an attempt with a clock, save and submit are accepted until deadline + grace even when the deadline is `end_time`; an attempt without a clock is refused after `end_time` as before. A repeated submit goes to the result, not to an error.

All time comparisons are done in PHP with Carbon: the database session is UTC, the application is Asia/Riyadh.
Rows with status `not_started` and no clock (seeded reports data) are never touched.

## Page
- Remaining time comes from the server as milliseconds and is counted with `performance.now()`, corrected by every heartbeat. The device clock is never used.
- Saved answers are pre-filled.
- Revisions: the server gives a seed at render = max(server time in ms, highest stored revision + 1); each edit takes the next number. A newer page always has higher numbers than an older one.
- Unsaved edits are also kept in `localStorage` under the attempt id as `{question: {value, revision}}`, removed when the server confirms. At load a draft newer than the stored revision is put back in the form and saved again; an older one is dropped.
- One save request at a time; choices at once, text 800 ms after typing; retry every 3 s and on `online`.
- Button and time end use the same JSON request with the unsaved edits only, after the site's own confirmation window for the button; at time end it is repeated until the server answers. The values are collected before the fields are disabled.
- 401, 419, other errors and non-JSON replies count as not saved, and the page says so.

## Reopening (exit limit)
`clock_started_at` moves forward by the time the attempt was closed, so the student gets exactly what was left. If nothing would be left (the exam closed), reopening a timed attempt is refused with a message to extend the closing time first.

## Start
Two starts at once → one attempt (unique index, caught). With a submitted attempt no new one is created: the page never allowed taking it, and with a timer it would be submitted empty and hide the real result.

# Start time and exits

## Before the start time
With no open attempt and `start_time` in the future, `show()` returns `student.exam-waiting` (title, subject, duration, start time, countdown from the server's remaining time; the questions are never loaded) and `start()` creates nothing and redirects there. The page reloads itself at the start time plus a random 0-3 s, and every 2 minutes in case the teacher moved it. `start_time` null = no waiting. An attempt that is already open goes on, also if the teacher moves the start later.

A published exam opens at its start time whether its status is `scheduled` or `active`: nothing switches the status by itself, and the exam page already works this way. The student's list follows the same rule (today it wants `active`). Before the start the list links to the waiting page.

`show()` writes on GET once an attempt is open, so browser prefetch / prerender requests (`Sec-Purpose`, `Purpose` or `X-Moz` containing `prefetch`) get 503.

The teachers' preview is the staff exam page (`admin.exams.show` / `teacher.exams.show`); it does not use these routes and stays as it is.

## What counts as an exit
| What happens | Result |
|---|---|
| Another tab or app (`tab_hidden`), window loses focus (`window_blur`), Back, exam opened in a second tab | counts, as before |
| Page closes or reloads, and the same login session opens the exam again within 15 s | a refresh: the first 3 in an attempt are not counted, each later one counts |
| Page closes and nobody is back within 15 s | counts once (at the return, or by the scheduler within a minute) |
| Another login session or device opens the exam | counts, unless the student was away already and that was counted |
| The student cancels the browser's "leave?" question | nothing |
| Connection lost, page stays open | nothing; exits made meanwhile are sent when the connection is back |
| Page opened again without the server having heard it close (connection lost, crash) | up to 60 s since the last sign of life = a refresh, as above; later = counts once |
| Phone discards the page after the student switched apps (already counted) | not counted again |

Every refresh is in the teacher's log, counted or not.

## State on `student_exams` (additive migration)
- `last_seen_at`: last sign of life of a visible page (written when older than 10 s, without model events or `updated_at`). `left_at`: the page closed and nobody is back yet. Both null with `page_session` set = away, and that absence is already counted.
- `page_session`: sha256 of the Laravel session id that opened the page last.
- `last_exit_event`: number of the last exit event handled (bigint, default 0). Numbers come from the page's `revision` counter; `revisionSeed` is also above `last_exit_event`, so a new page never starts below it.
- `refresh_count`: refreshes in this attempt (default 0).

## Server (`ExamAttempts`, always under the attempt lock)
- `logExit`: saves the answers it carries (as now, valid token only), then takes a list of events `{type, event}` in order; an event whose number is not greater than `last_exit_event` is skipped (a repeated request never counts twice). From a page whose token is not the current one only `multi_tab` counts.
  - `page_closed` (sent on `pagehide`): `left_at = now` if `last_seen_at` is set. No count yet.
  - every other type counts at once. `tab_hidden` also sets `last_seen_at` and `left_at` to null.
  - the old single `type` without a number (a page loaded before the release) works as before, counted at once.
- `open(attempt, session)`: replaces the token rotation in `show()`. First opening only sets the state; otherwise the table above. Can reach the limit, then `show()` redirects to the result.
- `heartbeat` with `visible: true` and a valid token: sets `last_seen_at`, unless `left_at` is set: it may have been sent just before the page closed, and a page that comes back reloads.
- the scheduler command also settles open attempts with `left_at` older than 15 s: counts, then both null.
- One private method counts an exit: counter, log row, limit, finish with `auto_ended`. Log types: `refresh` (uncounted, counter unchanged), `repeated_refresh`, `other_session`, `beforeunload` for a page that closed and did not come back in time.
- Reopening by the teacher resets the five columns.

## Page
- `beforeunload`: sets `unloading` and asks the "leave?" question; sends nothing. If the page still runs 1 s later, `unloading` is cleared.
- `pagehide`: drops waiting `tab_hidden` / blur reports and sends `page_closed` (keepalive) with the unsaved answers.
- `visibilitychange` hidden is reported after 100 ms and `blur` after 3 s, so that a reload, whose `pagehide` may come after them, cancels them. They are reported even if the student is back by then. A blur while `unloading` is ignored; `tab_hidden` replaces a waiting blur.
- `pageshow` with `persisted`: reload. Becoming visible and `online`: heartbeat at once.
- Unsent events stay in a list, go out together in order, and are retried with each heartbeat until the server answers.

## Teacher's results page
The red badge counts only counted exits (`refresh` rows are left out); the table shows all rows with their labels.

# More than one attempt

No setting says which attempt counts, and today's readers disagree (grade transfer: the latest; points: the best; lists: every row). Rule: **the highest grade counts**, in one place only:

`StudentExam::counted(Collection $attempts): Collection` keeps one row per exam + student, in the order given: the graded attempt with the highest score (equal → the later one); without a graded one, the latest submitted; otherwise the latest row.

Used by: `StudentController` exams / dashboard / schedule report / portfolio (limits of 5 and 10 apply after it), `Admin\ExamController::show` statistics and its 10 rows, the results page's cards and distribution, `pushToGradeReport` (graded only). Points already use the best attempt. Reports count distinct students. Parent pages show no exam grades.

## Taking another attempt
- One gate for every new attempt, first or later: no open attempt and `Exam::canTake()` (`isAvailable()`: published, `scheduled` / `active`, inside its start and end time; and rows < `attempts_allowed`). `show` and `start` use it, `start` again under the lock, and so do the list, the subject page and the schedule report. The controller only picks the message: not available, time over, ended by the teacher, attempts used up; before the start the waiting page. An ended or finished exam never gives another try. Exams with one attempt behave as now.
- An exam the teacher ended by hand (`completed`) takes no new attempt, first or later, whatever its end time and also before its start: `show` and `start` without an open attempt go to the student's list with «أنهى المعلم هذا الاختبار.» (to the result, if the student already submitted); the list and the subject page show it as ended. An attempt that is already open goes on until its own time or the exam's end time, as before. Activating the exam again allows new attempts again; `scheduled` still opens at the start time. Buttons on the staff exam page: ended → «تفعيل الاختبار»; `active`, or `scheduled` with its start time passed → «إنهاء الاختبار»; `scheduled` before its start → «تفعيل الاختبار» as now.
- Each attempt is its own `student_exams` row: own answers, clock, exits, refresh allowance. An attempt ended by the exit limit uses up one attempt.
- The open attempt always goes first, then "already submitted": in `show`, `start`, `submit`, `saveAnswers`, `logExit`. A page of an older attempt gets `superseded`.
- `show()` after a submission: `canTake()` → the start page with «المحاولة 2 من 3» and «تُحتسب أعلى درجة»; otherwise the result, as now. The check is repeated under the lock in `ExamAttempts::start()`.
- The teacher cannot reopen an attempt while the student has another one open (message).
- Result page: latest submitted attempt, or `?attempt=<number>`. With several attempts a small table: number, submitted at, grade or «بانتظار التصحيح», which one counts, link. Button to the start page while another attempt is possible.
- While another attempt is possible or open, the answers review (right / wrong, correct answers, notes) is hidden for all attempts, with one line saying when it appears.
- Student's list: «دخول الاختبار» with an open attempt, «محاولة جديدة» when another is possible, else «تم التسليم».
- Teacher's results: all attempts are listed; when the exam has a student with several, show the attempt number and «الدرجة المحتسبة» on the graded attempt that counts; same number in the exits log.
- Create / edit form, under the number of attempts: «عند السماح بأكثر من محاولة، تُحتسب أعلى درجة.»

# Marking essay and short answers

No marking screen existed; the columns `student_answers.marks_obtained`, `feedback` and an unused `StudentAnswer::manualGrade()` did. No migration.

- `GET` / `PUT` `…/attempts/{studentExam}/marking` in both route groups (`exams.attempts.marking`, `exams.attempts.mark`), methods in `Admin\ExamController`. Access: `EnsureExamAccess`, the same checks as the results page, and the exam's teacher, a school admin / super admin, or staff with `exams.edit`.
- Markable: submitted, and has answers to questions that are not auto-graded. Attempts without answer rows (old imported grades) have no button and are refused, so their grade cannot change. «بانتظار التصحيح» and the awaiting count follow the stored `status` (`submitted`) only, never the question types: a `graded` attempt always shows its grade.
- Screen per attempt: student, attempt number if several, then per manual question the question (passage, image), student's answer or «لم يُجب», model answer if any, mark 0..max with up to 2 decimals, optional note (max 2000). Prefilled; an empty answer starts at 0. Auto-graded questions are not shown, only their total.
- `ExamAttempts::mark()` under the lock: refuses if not submitted, or if `submitted_at` differs from the form's (reopened and submitted again meanwhile). Accepts marks only for this attempt's own manual answers, keyed by answer id, each 0..the question's marks; anything else is a validation error and nothing is saved. Saves them through `manualGrade()`; marks may be left empty until the attempt is graded, afterwards all are required. All manual answers marked → `markAsGraded()` and the points hook; otherwise status stays `submitted`.
- Results page: button «تصحيح الإجابات» / «تعديل التصحيح», and the number of attempts awaiting marking above the table.
- Until graded, every student page shows «بانتظار التصحيح» in place of a grade (list, dashboard, portfolio, schedule report, result), also for manual answers already marked. The teacher's tables show no percentage, label or pass / fail for such an attempt.
- After grading the student sees for a manual question the mark («3 / 5») instead of right / wrong, and the note.
