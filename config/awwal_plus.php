<?php

return [
    'sync' => env('AWWAL_PLUS_SYNC', false),
    'connection' => 'awwal_plus',
    'skill_usage_tables' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'AWWAL_PLUS_SKILL_USAGE_TABLES',
        'questions,student_training_details,nafis_exam_skill_distribution,qiyas_exam_skill_distribution,qiyas_exam_student_questions,islamic_exam_student_questions',
    ))), fn (string $table) => $table !== '')),
];
