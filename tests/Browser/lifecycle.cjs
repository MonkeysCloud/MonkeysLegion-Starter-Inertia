// Run only against a disposable loopback instance; this test deletes the fixture account.
const { strict: assert } = require('node:assert');
const { chromium } = require(process.env.ML_PLAYWRIGHT_MODULE || 'playwright');

(async () => {
    const base = new URL(process.env.ML_BROWSER_URL || 'http://127.0.0.1:18283');
    assert.equal(base.hostname, '127.0.0.1');
    const browser = await chromium.launch({ executablePath: process.env.ML_CHROMIUM_PATH || undefined });
    const url = path => new URL(path, base).href;
    const signIn = async userAgent => {
        const context = await browser.newContext({ userAgent });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        await page.goto(url('/sign-in'));
        await page.getByLabel('Email', { exact: true }).fill('member@example.test');
        await page.getByLabel('Password', { exact: true }).fill('fixture-password');
        await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await page.waitForURL('**/account');
        return { context, page };
    };
    try {
        const a = await signIn('Lifecycle fixture A');
        const b = await signIn('Lifecycle fixture B');
        await a.page.reload();
        const row = a.page.getByRole('listitem').filter({ hasText: 'Lifecycle fixture B' });
        await row.getByText('Other browser', { exact: true }).waitFor();
        await a.page.getByRole('listitem').filter({ hasText: 'Lifecycle fixture A' }).getByText('This browser').waitFor();
        assert.equal((await a.context.request.post(url('/account/sessions/revoke'), { form: {} })).status(), 419);
        await row.getByRole('button', { name: 'Sign out this browser session' }).click();
        await a.page.getByRole('heading', { name: 'Active browser sessions' }).waitFor();
        assert.equal(await a.page.getByText('Lifecycle fixture B', { exact: true }).count(), 0);
        await b.page.goto(url('/account'));
        await b.page.waitForURL('**/sign-in');
        const c = await signIn('Lifecycle fixture C');
        await a.page.getByRole('link', { name: 'Delete your account' }).click();
        await a.page.waitForURL('**/account/delete');
        assert.equal((await a.context.request.post(url('/account/delete'), { form: {} })).status(), 419);
        await a.page.getByLabel('Current password').fill('wrong-password');
        await a.page.getByRole('checkbox').check();
        await a.page.getByRole('button', { name: 'Permanently delete my account' }).click();
        await a.page.getByRole('alert').getByText(/Deletion was not accepted/).waitFor();
        await a.page.getByLabel('Current password').fill('fixture-password');
        await a.page.getByRole('checkbox').check();
        await a.page.getByRole('button', { name: 'Permanently delete my account' }).click();
        await a.page.waitForURL('**/sign-in');
        await c.page.goto(url('/account'));
        await c.page.waitForURL('**/sign-in');
        await a.page.getByLabel('Email', { exact: true }).fill('member@example.test');
        await a.page.getByLabel('Password', { exact: true }).fill('fixture-password');
        await a.page.getByRole('button', { name: 'Sign in', exact: true }).click();
        await a.page.getByRole('alert').waitFor();
        console.log('Browser lifecycle passed: isolated sessions, CSRF, remote sign-out, wrong-password rejection, deletion, and all-browser revocation.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
