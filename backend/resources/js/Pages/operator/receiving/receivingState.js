const states = {
    unmatched: '暂收 · 待采购核对采购行',
    electronic_mismatch: '送货明细不符 · 待采购核对',
    purchase_unavailable: '采购行不可收或超出采购余额 · 待采购核对',
    short: '短少 · 待采购核对实到数量',
    over: '超出本行应到量 · 待采购核对',
    no_arrival: '采购已核对 · 实到为零',
    certificate_pending: '待质量核验证件',
    standard_pending: '待质量核对收货标准或检验方案',
    inspection_pending: '待来料检验',
    release_pending: '待质量签放',
    approvals_pending: '隔离 · 待工艺和采购会签',
    quality_decision_pending: '待质量处置',
    ready_to_put_away: '待仓库扫码上架',
    put_away: 'MES 已上架',
    quarantine: '已隔离 · 待质量核对',
    reject: '质量已拒收',
    return_to_supplier: '质量已批准退供应商',
    scrap: '质量已判定报废',
};

export function receivingStateLabel(state) {
    return states[state] ?? states.quality_decision_pending;
}
