export function confirmAction(message: string): Promise<boolean> {
    return new Promise((resolve) => {
        const dialog = document.createElement('dialog');
        dialog.className = 'm-auto w-[calc(100%-2rem)] max-w-md rounded-2xl border-0 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50 backdrop:backdrop-blur-sm';
        const content = document.createElement('div');
        content.className = 'space-y-5 p-6';
        const title = document.createElement('h2');
        title.className = 'text-lg font-semibold';
        title.textContent = 'Confirm action';
        const description = document.createElement('p');
        description.className = 'text-sm text-slate-600';
        description.textContent = message;
        const footer = document.createElement('div');
        footer.className = 'flex justify-end gap-3 border-t border-slate-200 pt-5';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'cursor-pointer rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50';
        cancel.textContent = 'Cancel';
        const confirm = document.createElement('button');
        confirm.type = 'button';
        confirm.className = 'cursor-pointer rounded-xl bg-atlas-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-atlas-700';
        confirm.textContent = 'Confirm';
        footer.append(cancel, confirm);
        content.append(title, description, footer);
        dialog.append(content);
        document.body.append(dialog);
        const finish = (accepted: boolean): void => {
            dialog.close();
            dialog.remove();
            resolve(accepted);
        };
        cancel.addEventListener('click', () => finish(false), { once: true });
        confirm.addEventListener('click', () => finish(true), { once: true });
        dialog.addEventListener('cancel', (event) => { event.preventDefault(); finish(false); }, { once: true });
        dialog.showModal();
    });
}
