import { Head } from '@inertiajs/react';
import PasswordResetForm from '../../Components/PasswordResetForm';
import ValidationPreviewDemo, { type DemoValues } from '../../Components/ValidationPreviewDemo';

type Device = { id: string; label: string; lastSeenAt: number; current: boolean };

type Props = {
    screen: 'sign-in' | 'two-factor' | 'account' | 'forgot-password' | 'reset-password' | 'sign-up' | 'verify-email';
    csrf: string;
    error: string;
    notice: string;
    totpEnabled?: boolean;
    totpAvailable?: boolean;
    devices?: Device[];
    passkeysEnabled?: boolean;
    validationPreviewDemo?: { saved: DemoValues | null };
};

export default function BrowserSession({ screen, csrf, error, notice, totpEnabled, totpAvailable, devices = [], passkeysEnabled = false, validationPreviewDemo }: Props) {
    const title = { account: 'Your account', 'two-factor': 'Authenticator verification', 'sign-in': 'Sign in',
        'forgot-password': 'Request a password reset', 'reset-password': 'Reset password',
        'sign-up': 'Create an account', 'verify-email': 'Verify your email' }[screen];
    return <main>
        <Head title={title} />
        <h1>{title}</h1>
        {error && <p role="alert">{error}</p>}
        {notice && <p role="status">{notice}</p>}
        {screen === 'sign-up' ? <form method="post" action="/sign-up">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="sign-up-name">Name</label>
            <input id="sign-up-name" name="name" autoComplete="name" minLength={2} maxLength={100} required />
            <label htmlFor="sign-up-email">Email</label>
            <input id="sign-up-email" name="email" type="email" autoComplete="email" maxLength={254} required />
            <label htmlFor="sign-up-password">Password</label>
            <input id="sign-up-password" name="password" type="password" autoComplete="new-password" minLength={8} maxLength={72} required />
            <label htmlFor="sign-up-confirmation">Confirm password</label>
            <input id="sign-up-confirmation" name="password_confirmation" type="password" autoComplete="new-password" minLength={8} maxLength={72} required />
            <button type="submit">Create account</button>
        </form> : screen === 'verify-email' ? <>
            <form method="post" action="/verify-email">
                <input type="hidden" name="_csrf" value={csrf} />
                <label htmlFor="verification-token">Verification code</label>
                <input id="verification-token" name="token" autoComplete="one-time-code" minLength={64} maxLength={64} required />
                <button type="submit">Verify email</button>
            </form>
            <form method="post" action="/verify-email/request">
                <input type="hidden" name="_csrf" value={csrf} />
                <label htmlFor="verification-email">Email</label>
                <input id="verification-email" name="email" type="email" autoComplete="email" maxLength={254} required />
                <button type="submit">Send verification code</button>
            </form>
        </> : screen === 'account' ? <>
            <section aria-label="Two-factor authentication">
                <h2>Two-factor authentication</h2>
                <p>{totpEnabled ? 'Enabled' : 'Not enabled'}</p>
                {!totpAvailable ? <p>Two-factor management is unavailable.</p> : totpEnabled ?
                    (['recovery-codes', 'disable'] as const).map(action => <form key={action} method="post" action={`/account/two-factor/${action}`}>
                        <input type="hidden" name="_csrf" value={csrf} />
                        <label htmlFor={`${action}-password`}>Current password</label>
                        <input id={`${action}-password`} name="password" type="password" autoComplete="current-password" maxLength={72} required />
                        <label htmlFor={`${action}-code`}>Authenticator code</label>
                        <input id={`${action}-code`} name="code" inputMode="numeric" pattern="[0-9]{6}" autoComplete="one-time-code" required />
                        <button type="submit">{action === 'disable' ? 'Disable two-factor authentication' : 'Replace recovery codes'}</button>
                    </form>) : <form method="post" action="/account/two-factor/begin">
                        <input type="hidden" name="_csrf" value={csrf} />
                        <label htmlFor="setup-password">Current password</label>
                        <input id="setup-password" name="password" type="password" autoComplete="current-password" maxLength={72} required />
                        <button type="submit">Set up an authenticator</button>
                    </form>}
            </section>
            <section aria-labelledby="active-browsers">
                <h2 id="active-browsers">Active browser sessions</h2>
                <p>Sessions are listed by browser, not by physical device. Browser labels may be inaccurate.</p>
                <ul>{devices.map(({ id, label, lastSeenAt, current }) => {
                    const seen = new Date(lastSeenAt * 1000);
                    return <li key={id}>
                        <strong>{current ? 'This browser' : 'Other browser'}</strong>
                        <p>{label}</p>
                        <p>Last active: <time dateTime={seen.toISOString()}>{seen.toLocaleString()}</time></p>
                        {!current && <form method="post" action="/account/sessions/revoke">
                            <input type="hidden" name="_csrf" value={csrf} />
                            <input type="hidden" name="device" value={id} />
                            <button type="submit">Sign out this browser session</button>
                        </form>}
                    </li>;
                })}</ul>
            </section>
            <form method="post" action="/sign-out">
                <input type="hidden" name="_csrf" value={csrf} />
                <button type="submit">Sign out</button>
            </form>
            {passkeysEnabled && !totpEnabled && <p><a href="/account/passkeys">Manage passkeys</a></p>}
            <p><a href="/account/delete">Delete your account</a></p>
        </> : screen === 'two-factor' ? <form method="post" action="/sign-in/two-factor">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="code">Authenticator or recovery code</label>
            <input id="code" name="code" autoComplete="one-time-code" maxLength={128} required />
            <button type="submit">Verify code</button>
        </form> : screen === 'forgot-password' ? <form method="post" action="/forgot-password">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="reset-email">Email</label>
            <input id="reset-email" name="email" type="email" autoComplete="email" maxLength={254} required />
            <button type="submit">Send reset link</button>
        </form> : screen === 'reset-password' ? <PasswordResetForm csrf={csrf} failed={error !== ''} />
        : <form method="post" action="/sign-in">
            <input type="hidden" name="_csrf" value={csrf} />
            <label htmlFor="email">Email</label>
            <input id="email" name="email" type="email" autoComplete="username" maxLength={254} required />
            <label htmlFor="password">Password</label>
            <input id="password" name="password" type="password" autoComplete="current-password" maxLength={72} required />
            <button type="submit">Sign in</button>
        </form>}
        {screen === 'sign-in' && <nav aria-label="Account help">
            {passkeysEnabled && <p><a href="/sign-in/passkey">Sign in with a passkey</a></p>}
            <p><a href="/sign-up">Create an account</a></p>
            <p><a href="/verify-email">Verify your email</a></p>
            <p><a href="/forgot-password">Forgot password?</a></p>
        </nav>}
        {screen === 'sign-up' && <p><a href="/verify-email">Already have a verification code?</a></p>}
        {screen !== 'sign-in' && screen !== 'account' && <p><a href="/sign-in">Back to sign in</a></p>}
        {screen === 'account' && validationPreviewDemo &&
            <ValidationPreviewDemo key={csrf} csrf={csrf} saved={validationPreviewDemo.saved} />}
    </main>;
}
