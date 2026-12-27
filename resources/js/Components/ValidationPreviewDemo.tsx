import { type FormEvent, useEffect, useMemo, useState } from 'react';
import { createValidationPreview, readFieldErrors, type FieldError } from '../utils/validationPreview';

export type DemoValues = { label: string; quantity: number; includeNote: boolean };
const url = '/account/validation-preview-demo';

export default function ValidationPreviewDemo({ csrf, saved }: { csrf: string; saved: DemoValues | null }) {
    const preview = useMemo(() => createValidationPreview({ url, csrfToken: csrf }), [csrf]);
    useEffect(() => () => preview.cancel(), [preview]);

    const [label, setLabel] = useState(saved?.label ?? '');
    const [quantity, setQuantity] = useState(String(saved?.quantity ?? 1));
    const [includeNote, setIncludeNote] = useState(saved?.includeNote ?? false);
    const [checking, setChecking] = useState(false);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<FieldError[]>([]);
    const [status, setStatus] = useState('');

    // Unlike FormData, this snapshot preserves the DTO's number and boolean types.
    const body = () => ({ label, quantity: quantity === '' ? null : Number(quantity), includeNote });

    function clearPreview() {
        preview.cancel();
        setChecking(false);
        setErrors([]);
        setStatus('');
    }

    async function check() {
        clearPreview();
        setChecking(true);
        const result = await preview.check(body());
        if (!result) return;
        setChecking(false);
        switch (result.kind) {
            case 'valid':
                setStatus('Validation passed. Nothing was saved.');
                break;
            case 'invalid':
                setErrors(result.errors);
                setStatus('Check the highlighted fields. Nothing was saved.');
                break;
            case 'unavailable':
                setStatus('Could not preview validation. Refresh the page if your session expired.');
                break;
        }
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        clearPreview();
        setSaving(true);
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'error',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf,
                },
                body: JSON.stringify(body()),
            });
            if (response.status === 200) {
                setStatus('Saved in this browser session.');
            } else if (response.status === 422) {
                const fieldErrors = readFieldErrors(await response.json());
                if (!fieldErrors) throw new Error('Unexpected validation response');
                setErrors(fieldErrors);
                setStatus('Check the highlighted fields. Nothing was saved.');
            } else {
                throw new Error('Save failed');
            }
        } catch {
            setStatus('Could not confirm the save. Refresh the page before trying again.');
        } finally {
            setSaving(false);
        }
    }

    function fieldFeedback(field: keyof DemoValues) {
        const messages = errors.filter(error => error.field === field).map(error => error.message);
        const id = `preview-demo-${field}-errors`;
        return {
            props: { 'aria-invalid': messages.length > 0, 'aria-describedby': messages.length ? id : undefined },
            messages: messages.length > 0 && <p id={id}>{messages.join(' ')}</p>,
        };
    }

    const labelFeedback = fieldFeedback('label');
    const quantityFeedback = fieldFeedback('quantity');
    const noteFeedback = fieldFeedback('includeNote');
    return <section aria-labelledby="preview-demo-title">
        <h2 id="preview-demo-title">Validation preview demo</h2>
        <p>Check all fields without saving, or save the example values to this browser session.</p>
        <form onSubmit={submit} noValidate>
            <fieldset disabled={saving}>
                <legend>Example values</legend>
                <label htmlFor="preview-demo-label">Label</label>
                <input id="preview-demo-label" value={label} {...labelFeedback.props}
                    onChange={event => { clearPreview(); setLabel(event.target.value); }} />
                {labelFeedback.messages}
                <label htmlFor="preview-demo-quantity">Quantity</label>
                <input id="preview-demo-quantity" type="number" value={quantity} {...quantityFeedback.props}
                    onChange={event => { clearPreview(); setQuantity(event.target.value); }} />
                {quantityFeedback.messages}
                <label>
                    <input type="checkbox" checked={includeNote} {...noteFeedback.props}
                        onChange={event => { clearPreview(); setIncludeNote(event.target.checked); }} />
                    Include a note
                </label>
                {noteFeedback.messages}
                <button type="button" onClick={check} disabled={checking}>{checking ? 'Checking…' : 'Check values'}</button>
                <button type="submit">{saving ? 'Saving…' : 'Save example values'}</button>
            </fieldset>
            <p role="status">{status}</p>
        </form>
    </section>;
}
