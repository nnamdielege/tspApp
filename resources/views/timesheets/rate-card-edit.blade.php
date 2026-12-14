@php
    use App\Services\Timesheets\Format;
    $isNew = ! $card->exists;
    $field = 'mt-1 w-full rounded border-gray-300 dark:bg-gray-700 text-sm disabled:bg-gray-100 disabled:text-gray-500';
    $hourly = old('hourly_rate', $card->hourly_rate_cents !== null ? number_format($card->hourly_rate_cents / 100, 2, '.', '') : '');
    $gst = old('gst_percent', $card->gst_rate !== null ? rtrim(rtrim(number_format($card->gst_rate * 100, 2, '.', ''), '0'), '.') : '10');
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 dark:text-gray-100 leading-tight">
            {{ $partner->name }}: {{ $isNew ? 'add historical rate card' : 'rate card #'.$card->id }}
        </h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Cards for the same partner cannot overlap. A blank end date means the card is open-ended.
            @if($isNew) A historical card covers a closed period, before or between existing cards. @endif
        </p>
        @include('timesheets.partials.nav')
    </x-slot>

    <div class="py-10">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6 text-sm text-gray-700 dark:text-gray-200">
            @include('timesheets.partials.flash')

            <form method="POST" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6 space-y-6"
                  action="{{ $isNew ? route('timesheets.rate-cards.historical.store', $partner) : route('timesheets.rate-cards.update', $card) }}">
                @csrf
                @unless($isNew) @method('PUT') @endunless

                <section>
                    <h3 class="text-lg font-semibold mb-2">Dates</h3>
                    <div class="grid grid-cols-2 gap-4 max-w-md">
                        <label class="block">Effective from
                            <input type="date" name="effective_from" required value="{{ old('effective_from', $card->effective_from) }}" class="{{ $field }}">
                        </label>
                        <label class="block">Effective to {{ $isNew ? '' : '(blank = open-ended)' }}
                            <input type="date" name="effective_to" @required($isNew) value="{{ old('effective_to', $card->effective_to) }}" class="{{ $field }}">
                        </label>
                    </div>
                    <p class="text-xs text-gray-500 mt-2">
                        Other {{ $partner->name }} cards:
                        @forelse($siblings->where('id', '!=', $card->id) as $s)
                            <a href="{{ route('timesheets.rate-cards.edit', $s) }}" class="underline">#{{ $s->id }} {{ $s->effective_from }} → {{ $s->effective_to ?? 'open' }}</a>@if(! $loop->last), @endif
                        @empty
                            none.
                        @endforelse
                    </p>
                </section>

                <section>
                    <h3 class="text-lg font-semibold mb-2">Rates and rules</h3>
                    @if(! $isNew && $usage['total'] > 0 && ! $ratesEditable)
                        <p class="mb-3 p-3 rounded bg-amber-100 text-amber-900">
                            Used by {{ $usage['total'] }} {{ Str::plural('timesheet', $usage['total']) }} — create a new version to change rates.
                            <span class="text-xs">({{ $usage['locked'] }} approved or invoiced.)</span>
                        </p>
                    @elseif(! $isNew && $usage['total'] > 0)
                        <p class="mb-3 p-3 rounded bg-sky-50 text-sky-900 border border-sky-200">
                            Used by {{ $usage['total'] }} draft/submitted {{ Str::plural('timesheet', $usage['total']) }}. Changing rates recalculates them.
                        </p>
                    @endif

                    <fieldset @disabled(! $ratesEditable) class="grid grid-cols-2 md:grid-cols-4 gap-4">
                        <label class="block">Hourly rate ($)
                            <input name="hourly_rate" type="number" step="0.01" min="0" required value="{{ $hourly }}" class="{{ $field }}">
                        </label>
                        <label class="block">Minimum (min)
                            <input name="min_billable_minutes" type="number" min="0" required value="{{ old('min_billable_minutes', $card->min_billable_minutes ?? 0) }}" class="{{ $field }}">
                        </label>
                        <label class="block">Travel start (min)
                            <input name="travel_start_minutes" type="number" min="0" required value="{{ old('travel_start_minutes', $card->travel_start_minutes ?? 0) }}" class="{{ $field }}">
                        </label>
                        <label class="block">Travel end (min)
                            <input name="travel_end_minutes" type="number" min="0" required value="{{ old('travel_end_minutes', $card->travel_end_minutes ?? 0) }}" class="{{ $field }}">
                        </label>
                        <label class="flex items-center gap-2 pt-5">
                            <input type="hidden" name="travel_counts_toward_minimum" value="0">
                            <input type="checkbox" name="travel_counts_toward_minimum" value="1" @checked(old('travel_counts_toward_minimum', $card->travel_counts_toward_minimum))> Travel counts toward minimum
                        </label>
                        <label class="block">Rounding (min)
                            <input name="rounding_increment_minutes" type="number" min="1" max="60" required value="{{ old('rounding_increment_minutes', $card->rounding_increment_minutes ?? 15) }}" class="{{ $field }}">
                        </label>
                        <label class="block">Rounding mode
                            <select name="rounding_mode" class="{{ $field }}">
                                <option value="up" @selected(old('rounding_mode', $card->rounding_mode ?? 'up') === 'up')>Up</option>
                                <option value="nearest" @selected(old('rounding_mode', $card->rounding_mode) === 'nearest')>Nearest</option>
                            </select>
                        </label>
                        <label class="block">GST (%)
                            <input name="gst_percent" type="number" step="0.01" min="0" max="100" required value="{{ $gst }}" class="{{ $field }}">
                        </label>
                        <label class="block">Billing basis
                            <select name="billing_basis" class="{{ $field }}">
                                @foreach(['day', 'run', 'job'] as $b)
                                    <option value="{{ $b }}" @selected(old('billing_basis', $card->billing_basis ?? 'day') === $b)>{{ ucfirst($b) }}</option>
                                @endforeach
                            </select>
                        </label>
                    </fieldset>

                    @if(! $isNew && $ratesEditable && $usage['recalculable'] > 0)
                        <label class="flex items-center gap-2 mt-4 p-3 rounded border border-indigo-300">
                            <input type="checkbox" name="recalculate" value="1" @checked(old('recalculate'))>
                            Recalculate {{ $usage['recalculable'] }} draft/submitted {{ Str::plural('timesheet', $usage['recalculable']) }}
                            <span class="text-xs text-gray-500">(needed to change rates; approved and invoiced timesheets are never touched)</span>
                        </label>
                    @endif
                </section>

                <div class="flex gap-3">
                    <button class="px-5 py-2 bg-indigo-600 text-white rounded">{{ $isNew ? 'Create historical card' : 'Save changes' }}</button>
                    <a href="{{ route('timesheets.rate-cards.index') }}#partner-{{ $partner->id }}" class="px-5 py-2 bg-gray-200 dark:bg-gray-600 rounded">Back</a>
                </div>
            </form>

            @unless($isNew)
                <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6">
                    <h3 class="text-lg font-semibold mb-2">Change history</h3>
                    <table class="min-w-full">
                        <thead class="text-xs uppercase text-gray-500 bg-gray-50 dark:bg-gray-700">
                            <tr><th class="px-3 py-2 text-left">When</th><th class="px-3 py-2 text-left">Who</th><th class="px-3 py-2 text-left">Field</th>
                                <th class="px-3 py-2 text-left">From</th><th class="px-3 py-2 text-left">To</th></tr>
                        </thead>
                        <tbody class="divide-y dark:divide-gray-700">
                            @forelse($history as $change)
                                <tr>
                                    <td class="px-3 py-2 whitespace-nowrap">{{ $change->created_at?->setTimezone(config('timesheets.timezone'))->format('j M Y g:ia') }}</td>
                                    <td class="px-3 py-2">{{ $change->user?->name ?? 'system' }}</td>
                                    <td class="px-3 py-2">{{ str_replace('_', ' ', $change->field) }}</td>
                                    <td class="px-3 py-2 text-gray-500">{{ $change->old_value ?? '—' }}</td>
                                    <td class="px-3 py-2">{{ $change->new_value ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-3 py-3 text-gray-500">No recorded changes. Changes are tracked from this release on.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endunless
        </div>
    </div>
</x-app-layout>
