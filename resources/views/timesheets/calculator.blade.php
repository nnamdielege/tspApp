<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 dark:text-gray-100 leading-tight">Cost calculator</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400">Quote a booking before it happens. Nothing is saved.</p>
        @include('timesheets.partials.nav')
    </x-slot>

    @include('timesheets.partials.script')
    <script>
        function costCalculator(defaultCardId, url) {
            return {
                ...window.timesheetHelpers,
                card: defaultCardId ? String(defaultCardId) : '', hours: 0, minutes: 0,
                preview: null, previewError: null, previewLink: null, loading: false, timer: null, seq: 0,
                init() {
                    ['card', 'hours', 'minutes'].forEach(k => this.$watch(k, () => { clearTimeout(this.timer); this.timer = setTimeout(() => this.refresh(), 250); }));
                    this.refresh();
                },
                async refresh() {
                    if (!this.card) { this.preview = null; return; }
                    const mine = ++this.seq;
                    this.loading = true;
                    try {
                        const json = await this.postJson(url, {
                            partner_rate_card_id: Number(this.card),
                            worked_minutes: Math.max(0, Math.round(Number(this.hours || 0) * 60 + Number(this.minutes || 0))),
                        });
                        if (mine === this.seq) { this.preview = json; this.previewError = null; this.previewLink = null; }
                    } catch (e) { if (mine === this.seq) { this.previewError = e.message; this.previewLink = e.link || null; } }
                    finally { if (mine === this.seq) this.loading = false; }
                },
            };
        }
    </script>

    <div class="py-10">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 grid grid-cols-1 md:grid-cols-2 gap-6"
             x-data="costCalculator(@js($defaultCardId), @js(route('timesheets.preview')))">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border p-6 space-y-4 text-sm text-gray-700 dark:text-gray-200">
                <label class="block">Rate card
                    <select x-model="card" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                        @forelse($cards as $c)
                            <option value="{{ $c->id }}">{{ $c->label() }}</option>
                        @empty
                            <option value="">No rate cards yet</option>
                        @endforelse
                    </select>
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="block">Hours worked
                        <input type="number" min="0" step="0.25" x-model="hours" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                    </label>
                    <label class="block">+ minutes
                        <input type="number" min="0" max="59" x-model="minutes" class="mt-1 w-full rounded border-gray-300 dark:bg-gray-700">
                    </label>
                </div>
                <p class="text-xs text-gray-500">Enter on-the-road work time, excluding breaks and travel. The rate card adds travel and applies the minimum and rounding.</p>
            </div>
            @include('timesheets.partials.breakdown')
        </div>
    </div>
</x-app-layout>
