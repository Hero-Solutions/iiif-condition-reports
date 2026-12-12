document.addEventListener('DOMContentLoaded', () => {
    const count = document.querySelector('[data-measurement-part-count]');
    const container = document.querySelector('[data-measurement-parts]');
    const template = document.querySelector('[data-measurement-part-template]');
    if (!count || !container || !template) return;

    const minimumParts = Number(container.dataset.minimumParts || 1);
    const linked = Number(container.dataset.linkedParts || 0);
    // Keep detached parts so correcting the count does not erase work in this editor.
    const parts = new Map(Array.from(container.children, part => [Number(part.dataset.measurementPart), part]));

    const update = () => {
        const total = Math.max(linked, Number(count.value || 0));
        if (!Number.isSafeInteger(total) || total < 0) return;

        const visibleCount = total >= minimumParts ? total : 0;
        for (const [number, part] of parts) {
            if (number > visibleCount) part.remove();
        }
        for (let number = 1; number <= visibleCount; number += 1) {
            let part = parts.get(number);
            if (!part) {
                const copy = document.createElement('template');
                copy.innerHTML = template.innerHTML.replaceAll('__part__', String(number));
                part = copy.content.firstElementChild;
                parts.set(number, part);
            }
            const added = part.parentElement !== container;
            container.append(part);
            if (added) {
                part.dispatchEvent(new Event('report-fields-added', { bubbles: true }));
            }
        }
    };

    count.addEventListener('input', update);
    count.addEventListener('change', update);
    update();
    if (container.dataset.linkedParts === undefined) return;

    count.addEventListener('change', () => {
        if (Number(count.value) < linked) count.value = String(linked);
    });

    // Large series can exceed PHP's input limit. Omit untouched empty cells,
    // but always send explicit clears, also after an earlier autosave.
    const edited = new Set();
    count.form?.addEventListener('input', event => edited.add(event.target.name));
    count.form?.addEventListener('formdata', event => {
        for (const [name, value] of [...event.formData]) {
            if (name.startsWith('report_data[measurement_groups]') && name.includes('[rows]')
                && value === '' && !edited.has(name)) {
                event.formData.delete(name);
            }
        }
    });
});
