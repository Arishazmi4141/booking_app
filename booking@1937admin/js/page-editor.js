/**
 * CMS page editor (Phase 11): turns <textarea data-rich-editor> into a Quill 2 editor (libs/quill/quill.js).
 * On submit the editor's semantic HTML (real <ul>/<ol> lists) is copied back into the textarea; the server runs
 * clean_html() on it before saving. Without JavaScript (or if Quill fails to load) the textarea stays a plain
 * HTML field, so the page can always be edited.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var textarea = document.querySelector('textarea[data-rich-editor]');
        if (!textarea || typeof Quill === 'undefined') {
            return;
        }
        var holder = document.createElement('div');
        holder.className = 'rich-editor';
        var editor = document.createElement('div');
        holder.appendChild(editor);
        textarea.parentNode.insertBefore(holder, textarea);

        var quill = new Quill(editor, {
            theme: 'snow',
            modules: {
                toolbar: [
                    [{ header: [2, 3, 4, false] }],
                    ['bold', 'italic', 'underline', 'strike'],
                    [{ list: 'ordered' }, { list: 'bullet' }, 'blockquote'],
                    ['link', 'clean']
                ]
            }
        });
        // Load the saved (already sanitised) HTML through Quill's own parser — never via innerHTML.
        quill.setContents(quill.clipboard.convert({ html: textarea.value }), 'silent');
        quill.root.setAttribute('aria-label', 'Page text');
        if (textarea.getAttribute('aria-describedby')) {
            quill.root.setAttribute('aria-describedby', textarea.getAttribute('aria-describedby'));
        }
        textarea.hidden = true;

        // Clicking the "Text" label focuses the editor instead of the hidden textarea.
        var label = document.querySelector('label[for="' + textarea.id + '"]');
        if (label) {
            label.addEventListener('click', function (e) {
                e.preventDefault();
                quill.focus();
            });
        }

        textarea.form.addEventListener('submit', function () {
            var html = typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML() : quill.root.innerHTML;
            // Quill 2.0.2 writes every space as &nbsp; in semantic HTML — turn them back into normal spaces.
            textarea.value = quill.getText().trim() === '' ? '' : html.replace(/&nbsp;| /g, ' ');
        }, true);
    });
})();
