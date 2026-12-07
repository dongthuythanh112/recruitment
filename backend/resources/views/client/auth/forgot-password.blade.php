@extends('client.layouts.app')

@section('title', 'Quên mật khẩu')
@section('description', 'Yêu cầu liên kết đặt lại mật khẩu tài khoản Việc Ngon.')

@section('content')
    <section class="relative isolate flex min-h-full items-center overflow-hidden bg-board px-4 py-10 text-paper sm:py-14 lg:py-20">
        <div aria-hidden="true" class="pointer-events-none absolute -top-36 right-[-5rem] -z-10 size-[28rem] rounded-full border border-flap/15 sm:right-[-2rem]"></div>
        <div aria-hidden="true" class="pointer-events-none absolute -top-20 right-8 -z-10 size-[20rem] rounded-full border border-flap/10"></div>

        <div class="mx-auto grid w-full max-w-5xl overflow-hidden rounded-2xl border border-white/10 bg-paper text-ink shadow-2xl shadow-black/30 lg:grid-cols-[0.85fr_1.15fr]">
            <aside class="relative hidden flex-col justify-between overflow-hidden bg-flap p-8 text-ink sm:flex lg:p-10">
                <div aria-hidden="true" class="absolute -right-20 -bottom-24 size-72 rounded-full border-[28px] border-ink/5"></div>
                <div class="relative">
                    <span class="inline-flex items-center gap-2 rounded-full border border-ink/15 bg-ink/5 px-3 py-1.5 text-xs font-semibold uppercase tracking-[0.14em]">
                        <span class="size-1.5 rounded-full bg-signal"></span>
                        Việc Ngon
                    </span>
                    <h1 class="mt-8 font-signage text-5xl leading-[1.03] font-extrabold tracking-wide uppercase lg:text-6xl">
                        Lấy lại<br>quyền truy cập.
                    </h1>
                    <p class="mt-5 max-w-sm text-sm leading-6 text-ink/75">
                        Đừng lo lắng nếu bạn quên mật khẩu. Chỉ cần nhập email đã đăng ký, chúng tôi sẽ gửi liên kết đặt lại mật khẩu an toàn cho bạn.
                    </p>
                </div>

                <div class="relative mt-10 border-t border-ink/15 pt-5">
                    <p class="text-xs font-semibold uppercase tracking-[0.15em] text-ink/60">Bảo mật tài khoản</p>
                    <p class="mt-1 text-sm text-ink/75">Liên kết đặt lại mật khẩu chỉ có hiệu lực trong thời gian ngắn.</p>
                </div>
            </aside>

            <div class="p-6 sm:p-8 lg:p-10">
                <div class="mb-6">
                    <p class="text-sm font-semibold text-signal">Khôi phục tài khoản</p>
                    <h2 class="mt-1 font-signage text-4xl font-extrabold tracking-wide uppercase sm:text-5xl">Quên mật khẩu?</h2>
                    <p class="mt-2 text-sm leading-6 text-ink/65">
                        Nhập email bạn đã đăng ký. Nếu email thuộc về một tài khoản, chúng tôi sẽ gửi liên kết để đặt mật khẩu mới.
                    </p>
                </div>

                @if (session('status'))
                    <div role="status" class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                        {{ session('status') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div role="alert" class="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        <ul class="list-inside list-disc space-y-0.5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="email" class="mb-1.5 block text-sm font-medium">Email <span class="text-signal">*</span></label>
                        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="email" required autofocus class="min-h-12 w-full rounded-xl border border-ink/15 bg-white px-3.5 text-sm text-ink outline-none transition placeholder:text-ink/35 focus:border-teal-700 focus:ring-4 focus:ring-teal-700/10" placeholder="ban@email.com">
                    </div>

                    <button type="submit" class="flex min-h-12 w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-ink px-5 text-sm font-semibold text-paper transition hover:bg-signal focus:outline-none focus:ring-4 focus:ring-signal/20">
                        Gửi liên kết đặt lại mật khẩu
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="block size-[18px] shrink-0" aria-hidden="true"><path d="M5 12h14m-7-7 7 7-7 7" /></svg>
                    </button>
                </form>

                <p class="mt-6 text-center text-sm text-ink/65">
                    Đã nhớ lại mật khẩu?
                    <a href="{{ route('login') }}" class="font-semibold text-signal underline underline-offset-4 hover:text-ink">Quay lại đăng nhập</a>
                </p>
            </div>
        </div>
    </section>
@endsection
