<?php if (!in_array($field,['all','id','userid','email','firstname','lastname','city','zipcode'],true)) return; ?>
<div class="alert alert-success py-2" role="status">Suche in User abgeschlossen. Die lokalen Ergebnisse sind verfügbar.</div>
<div id="bc-search-results" aria-live="polite" aria-busy="true">
    <div class="card mb-3"><div class="card-body"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Business Central wird durchsucht …</div></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', async function () {
    const target = document.getElementById('bc-search-results');
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 30000);
    try {
        const url = new URL('bc_search_endpoint.php', window.location.href);
        url.searchParams.set('q', <?= json_encode($q, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>);
        url.searchParams.set('field', <?= json_encode($field, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>);
        const response = await fetch(url, {credentials: 'same-origin', signal: controller.signal});
        if (!response.ok || response.redirected) throw new Error('BC request failed');
        const result = await response.json();
        if (typeof result.html !== 'string') throw new Error('Invalid response');
        target.innerHTML = result.html;
    } catch (error) {
        target.textContent = 'BC-Suche konnte nicht abgeschlossen werden. Die lokalen Ergebnisse bleiben verfügbar. Bitte die Seite zum erneuten Suchen neu laden.';
        target.className = 'alert alert-warning';
    } finally {
        clearTimeout(timeout);
        target.setAttribute('aria-busy', 'false');
    }
});
</script>
