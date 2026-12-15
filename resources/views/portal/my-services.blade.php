<div class="space-y-6">
    @forelse ($services as $service)
        <section class="rounded-lg border border-gray-200 bg-white p-4">
            <header class="flex flex-wrap items-baseline justify-between gap-2">
                <h3 class="text-lg font-semibold">{{ $service->name }}</h3>
                <span class="text-sm text-gray-600">
                    {{ ucfirst($service->status) }}@if ($service->nextDueDate) &middot; Next due {{ $service->nextDueDate->toDateString() }}@endif
                </span>
            </header>
            @if ($service->contactLabel)
                <p class="text-sm text-gray-600">Your contact: {{ $service->contactLabel }}</p>
            @endif

            @foreach ($service->cycles as $cycle)
                <div class="mt-4 border-t border-gray-100 pt-3">
                    <h4 class="font-medium">{{ $cycle['period_label'] }} <span class="text-sm font-normal text-gray-600">({{ str_replace('_', ' ', $cycle['status']) }}@if ($cycle['due_date']), due {{ $cycle['due_date']->toDateString() }}@endif)</span></h4>

                    @if ($cycle['stages'] !== [])
                        <ol class="mt-2 flex flex-wrap gap-2">
                            @foreach ($cycle['stages'] as $stage)
                                @php
                                    $colour = match ($stage['status']) {
                                        'done' => 'bg-green-100 text-green-800',
                                        'delayed' => 'bg-red-100 text-red-800',
                                        'in_progress' => 'bg-blue-100 text-blue-800',
                                        default => 'bg-gray-100 text-gray-800',
                                    };
                                @endphp
                                <li class="rounded-full px-3 py-1 text-sm {{ $colour }}" data-stage-status="{{ $stage['status'] }}">
                                    <span class="font-medium">{{ $stage['name'] }}</span>
                                    <span class="block text-xs">
                                        Planned {{ $stage['planned_date']?->toDateString() ?? '-' }}
                                        &middot; Actual {{ $stage['actual_date']?->toDateString() ?? '-' }}
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    @endif

                    @foreach ($cycle['notes'] as $note)
                        <p class="mt-2 text-sm">{{ $note['body'] }}@if ($note['filing_reference']) <span class="text-gray-600">(Ref: {{ $note['filing_reference'] }})</span>@endif</p>
                    @endforeach

                    @if ($cycle['files'] !== [])
                        <ul class="mt-2 list-disc pl-5 text-sm">
                            @foreach ($cycle['files'] as $file)
                                <li>
                                    @if ($file['url'])
                                        <a class="text-blue-700 underline" href="{{ $file['url'] }}">{{ $file['label'] }}</a>
                                    @else
                                        {{ $file['label'] }}
                                    @endif
                                    <span class="text-gray-600">({{ $file['kind'] }})</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach
        </section>
    @empty
        <p class="text-gray-600">You have no services yet.</p>
    @endforelse
</div>
