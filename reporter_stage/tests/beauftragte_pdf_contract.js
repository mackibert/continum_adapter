const assert = require('node:assert/strict');
const pdfMake = require('pdfmake/build/pdfmake');
pdfMake.addVirtualFileSystem(require('pdfmake/build/vfs_fonts'));
const build = require('../assets/beauftragte-dokumentation-pdf');
const report = {
    member_number: '00123', database: 'test-schema', generated_at: '2026-10-10T12:00:00Z',
    baids: ['70001'], district_codes: ['07111'], warnings: ['Ein Bereich ist begrenzt.'],
    sections: {ba: {table: 'ba', total: 12, status: 'ok', truncated: false, note: '',
        relation: 'ba.memberid = Mitgliedsnummer', sql: 'SELECT memberid, firstname FROM ba WHERE memberid = :id',
        parameters: {':id': '00123'}, rows: Array.from({length: 12}, (_, index) => ({memberid: '00123', firstname: 'Jörg ' + index, note: '<script>literal</script>', empty: null}))},
        missing: {table: 'missing', total: 0, status: 'unavailable', truncated: true, note: 'Tabelle fehlt.', relation: 'Keine Daten', sql: '', parameters: {}, rows: []}}
};
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const graph = execFileSync('php', ['-r', 'require $argv[1]; echo baDocGraph(json_decode($argv[2], true));',
    path.resolve(__dirname, '../beauftragte_dokumentation_graph.php'), JSON.stringify(report)], {encoding: 'utf8'});
const definition = build(report, {ba: 'Stammdaten'}, graph, [{path: 'memberid -> kdnr', meaning: 'Direkte Verbindung'}], ['Repository.java']);
const serialized = JSON.stringify(definition);
assert(serialized.includes('Jörg 11'));
assert(serialized.includes('SELECT memberid'));
assert(serialized.includes('BEGRENZT'));
assert(serialized.includes('Repository.java'));
assert(serialized.includes('NULL'));
const stream = pdfMake.createPdf(definition).getStream();
const chunks = [];
stream.on('data', chunk => chunks.push(chunk));
stream.on('error', error => { throw error; });
stream.on('end', () => {
    const buffer = Buffer.concat(chunks);
    assert.equal(buffer.subarray(0, 5).toString(), '%PDF-');
    assert(buffer.length > 5000);
    assert((buffer.toString('latin1').match(/\/Type \/Page\b/g) || []).length > 4);
    console.log('BA PDF contract checks passed: ' + buffer.length + ' bytes.');
});
stream.end();