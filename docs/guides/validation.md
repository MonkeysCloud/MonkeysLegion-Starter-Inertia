# Validation

Validation is done via attributes on DTO (Data Transfer Object) properties. DTOs are auto-hydrated from the request body and validated before reaching the controller.

## Request DTOs

```php
<?php
declare(strict_types=1);

namespace App\Dto;

use MonkeysLegion\Validation\Attributes\{NotBlank, Length, Email, Range, Choice};

final readonly class CreateUserRequest
{
    public function __construct(
        #[NotBlank]
        #[Length(min: 2, max: 255)]
        public string $name,

        #[NotBlank]
        #[Email]
        public string $email,

        #[NotBlank]
        #[Length(min: 8, max: 64)]
        public string $password,

        #[Range(min: 18, max: 120)]
        public int $age,

        #[Choice(['admin', 'user', 'guest'])]
        public string $role = 'user',
    ) {}
}
```

## Using DTOs in Controllers

```php
#[Route('POST', '/users', name: 'users.create')]
public function create(CreateUserRequest $dto): Response
{
    // $dto is already validated — if invalid, a 422 is returned automatically
    $user = $this->service->create($dto);
    return Response::json(['data' => $user], 201);
}
```

## Validation Attributes

| Attribute | Purpose |
|-----------|---------|
| `#[NotBlank]` | Value must not be empty/null |
| `#[Length(min, max)]` | String length constraint |
| `#[Email]` | Must be a valid email address |
| `#[Range(min, max)]` | Numeric range constraint |
| `#[Choice([...])]` | Must be one of the allowed values |
| `#[Pattern(regex)]` | Must match a regex pattern |
| `#[Url]` | Must be a valid URL |
| `#[Date]` | Must be a valid date |
| `#[DateTime]` | Must be a valid datetime |
| `#[Uuid]` | Must be a valid UUID |
| `#[Unique(entity, field)]` | Must be unique in the database |
| `#[WhenExists]` | Validate only when the field is present |

## Validation Error Response

When validation fails, a 422 Unprocessable Entity response is returned:

```json
{
    "errors": {
        "email": ["The email field must be a valid email address."],
        "password": ["The password must be at least 8 characters."]
    }
}
```

## Opt-in validation preview (React/Inertia)

Use `createValidationPreview` from `resources/js/utils/validationPreview.ts` only with a same-origin write route **explicitly** wired to MonkeysLegion Validation's `PrecognitiveValidationMiddleware`. Sending the header to an ordinary write route does not prevent it from saving. The helper does not probe arbitrary routes, add `X-Inertia`, retry, or submit the form.

```ts
const preview = createValidationPreview({ url: '/account/validation-preview-demo', csrfToken: csrf });
const result = await preview.check({ label: 'Sample', quantity: 2, includeNote: false });
```

- Send the **whole DTO** as a JSON object (`Content-Type: application/json`), with actual numbers and booleans, not string values from `FormData`. The helper sends `Precognition: true`, `X-CSRF-Token`, and same-origin session credentials. There is no partial-field preview.
- A preview passes only on HTTP `204` with `Precognition-Success: true`. A `422` uses `{ "errors": [{ "field": "quantity", "message": "…" }] }`, distinct from the object-shaped error map above. Missing or malformed responses and guard failures are not a validation success. Preview results only describe the snapshot that was checked.
- Keep one helper per form. A new check supersedes the previous request; call `preview.cancel()` and clear old feedback on edits, ordinary submit, and unmount. Cancelled checks return `undefined`; cancelling the request does not undo anything server-side.
- Submit normally without `Precognition`, including CSRF. Server-side validation and authorization still apply. Mount validation middleware **after** session/CSRF, rate limiting and authorization; keep DTO construction and validation free of writes and other action side effects.

### Run the starter example

Install the starter dependencies, including Validation `^2.3`, and build the frontend:

```sh
composer install
npm ci
npm run build
```

Set `VALIDATION_PREVIEW_DEMO_ENABLED=true` in `.env` and set `APP_URL` to the exact browser origin. Restart the app (rebuild any cached config). Sign in as a verified user and open `/account` using the starter's normal browser session setup. **Check values** demonstrates typed JSON and 422 field errors without changing the saved example. **Save example values** validates again and stores the sample in the current session; reload to see the saved values. No application records or jobs are created. The usual session lifecycle (including last-activity bookkeeping) still runs during preview. This demo does not enable preview for other starter forms or endpoints.

Run `npm test` on Node 22.18+ (or newer) for the helper checks. `composer test -- --filter ValidationPreviewDemoTest` exercises the real HTTP route with released Validation `^2.3`, including the default-disabled path.

## Custom Validation

Create custom validation rules by implementing the validator interface:

```php
#[Attribute]
final class StrongPassword implements ValidationAttribute
{
    public function validate(mixed $value, ValidationContext $ctx): ?string
    {
        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/', $value)) {
            return 'Password must contain uppercase, lowercase, and a number.';
        }
        return null; // null = valid
    }
}
```

## Conditional Validation

```php
public function __construct(
    #[NotBlank]
    #[Length(min: 2, max: 255)]
    public string $name,

    #[WhenExists]
    #[Email]
    public ?string $email = null,  // Only validated if present
) {}
```
