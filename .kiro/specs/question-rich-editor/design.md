# Design: rich editor for bank questions

## How plain and rich text are told apart
Content travels as bare strings: `bank_questions.body_ar`, `answer_data.options[]`, `exam_questions.question/options/correct_answer`, `student_answers.answer`, copies, the Plus sync. A format column cannot follow an option, so the format is in the string:

- A string that starts with `<!--rich-->` (`RichText::MARK`) is HTML.
- Anything else is plain text and is always escaped. No old row on either site starts with `<!--`.

`App\Support\RichText` is the only place that knows the marker. `RichText::html()` runs the sanitizer on EVERY output of a marked string, so a marker forged through Excel, sync or a student's answer is still clean.

Content with nothing but paragraphs and line breaks is saved as plain text, not HTML. Most questions therefore stay plain: search, Al-Awwal Plus and Excel keep working.

### RichText (static methods)
| Method | Does |
|---|---|
| `isRich(?string): bool` | starts with the marker |
| `html(?string): string` | safe HTML to print with `{!! !!}`: rich → `<div class="rich-content">sanitized</div>`; plain → `nl2br(e())` exactly as today; blank → `''` |
| `plain(?string): string` | rich → text only (blocks and `<br>` become newlines, entities decoded, cells separated by a space); plain → unchanged |
| `excerpt(?string, int $limit): string` | `Str::limit` of `plain()` with whitespace collapsed. Never `strip_tags` on plain text: «أ < ب» must survive |
| `firstImage(?string): ?string` | src of the first image of a rich string |
| `toEditor(?string $value, ?string $imagePath = null): string` | HTML for the editor: rich → sanitized inner HTML; plain → each line escaped, `<br>` between lines, runs of spaces kept with `&nbsp;`, in a `<p>`. `$imagePath` (public disk path) goes first as `<p><img src="/storage/..."></p>` with url-encoded path segments |
| `fromEditor(?string $html, ?string $old = null): string` | sanitize; nothing left (no text, image, table) → `''`; only attribute-free `p`/`div`/`br` + text → plain text; else marker + HTML with raw newlines collapsed to a space (not inside `pre`). If `$old` is plain and the new value is plain and they differ only in whitespace (CRLF, nbsp, runs, ends), return `$old` byte for byte |
| `splitLeadingImage(string $value): array{0: string, 1: ?string}` | If a rich body is exactly one image, first, at its natural size (no width/height, or equal to the file's real size), no other styling, followed only by simple text → `[plain text, public disk path]`. Otherwise `[$value, null]`. This is the shape the old form saved (attachment on top, text below), so old image questions and the Plus sync keep it |
| `append(string $value, string $suffix): string` | plain → concat; rich → extra escaped `<p>` at the end |

### Sanitizer
`HtmlSanitizer` is shared with announcements. Add what the editor produces: `dir` on block, inline, list and table tags; `style` on headings, lists, `li`, `blockquote`, `img`, `thead/tbody/tfoot`; `col`/`colgroup`; `mark`, `del`, `ins`; CSS `float`, `display` (only block/inline/inline-block), `max-width`, `list-style-type`, the physical margin/padding longhands and `padding-inline-start`, `border-width/style/color`. Reject CSS values with a backslash.

Images inside questions must be our own files. `RichText` post-filters: `img[src]` must be root-relative `/storage/...` with no `..` after decoding. An absolute URL on the app's own host is turned into that form first. Others are removed at output; on save the form returns an error instead (see below).

## Saving (`BankQuestionController`)
- `question_code`: never written. Existing codes stay.
- The new form posts `content_format=html`. Without it, text is plain (a form opened before the deploy).
- Body: `fromEditor(body, old body)` then `splitLeadingImage`. `attachment_path` = the split image, else null. Content type = `image` / `mixed` / `text` from what is there. If body and attachment both equal the stored ones, the stored content type stays (3,343 rows on rawani are `image` with a hidden text).
- Editing an old image question: the editor gets `toEditor(body, attachment_path)`; the attachment counts only when the content type is not `text`.
- Uploaded files are never deleted by an edit: exams and copies may use the same file.
- Multiple choice: options in posted order, blanks dropped, `correct` re-pointed to the same option after blanks are dropped. At least 2 options and a chosen correct one, like the QB core form. An option equal to an old one except whitespace keeps the old string.
- Limits: body and each option at most 60,000 bytes (`TEXT`).
- An image that is not ours (`data:`, `blob:`, other sites) → validation error, not silent removal.

`POST admin/question-banks/{bankId}/questions/images` (`question-banks.questions.images.store`), in the same route group as `questions.store`: `resolveBank` + `authorizeBankWrite`, field `file`, `mimes:jpg,jpeg,png,gif,webp|max:10240`, `throttle:60,1`, stored by `store('bank-questions/{bank}', 'public')`; returns `{"location": "/storage/..."}`.

## Al-Awwal Plus
Plus prints question text escaped on most student pages, so HTML must never be sent.
- `localOnlyReason()` gets `rich_content` when the body or an option is rich.
- A linked question that becomes rich must NOT be deleted in Plus: `retire()` skips `deleteUnusedQuestion` for that reason and records the link as `kept_in_plus` with a readable reason. The local copy is detached, so a pull cannot overwrite it.
- List badge: `rich_content` → «لا يُرسل: محتوى منسّق», also when `sync_status` is `deleted_here`.

## Exams
- `copyIntoExam` copies strings as they are.
- A rich option is posted by the student page as `#opt:N`, and `submit()` swaps it for the stored option string. Long HTML in a radio value would come back with changed line breaks and be graded wrong. Plain options keep posting their text.
- `admin/exams/questions/edit`: a rich question or option uses the same editor without image upload; plain ones keep today's inputs.

## Where questions are shown
bank list, preview, owner review, exam picking window, exam questions page, exam page, results window, student exam, student result, `admin/qb/*` lists, answer window, passage page, picker, exam page.
No question PDF, export or mobile API exists.

## Formulas
√ and C open a small window: LaTeX box with ready-made buttons and a live preview (MathJax, Apache-2.0, self-hosted, loaded only when the window opens; `\ce{}` for chemistry). The result is saved as a PNG through the same image upload, so students, print and tables need no script. The LaTeX stays in `alt` as `\(...\)` for editing again.

## Excel
The template loses `question_code` and `question_content_type`. The parser still reads both by header name, so files filled from the old template import as before.
