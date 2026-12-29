const ERROR_MESSAGE_MAP = {
    // WarehouseRequestMiddleware
    'Authentication is required.': '请先登录后再操作。',
    'Refresh the CSRF token and try again.': '页面会话已过期，请刷新后重试。',
    'This account cannot access planning or warehouse operations.': '当前账号无权访问计划或仓储功能。',
    'You do not have permission for this operation.': '您没有执行此操作的权限。',
    'The requested resource was not found.': '未找到请求的记录或资源。',
    'The resource is in a conflicting state.': '当前数据状态已变更或存在冲突，请刷新后重试。',
    'The submitted data is invalid.': '提交的数据格式或内容有误，请核对后重试。',
    'The request could not be completed.': '请求处理失败，请稍后重试。',

    // EngineeringEndpoint
    'Authentication required.': '请先登录后再操作。',
    'Change your password before continuing.': '请先修改初始密码后再继续操作。',
    'Permission denied.': '您没有执行此操作的权限。',
    'The session token expired. Refresh it and retry.': '页面会话已过期，请刷新后重试。',
    'Resource not found.': '未找到请求的记录或资源。',
    'A resource with that identifier already exists.': '该编号或标识已存在，请核对后重试。',

    // ExecutionCsrf / ExecutionJson / Laravel defaults
    'Your session has expired. Refresh the CSRF token.': '页面会话已过期，请刷新后重试。',
    'You are not authorized to perform this action.': '您没有执行此操作的权限。',
    'This identifier is already assigned.': '该标识已被占用，请核对后重试。',
    'The server could not complete the request.': '服务器暂时无法完成该请求，请稍后重试。',
    'The request failed.': '请求处理失败，请稍后重试。',
    'This action is unauthorized.': '您没有执行此操作的权限。',
    'Unauthenticated.': '请先登录后再操作。',
    'The given data was invalid.': '提交的数据格式或内容有误，请核对后重试。',
    'CSRF token mismatch.': '页面会话已过期，请刷新后重试。',
    'Too Many Attempts.': '操作过于频繁，请稍后再试。',

    // ExecutionReceipt
    'Enter a valid command UUID.': '请求幂等标识格式无效，请刷新页面后重试。',
    'This command UUID was used for different input.': '该操作请求编号已被用于其他提交内容，请刷新后重试。',

    // Older terminal and inspection endpoints
    'Enter a valid measurement identifier and value.': '请输入有效的测试项标识与实测值。',
    'Enter a valid measurement value.': '请输入有效的测试实测值。',
    'Enter exactly one inspection result.': '每次请仅提交一项检验结果。',
    'The test task does not match the current station focus.': '当前测试任务与工位焦点整机不一致，请刷新后重试。',
    'This carton code is already assigned.': '该箱号已被占用，请更换箱号或扫描已有纸箱。',
    'Submit every configured measurement once.': '请逐项提交全部已配置的测试项，且每项仅提交一次。',

    // Shipment loading, packing lists and staffing
    'Shipment :no is already :status and can no longer be replaced.': '发运单 :no 当前为「:status」，无法替换。',
    ':identifier is already loaded. Undo the scan before removing it from the list.': ':identifier 已装车。请先撤销扫码，再从清单移除。',
    ':identifier is not loaded.': ':identifier 尚未装车。',
    ':identifier taken off the load.': ':identifier 已从装车记录移除。',
    'Nothing has been loaded yet.': '尚未装车任何项目。',
    'This load is short (:count missing). Only a supervisor can confirm it.': '本次装车少装 :count 件，须由主管确认。',
    'Give a reason for shipping a short load.': '请填写短装发运原因。',
    'The load cannot be confirmed: :reasons Undo these units first.': '无法确认装车：:reasons。请先撤销这些项目的装车记录。',
    ':code is on the list but no such pallet or carton exists in OpenMES.': '清单中列有 :code，但 OpenMES 中找不到对应托盘或纸箱。',
    ':code is not a known pallet or carton.': '未识别到托盘或箱 :code。',
    ':code is already loaded.': ':code 已装车。',
    'Carton :code is on pallet :pallet, already loaded. Not counted again.': '箱 :code 随托盘 :pallet 已装车，本次无需重复计数。',
    ':code loaded.': ':code 已装车。',
    'Carton :code is on pallet :pallet. Scan the pallet label instead.': '箱 :code 在托盘 :pallet 上，请扫描托盘标签。',
    ':code is not on this shipment.': ':code 不在本发运单上。',
    'Pallet :code is still open. Close it before loading.': '托盘 :code 尚未封托，请先封托再装车。',
    'Pallet :code has already been shipped.': '托盘 :code 已发运。',
    'Pallet :code failed quality control.': '托盘 :code 质检不合格。',
    'Pallet :code is not released by quality yet.': '托盘 :code 尚未获得质量放行。',
    'Pallet :code carries :count held unit(s).': '托盘 :code 有 :count 台处于冻结状态。',
    'Pallet :code contains :count scrapped unit(s).': '托盘 :code 包含 :count 台已报废整机，禁止装车发运。',
    'Pallet :code contains shipped units.': '托盘 :code 包含已发运整机，禁止重复装车。',
    'Carton :carton from pallet :code is already loaded on its own. Undo it before loading the whole pallet.': '托盘 :code 中的箱 :carton 已单独装车。请先撤销该箱装车，再扫描整托。',
    'Carton :code is still open. Close it before loading.': '箱 :code 尚未封箱，请先封箱再装车。',
    'Carton :code has already been shipped.': '箱 :code 已发运。',
    'Carton :code is on pallet :pallet, which failed quality control.': '箱 :code 在质检不合格的托盘 :pallet 上。',
    'Carton :code is on pallet :pallet, which is not released by quality yet.': '箱 :code 位于尚未获质量放行的托盘 :pallet 上。',
    'Carton :code contains :count scrapped unit(s).': '箱 :code 包含 :count 台已报废整机，禁止装车发运。',
    'Carton :code holds :count held unit(s).': '箱 :code 内有 :count 台处于冻结状态。',
    ':code is already loaded on shipment :shipment.': ':code 已在发运单 :shipment 中装车。',
    'Shipment :no is :status; it can no longer be changed.': '发运单 :no 当前为「:status」，无法继续修改。',
    ':code taken off the load.': ':code 已从装车记录移除。',
    'The correction was already rejected.': '该更正申请已被驳回。',
    'Provide a single list of staffing rows.': '请将所有人员配置明细合并为一个列表提交。',
    'This idempotency key was used for different input.': '该幂等标识已用于其他提交内容，请刷新后重试。',
    'The confirmed packing-list snapshot failed its integrity check.': '已确认的装箱单快照未通过完整性校验。',
    'The packing-list PDF failed its integrity check.': '装箱单 PDF 未通过完整性校验。',
    'The confirmed shipment does not include the unit’s container.': '已确认的发运单不包含该整机所在的容器。',

    // MaterialVoucherService
    'Provide materials and a valid priority.': '请提供有效的物料明细及优先级。',
    'Select a released work order that can receive material.': '请选择已下达且允许领料的工单。',
    'Select one matching material, revision and step from the locked BOM.': '请从工单锁定 BOM 中选择唯一匹配的物料、版本及工序。',
    'Provide a valid dispatch reference.': '请提供有效的发料凭据号。',
    'The tagged dispatch reference exceeds 100 characters.': '发料凭据过长（超过 100 字符），请缩短凭据前缀。',
    'This voucher is closed for issue.': '该发料单已关闭或取消，无法继续发料。',
    'Scan a lot from the warehouse assigned to this voucher.': '请扫描该发料单指定仓库的批次。',
    'The scanned material and revision do not match the voucher line.': '物料或版本与发料单行不符。',
    'The issue quantity exceeds the outstanding voucher line quantity.': '发料数量超过该行待发数量。',
    'Select a transfer issued for this voucher line.': '请选择本发料单行对应的发料记录。',
    'This voucher is closed for receipt.': '该发料单已关闭或取消，无法签收。',
    'Provide a valid ERP number and sync status.': '请提供有效的 ERP 单号及同步状态。',
    'A cancelled voucher cannot be stamped.': '已取消的发料单不能登记 ERP 单号。',
    'A cancelled voucher cannot be closed.': '已取消的发料单不能执行关闭操作。',
    'Enter a cancellation reason.': '请填写取消原因。',
    'Material has already been issued for this voucher.': '该发料单已有发料记录，无法直接取消。',
    'Enter a valid quantity with up to four decimal places.': '请输入有效数量，最多保留四位小数。',

    // Engineering & BOM & Route & Line/Workstation endpoints
    'The BOM import file could not be read.': '无法读取 BOM 导入文件，请检查文件格式。',
    'The BOM import must have between 1 and 1000 rows.': 'BOM 导入明细须在 1 至 1000 行之间。',
    'Include quantity_per_unit and at least one component code column.': '导入表须包含单台用量（quantity_per_unit）及至少一列子件编码。',
    'This key has already committed a different import.': '该请求标识已提交过其他导入任务，请刷新后重试。',
    'The import is already being committed. Retry with the same key.': '导入任务正在提交处理中，请稍后重试。',
    'The BOM preview expired or its inputs changed. Preview the file again.': 'BOM 预览已过期或文件已变更，请重新预览后再导入。',
    'This line has work orders or template steps. Deactivate it to preserve its history.': '该产线已关联工单或工艺步骤，无法删除，请改为停用。',
    'Capacity cannot be below the current workstation occupancy.': '工位并行容量不能低于当前在制占用数量。',
    'This workstation has template steps or active work. Deactivate it to preserve its history.': '该工位已关联工艺步骤或在制作业，无法删除，请改为停用。',
    'Use a new product code or select an existing active product for reuse.': '请使用新的产品编码，或选择已启用的产品进行复用。',
    'The product already has this revision code.': '该产品已存在相同的版本编码。',
    'Activate the product before creating a revision.': '请先启用该产品，再创建产品版本。',
    'Only draft revisions can be edited, and association requires an unassigned draft.': '仅草稿状态的版本可编辑，关联模板须选择未绑定的草稿。',
    'The effective end date must be on or after the start date.': '生效结束日期不能早于开始日期。',
    'Only draft revisions can be released.': '仅草稿状态的版本可以发布。',
    'An active product and a matching active process template are required.': '需要已启用的产品及匹配的已启用工艺模板。',
    'Only released revisions can be made obsolete.': '仅已发布的版本可以设为作废。',
    'Discard or publish the current route draft before obsoleting the revision.': '作废该版本前，请先发布或放弃当前工艺路线草稿。',
    'Activate the product before creating a template.': '请先启用该产品，再创建工艺模板。',
    'Use a template version greater than the existing versions.': '新模板版本号必须大于现有版本号。',
    'A template version number cannot be changed.': '模板版本号创建后不可修改。',
    'Select an active process template for this product.': '请为该产品选择一个已启用的工艺模板。',
    'Release the product revision with an active process template before creating a route draft.': '请先为已发布的产品版本关联已启用工艺模板，再创建工艺路线草稿。',
    'This revision already has a route draft.': '该产品版本已存在工艺路线草稿。',
    'This request ID already has a save receipt.': '该保存请求已处理完成，请勿重复提交。',
    'An independent quality reviewer must approve the route.': '须由独立质量人员审核签核工艺路线。',
    'The reviewed route has changed. Inspect the current draft before approving.': '工艺路线草稿已发生变更，请重新核对后再签核。',
    'Only released product revisions can change a route draft.': '仅已发布的产品版本允许修改工艺路线草稿。',
    'The route draft has changed. Refresh the draft before retrying.': '工艺路线草稿版本已更新，请刷新后重试。',
    'An active product and process template are required.': '需要已启用的产品和工艺模板。',
    'Select a valid standard action version for each action.': '请为每个工步动作选择有效的标准动作版本。',

    // Wallboard, Inventory, Planning, Receiving, Execution & Quality endpoints
    'Upload a valid staffing JSON object.': '请提供有效的出勤配置 JSON 内容。',
    'The shift is unavailable for this line and date.': '该产线在所选日期没有此班次安排。',
    'The selected shift name is ambiguous for this line and date.': '所选班次名称在该产线及日期下存在重名，请明确指定。',
    'The selected line is invalid.': '所选产线无效。',
    'The selected shift is invalid.': '所选班次无效。',
    'The resolved line changed. Preview the import again.': '目标产线已变更，请重新预览校验后再导入。',
    'Quarantine bins require a warehouse that holds materials.': '隔离库位须归属于存放物料的仓库。',
    'This bin code is already in use.': '该库位编码已被使用。',
    'Only posted stock documents can be reconciled.': '仅已过账的库存单据允许对账登记。',
    'The stock document already has an independent ERP reference.': '该库存单据已存在独立的 ERP 同步单号。',
    'A manual reconciliation reference is already recorded.': '该单据已登记过人工对账单号。',
    'The return reference belongs to a different return.': '该退料凭据已关联其他退料记录，请刷新后重试。',
    'The opening stock preview has expired or is invalid.': '期初盘点预览已过期或无效，请重新预览。',
    'The material or bin changed. Preview the count again.': '物料或库位信息已变更，请重新预览后再提交。',
    'The plan reference belongs to another work order plan.': '该计划凭据已用于其他工单计划，请刷新后重试。',
    'The plan reference has a different planned start time.': '该计划凭据对应的计划开始时间不一致，请刷新后重试。',
    'The request key belongs to another plan adjustment.': '该请求标识已用于其他计划调整，请刷新后重试。',
    'Select the supplier for this delivery barcode.': '请为该送货条码选择对应的供应商。',
    'Select a unit before selecting a step.': '请先选择整机，再选择工序。',
    'The report does not identify the selected task.': '测试报告与当前选定测试任务不匹配。',
    'Enter the value required by this inspection criterion.': '请填写该检验项要求的值。',
    'A published plan must have a required criterion.': '发布检验方案前至少需包含一项必检项目。',
    'Select the unit at this station.': '请先选择本工位正在作业的整机。',
    'The selected container does not match the unit.': '所选容器与当前整机不匹配。',
    'This operation does not bind a final serial number.': '当前工序不执行最终序列号绑定。',
    'Enter the final serial number.': '请输入最终序列号。',
    'A different final serial number is already bound to this unit.': '该整机已绑定其他最终序列号。',
    'This operation has no prepared final serial number.': '当前工序没有待绑定的预留最终序列号。',
    'A stock preassembly code cannot be reserved as a final serial number.': '库存储备预装件编码不能预留为整机最终序列号。',
    'The final serial number is already reserved or assigned.': '该最终序列号已被预留或占用。',
    'Inspection item IDs must be unique within a sheet.': '同一检验表内的检验项编码不能重复。',
    'Only enum inspection items can define options.': '仅枚举类型检验项可以配置选项。',
    'The inspection photo could not be stored.': '检验照片保存失败，请稍后重试。',
    'The photo upload link has expired or been revoked.': '照片上传链接已过期或已撤销。',
};

// Older scan logs contain interpolated English labels. Only compile our own templates.
const shipmentMessages = Object.entries(ERROR_MESSAGE_MAP)
    .filter(([key]) => /:[a-z]+/.test(key))
    .map(([key, translation]) => {
        const names = [];
        const pattern = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/:[a-z]+/g, (name) => {
            names.push(name);
            return name === ':reasons' ? '(.+)' : '(\\S+)';
        });
        return [new RegExp(`^${pattern}$`), (match) => translation.replace(/:[a-z]+/g, (name) => {
            const value = match[names.indexOf(name) + 1];
            return name === ':reasons' ? translateSingleMessage(value) : value;
        })];
    });

const PATTERN_TRANSLATORS = [
    ...shipmentMessages,
    [
        /^The import contains an unsupported or duplicated column:\s*(.+)$/,
        (match) => `导入文件包含不支持或重复的列：${match[1]}`,
    ],
];

function translateSingleMessage(trimmed) {
    if (Object.hasOwn(ERROR_MESSAGE_MAP, trimmed)) return ERROR_MESSAGE_MAP[trimmed];
    for (const [pattern, formatter] of PATTERN_TRANSLATORS) {
        const match = trimmed.match(pattern);
        if (match) return formatter(match);
    }
    return trimmed;
}

export function translateErrorMessage(message) {
    if (typeof message !== 'string') return message;
    const trimmed = message.trim();
    if (!trimmed) return message;

    const moreMatch = trimmed.match(/^(.*)\s+\(and (\d+) more errors?\)$/);
    if (moreMatch) {
        const base = translateSingleMessage(moreMatch[1].trim());
        return `${base}（另有 ${moreMatch[2]} 项校验错误）`;
    }

    const translated = translateSingleMessage(trimmed);
    return translated === trimmed ? message : translated;
}

function localizeErrorMap(errors) {
    if (!errors || typeof errors !== 'object' || Array.isArray(errors)) return errors;
    const localized = {};
    for (const [field, value] of Object.entries(errors)) {
        if (Array.isArray(value)) {
            localized[field] = value.map((item) => translateErrorMessage(item));
        } else if (typeof value === 'string') {
            localized[field] = translateErrorMessage(value);
        } else {
            localized[field] = value;
        }
    }
    return localized;
}

export function localizeApiErrorData(data) {
    if (!data || typeof data !== 'object' || Array.isArray(data)) return data;
    const result = { ...data };
    if (typeof result.message === 'string') {
        result.message = translateErrorMessage(result.message);
    }
    if (result.errors && typeof result.errors === 'object' && !Array.isArray(result.errors)) {
        result.errors = localizeErrorMap(result.errors);
    }
    if (result.error && typeof result.error === 'object' && !Array.isArray(result.error)) {
        const nested = { ...result.error };
        if (typeof nested.message === 'string') {
            nested.message = translateErrorMessage(nested.message);
        }
        if (nested.errors && typeof nested.errors === 'object' && !Array.isArray(nested.errors)) {
            nested.errors = localizeErrorMap(nested.errors);
        }
        result.error = nested;
    }
    return result;
}
