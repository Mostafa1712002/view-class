@php
    use App\Modules\Certificates\Support\CertificateLayout;

    $presets = CertificateLayout::presets();
    $savedLayout = $template?->layout;
    $oldLayout = old('layout');
    $initialLayout = (is_string($oldLayout) ? CertificateLayout::sanitize(json_decode($oldLayout, true)) : null)
        ?? CertificateLayout::sanitize($savedLayout) ?? $presets['classic'];
    $elementLabels = __('certificates.layout.elements');
    $imageInputs = ['logo' => 'school_logo', 'extra_logo' => 'extra_logo'];
    $samples = __('certificates.layout.samples');
    $samples['date'] = today()->format('Y-m-d');
@endphp

<fieldset class="border rounded p-2 mt-2">
    <legend class="w-auto px-1 h5">@lang('certificates.layout.heading')</legend>
    <div class="form-check mb-2">
        <input type="hidden" name="use_layout" value="0">
        <input type="checkbox" class="form-check-input" id="ct-use-layout" name="use_layout" value="1"
               @checked(old('use_layout', ! $isEdit || $savedLayout !== null))>
        <label class="form-check-label" for="ct-use-layout">@lang('certificates.layout.enable')</label>
    </div>
    <input type="hidden" id="ct-layout" name="layout" value="{{ json_encode($initialLayout, JSON_UNESCAPED_UNICODE) }}">

    <div class="form-group">
        <label for="ct-preview-title">@lang('certificates.layout.preview_title')</label>
        <input class="form-control" id="ct-preview-title" name="preview_title" maxlength="255"
               value="{{ old('preview_title') }}" placeholder="{{ $samples['title'] }}">
    </div>

    <div id="ct-layout-editor" class="{{ old('use_layout', ! $isEdit || $savedLayout !== null) ? '' : 'd-none' }}">
        <div class="form-row mb-1">
            @foreach($presets as $key => $preset)
                <div class="col-md-3 col-sm-6 mb-1">
                    <button class="btn btn-outline-primary w-100 h-100" style="white-space:normal;" type="button" data-preset="{{ $key }}">
                        <strong class="d-block">{{ __('certificates.layout.presets.' . $key) }}</strong>
                        <small>{{ __('certificates.layout.descriptions.' . $key) }}</small>
                    </button>
                </div>
            @endforeach
        </div>

        <div class="row">
            <div class="col-xl-8 col-lg-7 mb-2">
                <div id="ct-stage" dir="rtl" role="group" aria-label="@lang('certificates.layout.stage')"></div>
            </div>
            <div class="col-xl-4 col-lg-5 mb-2">
                <div class="border rounded p-1">
                    <h3 class="h6" id="ct-selection"></h3>
                    <div class="form-check mb-1">
                        <input id="ct-element-show" type="checkbox" class="form-check-input" data-property="show">
                        <label class="form-check-label" for="ct-element-show">@lang('certificates.layout.show')</label>
                    </div>
                    <div class="form-row">
                        @foreach(['x', 'y', 'w', 'size'] as $property)
                            <div class="form-group col-6" @if($property === 'size') data-text-property @endif>
                                <label for="ct-element-{{ $property }}">{{ __('certificates.layout.' . $property) }}</label>
                                <input id="ct-element-{{ $property }}" class="form-control form-control-sm" type="number"
                                       step="any" min="{{ $property === 'size' ? 6 : 0 }}" max="{{ $property === 'size' ? 96 : 100 }}"
                                       data-property="{{ $property }}">
                            </div>
                        @endforeach
                        <div class="form-group col-6">
                            <label for="ct-element-color">@lang('certificates.layout.color')</label>
                            <input id="ct-element-color" class="form-control form-control-sm" type="color" data-property="color">
                        </div>
                        <div class="form-group col-6" data-text-property>
                            <label for="ct-element-align">@lang('certificates.layout.align')</label>
                            <select id="ct-element-align" class="custom-select custom-select-sm" data-property="align">
                                @foreach(__('certificates.layout.alignments') as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="form-check mb-1" data-text-property>
                        <input id="ct-element-bold" type="checkbox" class="form-check-input" data-property="bold">
                        <label class="form-check-label" for="ct-element-bold">@lang('certificates.layout.bold')</label>
                    </div>

                    <div class="border-top pt-1">
                        @foreach($elementLabels as $key => $label)
                            <div class="d-flex align-items-center">
                                <input type="checkbox" class="mr-1" aria-label="@lang('certificates.layout.show') {{ $label }}"
                                       data-visible="{{ $key }}">
                                <button type="button" class="btn btn-sm btn-link py-0 px-1" data-select="{{ $key }}">{{ $label }}</button>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>

        <div class="form-row">
            @foreach(array_keys($initialLayout['texts']) as $key)
                <div class="form-group {{ $key === 'header' ? 'col-12' : 'col-md-6' }}">
                    <label for="ct-text-{{ $key }}">{{ $elementLabels[$key] ?? __('certificates.layout.' . $key) }}</label>
                    @if($key === 'header')
                        <textarea class="form-control" id="ct-text-{{ $key }}" maxlength="500" rows="4" data-text="{{ $key }}"></textarea>
                    @else
                        <input class="form-control" id="ct-text-{{ $key }}" maxlength="500" data-text="{{ $key }}">
                    @endif
                </div>
            @endforeach
        </div>

        <h3 class="h6">{{ $elementLabels['signatories'] }}</h3>
        <small class="d-block text-muted mb-1">@lang('certificates.layout.tokens_hint')
            <bdi>{{ implode(' ', array_map(fn ($key) => '{' . $key . '}', CertificateLayout::PLACEHOLDERS)) }}</bdi>
        </small>
        <div id="ct-signatories"></div>
        <template id="ct-signatory-row">
            <div class="form-row align-items-end mb-1">
                <label class="col-sm-5 mb-0">
                    @lang('certificates.layout.signatory_title')
                    <input class="form-control" maxlength="120" data-signatory="title">
                </label>
                <label class="col-sm-5 mb-0">
                    @lang('certificates.layout.signatory_name')
                    <input class="form-control" maxlength="120" data-signatory="name">
                </label>
                <div class="col-sm-2">
                    <button type="button" class="btn btn-sm btn-outline-danger mt-1"
                            aria-label="@lang('certificates.layout.remove_signatory')" title="@lang('certificates.layout.remove_signatory')" data-remove>×</button>
                </div>
            </div>
        </template>
        <button class="btn btn-sm btn-outline-primary" type="button" id="ct-add-signatory">@lang('certificates.layout.add_signatory')</button>

        <div class="form-check mt-2 mb-1">
            <input type="checkbox" class="form-check-input" id="ct-watermark">
            <label for="ct-watermark" class="form-check-label">@lang('certificates.layout.watermark')</label>
        </div>
    </div>

    <div class="form-row mt-2">
        @foreach($imageInputs as $field => $key)
            <div class="form-group col-md-6">
                <label for="ct-upload-{{ $field }}">
                    {{ $field === 'logo' ? $elementLabels[$key] : __('certificates.layout.extra_logo') }}
                </label>
                <input id="ct-upload-{{ $field }}" type="file" name="{{ $field }}" class="form-control" accept=".jpg,.jpeg,.png,.webp">
                <small class="text-muted d-block">@lang('certificates.layout.upload_hint')</small>
                <img id="ct-image-{{ $field }}" @if(! empty($layoutImages[$key])) src="{{ $layoutImages[$key] }}" @endif alt="{{ $elementLabels[$key] }}"
                     class="ct-upload-preview mt-1 {{ empty($layoutImages[$key]) ? 'd-none' : '' }}">
            </div>
        @endforeach
    </div>
</fieldset>

@push('styles')
<style>
    @font-face {
        font-family: "XB Riyaz";
        src: url('{{ asset('fonts/xbriyaz.ttf') }}') format("truetype");
        font-weight: 400;
    }
    @font-face {
        font-family: "XB Riyaz";
        src: url('{{ asset('fonts/xbriyaz-bold.ttf') }}') format("truetype");
        font-weight: 700;
    }
    #ct-stage {
        position: relative;
        aspect-ratio: 297 / 210;
        overflow: hidden;
        background: #fff center no-repeat;
        background-size: 100% 100%;
        outline: 1px solid #b8bec7;
        isolation: isolate;
    }
    .ct-stage-box {
        position: absolute;
        font-family: "XB Riyaz", sans-serif;
        line-height: 1.2;
        white-space: pre-line;
        overflow-wrap: anywhere;
        min-height: 1em;
        touch-action: none;
        user-select: none;
        cursor: move;
    }
    .ct-stage-box[aria-pressed="true"], .ct-stage-box:focus-visible {
        outline: 2px solid #286eac;
        z-index: 2;
    }
    .ct-stage-box img {
        display: block;
        width: 100%;
        height: auto;
        pointer-events: none;
    }
    .ct-image-placeholder {
        display: flex;
        align-items: center;
        justify-content: center;
        aspect-ratio: 1;
        border: 1px dashed #65758a;
        background-color: rgba(255, 255, 255, .8);
        color: #303c4d;
    }
    .ct-empty-text {
        outline: 1px dashed #65758a;
        color: #65758a !important;
    }
    .ct-watermark-image {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        object-fit: contain;
        opacity: .08;
        pointer-events: none;
    }
    .ct-signatory-slots {
        display: flex;
        direction: rtl;
    }
    .ct-signatory-slots > div {
        flex: 1 1 0;
        min-width: 0;
    }
    .ct-signatory-slots span {
        display: block;
        min-height: 1.2em;
        white-space: nowrap;
    }
    .ct-upload-preview {
        max-width: 100%;
        max-height: 72px;
    }
</style>
@endpush

@push('scripts')
<script>
    (function () {
        const editor = document.getElementById('ct-layout-editor');
        const form = editor.closest('form');
        const stage = document.getElementById('ct-stage');
        const hidden = document.getElementById('ct-layout');
        const enabled = document.getElementById('ct-use-layout');
        const watermark = document.getElementById('ct-watermark');
        const selection = document.getElementById('ct-selection');
        const orientation = form.elements.orientation;
        const previewTitle = form.elements.preview_title;
        const lines = [...form.querySelectorAll('.ct-line')];
        const presets = {{ Illuminate\Support\Js::from($presets) }};
        const labels = {{ Illuminate\Support\Js::from($elementLabels) }};
        const samples = {{ Illuminate\Support\Js::from($samples) }};
        const imageKeys = {{ Illuminate\Support\Js::from(CertificateLayout::IMAGE_KEYS) }};
        const storedImages = {{ Illuminate\Support\Js::from($layoutImages) }};
        const placeholderKeys = new Set({{ Illuminate\Support\Js::from(CertificateLayout::PLACEHOLDERS) }});
        const schoolLogo = {{ Illuminate\Support\Js::from($schoolLogo) }};
        const background = form.elements.background;
        const thumbnail = document.getElementById('ct-background-thumbnail');
        const presetButtons = [...editor.querySelectorAll('[data-preset]')];
        const properties = [...editor.querySelectorAll('[data-property]')];
        const textInputs = [...editor.querySelectorAll('[data-text]')];
        const listChecks = [...editor.querySelectorAll('[data-visible]')];
        const listButtons = [...editor.querySelectorAll('[data-select]')];
        const signatories = document.getElementById('ct-signatories');
        const signatoryRow = document.getElementById('ct-signatory-row');
        const addSignatory = document.getElementById('ct-add-signatory');
        const boxes = new Map();
        let layout = JSON.parse(hidden.value);
        let selected = 'recipient';
        let drag = null;

        const watermarkImage = document.createElement('img');
        watermarkImage.className = 'ct-watermark-image d-none';
        watermarkImage.alt = '';
        if (schoolLogo) watermarkImage.src = schoolLogo;
        stage.append(watermarkImage);

        function replaceTokens(value) {
            return value.replace(/\{([a-z_]+)\}/g, (token, key) => placeholderKeys.has(key) ? samples[key] : token);
        }

        function previewContent() {
            const { header, intro, name_prefix, closing, date_prefix } = layout.texts;
            const recipient = name_prefix.includes('{student_name}') ? name_prefix : name_prefix + ' {student_name}';
            const date = date_prefix.includes('{date}') ? date_prefix : date_prefix + ' {date}';
            return {
                header: replaceTokens(header),
                title: previewTitle.value || samples.title,
                intro: replaceTokens(intro),
                recipient: replaceTokens(recipient.trim()),
                body: replaceTokens(lines.map(line => line.value).filter(value => value.trim()).join('\n')),
                closing: replaceTokens(closing),
                school_name: samples.school,
                date: replaceTokens(date.trim()),
            };
        }

        function renderSignatories(box) {
            const row = document.createElement('div');
            row.className = 'ct-signatory-slots';
            layout.signatories.forEach(slot => {
                const name = replaceTokens(slot.name);
                if (!slot.title && !name.trim()) return;
                const cell = document.createElement('div');
                const title = document.createElement('span');
                const boldName = document.createElement('b');
                title.textContent = slot.title.replace(/[\r\n]/g, ' ');
                boldName.textContent = name;
                cell.append(title, boldName);
                row.append(cell);
            });
            box.replaceChildren(row);
        }

        function renderStage() {
            const portrait = orientation.value === 'portrait';
            stage.style.aspectRatio = portrait ? '210 / 297' : '297 / 210';
            const scale = stage.clientWidth / (portrait ? 595 : 842);
            const content = previewContent();
            watermarkImage.classList.toggle('d-none', !schoolLogo || !layout.watermark);
            boxes.forEach((box, key) => {
                const element = layout.elements[key];
                box.classList.toggle('d-none', !element.show || !element.w);
                box.setAttribute('aria-pressed', String(key === selected));
                Object.assign(box.style, {
                    left: element.x + '%',
                    top: element.y + '%',
                    width: element.w + '%',
                    fontSize: element.size * scale + 'px',
                    color: element.color,
                    textAlign: element.align,
                    fontWeight: element.bold ? '700' : '400',
                });

                if (imageKeys.includes(key)) {
                    const source = storedImages[key];
                    const image = box.firstElementChild;
                    if (source) {
                        if (image?.tagName === 'IMG' && image.getAttribute('src') === source) return;
                        const nextImage = document.createElement('img');
                        nextImage.src = source;
                        nextImage.alt = '';
                        nextImage.draggable = false;
                        box.replaceChildren(nextImage);
                    } else if (!image?.classList.contains('ct-image-placeholder')) {
                        const placeholder = document.createElement('span');
                        placeholder.className = 'ct-image-placeholder';
                        placeholder.textContent = labels[key];
                        box.replaceChildren(placeholder);
                    }
                } else if (key === 'signatories') {
                    renderSignatories(box);
                } else {
                    box.classList.toggle('ct-empty-text', !content[key]);
                    box.textContent = content[key] || labels[key];
                }
            });
        }

        function updateControls() {
            const element = layout.elements[selected];
            selection.textContent = labels[selected];
            editor.querySelectorAll('[data-text-property]').forEach(group => {
                group.classList.toggle('d-none', imageKeys.includes(selected));
            });
            properties.forEach(input => {
                const value = element[input.dataset.property];
                if (input.type === 'checkbox') input.checked = value;
                else input.value = value;
            });
            listChecks.forEach(input => { input.checked = layout.elements[input.dataset.visible].show; });
            listButtons.forEach(button => {
                const active = button.dataset.select === selected;
                button.classList.toggle('font-weight-bold', active);
                button.setAttribute('aria-pressed', String(active));
            });
        }

        function select(key) {
            selected = key;
            updateControls();
            renderStage();
        }

        function serialize() {
            hidden.value = JSON.stringify(layout);
            presetButtons.forEach(button => {
                const active = button.dataset.preset === layout.preset;
                button.classList.toggle('active', active);
                button.setAttribute('aria-pressed', String(active));
            });
        }

        function changed() {
            layout.preset = 'custom';
            serialize();
            renderStage();
        }

        function renderSignatoryInputs() {
            signatories.replaceChildren();
            layout.signatories.forEach((slot, index) => {
                const row = signatoryRow.content.cloneNode(true);
                row.querySelectorAll('[data-signatory]').forEach(input => {
                    const key = input.dataset.signatory;
                    input.value = slot[key];
                    input.addEventListener('input', () => {
                        slot[key] = input.value;
                        changed();
                    });
                });
                row.querySelector('[data-remove]').addEventListener('click', () => {
                    layout.signatories.splice(index, 1);
                    renderSignatoryInputs();
                    changed();
                });
                signatories.append(row);
            });
            addSignatory.disabled = layout.signatories.length >= 5;
        }

        function syncEditor() {
            textInputs.forEach(input => { input.value = layout.texts[input.dataset.text]; });
            watermark.checked = layout.watermark;
            renderSignatoryInputs();
            updateControls();
            serialize();
            renderStage();
        }

        function clamp(value, min, max) {
            return Math.max(min, Math.min(max, value));
        }

        Object.keys(layout.elements).forEach(key => {
            const box = document.createElement('div');
            box.className = 'ct-stage-box';
            box.dataset.element = key;
            box.tabIndex = 0;
            box.setAttribute('role', 'button');
            box.setAttribute('aria-label', labels[key]);
            box.addEventListener('keydown', event => {
                if (event.key !== 'Enter' && event.key !== ' ') return;
                event.preventDefault();
                select(key);
            });
            box.addEventListener('pointerdown', event => {
                if (!event.isPrimary || event.button !== 0) return;
                select(key);
                const { x, y } = layout.elements[key];
                drag = { id: event.pointerId, key, x, y, startX: event.clientX, startY: event.clientY };
                box.setPointerCapture(event.pointerId);
            });
            box.addEventListener('pointermove', event => {
                if (drag?.id !== event.pointerId || drag.key !== key) return;
                const x = clamp(drag.x + (event.clientX - drag.startX) * 100 / stage.clientWidth, 0, 100);
                const y = clamp(drag.y + (event.clientY - drag.startY) * 100 / stage.clientHeight, 0, 100);
                const element = layout.elements[key];
                if (x === element.x && y === element.y) return;
                element.x = Math.round(x * 100) / 100;
                element.y = Math.round(y * 100) / 100;
                updateControls();
                changed();
            });
            box.addEventListener('lostpointercapture', event => {
                if (drag?.id === event.pointerId) drag = null;
            });
            boxes.set(key, box);
            stage.append(box);
        });

        properties.forEach(input => {
            const eventName = ['number', 'color'].includes(input.type) ? 'input' : 'change';
            input.addEventListener(eventName, () => {
                const element = layout.elements[selected];
                const key = input.dataset.property;
                if (input.type === 'number') {
                    if (!Number.isFinite(input.valueAsNumber)) return;
                    element[key] = clamp(input.valueAsNumber, Number(input.min), Number(input.max));
                } else {
                    element[key] = input.type === 'checkbox' ? input.checked : input.value;
                }
                listChecks.forEach(check => { check.checked = layout.elements[check.dataset.visible].show; });
                changed();
            });
            if (input.type === 'number') {
                input.addEventListener('blur', () => { input.value = layout.elements[selected][input.dataset.property]; });
            }
        });

        listButtons.forEach(button => button.addEventListener('click', () => select(button.dataset.select)));
        listChecks.forEach(input => input.addEventListener('change', () => {
            layout.elements[input.dataset.visible].show = input.checked;
            updateControls();
            changed();
        }));
        textInputs.forEach(input => input.addEventListener('input', () => {
            layout.texts[input.dataset.text] = input.value;
            changed();
        }));
        watermark.addEventListener('change', () => {
            layout.watermark = watermark.checked;
            changed();
        });
        addSignatory.addEventListener('click', () => {
            if (layout.signatories.length >= 5) return;
            layout.signatories.push({ title: '', name: '' });
            renderSignatoryInputs();
            changed();
            signatories.lastElementChild.querySelector('input').focus();
        });
        presetButtons.forEach(button => button.addEventListener('click', () => {
            if (layout.preset === 'custom' && !window.confirm({{ Illuminate\Support\Js::from(__('certificates.layout.confirm_preset')) }})) return;
            layout = JSON.parse(JSON.stringify(presets[button.dataset.preset]));
            syncEditor();
        }));

        function watchUpload(input, original, show) {
            show(original);
            input.addEventListener('change', () => {
                const file = input.files[0];
                if (!file) {
                    show(original);
                    return;
                }
                const reader = new FileReader();
                reader.onload = () => {
                    if (input.files[0] === file) show(reader.result);
                };
                reader.readAsDataURL(file);
            });
        }

        watchUpload(background, {{ Illuminate\Support\Js::from($backgroundUrl) }}, source => {
            stage.style.backgroundImage = source ? 'url(' + JSON.stringify(source) + ')' : '';
        });
        Object.entries({{ Illuminate\Support\Js::from($imageInputs) }}).forEach(([field, key]) => {
            const img = document.getElementById('ct-image-' + field);
            watchUpload(form.elements[field], storedImages[key], source => {
                storedImages[key] = source;
                if (source) img.src = source;
                else img.removeAttribute('src');
                img.classList.toggle('d-none', !source);
                renderStage();
            });
        });
        function updateVisibility() {
            editor.classList.toggle('d-none', !enabled.checked);
            thumbnail.classList.toggle('d-none', enabled.checked);
            renderStage();
        }
        enabled.addEventListener('change', updateVisibility);
        [previewTitle, ...lines].forEach(input => input.addEventListener('input', renderStage));
        orientation.addEventListener('change', renderStage);
        new ResizeObserver(renderStage).observe(stage);
        syncEditor();
        updateVisibility();
    })();
</script>
@endpush
