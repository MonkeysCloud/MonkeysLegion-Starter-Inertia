<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Two-factor authentication</title>
</head>
<body>
<main>
    @if($codes !== [])
        <h1>Save your recovery codes</h1>
        <p>Each code can be used once instead of an authenticator code. Save these somewhere safe; they won't be shown again.</p>
        <ul>
        @foreach($codes as $code)
            <li><code>{{ $code }}</code></li>
        @endforeach
        </ul>
        <p><a href="/sign-in">Sign in again</a></p>
    @else
        <h1>Set up your authenticator</h1>
        @if($error !== '')
            <p role="alert">{{ $error }}</p>
        @endif
        @if($uri !== '')
            <p><a href="{{ $uri }}">Open your authenticator</a> or add a time-based entry manually with this key:</p>
            <p><code>{{ $key }}</code></p>
        @endif
        <form method="post" action="/account/two-factor/confirm">
            <input type="hidden" name="_csrf" value="{{ $csrf }}">
            <label for="code">Authenticator code</label>
            <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" required>
            <button type="submit">Enable two-factor authentication</button>
        </form>
        <p><a href="/account">Return to your account</a></p>
    @endif
</main>
</body>
</html>
