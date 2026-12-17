export const trackingLabels = { serial: '序列号 (SN)', batch: '批次追溯', none: '无需追溯' };
export const trackingOptions = Object.entries(trackingLabels).map(([value, label]) => ({ value, label }));
