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
