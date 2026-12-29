const entities = {
    execution_route_version: '工艺路线版本', execution_craft: '特殊技能',
    AdDirectoryConfig: '集团 AD 配置', AdSyncRun: '集团 AD 同步任务',
    AdditionalCost: '附加成本', AllocationLotPick: '批次拣料', ApiKey: '接口密钥', Attachment: '附件', AuditLog: '审计日志',
    Batch: '生产批次', BatchStep: '批次工序', BatchStepChecklistCompletion: '批次工序检查记录', BatchStepDocument: '批次工序文档',
    BatchStepLotConsumption: '工序批次消耗', BatchStepOutputValue: '工序产出值', BatchStepTimeEntry: '工序工时记录', BomItem: '物料清单明细',
    ChangeoverRule: '换线规则', Company: '公司', CostSource: '成本来源', CsvImport: '表格导入', CsvImportMapping: '表格导入映射',
    CustomFieldDefinition: '自定义字段', Customer: '客户', DashboardWidget: '看板组件', DowntimeReason: '停机原因',
    EmployeeActivity: '员工活动', EmployeeActivityCustomType: '员工活动类型', EngineeringDocument: '工程文档', EventLog: '事件日志',
    ExecutionBadPartCase: '不良件记录', ExecutionBadPartEvidence: '不良件凭证', ExecutionDefectCode: '缺陷代码', ExecutionErpSyncRun: 'ERP 同步任务',
    ExecutionMaterialVoucher: '领料凭证', ExecutionMaterialVoucherLine: '领料凭证明细', ExecutionShiftStaffing: '班组出勤',
    ExecutionStationException: '工位异常', ExecutionUnitShortage: '整机缺料', Inspection: '来料检验', InspectionPlan: '检验计划',
    InspectionResult: '检验结果', IntegrationConfig: '集成配置', Issue: '生产问题', IssueAction: '问题措施', IssueType: '问题类型',
    LabelTemplate: '标签模板', Line: '产线', LineStatus: '产线状态', LineUser: '产线人员', LineViewColumn: '产线视图列',
    LinesideBalance: '线边仓结存', LinesideMovement: '线边仓流水', LinesideStocktake: '线边仓盘点单', LinesideStocktakeLine: '线边仓盘点明细',
    LinesideWarehouse: '线边仓', LotSequence: '发号规则', MachineConnection: '设备连接', MachineCounter: '设备计数器',
    MachineCounterReading: '计数器读数', MachineEvent: '设备事件', MachineMessage: '设备报文', MachineTag: '设备点位', MachineTopic: '设备主题',
    MaintenanceEvent: '维护事件', MaintenanceSchedule: '维护计划', Material: '物料', MaterialAllocation: '物料分配', MaterialLot: '物料批次',
    MaterialReclassification: '物料重分类', MaterialSource: '物料来源', MaterialSublot: '物料子批次', MaterialType: '物料类型',
    ModbusConnection: 'Modbus 连接', MqttConnection: 'MQTT 连接', OeeRecord: '设备综合效率记录', OpcuaConnection: 'OPC UA 连接',
    OpeningStockCount: '期初盘点', PackagingChecklist: '包装检查表', PackagingScanLog: '包装扫码记录', Pallet: '托盘', PalletMovement: '托盘流转',
    PlanningInsightAcknowledgement: '计划提醒确认', PriorityRule: '优先级规则', ProcessConfirmation: '工艺确认', ProcessSegment: '工艺段',
    ProcessTemplate: '工艺模板', ProcessTemplatePhoto: '工艺模板图片', ProductRevision: '产品版本', ProductType: '产品', ProductionDowntime: '生产停机',
    PurchaseDeliveryLine: '采购送货明细', PurchaseIntakeStandard: '来料标准', PurchaseOrderLine: '采购订单明细', PurchaseReceipt: '采购收货',
    QualityCheck: '质量检查', QualityCheckSample: '质检样本', QualityCheckTemplate: '质检模板', QualityControlTask: '质控任务',
    QualityControlTrigger: '质控触发器', ReceivingLocation: '收货库位', RegistrationLog: '注册日志', RequestLog: '请求日志', ReworkOperation: '返工工序',
    ScheduleChangeLog: '排程变更日志', ScheduleSimulation: '排程模拟', ScheduledOperation: '已排工序', ScrapEntry: '报废记录', ScrapReason: '报废原因',
    SerialUnit: '整机', SerialUnitComponent: '整机部件', Shift: '班次', ShiftHandover: '交接班记录', Shipment: '发运单', ShipmentItem: '发运明细',
    ShipmentScan: '发运扫描记录', StationBadge: '工牌', StationTerminal: '工位终端', StockDocument: '库存单据', StockDocumentLine: '库存单据明细',
    StockMovement: '库存流水', Subassembly: '子装配件', SystemUpdate: '系统更新', TemplateStep: '工艺步骤', TemplateStepChecklistItem: '工艺步骤检查项',
    TemplateStepMedia: '工艺步骤媒体', TemplateStepOutput: '工艺步骤产出', Tenant: '组织', Tool: '工装工具', TopicMapping: '主题映射',
    UnitAlias: '计量单位别名', UnitCarton: '整机包装箱', UnitStepHistory: '整机工序履历', User: '用户账号', ViewTemplate: '视图模板', Warehouse: '仓库',
    WarehouseStock: '仓库库存', Webhook: '事件回调', WebhookDelivery: '回调投递', WorkOrder: '生产工单', WorkOrderChangeRequest: '工单变更申请',
    WorkOrderEan: '工单条码', WorkOrderErpJob: '工单同步任务', WorkOrderOutputEntry: '工单产出记录', WorkOrderPlacement: '工单排位',
    WorkOrderShiftEntry: '工单班次记录', WorkOrderSnapshot: '工单快照', WorkOrderStaffingSnapshot: '工单配员快照', WorkOrderStop: '工单暂停',
    Worker: '车间工人', Workstation: '工位', WorkstationDevice: '工位设备', WorkstationState: '工位状态', WorkstationType: '工位类型',
};

const actions = {
    ad_role_rules_applied: '按集团 AD 规则重算权限', ad_config_updated: '更新集团 AD 配置', ad_directory_synced: '同步集团 AD 目录', ad_user_updated: '更新集团 AD 人员权限',
    created: '新增', updated: '修改', deleted: '删除', restored: '恢复', force_deleted: '永久删除', login: '登录', logout: '退出登录',
    login_failed: '登录失败', terminal_bound: '绑定工位终端', terminal_replaced: '替换工位终端', terminal_unbound: '解绑工位终端',
    badge_assigned: '发放工牌', badge_replaced: '换发工牌', badge_revoked: '吊销工牌', badge_enter: '刷卡上岗', badge_leave: '刷卡离岗',
    badge_transfer: '刷卡转岗', badge_handover: '刷卡交接', badge_expired: '工牌会话到期', badge_invalidated: '工牌会话失效',
    auto_paused_idle: '空闲自动暂停', webhook_network_allowlist_updated: '更新回调网络白名单',
    'work_order.erp_binding_updated': '更新工单 ERP 绑定', 'process_template.erp_imported': '从 ERP 导入工艺模板',
    'material.tracking_type_changed': '物料追溯方式变更', 'stock_document.manual_reconcile': '库存人工对账',
    bad_part_evidence_added: '添加不良件凭证', bad_part_evidence_deleted: '删除不良件凭证', change_requested: '申请变更',
    quantity_corrected: '修正数量', reschedule: '重新排程', start: '开始', complete: '完成', skipped: '跳过', undo: '撤销',
    backup_create_data: '备份数据', backup_create_full: '完整备份', backup_delete: '删除备份', backup_restore: '恢复备份',
    backup_upload: '上传备份', system_reset: '重置系统', store: '创建', update: '更新',
};

const fields = {
    scopes: '编辑范围', fields: '路线字段', steps: '工序明细', step_order: '工序顺序',
    auth_source: '认证来源', employee_no: '工号', ad_account: '域账号', ad_dept_path: '部门路径', ad_disabled: '域账号已停用',
    is_enabled: '启用集团 AD', use_starttls: '启用 StartTLS', require_employee_id: '仅同步有工号员工', auto_sync_enabled: '自动同步',
    sync_cron: '同步周期', default_role_name: '默认系统角色', default_workbench_login_enabled: '新员工允许登录',
    default_workbench_permissions: '默认工作台权限', default_line_assignment: '默认产线分配方式', default_line_ids: '默认产线',
    role_mapping_rules: '角色映射规则', ad_rights_customized: '手动调整权限', ad_matched_rule: '命中规则',
    workbench_permissions: '工作台权限', include_customized: '包含手动调整人员', applied_count: '已分配人数',
    skipped_customized_count: '跳过手动调整人数', skipped_admin_count: '跳过管理员人数',
    login_access_policy: '登录准入范围', allowed_dept_prefixes: '部门白名单',
    ad_login_override: '个人登录例外', ad_login_override_reason: '例外原因',
    link_existing_by_employee_no: '按工号关联已有账号', synced_count: '同步人数', created_count: '新增人数',
    updated_count: '更新人数', linked_count: '关联人数', disabled_count: '停用人数', reenabled_count: '复职人数',
    skipped_non_employee_count: '跳过非员工数', conflict_count: '冲突数',
    name: '名称', username: '登录账号', status: '状态', state: '状态', account_type: '账号类型', workstation_id: '工位编号', line_id: '产线编号',
    worker_id: '工人编号', user_id: '用户编号', force_password_change: '首次登录修改密码', workbench_login_enabled: '允许工作台登录',
    is_active: '已启用', is_default: '默认', planned_qty: '计划数量', produced_qty: '产出数量', planned_headcount: '应到人数',
    actual_headcount: '实到人数', crew_multiplier: '工时系数', target_output: '计划产量', size: '尺寸', barcode_format: '条码格式',
    purpose: '用途', pattern: '编码格式', prefix: '前缀', suffix: '后缀', pad_size: '补齐位数', next_number: '下一号码',
    reset_period: '重置周期', product_type_id: '产品编号', code: '编码', description: '说明', notes: '备注', shift_name: '班次',
    terminal_id: '终端编号', active_user_id: '在岗人员编号', bound_at: '绑定时间', expires_at: '到期时间', order_no: '工单号',
    serial_no: '序列号', role_ids: '角色', line_ids: '所属产线', email: '邮箱', created_at: '创建时间', updated_at: '更新时间',
};

const statuses = {
    available: '可用', maintenance: '维护中', in_progress: '进行中', completed: '已完成', pending: '待处理',
    released: '已下达', draft: '草稿', cancelled: '已取消', active: '启用', inactive: '停用', open: '未关闭', closed: '已关闭',
    accepted: '已接收', done: '已完成', blocked: '已阻塞', running: '运行中', paused: '已暂停', stopped: '已停止',
    approved: '已批准', rejected: '已驳回', failed: '失败', succeeded: '成功', enabled: '已启用', disabled: '已停用',
    none: '不自动分配', all_lines: '全部产线', selected_lines: '指定产线',
    dept_whitelist: '按部门白名单', all_ad_users: '全部在职 AD 员工',
};

const label = (map, key, fallback) => Object.hasOwn(map, key) ? map[key] : fallback;
export const entityLabel = (type) => type ? label(entities, type.split('\\').pop(), '其他业务对象') : '系统';
export const actionLabel = (key) => label(actions, key, /^[\p{Script=Han} ]+$/u.test(key) ? key : '其他操作');
export const fieldLabel = (key) => label(fields, key, '其他字段');
export function auditValue(value) {
    if (typeof value === 'boolean') return value ? '是' : '否';
    if (typeof value === 'string' && Object.hasOwn(statuses, value.toLowerCase())) return statuses[value.toLowerCase()];
    return String(value ?? '—').replace(/App\\Models\\[\w\\]+/g, entityLabel);
}
