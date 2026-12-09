<?php

return [
    'sync' => env('AWWAL_PLUS_SYNC', false),
    'connection' => 'awwal_plus',
    'questions_path' => env('AWWAL_PLUS_PATH'),
    'skill_usage_tables' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'AWWAL_PLUS_SKILL_USAGE_TABLES',
        'questions,student_training_details,nafis_exam_skill_distribution,qiyas_exam_skill_distribution,qiyas_exam_student_questions,islamic_exam_student_questions',
    ))), fn (string $table) => $table !== '')),
    'question_usage_tables' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'AWWAL_PLUS_QUESTION_USAGE_TABLES',
        'answers,degrees,diagnostic_exam_questions,exam_questions,exam_student_questions,nafis_exam_student_questions,parent_level_test_questions,print_exam_questions,student_answers,student_program_questions,tahsili_exam_student_questions,teacher_exam_answers,teacher_exam_questions',
    ))), fn (string $table) => $table !== '')),
];
