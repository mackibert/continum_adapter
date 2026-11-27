(function (root) {
    'use strict';

    function baDocumentationPdf(report, labels, graph, explanations, sources) {
        const content = [
            {text: 'Deutsche Herzstiftung e.V.', style: 'brand'},
            {text: 'Beauftragten-Dokumentation', style: 'title'},
            {text: 'Mitgliedsnummer ' + report.member_number, style: 'subtitle'},
            {text: 'Vertraulich | Personenbezogene Daten', color: '#a44343', margin: [0, 8, 0, 14]},
            {table: {widths: [110, '*'], body: [
                ['Datenbank', report.database || 'Nicht angegeben'],
                ['Stand (UTC)', report.generated_at],
                ['Jahr', report.year == null ? 'Alle Jahre' : String(report.year)],
                ['BAIDs', report.baids.join(', ') || 'Keine'],
                ['Kreise (BLKR)', report.district_codes.join(', ') || 'Keine']
            ]}, layout: 'lightHorizontalLines'},
            {text: 'Umfang und Grenzen', style: 'heading'},
            {text: 'Diese Dokumentation zeigt den geladenen lokalen Adapterbestand. Separate Drupal-, HostEurope- und Live-/Stage-Datenbanken wurden nicht abgefragt. Nummern- oder E-Mail-Gleichheit beweist keine Personenidentitaet. Passwoerter und Tokens sind ausgeschlossen. Je Datenbereich werden maximal 500 Datensaetze exportiert. Abgeleitete Beziehungen koennen dadurch unvollstaendig sein. Die Abfragen bilden keinen gemeinsamen transaktionsweiten Snapshot.', margin: [0, 0, 0, 12]}
        ];
        for (const warning of report.warnings) {
            content.push({text: warning, color: '#8a5a17', margin: [0, 3, 0, 6]});
        }
        content.push({text: 'Beziehungsuebersicht', style: 'heading', pageBreak: 'before'},
            {text: 'Gruen: direkte Nummernabgleiche. Rot: regionale Zustaendigkeit. Gestrichelt: alternative Zuordnung oder nicht verfuegbare Daten.', margin: [0, 0, 0, 10]},
            {svg: graph, width: 510});
        content.push({text: 'Verknuepfungen und Portalverhalten', style: 'heading', pageBreak: 'before'});
        for (const explanation of explanations) {
            content.push({text: explanation.path, style: 'subheading'}, {text: explanation.meaning, margin: [0, 0, 0, 8]});
        }
        content.push({text: 'Codequellen und Synchronisation', style: 'heading'}, {ul: sources});
        content.push({text: 'Datenuebersicht', style: 'heading', pageBreak: 'before'});
        const statusLabels = {ok: 'Abgefragt', unavailable: 'Nicht verfuegbar', not_linked: 'Nicht verknuepfbar'};
        content.push({table: {headerRows: 1, widths: ['*', 115, 45, 85], body: [
            ['Bereich', 'Tabelle', 'Treffer', 'Status'],
            ...Object.entries(report.sections).map(([key, section]) => [labels[key] || key, section.table,
                String(section.total), statusLabels[section.status] || section.status])
        ]}, layout: 'lightHorizontalLines', fontSize: 8});
        for (const [key, section] of Object.entries(report.sections)) {
            content.push({text: labels[key] || key, style: 'heading', pageBreak: 'before'},
                {text: 'Tabelle: ' + section.table + ' | Treffer: ' + section.total + ' | Exportiert: ' + section.rows.length
                    + ' | Status: ' + (statusLabels[section.status] || section.status), style: 'metadata'},
                {text: section.relation, margin: [0, 8, 0, 8]});
            if (section.truncated) content.push({text: 'BEGRENZT: Nicht alle Treffer sind in diesem PDF enthalten.', color: '#a44343', bold: true});
            if (section.note) content.push({text: section.note, color: '#8a5a17', margin: [0, 5, 0, 5]});
            if (section.sql) {
                content.push({text: 'SQL-Nachweis', style: 'subheading'},
                    {text: section.sql, fontSize: 8, margin: [0, 0, 0, 8]},
                    {text: 'Suchparameter: ' + JSON.stringify(section.parameters), fontSize: 8, margin: [0, 0, 0, 12]});
            }
            if (!section.rows.length) content.push({text: 'Keine Datensaetze in diesem Bereich.', italics: true});
            section.rows.forEach((row, index) => {
                content.push({text: 'Datensatz ' + (index + 1), style: 'subheading'},
                    {table: {headerRows: 1, widths: [145, '*'], body: [
                        [{text: 'Feld', bold: true}, {text: 'Wert', bold: true}],
                        ...Object.entries(row).map(([field, value]) => [field, value === null ? 'NULL' : String(value)])
                    ]}, layout: 'lightHorizontalLines', fontSize: 8, margin: [0, 0, 0, 12]});
            });
        }
        return {
            pageSize: 'A4', pageMargins: [40, 45, 40, 45],
            info: {title: 'Beauftragten-Dokumentation ' + report.member_number, author: 'Deutsche Herzstiftung e.V.'},
            defaultStyle: {font: 'Roboto', fontSize: 10, lineHeight: 1.15},
            styles: {
                brand: {fontSize: 15, bold: true, color: '#c0392b', margin: [0, 0, 0, 18]},
                title: {fontSize: 24, bold: true, margin: [0, 0, 0, 8]},
                subtitle: {fontSize: 16, color: '#27735d'},
                heading: {fontSize: 15, bold: true, color: '#843b3b', margin: [0, 12, 0, 12]},
                subheading: {fontSize: 11, bold: true, margin: [0, 10, 0, 5]},
                metadata: {fontSize: 8, color: '#555'}
            },
            header: {text: 'Beauftragte | Mitgliedsnummer ' + report.member_number, fontSize: 8, color: '#777', margin: [40, 20, 40, 0]},
            footer: function (currentPage, pageCount) {
                return {columns: [{text: 'Vertraulich | ' + report.database, alignment: 'left'},
                    {text: 'Seite ' + currentPage + ' von ' + pageCount, alignment: 'right'}], fontSize: 8, color: '#777', margin: [40, 15, 40, 0]};
            },
            content: content
        };
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = baDocumentationPdf;
    else root.baDocumentationPdf = baDocumentationPdf;
})(typeof globalThis !== 'undefined' ? globalThis : this);