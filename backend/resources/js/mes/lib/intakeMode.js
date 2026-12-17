const labels = { ordinary: '免检', quality: '必检（IQC）' };
export const intakeModeLabel = (mode) => labels[mode] ?? '按检验计划';
export const intakeModeOptions = [
    { value: '', label: intakeModeLabel(null) },
    ...Object.entries(labels).map(([value, label]) => ({ value, label })),
];
