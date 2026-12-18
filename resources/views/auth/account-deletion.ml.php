<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Delete your account — MonkeysLegion</title>
</head>
<body>
<main>
    <a href="/account">Back to your account</a>
    <h1>Permanently delete your account</h1>
    <p>This signs you out of all browsers and revokes access to your account. Deletion cannot be undone.</p>
    @if($error !== '')
        <p role="alert">{{ $error }}</p>
    @endif
    <form method="post" action="/account/delete">
        <input type="hidden" name="_csrf" value="{{ $csrf }}">
        <p>
            <label for="password">Current password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" maxlength="72" required>
        </p>
        @if($requiresTotp)
            <p>
                <label for="code">Fresh six-digit authenticator code</label>
                <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
            </p>
            <p>Recovery codes cannot authorize deletion. If you just used a code to sign in, wait for the next one.</p>
        @endif
        <p><label><input type="checkbox" name="confirm" value="delete" required> I understand this is permanent.</label></p>
        <button type="submit">Permanently delete my account</button>
    </form>
</main>
</body>
</html>
