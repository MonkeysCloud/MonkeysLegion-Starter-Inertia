<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Passkeys — MonkeysLegion</title>
    <script nonce="{{ $nonce }}" src="/assets/browser-passkeys.js" defer></script>
</head>
<body>
<main>
    <h1>{{ $manage ? 'Passkeys' : 'Sign in with a passkey' }}</h1>
    <p role="status" id="passkey-status"></p>
    @if($manage)
        <a href="/account">Back to your account</a>
        @if($eligible)
            <form method="post" data-passkey="enroll">
                <input type="hidden" name="csrf" value="{{ $csrf }}">
                <label for="passkey-password">Current password</label>
                <input type="password" id="passkey-password" name="password" autocomplete="current-password" maxlength="72" required>
                <button type="submit">Add passkey</button>
            </form>
            @foreach($credentials as $credential)
                <form method="post" data-passkey="remove">
                    <input type="hidden" name="csrf" value="{{ $csrf }}">
                    <input type="hidden" name="id" value="{{ $credential['id'] }}">
                    <label>Current password for passkey added {{ $credential['created'] }}
                        <input type="password" name="password" autocomplete="current-password" maxlength="72" required>
                    </label>
                    <button type="submit">Remove passkey</button>
                </form>
            @endforeach
        @else
            <p>Passkeys are available only for verified accounts without authenticator verification enabled.</p>
        @endif
    @else
        <form method="post" data-passkey="sign-in">
            <input type="hidden" name="csrf" value="{{ $csrf }}">
            <label for="passkey-email">Email</label>
            <input type="email" id="passkey-email" name="email" autocomplete="username" maxlength="254" required>
            <button type="submit">Use passkey</button>
        </form>
        <a href="/sign-in">Sign in with a password instead</a>
    @endif
</main>
</body>
</html>
