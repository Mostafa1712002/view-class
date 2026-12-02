<?php

namespace App\Modules\Certificates\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\School;
use App\Models\Setting;
use App\Models\User;
use App\Modules\Certificates\Actions\RenderCertificatePdfAction;
use App\Modules\Certificates\Http\Requests\StoreCertificateTemplateRequest;
use App\Modules\Certificates\Repositories\Contracts\CertificateTemplateRepository;
use App\Modules\Certificates\Support\CertificateLayout;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class CertificateTemplateController extends Controller
{
    use HasSchoolScope;

    /** Preferred background dimensions per the card. */
    private const PREF_WIDTH = 3508;
    private const PREF_HEIGHT = 2479;
    private const UPLOADS = ['background' => 'background_path', 'logo' => 'logo_path', 'extra_logo' => 'extra_logo_path'];

    public function __construct(private CertificateTemplateRepository $templates) {}

    public function index(Request $request): View
    {
        $filters = [
            'type' => $request->get('type'),
            'q'    => $request->get('q'),
        ];

        $templates = $this->templates->listForSchool($this->activeSchoolId(), $filters);

        return view('certificates.templates.index', compact('templates', 'filters'));
    }

    public function create(): View
    {
        return $this->form();
    }

    public function store(StoreCertificateTemplateRequest $request): RedirectResponse
    {
        // Fail-closed scope: no null-scope tenant bypass for non super-admins.
        $schoolId = $this->scopedSchoolId();

        $data = $this->payload($request, $schoolId);
        $this->withUploads($request, 'certificates/templates', fn ($paths) => $this->templates->create($data + $paths));
        $warning = $this->backgroundWarning($request);

        return redirect()
            ->route('admin.certificate-templates.index')
            ->with('success', __('certificates.tpl.flash.created'))
            ->with($warning ? ['warning' => $warning] : []);
    }

    public function edit(int $template): View
    {
        $tpl = $this->templates->find($template);
        abort_if(! $tpl, 404);
        $this->authorizeTemplate($tpl);

        return $this->form($tpl);
    }

    public function update(StoreCertificateTemplateRequest $request, int $template): RedirectResponse
    {
        $tpl = $this->templates->find($template);
        abort_if(! $tpl, 404);
        $this->authorizeTemplate($tpl);

        $data = $this->payload($request, $tpl->school_id);
        $replaced = $this->withUploads($request, 'certificates/templates', function ($paths) use ($tpl, $data) {
            return DB::transaction(function () use ($tpl, $data, $paths) {
                $current = $tpl->newQuery()->lockForUpdate()->findOrFail($tpl->id);
                $replaced = array_intersect_key($current->getAttributes(), $paths);
                $this->templates->update($current, $data + $paths);

                return $replaced;
            });
        });
        Storage::disk('public')->delete(array_values(array_filter($replaced)));
        $warning = $this->backgroundWarning($request);

        return redirect()
            ->route('admin.certificate-templates.index')
            ->with('success', __('certificates.tpl.flash.updated'))
            ->with($warning ? ['warning' => $warning] : []);
    }

    public function destroy(int $template): RedirectResponse
    {
        $tpl = $this->templates->find($template);
        abort_if(! $tpl, 404);
        $this->authorizeTemplate($tpl);

        $paths = DB::transaction(function () use ($tpl) {
            $current = $tpl->newQuery()->lockForUpdate()->findOrFail($tpl->id);
            $this->templates->delete($current);

            return array_map(fn ($key) => $current->{$key}, self::UPLOADS);
        });
        Storage::disk('public')->delete(array_values(array_filter($paths)));

        return redirect()
            ->route('admin.certificate-templates.index')
            ->with('success', __('certificates.tpl.flash.deleted'));
    }

    public function preview(StoreCertificateTemplateRequest $request, RenderCertificatePdfAction $pdf): Response
    {
        $schoolId = $this->scopedSchoolId();
        $existing = null;
        if ($request->filled('template_id')) {
            $existing = $this->templates->find($request->integer('template_id'));
            abort_if(! $existing, 404);
            $this->authorizeTemplate($existing);
        }

        $data = $this->payload($request, $schoolId);
        $binary = $this->withUploads($request, 'certificates/tmp', function ($paths) use ($request, $existing, $data, $schoolId, $pdf) {
            $storedPaths = array_intersect_key($existing?->getAttributes() ?? [], array_flip(self::UPLOADS));
            $template = new CertificateTemplate($data + $paths + $storedPaths);
            $certificate = new Certificate([
                'title' => $request->input('preview_title') ?: __('certificates.layout.samples.title'),
                'type' => $template->type,
                'school_id' => $schoolId,
                'issue_date' => today(),
            ]);
            $certificate->setRelation('template', $template);
            $certificate->setRelation('recipient', new User(['name' => __('certificates.layout.samples.student_name')]));
            $certificate->setRelation('issuer', null);

            return $pdf->execute($certificate, preview: true);
        }, temporary: true);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="certificate-preview.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function form(?CertificateTemplate $template = null): View
    {
        $schoolId = $this->scopedSchoolId();
        $school = $schoolId ? School::find($schoolId) : null;
        $disk = Storage::disk('public');
        $url = static fn ($path) => is_string($path) && ! preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $path) && $disk->exists($path)
            ? asset('storage/' . $path) : null;

        return view('certificates.templates.form', [
            'template' => $template,
            'layoutImages' => [
                'school_logo' => $url($template?->logo_path ?? $school?->logo),
                'extra_logo' => $url($template?->extra_logo_path),
                'platform_logo' => $url(Setting::get('brand_logo')),
                'stamp' => $url($school?->stamp),
            ],
            'schoolLogo' => $url($school?->logo),
            'backgroundUrl' => $url($template?->background_path),
        ]);
    }

    /** Shared, sanitised attribute payload for create/update. */
    private function payload(StoreCertificateTemplateRequest $request, ?int $schoolId): array
    {
        $lines = array_values(array_filter(
            (array) $request->input('lines', []),
            fn ($l) => $l !== null && trim((string) $l) !== ''
        ));

        return [
            'school_id'   => $schoolId,
            'name'        => $request->input('name'),
            'type'        => $request->input('type'),
            'orientation' => $request->input('orientation'),
            'text_color'  => $request->input('text_color') ?: '#222222',
            'name_color'  => $request->input('name_color') ?: '#1a3c6e',
            'body'        => ['lines' => $lines],
            'layout'      => $request->boolean('use_layout')
                ? CertificateLayout::sanitize(json_decode($request->input('layout') ?? 'null', true))
                : null,
            'created_by'  => auth()->id(),
        ];
    }

    private function withUploads(StoreCertificateTemplateRequest $request, string $directory, callable $usePaths, bool $temporary = false): mixed
    {
        $paths = [];
        $complete = false;
        try {
            foreach (self::UPLOADS as $field => $key) {
                if ($file = $request->file($field)) {
                    $path = $file->store($directory, 'public');
                    abort_unless($path, 500);
                    $paths[$key] = $path;
                }
            }
            $result = $usePaths($paths);
            $complete = true;

            return $result;
        } finally {
            if ($temporary || ! $complete) {
                Storage::disk('public')->delete(array_values($paths));
            }
        }
    }

    private function backgroundWarning(StoreCertificateTemplateRequest $request): ?string
    {
        $file = $request->file('background');
        $size = $file ? @getimagesize($file->getRealPath()) : null;
        if ($size && ($size[0] !== self::PREF_WIDTH || $size[1] !== self::PREF_HEIGHT)) {
            return __('certificates.tpl.dimension_warning', [
                'w' => self::PREF_WIDTH,
                'h' => self::PREF_HEIGHT,
                'aw' => $size[0],
                'ah' => $size[1],
            ]);
        }

        return null;
    }

    /**
     * Tenant guard: super-admins are global; everyone else needs a concrete
     * active school matching the template's school_id.
     */
    private function authorizeTemplate(CertificateTemplate $tpl): void
    {
        $user = auth()->user();
        if ($user->isSuperAdmin()) {
            return;
        }

        $schoolId = $this->activeSchoolId();
        abort_if($schoolId === null, 403);
        abort_unless($tpl->school_id === $schoolId, 404);
    }
}
