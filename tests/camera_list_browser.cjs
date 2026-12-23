// Run via SESAME_CAMERA_BROWSER_TEST=1 php tests/camera_settings.php.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');

(async () => {
    const base = process.argv[2];
    const browser = await chromium.launch({channel: 'chrome'});
    try {
        const context = await browser.newContext({serviceWorkers: 'block'});
        await context.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort());
        const page = await context.newPage();
        const login = await context.request.post(base + '/login', {
            form: {login:'settings-admin', password:'test-password'}, maxRedirects:0
        });
        assert.equal(login.status(), 303);
        const held = new Map(), requests = [], errors = [];
        page.on('pageerror', e => errors.push(e.message));
        let groupRequests = 0;
        await page.route('**/admin/cameras/groups?*', route => {
            groupRequests++;
            return groupRequests === 1 ? route.fulfill({status:503}) : route.continue();
        });
        await page.route('**/admin/cameras/refresh', route => {
            const id = new URLSearchParams(route.request().postData()).get('server_id');
            requests.push(id);
            held.set(id, route);
        });
        await Promise.all([
            ...['1', '2'].map(id => page.waitForRequest(r => r.url().endsWith('/admin/cameras/refresh')
                && new URLSearchParams(r.postData()).get('server_id') === id, {timeout: 10000})),
            page.goto(base + '/admin/cameras?sort=name')
        ]);
        const depths = page.locator('.table-cameras tbody tr td:nth-child(4)');
        assert.deepEqual(await depths.allTextContents(), ['7d', '7d']);
        const name = page.locator('input[name="display_name"]'), query = page.locator('.camera-admin-filters input[name="q"]');
        await name.fill('Unsaved camera');
        await query.fill('Unsubmitted filter');
        const panel = page.locator('[data-camera-groups]');
        const summary = panel.locator('summary');
        const selection = () => name.evaluate(input => new FormData(input.form).get('group_ids_json'));
        assert.equal(groupRequests, 0);
        assert.equal(await selection(), null);
        await summary.click();
        await panel.getByRole('alert').waitFor();
        assert.equal(await selection(), null, 'Failed request cannot clear groups');
        await summary.click();
        await summary.click();
        await panel.locator('[data-group-tree-toggle]').click();
        assert.equal(await selection(), null, 'Opening does not change membership');
        await panel.getByText('Child', {exact:true}).click();
        assert.equal(await selection(), '[2]');
        await summary.click();
        await held.get('1').continue();
        await page.getByRole('cell', {name:'30m', exact:true}).waitFor();
        assert.deepEqual(await depths.allTextContents(), ['30m', '7d'], 'Fast DVR updated while the other was still pending');
        await held.get('2').continue();
        await page.getByRole('cell', {name:'2d', exact:true}).waitFor();
        assert.equal(await name.inputValue(), 'Unsaved camera');
        assert.equal(await query.inputValue(), 'Unsubmitted filter');
        await summary.click();
        assert.equal(await selection(), '[2]', 'Selection survives collapse and background refresh');
        assert.equal(groupRequests, 2, 'Only the failed request is retried');
        await panel.locator('[data-group-tree-check-all]').click();
        const selected = JSON.parse(await selection());
        assert.equal(new Set(selected).size, 1573);
        assert.equal(await name.evaluate(input => new FormData(input.form).getAll('group_ids[]').length), 0);
        assert.equal(await panel.locator('[data-group-count]').textContent(), '1573');
        await panel.locator('[data-group-tree-clear-all]').click();
        assert.equal(await selection(), '[]');
        assert.deepEqual(requests.sort(), ['1','2']);
        assert.deepEqual(errors, []);
        console.log('Camera list browser: progressive updates, edit and filter preserved');
    } finally {
        await browser.close();
    }
})().catch(err => { console.error(err); process.exitCode = 1; });
