@php($tabs = [
    'timesheets.index' => 'Timesheets',
    'timesheets.create' => 'New timesheet',
    'timesheets.calculator' => 'Cost calculator',
    'timesheets.reports' => 'Reports',
    'timesheets.rate-cards.index' => 'Partners & rate cards',
])
<nav class="flex flex-wrap gap-2 mt-3">
    @foreach($tabs as $name => $label)
        <a href="{{ route($name) }}"
           class="px-3 py-1.5 rounded-md text-sm font-medium {{ request()->routeIs($name) ? 'bg-indigo-600 text-white' : 'bg-white dark:bg-gray-800 text-gray-600 dark:text-gray-300 border hover:bg-gray-50 dark:hover:bg-gray-700' }}">
            {{ $label }}
        </a>
    @endforeach
</nav>
