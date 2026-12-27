(() => {
    'use strict';
    const decode = value => Uint8Array.from(atob(value), char => char.charCodeAt(0));
    const encode = value => btoa(Array.from(new Uint8Array(value), byte => String.fromCharCode(byte)).join(''))
        .replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '');
    const status = document.querySelector('#passkey-status');
    for (const form of document.querySelectorAll('form[data-passkey]')) {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const button = form.querySelector('button');
            const data = new FormData(form);
            const password = form.querySelector('input[type=password]');
            if (password) password.value = '';
            button.disabled = true;
            status.textContent = '';
            async function post(path, body) {
                const response = await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json',
                    'X-CSRF-Token': data.get('csrf') }, body: JSON.stringify(body) });
                if (!response.ok) throw new Error('Request rejected');
                return response.json();
            }
            try {
                if (form.dataset.passkey === 'remove') {
                    await post('/account/passkeys/remove', { id: data.get('id'), password: data.get('password') });
                    form.remove();
                    status.textContent = 'Passkey removed.';
                    return;
                }
                if (!window.PublicKeyCredential || !window.isSecureContext) throw new Error('Passkeys unavailable');
                if (form.dataset.passkey === 'enroll') {
                    const options = await post('/account/passkeys/options', { password: data.get('password') });
                    options.challenge = decode(options.challenge);
                    options.user.id = decode(options.user.id);
                    options.excludeCredentials?.forEach(item => { item.id = decode(item.id); });
                    const credential = await navigator.credentials.create({ publicKey: options });
                    await post('/account/passkeys/enroll', { id: credential.id,
                        clientDataJSON: encode(credential.response.clientDataJSON),
                        attestationObject: encode(credential.response.attestationObject) });
                    window.location.assign('/account/passkeys');
                    return;
                }
                const options = await post('/sign-in/passkey/options', { email: data.get('email') });
                options.challenge = decode(options.challenge);
                options.allowCredentials.forEach(item => { item.id = decode(item.id); });
                const credential = await navigator.credentials.get({ publicKey: options });
                const { clientDataJSON, authenticatorData, signature, userHandle } = credential.response;
                await post('/sign-in/passkey/finish', { id: credential.id, clientDataJSON: encode(clientDataJSON),
                    authenticatorData: encode(authenticatorData), signature: encode(signature),
                    ...(userHandle ? { userHandle: encode(userHandle) } : {}) });
                window.location.assign('/account');
            } catch {
                status.textContent = 'The passkey request was not accepted. Try again or use your password.';
            } finally {
                button.disabled = false;
            }
        });
    }
})();
