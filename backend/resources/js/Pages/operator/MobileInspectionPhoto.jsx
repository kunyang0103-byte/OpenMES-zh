import { useEffect, useRef, useState } from 'react';
import { __ } from '../../lib/i18n';

export function takeInspectionPhotoToken(location, history) {
    const fragment = location.hash.slice(1);
    if (!fragment) return '';
    const token = fragment.startsWith('token=') ? new URLSearchParams(fragment).get('token') : fragment;
    history.replaceState(history.state, '', location.pathname + location.search);
    return /^[a-f0-9]{64}$/.test(token) ? token : '';
}

export default function MobileInspectionPhoto({ uploadEndpoint }) {
    const [token, setToken] = useState(null);
    const field = useRef(null);
    const [photo, setPhoto] = useState(null);
    const [uploading, setUploading] = useState(false);
    const [message, setMessage] = useState('');

    useEffect(() => {
        const captured = takeInspectionPhotoToken(window.location, window.history);
        setToken((current) => current ?? captured);
    }, []);

    async function upload(event) {
        event.preventDefault();
        if (!photo || uploading) return;
        setUploading(true);
        setMessage('');
        const body = new FormData();
        body.append('photo', photo);
        try {
            const response = await fetch(uploadEndpoint, {
                method: 'POST',
                credentials: 'omit',
                headers: { Accept: 'application/json', 'X-Inspection-Token': token },
                body,
            });
            if (response.ok) {
                setMessage(__('Inspection photo uploaded.'));
                setPhoto(null);
                field.current.value = '';
            } else if ([404, 410].includes(response.status)) {
                setMessage(__('Scan a new inspection photo QR code at the station.'));
            } else {
                const problem = await response.json();
                setMessage(problem.errors?.photo?.[0] ?? problem.message ?? __('Inspection photo upload failed.'));
            }
        } catch {
            setMessage(__('Inspection photo upload failed.'));
        } finally {
            setUploading(false);
        }
    }

    return (
        <main className="mx-auto max-w-lg p-6">
            <h1 className="mb-6 text-xl font-semibold">{__('Upload inspection photo')}</h1>
            {token ? (
                <form onSubmit={upload} className="space-y-4">
                    <label htmlFor="inspection-photo" className="block">{__('Choose an inspection photo')}</label>
                    <input
                        id="inspection-photo"
                        ref={field}
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        capture="environment"
                        onChange={(event) => setPhoto(event.target.files[0] ?? null)}
                        required
                    />
                    <button type="submit" disabled={!photo || uploading} className="block rounded bg-blue-700 px-4 py-2 text-white disabled:opacity-50">
                        {uploading ? __('Uploading inspection photo…') : __('Upload inspection photo')}
                    </button>
                    <p role="status">{message}</p>
                </form>
            ) : token === '' && <p>{__('Scan a new inspection photo QR code at the station.')}</p>}
        </main>
    );
}
