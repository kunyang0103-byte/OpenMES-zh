const empty = { mode: 'device', min_reports: 1, measurements: [] };

export default function TestReportConfig({ value, onChange }) {
    const measurements = value?.measurements ?? [];
    const update = (key, next) => onChange({ ...(value ?? empty), [key]: next });
    const updateItem = (index, key, next) =>
        update('measurements', measurements.map((item, i) => (i === index ? { ...item, [key]: next } : item)));
    const input = 'w-full rounded border border-om-line bg-om-surface p-1';

    return (
        <fieldset className="space-y-2">
            <legend>测试报告规则</legend>
            <label className="block">
                结果来源
                <select
                    className={input}
                    value={value?.mode ?? ''}
                    onChange={(event) => (event.target.value ? update('mode', event.target.value) : onChange(null))}
                >
                    <option value="">沿用已有测试入口</option>
                    <option value="device">设备报告</option>
                    <option value="manual">质量批准后允许工位手录</option>
                </select>
            </label>
            {value && (
                <>
                    <label className="block">
                        最少独立合格报告份数
                        <input
                            type="number"
                            min={1}
                            max={20}
                            required
                            className={input}
                            value={value.min_reports ?? 1}
                            onChange={(event) => update('min_reports', event.target.value)}
                        />
                    </label>
                    {measurements.map((item, index) => (
                        <div key={index} className="grid grid-cols-2 gap-2 md:grid-cols-5">
                            {[
                                ['id', '测项标识'],
                                ['unit', '单位'],
                                ['min', '下限'],
                                ['max', '上限'],
                            ].map(([key, label]) => (
                                <label key={key}>
                                    {label}
                                    <input
                                        className={input}
                                        value={item[key] ?? ''}
                                        required={key === 'id'}
                                        maxLength={key === 'unit' ? 30 : 100}
                                        type={['min', 'max'].includes(key) ? 'number' : 'text'}
                                        step="any"
                                        onChange={(event) => updateItem(index, key, event.target.value || null)}
                                    />
                                </label>
                            ))}
                            <button
                                type="button"
                                onClick={() => update('measurements', measurements.filter((_, i) => i !== index))}
                            >
                                删除测项
                            </button>
                        </div>
                    ))}
                    {measurements.length < 50 && (
                        <button
                            type="button"
                            onClick={() => update('measurements', [...measurements, { id: '', unit: null, min: null, max: null }])}
                        >
                            添加测项
                        </button>
                    )}
                </>
            )}
        </fieldset>
    );
}
