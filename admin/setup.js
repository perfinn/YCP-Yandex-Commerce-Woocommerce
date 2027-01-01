(() => {
    const byId = id => document.getElementById(id);
    const show = byId('yc-show');
    if (show) show.onclick = () => {
        const input = byId('yc-token');
        input.type = input.type === 'password' ? 'text' : 'password';
        show.setAttribute('aria-pressed', String(input.type === 'text'));
        show.textContent = input.type === 'password' ? 'Показать' : 'Скрыть';
    };
    document.querySelectorAll('.yc [data-copy]').forEach(button => {
        button.onclick = async () => {
            const field = byId(button.dataset.copy);
            try {
                await navigator.clipboard.writeText(field.value);
                byId('yc-feedback').textContent = field.id === 'yc-url' ? 'URL скопирован.' : 'Токен скопирован.';
            } catch (_) {
                if (field.type === 'password' && show) show.click();
                field.focus();
                field.select();
                byId('yc-feedback').textContent = 'Скопируйте выделенный текст вручную с помощью Ctrl+C или ⌘C.';
            }
        };
    });
    const create = byId('yc-generate');
    if (create) {
        const key = create.form.elements.key;
        key.oninput = () => {
            create.textContent = key.value.trim() ? 'Сохранить мой токен' : 'Создать и сохранить токен';
        };
    }
})();
(() => {
    const log = document.querySelector('.yc #yc-log details');
    if (!log) return;
    const open = () => { log.open = true; };
    document.getElementById('yc-open-log')?.addEventListener('click', open);
    if (location.hash === '#yc-log') open();
    window.addEventListener('hashchange', () => {
        if (location.hash === '#yc-log') open();
    });
})();

(() => {
    const filter = document.getElementById('yc-errors');
    if (!filter) return;
    const entries = document.querySelectorAll('.yc .yc-entry');
    const update = () => {
        let count = 0;
        entries.forEach(entry => {
            entry.hidden = filter.checked && Number(entry.dataset.code) < 400;
            if (!entry.hidden) count++;
        });
        document.getElementById('yc-total').textContent =
            count ? 'Показано ' + count + ' из ' + entries.length : 'Ошибок HTTP нет';
    };
    filter.closest('.yc-filter').hidden = false;
    filter.addEventListener('change', update);
    update();
})();
