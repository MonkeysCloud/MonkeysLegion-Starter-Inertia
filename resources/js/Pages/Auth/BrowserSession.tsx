import { Head } from '@inertiajs/react';

type Props = {
    screen: 'sign-in' | 'two-factor' | 'account' | 'forgot-password' | 'reset-password';
    csrf: string;
    error: string;
};

export default function BrowserSession({ screen, csrf, error }: Props) {
    const title = { account: 'Your account', 'two-factor': 'Authenticator verification', 'sign-in': 'Sign in',
        'forgot-password': 'Request a password reset', 'reset-password': 'Reset password' }[screen];
    return <main>
        <Head title={title} />
        <h1>{title}</h1>
        {error && <p role="alert">{error}</p>}
        {screen === 'account' ? <form method="post" action="/sign-out">
            <input type="hidden" name="_csrf" value={csrf} />
            <button type="submit">Sign out</button>
        </form> : screen === 'two-factor' ? <form method="post" action="/sign-in/two-factor">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="code">Authenticator code</label>
            <input id="code" name="code" autoComplete="one-time-code" maxLength={128} required />
            <button type="submit">Verify code</button>
        </form> : screen === 'forgot-password' ? <form method="post" action="/forgot-password">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="reset-email">Email</label>
            <input id="reset-email" name="email" type="email" autoComplete="email" maxLength={254} required />
            <button type="submit">Send reset code</button>
        </form> : screen === 'reset-password' ? <form method="post" action="/reset-password">
            <p>If the account is eligible, a reset code will be sent.</p>
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="token">Reset code</label>
            <input id="token" name="token" autoComplete="one-time-code" maxLength={64} required />
            <label htmlFor="new-password">New password</label>
            <input id="new-password" name="password" type="password" autoComplete="new-password" minLength={8} maxLength={72} required />
            <button type="submit">Reset password</button>
        </form> : <form method="post" action="/sign-in">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="email">Email</label>
            <input id="email" name="email" type="email" autoComplete="username" maxLength={254} required />
            <label htmlFor="password">Password</label>
            <input id="password" name="password" type="password" autoComplete="current-password" maxLength={72} required />
            <button type="submit">Sign in</button>
        </form>}
        {screen === 'sign-in' && <a href="/forgot-password">Forgot password?</a>}
        {(screen === 'reset-password' || screen === 'forgot-password' || screen === 'two-factor') && <a href="/sign-in">Back to sign in</a>}
    </main>;
}
