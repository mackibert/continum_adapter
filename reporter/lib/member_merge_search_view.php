<?php if (canDelete()): ?>
<div id="member-merge-bar" class="alert alert-info d-none mt-3" role="status">
    <div id="member-merge-selection" class="mb-2"></div>
    <form method="post" action="member_merge.php" class="d-inline">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="master" id="member-merge-master">
        <input type="hidden" name="slave" id="member-merge-slave">
        <button class="btn btn-primary d-none" id="member-merge-open">Datensätze von Slave nach Master mergen</button>
    </form>
    <button type="button" class="btn btn-outline-secondary" id="member-merge-clear">Markierungen aufheben</button>
</div>
<div id="member-merge-menu" class="dropdown-menu shadow" style="position:fixed;z-index:1080" role="menu" aria-label="Dubletten zusammenführen">
    <button type="button" class="dropdown-item" role="menuitem" data-merge-role="master">Als Master markieren</button>
    <button type="button" class="dropdown-item" role="menuitem" data-merge-role="slave">Als Slave markieren</button>
</div>
<p class="small text-muted mt-2">Dubletten: Rechtsklick auf eine Ergebniszeile → als Master oder Slave markieren. Alternativ „Merge“ in der Zeile verwenden. Eine übereinstimmende E-Mail-Adresse reicht als Hinweis; andere Profildaten und Mitglieds-IDs müssen nicht übereinstimmen. Die ID des Masters bleibt erhalten (nicht leer oder 0); der Slave darf ID 0 haben. Vor dem Speichern erscheint eine Konfliktvorschau.</p>
<script>
(function() {
    const rows = Array.from(document.querySelectorAll('tr[data-merge-uid]'));
    const menu = document.getElementById('member-merge-menu');
    const bar = document.getElementById('member-merge-bar');
    const summary = document.getElementById('member-merge-selection');
    const open = document.getElementById('member-merge-open');
    let master = null;
    let slave = null;
    let activeRow = null;
    let trigger = null;
    function closeMenu() {
        menu.classList.remove('show');
    }
    function update() {
        rows.forEach(function(row) {
            const uid = row.dataset.mergeUid;
            row.classList.toggle('table-primary', !!master && uid === master.uid);
            row.classList.toggle('table-warning', !!slave && uid === slave.uid);
            row.querySelector('[data-merge-marker]').textContent = master && uid === master.uid ? 'Master' : slave && uid === slave.uid ? 'Slave' : '';
        });
        bar.classList.toggle('d-none', !master && !slave);
        const valid = master && slave && master.uid !== slave.uid && master.id.trim() !== '' && master.id.trim() !== '0';
        summary.textContent = (master ? 'Master: ' + master.label : 'Master: noch nicht gewählt') + ' · ' +
            (slave ? 'Slave: ' + slave.label : 'Slave: noch nicht gewählt') +
            (master && slave && !valid ? ' — Bitte unterschiedliche UIDs und einen Master mit gültiger Mitglieds-ID wählen.' : '');
        document.getElementById('member-merge-master').value = master ? master.uid : '';
        document.getElementById('member-merge-slave').value = slave ? slave.uid : '';
        open.classList.toggle('d-none', !valid);
    }
    function showMenu(row, x, y, source) {
        activeRow = row;
        trigger = source;
        menu.classList.add('show');
        menu.style.left = Math.max(0, Math.min(x, innerWidth - menu.offsetWidth)) + 'px';
        menu.style.top = Math.max(0, Math.min(y, innerHeight - menu.offsetHeight)) + 'px';
        menu.querySelector('button').focus();
    }
    rows.forEach(function(row) {
        row.addEventListener('contextmenu', function(event) {
            event.preventDefault();
            showMenu(row, event.clientX, event.clientY, row.querySelector('[data-merge-trigger]'));
        });
        row.querySelector('[data-merge-trigger]').addEventListener('click', function(event) {
            const rect = event.currentTarget.getBoundingClientRect();
            showMenu(row, rect.left, rect.bottom, event.currentTarget);
        });
    });
    menu.querySelectorAll('[data-merge-role]').forEach(function(button) {
        button.addEventListener('click', function() {
            if (!activeRow) return;
            const selected = {
                uid: activeRow.dataset.mergeUid, id: activeRow.dataset.mergeId,
                label: activeRow.dataset.mergeLabel
            };
            if (button.dataset.mergeRole === 'master') {
                master = selected;
                if (slave && slave.uid === selected.uid) slave = null;
            } else {
                slave = selected;
                if (master && master.uid === selected.uid) master = null;
            }
            closeMenu();
            update();
            if (trigger) trigger.focus();
        });
    });
    document.getElementById('member-merge-clear').addEventListener('click', function() {
        master = null;
        slave = null;
        update();
    });
    document.addEventListener('click', function(event) {
        if (!menu.contains(event.target) && !event.target.closest('[data-merge-trigger]')) closeMenu();
    });
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            closeMenu();
            if (trigger) trigger.focus();
        }
    });
    document.addEventListener('scroll', closeMenu, true);
})();
</script>
<?php endif; ?>
