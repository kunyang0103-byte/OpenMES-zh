import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import axios from 'axios';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../lib/unitSerialisation.js';

function requestKey() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}

const errorText = (errors) => Object.values(errors ?? {}).flat().join(' ');

function StationField({ stations, form }) {
    if (stations.length <= 1) return null;

    return (
        <label className="tr-input">
            <span>实际工位</span>
            <select value={form.data.station_id} onChange={(event) => form.setData('station_id', event.target.value)} required>
                <option value="">请选择工位</option>
                {stations.map((station) => <option key={station.id} value={station.id}>{station.name}</option>)}
            </select>
        </label>
    );
}

export function PrepareWorkOrder({ order, release, action, stations }) {
    const form = useForm({
        release_id: release,
        action_id: action.id,
        station_id: stations.length === 1 ? stations[0].id : '',
    });

    function complete(event) {
        event.preventDefault();
        form.post('/operator/execution/work-orders/' + order + '/preparation', { preserveScroll: true });
    }

    return (
        <form className="tr-action" onSubmit={complete}>
            <StationField stations={stations} form={form} />
            <button className="tr-button" disabled={form.processing || !form.data.station_id}>确认本项工单准备</button>
            {form.hasErrors && <p role="alert">{errorText(form.errors)}</p>}
        </form>
    );
}

export function PrepareUnitLabel({ order, stations, node }) {
    const [key, setKey] = useState(requestKey);
    const form = useForm({ sn: '', station_id: stations.length === 1 ? stations[0].id : '' });

    function prepare(event) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            request_key: key,
            order_id: order,
            return_traveler: 1,
            traveler_node: node,
        }));
        form.post('/operator/execution/launch', {
            preserveScroll: true,
            onSuccess: () => {
                setKey(requestKey());
                form.reset();
            },
        });
    }

    return (
        <form className="tr-action" onSubmit={prepare}>
            <StationField stations={stations} form={form} />
            <label className="tr-input">
                <span>已分配的最终 SN（留空按规则发号）</span>
                <input value={form.data.sn} onChange={(e) => form.setData('sn', e.target.value)} maxLength={UNIT_IDENTIFIER_MAX_LENGTH} autoComplete="off" />
            </label>
            <button className="tr-button" disabled={form.processing || !form.data.station_id}>确定最终 SN</button>
            {form.hasErrors && <p role="alert">{errorText(form.errors)}</p>}
        </form>
    );
}

function LabelDownloads({ urls, serial }) {
    const [loading, setLoading] = useState('');
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    async function download(format) {
        setLoading(format);
        setError('');
        setMessage('');
        try {
            const response = await axios.get(urls[format], { responseType: 'blob' });
            const expected = format === 'pdf' ? 'application/pdf' : 'application/zpl';
            if (!response.data.size || !response.headers['content-type']?.startsWith(expected)) {
                throw new Error('Unexpected label response');
            }
            const href = URL.createObjectURL(response.data);
            const link = document.createElement('a');
            link.href = href;
            link.download = 'label-unit-' + serial.replace(/[^a-zA-Z0-9_-]/g, '_') + '.' + format;
            link.click();
            window.setTimeout(() => URL.revokeObjectURL(href), 60_000);
            setMessage('已下载打印文件，SN ' + serial + '。');
        } catch {
            setError('标签文件下载失败。请检查模板或网络，再重试下载原 SN。');
        } finally {
            setLoading('');
        }
    }

    return (
        <div>
            <div className="flex flex-wrap gap-2">
                {['pdf', 'zpl'].map((format) => (
                    <button key={format} type="button" className="tr-button tr-secondary" disabled={Boolean(loading)}
                        onClick={() => download(format)}>
                        {loading === format ? '正在下载…' : '下载 ' + format.toUpperCase() + ' 标签'}
                    </button>
                ))}
            </div>
            {message && <p role="status">{message}</p>}
            {error && <p role="alert">{error}</p>}
        </div>
    );
}

function Reprint({ endpoint, label, printUrl }) {
    const canScan = label.can_reprint;
    const initialMode = canScan ? 'readable' : 'unreadable';
    const [mode, setMode] = useState(initialMode);
    const [selected, setSelected] = useState('');
    const [scan, setScan] = useState('');
    const [reason, setReason] = useState('');
    const [evidence, setEvidence] = useState('');
    const [key, setKey] = useState(requestKey);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [links, setLinks] = useState(() => label.reprint_receipt ? {
        pdf: printUrl + '/pdf?receipt=' + label.reprint_receipt,
        zpl: printUrl + '/zpl?receipt=' + label.reprint_receipt,
    } : null);
    const stations = label.reprint_stations?.[mode] ?? [];
    const station = stations.length === 1 ? stations[0].id : selected;

    async function reprint(event) {
        event.preventDefault();
        setBusy(true);
        setError('');
        try {
            const { data } = await axios.post(endpoint, {
                station_id: station,
                mode,
                scan: mode === 'readable' ? scan : null,
                reason,
                evidence: mode === 'unreadable' ? evidence : null,
                request_key: key,
            });
            setLinks(data);
        } catch (e) {
            setError(errorText(e.response?.data?.errors) || '补打未授权。请核对本台设备、工位和账号权限。');
        } finally {
            setBusy(false);
        }
    }

    if (links) {
        return (
            <div className="tr-action">
                <p role="status">原 SN 补打已登记。可重复下载此补打文件。</p>
                <LabelDownloads urls={links} serial={label.sn} />
                <button className="tr-button tr-secondary" type="button" onClick={() => {
                    setLinks(null);
                    setKey(requestKey());
                    setMode(initialMode);
                    setSelected('');
                    setScan('');
                    setReason('');
                    setEvidence('');
                }}>登记另一次补打</button>
            </div>
        );
    }

    return (
        <details>
            <summary>损坏标签补打</summary>
            <form className="tr-action" onSubmit={reprint}>
                {canScan && label.can_verify && (
                    <label className="tr-input">
                        <span>原标签状态</span>
                        <select value={mode} onChange={(event) => {
                            setMode(event.target.value);
                            setSelected('');
                        }}>
                            <option value="readable">条码仍可识读</option>
                            <option value="unreadable">不可识读，主管核实</option>
                        </select>
                    </label>
                )}
                {stations.length > 1 && (
                    <label className="tr-input">
                        <span>实际补打工位</span>
                        <select value={selected} onChange={(event) => setSelected(event.target.value)} required>
                            <option value="">请选择工位</option>
                            {stations.map((choice) => <option key={choice.id} value={choice.id}>{choice.name}</option>)}
                        </select>
                    </label>
                )}
                {mode === 'readable' ? (
                    <>
                        <label className="tr-input">
                            <span>扫描原标签 SN</span>
                            <input value={scan} onChange={(event) => setScan(event.target.value)} required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} autoComplete="off" />
                        </label>
                        {!label.can_verify && <p className="tr-note">原标签不可识读时，请主管核实本台原 SN。</p>}
                    </>
                ) : (
                    <label className="tr-input">
                        <span>主管核实原 SN 的依据</span>
                        <input value={evidence} onChange={(event) => setEvidence(event.target.value)} required maxLength={500} autoComplete="off" />
                    </label>
                )}
                <label className="tr-input">
                    <span>补打原因</span>
                    <input value={reason} onChange={(event) => setReason(event.target.value)} required maxLength={500} autoComplete="off" />
                </label>
                <button type="submit" className="tr-button" disabled={busy || !station}>登记原 SN 补打</button>
                {error && <p role="alert">{error}</p>}
            </form>
        </details>
    );
}

export default function UnitLabelPanel({ unit, label, formatTime }) {
    const form = useForm({ scan: '', station_id: label.station_id });
    const url = '/operator/execution/unit-label/' + unit;
    const printUrl = '/packaging/labels/serial-unit/' + unit;

    function confirm(event) {
        event.preventDefault();
        form.post(url + '/confirm', { preserveScroll: true, onSuccess: () => form.reset('scan') });
    }

    return (
        <section className="tr-panel" aria-label="整机标签">
            <h2>整机标签 · {label.sn}</h2>
            <p>{label.confirmed_at ? '已回扫 · ' + formatTime(label.confirmed_at) : '待贴标回扫。请将标签贴在本台实物上，再扫描已贴标签。'}</p>
            {label.can_print && <LabelDownloads urls={{ pdf: printUrl + '/pdf', zpl: printUrl + '/zpl' }} serial={label.sn} />}
            {label.can_confirm && (
                <form className="tr-action" onSubmit={confirm}>
                    <label className="tr-input">
                        <span>回扫实物标签 SN</span>
                        <input value={form.data.scan} onChange={(e) => form.setData('scan', e.target.value)} required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} autoComplete="off" />
                    </label>
                    <button className="tr-button" disabled={form.processing}>确认实物标签</button>
                    {form.hasErrors && <p role="alert">{errorText(form.errors)}</p>}
                </form>
            )}
            {(label.can_reprint || label.can_verify) && <Reprint endpoint={url + '/reprint'} label={label} printUrl={printUrl} />}
        </section>
    );
}
