// Disposable HTTPS loopback instance with an unenrolled fixture account and isolated Auth state.
const assert = require('node:assert/strict');
const { createHmac } = require('node:crypto');
const { chromium } = require(process.env.ML_PLAYWRIGHT_MODULE || 'playwright');

function codeAt(secret, step) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const bits = Array.from(secret, char => alphabet.indexOf(char).toString(2).padStart(5, '0')).join('');
    const key = Buffer.from(bits.match(/.{8}/g).map(byte => parseInt(byte, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(step));
    const bytes = createHmac('sha1', key).update(counter).digest();
    return String((bytes.readUInt32BE(bytes[19] & 15) & 0x7fffffff) % 1e6).padStart(6, '0');
}

(async () => {
    const base = new URL(process.env.ML_BROWSER_URL || 'https://127.0.0.1:19443');
    assert.equal(base.protocol, 'https:');
    assert.equal(base.hostname, '127.0.0.1');
    const browser = await chromium.launch({ executablePath: process.env.ML_CHROMIUM_PATH || undefined });
    try {
        const context = await browser.newContext({ ignoreHTTPSErrors: true });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const path = suffix => new URL(suffix, base).href;
        const password = 'fixture-password';
        const login = async (target) => {
            await page.goto(path('/sign-in'));
            await page.getByLabel('Email', { exact: true }).fill('member@example.test');
            await page.getByLabel('Password', { exact: true }).fill(password);
            await page.getByRole('button', { name: 'Sign in', exact: true }).click();
            await page.waitForURL(path(target));
        };
        const verify = async code => {
            await page.getByLabel('Authenticator or recovery code').fill(code);
            await page.getByRole('button', { name: 'Verify code' }).click();
        };
        const codes = async () => {
            await page.getByRole('heading', { name: 'Save your recovery codes' }).waitFor();
            const values = await page.locator('li code').allTextContents();
            assert.equal(values.length, 8);
            return values;
        };
        await login('/account');
        const prior = await context.storageState();
        for (const action of ['begin', 'confirm', 'recovery-codes', 'disable']) {
            const noCsrf = await context.request.post(path(`/account/two-factor/${action}`), {
                form: { password }, headers: { Origin: base.origin },
            });
            assert.equal(noCsrf.status(), 419);
        }
        await page.getByLabel('Current password').fill(password);
        const begin = page.waitForResponse(path('/account/two-factor/begin'));
        await page.getByRole('button', { name: 'Set up an authenticator' }).click();
        assert.match((await begin).headers()['cache-control'], /no-store/);
        const secret = await page.locator('main code').textContent();
        assert.match(secret, /^[A-Z2-7]{32}$/);
        if (Date.now() % 30000 > 20000) {
            await new Promise(resolve => setTimeout(resolve, 30000 - Date.now() % 30000 + 100));
        }
        const step = Math.floor(Date.now() / 30000);
        await page.getByLabel('Authenticator code', { exact: true }).fill(codeAt(secret, step - 1));
        await page.getByRole('button', { name: 'Enable two-factor authentication' }).click();
        const oldCodes = await codes();
        const oldContext = await browser.newContext({ storageState: prior, ignoreHTTPSErrors: true });
        const revoked = await oldContext.request.get(path('/account'), { maxRedirects: 0 });
        assert.equal(revoked.status(), 303);
        await oldContext.close();
        await login('/sign-in/two-factor');
        await verify(oldCodes[0]);
        await page.waitForURL(path('/account'));
        let form = page.locator('form[action$="/recovery-codes"]');
        await form.getByLabel('Current password').fill(password);
        await form.getByLabel('Authenticator code').fill(codeAt(secret, step));
        await form.getByRole('button').click();
        const replacements = await codes();
        assert.ok(oldCodes.every(code => !replacements.includes(code)));
        await login('/sign-in/two-factor');
        await verify(oldCodes[1]);
        await page.getByRole('alert').filter({ hasText: 'The code was not accepted' }).waitFor();
        await verify(replacements[0]);
        await page.waitForURL(path('/account'));
        form = page.locator('form[action$="/disable"]');
        await form.getByLabel('Current password').fill(password);
        await form.getByLabel('Authenticator code').fill(codeAt(secret, step + 1));
        await form.getByRole('button').click();
        await page.waitForURL(path('/sign-in'));
        await login('/account');
        await page.getByRole('button', { name: 'Set up an authenticator' }).waitFor();
        console.log('HTTPS browser TOTP setup, CSRF, session revocation, recovery replacement, and disable passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
