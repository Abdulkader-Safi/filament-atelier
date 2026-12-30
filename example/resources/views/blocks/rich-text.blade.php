<section {{ $shared->class(['px-6 py-20']) }}>
    <div class="mx-auto max-w-2xl">
        @if ($heading = $attributes['heading'] ?? null)
            <h2 class="text-3xl font-semibold tracking-tight text-balance text-slate-900">{{ $heading }}</h2>
        @endif

        {{-- The editor's HTML, rendered as HTML, so it is sanitised rather than
             escaped. Any block view that prints rich text has to do the same. --}}
        <div class="prose prose-slate mt-6 max-w-none prose-a:text-teal-700">
            {!! \Illuminate\Support\Str::sanitizeHtml($attributes['body'] ?? '') !!}
        </div>
    </div>
</section>
