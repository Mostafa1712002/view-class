<?php

return [
    // Page titles
    'title'              => 'الشهادات',
    'issue'              => 'إصدار شهادة',
    'admin_title'        => 'إدارة الشهادات',
    'my_title'           => 'شهاداتي',
    'breadcrumb_home'    => 'الرئيسية',
    'breadcrumb_index'   => 'الشهادات',
    'breadcrumb_create'  => 'إصدار شهادة جديدة',
    'breadcrumb_edit'    => 'تعديل الشهادة',

    // Types
    'types' => [
        'thanks'        => 'شكر',
        'appreciation'  => 'تقدير',
        'general'       => 'عام',
        'grades'        => 'إشعار درجات',
        // Legacy type values kept so old certificates still display.
        'student'       => 'طالب',
        'teacher'       => 'معلم',
        'training'      => 'تدريب',
    ],

    // Statuses
    'status' => [
        'draft'     => 'مسودة',
        'published' => 'منشورة',
    ],

    // Rendered PDF labels
    'pdf' => [
        'presented_to' => 'تُمنح هذه الشهادة إلى',
        'signature'    => 'التوقيع',
        'seal'         => 'شهادة',
        'manager'      => 'مدير المدرسة',
        'agent'        => 'وكيل المدرسة',
        'complex_manager' => 'مدير المجمع',
    ],

    // Fields
    'fields' => [
        'agent'            => 'الوكيل المطبوع على الشهادة',
        'agent_default'    => 'وكيل المدرسة الافتراضي',
        'agent_none'       => 'بدون وكيل (لا يُطبع)',
        'agents'           => 'الوكلاء المطبوعون على الشهادة',
        'agents_hint'      => 'حدّد وكيلًا واحدًا أو أكثر، أو ألغِ تحديد الجميع حتى لا يُطبع أي وكيل.',
        'agents_empty'     => 'لا يوجد وكلاء مرتبطون بهذه المدرسة. اربطهم من صفحة تعديل المدرسة (حقل «وكلاء المدرسة»).',
        'agents_no_school' => 'اختر المدرسة من الشريط العلوي لتحديد الوكلاء، وإلا فسيُطبع الوكلاء الافتراضيون لمدرسة الطالب.',
        'type'             => 'نوع الشهادة',
        'title'            => 'عنوان الشهادة',
        'recipient'        => 'المستلم',
        'issued_by'        => 'أُصدرت من قِبَل',
        'issue_date'       => 'تاريخ الإصدار',
        'status'           => 'الحالة',
        'note'             => 'ملاحظات',
        'file'             => 'ملف الشهادة (PDF أو صورة)',
        'actions'          => 'إجراءات',
        'school'           => 'المدرسة',
        'grade'            => 'الصف',
        'template'         => 'التصميم',
        'progress'         => 'نسبة التنفيذ',
        'students'         => 'الطلاب',
        'signer_name'      => 'اسم الموقّع',
    ],

    // Design / signature block
    'design' => [
        'signature'           => 'التوقيع والتصميم',
        'signature_type'      => 'نوع التوقيع',
        'signature_manual'    => 'يدوي',
        'signature_file'      => 'من ملف',
        'signature_clear'     => 'مسح',
        'signature_draw_hint' => 'ارسم التوقيع في المربع أدناه.',
        'logo'                => 'الشعار',
        'stamp'               => 'الختم',
        'keep_background'     => 'إلغاء إزالة الخلفية',
        'keep_background_hint' => 'يُزال لون الخلفية الأبيض/المربّعات تلقائياً من الختم والتوقيع. علّم هنا لاستخدام الصورة كما رُفعت.',
        'image_hint'          => 'الصيغ: jpg, jpeg, png, webp — أقل من 1.5 ميجا — الأبعاد المفضلة للخلفية 3508×2479.',
        'body'                => 'محتوى الشهادة (نص حر)',
        'bold'                => 'عريض',
        'italic'              => 'مائل',
        'underline'           => 'تسطير',
    ],

    // Grades table (appreciation / grades certificates)
    'grades_table' => [
        'subject' => 'المادة',
        'score'   => 'الدرجة',
        'label'   => 'التقدير',
    ],

    // Actions
    'actions' => [
        'publish'   => 'نشر',
        'edit'      => 'تعديل',
        'delete'    => 'حذف',
        'download'  => 'تحميل',
        'create'    => 'إصدار شهادة',
        'save'      => 'حفظ',
        'cancel'    => 'إلغاء',
    ],

    // Filters
    'filter_type'   => 'نوع الشهادة',
    'filter_q'      => 'بحث (العنوان / المستلم)',
    'filter_all'    => 'الكل',
    'filter_apply'  => 'بحث',
    'filter_reset'  => 'إعادة تعيين',

    // Flash messages
    'flash' => [
        'created'   => 'تم إصدار الشهادة بنجاح.',
        'updated'   => 'تم تحديث الشهادة بنجاح.',
        'published' => 'تم نشر الشهادة بنجاح.',
        'deleted'   => 'تم حذف الشهادة بنجاح.',
        'issued'    => 'تم إصدار :count شهادة بنجاح.',
    ],

    // Design templates
    'tpl' => [
        'index_title'   => 'قوالب التصاميم',
        'create_title'  => 'إضافة قالب تصميم',
        'edit_title'    => 'تعديل قالب تصميم',
        'back'          => 'عودة',
        'add'           => 'إضافة +',
        'name'          => 'اسم التصميم',
        'type'          => 'التصميم / النوع',
        'orientation'   => 'شكل العرض',
        'background'    => 'الخلفية',
        'background_hint' => 'الصيغ: jpg, jpeg, png, webp — الحجم أقل من 1.5 ميجا — الأبعاد المفضلة 3508×2479.',
        'text_color'    => 'لون النص',
        'name_color'    => 'لون الاسم',
        'lines'         => 'محتوى الشهادة (حتى 5 أسطر)',
        'line'          => 'السطر',
        'insert'        => 'إدراج',
        'created_at'    => 'تاريخ الإنشاء',
        'creator'       => 'أنشأها',
        'empty'         => 'لا توجد قوالب تصميم بعد.',
        'preview_image' => 'معاينة الصورة',
        'no_background' => 'بدون خلفية',
        'dimension_warning' => 'تنبيه: الأبعاد المفضلة هي :w×:h بكسل، بينما الصورة المرفوعة :aw×:ah — تم الحفظ مع ذلك.',
        'dimension_warning_client' => 'تنبيه: يُفضّل أن تكون أبعاد الخلفية 3508×2479 بكسل، بينما الصورة المختارة :dims — يمكنك المتابعة.',
        'types' => [
            'thanks'       => 'شكر',
            'appreciation' => 'شكر',
            'recognition'  => 'تقدير',
            'general'      => 'عام',
            'grades'       => 'إشعار درجات',
            'grades_notice'=> 'إشعار درجات',
        ],
        'orientations' => [
            'landscape' => 'أفقي',
            'portrait'  => 'رأسي',
        ],
        'placeholders' => [
            'student_name' => 'اسم الطالب',
            'school'       => 'المدرسة',
            'grade'        => 'الصف',
            'date'         => 'التاريخ',
        ],
        'flash' => [
            'created' => 'تم إضافة قالب التصميم بنجاح.',
            'updated' => 'تم تحديث قالب التصميم بنجاح.',
            'deleted' => 'تم حذف قالب التصميم بنجاح.',
        ],
    ],

    'layout' => [
        'heading' => 'أماكن الأسماء والشعارات',
        'enable' => 'تفعيل التصميم بالأماكن المخصصة',
        'default' => 'التصميم الافتراضي',
        'preview_pdf' => 'معاينة PDF',
        'preview_title' => 'عنوان الشهادة في المعاينة',
        'stage' => 'معاينة أماكن العناصر',
        'confirm_preset' => 'هل تريد استبدال تعديلاتك بالتصميم المختار؟',
        'extra_logo' => 'شعار إضافي (مثل شعار الوزارة)',
        'upload_hint' => 'صيغ JPG وJPEG وPNG وWEBP، بحد أقصى ١ ميغابايت.',
        'show' => 'إظهار',
        'x' => 'الموضع الأفقي من اليسار (%)',
        'y' => 'الموضع الرأسي من الأعلى (%)',
        'w' => 'العرض (%)',
        'size' => 'حجم الخط (نقطة)',
        'color' => 'اللون',
        'align' => 'المحاذاة',
        'bold' => 'خط عريض',
        'watermark' => 'إظهار شعار المدرسة كعلامة مائية',
        'add_signatory' => 'إضافة موقّع',
        'remove_signatory' => 'إزالة الموقّع',
        'signatory_title' => 'المسمى الوظيفي',
        'signatory_name' => 'اسم الموقّع',
        'tokens_hint' => 'المتغيرات المتاحة في النصوص وأسماء الموقّعين',
        'name_prefix' => 'النص المصاحب لاسم المستلم',
        'date_prefix' => 'النص قبل التاريخ',
        'presets' => [
            'classic' => 'كلاسيكي',
            'side_banner' => 'الشريط الجانبي',
            'official' => 'رسمي',
            'floral' => 'زهور',
            'custom' => 'مخصص',
        ],
        'descriptions' => [
            'classic' => 'شعار واسم في الوسط، وتوقيعان يتوسطهما الختم.',
            'side_banner' => 'عنوان يمين الصفحة وشعار يسارها، مع اسم باللون الأحمر.',
            'official' => 'ترويسة وشعاران في الأعلى، وخمسة موقّعين في الأسفل.',
            'floral' => 'شعارات يسار العنوان، وثلاثة موقّعين وتاريخ في الأسفل.',
        ],
        'elements' => [
            'header' => 'الترويسة',
            'title' => 'عنوان الشهادة',
            'intro' => 'المقدمة',
            'recipient' => 'اسم المستلم',
            'body' => 'محتوى الشهادة',
            'closing' => 'الخاتمة',
            'school_name' => 'اسم المدرسة',
            'date' => 'التاريخ',
            'signatories' => 'الموقّعون',
            'school_logo' => 'شعار المدرسة',
            'platform_logo' => 'شعار المنصة',
            'extra_logo' => 'الشعار الإضافي',
            'signature' => 'التوقيع',
            'stamp' => 'الختم',
        ],
        'alignments' => [
            'right' => 'يمين',
            'center' => 'وسط',
            'left' => 'يسار',
        ],
        'placeholders' => [
            'manager' => 'مدير المدرسة',
            'agent' => 'وكيل المدرسة',
            'complex_manager' => 'مدير المجمع',
            'signer_name' => 'اسم الموقّع',
        ],
        'samples' => [
            'title' => 'شهادة شكر وتقدير',
            'student_name' => 'اسم المستلم',
            'school' => 'اسم المدرسة',
            'grade' => 'الصف',
            'manager' => 'اسم مدير المدرسة',
            'agent' => 'اسم الوكيل',
            'complex_manager' => 'اسم مدير المجمع',
            'signer_name' => 'اسم الموقّع',
        ],
    ],

    // Issue (template-based)
    'issue_page' => [
        'title'        => 'إصدار شهادات',
        'subtitle'     => 'اختر القالب والطلاب لإصدار الشهادات (فردي أو جماعي).',
        'select_template' => 'اختر التصميم',
        'select_students' => 'اختر الطلاب',
        'select_all'   => 'تحديد الكل',
        'no_templates' => 'لا توجد قوالب تصميم — أضف قالبًا أولًا.',
        'submit'       => 'إصدار الشهادات',
    ],

    // Preview / send
    'preview_page' => [
        'title'        => 'معاينة الشهادة',
        'student'      => 'اسم الطالب',
        'link'         => 'رابط الشهادة',
        'copy'         => 'نسخ الرابط',
        'view'         => 'عرض',
        'send'         => 'إرسال',
        'open_pdf'     => 'فتح ملف الـ PDF',
    ],
    'send_page' => [
        'title'        => 'إرسال الشهادة',
        'channels'     => 'قنوات الإرسال',
        'sms'          => 'رسائل نصية',
        'in_platform'  => 'داخل المنصة',
        'email'        => 'البريد الإلكتروني',
        'whatsapp'     => 'واتساب',
        'default_message' => 'عزيزي ولي أمر :student، يمكنكم الاطلاع على شهادة الطالب من خلال الرابط التالي: :link',
        'note'         => 'قنوات الإرسال تعتمد على وحدات المراسلة الحالية (رسائل/واتساب/بريد) وستُفعّل في بطاقة لاحقة.',
        'message'      => 'نص الرسالة',
        'submit'       => 'إرسال',
        'copy_link'    => 'نسخ الرابط',
        'sent_summary' => 'تم الإرسال عبر: :channels',
    ],

    // Buttons on index
    'templates_btn' => 'قوالب التصاميم',
    'issue_btn'     => 'إصدار شهادة +',
    'refresh'       => 'تحديث',

    // Empty states
    'empty' => 'لا توجد شهادات بعد.',
    'empty_my' => 'لا توجد شهادات مرتبطة بحسابك.',

    // Confirm messages
    'confirm_publish' => 'هل تريد نشر هذه الشهادة؟',
    'confirm_delete'  => 'هل تريد حذف هذه الشهادة نهائيًا؟',

    // Choose placeholder
    'choose_type'      => 'اختر نوع الشهادة',
    'choose_status'    => 'اختر الحالة',
    'choose_recipient' => 'اختر المستلم',
];
