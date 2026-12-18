import { useEffect, useState } from 'react';

export default function PasswordResetForm({ csrf, failed }: { csrf: string; failed: boolean }) {
    const [token, setToken] = useState('');
    useEffect(() => {
        const fragment = window.location.hash;
        if (!fragment) return;
        history.replaceState(history.state, '', window.location.pathname + window.location.search);
        const match = /^#token=(v1\.[1-9][0-9]{0,11}\.[a-f0-9]{64}\.[a-f0-9]{64})$/.exec(fragment);
        if (match) setToken(match[1]);
    }, []);

    return <>
        {!failed && (token ? <form method="post" action="/reset-password">
            <input type="hidden" name="_csrf" value={csrf} />
            <input type="hidden" name="token" value={token} />
            <label htmlFor="new-password">New password</label>
            <input id="new-password" name="password" type="password" autoComplete="new-password" minLength={8} maxLength={72} required />
            <button type="submit">Reset password</button>
        </form> : <p>Open the link from your reset email in a browser with JavaScript enabled.</p>)}
        <p><a href="/forgot-password">Request a new link</a></p>
    </>;
}
