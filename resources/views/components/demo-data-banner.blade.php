@if (config('demo_mode.enabled'))
    @if (config('demo_mode.banner_visible', true))
        <aside role="status" aria-label="Synthetic demonstration data notice" class="border-b-4 border-purple-950 bg-purple-800 px-4 py-3 text-center text-sm font-semibold text-white shadow-sm sm:text-base">
            <strong class="font-extrabold tracking-wide">DEMO MODE — SYNTHETIC DATA ONLY.</strong>
            This environment contains fictitious activity, not real student records or self-reported emotional histories.
            Do not enter official student information.
        </aside>
    @else
        @if (config('demo_mode.badge_visible', true))
            <div class="flex justify-end px-4 py-2" role="status" aria-label="Demo mode is active">
                <span data-demo-badge class="inline-flex items-center rounded-full border border-purple-200 bg-purple-50 px-2.5 py-1 text-xs font-bold tracking-wide text-purple-800">Demo</span>
            </div>
        @else
            <p data-demo-disclosure class="sr-only">Demo Mode is active. This environment contains synthetic student activity, not real student records or self-reported emotional histories.</p>
        @endif
    @endif
@endif
