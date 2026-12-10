/*
 * Rich editor for questions: the question text, the answer list and the formula windows.
 * Settings and texts come from partials/question-editor.blade.php.
 * The server cleans everything again on output; nothing here is a security boundary.
 */
(function () {
    'use strict';

    var cfg = window.questionEditorConfig;
    if (!cfg || !window.tinymce) return;
    var text = cfg.text;
    var canUpload = !!cfg.uploadUrl;
    var narrow = window.matchMedia('(max-width: 767.98px)').matches;

    // ── Images ──────────────────────────────────────────────────────────────
    function upload(blob, filename) {
        var data = new FormData();
        data.append('file', blob, filename);
        return fetch(cfg.uploadUrl, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': cfg.csrf, 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: data
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) {
                if (response.ok && json.location) return json.location;
                var errors = json.errors && json.errors.file;
                throw new Error(errors ? errors[0] : text.uploadFailed);
            });
        });
    }

    function isOwnImage(src) {
        if (/^(data|blob):/i.test(src)) return true; // uploaded by the editor itself
        var url = new URL(src, location.href);
        return url.origin === location.origin && url.pathname.indexOf('/storage/') === 0;
    }

    function isBlank(editor) {
        var body = editor.getBody();
        return !body || (!body.textContent.replace(/[\s ﻿​]/g, '') && !body.querySelector('img, table'));
    }

    // ── Editor ──────────────────────────────────────────────────────────────
    function initEditor(textarea) {
        return tinymce.init({
            target: textarea,
            directionality: cfg.rtl ? 'rtl' : 'ltr',
            language: cfg.language,
            language_url: cfg.languageUrl,
            height: parseInt(textarea.dataset.height, 10) || 340,
            promotion: false,
            entity_encoding: 'raw',
            relative_urls: false,
            remove_script_host: true,
            browser_spellcheck: true,
            plugins: 'advlist autolink lists link image charmap preview searchreplace visualblocks fullscreen table wordcount directionality emoticons',
            menubar: 'file edit view insert format tools table',
            toolbar: (canUpload ? 'vcmath vcchem | ' : '')
                + 'undo redo | bold italic underline strikethrough subscript superscript | fontfamily fontsize blocks | '
                + 'alignleft aligncenter alignright alignjustify | outdent indent | numlist bullist | '
                + 'forecolor backcolor removeformat | table ' + (canUpload ? 'image ' : '') + 'link charmap emoticons | ltr rtl | fullscreen preview print',
            // On a phone the wrapped buttons would fill the whole editor.
            toolbar_mode: narrow ? 'sliding' : 'wrap',
            mobile: { menubar: true },
            font_size_formats: '8pt 10pt 12pt 14pt 16pt 18pt 24pt 36pt',
            image_title: true,
            image_uploadtab: canUpload,
            images_file_types: 'jpg,jpeg,png,gif,webp',
            paste_data_images: canUpload,
            automatic_uploads: true,
            images_upload_handler: function (blobInfo) {
                return canUpload
                    ? upload(blobInfo.blob(), blobInfo.filename()).catch(function (error) {
                        return Promise.reject({ message: error.message, remove: true });
                    })
                    : Promise.reject({ message: text.uploadFailed, remove: true });
            },
            content_style: 'body{font-family:Tahoma,Arial,sans-serif;font-size:12pt;line-height:1.7}'
                + 'img{max-width:100%;height:auto}table{border-collapse:collapse;max-width:100%}td,th{border:1px solid #cbd5e1;padding:.35rem .5rem}',
            setup: function (editor) {
                // Images copied from another site are links to that site: they would be refused on save.
                editor.on('PastePostProcess', function (event) {
                    var foreign = Array.prototype.filter.call(event.node.querySelectorAll('img'), function (img) {
                        return !isOwnImage(img.getAttribute('src') || '');
                    });
                    foreign.forEach(function (img) { img.remove(); });
                    if (foreign.length) editor.notificationManager.open({ text: text.foreignImage, type: 'warning', timeout: 8000 });
                });
                if (!canUpload) return; // formulas are stored as images
                editor.ui.registry.addIcon('vcmath', '<svg width="24" height="24" viewBox="0 0 24 24"><path d="M3 13h3l3 6 4-14h8v2h-6.5L9.6 22h-1L4.8 15H3z"/></svg>');
                editor.ui.registry.addIcon('vcchem', '<svg width="24" height="24" viewBox="0 0 24 24"><text x="12" y="18" style="font:700 18px Arial,sans-serif" text-anchor="middle">C</text></svg>');
                editor.ui.registry.addButton('vcmath', { icon: 'vcmath', tooltip: text.math, onAction: function () { openFormula(editor, false); } });
                editor.ui.registry.addButton('vcchem', { icon: 'vcchem', tooltip: text.chemistry, onAction: function () { openFormula(editor, true); } });
                editor.on('dblclick', function (event) {
                    var tex = formulaOf(event.target);
                    if (tex !== null) openFormula(editor, /^\\ce\{/.test(tex));
                });
            }
        }).then(function (editors) { return editors[0]; });
    }

    // ── Formulas: LaTeX → PNG, so pages and print need no script ────────────
    var SNIPPETS = {
        math: [
            ['½', '\\frac{}{}'], ['√', '\\sqrt{}'], ['ⁿ√', '\\sqrt[n]{}'], ['xⁿ', '^{}'], ['xₙ', '_{}'],
            ['+', '+'], ['−', '-'], ['×', '\\times '], ['÷', '\\div '], ['±', '\\pm '], ['=', '='], ['≠', '\\ne '], ['<', '<'], ['>', '>'], ['≤', '\\le '], ['≥', '\\ge '], ['≈', '\\approx '],
            ['π', '\\pi '], ['θ', '\\theta '], ['α', '\\alpha '], ['β', '\\beta '], ['Δ', '\\Delta '], ['°', '^{\\circ}'], ['∞', '\\infty '], ['∠', '\\angle '],
            ['∈', '\\in '], ['∪', '\\cup '], ['∩', '\\cap '], ['⊂', '\\subset '], ['→', '\\to '],
            ['|x|', '\\left| \\right|'], ['Σ', '\\sum_{}^{}'], ['∫', '\\int_{}^{}'], ['lim', '\\lim_{x \\to }'],
            ['[ ]', '\\begin{pmatrix} a & b \\\\ c & d \\end{pmatrix}'], ['نص', '\\text{}']
        ],
        chemistry: [
            ['H₂O', 'H2O'], ['CO₂', 'CO2'], ['xⁿ⁺', '^{2+}'], ['xⁿ⁻', '^{2-}'], ['+', ' + '], ['→', ' -> '], ['⇌', ' <=> '], ['Δ→', ' ->[\\Delta] '],
            ['↑', ' ^ '], ['↓', ' v '], ['−', '-'], ['=', '='], ['≡', '#'], ['(s)', '(s)'], ['(l)', '(l)'], ['(g)', '(g)'], ['(aq)', '(aq)']
        ]
    };

    function formulaOf(node) {
        var match = node && node.nodeName === 'IMG' && /^\\\(([\s\S]+)\\\)$/.exec(node.getAttribute('alt') || '');
        return match ? match[1] : null;
    }

    var mathJax;
    function loadMathJax() {
        return mathJax = mathJax || new Promise(function (resolve, reject) {
            window.MathJax = {
                startup: { typeset: false },
                options: { enableMenu: false, enableAssistiveMml: false },
                svg: { fontCache: 'none' }
            };
            var script = document.createElement('script');
            script.src = cfg.mathJaxUrl;
            script.onload = function () { window.MathJax.startup.promise.then(resolve, reject); };
            script.onerror = function () { mathJax = null; reject(new Error(text.formulaFailed)); };
            document.head.appendChild(script);
        });
    }

    function renderFormula(tex) {
        return loadMathJax().then(function () { return window.MathJax.tex2svgPromise(tex, { display: true }); }).then(function (node) {
            var svg = node.querySelector('svg');
            if (!svg || svg.querySelector('[data-mml-node="merror"]')) throw new Error(text.formulaInvalid);
            return svg;
        });
    }

    function formulaPng(svg) {
        var px = function (value) { return (parseFloat(value) || 0) * 8; }; // 1ex = 8px beside 12pt text
        var width = Math.ceil(px(svg.getAttribute('width')));
        var height = Math.ceil(px(svg.getAttribute('height')));
        var shift = Math.round(px(svg.style.verticalAlign));
        var copy = svg.cloneNode(true);
        var scale = 3; // sharp on phones and in print
        copy.setAttribute('width', width * scale);
        copy.setAttribute('height', height * scale);
        return new Promise(function (resolve, reject) {
            var image = new Image();
            image.onload = function () {
                var canvas = document.createElement('canvas');
                canvas.width = width * scale;
                canvas.height = height * scale;
                canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(function (blob) {
                    blob ? resolve({ blob: blob, width: width, height: height, shift: shift }) : reject(new Error(text.formulaFailed));
                }, 'image/png');
            };
            image.onerror = function () { reject(new Error(text.formulaFailed)); };
            image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(copy));
        });
    }

    function openFormula(editor, chemistry) {
        var selected = editor.selection.getNode();
        var tex = formulaOf(selected);
        var input, preview, timer;
        if (tex !== null) {
            var ce = /^\\ce\{([\s\S]*)\}$/.exec(tex);
            chemistry = !!ce;
            tex = ce ? ce[1] : tex;
        }
        var source = function () {
            var value = input.value.trim();
            return value && chemistry ? '\\ce{' + value + '}' : value;
        };
        var refresh = function () {
            var current = source();
            if (!current) { preview.textContent = ''; return; }
            renderFormula(current).then(function (svg) {
                if (current === source()) preview.replaceChildren(svg);
            }, function (error) {
                if (current === source()) preview.textContent = error.message;
            });
        };
        var dialog = editor.windowManager.open({
            title: chemistry ? text.chemistry : text.math,
            size: 'medium',
            body: { type: 'panel', items: [{ type: 'htmlpanel', html: '<div class="vc-formula"></div>' }] },
            buttons: [{ type: 'cancel', text: text.cancel }, { type: 'submit', text: text.insert, primary: true }],
            onSubmit: function (api) {
                var current = source();
                if (!current) return;
                api.block(text.saving);
                renderFormula(current).then(formulaPng).then(function (png) {
                    return upload(png.blob, 'formula.png').then(function (location) {
                        api.close();
                        if (formulaOf(selected) !== null) editor.selection.select(selected);
                        editor.insertContent(editor.dom.createHTML('img', {
                            src: location, alt: '\\(' + current + '\\)', width: png.width, height: png.height,
                            style: 'vertical-align: ' + png.shift + 'px;'
                        }));
                    });
                }).catch(function (error) {
                    api.unblock();
                    preview.textContent = error.message;
                });
            }
        });

        var host = document.querySelector('.tox-dialog .vc-formula');
        var palette = document.createElement('div');
        palette.className = 'vc-formula-palette';
        palette.dir = 'ltr';
        SNIPPETS[chemistry ? 'chemistry' : 'math'].forEach(function (snippet) {
            var button = document.createElement('button');
            button.type = 'button';
            button.textContent = snippet[0];
            button.addEventListener('click', function () {
                var start = input.selectionStart;
                var hole = snippet[1].search(/\{\}/);
                input.setRangeText(snippet[1], start, input.selectionEnd, 'end');
                if (hole >= 0) input.setSelectionRange(start + hole + 1, start + hole + 1);
                input.focus();
                refresh();
            });
            palette.appendChild(button);
        });
        input = document.createElement('textarea');
        input.rows = 3;
        input.dir = 'ltr';
        input.value = tex || '';
        input.setAttribute('aria-label', chemistry ? text.chemistry : text.math);
        input.placeholder = chemistry ? '2H2 + O2 -> 2H2O' : '\\frac{1}{2} + x^{2}';
        input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(refresh, 250); });
        preview = document.createElement('div');
        preview.className = 'vc-formula-preview';
        preview.dir = 'ltr';
        preview.setAttribute('aria-live', 'polite');
        host.append(palette, input, preview);
        dialog.focus();
        input.focus();
        refresh();
    }

    // ── Answer list ─────────────────────────────────────────────────────────
    function initAnswers(root) {
        var list = root.querySelector('[data-answer-list]');
        var empty = root.querySelector('[data-answer-empty]');
        var add = root.querySelector('[data-answer-add]');
        var cancel = root.querySelector('[data-answer-cancel]');
        var template = root.querySelector('template');
        var initial = Array.prototype.map.call(list.children, function (row) { return row.cloneNode(true); });
        var editing = null;
        var original = '';
        var editor;

        function refresh() {
            Array.prototype.forEach.call(list.children, function (row, index) {
                row.querySelector('input[type=radio]').value = index;
            });
            empty.hidden = list.children.length > 0;
            add.textContent = editing ? text.saveAnswer : text.addAnswer;
            cancel.hidden = !editing;
            Array.prototype.forEach.call(list.children, function (row) { row.classList.toggle('is-editing', row === editing); });
        }
        function stopEditing() {
            editing = null;
            original = '';
            editor.setContent('');
            refresh();
        }
        function commit() {
            return editor.uploadImages().then(function () {
                if (isBlank(editor)) { editor.focus(); return; }
                var row = editing;
                if (!row) {
                    row = template.content.firstElementChild.cloneNode(true);
                    list.appendChild(row);
                }
                var html = editor.getContent();
                row.querySelector('textarea').value = html;
                row.querySelector('[data-answer-content]').innerHTML = html; // already purified by TinyMCE
                stopEditing();
            });
        }

        add.addEventListener('click', function () { if (editor) commit(); });
        cancel.addEventListener('click', stopEditing);
        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-answer-edit], [data-answer-remove]');
            if (!button || !editor) return;
            var row = button.closest('[data-answer-row]');
            if (button.hasAttribute('data-answer-remove')) {
                row.remove();
                row === editing ? stopEditing() : refresh();
                return;
            }
            var open = function () {
                editing = row;
                editor.setContent(row.querySelector('textarea').value);
                original = editor.getContent();
                refresh();
                root.scrollIntoView({ block: 'start', behavior: 'smooth' });
                editor.focus();
            };
            hasPending() ? confirmPending(text.discardAnswer).then(function (yes) { if (yes) open(); }) : open();
        });

        function hasPending() {
            return !!editor && (editing ? editor.getContent() !== original : !isBlank(editor));
        }

        root.form = root.closest('form');
        root.form.addEventListener('reset', function () {
            list.replaceChildren.apply(list, initial.map(function (row) { return row.cloneNode(true); }));
            if (editor) stopEditing();
        });

        return initEditor(root.querySelector('[data-answer-editor]')).then(function (ready) {
            editor = ready;
            refresh();
            return {
                editor: editor,
                // The list is hidden while another question type is chosen.
                pending: function () { return root.offsetParent !== null && hasPending(); }
            };
        });
    }

    function confirmPending(confirmText) {
        if (!window.vcConfirm) return Promise.resolve(window.confirm(text.pendingAnswer));
        return window.vcConfirm({ title: text.pendingAnswer, confirmButtonText: confirmText, cancelButtonText: text.backToAnswer, focusCancel: true })
            .then(function (result) { return result.isConfirmed; });
    }

    // ── Form ────────────────────────────────────────────────────────────────
    document.querySelectorAll('form[data-rich-form]').forEach(function (form) {
        var answers = [];
        var editors = [];
        var sending = false;
        form.querySelectorAll('textarea[data-rich-editor]').forEach(function (textarea) {
            initEditor(textarea).then(function (editor) { editors.push(editor); });
        });
        form.querySelectorAll('[data-rich-answers]').forEach(function (root) {
            initAnswers(root).then(function (answer) { answers.push(answer); });
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (sending) return;
            var waiting = answers.find(function (answer) { return answer.pending(); });
            (waiting ? confirmPending(text.saveWithout) : Promise.resolve(true)).then(function (go) {
                if (!go) {
                    waiting.editor.getContainer().scrollIntoView({ block: 'center' });
                    waiting.editor.focus();
                    return;
                }
                sending = true;
                // A pasted image may still be on its way to the server.
                Promise.all(editors.map(function (editor) { return editor.uploadImages(); })).finally(function () {
                    editors.forEach(function (editor) { editor.save(); });
                    HTMLFormElement.prototype.submit.call(form);
                });
            });
        });
    });
})();
