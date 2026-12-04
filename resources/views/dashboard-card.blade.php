<div class="col-md-6">
    <x-card class="h-100">
        <div class="d-flex align-items-center justify-content-between">
            <div><div class="text-body-secondary small mb-2">@lang('Total Sessions')</div><div class="display-6 fw-bold">{{ number_format(\Arrocy\Whatsapp\Models\Session::where('user_id', auth()->id())->count()) }}</div></div>
            <span class="stat-icon"><i class="fa-solid fa-mobile-screen"></i></span>
        </div>
        <a href="{{ route('whatsapp.session.index') }}" class="small">@lang('Manage Sessions') <i class="fa-solid fa-arrow-right ms-1"></i></a>
    </x-card>
</div>
