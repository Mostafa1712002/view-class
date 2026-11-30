<?php

namespace App\Modules\ViewClassSync\Actions;

use App\Models\BankQuestion;
use App\Models\QuestionBank;
use App\Modules\QuestionBankCore\Actions\MapAnswerData;
use App\Modules\ViewClassSync\DTOs\SyncReport;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use App\Modules\ViewClassSync\Support\GradeMap;
use App\Modules\ViewClassSync\Support\ImageStore;
use App\Modules\ViewClassSync\Support\SnapshotReader;
use Illuminate\Support\Facades\DB;

/**
 * Company-wide question banks + their MCQ questions, keyed by
 * external_platform='viewclass' + external_id (same columns as the al_awwal banks).
 *
 * The app renders body_ar as escaped text and shows the question image from
 * attachment_path, so the source HTML is split: an <img> becomes a file on the
 * public disk (attachment_path), the rest becomes plain text.
 */
final class SyncQuestionBanksAction
{
    public function __construct(
        private ViewClassSyncRepository $repo,
        private MapAnswerData $mapAnswers,
        private ImageStore $images,
    ) {}

    public function execute(SnapshotReader $src, SyncReport $report, bool $dryRun = false): void
    {
        $platform = ViewClassSyncRepository::PLATFORM;

        foreach ($src->banks as $bankId => $b) {
            $bank = $b['bank'];
            $subject = trim((string) ($bank['subject'] ?? ''));
            [$model, $status] = $this->repo->syncWhere(QuestionBank::class, [
                'external_platform' => $platform, 'external_id' => (string) $bankId,
            ], [
                'name_ar' => mb_substr(trim((string) ($bank['title_ar'] ?: $bank['title'])), 0, 255),
                'school_id' => null,
                'visibility' => QuestionBank::VISIBILITY_PUBLIC,
                'status' => QuestionBank::STATUS_ACTIVE,
                'source' => QuestionBank::SOURCE_IMPORT,
                'grade_level' => GradeMap::resolve((string) ($bank['grade'] ?? ''))['grade_number'] ?? null,
                'category_type' => match (true) {
                    str_contains($subject, 'اللفظ') => QuestionBank::CATEGORY_VERBAL,
                    str_contains($subject, 'الكم') => QuestionBank::CATEGORY_QUANTITATIVE,
                    default => QuestionBank::CATEGORY_SCHOOL,
                },
                'metadata' => ['source_subject' => $subject],
            ]);
            $report->add('global', 'question_bank', $status);
            if (! $model) {
                continue;
            }
            if ($subject !== '') {
                $report->note('bank ↔ subject not linked (company-level subject, no school subject)');
            }

            // A public bank with no rows here is platform-wide: always share it explicitly.
            foreach ($b['schools'] as $sid) {
                if ($localSchool = $this->repo->linkedId('school', $sid)) {
                    $this->repo->ensurePivot('question_bank_schools', ['question_bank_id' => $model->id, 'school_id' => $localSchool]);
                }
            }

            foreach ($b['questions'] as $q) {
                DB::transaction(fn () => $this->syncQuestion($model, $q, $report, $dryRun));
            }
        }
    }

    private function syncQuestion(QuestionBank $bank, array $q, SyncReport $report, bool $dryRun): void
    {
        if (($q['answer_type'] ?? '') !== 'multipleChoice' || empty($q['multiple_choice'])) {
            $report->note('questions skipped (type other than multiple choice)');

            return;
        }

        $html = (string) ($q['question'] ?? '');
        $path = null;
        if (preg_match('/<img[^>]+src="([^"]+)"/i', $html, $m)) {
            [$path, $imageStatus] = $this->images->store(html_entity_decode($m[1]), $dryRun);
            $report->add('global', 'image', $imageStatus);
        }
        $text = $this->plainText($html);
        $fullImage = $path !== null && $text === '';

        $options = [];
        $correct = null;
        foreach (array_values($q['multiple_choice']) as $i => $a) {
            $options[] = $this->plainText((string) $a['answer']);
            if ((int) $a['correct_answer'] === 1 && $correct === null) {
                $correct = $i;
            }
        }
        $answers = $this->mapAnswers->execute(['type' => 'mcq', 'options_ar' => $options, 'correct_index' => $correct]);

        [$question, $status] = $this->repo->syncWhere(BankQuestion::class, [
            'question_bank_id' => $bank->id,
            'external_platform' => ViewClassSyncRepository::PLATFORM,
            'external_id' => (string) $q['id'],
        ], [
            'type' => 'mcq',
            'question_category' => 'normal',
            'question_code' => 'VC-'.$q['id'],
            'body_ar' => $text,
            'question_content_type' => $path ? ($fullImage ? 'image' : 'mixed') : 'text',
            'is_full_image_question' => $fullImage,
            'attachment_path' => $path,
            'answer_data' => $answers['json'],
            'difficulty' => max(1, min(3, (int) ($q['difficulty_level'] ?? 1))),
            'points' => is_numeric($q['score'] ?? null) ? (float) $q['score'] : 1,
            'status' => BankQuestion::STATUS_APPROVED,
            'source' => 'imported',
        ]);
        if ($question && $this->repo->syncAnswers($question, $answers['rows']) && $status === 'unchanged') {
            $status = 'updated';
        }
        if ($path === null && str_contains($html, '<img')) {
            $report->note('questions saved without their image (download failed, retried next run)');
        }
        $report->add('global', 'question', $status);
    }

    private function plainText(string $html): string
    {
        $html = preg_replace(['#<br\s*/?>#i', '#</p\s*>#i'], "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $lines = array_filter(array_map(fn ($l) => trim(preg_replace('/[ \t]+/u', ' ', $l) ?? $l), explode("\n", $text)), fn ($l) => $l !== '');

        return implode("\n", $lines);
    }
}
