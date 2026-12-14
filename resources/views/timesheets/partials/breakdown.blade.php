{{-- Alpine template: expects `preview` ({rate_card, breakdown}), `previewError`, `loading` in scope. All maths is server-side. --}}
<div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6">
    <div class="flex items-center justify-between mb-4">
        <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Cost breakdown</h3>
        <span x-show="loading" class="text-xs text-gray-400">calculating…</span>
    </div>

    <p x-show="previewError" class="text-sm text-red-600">
        <span x-text="previewLink ? previewError.replace(/ — edit rate cards$/, '') : previewError"></span>
        <template x-if="previewLink"><span> — <a :href="previewLink" class="underline font-medium">edit rate cards</a></span></template>
    </p>

    <template x-if="preview && !previewError">
        <div class="text-sm text-gray-700 dark:text-gray-200 space-y-1">
            <p class="text-xs text-gray-500 mb-2" x-text="preview.rate_card.label + ' · rounding ' + preview.rate_card.rounding"></p>
            <template x-if="preview.times && preview.times.start_local">
                <p class="text-xs mb-2" :class="preview.times.overnight ? 'text-indigo-700 font-semibold' : 'text-gray-500'">
                    <span x-text="preview.times.start_local + ' → ' + (preview.times.finish_local || 'no finish yet')"></span>
                    <span x-show="preview.times.overnight"> (overnight: finishes the next day)</span>
                </p>
            </template>
            <p x-show="preview.in_progress" class="text-xs mb-2 px-2 py-1 rounded bg-amber-100 text-amber-800">
                No finish time yet. The figures below are the minimum so far, not the final cost.
            </p>
            <div class="flex justify-between"><span>Worked (actual)</span><span x-text="hm(preview.breakdown.raw_worked_minutes)"></span></div>
            <div class="flex justify-between"><span>Worked (rounded)</span><span x-text="hm(preview.breakdown.worked_minutes)"></span></div>
            <div class="flex justify-between">
                <span>Billable work <span class="text-xs text-amber-600" x-show="preview.breakdown.minimum_applied" x-text="'(min ' + hm(preview.breakdown.minimum_minutes) + ' applied' + (preview.breakdown.travel_counts_toward_minimum ? ', incl. travel' : '') + ')'"></span></span>
                <span x-text="hm(preview.breakdown.billable_work_minutes)"></span>
            </div>
            <div class="flex justify-between"><span>+ Travel (start + end)</span>
                <span x-text="hm(preview.breakdown.travel_start_minutes) + ' + ' + hm(preview.breakdown.travel_end_minutes)"></span></div>
            <div class="flex justify-between font-semibold border-t pt-1"><span>Total billable</span>
                <span x-text="hm(preview.breakdown.total_billable_minutes) + ' × ' + money(preview.breakdown.hourly_rate_cents) + '/h'"></span></div>
            <div class="flex justify-between"><span x-text="preview.in_progress ? 'Minimum (in progress) ex GST' : 'Cost ex GST'"></span><span x-text="money(preview.breakdown.cost_ex_gst_cents)"></span></div>
            <div class="flex justify-between"><span x-text="'GST (' + (preview.breakdown.gst_rate * 100).toFixed(2) + '%)'"></span><span x-text="money(preview.breakdown.gst_cents)"></span></div>
            <div class="flex justify-between font-bold text-base border-t pt-1"><span x-text="preview.in_progress ? 'Minimum (in progress) inc GST' : 'Cost inc GST'"></span><span x-text="money(preview.breakdown.cost_inc_gst_cents)"></span></div>

            <template x-if="preview.warnings && preview.warnings.length">
                <ul class="mt-3 text-xs bg-amber-100 text-amber-900 rounded p-2 list-disc list-inside">
                    <template x-for="w in preview.warnings" :key="w"><li x-text="w"></li></template>
                </ul>
            </template>

            <template x-if="preview.allocations && preview.allocations.length">
                <div class="mt-4">
                    <p class="font-semibold mb-1">Allocation <span class="text-xs text-gray-500" x-text="'(by ' + preview.allocation_method + ')'"></span></p>
                    <template x-for="a in preview.allocations" :key="a.run_id">
                        <div class="flex justify-between text-xs">
                            <span x-text="'Run #' + a.run_id + ' · ' + a.stops + ' stops'"></span>
                            <span x-text="money(a.cost_ex_gst_cents) + (a.cost_per_drop_cents !== null ? ' (' + money(a.cost_per_drop_cents) + '/drop)' : '')"></span>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </template>
</div>
