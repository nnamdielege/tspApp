<script>
    window.timesheetHelpers = {
        money(cents) { return '$' + ((cents || 0) / 100).toLocaleString('en-AU', {minimumFractionDigits: 2, maximumFractionDigits: 2}); },
        hm(minutes) { minutes = minutes || 0; return Math.floor(minutes / 60) + 'h ' + String(minutes % 60).padStart(2, '0') + 'm'; },
        async postJson(url, body) {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                },
                body: JSON.stringify(body),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                const first = json.errors ? Object.values(json.errors)[0][0] : null;
                const err = new Error(first || json.message || 'Could not calculate.');
                err.link = json.rate_cards_url || null;
                throw err;
            }
            return json;
        },
    };
</script>
