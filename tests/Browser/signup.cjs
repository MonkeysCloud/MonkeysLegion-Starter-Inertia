// Run against the disposable HTTPS, Redis and Mailpit stack in README.md.
const assert = require('node:assert/strict');
const { randomBytes } = require('node:crypto');
const { chromium } = require(process.env.ML_PLAYWRIGHT_MODULE || 'playwright');

async function readCodes(mail, email, count) {
    for (let attempt = 0; attempt < 60; attempt++) {
        const response = await fetch(new URL('/api/v1/messages', mail));
        assert.ok(response.ok, 'Mailpit inbox request failed');
        const entries = ((await response.json()).messages ?? []).filter(message => message.Subject === 'Verify your email address'
            && message.To.some(recipient => recipient.Address === email));
        if (entries.length >= count) {
            return Promise.all(entries.map(async entry => {
                const detail = await fetch(new URL(`/api/v1/message/${encodeURIComponent(entry.ID)}`, mail));
                assert.ok(detail.ok, 'Mailpit message request failed');
                const code = (await detail.json()).Text?.match(/\b[a-f0-9]{64}\b/)?.[0];
                assert.ok(code, 'No verification code found in captured email');
                return code;
            }));
        }
        await new Promise(resolve => setTimeout(resolve, 250));
    }
    assert.fail('The Redis worker did not deliver the expected verification email to Mailpit');
}

(async () => {
    const base = new URL(process.env.ML_BROWSER_URL || 'https://127.0.0.1:19443');
    const mail = new URL(process.env.ML_MAILPIT_URL || 'http://127.0.0.1:19225');
    assert.equal(base.protocol, 'https:');
    assert.equal(base.hostname, '127.0.0.1');
    assert.equal(mail.hostname, '127.0.0.1');
    const email = `signup-${randomBytes(8).toString('hex')}@example.test`;
    const password = `Browser-R9!${randomBytes(16).toString('hex')}`;
    const browser = await chromium.launch({ executablePath: process.env.ML_CHROMIUM_PATH || undefined });
    try {
        const context = await browser.newContext({ ignoreHTTPSErrors: true }); // disposable self-signed certificate only
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const go = path => page.goto(new URL(path, base).href);
        const button = name => page.getByRole('button', { name, exact: true });
        const field = name => page.getByLabel(name, { exact: true });
        const status = text => page.getByRole('status').getByText(text, { exact: true }).waitFor();
        const signup = async (candidate, confirmation = candidate) => {
            await field('Name').fill('Browser Signup');
            await field('Email').fill(email.toUpperCase());
            await field('Password').fill(candidate);
            await field('Confirm password').fill(confirmation);
            return Promise.all([page.waitForResponse(response => response.request().method() === 'POST'
                && new URL(response.url()).pathname === '/sign-up'), button('Create account').click()]);
        };
        const path = () => new URL(page.url()).pathname;
        const verify = async token => {
            await field('Verification code').fill(token);
            await button('Verify email').click();
        };
        const signedOut = async () => {
            const response = await context.request.get(new URL('/account', base).href, { maxRedirects: 0 });
            assert.equal(response.status(), 303);
            assert.equal(response.headers().location, '/sign-in');
        };

        await go('/sign-in');
        await page.getByRole('link', { name: 'Create an account' }).click();
        const cookie = (await context.cookies(base.origin)).find(item => item.name === '__Host-session');
        assert.ok(cookie?.httpOnly && cookie.secure && cookie.sameSite === 'Lax');
        for (const endpoint of ['/sign-up', '/verify-email/request', '/verify-email']) {
            const denied = await context.request.post(new URL(endpoint, base).href, {
                form: { email, token: '0'.repeat(64) }, headers: { Origin: base.origin },
            });
            assert.equal(denied.status(), 419);
        }

        const [mismatch] = await signup(password, password + 'x');
        assert.equal(mismatch.status(), 422);
        await page.getByRole('alert').getByText('Check your name, email, and matching passwords.').waitFor();
        assert.equal(await field('Password').inputValue(), '');
        const [created] = await signup(password);
        assert.equal(created.status(), 303);
        const sent = 'If the account is eligible, a verification code will be sent.';
        await status(sent);
        assert.equal(path(), '/verify-email');
        await signedOut();
        await go('/sign-in');
        await field('Email').fill(email);
        await field('Password').fill(password);
        await button('Sign in').click();
        await page.waitForURL(new URL('/verify-email', base).href);
        await signedOut();
        const [first] = await readCodes(mail, email, 1);
        assert.ok(!(await page.locator('#app').getAttribute('data-page')).includes(first), 'Code must not be a page prop');

        await go('/sign-up');
        const [duplicate] = await signup(password + 'x');
        assert.equal(duplicate.status(), 303);
        await status(sent);
        await verify('0'.repeat(64));
        await page.getByRole('alert').getByText('Invalid or expired code.').waitFor();
        await field('Email').fill(email);
        await button('Send verification code').click();
        await status(sent);
        const resent = (await readCodes(mail, email, 2)).find(code => code !== first);
        assert.ok(resent, 'Resend must issue a new code');

        await verify(resent);
        await status('Email verified. You can now sign in.');
        assert.equal(path(), '/sign-in');
        assert.equal(new URL(page.url()).search, '');
        await signedOut();
        await go('/verify-email');
        await verify(resent);
        await page.getByRole('alert').getByText('Invalid or expired code.').waitFor();

        await go('/sign-in');
        await field('Email').fill(email);
        await field('Password').fill(password);
        await button('Sign in').click();
        await page.getByRole('heading', { name: 'Your account' }).waitFor();
        console.log('HTTPS signup, CSRF, duplicate safety, Redis → SMTP verification and resend, single-use code, and sign-in passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
