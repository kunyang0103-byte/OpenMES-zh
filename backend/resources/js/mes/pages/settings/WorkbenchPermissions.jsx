import React from 'react';
import { CheckOptions } from './CapabilitiesSettings.jsx';

const roleNames = {
    Admin: '系统管理员', Supervisor: '产线主管', Operator: '现场操作员',
    'After Sales': '售后追溯', Tester: '测试员', 'Warehouse Manager': '仓库主管',
};

export function roleLabel(role) {
    return roleNames[role.name] ?? (/\p{Script=Han}/u.test(role.name) ? role.name : `自定义角色 #${role.id}`);
}

const groups = [
    ['工艺与主数据', [['execution.engineer', '工艺路线与工程审批']]],
    ['工艺步骤协同', [
        ['execution.route.edit_quality', '质量维护（检验项、拍照、抽检频次、NG 流向）'],
        ['execution.route.edit_ehs', '安环维护（PPE、安全注意事项）'],
        ['execution.route.edit_tools', '班长维护（工装工具清单）'],
    ]],
    ['计划与工单', [['create work orders', '创建工单'], ['edit work orders', '编辑工单'], ['view work orders', '查看工单']]],
    ['仓库与物料', [
        ['receiving.receive', '收货登记'], ['receiving.close', '收货结单'], ['tab:warehouse', '仓库工作台'],
        ['warehouse.issue', '物料发放'], ['warehouse.inventory', '库存管理'],
    ]],
    ['质量与检验', [
        ['execution.quality', '过程质量审批'], ['inspections.perform', '执行检验'],
        ['inspections.disposition', '检验处置'], ['execution.fqc', '成品终检放行'],
    ]],
    ['生产监督与发运', [['execution.supervise', '生产监督'], ['execution.ship', '成品发运'], ['execution.device', '设备测试']]],
    ['现场刷卡兼职', [['execution.operate', '工位作业'], ['execution.material_sign', '产线物料签收']]],
];

const presets = [
    ['工艺工程师', 'Operator', ['execution.engineer', 'view work orders']],
    ['工艺协同 · 质量', 'Operator', ['execution.route.edit_quality']],
    ['工艺协同 · 安环', 'Operator', ['execution.route.edit_ehs']],
    ['工艺协同 · 班长', 'Operator', ['execution.route.edit_tools']],
    ['PMC 计划员', 'Operator', ['create work orders', 'edit work orders', 'view work orders']],
    ['仓库 / 收货员', 'Operator', ['receiving.receive', 'receiving.close', 'tab:warehouse', 'warehouse.issue', 'warehouse.inventory']],
    ['过程质量 / IQC', 'Operator', ['execution.quality', 'inspections.perform', 'inspections.disposition']],
    ['终检放行（FQC）', 'Operator', ['execution.fqc']],
    ['生产主管', 'Supervisor', ['execution.supervise']],
    ['发运员', 'Operator', ['execution.ship', 'warehouse.inventory']],
    ['售后追溯', 'After Sales', []],
    ['系统管理员', 'Admin', []],
];

export default function WorkbenchPermissions({ roles, roleIds, setRoleIds, permissions, setPermissions }) {
    const afterSalesId = roles.find((role) => role.name === 'After Sales')?.id;
    const afterSales = roleIds.includes(afterSalesId);

    function changeRoles(next) {
        if (!afterSales && next.includes(afterSalesId)) {
            setRoleIds([afterSalesId]);
            setPermissions([]);
        } else {
            setRoleIds(next.filter((id) => id !== afterSalesId));
        }
    }

    return <div className="grid gap-3">
        <fieldset><legend className="mb-2 font-semibold">工作台岗位预设</legend>
            <div className="mes-check-grid">{presets.map(([name, role, grants]) => {
                const id = roles.find((item) => item.name === role)?.id;
                const active = roleIds.length === 1 && roleIds[0] === id
                    && permissions.length === grants.length && grants.every((grant) => permissions.includes(grant));
                return <button type="button" className="mes-check-pill" key={name} aria-pressed={active} disabled={id == null}
                    onClick={() => { setRoleIds([id]); setPermissions(grants); }}>{name}</button>;
            })}</div>
        </fieldset>
        <CheckOptions title="系统角色" options={roles.map((role) => [role.id, roleLabel(role)])} selected={roleIds} onChange={changeRoles} />
        {afterSales ? <p className="mes-muted">售后追溯账号仅可查看售后追溯资料。</p>
            : <section aria-label="工作台模块权限" className="grid gap-2">
                {groups.map(([title, options]) => <CheckOptions key={title} title={title} options={options} selected={permissions} onChange={setPermissions} />)}
            </section>}
    </div>;
}
