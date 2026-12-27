import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createValidationPreview } from '../../resources/js/utils/validationPreview.ts';

const origin = 'https://starter.test';
const url = '/account/validation-preview-demo';
const body = { label: 'Example', quantity: 2, includeNote: false };
const valid = () => new Response(null, { status: 204, headers: { 'Precognition-Success': 'true' } });
const invalid = () => Response.json({ errors: [
    { field: 'quantity', message: 'Out of range.' },
    { field: 'quantity', message: 'Check the quantity.' },
] }, { status: 422 });

function setup(t, fetch, options = {}) {
    t.mock.method(globalThis, 'fetch', fetch);
    const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'window');
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: { location: new URL(`${origin}/account`) },
    });
    t.after(() => {
        if (descriptor) Object.defineProperty(globalThis, 'window', descriptor);
        else delete globalThis.window;
    });
    return createValidationPreview({ url, csrfToken: 'csrf-token', ...options });
}

function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return { promise, resolve };
}

test('sends one full typed JSON snapshot with the preview and CSRF headers', async t => {
    const preview = setup(t, async (endpoint, options) => {
        assert.equal(endpoint.href, origin + url);
        assert.equal(options.method, 'PATCH');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.mode, 'same-origin');
        assert.equal(options.redirect, 'error');
        assert.deepEqual(options.headers, {
            Accept: 'application/json', 'Content-Type': 'application/json',
            'X-CSRF-Token': 'csrf-token', Precognition: 'true',
        });
        assert.deepEqual(JSON.parse(options.body), body);
        return valid();
    }, { method: 'PATCH' });
    assert.deepEqual(await preview.check(body), { kind: 'valid' });
    assert.equal(fetch.mock.callCount(), 1);
});

test('reads the Validation error list and keeps multiple messages per field', async t => {
    const preview = setup(t, async () => invalid());
    assert.deepEqual(await preview.check(body), { kind: 'invalid', ...(await invalid().json()) });
});

test('does not report success for unconfirmed or unexpected responses', async t => {
    const responses = [
        new Response(null, { status: 204 }),
        new Response(null, { status: 204, headers: { 'Precognition-Success': 'false' } }),
        Response.json({}, { status: 200, headers: { 'Precognition-Success': 'true' } }),
        Response.json({ errors: { label: ['Invalid'] } }, { status: 422 }),
        Response.json({ errors: [{ field: 'label' }] }, { status: 422 }),
        new Response('<html>Not JSON</html>', { status: 422 }),
        ...[400, 401, 403, 419, 429, 500].map(status => new Response(null, { status })),
    ];
    const statuses = responses.map(r => r.status);
    const preview = setup(t, async () => {
        if (responses.length === 0) throw new TypeError('Redirect or network failure');
        return responses.shift();
    });
    for (const status of statuses) assert.deepEqual(await preview.check(body), { kind: 'unavailable', status });
    assert.equal((await preview.check(body)).kind, 'unavailable');
    assert.equal(fetch.mock.callCount(), statuses.length + 1);
});

test('refuses cross-origin routes and empty CSRF tokens without sending a request', async t => {
    const foreign = setup(t, async () => assert.fail('must not send'), { url: '//other.test/preview' });
    const noToken = createValidationPreview({ url, csrfToken: '' });
    assert.deepEqual(await foreign.check(body), { kind: 'unavailable' });
    assert.deepEqual(await noToken.check(body), { kind: 'unavailable' });
    assert.equal(fetch.mock.callCount(), 0);
});

test('ignores a superseded response even if its transport ignores abort', async t => {
    const first = deferred();
    let oldSignal;
    const preview = setup(t, (_, { signal }) => {
        if (oldSignal) return Promise.resolve(valid());
        oldSignal = signal;
        return first.promise;
    });
    const old = preview.check({ ...body, quantity: 0 });
    assert.deepEqual(await preview.check(body), { kind: 'valid' });
    assert.equal(oldSignal.aborted, true);
    first.resolve(invalid());
    assert.equal(await old, undefined);
});

test('cancels pending body parsing when form data changes or the consumer leaves', async t => {
    const jsonStarted = deferred();
    const jsonResult = deferred();
    const preview = setup(t, async () => ({ status: 422, json() {
        jsonStarted.resolve();
        return jsonResult.promise;
    } }));
    const pending = preview.check(body);
    await jsonStarted.promise;
    preview.cancel();
    jsonResult.resolve(await invalid().json());
    assert.equal(await pending, undefined);
});
