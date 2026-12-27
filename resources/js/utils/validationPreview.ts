type JsonValue = null | boolean | number | string | JsonValue[] | { [key: string]: JsonValue };
export type JsonBody = { [key: string]: JsonValue };
export type FieldError = { field: string; message: string };

export type PreviewResult =
    | { kind: 'valid' }
    | { kind: 'invalid'; errors: FieldError[] }
    | { kind: 'unavailable'; status?: number };

type PreviewOptions = {
    url: string;
    method?: 'POST' | 'PUT' | 'PATCH' | 'DELETE';
    csrfToken: string;
};

export function readFieldErrors(body: unknown): FieldError[] | undefined {
    if (typeof body !== 'object' || body === null || !('errors' in body)
        || !Array.isArray(body.errors) || body.errors.length === 0) {
        return;
    }
    const errors: FieldError[] = [];
    for (const error of body.errors) {
        if (typeof error !== 'object' || error === null
            || typeof error.field !== 'string' || typeof error.message !== 'string') {
            return;
        }
        errors.push({ field: error.field, message: error.message });
    }
    return errors;
}

/** Use only with a write route explicitly configured for precognitive validation. */
export function createValidationPreview({ url, method = 'POST', csrfToken }: PreviewOptions) {
    let active: AbortController | undefined;

    function cancel() {
        const previous = active;
        active = undefined;
        previous?.abort();
    }

    async function check(body: JsonBody): Promise<PreviewResult | undefined> {
        cancel();
        const request = new AbortController();
        active = request;
        let result: PreviewResult;
        let status: number | undefined;
        try {
            const endpoint = new URL(url, window.location.href);
            if (endpoint.origin !== window.location.origin || csrfToken === '') {
                return { kind: 'unavailable' };
            }
            const response = await fetch(endpoint, {
                method,
                credentials: 'same-origin',
                mode: 'same-origin',
                redirect: 'error',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                    Precognition: 'true',
                },
                body: JSON.stringify(body),
                signal: request.signal,
            });
            status = response.status;
            if (status === 204 && response.headers.get('Precognition-Success') === 'true') {
                result = { kind: 'valid' };
            } else if (status === 422) {
                const errors = readFieldErrors(await response.json());
                result = errors ? { kind: 'invalid', errors } : { kind: 'unavailable', status };
            } else {
                result = { kind: 'unavailable', status };
            }
        } catch {
            result = { kind: 'unavailable', status };
        } finally {
            if (active === request) {
                active = undefined;
            }
        }
        // Abort alone is not enough: the response/body may already have resolved.
        return request.signal.aborted ? undefined : result;
    }

    return { check, cancel };
}
