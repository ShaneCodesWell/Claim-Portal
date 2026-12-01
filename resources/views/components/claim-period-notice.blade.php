@props(['policy' => null, 'field', 'enforce' => true])

@php
    $start = $policy?->start_date;
    $end = $policy?->end_date;
    $expired = $end && $end->copy()->startOfDay()->lt(today());
    $maxDay = $expired ? $end : today();
@endphp

@if ($start && $end)
    <div
        class="mx-4 sm:mx-6 md:mx-8 my-4 flex items-start gap-2 rounded-lg border px-3 py-2.5 text-sm
        {{ $expired ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-blue-100 bg-blue-50 text-blue-800' }}">
        <i class="fas fa-circle-info mt-0.5 shrink-0"></i>
        <p>
            @if ($expired)
                This policy expired on <strong>{{ $end->format('d M Y') }}</strong>. You can still file a claim,
                but the incident must have happened between <strong>{{ $start->format('d M Y') }}</strong> and
                <strong>{{ $end->format('d M Y') }}</strong>.
            @else
                Policy period: <strong>{{ $start->format('d M Y') }}</strong> to
                <strong>{{ $end->format('d M Y') }}</strong>. The incident must have happened within this period.
            @endif
        </p>
    </div>
@endif

@if ($enforce && $start && $end)
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const el = document.querySelector('[name="{{ $field }}"]');
            if (!el) return;
            const dt = el.type === 'datetime-local';
            el.min = '{{ $start->toDateString() }}' + (dt ? 'T00:00' : '');
            el.max = '{{ $maxDay->toDateString() }}' + (dt ? 'T23:59' : '');
        });
    </script>
@endif
