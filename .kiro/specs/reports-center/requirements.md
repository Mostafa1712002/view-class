# Requirements: مركز التقارير (Reports Center)

Trello card WERy51sr «انشاء قسم مركز تقارير» (board فيوكلاس, Mohamed Farouk, 2026-11-29).
Source of truth: Drive folder 199CtBYaVWvsGCTF7f9PoksmEZZNyl6M0 (57 screenshots, local copy
`~/Downloads/viewclass-reports-spec/`). The screenshots come from another platform; every column is
mapped to a real ViewClass source in `design.md` — columns with no source show «—» and are listed
there, never zero-filled.

## US-001 — Sidebar entry
WHEN a staff user opens the sidebar section «الدعم والتقارير» THE SYSTEM SHALL show a group
«مركز التقارير» directly above «التقارير», with two items: «تقارير الطلاب» and «تقارير المعلمين».
Visibility = same rule as «التقارير» (`$canViewReports`).

## US-002 — Landing pages
WHEN the user opens تقارير الطلاب / تقارير المعلمين THE SYSTEM SHALL show breadcrumb, title,
«N تقريرًا في 4 مجموعات. اختر البطاقة لفتح التقرير», a two-tab switch (students/teachers), group
filter chips with counts (الكل + each group), «تقاريري المثبتة» box, and grouped report cards
(icon, title, one-line description, pin button). Cards marked «قريبًا» are disabled.

## US-003 — Report page shell
WHEN a report card is opened THE SYSTEM SHALL show: back arrow, title, description, «تثبيت» toggle,
sibling-report chips of the same group, the report's filter box, «عرض التقرير», optional
«بحث متقدم عن طالب/معلم محدد» expander, and an empty state «لم تُعرض النتائج بعد» until the report runs.

## US-004 — Results table toolbar (all reports)
THE SYSTEM SHALL give every results table: search in results, column chooser (shown/total),
rows-per-page, per-column filter row, export (Excel-compatible CSV), print, save layout (per user,
server-side), restore default, layout state label, sortable headers, pagination
(«عرض 1 إلى 25 من أصل N», السابق/التالي, صفحة x من y), optional totals row «المجموع», clickable
blue numbers that open a drill-down panel under the table (own toolbar + «إغلاق»).

## US-005 — Student reports (11 cards, 4 groups)
الحضور والغياب: تقرير الغياب، تقرير الحضور، تقرير الغيابات المجمع، قائمة غياب الطلاب، تقرير التأخير،
تقرير حالة الحضور. السلوك والتحفيز: تقرير السلوك، تقرير نقاط التحفيز. الأداء التعليمي: تقرير الأداء
التعليمي، إدارة الشهادات (قريبًا). استخدام المنصة: تقرير دخول الطلاب.

## US-006 — Teacher reports (10 cards, 4 groups)
الأداء والتحضير: تقرير الأداء التعليمي، تقرير تحضير الدروس، التقرير الأسبوعي. الحضور والانضباط:
تقرير الغياب، تقرير تسجيل المعلم لغياب حصة، حضور المعلمين في الفصول الافتراضية. التقييم والتحفيز:
التقرير الفردي للذين تم تقييمهم، تقرير نقاط التحفيز، إدارة الشهادات (قريبًا). استخدام المنصة:
تقرير دخول المعلمين.

## US-007 — Parent messages from attendance reports
WHEN rows are selected in الغياب / الحضور / التأخير and the user clicks «إرسال رسالة … لأولياء الأمور»
THE SYSTEM SHALL open a dialog (count, send to أولياء الأمور/الطلاب, channel البريد الداخلي, SMS note)
→ preview step → send as internal mail. Gated by `attendance.notify_parent`.

## US-008 — Login tracking
WHEN any user logs in (web or API) THE SYSTEM SHALL write an `activity_logs` row action=`login`
so login reports can count logins per period. History before deploy = `users.last_login_at` only.

## NFR
- Security: every query scoped by `scopedSchoolId()` (null only for super-admin); school checklists
  limited to allowed schools; every drill-down re-checks scope on the id it receives.
- Performance: range aggregates are grouped SQL, never per-student loops; result cap 5,000 rows.
- Locales: ar + en strings in `lang/{ar,en}/reports_center.php`.
