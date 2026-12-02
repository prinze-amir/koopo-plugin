(() => {
    let dialog;
    let trigger;
    let request;

    function setup(editor, section = 'ordering') {
        const nav = editor.querySelector('.koopo-editor-tabs');
        const select = (name) => {
            nav.querySelectorAll('button').forEach((button) => {
                button.setAttribute('aria-pressed', String(button.dataset.koopoSection === name));
            });
            editor.querySelectorAll('[data-koopo-panel]').forEach((panel) => {
                panel.hidden = panel.dataset.koopoPanel !== name;
            });
            editor.dataset.section = name;
        };
        nav.hidden = false;
        select(section);
        nav.addEventListener('click', (event) => {
            const button = event.target.closest('[data-koopo-section]');
            if (button) select(button.dataset.koopoSection);
        });
        editor.addEventListener('invalid', (event) => {
            const field = event.target;
            const panel = field.closest('[data-koopo-panel]');
            if (panel) select(panel.dataset.koopoPanel);
            for (let details = field.closest('details'); details; details = details.parentElement.closest('details')) {
                details.open = true;
            }
        }, true);

        const files = editor.querySelector('[data-koopo-menu-files]');
        const menuLink = editor.querySelector('[data-koopo-menu-link]');
        const fileInput = files.querySelector('input[type=file]');
        function updateMenu() {
            const value = editor.querySelector('[name=menu_source]:checked')?.value;
            files.hidden = value !== 'upload';
            fileInput.disabled = files.hidden;
            menuLink.hidden = value === 'none';
        }
        editor.addEventListener('change', (event) => {
            if (event.target.name === 'menu_source') updateMenu();
        });
        updateMenu();
        editor.querySelector('[role=alert]')?.focus();
    }

    async function load(url, options, section) {
        const controller = new AbortController();
        request = controller;
        try {
            const response = await fetch(url, { ...options, signal: controller.signal, credentials: 'same-origin' });
            if (!response.ok) throw new Error('Failed to load editor');
            const markup = new DOMParser().parseFromString(await response.text(), 'text/html');
            const editor = markup.querySelector('[data-koopo-editor]');
            if (!editor) throw new Error('Editor unavailable');
            if (!dialog.open || request !== controller) return;
            dialog.replaceChildren(editor);
            setup(editor, section);
            if (!editor.querySelector('[role=alert]')) editor.querySelector('[data-koopo-close]').focus();
        } catch (error) {
            if (error.name === 'AbortError' || !dialog.open || request !== controller) return;
            const existing = dialog.querySelector('[data-koopo-editor]');
            if (existing) {
                existing.querySelector('[role=status]').textContent = 'Unable to save. Check your connection and try again.';
                existing.querySelector('button[type=submit]').disabled = false;
            } else {
                dialog.querySelector('[role=status]').textContent = 'Unable to open the editor. Close it and try again.';
            }
        } finally {
            if (request === controller) request = null;
        }
    }

    function createDialog() {
        const element = document.createElement('dialog');
        element.className = 'koopo-editor-dialog';
        element.setAttribute('aria-labelledby', 'koopo-place-editor-title');
        element.addEventListener('click', (event) => {
            if (event.target.closest('[data-koopo-close]')) element.close();
        });
        element.addEventListener('close', () => {
            // Let an in-flight save finish on the server even if the modal is closed.
            if (!element.querySelector('[data-koopo-editor]') || !element.querySelector('button[type=submit]:disabled')) {
                request?.abort();
            }
            request = null;
            element.replaceChildren();
            document.documentElement.classList.remove('koopo-editor-open');
            trigger?.focus();
        });
        element.addEventListener('submit', (event) => {
            const form = event.target;
            if (!form.closest('[data-koopo-editor]') || request) {
                event.preventDefault();
                return;
            }
            event.preventDefault();
            const editor = form.closest('[data-koopo-editor]');
            const body = new FormData(form);
            editor.querySelector('[role=status]').textContent = 'Saving changes…';
            form.querySelector('button[type=submit]').disabled = true;
            load(form.action, { method: 'POST', body }, editor.dataset.section);
        });
        document.body.append(element);
        return element;
    }

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href);
        if (url.origin !== location.origin || url.searchParams.get('action') !== 'koopo_place_commerce'
            || url.searchParams.has('preview_widget') || typeof HTMLDialogElement === 'undefined') return;
        event.preventDefault();
        dialog ??= createDialog();
        trigger = link;
        url.searchParams.set('fragment', '1');
        dialog.innerHTML = '<div class="koopo-editor-loading"><h2 id="koopo-place-editor-title">Ordering, reservations and menus</h2><p role="status">Loading…</p><button type="button" class="koopo-editor-secondary" data-koopo-close>Close</button></div>';
        dialog.showModal();
        document.documentElement.classList.add('koopo-editor-open');
        load(url, {}, 'ordering');
    });

    const standalone = document.querySelector('[data-koopo-editor]');
    if (standalone) setup(standalone);
})();
