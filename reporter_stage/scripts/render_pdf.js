const { chromium } = require('playwright');

async function main() {
    let html = '';
    for await (const chunk of process.stdin) html += chunk;
    if (!html) throw new Error('No HTML input received.');

    const browser = await chromium.launch({
        headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });

    try {
        const page = await browser.newPage({ javaScriptEnabled: false });
        await page.setContent(html, { waitUntil: 'networkidle', timeout: 20000 });
        await page.emulateMedia({ media: 'print' });
        const pdf = await page.pdf({
            format: 'A4',
            landscape: true,
            printBackground: true,
            preferCSSPageSize: true,
            displayHeaderFooter: true,
            margin: { top: '15mm', right: '12mm', bottom: '15mm', left: '12mm' },
            headerTemplate: '<div style="width:100%;padding:0 12mm;color:#66736b;font:8px Arial,sans-serif">Business Central · Technische Dokumentation</div>',
            footerTemplate: '<div style="width:100%;padding:0 12mm;color:#66736b;font:8px Arial,sans-serif;display:flex;justify-content:space-between"><span>Interne Dokumentation</span><span><span class="pageNumber"></span> / <span class="totalPages"></span></span></div>',
        });
        process.stdout.write(pdf);
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    process.stderr.write(`${error.stack || error.message}\n`);
    process.exitCode = 1;
});