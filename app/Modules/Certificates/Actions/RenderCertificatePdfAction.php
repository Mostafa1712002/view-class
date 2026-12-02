<?php

namespace App\Modules\Certificates\Actions;

use App\Models\Certificate;
use App\Models\Setting;
use App\Modules\Certificates\Support\CertificateLayout;
use App\Support\HtmlSanitizer;

/**
 * Renders a single certificate to a PDF (mPDF, Arabic RTL, XB Riyaz font),
 * branded "منصة الأول", overlaying dynamic text fields on the template
 * background. Dynamic fields are real HTML text (not baked into the image) so
 * the Arabic content remains extractable / high-resolution.
 */
final class RenderCertificatePdfAction
{
    /** Return the PDF as a binary string. */
    public function execute(Certificate $certificate, bool $preview = false): string
    {
        $certificate->loadMissing(['recipient:id,name,school_id,class_room_id', 'issuer:id,name', 'template']);
        $template = $certificate->template;

        $orientation = $template && $template->orientation === 'portrait' ? 'P' : 'L';

        $layout = CertificateLayout::sanitize($template?->layout);
        $fields = $this->resolveFields($certificate);
        $fields['signer_name'] = $certificate->signer_name ?? '';
        if ($preview && $layout !== null) {
            $fields['grade'] = __('certificates.layout.samples.grade');
            $fields['signer_name'] = $certificate->signer_name ?? __('certificates.layout.samples.signer_name');
        }
        if ($preview && ! $certificate->school_id) {
            $fields = array_replace($fields, array_intersect_key(
                __('certificates.layout.samples'),
                array_flip(['school', 'manager', 'agent', 'complex_manager'])
            ));
            $fields['agents'] = [$fields['agent']];
        }

        $html = $layout !== null
            ? $this->renderPositioned($certificate, $layout, $fields)
            : view('certificates.pdf.certificate', array_merge([
                'certificate' => $certificate,
                'template'    => $template,
                'fields'      => $fields,
            ], $this->resolveDesign($certificate, $preview)))->render();

        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }

        $mpdf = new \Mpdf\Mpdf([
            'mode'             => 'utf-8',
            'format'           => 'A4',
            'orientation'      => $orientation,
            'default_font'     => 'xbriyaz',
            'autoScriptToLang' => true,
            'autoLangToFont'   => true,
            'tempDir'          => $tmp,
            'margin_top'       => 0,
            'margin_bottom'    => 0,
            'margin_left'      => 0,
            'margin_right'     => 0,
        ]);
        $mpdf->SetDirectionality('rtl');

        // Spec: the school logo appears as a watermark across the whole sheet.
        // mPDF renders it centered, behind the content, at a faint alpha.
        $watermark = ($layout === null || $layout['watermark']) ? $this->watermarkPath($certificate) : null;
        if ($watermark) {
            $mpdf->showWatermarkImage = true;
            $mpdf->SetWatermarkImage($watermark, 0.08, 'P', 'P');
        }

        $mpdf->WriteHTML($html);

        return $mpdf->Output('certificate.pdf', \Mpdf\Output\Destination::STRING_RETURN);
    }

    private function renderPositioned(Certificate $certificate, array $layout, array $fields): string
    {
        $template = $certificate->template;
        $school = $this->school($certificate);
        $tokens = [];
        foreach (CertificateLayout::PLACEHOLDERS as $key) {
            $tokens['{' . $key . '}'] = $fields[$key];
        }
        $replace = static fn (string $text): string => strtr($text, $tokens);

        $texts = $layout['texts'];
        $prefix = $texts['name_prefix'];
        $recipient = str_contains($prefix, '{student_name}') ? $prefix : trim($prefix . ' {student_name}');
        $datePrefix = $texts['date_prefix'];
        $date = str_contains($datePrefix, '{date}') ? $datePrefix : trim($datePrefix . ' {date}');
        $content = [
            'header' => $replace($texts['header']),
            'title' => $certificate->title ?? '',
            'intro' => $replace($texts['intro']),
            'recipient' => $replace($recipient),
            'body' => implode("\n", array_map($replace, $template->body['lines'] ?? [])),
            'closing' => $replace($texts['closing']),
            'school_name' => $fields['school'],
            'date' => $replace($date),
        ];

        $signatories = [];
        foreach ($layout['signatories'] as $slot) {
            $name = $replace($slot['name']);
            if ($slot['title'] !== '' || trim($name) !== '') {
                $signatories[] = ['title' => $slot['title'], 'name' => $name];
            }
        }

        $platformLogo = $layout['elements']['platform_logo']['show'] ? Setting::get('brand_logo') : null;
        $images = [
            'school_logo' => $certificate->logo_path ?? $template->logo_path ?? $school?->logo,
            'platform_logo' => $platformLogo,
            'extra_logo' => $template->extra_logo_path,
            'signature' => $certificate->signature_path,
            'stamp' => $certificate->stamp_path ?? $school?->stamp,
        ];
        $localImage = fn ($path) => is_string($path) && ! preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)|(?:^|/)\.\.(?:/|$)~i', $path)
            ? $this->localPath($path) : null;

        // Keep rich-text formatting without letting the PDF load images from the body.
        $bodyHtml = $certificate->type === 'general' && $certificate->body_html
            ? preg_replace('~<img\b[^>]*>~i', '', HtmlSanitizer::clean($certificate->body_html))
            : '';

        return view('certificates.pdf.positioned', [
            'layout' => $layout,
            'content' => $content,
            'signatories' => $signatories,
            'images' => array_map($localImage, $images),
            'background' => $localImage($template->background_path),
            'bodyHtml' => $bodyHtml,
            'portrait' => $template->orientation === 'portrait',
        ])->render();
    }

    /**
     * Resolve the placeholder values for this certificate's recipient.
     *
     * @return array<string,string>
     */
    private function resolveFields(Certificate $certificate): array
    {
        $recipient = $certificate->recipient;
        $school = $this->school($certificate);

        $grade = null;
        if ($recipient && $recipient->class_room_id) {
            $grade = optional($recipient->classRoom)->name ?? null;
        }

        return [
            'student_name' => $recipient->name ?? '',
            'school'       => $school->name ?? config('app.name'),
            'grade'        => $grade ?? '',
            'date'         => optional($certificate->issue_date)->format('Y-m-d') ?? now()->format('Y-m-d'),
            'manager'      => $school?->manager?->name ?? '',
            'agents'       => $agents = $this->agentNames($certificate, $school),
            'agent'        => implode('، ', $agents),
            'complex_manager' => $school?->compounds->first()?->manager?->name ?? '',
        ];
    }

    /**
     * Agents chosen at issue time win (older certificates: the single agent_user_id);
     * none when disabled; else the school's agents flagged «print on certificate».
     *
     * @return array<int,string>
     */
    private function agentNames(Certificate $certificate, ?\App\Models\School $school): array
    {
        if ($certificate->print_agent === false) {
            return [];
        }
        $ids = $certificate->agent_user_ids ?? ($certificate->agent_user_id ? [$certificate->agent_user_id] : null);
        if ($ids !== null) {
            return \App\Models\User::withTrashed()->whereKey($ids)->orderBy('name')->pluck('name')->all();
        }

        return $school ? $school->agents->where('pivot.print_on_certificate', true)->pluck('name')->values()->all() : [];
    }

    /**
     * Resolve the design/decoration data for the PDF view: local image paths
     * (mPDF needs a filesystem path, not a URL), the free-text body, and the
     * recipient's published grades for grade-bearing certificate types.
     *
     * @return array<string,mixed>
     */
    private function resolveDesign(Certificate $certificate, bool $preview): array
    {
        return [
            'signer_name'   => $certificate->signer_name,
            'signature_url' => $this->localPath($certificate->signature_path),
            'logo_url'      => $this->localPath($certificate->logo_path),
            // The certificate's own stamp wins; otherwise the school's stamp.
            'stamp_url'     => $this->localPath($certificate->stamp_path) ?? $this->localPath($this->school($certificate)?->stamp),
            'body_html'     => $certificate->body_html,
            'grades'        => $preview ? [] : $this->resolveGrades($certificate),
        ];
    }

    /** Watermark image: the school's logo, falling back to the certificate's own logo. */
    private function watermarkPath(Certificate $certificate): ?string
    {
        return $this->localPath($this->school($certificate)?->logo) ?? $this->localPath($certificate->logo_path);
    }

    private ?\App\Models\School $school = null;

    /**
     * The certificate's school (with manager, agents, complex manager), loaded once per render.
     * A super-admin issuing with «all schools» stores no school_id → use the student's school.
     */
    private function school(Certificate $certificate): ?\App\Models\School
    {
        $schoolId = (int) ($certificate->school_id ?: $certificate->recipient?->school_id);
        if ($schoolId && $this->school?->id !== $schoolId) {
            $this->school = \App\Models\School::with(['manager:id,name', 'agents', 'compounds.manager:id,name'])->find($schoolId);
        }

        return $schoolId ? $this->school : null;
    }

    /** Absolute filesystem path for a public-disk file, or null if unset/missing. */
    private function localPath(?string $path): ?string
    {
        if ($path && \Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
            return \Illuminate\Support\Facades\Storage::disk('public')->path($path);
        }

        return null;
    }

    /**
     * Published grades for the recipient in the school's current academic year,
     * for 'appreciation' and 'grades' certificate types. Empty array otherwise.
     *
     * @return array<int,array{subject:string,score:string,label:string}>
     */
    private function resolveGrades(Certificate $certificate): array
    {
        if (! in_array($certificate->type, ['appreciation', 'grades'], true)) {
            return [];
        }

        $recipient = $certificate->recipient;
        if (! $recipient) {
            return [];
        }

        $query = \App\Models\Grade::forStudent($recipient->id)
            ->published()
            ->with('subject');

        if ($certificate->school_id) {
            $currentYear = \App\Models\AcademicYear::forSchool($certificate->school_id)
                ->current()
                ->first();
            if ($currentYear) {
                $query->forAcademicYear($currentYear->id);
            }
        }

        return $query->get()->map(function ($grade) {
            $total = $grade->total;

            return [
                'subject' => optional($grade->subject)->display_name ?? (optional($grade->subject)->name ?? ''),
                'score'   => $total !== null ? rtrim(rtrim((string) $total, '0'), '.') : '',
                'label'   => $grade->letter_grade_label,
            ];
        })->all();
    }
}
