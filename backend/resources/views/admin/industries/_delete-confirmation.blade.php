<dialog id="industry-delete-confirmation" style="position:fixed; inset:50% auto auto 50%; transform:translate(-50%, -50%); margin:0;" class="w-[calc(100%-2rem)] max-w-md rounded-2xl border-0 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-950/50">
    <div class="p-6 sm:p-7">
        <span class="grid size-12 place-items-center rounded-2xl bg-rose-50 text-rose-700">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="size-6"><path d="M12 8v4m0 4h.01"/><circle cx="12" cy="12" r="9"/></svg>
        </span>
        <h2 class="mt-4 text-lg font-bold">Xác nhận xóa ngành nghề</h2>
        <p id="industry-delete-message" class="mt-2 text-sm leading-6 text-slate-600"></p>
        <div class="mt-6 flex justify-end gap-2">
            <button type="button" id="industry-delete-cancel" class="min-h-10 rounded-xl border border-slate-200 px-4 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">Hủy</button>
            <button type="button" id="industry-delete-accept" style="color:#fff;" class="min-h-10 rounded-xl bg-rose-600 px-4 text-sm font-semibold text-white transition hover:bg-rose-700">Xóa ngành nghề</button>
        </div>
    </div>
</dialog>
<script>
    (() => {
        const dialog = document.getElementById('industry-delete-confirmation');
        if (!dialog) return;

        let pendingForm = null;
        const message = document.getElementById('industry-delete-message');

        document.querySelectorAll('[data-industry-delete-form]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (form.dataset.confirmed === 'true') {
                    delete form.dataset.confirmed;
                    return;
                }

                event.preventDefault();
                pendingForm = form;
                message.textContent = form.dataset.confirmMessage;
                dialog.showModal();
            });
        });

        document.getElementById('industry-delete-cancel').addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => { pendingForm = null; });
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) dialog.close();
        });
        document.getElementById('industry-delete-accept').addEventListener('click', () => {
            if (!pendingForm) return;

            const form = pendingForm;
            form.dataset.confirmed = 'true';
            dialog.close();
            form.requestSubmit();
        });
    })();
</script>
