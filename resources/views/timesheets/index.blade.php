@php use App\Services\Timesheets\Format; @endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 dark:text-gray-100 leading-tight">Contractor Timesheets</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">Delivery partner driver bookings, minimums and costs.</p>
        @include('timesheets.partials.nav')
    </x-slot>

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @include('timesheets.partials.flash')

            @if($staleCount)
                <div class="bg-red-100 text-red-800 p-4 rounded mb-6 text-sm flex justify-between items-center">
                    <span>{{ $staleCount }} {{ Str::plural('timesheet', $staleCount) }} {{ $staleCount === 1 ? 'has' : 'have' }} been open for more than {{ $staleHours }}h. The driver probably forgot to clock off. Set a finish time on each one.</span>
                    @if(($filters['open'] ?? null) !== 'stale')
                        <a href="{{ route('timesheets.index', ['open' => 'stale']) }}" class="underline font-medium">Show them</a>
                    @else
                        <a href="{{ route('timesheets.index') }}" class="underline font-medium">Show all</a>
                    @endif
                </div>
            @endif

            <form method="GET" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-4 mb-6 grid grid-cols-2 md:grid-cols-6 gap-3 text-sm">
                <select name="partner_id" class="rounded border-gray-300 dark:bg-gray-700 dark:text-gray-100">
                    <option value="">All partners</option>
                    @foreach($partners as $p)
                        <option value="{{ $p->id }}" @selected($filters['partner_id'] == $p->id)>{{ $p->name }}</option>
                    @endforeach
                </select>
                <select name="driver_id" class="rounded border-gray-300 dark:bg-gray-700 dark:text-gray-100">
                    <option value="">All drivers</option>
                    @foreach($drivers as $d)
                        <option value="{{ $d->id }}" @selected($filters['driver_id'] == $d->id)>{{ $d->name }}</option>
                    @endforeach
                </select>
                <input type="date" name="from" value="{{ $filters['from'] }}" class="rounded border-gray-300 dark:bg-gray-700 dark:text-gray-100" title="From">
                <input type="date" name="to" value="{{ $filters['to'] }}" class="rounded border-gray-300 dark:bg-gray-700 dark:text-gray-100" title="To">
                <select name="status" class="rounded border-gray-300 dark:bg-gray-700 dark:text-gray-100">
                    <option value="">Any status</option>
                    @foreach(\App\Models\DriverTimesheet::STATUSES as $s)
                        <option value="{{ $s }}" @selected($filters['status'] === $s)>{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
                <div class="flex gap-2">
                    <button class="px-4 py-2 bg-indigo-600 text-white rounded">Filter</button>
                    <a href="{{ route('timesheets.export', array_filter($filters)) }}" class="px-4 py-2 bg-gray-200 dark:bg-gray-600 dark:text-gray-100 rounded"
                       title="CSV of approved timesheets (or the chosen status) for these filters">CSV</a>
                </div>
            </form>

            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border overflow-x-auto">
                <table class="min-w-full text-sm text-gray-700 dark:text-gray-200">
                    <thead class="bg-gray-50 dark:bg-gray-700 text-xs uppercase text-gray-500 dark:text-gray-300">
                        <tr>
                            <th class="px-4 py-3 text-left">Date</th>
                            <th class="px-4 py-3 text-left">Driver</th>
                            <th class="px-4 py-3 text-left">Partner</th>
                            <th class="px-4 py-3 text-left">Status</th>
                            <th class="px-4 py-3 text-right">Worked</th>
                            <th class="px-4 py-3 text-right">Billable</th>
                            <th class="px-4 py-3 text-right">Ex GST</th>
                            <th class="px-4 py-3 text-right">GST</th>
                            <th class="px-4 py-3 text-right">Inc GST</th>
                            <th class="px-4 py-3 text-right">Runs</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y dark:divide-gray-700">
                        @forelse($timesheets as $t)
                            <tr>
                                <td class="px-4 py-2 whitespace-nowrap">{{ $t->work_date }}</td>
                                <td class="px-4 py-2">{{ $t->driverDisplayName() }} @if($t->source === 'driver_app')<span class="text-xs text-gray-400">app</span>@endif</td>
                                <td class="px-4 py-2">{{ $t->partner?->name }}</td>
                                <td class="px-4 py-2">
                                    <span class="px-2 py-0.5 rounded text-xs {{ ['draft' => 'bg-gray-100 text-gray-700', 'submitted' => 'bg-blue-100 text-blue-800', 'approved' => 'bg-green-100 text-green-800', 'invoiced' => 'bg-purple-100 text-purple-800'][$t->status] }}">
                                        {{ ucfirst($t->status) }}@if($t->isOpen()) · on shift @endif
                                    </span>
                                    @if($t->isStaleOpen())
                                        <span class="ml-1 px-2 py-0.5 rounded text-xs bg-red-100 text-red-800" title="Started {{ $t->started_at->setTimezone(config('timesheets.timezone'))->format('j M g:ia') }} and never clocked off">Open &gt; {{ $staleHours }}h</span>
                                    @endif
                                    @if($syncedLate = $t->syncedLateLabel())
                                        <span class="ml-1 px-2 py-0.5 rounded text-xs bg-orange-100 text-orange-800" title="Recorded offline on the driver's phone and received later">{{ $syncedLate }}</span>
                                    @endif
                                    @if($t->wasAdjusted())
                                        <span class="ml-1 px-2 py-0.5 rounded text-xs bg-sky-100 text-sky-800" title="{{ $t->edit_reason }}">Adjusted</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-right">{{ Format::duration($t->worked_minutes) }}</td>
                                <td class="px-4 py-2 text-right">{{ Format::duration($t->total_billable_minutes) }}</td>
                                <td class="px-4 py-2 text-right">
                                    @if($t->isInProgress())<span class="block text-xs text-amber-700 whitespace-nowrap">Minimum (in progress)</span>@endif
                                    {{ Format::money($t->cost_ex_gst_cents) }}
                                </td>
                                <td class="px-4 py-2 text-right">{{ Format::money($t->gst_cents) }}</td>
                                <td class="px-4 py-2 text-right">{{ Format::money($t->cost_inc_gst_cents) }}</td>
                                <td class="px-4 py-2 text-right">{{ $t->allocations_count }}</td>
                                <td class="px-4 py-2 text-right"><a href="{{ route('timesheets.edit', $t) }}" class="text-indigo-600 hover:underline">{{ $t->isLocked() ? 'View' : ($t->isStaleOpen() ? 'Set finish' : 'Edit') }}</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="px-4 py-6 text-center text-gray-500">No timesheets match these filters.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-gray-50 dark:bg-gray-700 font-semibold">
                        <tr>
                            <td class="px-4 py-3" colspan="5">Totals ({{ $totals->count }} timesheets, all pages; in-progress rows count their minimum)</td>
                            <td class="px-4 py-3 text-right">{{ number_format($totals->minutes / 60, 2) }} h</td>
                            <td class="px-4 py-3 text-right">{{ Format::money((int) $totals->ex_gst) }}</td>
                            <td class="px-4 py-3 text-right">{{ Format::money((int) $totals->gst) }}</td>
                            <td class="px-4 py-3 text-right">{{ Format::money((int) $totals->inc_gst) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="mt-4">{{ $timesheets->links() }}</div>
        </div>
    </div>
</x-app-layout>
