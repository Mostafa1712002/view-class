# Design
- `certificate_templates.layout` JSON (null = legacy renderer), `logo_path`, `extra_logo_path`.
- `App\Modules\Certificates\Support\CertificateLayout`: presets + sanitize (whitelist, clamp, hex colours — trust boundary, values go into CSS).
- PDF: `certificates/pdf/positioned.blade.php`; `@page` background stretched (`background-image-resize:6`), each element a root-level `position:absolute` div in mm (x/y/w are % of page).
- Form: preset picker + drag preview stage (pointer events, XB Riyaz web font so widths match) + element panel; hidden `layout` JSON input; «معاينة PDF» = formaction to `admin.certificate-templates.preview` (POST/PUT, in-memory template + certificate, temp uploads deleted).
