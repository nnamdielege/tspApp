@php use App\Services\Timesheets\Format; @endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 dark:text-gray-100 leading-tight">
            {{ $timesheet->exists ? 'Timesheet #'.$timesheet->id : 'New timesheet' }}
            @if($timesheet->exists)
                <span class="ml-2 text-sm px-2 py-0.5 rounded bg-gray-200 text-gray-700">{{ ucfirst($timesheet->status) }}</span>
                <span class="ml-1 text-sm text-gray-500">{{ $timesheet->source === 'driver_app' ? 'from driver app' : 'manual entry' }}</span>
                @if($syncedLate = $timesheet->syncedLateLabel())
                    <span class="ml-1 text-sm px-2 py-0.5 rounded bg-orange-100 text-orange-800"
                          title="Recorded offline on the driver's phone. Received: on {{ $timesheet->received_started_at?->setTimezone(config('timesheets.timezone'))->format('j M g:ia') ?? '—' }}, off {{ $timesheet->received_finished_at?->setTimezone(config('timesheets.timezone'))->format('j M g:ia') ?? '—' }}">{{ $syncedLate }}</span>
                @endif
                @if($timesheet->isStaleOpen())
                    <span class="ml-1 text-sm px-2 py-0.5 rounded bg-red-100 text-red-800">Open &gt; {{ config('timesheets.stale_open_hours') }}h</span>
                @endif
            @endif
        </h2>
        @include('timesheets.partials.nav')
    </x-slot>

    @include('timesheets.partials.script')
    <script>
        function timesheetForm(initial, urls) {
            return {
                ...window.timesheetHelpers,
                f: {
                    ...initial,
                    run_ids: (initial.run_ids || []).map(String),
                    run_minutes: Object.fromEntries(Object.entries(initial.run_minutes || {}).map(([k, v]) => [k, v === null ? '' : v])),
                },
                runs: initial.runs || [],
                preview: null, previewError: null, previewLink: null, loading: false, timer: null, seq: 0,
                init() {
                    this.$watch('f', () => this.schedulePreview(), { deep: true });
                    this.$watch('f.driver_id', () => this.loadRuns());
                    this.$watch('f.work_date', () => this.loadRuns());
                    this.$watch('f.delivery_partner_id', () => {
                        // a linked driver must belong to the chosen partner
                        const opt = this.$refs.driver && this.$refs.driver.selectedOptions[0];
                        if (opt && opt.dataset.partner && opt.dataset.partner !== this.f.delivery_partner_id && opt.value !== initial.driver_id) {
                            this.f.driver_id = '';
                        }
                    });
                    this.refresh();
                },
                driverVisible(partnerId, driverId) {
                    return partnerId === this.f.delivery_partner_id || driverId === initial.driver_id;
                },
                // driver_app record whose times differ from what is saved: needs a reason
                get correcting() {
                    if (!initial.timesheet_id || initial.source !== 'driver_app') return false;
                    const o = initial.original_times;
                    return (this.f.started_at || null) !== (o.started_at || null)
                        || (this.f.finished_at || null) !== (o.finished_at || null)
                        || String(this.f.break_minutes || 0) !== String(o.break_minutes || 0);
                },
                schedulePreview() { clearTimeout(this.timer); this.timer = setTimeout(() => this.refresh(), 300); },
                async refresh() {
                    if (!this.f.delivery_partner_id || !this.f.work_date) { this.preview = null; return; }
                    const minutes = {};
                    for (const id of this.f.run_ids) {
                        const v = this.f.run_minutes[id];
                        if (v !== '' && v !== null && v !== undefined) minutes[id] = Number(v);
                    }
                    const body = {
                        timesheet_id: this.f.timesheet_id || null,
                        delivery_partner_id: Number(this.f.delivery_partner_id),
                        work_date: this.f.work_date,
                        driver_id: this.f.driver_id ? Number(this.f.driver_id) : null,
                        driver_name: this.f.driver_id ? null : (this.f.driver_name || null),
                        billing_basis: this.f.billing_basis || null,
                        started_at: this.f.started_at || null,
                        finished_at: this.f.finished_at || null,
                        break_minutes: Number(this.f.break_minutes || 0),
                        run_ids: this.f.run_ids.map(Number),
                        run_minutes: minutes,
                    };
                    const mine = ++this.seq;
                    this.loading = true;
                    try {
                        const json = await this.postJson(urls.preview, body);
                        if (mine === this.seq) { this.preview = json; this.previewError = null; this.previewLink = null; }
                    } catch (e) {
                        if (mine === this.seq) { this.previewError = e.message; this.previewLink = e.link || null; }
                    } finally {
                        if (mine === this.seq) this.loading = false;
                    }
                },
                async loadRuns() {
                    if (!this.f.work_date) return;
                    const params = new URLSearchParams({ work_date: this.f.work_date });
                    if (this.f.driver_id) params.set('driver_id', this.f.driver_id);
                    const res = await fetch(urls.runs + '?' + params, { headers: { Accept: 'application/json' } });
                    if (!res.ok) return;
                    const fresh = (await res.json()).runs;
                    // keep selected runs listed even if outside the new window
                    const kept = this.runs.filter(r => this.f.run_ids.includes(String(r.id)) && !fresh.some(x => x.id === r.id));
                    this.runs = [...fresh, ...kept];
                },
            };
        }
    </script>

    <div class="py-10">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8"
             x-data="timesheetForm(@js($initial), @js(['preview' => route('timesheets.preview'), 'runs' => route('timesheets.runs')]))">
            @include('timesheets.partials.flash')

            @if($readOnly)
                <div class="bg-amber-100 text-amber-800 p-4 rounded mb-6 text-sm">
                    This timesheet is {{ $timesheet->status }} and locked. Revert it to draft to make changes.
                </div>
            @endif

            @if($summary = $timesheet->adjustmentSummary())
                <div class="bg-sky-50 text-sky-900 border border-sky-200 p-4 rounded mb-6 text-sm">
                    <p class="font-medium">{{ $summary }}</p>
                    <p class="text-xs text-sky-700 mt-1">Last adjusted by {{ $timesheet->editor?->name ?? 'an admin' }} on {{ $timesheet->edited_at->setTimezone(config('timesheets.timezone'))->format('j M Y g:ia') }}.</p>
                </div>
            @endif

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <form method="POST" class="lg:col-span-2 bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6 space-y-4 text-sm text-gray-700 dark:text-gray-200"
                      action="{{ $timesheet->exists ? route('timesheets.update', $timesheet) : route('timesheets.store') }}">
                    @csrf
                    @if($timesheet->exists) @method('PUT') @endif
                    <fieldset @disabled($readOnly) class="space-y-4">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <label class="block">Delivery partner
                                <select name="delivery_partner_id" x-model="f.delivery_partner_id" required class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                                    <option value="">Choose…</option>
                                    @foreach($partners as $p)
                                        <option value="{{ $p->id }}">{{ $p->name }}{{ $p->is_active ? '' : ' (inactive)' }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="block">Work date
                                <input type="date" name="work_date" x-model="f.work_date" max="{{ $today }}" required class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                            </label>
                            <label class="block">Contractor driver
                                <select name="driver_id" x-ref="driver" x-model="f.driver_id" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                                    <option value="">— Agency driver not in system —</option>
                                    @foreach($drivers as $d)
                                        <option value="{{ $d->id }}" data-partner="{{ $d->delivery_partner_id }}"
                                                x-bind:hidden="!driverVisible('{{ $d->delivery_partner_id }}', '{{ $d->id }}')"
                                                x-bind:disabled="!driverVisible('{{ $d->delivery_partner_id }}', '{{ $d->id }}')">{{ $d->name }}</option>
                                    @endforeach
                                </select>
                                <span class="text-xs text-gray-500">Only drivers linked to this partner are listed.</span>
                            </label>
                            <label class="block" x-show="!f.driver_id">Agency driver name
                                <input type="text" name="driver_name" x-model="f.driver_name" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                            </label>
                            <label class="block">Billing basis
                                <select name="billing_basis" x-model="f.billing_basis" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                                    <option value="">From rate card</option>
                                    <option value="day">Day</option>
                                    <option value="run">Run</option>
                                    <option value="job">Job</option>
                                </select>
                            </label>
                            <label class="block">Break (minutes)
                                <input type="number" min="0" max="1440" name="break_minutes" x-model="f.break_minutes" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                            </label>
                            <label class="block">Start time
                                <input type="time" name="started_at" x-model="f.started_at" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                            </label>
                            <label class="block">Finish time
                                <input type="time" name="finished_at" x-model="f.finished_at" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                                <span class="text-xs" :class="f.started_at && f.finished_at && f.finished_at < f.started_at ? 'text-indigo-700 font-semibold' : 'text-gray-500'"
                                      x-text="f.started_at && f.finished_at && f.finished_at < f.started_at ? 'Earlier than the start, so it finishes the next day (overnight)' : 'Times are {{ config('timesheets.timezone') }} local. A finish earlier than the start means the next day.'"></span>
                            </label>
                        </div>

                        <div x-show="correcting" x-cloak class="border border-sky-300 bg-sky-50 dark:bg-sky-900/20 rounded p-3">
                            <label class="block font-medium">Reason for changing the driver's times <span class="text-red-600">*</span>
                                <input type="text" name="edit_reason" x-model="f.edit_reason" maxlength="500" placeholder="e.g. Forgot to clock off; confirmed with driver"
                                       class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                            </label>
                            <p class="text-xs text-gray-500 mt-1">The driver's original clock-on/off times are kept and shown alongside the adjustment.</p>
                        </div>

                        <div>
                            <p class="font-medium mb-1">Runs covered</p>
                            <p class="text-xs text-gray-500 mb-2">The driver's runs for the work date and the day before. The date shown is each run's work date (started, else created) in {{ config('timesheets.timezone') }}. Minutes are optional: cost is split by minutes if every run has them, otherwise by stops, otherwise evenly.</p>
                            <div class="border rounded divide-y dark:divide-gray-700 max-h-72 overflow-y-auto">
                                <template x-for="r in runs" :key="r.id">
                                    <label class="flex items-center gap-3 px-3 py-2">
                                        <input type="checkbox" name="run_ids[]" :value="String(r.id)" x-model="f.run_ids">
                                        <span class="flex-1">
                                            <span x-text="'Run #' + r.id"></span>
                                            <span class="ml-2 px-1.5 py-0.5 rounded text-xs"
                                                  :class="r.work_date === f.work_date ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800'"
                                                  x-text="r.work_date"></span>
                                            <span class="text-xs text-gray-500" x-text="r.stops + ' stops · ' + r.status"></span>
                                        </span>
                                        <input type="number" min="0" placeholder="min" class="w-20 rounded border-gray-300 dark:bg-gray-700 text-xs"
                                               x-show="f.run_ids.includes(String(r.id))"
                                               :name="'run_minutes[' + r.id + ']'" x-model="f.run_minutes[r.id]">
                                    </label>
                                </template>
                                <p x-show="!runs.length" class="px-3 py-2 text-gray-500">No runs for this driver on these dates.</p>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <label class="block">Partner invoice ref
                                <input type="text" name="partner_invoice_ref" value="{{ old('partner_invoice_ref', $timesheet->partner_invoice_ref) }}" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                            </label>
                            <label class="block">Notes
                                <textarea name="notes" rows="2" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">{{ old('notes', $timesheet->notes) }}</textarea>
                            </label>
                        </div>

                        @unless($readOnly)
                            <div class="flex flex-wrap gap-3">
                                <button class="px-5 py-2 bg-indigo-600 text-white rounded">Save{{ $timesheet->exists ? '' : ' draft' }}</button>
                                <button name="add_another" value="1" class="px-5 py-2 bg-white dark:bg-gray-700 border border-indigo-600 text-indigo-700 dark:text-indigo-200 rounded"
                                        title="Save, then start a new entry with the same partner, driver and date">Save &amp; add another</button>
                                <button name="next_day" value="1" class="px-5 py-2 bg-white dark:bg-gray-700 border border-indigo-600 text-indigo-700 dark:text-indigo-200 rounded"
                                        title="Save, then start a new entry for the same partner and driver on the following day">Save &amp; next day</button>
                            </div>
                        @endunless
                    </fieldset>
                </form>

                <div class="space-y-6">
                    @include('timesheets.partials.breakdown')

                    @if($timesheet->exists)
                        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6 space-y-3 text-sm text-gray-700 dark:text-gray-200">
                            <h3 class="text-lg font-semibold">Status</h3>
                            <p>
                                Saved: {{ Format::duration($timesheet->total_billable_minutes) }} billable ·
                                @if($timesheet->isInProgress())
                                    <span class="text-amber-700">Minimum (in progress)</span>
                                @endif
                                {{ Format::money($timesheet->cost_inc_gst_cents) }} inc GST
                            </p>
                            @if($timesheet->approved_at)
                                <p class="text-xs text-gray-500">Approved by {{ $timesheet->approver?->name }} at {{ $timesheet->approved_at->setTimezone(config('timesheets.timezone'))->format('Y-m-d H:i') }}</p>
                            @endif
                            @can('submit', $timesheet)
                                <form method="POST" action="{{ route('timesheets.submit', $timesheet) }}">@csrf<button class="w-full px-4 py-2 bg-blue-600 text-white rounded">Submit</button></form>
                            @endcan
                            @can('approve', $timesheet)
                                <form method="POST" action="{{ route('timesheets.approve', $timesheet) }}">@csrf<button class="w-full px-4 py-2 bg-green-600 text-white rounded">Approve &amp; lock</button></form>
                            @endcan
                            @can('markInvoiced', $timesheet)
                                <form method="POST" action="{{ route('timesheets.invoiced', $timesheet) }}" class="flex gap-2">@csrf
                                    <input name="partner_invoice_ref" placeholder="Invoice ref" value="{{ $timesheet->partner_invoice_ref }}" class="flex-1 rounded border-gray-300 dark:bg-gray-700">
                                    <button class="px-4 py-2 bg-purple-600 text-white rounded">Mark invoiced</button>
                                </form>
                            @endcan
                            @can('revertToDraft', $timesheet)
                                <form method="POST" action="{{ route('timesheets.revert', $timesheet) }}" onsubmit="return confirm('Revert to draft and unlock?')">@csrf<button class="w-full px-4 py-2 bg-gray-200 dark:bg-gray-600 rounded">Revert to draft</button></form>
                            @endcan
                            @can('delete', $timesheet)
                                <form method="POST" action="{{ route('timesheets.destroy', $timesheet) }}" onsubmit="return confirm('Delete this timesheet?')">@csrf @method('DELETE')<button class="w-full px-4 py-2 text-red-600 border border-red-300 rounded">Delete</button></form>
                            @endcan
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
