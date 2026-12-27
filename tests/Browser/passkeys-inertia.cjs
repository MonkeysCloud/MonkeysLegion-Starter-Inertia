const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require(process.env.ML_PLAYWRIGHT_MODULE || 'playwright');

async function main() {
    const base = new URL(process.env.ML_BROWSER_URL);
    assert.equal(base.protocol, 'https:');
    assert.equal(base.hostname, 'localhost');
    const browser = await chromium.launch({ executablePath: process.env.ML_CHROMIUM_PATH || undefined });
    try {
        const context = await browser.newContext({ ignoreHTTPSErrors: true });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const cdp = await context.newCDPSession(page);
        await cdp.send('WebAuthn.enable');
        const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', { options: {
            protocol: 'ctap2', transport: 'internal', hasUserVerification: true, isUserVerified: true,
            automaticPresenceSimulation: true } });
        const url = route => new URL(route, base).href;
        async function go(route) {
            // Docker networking can settle after the HTTPS readiness probe on CI.
            // Retry only read-only navigations interrupted by Chromium's network-change error.
            for (let attempt = 0; ; attempt++) {
                try {
                    return await page.goto(url(route));
                } catch (error) {
                    if (attempt === 2 || !String(error).includes('net::ERR_NETWORK_CHANGED')) throw error;
                    console.warn(`Chromium network changed while loading ${route}; retrying GET`);
                    await new Promise(resolve => setTimeout(resolve, 500));
                }
            }
        }
        const click = name => page.getByRole('button', { name, exact: true }).click();
        const wait = route => page.waitForURL(url(route));
        const email = 'member@example.test';
        const password = 'fixture-password';
        await go('/sign-in');
        await page.getByLabel('Email').fill(email);
        await page.getByLabel('Password').fill(password);
        await click('Sign in');
        await wait('/account');
        async function openPasskeyPage(route, linkName) {
            const link = page.getByRole('link', { name: linkName });
            await link.waitFor({ state: 'visible' });
            const href = await link.getAttribute('href');
            assert.equal(href, route, `${linkName} must link to the passkey page`);
            // Use the document response directly instead of racing a click against a response listener.
            const response = await go(href);
            assert.equal(response?.url(), url(route), 'Passkey page unexpectedly redirected');
            assert.equal(response.status(), 200);
            const policy = await response.headerValue('content-security-policy');
            const scripts = policy?.split(';').map(part => part.trim()).find(part => part.startsWith('script-src '));
            assert.ok(scripts?.includes("'strict-dynamic'"), 'Passkey page must enforce production script CSP');
            const nonce = await page.locator('script[src="/assets/browser-passkeys.js"]').evaluate(script => script.nonce);
            assert.ok(nonce && scripts.includes(`'nonce-${nonce}'`), 'Passkey script must use the response CSP nonce');
        }
        await openPasskeyPage('/account/passkeys', 'Manage passkeys');
        const management = page.locator('form[data-passkey=enroll]');
        const entries = page.locator('form[data-passkey=remove]');
        await management.waitFor();
        const denied = await context.request.post(url('/account/passkeys/options'), { data: { password }, headers: { Origin: base.origin } });
        assert.equal(denied.status(), 419);
        const proof = await management.locator('[name=csrf]').inputValue();
        const wrong = await context.request.post(url('/account/passkeys/options'), { data: { password: 'wrong' }, headers: { Origin: base.origin, 'X-CSRF-Token': proof } });
        assert.equal(wrong.status(), 422);
        async function enroll(count) {
            await management.getByLabel('Current password').fill(password);
            const options = page.waitForResponse(res => res.url() === url('/account/passkeys/options'));
            const finished = page.waitForResponse(res => res.url() === url('/account/passkeys/enroll'));
            finished.catch(() => {});
            await click('Add passkey');
            assert.equal((await options).status(), 200, 'Enrollment options were rejected');
            assert.equal((await finished).status(), 200, 'Enrollment assertion was rejected');
            await entries.nth(count - 1).waitFor();
            assert.equal(await entries.count(), count);
        }
        await enroll(1);
        const first = await entries.first().locator('[name=id]').inputValue();
        await cdp.send('WebAuthn.clearCredentials', { authenticatorId });
        await enroll(2);
        const index = (await entries.locator('[name=id]').evaluateAll(nodes => nodes.map(node => node.value))).indexOf(first);
        assert.ok(index >= 0);
        const removal = entries.nth(index);
        await removal.locator('[name=password]').fill(password);
        await removal.getByRole('button', { name: 'Remove passkey' }).click();
        await page.getByRole('status').filter({ hasText: 'Passkey removed.' }).waitFor();
        assert.equal(await entries.count(), 1);
        await go('/account');
        await click('Sign out');
        await wait('/sign-in');
        await openPasskeyPage('/sign-in/passkey', 'Sign in with a passkey');
        await page.getByLabel('Email').fill(email);
        const before = (await context.cookies(base.origin)).find(cookie => cookie.name === '__Host-session');
        assert.ok(before?.httpOnly && before.secure);
        await click('Use passkey');
        await wait('/account');
        const after = (await context.cookies(base.origin)).find(cookie => cookie.name === '__Host-session');
        assert.ok(after && after.value !== before.value, 'Successful login must rotate the session');
        assert.equal((await context.request.get(url('/account'), { maxRedirects: 0 })).status(), 200);
        await click('Sign out');
        await wait('/sign-in');
        await go('/sign-in/passkey');
        const csrf = await page.locator('[name=csrf]').inputValue();
        const headers = { Origin: base.origin, 'X-CSRF-Token': csrf };
        const rejectedOrigin = await context.request.post(url('/sign-in/passkey/options'), {
            headers: { ...headers, Origin: 'https://other.example.test' }, data: { email },
        });
        assert.ok([403, 419].includes(rejectedOrigin.status()));
        const fallback = await context.request.post(url('/sign-in/passkey/options'), { headers, data: { email: 'mfa@example.test' } });
        assert.equal(fallback.status(), 200);
        const masked = await fallback.json();
        assert.equal(masked.allowCredentials.length, 1);
        assert.equal((await context.request.post(url('/sign-in/passkey/finish'), { headers, data: {} })).status(), 401);
        // Pause the normal UI's valid assertion until a separate DB connection commits TOTP enrollment.
        let transitioned = false;
        const finishUrl = url('/sign-in/passkey/finish');
        await page.route(finishUrl, async route => {
            execFileSync('php', [path.join(__dirname, 'passkeys-inertia-db.php'), 'enable-totp'], { timeout: 8000 });
            transitioned = true;
            await route.continue();
        }, { times: 1 });
        await page.getByLabel('Email').fill(email);
        const finish = page.waitForResponse(res => res.url() === finishUrl);
        await click('Use passkey');
        assert.equal((await finish).status(), 401);
        assert.ok(transitioned, 'The policy change must commit before the assertion is submitted');
        assert.equal((await context.request.get(url('/account'), { maxRedirects: 0 })).status(), 303);
        await go('/sign-in');
        await page.getByLabel('Email').fill(email);
        await page.getByLabel('Password').fill(password);
        await click('Sign in');
        await wait('/sign-in/two-factor');
        const account = await context.request.get(url('/account'), { maxRedirects: 0 });
        assert.equal(account.status(), 303, 'Password alone must not open a TOTP account session');
        console.log('Inertia HTTPS passkeys: password proof, CSRF, enrollment, scoped removal, sign-in/session rotation, and in-flight TOTP transition passed.');
    } finally {
        await browser.close();
    }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
