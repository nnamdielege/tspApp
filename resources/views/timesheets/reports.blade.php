@php use App\Services\Timesheets\Format; @endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 dark:text-gray-100 leading-tight">Timesheet reports</h2>
        @include('timesheets.partials.nav')
    </x-slot>

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6 text-sm text-gray-700 dark:text-gray-200">
            <form method="GET" class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-4 grid grid-cols-2 md:grid-cols-6 gap-3">
                <input type="date" name="from" value="{{ $filters['from'] }}" class="rounded border-gray-300 dark:bg-gray-700">
                <input type="date" name="to" value="{{ $filters['to'] }}" class="rounded border-gray-300 dark:bg-gray-700">
                <select name="partner_id" class="rounded border-gray-300 dark:bg-gray-700">
                    <option value="">All partners</option>
                    @foreach($partners as $p)<option value="{{ $p->id }}" @selected($filters['partner_id'] == $p->id)>{{ $p->name }}</option>@endforeach
                </select>
                <select name="scope" class="rounded border-gray-300 dark:bg-gray-700">
                    <option value="approved" @selected($filters['scope'] === 'approved')>Approved + invoiced</option>
                    <option value="all" @selected($filters['scope'] === 'all')>All statuses</option>
                </select>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded">Run</button>
                <a class="px-4 py-2 bg-gray-200 dark:bg-gray-600 rounded text-center"
                   href="{{ route('timesheets.export', array_filter(['from' => $filters['from'], 'to' => $filters['to'], 'partner_id' => $filters['partner_id'], 'status' => 'approved'])) }}">Approved CSV</a>
            </form>

            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border overflow-x-auto">
                <h3 class="text-lg font-semibold p-4">Weekly totals per partner</h3>
                <table class="min-w-full">
                    <thead class="text-xs uppercase text-gray-500 bg-gray-50 dark:bg-gray-700">
                        <tr><th class="px-4 py-2 text-left">Week of</th><th class="px-4 py-2 text-left">Partner</th><th class="px-4 py-2 text-right">Timesheets</th>
                            <th class="px-4 py-2 text-right">Billable hrs</th><th class="px-4 py-2 text-right">Ex GST</th><th class="px-4 py-2 text-right">GST</th><th class="px-4 py-2 text-right">Inc GST</th></tr>
                    </thead>
                    <tbody class="divide-y dark:divide-gray-700">
                        @forelse($weekly as $w)
                            <tr><td class="px-4 py-2">{{ $w['week_start'] }}</td><td class="px-4 py-2">{{ $w['partner'] }}</td><td class="px-4 py-2 text-right">{{ $w['timesheets'] }}</td>
                                <td class="px-4 py-2 text-right">{{ number_format($w['billable_minutes'] / 60, 2) }}</td><td class="px-4 py-2 text-right">{{ Format::money($w['ex_gst_cents']) }}</td>
                                <td class="px-4 py-2 text-right">{{ Format::money($w['gst_cents']) }}</td><td class="px-4 py-2 text-right">{{ Format::money($w['inc_gst_cents']) }}</td></tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-4 text-center text-gray-500">No timesheets in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border overflow-x-auto">
                <h3 class="text-lg font-semibold p-4">Cost per run and per drop <span class="text-xs font-normal text-gray-500">(allocated cost ex GST ÷ stops on the run)</span></h3>
                <table class="min-w-full">
                    <thead class="text-xs uppercase text-gray-500 bg-gray-50 dark:bg-gray-700">
                        <tr><th class="px-4 py-2 text-left">Run</th><th class="px-4 py-2 text-left">Work date</th><th class="px-4 py-2 text-left">Driver</th><th class="px-4 py-2 text-left">Timesheet(s)</th>
                            <th class="px-4 py-2 text-right">Stops</th><th class="px-4 py-2 text-right">Cost ex GST</th><th class="px-4 py-2 text-right">Per drop</th></tr>
                    </thead>
                    <tbody class="divide-y dark:divide-gray-700">
                        @forelse($runs as $r)
                            <tr><td class="px-4 py-2">#{{ $r['run_id'] }}</td><td class="px-4 py-2">{{ $r['work_date'] }}</td><td class="px-4 py-2">{{ $r['driver'] }}</td><td class="px-4 py-2">{{ $r['timesheets'] }}</td>
                                <td class="px-4 py-2 text-right">{{ $r['stops'] }}</td><td class="px-4 py-2 text-right">{{ Format::money($r['cost_ex_gst_cents']) }}</td>
                                <td class="px-4 py-2 text-right">{{ $r['cost_per_drop_cents'] === null ? '—' : Format::money($r['cost_per_drop_cents']) }}</td></tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-4 text-center text-gray-500">No runs are linked to timesheets in this range.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
