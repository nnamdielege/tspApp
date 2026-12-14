@php use App\Services\Timesheets\Format; @endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 dark:text-gray-100 leading-tight">Delivery partners &amp; rate cards</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">Rate cards are versioned and cannot overlap. Dates can be edited on any card. Rates can be edited while no approved or invoiced timesheet uses the card; otherwise create a new version, and the previous card ends the day before it starts.</p>
        @include('timesheets.partials.nav')
    </x-slot>

    @php
        $field = 'mt-1 w-full rounded border-gray-300 dark:bg-gray-700 text-sm';
    @endphp

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6 text-sm text-gray-700 dark:text-gray-200">
            @include('timesheets.partials.flash')

            @foreach($partners as $partner)
                @php($current = $partner->rateCards->first(fn ($c) => $c->effective_from <= $today && (! $c->effective_to || $c->effective_to >= $today)))
                <div id="partner-{{ $partner->id }}" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6" x-data="{ newVersion: false }">
                    <form method="POST" action="{{ route('timesheets.partners.update', $partner) }}" class="flex flex-wrap items-end gap-3 mb-4">
                        @csrf @method('PUT')
                        <label class="block">Name <input name="name" value="{{ $partner->name }}" class="{{ $field }}"></label>
                        <label class="block">ABN <input name="abn" value="{{ $partner->abn }}" class="{{ $field }}"></label>
                        <label class="block">Contact email <input name="contact_email" type="email" value="{{ $partner->contact_email }}" class="{{ $field }}"></label>
                        <label class="flex items-center gap-2 pb-2"><input type="checkbox" name="is_active" value="1" @checked($partner->is_active)> Active</label>
                        <button class="px-3 py-2 bg-gray-200 dark:bg-gray-600 rounded">Save partner</button>
                    </form>

                    <table class="min-w-full mb-4">
                        <thead class="text-xs uppercase text-gray-500 bg-gray-50 dark:bg-gray-700">
                            <tr>
                                <th class="px-3 py-2 text-left">Effective</th><th class="px-3 py-2 text-right">Rate</th>
                                <th class="px-3 py-2 text-right">Minimum</th><th class="px-3 py-2 text-right">Travel</th>
                                <th class="px-3 py-2 text-left">Travel in min?</th><th class="px-3 py-2 text-left">Rounding</th>
                                <th class="px-3 py-2 text-right">GST</th><th class="px-3 py-2 text-left">Basis</th>
                                <th class="px-3 py-2 text-right">Timesheets</th><th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y dark:divide-gray-700">
                            @forelse($partner->rateCards as $card)
                                <tr class="{{ $current?->id === $card->id ? 'bg-green-50 dark:bg-green-900/20' : '' }}">
                                    <td class="px-3 py-2">{{ $card->effective_from }} → {{ $card->effective_to ?? 'open' }} @if($current?->id === $card->id)<span class="text-xs text-green-700">current</span>@endif</td>
                                    <td class="px-3 py-2 text-right">{{ Format::money($card->hourly_rate_cents) }}/h</td>
                                    <td class="px-3 py-2 text-right">{{ Format::duration($card->min_billable_minutes) }}</td>
                                    <td class="px-3 py-2 text-right">{{ $card->travel_start_minutes }} + {{ $card->travel_end_minutes }} min</td>
                                    <td class="px-3 py-2">{{ $card->travel_counts_toward_minimum ? 'Yes' : 'No' }}</td>
                                    <td class="px-3 py-2">{{ $card->rounding_increment_minutes }} min {{ $card->rounding_mode }}</td>
                                    <td class="px-3 py-2 text-right">{{ rtrim(rtrim(number_format($card->gst_rate * 100, 2), '0'), '.') }}%</td>
                                    <td class="px-3 py-2">{{ $card->billing_basis }}</td>
                                    <td class="px-3 py-2 text-right">{{ $card->timesheets_count }}</td>
                                    <td class="px-3 py-2 text-right"><a href="{{ route('timesheets.rate-cards.edit', $card) }}" class="text-indigo-600 hover:underline">Edit</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="10" class="px-3 py-3 text-amber-700">No rate card yet. Timesheets can't be created for this partner until one is added.</td></tr>
                            @endforelse
                        </tbody>
                    </table>

                    <button type="button" @click="newVersion = !newVersion" class="px-3 py-2 bg-indigo-600 text-white rounded">New rate card version</button>
                    <a href="{{ route('timesheets.rate-cards.historical.create', $partner) }}" class="ml-2 px-3 py-2 bg-white dark:bg-gray-700 border border-indigo-600 text-indigo-700 dark:text-indigo-200 rounded">Add historical card</a>

                    <form x-show="newVersion" x-cloak method="POST" action="{{ route('timesheets.rate-cards.store', $partner) }}" class="mt-4 grid grid-cols-2 md:grid-cols-5 gap-3">
                        @csrf
                        @php($base = $current ?? $partner->rateCards->first())
                        <label class="block">Hourly rate ($) <input name="hourly_rate" type="number" step="0.01" min="0" required value="{{ $base ? number_format($base->hourly_rate_cents / 100, 2, '.', '') : '' }}" class="{{ $field }}"></label>
                        <label class="block">Minimum (min) <input name="min_billable_minutes" type="number" min="0" required value="{{ $base->min_billable_minutes ?? 0 }}" class="{{ $field }}"></label>
                        <label class="block">Travel start (min) <input name="travel_start_minutes" type="number" min="0" required value="{{ $base->travel_start_minutes ?? 0 }}" class="{{ $field }}"></label>
                        <label class="block">Travel end (min) <input name="travel_end_minutes" type="number" min="0" required value="{{ $base->travel_end_minutes ?? 0 }}" class="{{ $field }}"></label>
                        <label class="flex items-center gap-2 pt-5"><input type="checkbox" name="travel_counts_toward_minimum" value="1" @checked($base?->travel_counts_toward_minimum)> Travel counts toward minimum</label>
                        <label class="block">Rounding (min) <input name="rounding_increment_minutes" type="number" min="1" max="60" required value="{{ $base->rounding_increment_minutes ?? 15 }}" class="{{ $field }}"></label>
                        <label class="block">Rounding mode
                            <select name="rounding_mode" class="{{ $field }}">
                                <option value="up" @selected(($base->rounding_mode ?? 'up') === 'up')>Up</option>
                                <option value="nearest" @selected(($base->rounding_mode ?? '') === 'nearest')>Nearest</option>
                            </select>
                        </label>
                        <label class="block">GST (%) <input name="gst_percent" type="number" step="0.01" min="0" max="100" required value="{{ $base ? $base->gst_rate * 100 : 10 }}" class="{{ $field }}"></label>
                        <label class="block">Billing basis
                            <select name="billing_basis" class="{{ $field }}">
                                @foreach(['day', 'run', 'job'] as $b)
                                    <option value="{{ $b }}" @selected(($base->billing_basis ?? 'day') === $b)>{{ ucfirst($b) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="block">Effective from <input name="effective_from" type="date" required value="{{ $today }}" class="{{ $field }}"></label>
                        <div class="col-span-2 md:col-span-5"><button class="px-4 py-2 bg-green-600 text-white rounded">Create version</button></div>
                    </form>
                </div>
            @endforeach

            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6">
                <h3 class="text-lg font-semibold">Contractor drivers</h3>
                <p class="text-xs text-gray-500 mb-3">Drivers linked to a delivery partner are contractors. Only they can clock on in the driver app, and their runs are attached to their timesheet automatically. Drivers with no partner are in-house.</p>
                <table class="min-w-full">
                    <thead class="text-xs uppercase text-gray-500 bg-gray-50 dark:bg-gray-700">
                        <tr><th class="px-3 py-2 text-left">Driver</th><th class="px-3 py-2 text-left">Role</th><th class="px-3 py-2 text-left">Delivery partner</th></tr>
                    </thead>
                    <tbody class="divide-y dark:divide-gray-700">
                        @forelse($drivers as $driver)
                            <tr>
                                <td class="px-3 py-2">{{ $driver->name }} <span class="text-xs text-gray-400">{{ $driver->email }}</span></td>
                                <td class="px-3 py-2">{{ $driver->role }}</td>
                                <td class="px-3 py-2">
                                    <form method="POST" action="{{ route('timesheets.contractors.update', $driver) }}" class="flex gap-2">
                                        @csrf @method('PUT')
                                        <select name="delivery_partner_id" class="rounded border-gray-300 dark:bg-gray-700 text-sm" onchange="this.form.submit()">
                                            <option value="">— In-house (not a contractor) —</option>
                                            @foreach($partners as $p)
                                                <option value="{{ $p->id }}" @selected((int) $driver->delivery_partner_id === $p->id)>{{ $p->name }}</option>
                                            @endforeach
                                        </select>
                                        <noscript><button class="px-3 py-1 bg-gray-200 rounded">Save</button></noscript>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-3 py-3 text-gray-500">No driver or employee accounts.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <form method="POST" action="{{ route('timesheets.partners.store') }}" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6 flex flex-wrap items-end gap-3">
                @csrf
                <h3 class="w-full text-lg font-semibold">Add delivery partner</h3>
                <label class="block">Name <input name="name" required class="{{ $field }}"></label>
                <label class="block">ABN <input name="abn" class="{{ $field }}"></label>
                <label class="block">Contact email <input name="contact_email" type="email" class="{{ $field }}"></label>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded">Add partner</button>
            </form>
        </div>
    </div>
</x-app-layout>
