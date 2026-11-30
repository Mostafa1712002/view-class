<?php

return [
    // Page chrome
    'breadcrumb_home' => 'الرئيسية',
    'breadcrumb_subjects' => 'إدارة المواد',
    'page_title' => 'بنك الأسئلة',

    // KPIs
    'kpi_total' => 'إجمالي البنوك',
    'kpi_public' => 'بنوك عامة',
    'kpi_private' => 'بنوك خاصة',
    'kpi_active' => 'بنوك مفعّلة',

    // Toolbar / buttons
    'add' => 'إضافة بنك',
    'open_library' => 'مكتبة البنوك',
    'search_engine' => 'محرّك البحث',
    'search_hint' => 'ابحث باسم البنك بالعربي أو الإنجليزي',
    'reset' => 'إلغاء التصفية',
    'count_pill' => 'النتائج',

    // Filters
    'filter_visibility' => 'نوع البنك',
    'filter_status' => 'الحالة',
    'filter_source' => 'المصدر',
    'filter_subject' => 'المادة',
    'filter_grade' => 'الصف',
    'filter_creator' => 'المنشئ',
    'filter_all' => 'الكل',

    // Columns
    'col_name' => 'الاسم',
    'col_visibility' => 'النوع',
    'col_school' => 'المدرسة',
    'col_subject' => 'المادة',
    'col_grade' => 'الصف',
    'col_creator' => 'منشئ المحتوى',
    'col_questions_count' => 'عدد الأسئلة',
    'col_status' => 'الحالة',
    'col_source' => 'المصدر',
    'col_created_at' => 'تاريخ الإنشاء',
    'col_actions' => 'التحكم',

    // Visibility
    'visibility_public' => 'عام',
    'visibility_private' => 'خاص',
    'visibility_public_hint' => 'متاح للمنصة بالكامل أو لأكثر من مدرسة',
    'visibility_private_hint' => 'مرتبط بجهة واحدة فقط',
    'school_platform' => 'عام على المنصة',
    'school_shared' => 'مشترك مع :count مدرسة',

    // Status
    'status_active' => 'مفعّل',
    'status_inactive' => 'غير مفعّل',
    'status_under_review' => 'قيد المراجعة',
    'status_archived' => 'مؤرشف',

    // Source
    'source_manual'       => 'داخلي',
    'source_al_awwal'     => 'الأول بلس',
    'source_library'      => 'مكتبة بنوك',
    'source_import'       => 'استيراد Excel',
    'source_ana_qudurat'  => 'أنا والقدرات (قديم)',

    // Category (classification)
    'category_school' => 'مدرسي',
    'category_qudurat' => 'قدرات',
    'category_verbal' => 'لفظي',
    'category_quantitative' => 'كمي',
    'category_speed_reading' => 'قراءة سريعة',
    'category_none' => 'بدون تصنيف',

    // Grade levels (numeric labels)
    'grade_any' => 'غير محدد',
    'grades' => [
        1 => 'الأول الابتدائي',
        2 => 'الثاني الابتدائي',
        3 => 'الثالث الابتدائي',
        4 => 'الرابع الابتدائي',
        5 => 'الخامس الابتدائي',
        6 => 'السادس الابتدائي',
        7 => 'الأول المتوسط',
        8 => 'الثاني المتوسط',
        9 => 'الثالث المتوسط',
        10 => 'الأول الثانوي',
        11 => 'الثاني الثانوي',
        12 => 'الثالث الثانوي',
    ],

    // Form sections
    'form' => [
        'section_basic' => 'البيانات الأساسية',
        'section_sharing' => 'مشاركة البنك مع المدارس',
        'section_education' => 'الربط التعليمي',
        'section_permissions' => 'الصلاحيات',
        'is_owner_bank' => 'بنك الأول بلس (خاص بالمالك)',
        'is_owner_bank_hint' => 'بنك يملكه المالك ولا يُنسخ منه إلا بموافقته؛ لا يظهر للمدارس كبنك عام.',
        'section_future' => 'إعدادات الربط المستقبلي',
        'sharing_hint' => 'حدّد المدارس التي يمكنها رؤية هذا البنك العام',
        'sharing_empty_means_all' => 'إذا لم تحدد أي مدرسة، يصبح البنك متاحًا لكل المدارس على المنصة.',
        'exportable' => 'قابل للتصدير',
        'external_platform' => 'اسم المنصة الخارجية',
        'external_platform_hint' => 'مثال: al_awwal',
        'name_ar' => 'اسم البنك (عربي)',
        'name_en' => 'اسم البنك (إنجليزي)',
        'description' => 'وصف مختصر للبنك',
        'subject_for_bank' => 'المادة الدراسية',
        'visibility' => 'نوع البنك',
        'status' => 'حالة البنك',
        'source' => 'مصدر البنك',
        'grade_level' => 'الصف الدراسي',
        'category_type' => 'تصنيف المحتوى',
        'subjects' => 'المواد المرتبطة',
        'editors' => 'المعلمون المسموح لهم بإضافة الأسئلة',
        'viewers' => 'المعلمون المسموح لهم بالاطلاع فقط',
        'role_none' => 'لا أحد',
        'role_viewer' => 'اطلاع فقط',
        'role_editor' => 'إضافة وتعديل',
        'is_ana_qudurat_linkable' => 'قابل للربط مستقبلًا بمنصة أنا والقدرات',
        'is_al_awwal_linkable' => 'قابل للربط بمنصة الأول',
        'save' => 'حفظ',
        'cancel' => 'إلغاء',
    ],

    // Actions
    'action_view_questions' => 'عرض الأسئلة',
    'action_edit' => 'تعديل البنك',
    'action_delete' => 'حذف البنك',
    'action_more' => 'إجراءات أخرى',
    'action_copy' => 'نسخ البنك',
    'action_archive' => 'أرشفة البنك',
    'action_approve' => 'اعتماد البنك',
    'action_promote' => 'ترقية إلى عام',
    'action_copy_to_school' => 'نسخ إلى مدرستي',

    // Confirmations
    'confirm_delete' => 'هل أنت متأكد من حذف هذا البنك؟',
    'confirm_approve' => 'هل تريد اعتماد هذا البنك وجعله نشطًا؟',
    'confirm_promote' => 'هل تريد ترقية هذا البنك إلى بنك عام متاح لجميع المدارس؟',
    'confirm_copy_to_school' => 'هل تريد نسخ الأسئلة المعتمدة من هذا البنك العام إلى مدرستك؟',

    // Tab labels
    'tab_all' => 'الكل',
    'tab_general' => 'عام',
    'tab_private' => 'خاص',
    'tab_owner' => 'الأول بلس',
    'tab_under_review' => 'قيد المراجعة',

    // Column labels
    'col_category' => 'التصنيف',
    'col_linkable' => 'قابل للربط',

    // Scope display
    'scope_company' => 'عام',
    'scope_school' => 'خاص',
    'scope_owner' => 'الأول بلس',

    // Approval notice
    'notice_general_approved_only' => 'تظهر للمدارس الأسئلة المعتمدة فقط من البنوك العامة.',

    // Errors / gates
    'error_general_forbidden' => 'لا يمكنك إنشاء أو تعديل بنوك عامة. هذه العملية مخصصة لمدير المدرسة أو المدير العام فقط.',

    // Empty states
    'empty_title' => 'لا توجد بنوك أسئلة بعد',
    'empty_sub' => 'ابدأ بإضافة أول بنك أسئلة من زر "إضافة بنك"',
    'empty_filtered' => 'لا توجد نتائج مطابقة لعوامل التصفية الحالية',

    // Flash messages (re-declared locally so this module is self-contained)
    'flash_created' => 'تم إنشاء بنك الأسئلة بنجاح',
    'flash_updated' => 'تم تحديث بنك الأسئلة بنجاح',
    'flash_deleted' => 'تم حذف بنك الأسئلة',
    'flash_approved' => 'تم اعتماد البنك بنجاح وأصبح نشطًا',
    'flash_promoted' => 'تم ترقية البنك إلى بنك عام بنجاح',
    'flash_copied' => 'تم نسخ الأسئلة المعتمدة إلى بنك جديد في مدرستك',

    // Titles
    'create_title' => 'إنشاء بنك أسئلة جديد',
    'edit_title' => 'تعديل بنك الأسئلة',

    // Subject-driven name
    'subject_for_bank' => 'المادة الدراسية',
    'name_auto_hint' => 'سيتم تسمية البنك تلقائيًا باسم المادة',

    // Batch create
    'batch_create_title' => 'إنشاء بنوك أسئلة دفعة واحدة',
    'batch_create_link' => 'إنشاء دفعة واحدة',
    'batch_grade' => 'الصف الدراسي',
    'batch_term' => 'الفصل الدراسي',
    'batch_subjects' => 'المواد (اختر أكثر من مادة)',
    'batch_preview_count' => 'سيتم إنشاء :count بنك أسئلة',
    'batch_preview_single' => 'سيتم إنشاء بنك أسئلة واحد',
    'batch_submit' => 'إنشاء البنوك',
    'batch_skip_existing' => 'تخطي البنك إذا كان موجودًا مسبقًا لنفس المادة والصف والفصل',
    'batch_view_existing' => 'عرض البنك الموجود',
    'batch_duplicate_warning' => 'يوجد بنك أسئلة لهذه المادة والصف والفصل الدراسي داخل هذا النطاق — سيتم تخطيه.',
    'batch_created_success' => 'تم إنشاء :count بنك أسئلة بنجاح',
    'batch_created_partial' => 'تم إنشاء :created بنك وتم تخطي :skipped بنك موجود مسبقًا',
    'batch_term_placeholder' => 'مثال: الفصل الأول 2025/2026',
    'awwal_plus_write_forbidden' => 'لا تملك مدرستك صلاحية الإضافة أو التعديل في بنوك الأول بلس.',
    'awwal_plus_settings' => [
        'title' => 'صلاحيات الأول بلس',
        'schools' => 'المدارس المسموح لها بإضافة أسئلة في الأول بلس',
        'schools_hint' => 'يمكن للمدارس المحددة إضافة الأسئلة وتعديل الأسئلة التي أضافها مستخدموها.',
        'school_search' => 'ابحث باسم المدرسة أو الشركة التعليمية',
        'company' => 'الشركة التعليمية',
        'allowed' => 'مسموح لها بالإضافة',
        'reviewers' => 'مراجعو أسئلة الأول بلس',
        'reviewers_hint' => 'يملك مدير النظام صلاحية المراجعة دائمًا. يمكنك منحها لموظفين آخرين هنا.',
        'save' => 'حفظ',
        'schools_saved' => 'تم حفظ صلاحيات المدارس.',
        'reviewers_saved' => 'تم حفظ مراجعي الأول بلس.',
    ],
    'awwal_plus_review' => [
        'search' => 'نص السؤال أو رمزه',
        'filter' => 'تصفية',
        'clear' => 'مسح التصفية',
        'type' => 'نوع السؤال',
        'bank' => 'بنك الأسئلة',
        'copied_filter' => 'حالة النسخ',
        'not_copied' => 'لم يُنسخ بعد',
        'copied_badge' => 'منسوخ',
        'select_all' => 'تحديد الكل',
        'select_question' => 'تحديد السؤال',
        'destination' => 'البنك المستهدف',
        'pick_destination' => 'اختر بنكًا',
        'copy' => 'نسخ إلى الأول بلس',
        'empty_destinations' => 'أنشئ أولًا بنك أسئلة من نوع «الأول بلس» لتتمكن من نسخ الأسئلة إليه.',
        'invalid_destination' => 'اختر بنكًا من بنوك الأول بلس المتاحة للنسخ.',
        'copied' => 'عدد الأسئلة المنسوخة إلى «:bank»: :copied.',
        'skipped_duplicates' => 'أسئلة نُسخت إلى هذا البنك من قبل فتم تخطيها: :dup.',
        'skipped_passages' => 'أسئلة قطع لا تُنسخ منفردة فتم تخطيها: :passage.',
        'preview' => 'معاينة',
        'loading' => 'جارٍ تحميل المعاينة…',
        'preview_error' => 'تعذر تحميل المعاينة.',
        'close' => 'إغلاق',
    ],

    'owner_review_title' => 'مراجعة أسئلة المدارس',
    'owner_review_hint' => 'اختر أسئلة من بنوك المدارس لنسخها إلى الأول بلس.',
    'owner_review_empty' => 'لا توجد أسئلة تطابق التصفية.',
    'owner_review_view' => 'عرض الأسئلة',
    'filter_school' => 'المدرسة',
    'filter_all_schools' => 'كل المدارس',
    'col_questions' => 'الأسئلة',
    'access_requests_title' => 'طلبات الوصول لبنوك الأول بلس',
    'access_requests_empty' => 'لا توجد طلبات.',
    'access_req_bank' => 'البنك',
    'access_req_by' => 'مقدّم الطلب',
    'access_req_status' => 'الحالة',
    'access_status_pending' => 'قيد الانتظار',
    'access_status_approved' => 'مقبول',
    'access_status_rejected' => 'مرفوض',
    'access_approve' => 'قبول',
    'access_reject' => 'رفض',
    'access_pending' => 'بانتظار الموافقة',
    'action_request_access' => 'طلب الوصول',
    'action_copy_from_owner' => 'نسخ إلى مدرستي',
    'access_only_owner' => 'الطلب متاح فقط لبنوك الأول بلس.',
    'access_not_granted' => 'لم تتم الموافقة على وصولك لهذا البنك بعد.',
    'flash_access_requested' => 'تم إرسال طلب الوصول، بانتظار موافقة المالك.',
    'flash_access_decided' => 'تم تحديث حالة الطلب.',
    'flash_questions_copied' => 'تم نسخ :count سؤالًا إلى «:bank».',
    'copy_dest_invalid' => 'وجهة النسخ يجب أن تكون بنكًا عامًا أو بنك الأول بلس.',
    'promote_pick_dest' => 'اختر بنك الوجهة',
    'promote_selected' => 'نقل الأسئلة المحددة',
    'promote_none_selected' => 'لم تحدد أي أسئلة.',
    'notify_request_title' => 'طلب وصول لبنك أسئلة',
    'notify_request_body' => 'طلبت مدرسة «:school» الوصول إلى بنك «:bank».',
    'notify_decided_title' => 'تحديث طلب الوصول',
    'notify_approved_body' => 'تمت الموافقة على وصولك لبنك «:bank».',
    'notify_rejected_body' => 'تم رفض طلب وصولك لبنك «:bank».',
];
