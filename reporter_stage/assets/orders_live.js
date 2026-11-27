(() => {
    const format = new Intl.NumberFormat('de-DE');
    const make = (tag, text, classes = '') => {
        const element = document.createElement(tag);
        element.className = classes;
        if (text !== null) element.textContent = text;
        return element;
    };
    const articleLabel = item => item.code ? `${item.name} (${item.code})` : item.name;
    const dateLabel = value => value.replace(/^(\d{4})-(\d\d)-(\d\d) /, '$3.$2.$1 · ');
    const period = document.getElementById('live-period');
    const source = document.getElementById('live-source');

    function livePanel(contentId, statusId, picker, requestInfo, render) {
        const content = document.getElementById(contentId);
        const status = document.getElementById(statusId);
        let timer, controller, previous;
        let hasData = false;

        async function refresh(reset = false) {
            clearTimeout(timer);
            controller?.abort();
            if (reset) {
                previous = undefined;
                hasData = false;
                content.replaceChildren();
                content.scrollTop = 0;
                status.textContent = 'Wird geladen …';
            }
            if (document.hidden) return;
            const current = new AbortController();
            controller = current;
            const [query, interval] = requestInfo(picker.value);
            const timeout = setTimeout(() => current.abort(), 15000);
            try {
                const url = new URL('bestellungen_live.php', window.location.href);
                url.search = new URLSearchParams(query);
                const response = await fetch(url, { signal: current.signal, cache: 'no-store' });
                if (response.redirected) throw new Error('Sitzung abgelaufen. Bitte erneut anmelden.');
                const data = await response.json();
                if (!response.ok) throw new Error(data.error || 'Aktualisierung fehlgeschlagen.');
                if (controller !== current || document.hidden) return;
                const signature = JSON.stringify(data.items);
                if (signature !== previous) {
                    content.replaceChildren(...data.items.map(render));
                    previous = signature;
                }
                hasData = true;
                const description = data.total !== undefined
                    ? `${format.format(data.total)} Stück · ${format.format(data.items.length)} Artikel`
                    : query.feed === 'transmits'
                        ? `${data.items.length} Sendeversuche · keine Erfolgsbestätigung`
                        : `${data.items.length} Bestellungen`;
                status.textContent = `${description} · Stand ${data.updated} Uhr`;
            } catch (error) {
                if (controller === current && !document.hidden) {
                    const message = error.name === 'AbortError' ? 'Zeitlimit beim Laden erreicht.' : error.message;
                    status.textContent = message + (hasData ? ' Die letzte Ansicht bleibt sichtbar.' : '');
                }
            } finally {
                clearTimeout(timeout);
                if (controller === current && !document.hidden) timer = setTimeout(refresh, interval);
            }
        }

        picker.addEventListener('change', () => refresh(true));
        document.addEventListener('visibilitychange', () => refresh());
        refresh();
    }

    livePanel('live-ranking', 'live-ranking-status', period,
        value => [{ feed: 'ranking', period: value }, value === 'year' ? 60000 : 15000],
        item => {
            const row = make('tr');
            row.append(make('td', item.name), make('td', item.code || '—', 'text-muted'),
                make('td', format.format(item.qty), 'text-end fw-semibold'));
            return row;
        });

    livePanel('live-stream', 'live-stream-status', source,
        value => [{ feed: value }, 5000],
        entry => {
            const row = make('li', null, 'list-group-item');
            const time = make('small', dateLabel(entry.at), 'text-muted');
            if (entry.article !== undefined) {
                row.append(make('div', entry.article), time);
                return row;
            }
            const link = make('a', entry.number || `Position #${entry.id}`, 'fw-semibold');
            link.href = `bestellungen.php?action=view&id=${encodeURIComponent(entry.id)}`;
            const timestamp = make('div', null);
            timestamp.append(time);
            row.append(link, timestamp);
            for (const item of entry.items) {
                row.append(make('div', `${format.format(item.qty)} × ${articleLabel(item)}`, 'small'));
            }
            return row;
        });
})();
