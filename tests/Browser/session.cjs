// Run against a disposable, loopback-only starter configured with the fixture account.
const { strict: assert } = require('node:assert');
const { chromium } = require(process.env.ML_PLAYWRIGHT_MODULE || 'playwright');

(async () => {
    const base = new URL(process.env.ML_BROWSER_URL || 'http://127.0.0.1:18283');
    assert.equal(base.hostname, '127.0.0.1', 'Use a local disposable test instance.');
    const browser = await chromium.launch({ executablePath: process.env.ML_CHROMIUM_PATH || undefined });
    try {
        const context = await browser.newContext();
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        await page.goto(new URL('/account', base).href);
        await page.waitForURL('**/sign-in');
        await page.getByRole('heading', { name: 'Sign in' }).waitFor();
        const before = (await context.cookies()).find(cookie => cookie.name === 'ml_session');
        assert.ok(before?.httpOnly);
        const origin = base.origin;
        const missingCsrf = await context.request.post(origin + '/sign-in', { form: {}, headers: { Origin: origin } });
        assert.equal(missingCsrf.status(), 419);
        await page.getByLabel('Email', { exact: true }).fill('member@example.test');
        await page.getByLabel('Password', { exact: true }).fill('fixture-password');
        await page.getByRole('button', { name: 'Sign in' }).click();
        await page.waitForURL('**/account');
        await page.getByRole('heading', { name: 'Your account' }).waitFor();
        const after = (await context.cookies()).find(cookie => cookie.name === 'ml_session');
        assert.ok(after?.httpOnly);
        assert.notEqual(after.value, before.value);
        await page.getByRole('button', { name: 'Sign out' }).click();
        await page.waitForURL('**/sign-in');
        await page.goto(origin + '/account');
        await page.waitForURL('**/sign-in');
        console.log('Browser sign-in, CSRF rejection, cookie rotation, and sign-out passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
