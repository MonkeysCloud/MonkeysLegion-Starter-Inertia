// Disposable loopback HTTPS stack with an isolated Mailpit inbox and a pre-enrolled test user.
const assert = require('node:assert/strict');
const { createHmac, randomBytes } = require('node:crypto');
const { chromium } = require(process.env.ML_PLAYWRIGHT_MODULE || 'playwright');

function totp() {
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
    // RFC test key; never use this fixture secret for a real account.
    const bytes = createHmac('sha1', '12345678901234567890').update(counter).digest();
    return String((bytes.readUInt32BE(bytes[19] & 15) & 0x7fffffff) % 1000000).padStart(6, '0');
}

async function readResetLink(mail, seen) {
    for (let i = 0; i < 40; i++) {
        const response = await fetch(new URL('/api/v1/messages', mail));
        assert.ok(response.ok, 'Mailpit inbox request failed');
        const entry = (await response.json()).messages.find(message => !seen.has(message.ID) && message.Subject === 'Reset your password'
            && message.To.some(recipient => recipient.Address === 'member@example.test'));
        if (entry) {
            const detail = await fetch(new URL(`/api/v1/message/${encodeURIComponent(entry.ID)}`, mail));
            assert.ok(detail.ok);
            const link = (await detail.json()).HTML?.match(/href="(https:\/\/[^"\s]+\/reset-password#token=v1\.[0-9]+\.[a-f0-9]{64}\.[a-f0-9]{64})"/)?.[1];
            assert.ok(link, 'No signed reset link found in captured email');
            return new URL(link);
        }
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    assert.fail('The Redis worker did not deliver the reset email to Mailpit');
}

(async () => {
    const base = new URL(process.env.ML_BROWSER_URL || 'https://127.0.0.1:19443');
    const mail = new URL(process.env.ML_MAILPIT_URL || 'http://127.0.0.1:19225');
    assert.equal(base.protocol, 'https:');
    assert.equal(base.hostname, '127.0.0.1');
    assert.equal(mail.hostname, '127.0.0.1');
    const browser = await chromium.launch({ executablePath: process.env.ML_CHROMIUM_PATH || undefined });
    try {
        const context = await browser.newContext({ ignoreHTTPSErrors: true }); // disposable self-signed certificate only
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const cookie = async () => (await context.cookies(base.origin)).find(item => item.name === '__Host-session');
        const login = async password => {
            await page.goto(new URL('/sign-in', base).href);
            await page.getByLabel('Email', { exact: true }).fill('member@example.test');
            await page.getByLabel('Password', { exact: true }).fill(password);
            await page.getByRole('button', { name: 'Sign in', exact: true }).click();
        };
        const submitCode = async code => {
            await page.getByLabel('Authenticator or recovery code', { exact: true }).fill(code);
            await page.getByRole('button', { name: 'Verify code' }).click();
        };
        const landing = await page.goto(new URL('/sign-in', base).href);
        const sessionHeader = (await landing.headerValues('set-cookie')).find(value => value.startsWith('__Host-session='));
        assert.ok(sessionHeader);
        assert.doesNotMatch(sessionHeader, /;\s*Domain=/i);
        const first = await cookie();
        assert.ok(first?.httpOnly && first.secure);
        assert.equal(first.path, '/');
        assert.equal(first.sameSite, 'Lax');
        assert.equal(first.domain, '127.0.0.1');
        await login('fixture-password');
        await page.waitForURL('**/sign-in/two-factor');
        const protectedPage = await context.request.get(new URL('/account', base).href, { maxRedirects: 0 });
        assert.equal(protectedPage.status(), 303);
        const rejected = await context.request.post(new URL('/sign-in/two-factor', base).href, { form: { code: totp() }, headers: { Origin: base.origin } });
        assert.equal(rejected.status(), 419);
        await submitCode(totp());
        await page.waitForURL('**/account');
        await page.getByRole('heading', { name: 'Your account' }).waitFor();
        assert.notEqual((await cookie()).value, first.value);
        const preResetSession = await context.storageState();

        const seen = new Set((await (await fetch(new URL('/api/v1/messages', mail))).json()).messages.map(message => message.ID));
        await page.goto(new URL('/forgot-password', base).href);
        await page.getByLabel('Email', { exact: true }).fill('member@example.test');
        await page.getByRole('button', { name: 'Send reset link' }).click();
        await page.getByRole('status').getByText('If the account is eligible, a reset link will be sent.').waitFor();
        const link = await readResetLink(mail, seen);
        assert.ok(link.origin === base.origin && link.pathname === '/reset-password' && !link.search, 'Unexpected reset link target');
        const password = `Browser-R9!${randomBytes(16).toString('hex')}`;
        const rejectedReset = await context.request.post(new URL('/reset-password', base).href, {
            form: { token: link.hash.slice('#token='.length), password }, headers: { Origin: base.origin },
        });
        assert.equal(rejectedReset.status(), 419);
        // Open in a fresh browser context, as if the user followed it on a different device.
        const resetContext = await browser.newContext({ ignoreHTTPSErrors: true });
        const resetPage = await resetContext.newPage();
        const reset = async () => {
            const landing = await resetPage.goto(link.href);
            assert.equal(landing.status(), 200);
            assert.equal(landing.request().url(), new URL('/reset-password', base).href);
            await resetPage.getByLabel('New password', { exact: true }).fill(password);
            assert.ok(!new URL(resetPage.url()).hash, 'Reset fragment was not scrubbed');
            await resetPage.getByRole('button', { name: 'Reset password', exact: true }).click();
        };
        await reset();
        await resetPage.waitForURL('**/sign-in');
        const oldContext = await browser.newContext({ storageState: preResetSession, ignoreHTTPSErrors: true });
        const oldSession = await oldContext.request.get(new URL('/account', base).href, { maxRedirects: 0 });
        assert.equal(oldSession.status(), 303);
        await oldContext.close();
        await reset();
        await resetPage.getByRole('alert').getByText('Invalid or expired link, or invalid password.', { exact: false }).waitFor();
        await resetContext.close();
        await login('fixture-password');
        await page.getByRole('alert').getByText('Sign-in was not accepted.').waitFor();
        await login(password);
        await page.waitForURL('**/sign-in/two-factor');
        console.log('HTTPS cookie, TOTP login, Redis → SMTP delivery, password reset, link reuse and session revocation passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
