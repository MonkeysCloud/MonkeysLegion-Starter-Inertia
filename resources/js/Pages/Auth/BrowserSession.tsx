import { Head } from '@inertiajs/react';

type Props = {
    screen: 'sign-in' | 'two-factor' | 'account';
    csrf: string;
    error: string;
};

export default function BrowserSession({ screen, csrf, error }: Props) {
    const title = screen === 'account' ? 'Your account' : screen === 'two-factor' ? 'Authenticator verification' : 'Sign in';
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
        </form> : <form method="post" action="/sign-in">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="email">Email</label>
            <input id="email" name="email" type="email" autoComplete="username" maxLength={254} required />
            <label htmlFor="password">Password</label>
            <input id="password" name="password" type="password" autoComplete="current-password" maxLength={72} required />
            <button type="submit">Sign in</button>
        </form>}
    </main>;
}
