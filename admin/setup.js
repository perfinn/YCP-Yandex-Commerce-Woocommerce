(() => {
    const byId = id => document.getElementById(id);
    const show = byId('yc-show');
    if (show) show.onclick = () => {
        const input = byId('yc-token');
        input.type = input.type === 'password' ? 'text' : 'password';
        show.textContent = input.type === 'password' ? 'Показать' : 'Скрыть';
    };
    document.querySelectorAll('.yc [data-copy]').forEach(button => {
        button.onclick = async () => {
            const field = byId(button.dataset.copy);
            try {
                await navigator.clipboard.writeText(field.value);
                byId('yc-feedback').textContent = field.id === 'yc-url' ? 'URL скопирован.' : 'Токен скопирован.';
            } catch (_) {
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
document.getElementById('yc-open-log')?.addEventListener('click', () => {
    document.querySelector('#yc-log details').open = true;
});
