<?php

return [
    // Page titles
    'title'              => 'Certificates',
    'issue'              => 'Issue Certificate',
    'admin_title'        => 'Manage Certificates',
    'my_title'           => 'My Certificates',
    'breadcrumb_home'    => 'Home',
    'breadcrumb_index'   => 'Certificates',
    'breadcrumb_create'  => 'Issue New Certificate',
    'breadcrumb_edit'    => 'Edit Certificate',

    // Types
    'types' => [
        'thanks'        => 'Thanks',
        'appreciation'  => 'Appreciation',
        'general'       => 'General',
        'grades'        => 'Grades Notice',
        // Legacy type values kept so old certificates still display.
        'student'       => 'Student',
        'teacher'       => 'Teacher',
        'training'      => 'Training',
    ],

    // Statuses
    'status' => [
        'draft'     => 'Draft',
        'published' => 'Published',
    ],

    // Rendered PDF labels
    'pdf' => [
        'presented_to' => 'This certificate is presented to',
        'signature'    => 'Signature',
        'seal'         => 'Certificate',
        'manager'      => 'School manager',
        'agent'        => 'Vice principal',
        'complex_manager' => 'Complex manager',
    ],

    // Fields
    'fields' => [
        'agent'            => 'Agent printed on the certificate',
        'agent_default'    => 'School default agent',
        'agent_none'       => 'No agent (do not print)',
        'agents'           => 'Vice principals printed on the certificate',
        'agents_hint'      => 'Tick one or more, or untick all to print none.',
        'agents_empty'     => 'No vice principals are linked to this school — link them from the school edit form.',
        'agents_no_school' => 'Pick a school in the top bar to choose vice principals; otherwise the student school defaults are printed.',
        'type'             => 'Certificate Type',
        'title'            => 'Certificate Title',
        'recipient'        => 'Recipient',
        'issued_by'        => 'Issued By',
        'issue_date'       => 'Issue Date',
        'status'           => 'Status',
        'note'             => 'Notes',
        'file'             => 'Certificate File (PDF or image)',
        'actions'          => 'Actions',
        'school'           => 'School',
        'grade'            => 'Grade',
        'template'         => 'Template',
        'progress'         => 'Progress',
        'students'         => 'Students',
        'signer_name'      => 'Signer Name',
    ],

    // Design / signature block
    'design' => [
        'signature'           => 'Signature & Design',
        'signature_type'      => 'Signature Type',
        'signature_manual'    => 'Manual',
        'signature_file'      => 'From File',
        'signature_clear'     => 'Clear',
        'signature_draw_hint' => 'Draw the signature in the box below.',
        'logo'                => 'Logo',
        'stamp'               => 'Stamp',
        'keep_background'     => 'Keep original background',
        'keep_background_hint' => 'White or checkerboard backgrounds are removed automatically from stamps and signatures. Check this box to use the image as uploaded.',
        'image_hint'          => 'Formats: jpg, jpeg, png, webp — under 1.5 MB — preferred background size 3508×2479.',
        'body'                => 'Certificate Body (free text)',
        'bold'                => 'Bold',
        'italic'              => 'Italic',
        'underline'           => 'Underline',
    ],

    // Grades table (appreciation / grades certificates)
    'grades_table' => [
        'subject' => 'Subject',
        'score'   => 'Score',
        'label'   => 'Grade',
    ],

    // Actions
    'actions' => [
        'publish'   => 'Publish',
        'edit'      => 'Edit',
        'delete'    => 'Delete',
        'download'  => 'Download',
        'create'    => 'Issue Certificate',
        'save'      => 'Save',
        'cancel'    => 'Cancel',
    ],

    // Filters
    'filter_type'   => 'Certificate Type',
    'filter_q'      => 'Search (title / recipient)',
    'filter_all'    => 'All',
    'filter_apply'  => 'Search',
    'filter_reset'  => 'Reset',

    // Flash messages
    'flash' => [
        'created'   => 'Certificate issued successfully.',
        'updated'   => 'Certificate updated successfully.',
        'published' => 'Certificate published successfully.',
        'deleted'   => 'Certificate deleted successfully.',
        'issued'    => ':count certificate(s) issued successfully.',
    ],

    // Design templates
    'tpl' => [
        'index_title'   => 'Design Templates',
        'create_title'  => 'Add Design Template',
        'edit_title'    => 'Edit Design Template',
        'back'          => 'Back',
        'add'           => 'Add +',
        'name'          => 'Template Name',
        'type'          => 'Design / Type',
        'orientation'   => 'Layout',
        'background'    => 'Background',
        'background_hint' => 'Formats: jpg, jpeg, png, webp — under 1.5 MB — preferred size 3508×2479.',
        'text_color'    => 'Text Color',
        'name_color'    => 'Name Color',
        'lines'         => 'Certificate Content (up to 5 lines)',
        'line'          => 'Line',
        'insert'        => 'Insert',
        'created_at'    => 'Created At',
        'creator'       => 'Created By',
        'empty'         => 'No design templates yet.',
        'preview_image' => 'Image Preview',
        'no_background' => 'No background',
        'dimension_warning' => 'Notice: preferred size is :w×:h px, but the uploaded image is :aw×:ah — saved anyway.',
        'dimension_warning_client' => 'Notice: preferred background size is 3508×2479 px, but the selected image is :dims — you can still proceed.',
        'types' => [
            'thanks'       => 'Thanks',
            'appreciation' => 'Appreciation',
            'recognition'  => 'Recognition',
            'general'      => 'General',
            'grades'       => 'Grades Notice',
            'grades_notice'=> 'Grades Notice',
        ],
        'orientations' => [
            'landscape' => 'Landscape',
            'portrait'  => 'Portrait',
        ],
        'placeholders' => [
            'student_name' => 'Student Name',
            'school'       => 'School',
            'grade'        => 'Grade',
            'date'         => 'Date',
        ],
        'flash' => [
            'created' => 'Design template added successfully.',
            'updated' => 'Design template updated successfully.',
            'deleted' => 'Design template deleted successfully.',
        ],
    ],

    'layout' => [
        'heading' => 'Name and logo placement',
        'enable' => 'Enable positioned layout',
        'default' => 'Default layout',
        'preview_pdf' => 'Preview PDF',
        'preview_title' => 'Certificate title for the preview',
        'stage' => 'Element placement preview',
        'confirm_preset' => 'Replace your changes with the selected preset?',
        'extra_logo' => 'Additional logo (such as the ministry logo)',
        'upload_hint' => 'JPG, JPEG, PNG or WEBP, up to 1 MB.',
        'show' => 'Show',
        'x' => 'Position from left (%)',
        'y' => 'Position from top (%)',
        'w' => 'Width (%)',
        'size' => 'Font size (pt)',
        'color' => 'Color',
        'align' => 'Alignment',
        'bold' => 'Bold',
        'watermark' => 'Show school logo as a watermark',
        'add_signatory' => 'Add signatory',
        'remove_signatory' => 'Remove signatory',
        'signatory_title' => 'Signatory title',
        'signatory_name' => 'Signatory name',
        'tokens_hint' => 'Placeholders for text and signatory names',
        'name_prefix' => 'Recipient name prefix',
        'date_prefix' => 'Date prefix',
        'presets' => [
            'classic' => 'Classic',
            'side_banner' => 'Side banner',
            'official' => 'Official',
            'floral' => 'Floral',
            'custom' => 'Custom',
        ],
        'descriptions' => [
            'classic' => 'Centered logo and name, with two signatories around a seal.',
            'side_banner' => 'Title on the right, logo on the left, and recipient name in red.',
            'official' => 'Ministry header, two logos, and five signatories.',
            'floral' => 'Logos left of the title, with three signatories and a date.',
        ],
        'elements' => [
            'header' => 'Header',
            'title' => 'Certificate title',
            'intro' => 'Introduction',
            'recipient' => 'Recipient name',
            'body' => 'Certificate body',
            'closing' => 'Closing',
            'school_name' => 'School name',
            'date' => 'Date',
            'signatories' => 'Signatories',
            'school_logo' => 'School logo',
            'platform_logo' => 'Platform logo',
            'extra_logo' => 'Additional logo',
            'signature' => 'Signature',
            'stamp' => 'Seal',
        ],
        'alignments' => [
            'right' => 'Right',
            'center' => 'Center',
            'left' => 'Left',
        ],
        'placeholders' => [
            'manager' => 'School manager',
            'agent' => 'Vice principal',
            'complex_manager' => 'Complex manager',
            'signer_name' => 'Signer name',
        ],
        'samples' => [
            'title' => 'Certificate of Appreciation',
            'student_name' => 'Recipient name',
            'school' => 'School name',
            'grade' => 'Grade',
            'manager' => 'Principal name',
            'agent' => 'Deputy name',
            'complex_manager' => 'Complex manager name',
            'signer_name' => 'Signer name',
        ],
    ],

    // Issue (template-based)
    'issue_page' => [
        'title'        => 'Issue Certificates',
        'subtitle'     => 'Pick a template and students to issue certificates (single or bulk).',
        'select_template' => 'Select template',
        'select_students' => 'Select students',
        'select_all'   => 'Select all',
        'no_templates' => 'No design templates — add one first.',
        'submit'       => 'Issue Certificates',
    ],

    // Preview / send
    'preview_page' => [
        'title'        => 'Certificate Preview',
        'student'      => 'Student Name',
        'link'         => 'Certificate Link',
        'copy'         => 'Copy Link',
        'view'         => 'View',
        'send'         => 'Send',
        'open_pdf'     => 'Open PDF',
    ],
    'send_page' => [
        'title'        => 'Send Certificate',
        'channels'     => 'Send Channels',
        'sms'          => 'SMS',
        'in_platform'  => 'In-platform',
        'email'        => 'Email',
        'whatsapp'     => 'WhatsApp',
        'default_message' => 'Dear parent of :student, you can view the student certificate via: :link',
        'note'         => 'Send channels rely on existing messaging modules (SMS/WhatsApp/Email) and will be wired in a later card.',
        'message'      => 'Message',
        'submit'       => 'Send',
        'copy_link'    => 'Copy Link',
        'sent_summary' => 'Sent via: :channels',
    ],

    // Buttons on index
    'templates_btn' => 'Design Templates',
    'issue_btn'     => 'Issue Certificate +',
    'refresh'       => 'Refresh',

    // Empty states
    'empty'    => 'No certificates found.',
    'empty_my' => 'No certificates linked to your account.',

    // Confirm messages
    'confirm_publish' => 'Are you sure you want to publish this certificate?',
    'confirm_delete'  => 'Are you sure you want to delete this certificate?',

    // Choose placeholder
    'choose_type'      => 'Select certificate type',
    'choose_status'    => 'Select status',
    'choose_recipient' => 'Select recipient',
];
