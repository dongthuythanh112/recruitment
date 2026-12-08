@extends('client.layouts.app')

@section('title', 'Quản lý CV')
@section('description', 'Tải lên và quản lý các CV ứng tuyển của bạn.')

@section('content')
    <section class="mx-auto max-w-6xl px-4 py-8 sm:py-12">
        <header class="relative isolate overflow-hidden rounded-3xl bg-gradient-to-br from-sky-800 via-sky-700 to-cyan-600 px-5 py-7 text-white shadow-xl shadow-sky-900/15 sm:px-8 sm:py-9">
            <div aria-hidden="true" class="absolute -right-12 -top-24 -z-10 size-72 rounded-full border-[36px] border-white/10 sm:size-96"></div>
            <div class="flex flex-wrap items-end justify-between gap-6">
                <div class="max-w-2xl">
                    <p class="!text-white/75 text-xs font-semibold uppercase tracking-[0.18em]">Tài khoản ứng viên</p>
                    <h1 class="mt-2 font-signage text-4xl font-extrabold tracking-wide uppercase !text-white sm:text-5xl">Quản lý CV</h1>
                    <p class="mt-2 text-sm leading-6 !text-white/85">Lưu các phiên bản CV của bạn tại một nơi, sẵn sàng cho cơ hội tiếp theo.</p>
                </div>
                <div class="flex gap-3">
                    <div class="min-w-24 rounded-2xl border border-white/20 bg-white/10 px-4 py-3 text-center backdrop-blur-sm">
                        <p class="text-2xl font-bold !text-white">{{ $resumes->count() }}</p>
                        <p class="mt-0.5 text-[11px] !text-white/75">CV đã lưu</p>
                    </div>
                    <div class="min-w-24 rounded-2xl border border-white/20 bg-white/10 px-4 py-3 text-center backdrop-blur-sm">
                        <p data-default-resume-count class="text-2xl font-bold !text-white">{{ $resumes->where('is_default', true)->count() }}</p>
                        <p class="mt-0.5 text-[11px] !text-white/75">CV mặc định</p>
                    </div>
                </div>
            </div>
        </header>

        <section class="mt-5 flex flex-wrap items-center justify-between gap-4 rounded-2xl border {{ $searchableByRecruiters ? 'border-emerald-200 bg-emerald-50/80' : 'border-slate-200 bg-white' }} p-4 shadow-sm sm:px-5">
            <div class="flex min-w-0 items-start gap-3">
                <span class="grid size-10 shrink-0 place-items-center rounded-xl {{ $searchableByRecruiters ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-5"><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12s3.3-6 9.5-6 9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
                </span>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="font-bold text-slate-900">Cho phép nhà tuyển dụng tìm hồ sơ</h2>
                        <span class="rounded-full px-2 py-0.5 text-[10px] font-bold {{ $searchableByRecruiters ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600' }}">{{ $searchableByRecruiters ? 'ĐANG BẬT' : 'ĐANG TẮT' }}</span>
                    </div>
                    <p class="mt-1 max-w-2xl text-xs leading-5 text-slate-600">{{ $searchableByRecruiters ? 'Nhà tuyển dụng đã đăng nhập có thể tìm thấy hồ sơ, thông tin liên hệ và xem CV của bạn.' : 'Bật tùy chọn này nếu bạn muốn nhà tuyển dụng đã đăng nhập có thể tìm thấy hồ sơ và xem CV của bạn.' }}</p>
                </div>
            </div>
            <form method="POST" action="{{ route('candidate.resumes.searchability') }}" class="shrink-0">
                @csrf
                @method('PATCH')
                <input type="hidden" name="searchable" value="{{ $searchableByRecruiters ? 0 : 1 }}">
                <button type="submit" role="switch" aria-checked="{{ $searchableByRecruiters ? 'true' : 'false' }}" aria-label="{{ $searchableByRecruiters ? 'Tắt tìm kiếm việc làm' : 'Bật tìm kiếm việc làm' }}" class="group inline-flex min-h-10 items-center gap-2.5 rounded-lg px-1 text-sm font-semibold text-slate-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-700">
                    <span class="relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors {{ $searchableByRecruiters ? 'bg-emerald-600' : 'bg-slate-300 group-hover:bg-slate-400' }}">
                        <span class="absolute left-1 size-5 rounded-full bg-white shadow-sm transition-transform {{ $searchableByRecruiters ? 'translate-x-5' : 'translate-x-0' }}"></span>
                    </span>
                    <span>{{ $searchableByRecruiters ? 'Đang bật' : 'Đang tắt' }}</span>
                </button>
            </form>
        </section>

        @if ($errors->any())
            <div role="alert" class="mt-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                <p class="font-semibold">Không thể tải CV lên.</p>
                <ul class="mt-1 list-inside list-disc">
                    @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif

        <div class="mt-6 grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_19rem]">
            <div class="space-y-4">
                @forelse ($resumes as $resume)
                    <article data-resume-card data-is-default="{{ $resume->is_default ? 'true' : 'false' }}" @class([
                        'rounded-2xl border bg-white p-5 shadow-sm transition-shadow hover:shadow-md sm:p-6',
                        'border-sky-300 ring-2 ring-sky-100' => $resume->is_default,
                        'border-slate-200' => ! $resume->is_default,
                    ])>
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div class="flex min-w-0 items-start gap-3">
                                <span class="grid size-12 shrink-0 place-items-center rounded-xl bg-gradient-to-br from-sky-100 to-cyan-50 text-sm font-extrabold tracking-wide text-sky-800 ring-1 ring-sky-200/70">PDF</span>
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h2 class="break-words font-semibold text-slate-900">{{ $resume->title }}</h2>
                                        <span data-resume-default-badge @if (! $resume->is_default) hidden @endif class="rounded-full bg-sky-100 px-2.5 py-1 text-[11px] font-semibold text-sky-900">CV mặc định</span>
                                    </div>
                                    <p class="mt-1 break-all text-xs text-slate-500">{{ $resume->original_filename }} · Tải lên {{ $resume->created_at?->format('d/m/Y') }}</p>
                                    @if ($resume->applications_count > 0)
                                        <p class="mt-2 text-xs text-slate-500">Đã dùng trong {{ $resume->applications_count }} hồ sơ ứng tuyển</p>
                                    @endif
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <a href="{{ route('candidate.resumes.view', $resume) }}" target="_blank" rel="noopener" class="inline-flex min-h-9 items-center rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 transition hover:border-sky-500 hover:text-sky-800">Xem CV</a>
                                <a href="{{ route('candidate.resumes.download', $resume) }}" class="inline-flex min-h-9 items-center rounded-lg border border-slate-200 px-3 text-xs font-semibold text-slate-700 transition hover:border-sky-500 hover:text-sky-800">Tải xuống</a>
                            </div>
                        </div>

                        <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-4">
                            <form method="POST" action="{{ route('candidate.resumes.default', $resume) }}" data-set-default-form @if ($resume->is_default) hidden @endif>
                                @csrf
                                @method('PATCH')
                                <button type="submit" data-set-default-button style="background-color:#eff6ff;color:#1e40af;border-color:#bfdbfe" class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-3.5 text-xs font-bold shadow-sm transition hover:bg-sky-100 focus:outline-none focus:ring-4 focus:ring-sky-100"><svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" class="size-4"><path d="m10 1.75 2.5 5.08 5.61.82-4.06 3.96.96 5.59L10 14.56l-5.01 2.64.96-5.59L1.89 7.65l5.61-.82L10 1.75Z"/></svg>Đặt làm CV mặc định</button>
                            </form>
                            <form method="POST" action="{{ route('candidate.resumes.destroy', $resume) }}" onsubmit="return confirm('CV đã dùng để ứng tuyển sẽ vẫn được lưu cho nhà tuyển dụng xem. Bạn có chắc muốn xóa CV này khỏi danh sách?')" class="ml-auto">
                                @csrf
                                @method('DELETE')
                                <button type="submit" style="background-color:#fff1f2;color:#be123c;border-color:#fecdd3" class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-3.5 text-xs font-semibold transition hover:bg-rose-100 focus:outline-none focus:ring-4 focus:ring-rose-100"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" class="size-4"><path d="M3.5 5.5h13m-11.5 0 .8 11h9.4l.8-11M7.5 5.5V3.75h5V5.5m-4 3v5m3-5v5"/></svg>Xóa CV</button>
                            </form>
                        </div>
                    </article>
                @empty
                    <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-5 py-12 text-center">
                        <span aria-hidden="true" class="mx-auto grid size-14 place-items-center rounded-2xl bg-sky-50 text-2xl text-sky-800">▤</span>
                        <h2 class="mt-4 font-semibold text-slate-900">Bạn chưa có CV nào</h2>
                        <p class="mt-1 text-sm text-slate-500">Tải lên CV PDF để sẵn sàng ứng tuyển.</p>
                    </div>
                @endforelse
            </div>

            <aside class="rounded-2xl border border-sky-200 bg-gradient-to-b from-sky-50 to-white p-5 shadow-sm sm:sticky sm:top-24 sm:p-6">
                <span class="inline-flex items-center gap-2 rounded-full bg-sky-100 px-3 py-1 text-xs font-semibold uppercase tracking-[0.12em] text-sky-900"><span aria-hidden="true">＋</span> Thêm hồ sơ</span>
                <h2 class="mt-3 font-signage text-2xl font-extrabold tracking-wide uppercase">Tải CV lên</h2>
                <p class="mt-2 text-sm leading-6 text-slate-600">Hỗ trợ PDF, dung lượng tối đa 10 MB. CV đầu tiên sẽ được đặt làm mặc định.</p>

                <form method="POST" action="{{ route('candidate.resumes.store') }}" enctype="multipart/form-data" class="mt-5 space-y-4">
                    @csrf
                    <div>
                        <label for="title" class="mb-1.5 block text-sm font-medium text-slate-800">Tên CV <span class="font-normal text-slate-500">(không bắt buộc)</span></label>
                        <input id="title" name="title" type="text" maxlength="255" value="{{ old('title') }}" placeholder="Ví dụ: CV Marketing 2026" class="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-sky-600 focus:ring-4 focus:ring-sky-600/10">
                        @error('title')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="file" class="mb-1.5 block text-sm font-medium text-slate-800">Chọn tệp PDF <span class="text-rose-600">*</span></label>
                        <input id="file" name="file" type="file" accept="application/pdf,.pdf" required class="block min-h-11 w-full cursor-pointer rounded-xl border border-dashed border-sky-300 bg-white text-sm text-slate-600 transition hover:border-sky-500 file:mr-3 file:h-11 file:border-0 file:bg-sky-100 file:px-3 file:font-semibold file:text-sky-900 hover:file:bg-sky-200">
                        @error('file')<p class="mt-1 text-xs text-rose-700">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-lg bg-sky-700 px-4 text-sm font-semibold text-white transition hover:bg-sky-800 focus:outline-none focus:ring-4 focus:ring-sky-700/20">Tải CV lên <span aria-hidden="true">↑</span></button>
                </form>
            </aside>
        </div>
    </section>
    <script>
        (() => {
            const showSuccessToast = () => {
                const toast = document.createElement('div');
                toast.className = 'fixed inset-x-4 top-4 z-50 mx-auto flex max-w-md items-start gap-3 rounded-2xl border border-emerald-200 bg-white p-4 text-left text-emerald-950 shadow-xl shadow-slate-900/15 sm:inset-x-auto sm:right-5';
                toast.setAttribute('role', 'status');
                toast.setAttribute('aria-live', 'polite');
                toast.innerHTML = '<span class="grid size-9 shrink-0 place-items-center rounded-full bg-emerald-100 text-emerald-700" aria-hidden="true"><svg viewBox="0 0 20 20" fill="currentColor" class="size-5"><path fill-rule="evenodd" d="M16.704 5.29a1 1 0 0 1 .006 1.414l-7.25 7.312a1 1 0 0 1-1.42.006l-3.75-3.688a1 1 0 1 1 1.403-1.426l3.04 2.987 6.557-6.611a1 1 0 0 1 1.414.006Z" clip-rule="evenodd" /></svg></span><div class="min-w-0 flex-1 pt-1"><p class="text-sm font-semibold">Thành công</p><p class="mt-0.5 text-sm leading-5 text-slate-600">Đặt CV mặc định thành công.</p></div><button type="button" aria-label="Đóng thông báo" class="grid size-8 shrink-0 place-items-center rounded-lg text-slate-400 transition hover:bg-slate-100 hover:text-slate-700"><svg viewBox="0 0 20 20" fill="currentColor" class="size-4"><path d="M4.22 4.22a.75.75 0 0 1 1.06 0L10 8.94l4.72-4.72a.75.75 0 1 1 1.06 1.06L11.06 10l4.72 4.72a.75.75 0 1 1-1.06 1.06L10 11.06l-4.72 4.72a.75.75 0 1 1-1.06-1.06L8.94 10 4.22 5.28a.75.75 0 0 1 0-1.06Z" /></svg></button>';
                const dismiss = () => toast.remove();
                toast.querySelector('button').addEventListener('click', dismiss);
                document.body.append(toast);
                window.setTimeout(dismiss, 5000);
            };
            document.querySelectorAll('[data-set-default-form]').forEach((form) => {
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const button = form.querySelector('[data-set-default-button]');
                    const selectedCard = form.closest('[data-resume-card]');
                    if (button) button.disabled = true;

                    try {
                        const response = await fetch(form.action, {
                            method: 'POST',
                            body: new FormData(form),
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });

                        if (!response.ok || !(await response.json()).ok) {
                            throw new Error('Could not set the default resume.');
                        }

                        document.querySelectorAll('[data-resume-card]').forEach((card) => {
                            const isDefault = card === selectedCard;
                            card.dataset.isDefault = String(isDefault);
                            card.classList.toggle('border-sky-300', isDefault);
                            card.classList.toggle('ring-2', isDefault);
                            card.classList.toggle('ring-sky-100', isDefault);
                            card.classList.toggle('border-slate-200', !isDefault);
                            card.querySelector('[data-resume-default-badge]')?.toggleAttribute('hidden', !isDefault);
                            const defaultForm = card.querySelector('[data-set-default-form]');
                            if (defaultForm) defaultForm.hidden = isDefault;
                        });

                        const defaultCount = document.querySelector('[data-default-resume-count]');
                        if (defaultCount) defaultCount.textContent = '1';
                        showSuccessToast();
                    } catch {
                        if (button) button.disabled = false;
                    }
                });
            });
        })();
    </script>
@endsection
