# Design: مركز التقارير

Screenshots: `~/Downloads/viewclass-reports-spec/` (folder per report; `الاجراءات/` = what a click opens).
Follow `CLAUDE.md` (module + repository + action pattern).

## 1. Module layout

```
app/Modules/ReportsCenter/
├── Catalog/ReportCatalog.php        # groups + cards for both audiences (keys, titles, icons, descriptions, coming_soon)
├── Controllers/
│   ├── ReportsCenterController.php   # landing(audience), show(audience, report), data(audience, report), drill(audience, report, drill)
│   ├── ReportMessageController.php   # preview + send (internal mail) — permission attendance.notify_parent
│   └── ReportPrefsController.php     # GET/PUT per-user prefs (pins, saved layouts)
├── Reports/                         # one class per report: filters(), columns(), rows(ReportFilters), drills()
│   ├── Contracts/Report.php
│   ├── Students/*.php
│   └── Teachers/*.php
├── Repositories/Contracts/*.php + Eloquent*.php   # shared queries (attendance, users-in-scope, schedule, logins, points, activity)
├── Support/ReportFilters.php        # parsed request: period, from, to, date, section_id, class_id, school_ids, search fields, type
├── Support/ReportScope.php          # scopedSchoolId(), allowedSchools(), clamp to current term
├── Listeners/RecordLogin.php        # Illuminate\Auth\Events\Login → ActivityLog::logLogin()
├── Database/Migrations/…_create_user_preferences_table.php
└── Routes/web.php
resources/views/reports-center/{landing,report}.blade.php + partials
public/js/reports-center.js, public/css/reports-center.css   # ONE shared table/filter component (vanilla JS, no new deps)
lang/{ar,en}/reports_center.php
```

Routes (`admin/reports-center`, names `admin.reports-center.*` — must NOT match `admin.reports.*`):
```
GET  admin/reports-center/{audience}                       landing        audience ∈ students|teachers
GET  admin/reports-center/{audience}/{report}              show (shell + filters, no data)
GET  admin/reports-center/{audience}/{report}/data         JSON {columns, rows, totals, notes, meta}
GET  admin/reports-center/{audience}/{report}/drill/{drill} JSON same shape (+ title, subtitle, summary cards)
GET  admin/reports-center/prefs  /  PUT admin/reports-center/prefs   {key, value}
POST admin/reports-center/messages/preview  /  POST admin/reports-center/messages/send
```
Middleware: `auth`, `role:super-admin,school-admin`; controller also checks `canViewModule('reports')`
(same as sidebar `$canViewReports`). Messages: `permission:attendance.notify_parent`.
Unknown audience/report/drill → 404. Coming-soon cards have no route.

### JSON contract (data + drill)
```json
{ "columns": [{"key":"name","label":"الاسم","type":"text|number|percent|date|datetime|badge|bar|link|button",
               "sortable":true,"default_visible":true,"group":"الاختبارات"|null,"drill":"records"|null,
               "drill_params":["student_id"]}],
  "rows": [{"_id":"…","_select_id":123,"name":"…", "…": "…"}],
  "totals": {"key": value} | null,
  "notes": ["تُحتسب الأرقام داخل الفترة المحددة وضمن تواريخ الفصل الدراسي الحالي فقط.", "…"],
  "meta": {"from":"2026-11-29","to":"2026-12-03","count":114,"selectable":true,"send_kind":"absence|presence|late"|null,
           "summary":[{"label":"المدرسة","value":"…"}], "title":"…", "subtitle":"…"} }
```
Null/unavailable cell → `null` → rendered «—». A `link` cell with drill opens the drill panel (GET drill with
the row's drill_params + current filters). `group` → two-row grouped header (teacher drill-downs, weekly).

## 2. Shared UI (from screenshots)

- Header card: back arrow (→ landing), title + «تثبيت» pin toggle, description line; left side: group name
  label + chips of sibling reports (active = filled indigo pill). Coming-soon sibling chip disabled with «قريبًا».
- Filter card: «الفترة» segmented control يومي/أسبوعي/شهري/مخصص. يومي → «التاريخ»; أسبوعي/شهري → «التاريخ»
  (week = Sunday..Saturday containing it, shown Sunday–Thursday school days; month = calendar month);
  مخصص → «من تاريخ»/«إلى تاريخ». Then «الصف» (sections of scope, «كل الصفوف»), «الفصل» (classes filtered by
  الصف, «كل الفصول»), report-specific segmented type (e.g. غياب يوم/غياب حصة). «عرض التقرير» button.
  «بحث متقدم عن طالب محدد» link toggles: الاسم، رقم الهوية، اسم المستخدم، الرقم الأكاديمي, and where shown
  «إخفاء غير المرخصين» (= exclude users with is_active=0 or status≠active). Teacher version: الاسم، رقم الهوية،
  اسم المستخدم (+ «نوع العرض» عرض الكل/الغياب فقط/الحضور فقط on teacher absence).
  «المدارس» checklist (with «اختيار الكل») only where the screenshot has it AND the user may see >1 school
  (super-admin with no active school); otherwise the single scoped school is implied. Radio variant where
  the screenshot uses radios (points).
- Results: section title «النتائج», optional selection bar («تم تحديد N» + send button, disabled at 0),
  toolbar (search, «تخصيص الأعمدة x/y», «عدد الصفوف 25» [10,25,50,100,1000], «تصفية الأعمدة», «تصدير»,
  «طباعة», «حفظ الشكل», «استعادة الافتراضي», state label «الشكل الافتراضي» / «الشكل المحفوظ في حسابك» /
  «تغييرات غير محفوظة»), table with indigo header (#5b5fd6-ish) + sort arrows, zebra rows, selected rows tinted,
  sticky totals row «المجموع», pagination row, hint «اضغط على الرقم الأزرق لعرض تفاصيله» when drills exist,
  grey info notes with (i) icon at the bottom.
- Drill panel: card under the table, title (e.g. «سجلات <name>», «المستخدمون: <school>»), subtitle line,
  optional summary cards, breadcrumb pill (teacher › item), «إغلاق» (X), own toolbar + table + pagination.
  Some drills add «عودة خطوة للوراء» (back to previous drill) and «تصدير كملف Excel».
- Layout prefs (column visibility/order, page size) saved server-side in `user_preferences`
  (user_id, key, value json; unique user_id+key) under key `rc.layout.<audience>.<report>[.<drill>]`;
  pins under `rc.pins.<audience>` (array of report keys). Landing shows pinned cards in «تقاريري المثبتة».
- Print: `window.print()` with a print stylesheet that prints only the results/drill card + title + filter summary.
- Export: CSV with UTF-8 BOM of visible columns, all filtered rows (not just the page), file `<report>-<from>-<to>.csv`.
- RTL, Bootstrap 4 layout of `layouts.app`; mobile: filter controls stack, table scrolls horizontally.
  Never put modals inside `.card`/`.table-responsive`. Don't use short `.alert-danger/.alert-success` (they become toasts).

## 3. Scope, periods, common definitions

- `$schoolId = scopedSchoolId()` (HasSchoolScope). null = super-admin all schools. Allowed schools for
  checklists: null → all schools (sort_order, name_ar); else [$schoolId]. Submitted school_ids are
  intersected with allowed schools (never trusted).
- Students = users with role `student` (+ school_id in scope). Teachers = role `teacher`.
- Student placement: `App\Modules\Gamification\Support\ClassStudents::placement()` (grade = section name,
  class = class name[-division]); class/section filters via `ClassStudents::constrain/inSection`.
- Attendance school scope: `attendances` has no school_id → `class_id IN (classes join sections where school_id …)`
  (use a subquery, not whereHas per row).
- Day records: `attendances.period IS NULL`; period records: `period IS NOT NULL`.
  absent = status IN ('absent','excused'); «بعذر» = status='excused' OR excuse_status='accepted';
  «بدون عذر» = absent − بعذر; late = status='late'; present = status IN ('present','late').
- Period resolution: يومي → [date,date]; أسبوعي → Sunday..Thursday of date's week; شهري → 1st..last of month;
  مخصص → [from,to]. Then CLAMP to the current academic term (`academic_terms.is_current`, else current
  academic_year start/end) when one exists → note «تم اقتصار الفترة على تواريخ الفصل الدراسي: من X إلى Y.»
  (only when clamping changed the range). Always note «تُحتسب الأرقام داخل الفترة المحددة وضمن تواريخ الفصل
  الدراسي الحالي فقط.» for attendance reports.
- School days = Sunday..Thursday. Scheduled periods on date D = `schedule_periods` (schedule.is_active=1,
  schedules.class_id → classes in scope) with day_of_week = D's weekday (0=Sunday). Teacher of a period =
  substitute_teacher_id ?? teacher_id. Only dates ≤ today count as "due".
- Logins: `activity_logs` action='login' (user_id, created_at). A user "logged in during [from,to]" =
  login row in range OR last_login_at in range (covers history before the listener existed).
  Login listener: `Illuminate\Auth\Events\Login` → `ActivityLog::logLogin($user)`; also call it in the
  API login path (`App\Modules\Auth\Repositories\EloquentUserRepository::recordLogin`) and RawaniHub
  register/SSO if they don't fire the event. Must never break login (try/catch).
- Points: `point_transactions` (user_id, points, created_at, school_id). Current term = academic_terms
  is_current dates; current year = academic_years is_current of the school (or the term's year).
- Rank badges: 1 gold, 2 silver, 3 bronze, others grey circle.

## 4. Column → source map — STUDENT reports

### S1 تقرير الغياب (`absence`) — group الحضور والغياب
Filters: period, date/from-to, الصف, الفصل, «نوع الغياب» غياب يوم | غياب حصة (default غياب حصة), advanced
(4 fields + إخفاء غير المرخصين). Selectable rows; send_kind=absence («إرسال رسالة الغياب لأولياء الأمور»).
- يومي → one row per attendance record (absent statuses):
  الاسم=student.name · الصف الدراسي=placement.grade · الفصل=class.name · المادة=subject.name (period only, day → —)
  · الحصة=«الحصة <ordinal>» from period (day → —) · المعلم=teacher.name · التاريخ=date · معذور=نعم/لا badge
  · الملاحظات=notes.
- أسبوعي/شهري/مخصص → one row per student with ≥1 absence:
  الاسم · الصف الدراسي · الفصل · غياب حصة (بعذر) · غياب حصة (بدون عذر) · غياب حصة (مجموع) [link → drill `records`]
  (غياب يوم type: same three with «غياب يوم»). Drill `records` (title «سجلات <name>», subtitle «<grade> / <class>
  · الفترة: من X إلى Y»): التاريخ · اليوم (weekday ar) · الحصة · المادة · معذور · الملاحظات; selectable, own send button.
Notes: the two period notes.

### S2 تقرير الحضور (`presence`)
Same as S1 with present statuses, «نوع الحضور» حضور يوم | حضور حصة. يومي rows: same columns as S1 daily.
Range rows: الاسم · الصف الدراسي · الفصل · عدد أيام الحضور (day) / عدد حصص الحضور (period) [link → records].
send_kind=presence («إرسال رسالة الحضور لأولياء الأمور»).

### S3 تقرير الغيابات المجمع (`aggregate`)
Filters: period, dates, الصف, الفصل, advanced (+ «المدرسة» radio list when multi-school, + select
«جميع الغيابات | الغيابات بدون عذر | الغيابات بعذر | تأخر حصة | عدد أيام الحضور» = keep only students with >0
in that measure). Button «اعادة احتساب الغياب» = re-run the query (no stored cache exists).
One row per student in scope that has any attendance row in range:
اسم الطالب · الصف الدراسي · الفصل · عدد أيام الحضور (day present) · غياب الأيام (بعذر) · غياب الأيام (بدون عذر) ·
غياب الأيام (مجموع) · نسبة الغياب = day-absent / (day present+day absent) % (1 decimal) · تأخر يوم (مجموع) ·
تأخر حصة (مجموع) · غياب حصة (بعذر) · غياب حصة (بدون عذر) · غياب حصة (مجموع) · ارسال رسالة = count of the
student's absence rows in range with notified_parent=1 (0 → «—») · التفاصيل = button → drill `records` (all statuses).
Totals row over all result rows. Notes: period notes + «صف المجموع يشمل كل الطلاب في نتيجة التقرير.»
ONE grouped SQL (SUM(CASE …) GROUP BY student_id).

### S4 قائمة غياب الطلاب (`absence-list`)
Info lines: «قائمة الطلاب مع رابط تسجيل الحضور لكل طالب.» and «مرشّح التاريخ غير متاح في هذا التقرير حاليًا.»
Filters: الصف, الفصل, advanced (4 fields). Rows = all students in scope:
اسم الطالب · الصف الدراسي · الفصل · رقم الجوال (student phone ?? primary parent phone ?? —) · التحكم = button
«الغياب» → `route('admin.student-attendance.daily', ['class_id' => class])` (only if route exists, else hidden).

### S5 تقرير التأخير (`late`)
«نوع التأخير» تأخر يوم | تأخر حصة. يومي rows: as S1 daily but status late. Range rows per student:
الاسم · الصف الدراسي · الفصل · تأخر كامل اليوم (بعذر) [excuse_status accepted] · تأخر كامل اليوم (بدون عذر) ·
تأخر يوم (مجموع) [link → records] (حصة type: «تأخر حصة …»). send_kind=late («إرسال رسالة التأخير لأولياء الأمور»).

### S6 تقرير حالة الحضور (`status`)
Filters: التاريخ (single), الصف, الفصل, الحالة: كل الحالات | حاضر | متأخر | غائب | غائب بعذر.
(«استئذان» has no source → omitted, listed in gaps.) Rows = every student in scope (status filter narrows):
# · الطالب · رقم الهوية · الصف · الفصل · حالة الحضور (day record status badge, none → «لم يُرصد») ·
وقت الحضور (arrival_time ?? first qr_scans.scanned_at that day ?? —) · وقت الانصراف (last qr scan of the day
when there are ≥2 scans, else —) · مصدر الإضافة (qr channel camera→«ماسح QR», manual→«يدوي», iot→«جهاز»;
attendance row without scan → «المعلم/الإدارة»; none → —) · الملاحظات · التفاصيل = button → drill
`day-records` (that student's records that date: الحصة · المادة · الحالة · المعلم · الملاحظات).

### S7 تقرير السلوك (`behavior`) — group السلوك والتحفيز
Filters: period, dates, الصف, الفصل, advanced. Source `behavior_records` scope='student', school_id scoped,
created_at in range; joins behaviors, behavior_actions, users (subject_user_id, recorded_by).
Columns: الاسم · الصف الدراسي · الفصل · السلوك · الإجراء · النقاط (signed) · التاريخ · المسجِّل · الملاحظة ·
إشعار ولي الأمر (نعم/لا). (No screenshot table; columns from the record model.)

### S8 تقرير نقاط التحفيز (`points`)
«نوع تقرير نقاط التحفيز» segmented: نقاط الطلاب حسب الصفوف | نقاط الطلاب على مستوى المدارس | نقاط جميع الطلاب
بالمدرسة | نقاط الفصول. «المدارس» radio (single school) for حسب الصفوف / جميع الطلاب / الفصول when multi-school.
- حسب الصفوف: الترتيب (rank within grade) · المدرسة · الطالب · الصف الدراسي · الفصل · رقم الهوية ·
  الفصل الدراسي الحالي (points in current term) · العام الدراسي الحالي (points in current year). Order grade, points desc.
- على مستوى المدارس: الترتيب · الطالب · النقاط (current-year) · المدرسة — across allowed schools.
- جميع الطلاب بالمدرسة: الترتيب · الطالب · الصف الدراسي الحالي · one column per term of the current year
  (label = academic_terms.name, e.g. «الفصل الدراسي الأول») · العام الدراسي الحالي.
- نقاط الفصول: الترتيب · الفصل («<grade> / <class>») · متوسط النقاط (avg current-year points of the class's students).

### S9 تقرير الأداء التعليمي (`performance`) — group الأداء التعليمي
Filters: period, dates, الصف, الفصل, advanced; checkbox «اظهار الطلاب» → inline picker table (checkbox,
الاسم, رقم الهوية, الرقم الأكاديمي, الصف الدراسي, الفصل, الجنس; per-column filter inputs; 10/page) — the run
is limited to ticked students when any are ticked. Per student (classes = home class ∪ enrolled classes):
اسم الطالب [link → drill `subjects`] · رقم الهوية · الصف الدراسي · عدد المواد المنشطة (distinct subject_id with ≥1
exam/assignment/virtual class/content in range for the student's classes) · الاختبارات (published exams of his
classes with start_time in range) · التفاعل مع الاختبارات % (his submitted/graded student_exams of those ÷ count) ·
الواجبات (published assignments of his classes, created_at in range) · تم التسليم (his submissions with
submitted_at) · المحتويات التفاعلية (published subject_contents of his class subjects, created_at in range) ·
التفاعل مع المحتويات التفاعلية % = — (no per-student view log) · الفصول الافتراضية (virtual classes targeting his
class, scheduled_at in range) · التفاعل مع الفصول الافتراضية % (virtual_class_attendees rows for him ÷ count) ·
متوسط نسبة التفاعل (mean of the available % values) · غرف النقاش (discussion rooms visible to his class with
activity in range) · التفاعل مع غرف النقاش % (rooms where he commented ÷ rooms) · نسبة دخول الطلاب % (school days
in range with a login ÷ school days in range) · آخر دخول (last_login_at datetime).
Drill `subjects` («تفاصيل الطالب: <name>», subtitle grade - class; summary: المدرسة, اسم الطالب, المحتويات التفاعلية):
per subject: المادة · الاختبارات - العدد · الاختبارات - نسبة تفاعل الطالب · الواجبات - العدد · الواجبات - نسبة تفاعل الطالب ·
الفصول الافتراضية - العدد · الفصول الافتراضية - نسبة تفاعل الطالب · غرف النقاش - العدد · غرف النقاش - نسبة تفاعل الطالب ·
المرفقات - العدد · المرفقات - نسبة تفاعل الطالب (—). «عودة خطوة للوراء» closes the drill.
Note: «الأرقام كما تظهر في شاشة التقرير الحالية. ومتوسط نسبة التفاعل يجمع وحدات مختلفة.»

### S10 إدارة الشهادات — coming soon card/chip only.

### S11 تقرير دخول الطلاب (`logins`) — group استخدام المنصة
Filters: period + date(s), «المدارس» checklist + «اختيار الكل» (allowed schools). Row per school:
المدرسة · دخول الطلاب (students logged in during range) [link → drill `users`] · عدد الطلاب النشطين (active students) ·
نسبة دخول الطلاب (bar + %). Hint «اضغط على الرقم الأزرق لعرض تفاصيله».
Drill `users` («المستخدمون: <school>», page size 100): الاسم · رقم الهوية · اسم المستخدم · الصف · الفصل ·
حالة الدخول (دخل / لم يدخل badge) · آخر نشاط (last_login_at date or —). All active students of the school,
logged-in first.

## 5. Column → source map — TEACHER reports

Teacher "load" (shared repository method, per teacher, per scope):
- المواد = distinct subject names of the teacher's schedule_periods (active schedules) ∪ subject_teacher rows.
- الصفوف = distinct section names of those classes; عدد الفصول = distinct classes; عدد الحصص = weekly
  schedule_periods count; عدد الطلاب = distinct students of those classes (ClassStudents rule).

### T1 تقرير الأداء التعليمي (`performance`) — group الأداء والتحضير
Filters: period, dates, الصف, الفصل (restrict to teachers who teach that grade/class), advanced teacher search.
Above table: «طباعة التقرير» button + line «عدد المعلمين: N · الفترة: من X إلى Y».
Columns (23 default of 28; hidden-by-default = المدرسة, رقم الهوية, اسم المستخدم, الجوال, البريد):
اسم المعلم [link → drill `subjects`] · المواد · الصفوف · عدد الفصول · عدد الحصص · عدد المواد المنشطة (distinct
subjects with ≥1 item created by him in range) · الاختبارات [link → `exams`] (exams.teacher_id, created_at in range) ·
التفاعل مع الاختبارات % (submitted student_exams ÷ (exams × class students)) · الواجبات [→ `assignments`] ·
التفاعل مع الواجبات % (submissions ÷ (assignments × class students)) · الفيديوهات [→ `videos`] (subject_contents
type=video, teacher_id) · التفاعل مع الفيديوهات % = — · المرفقات [→ `attachments`] (type=attachment) ·
التفاعل مع المرفقات % = — · الفصول الافتراضية [→ `virtual-classes`] (created_by=teacher, scheduled_at in range) ·
التفاعل مع الفصول الافتراضية % (attendees ÷ targeted students) · متوسط نسبة التفاعل (mean of available %) ·
غرف النقاش [→ `discussions`] (created_by, created_at in range) · تحضيرات الدروس [→ `preps`] (weekly_plans
is_prepared=1, week overlapping range) · عدد الطلاب · نسبة دخول الطلاب % (his students with a login in range ÷
عدد الطلاب) · آخر دخول · نسبة دخول المعلم % (school days in range with a login ÷ school days).
Totals row (sums; % = mean). Note «نسبة دخول المعلم % تُحسب كما في الشاشة الحالية من سجلات دخول المعلم.»
Drills (each: breadcrumb «<teacher> › <item>», title, «<school> · الفترة: من X إلى Y», X close):
- `subjects` «تفاصيل المعلم حسب المادة»: summary المدرسة / اسم المعلم / عدد المواد المنشطة / عدد الفصول;
  rows per subject × grade: المادة · الصف الدراسي · [الاختبارات: العدد, نسبة تفاعل الطالب] · [الواجبات: …] ·
  [تحضيرات الدروس: …] · [الفصول الافتراضية: …] · [الفيديوهات: …] · [المرفقات: …] · عدد الفصول · عدد الحصص ·
  غرف النقاش · عدد الطلاب · نسبة دخول الطلاب % · نسبة دخول المعلم %; totals row.
- `exams` «الاختبارات الالكترونية»: المادة · الصف الدراسي · المعلم · العنوان · عدد الأسئلة (exam_questions) ·
  الدرجة (total_marks) · تاريخ النشر (start_time) · اخر تعديل (updated_at) · تاريخ التسليم (end_time) ·
  التسليم المتأخر (—) · اخر معاينة (—) · ملاحظات (description) · الإجراءات (link «عرض» to admin.exams.show if route) ·
  قام بالتسليم (submitted count) · لم يسلم (class students − submitted).
- `assignments` «الواجبات الالكترونية»: المادة · الصف الدراسي · المعلم · العنوان · عدد الأسئلة (—) · الدرجة (max_score) ·
  تاريخ الانشاء · تاريخ النشر (created_at when published) · اخر تعديل · تاريخ التسليم (due_date) · التسليم المتأخر
  (allow_late_submission نعم/لا) · اخر معاينة (—) · ملاحظات · الإجراءات · قام بالتسليم · لم يسلم.
- `videos` / `attachments` «الفيديوهات» / «المرفقات»: المواد · الصفوف (—: contents are per subject) · اسم المعلم ·
  العنوان · الوصف · عدد الاعجابات (—) · اخر معاينة (—) · ملاحظات (—) · الإجراءات (open url/file route if any) ·
  اخر تعديل · تاريخ النشر.
- `virtual-classes` «الفصول الافتراضية»: filter row (العنوان text, status select الكل/مجدول/منتهي/ملغي, «بحث»):
  المعلم · المادة · الفصول · العنوان · تاريخ البدء · المدة الزمنية · المنصة · بدء المعلم (started_at or —) ·
  الحضور (link «عرض» to manage.virtual-classes.show if route) · عدد الحضور (attendees count).
- `discussions`: العنوان · المادة · الفصول · عدد المواضيع · عدد التعليقات · آخر نشاط.
- `preps` «تحضيرات الدروس»: المواد · الصفوف · اسم المعلم · العنوان (lesson_title ?? topics excerpt) · تاريخ الانشاء ·
  تاريخ النشر (prepared_at) · اخر معاينة (—) · ملاحظات · الإجراءات (link to weekly plan if route) · اخر تعديل ·
  عدد مرات النشر (—).

### T2 تقرير تحضير الدروس (`lesson-prep`)
Top: «المدارس» select (allowed schools; required — the grid is per school). Three tabs:
**المتابعة اليومية** (متابعة الحصص يومًا بيوم): date picker + «اليوم»; header «<weekday> – <hijri> هـ | <gregorian>»
(Hijri via IntlDateFormatter islamic-umalqura only if `extension_loaded('intl')`, else omit); 5 day cards Sun–Thu of
the week (name, hijri/greg date, «prepared/total», % bar; today badge «اليوم»; ‹ › week arrows); stat cards:
إجمالي الحصص · محضّرة · غير محضّرة · لم يحن موعدها · نسبة التحضير + red/green progress bar + «نسبة التحضير %X (p/t)».
Toolbar: search «ابحث باسم المعلم», chips الكل | مكتملو التحضير | لديهم حصص غير محضّرة, «تصدير Excel», «معاينة وطباعة»;
legend محضّرة (green) / غير محضّرة (red) / لم يحن موعدها (grey outline) «انقر على أي خلية لعرض تفاصيل التحضير».
Grid: # · المعلم / المادة (name + subjects) · الحصة الأولى … الحصة السابعة (max period_number) · الإنجاز «p / t».
Cell chips per scheduled period: «✓/✕ <grade> - <class>», colour by state. Click chip → popover: state badge, teacher,
«<weekday> — <hijri> | <date> — الحصة X», المادة, الفصل, and the plan title or «لا يوجد تحضير منشور لهذه الحصة في هذا التاريخ.»
Rule: a scheduled period (teacher, subject, class, date) is محضّرة when a weekly_plans row exists with that
teacher_id+subject_id+class_id, week_start_date ≤ date ≤ week_end_date, is_prepared=1; date > today → لم يحن موعدها;
else غير محضّرة. Footnote: «نسبة التحضير = الحصص المحضّرة ÷ إجمالي الحصص المجدولة. يشمل الإجمالي الحصص التي لم
يحن موعدها، ولا تُحسب هذه الحصص غير محضّرة.»
**التقرير الأسبوعي** (إحصاءات أسبوع كامل): «الأسبوع: من <hijri> إلى <hijri> (<greg> – <greg>)», ‹ السابق / هذا الأسبوع /
التالي ›, «انتقل إلى أسبوع التاريخ» date, «تصدير Excel», «معاينة وطباعة».
 Table «إحصائية الأسبوع العامة»: اليوم · التاريخ · إجمالي الحصص · المحضّرة · غير المحضّرة · لم يحن موعدها · نسبة المحضّر
 (bar) · نسبة غير المحضّر; total row «إجمالي الأسبوع».
 Table «الإحصائية التفصيلية لكل معلم» (grouped header): # · المعلم · [الحصص: الحصص, المحضّرة, غير المحضّرة, الإنجاز %] ·
 [عناصر الدرس المضافة: التهيئة, المفردات, الأهداف, الاستراتيجيات, الوسائل التعليمية, مهارات التفكير, إغلاق الدرس,
 التعلم المعكوس, الإثراءات, الواجبات, الاختبارات, الأنشطة] — element = count of the teacher's prepared plans that week
 with that field non-empty: الأهداف=objectives, الوسائل التعليمية=resources, الواجبات=homework, الاختبارات=exams,
 الأنشطة=activities; التهيئة/المفردات/الاستراتيجيات/مهارات التفكير/إغلاق الدرس/التعلم المعكوس/الإثراءات = — (no field).
 Table «نسب تفعيل العناصر في الدروس المحضّرة»: اليوم · التاريخ · الدروس المحضّرة · the same 12 element columns as % of
 prepared plans covering that day; total row.
**الإجمالي بحسب الفترة** (أعداد التحاضير لكل معلم): المدارس select, period segmented (يومي/أسبوعي/شهري/فترة مخصصة),
from/to. Selectable rows + «تذكير المعلمين بتحضير الدروس» (internal mail to selected teachers) + «عدد المحددين: N».
Columns: اسم المعلم · اسم المستخدم · رقم الهوية · المدرسة · عدد المواد · اجمالي الحصص في الجدول (weekly) ·
عدد التحاضير المضافة [→ `preps`] · عدد التحاضير المنشورة (is_prepared=1) [→ `preps`] · عدد التحاضير الغير منشورة
(is_prepared=0) [→ `preps`] · عدد التحاضير المرتبطة بمحتوى علمي (attachments json non-empty); totals row.
Note «انقر على رقم التحاضير المضافة أو المنشورة أو غير المنشورة لعرض التفاصيل.»

### T3 التقرير الاسبوعي (`weekly`)
Filters: التاريخ (week Sun–Thu containing it), الصف, الفصل, checkbox «إظهار المعلمين» → inline teacher picker
(checkbox, الاسم, رقم الهوية, اسم المستخدم, الرقم الوظيفي (employee_id), رقم الجوال, الايميل), advanced teacher search.
Line «الأسبوع: من X إلى Y». Targets: ONE expected item per teacher (subject, class) pair per week for each of
الواجبات / التحاضير / الخطة الأسبوعية / المرفقات / الفيديوهات (footnote states the rule).
Columns: اسم المعلم [→ drill `teacher`] · المواد · الصفوف · عدد الفصول · عدد الحصص للمادة بالأسبوع · عدد المواد المنشطة ·
عدد الواجبات [→ `assignments`] · نسبة تحقيق مستهدف الواجبات · عدد التحضيرات · نسبة تحقيق مستهدف التحاضير ·
الخطة الأسبوعية (weekly_plans rows of the week) · مستهدف الخطة الأسبوعية (%) · عدد المرفقات [→ `attachments`] ·
نسبة تحقيق مستهدف المرفقات · عدد الفيديوهات [→ `videos`] · نسبة تحقيق مستهدف الفيديوهات; totals row.
Drill `teacher` «التقرير الاسبوعي : <name>» (buttons تحديث الجدول / تصدير كملف Excel / عودة خطوة للوراء / إغلاق;
summary المدرسة · اسم المعلم · عدد المواد المنشطة · عدد الفصول): المادة · الصف الدراسي · عدد الحصص بالأسبوع ·
عدد الفصول للمعلم · [الواجبات: العدد, نسبة تحقيق مستهدف الواجبات] · [تحضيرات الدروس: العدد, نسبة …] ·
[الخطة الاسبوعية: العدد, مستهدف الخطة الاسبوعية] · [الفيديوهات: العدد, نسبة …] · [المرفقات: العدد, نسبة …]; totals.
Drills `assignments`/`videos`/`attachments` reuse T1's list drills for the week («<item> : <teacher>»).

### T4 تقرير الغياب (`absence`) — group الحضور والانضباط
Filters: period, dates, «نوع الغياب» غياب يوم | غياب حصة, advanced teacher search incl. «نوع العرض».
Source `teacher_attendances` (school_id scoped, deleted_at null). Row per teacher in scope:
الاسم · رقم الجوال · غياب حصة (بعذر) · غياب حصة (بدون عذر) · غياب حصة (مجموع) · عدد أيام الحضور (day rows present/late).
(day type → «غياب يوم …»). نوع العرض: الغياب فقط → مجموع>0; الحضور فقط → مجموع=0 and حضور>0.

### T5 تقرير تسجيل المعلم لغياب حصة (`period-recording`)
Filters: period, dates, «المدارس» checklist + اختيار الكل, advanced teacher search.
Row per (teacher, school): اسم المعلم (red when unrecorded>0) · اسم المستخدم · رقم الهوية · المدرسة ·
اجمالي الحصص في الجدول (due scheduled periods in range, date ≤ today) · عدد الحصص التي تم رصد الغياب (due periods with
≥1 attendances row for that class/date/period; bar) · عدد الحصص التي لم يتم رصد الغياب (difference, red); totals row.

### T6 حضور المعلمين في الفصول الافتراضية (`virtual-attendance`) — no screenshot; same shell
Filters: period, dates, advanced teacher search. Row per teacher with virtual classes in range:
اسم المعلم · المدرسة · الفصول المجدولة · الفصول المنفّذة (started_at not null or status completed) · الفصول غير المنفّذة ·
نسبة التنفيذ % · إجمالي الحضور (attendees) · آخر فصل (max scheduled_at) [count link → T1 `virtual-classes` drill].

### T7 التقرير الفردي للذين تم تقييمهم (`evaluated`) — no screenshot
Filters: period, dates, advanced teacher search. Source `evaluations` subject_type user (teachers), school scoped,
status IN (completed, approved, locked), submitted_at/updated_at in range. Row per evaluated teacher:
المعلم · المدرسة · عدد التقييمات [→ drill `evaluations`] · متوسط النسبة % · آخر تقييم (date) · آخر تقدير (grade_label).
Drill: النموذج (form title) · المقيّم · التاريخ · الدرجة (total/max) · النسبة · التقدير · الحالة · عرض (link to existing
evaluation show route if one exists).

### T8 تقرير نقاط التحفيز (`points`)
Segmented: نقاط المعلمين على مستوى المدارس | نقاط المعلمين في المدرسة («المدرسة» checklist + اختيار الكل).
- مدارس: الترتيب · المعلم · النقاط (current year) · المدرسة.
- في المدرسة: الترتيب · المعلم · رقم الهوية · المدرسة · الفصل الدراسي الحالي · العام الدراسي الحالي.

### T9 إدارة الشهادات — coming soon.

### T10 تقرير دخول المعلمين (`logins`) — like S11 for teachers.
Rows per school: المدرسة · دخول المعلمين [→ `users`] · عدد المعلمين النشطين · نسبة دخول المعلمين (bar).
Drill `users` («المستخدمون: <school>», 1000/page): الاسم · اسم المستخدم · رقم الهوية · التخصص (specialization) ·
رقم الجوال · آخر نشاط — teachers who logged in during the range.

## 6. Parent / teacher messages (internal mail)
Dialog «إرسال رسالة <الغياب|الحضور|التأخير> لأولياء الأمور»: «عدد السجلات المحددة: N», «الإرسال إلى» ☐ أولياء الأمور
☐ الطلاب, «قناة الإرسال» ☑ البريد الداخلي, grey note «الرسائل النصية (SMS) غير متاحة لهذه المدرسة حاليًا.»,
«ستُفتح صفحة المعاينة لمراجعة الرسائل قبل الإرسال الفعلي.», buttons «تأكيد ومتابعة للمعاينة» / «إلغاء».
Preview step (same modal, second pane): editable subject + body (default Arabic text with {student} {date} {class}
{status}), recipients list (student → parents with can_receive_notifications), «إرسال» / «رجوع».
Send: one InternalMail per student (school_id = student's school, sender = auth user, related_student_id,
subject/body rendered) + internal_mail_recipients rows for chosen audiences (use the Mail module's existing
recipient-sync path/repository, not raw inserts if a method exists). For attendance rows mark notified_parent=1.
Server re-resolves every posted record/student id inside scope; ids outside scope are dropped.
ActivityLog::log('reports_center.message', …). Teacher reminder (T2) = same send with teachers as recipients
and body «تذكير بتحضير الدروس…». Never send during live verification.

## 7. Known gaps (no source in ViewClass) — shown as «—», listed on the card
per-student/per-teacher interaction with videos/attachments/contents (no view log); likes; «اخر معاينة»; «عدد مرات النشر»;
«التسليم المتأخر» for exams; lesson elements التهيئة/المفردات/الاستراتيجيات/مهارات التفكير/إغلاق الدرس/التعلم المعكوس/الإثراءات;
attendance status «استئذان»; login counts before this release (only last login date existed); weekly targets are a
stated rule (one per class-subject per week), not configured values; certificates management = coming soon.
