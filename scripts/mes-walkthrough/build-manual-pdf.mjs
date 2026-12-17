#!/usr/bin/env node
// Build from the matching audit and screenshots in OUT_DIR. No MES login or live server required.
import { chromium } from '@playwright/test';
import { mkdir, readFile, unlink, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';

const out = resolve(process.env.OUT_DIR || '/tmp/mes-walkthrough-out');
const destination = resolve(process.env.PDF_OUT || join(out, 'OpenMES-v2-全功能操作说明书.pdf'));
const fonts = '"Noto Sans CJK SC", "PingFang SC", "Microsoft YaHei", sans-serif';
const name = 'OpenMES v2 全功能操作说明书';
const number = value => String(value).padStart(2, '0');
const date = time => new Intl.DateTimeFormat('zh-CN', {
    timeZone: 'Asia/Shanghai', dateStyle: 'long', timeStyle: 'short', hourCycle: 'h23',
}).format(new Date(time));
const escape = value => String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');

const roles = [
    ['示范厂管理员', 'settings', '维护岗位、终端、接入与审计', '01 / 19 / 20'],
    ['工艺工程师', 'engineering/products', '维护产品、物料、工艺、工位和工装', '03 – 07'],
    ['生产计划员', 'planning', '按销售行下达、排程并跟踪工单', '08 / 12'],
    ['仓库收发员', 'warehouse/receiving', '核对收货、上架、发料与退料', '09 – 11'],
    ['仓库主管', 'shipping', '核对库存、组织装车与发运过账', '11 / 17'],
    ['装配一岗', 'orders', '签收、装配、登记检验与自检签认', '12 – 15'],
    ['装配二岗', 'terminal', '独立互检、换人接班与离岗', '12 / 15'],
    ['过程质量员', 'quality', '来料判定、过程复核、冻结与处置', '09 / 13 / 16'],
    ['终检专岗', 'quality?tab=fqc', '从终检入口核对候选整机与清单', '16'],
    ['终检放行员', 'quality?tab=fqc', '核对证据、签署放行或打回返工', '16'],
    ['发运员', 'shipping', '选择销售行、回扫容器、核对出库单', '17'],
    ['一班主管', 'settings', '核实班次与原始工时，发起补正', '19 / 20'],
    ['二班主管', 'settings', '独立核对他人申请并通过或驳回', '20'],
    ['售后服务员', 'trace?view=after-sales', '调取出厂档案和测试原件', '18'],
    ['新入职员工', 'login', '首次更改密码后进入授权页面', '01'],
    ['专岗操作员', 'orders', '按授权产线认领工序、执行和完工', '12'],
];

// Each illustration is tied to one known state, never a positional sample of a run.
// Additional candidates at the end may replace absent or failed steps.
const chapters = [
    {
        title: '登录与导航壳层', role: '全体工作台用户', path: 'login',
        steps: [
            '打开登录页，输入用户名和密码，点击登录。使用工位个人识别码时先切换到“PIN 登录”，按页面要求提交。',
            '首次登录如需换密，填写当前密码、新密码，再输入一次新密码。点击“保存新密码”，按提示重新登录。',
            '核对顶栏的组织名称与当前用户。示范环境显示“示范智能装备制造厂”。组织不符时退出，核实账号归属后再录入。',
            '展开主导航分组，选择目标页面。点击“收起侧栏”扩大操作区，点击“展开侧栏”恢复完整菜单。',
            '在手机上点“打开主导航”，选择目标页面。确认抽屉已关闭、页面标题已切换，操作区没有被遮挡。',
            '办完业务后点击“退出登录”，确认回到登录页。共享终端还需按第 15 章办理离岗。',
        ],
        issues: [
            ['密码校验失败', '检查登录方式、当前密码和两次新密码。连续失败触发限流时等待提示时间，避免反复提交。'],
            ['无权访问或页面不存在', '从主导航重新进入。无入口时请管理员核实组织、岗位及产线范围。加载失败可点“重试加载”。'],
        ],
        figures: [
            ['admin-invalid', '登录失败时核对输入方式，密码区域已遮盖'],
            ['shell', '核对组织名称、当前用户及导航分组'],
            ['mobile-drawer', '手机主导航展开后选择业务入口'],
            ['mobile', '页面切换完成后确认抽屉已收起'],
            ['403-shipping', '权限不足时从当前页面返回授权入口'],
            ['404-admin', '失效的地址与返回入口'],
        ],
    },
    {
        title: '生产总览与任务入口', role: '管理员、班组主管', path: '',
        steps: [
            '登录后返回首页，核对当前用户与组织。先查看顶部指标卡，确认本次关注的是哪条业务流程。',
            '找到“端到端业务流程”，依次查看自己可进入的节点。点击节点文字，核对目标页标题，再返回首页。',
            '在“近期在制工单”中按工单号识别任务。结合进度条判断剩余工作量，点击工单号打开执行详情。',
            '在详情中核对产品型号、计划数量与所在工序。若要处理缺料，按第 12 章进入齐套诊断。',
            '回到首页，逐条查看“紧急通知”。点击对应的“查看”入口，在业务页检查异常对象和处理状态。',
            '处理完毕后重新打开首页，核对通知与工单进度。交接班时记录尚未解除的异常和对应单号。',
        ],
        issues: [
            ['指标空白或加载失败', '检查当前组织与网络，按提示重试加载。空列表与计数为零分别核实。'],
            ['通知找不到对应工单', '记录通知对象和工单号，清除工单页筛选后查询。请主管核实产线范围及工单状态。'],
        ],
        figures: [
            ['admin-overview', '首页的生产指标、在制工单和紧急通知'],
            ['admin-workflow-destination', '从业务流程节点进入对应工作页'],
            ['supervisor1-order-destination', '主管从在制工单进入单据详情'],
            ['supervisor1-alert-destination', '紧急通知关联的业务处理页'],
            ['supervisor1-overview', '主管可见的工作台范围'],
        ],
    },
    {
        title: '产品、版本与物料清单', role: '工艺工程师', path: 'engineering/products',
        steps: [
            '在“搜索产品”中输入型号，切换启用状态，确认已有产品与版本。新型号点击“新建产品”，填写编码与名称后保存。',
            '需要引导建档时打开“新产品一键向导”。复用产品时从“已有产品编码”选择，核对型号后继续。',
            '选中产品，点击“新建草稿版本”。在该版本行点“关联模板”，选择工艺模板并保存，确认出现“更换模板”。',
            '打开“工程图纸 / 3D”，选择对应版本的文件，点击“上传”，再用“预览”核对文件与产品一致。',
            '点“管理 BOM”，进入“模板 BOM”。点“新增 BOM 行”，选择子产品并录入用量与工序，保存后可按行编辑。',
            '批量处理时点“CSV 导入”，选择文件后点“预览文件”。检查物料、用量和异常行，再点“确认导入”。',
            '需复用既有数据时点“从路线 / ERP 快照同步”。选择“来源快照”，比对新增和已有项后点“确认同步”。',
        ],
        issues: [
            ['编码重复或导入行异常', '先搜索已有编码。更正缺失字段、版本或数量后重新预览，核实未重复写入。'],
            ['快照与模板不符', '核对来源版本及工序映射，暂缓确认同步，由工程师核实差异。'],
        ],
        figures: [
            ['revision-draft', '产品版本区的新草稿及模板关联入口'],
            ['bom-row-added', '核实新组件、用量和所属工序'],
            ['bom-csv-preview', '导入前逐行检查文件预览'],
            ['bom-sync-sources', '核对快照来源及同步范围'],
            ['document-uploaded', '已关联的工程图纸及预览入口'],
        ],
    },
    {
        title: '物料目录与追溯方式', role: '工艺工程师', path: 'engineering/materials',
        steps: [
            '按编码或名称查询目录，结合追溯方式、分类和启用状态缩小范围。使用“清空筛选”恢复完整列表。',
            '点击“新建物料”，登记唯一编码、名称、计量单位及所属类别，按管理要求选择追溯方式并保存。',
            '在物料行点“编辑物料”，核对名称和损耗率。保存后搜索原编码，确认同一条记录已更新。',
            '只勾选适用相同追溯方式的物料，点击“批量改为批次”。复查勾选数、物料编码及变更后的追溯方式。',
            '在分类与单位别名维护区点击相应的新建按钮，填写映射并保存。编辑已有条目时复核引用范围。',
            '对不再使用的物料点“停用”，用停用筛选复查。需要恢复时选中相同编码，点“启用”，再“刷新目录”。',
        ],
        issues: [
            ['重复编码或分类缺失', '在全部状态和未分类列表中搜索，优先核实旧记录。单位无法匹配时先检查单位别名。'],
            ['追溯方式选错', '暂停批量操作。按批次或单件追溯要求重新分组，并核实在制任务对旧标签的使用情况。'],
        ],
        figures: [
            ['catalog-active', '按启用状态和追溯方式筛查目录'],
            ['new-A', '新建后核对物料编码和单位'],
            ['batch-checked', '提交批量修改前复核选中行'],
            ['active-inactive', '在停用列表核实可恢复的物料'],
            ['type-created', '分类字典及已新增的条目'],
        ],
    },
    {
        title: '工艺路线设计与签核', role: '工艺工程师、过程质量员', path: 'engineering/routes',
        steps: [
            '打开目标产品的路线草稿，点“刷新状态”。从“套用工艺蓝图”选择起点，或从既有工序开始编辑。',
            '点“标准动作库”及“新建标准动作”，录入作业指导，点“保存标准动作版本”。选择版本后“添加动作”。',
            '使用“导入 Excel”时按检验、拣料或人员配置选取对应格式，核对表头与工序编号。需要时选择并“应用样板”。',
            '选中工序，核对工位能力、指导媒体、安全提示、检验与 NG 去向。预览工位显示，关闭工序属性。',
            '拖动节点安排顺序，使用“自动排布”“撤销”“重做”检查布局。点击“保存草稿”，重载确认节点位置。',
            '打开“校验 / 试运行”，先点“校验设计”，修复提示后再“运行试算”。复核各分支汇合及异常流转。',
            '质量人员打开“质量签核”，对照版本指纹、受控项目和流转条件独立复核，按第 16 章完成签核。',
        ],
        issues: [
            ['试算不通过', '逐项定位断开的前后工序、缺失工位能力和不完整动作。保存后重新校验和试算。'],
            ['签核条件不满足', '核对签核人与制作者、当前版本和指纹。草稿变更后重新获取最新内容再审核。'],
        ],
        figures: [
            ['index-list', '找到产品对应的路线和版本'],
            ['inspector-sop', '工序属性中的作业指导与参考资料'],
            ['simulate-validate', '试运行前的设计校验结果'],
            ['quality-review', '质量人员复核签核条件和版本指纹'],
            ['drag-save-saved', '草稿保存后的节点布局'],
        ],
    },
    {
        title: '产线、工位与能力配置', role: '工艺工程师', path: 'engineering/lines',
        steps: [
            '选择目标产线，打开“维护适用型号”。勾选实际可生产的产品，点“保存适用型号”，重开核实。',
            '进入工位能力字典，点“新建能力”。填写能力编码和名称，保存后用“编辑能力”检查定义。',
            '在目标产线点击“新建工位”，填写工位编码、名称和类型，选择与工序匹配的能力，保存。',
            '点击“编辑工位”，按可同时处理的作业数量设置并发容量，保存后复查所属产线和工位状态。',
            '需要停用时先核对在制任务，点击“停用工位”。复用前确认现场条件，点击“启用工位”。',
            '回到工艺路线核对工位能力。对需要扫码作业的工位，请管理员在系统设置内绑定终端。',
        ],
        issues: [
            ['产线或工位不可选', '检查型号范围、工位启用状态和能力要求。终端绑定前确认现场设备与工位编码。'],
            ['并发容量不足', '核对仍在执行或待交接的任务，先办理完工或交接，再由工程师确认实际容量。'],
        ],
        figures: [
            ['models-changed', '适用型号与所选产线的对应关系'],
            ['capability-created', '能力编码和名称的维护入口'],
            ['station-created', '新工位及其所属产线'],
            ['toggle-inactive', '停用工位与重新启用入口'],
            ['station', '编辑后核对并发容量'],
        ],
    },
    {
        title: '工装校准与维保工单', role: '工艺工程师、设备管理人员', path: 'maintenance',
        steps: [
            '打开工装列表，分别点“已超期”和“7 天内到期”提醒，按仪器编号核对校准日期。点“查看全部工装”返回。',
            '点“新建工装或仪器”，选择类型与归属，填写编号、名称和校准日期。点“保存”，在列表复核。',
            '校准完成后选中该仪器，点击“编辑”，依据校准记录更新日期并保存，重新查看到期提醒。',
            '检查维保计划，点击“立即生成到期工单”。按设备和计划日期查询已生成的任务，避免重复建单。',
            '临时作业点“新建维保工单”，选择产线和对象，填写要求并保存。开工时点“开始执行”。',
            '作业结束点“完工登记”，录入处理结果，点击“确认完工”。任务撤销时点“取消工单”，核对工单后点“确认取消”。',
        ],
        issues: [
            ['校准超期', '标记待处理的仪器，通知责任人按现场规定完成校准并核实记录，再安排使用。'],
            ['计划未生成或重复', '核实计划启用状态、到期时间和已有工单。误建时先核实执行状态，再说明原因办理取消。'],
        ],
        figures: [
            ['calibration-overdue', '通过到期提醒定位超期仪器'],
            ['tools-created', '新建工装及校准日期'],
            ['generate-plans', '查看计划与生成到期任务入口'],
            ['complete-started', '执行中的维保单与完工登记入口'],
            ['cancel-created', '核对待取消工单的对象'],
        ],
    },
    {
        title: '生产计划、发号与排程', role: '生产计划员、主管', path: 'planning',
        steps: [
            '选择产线和工单状态，点“查询”核对待投产数量与现有负荷。打开“下达生产工单”，选择产品版本。',
            '点击“查询销售行”，核对 ERP 销售单、行号和未分配数量。选择单线生产或按多条产线分配数量。',
            '核实各行合计与计划量后点“确认下达”。按工单号重新查询，需要调整关联时打开 ERP 关联并点“保存关联”。',
            '在待投产工单点“投产 / 发号”，核实生成台数后点“批量生成 SN”。减量时填写原因，检查剩余数再点“确认减量”。',
            '切换甘特图日、周、月视图，点击“上一周期”“下一周期”或“今天”。从工单池选中任务，点“排入排程”。',
            '拖动工单条调整时间，点“调整时长”核实起止与产线，检查重叠提示后“保存排程”。',
            '打开“变更记录”核实排程调整。按日或按周切换产线负荷与工位负荷，检查瓶颈再安排后续任务。',
        ],
        issues: [
            ['超出销售行余量', '查询最新销售行，核实已下达和分拆数量。减少本次数量或选择正确销售行。'],
            ['时间重叠或减量受阻', '调整时段或改排适用产线。减量前查明已发号和已投产数量，勿重复下达。'],
        ],
        figures: [
            ['split-sales', '按销售行核对拆分工单的分配量'],
            ['sn-launch', '批量生成整机序列号前确认范围'],
            ['drag-edit', '甘特图中编辑任务时段'],
            ['load-工位负荷', '从工位负荷核对排程能力'],
            ['pool-edit', '待排工单的计划时间与产线'],
        ],
    },
    {
        title: '采购收货、核对与上架', role: '仓库收发员、过程质量员', path: 'warehouse/receiving',
        steps: [
            '输入采购单号点“查单”，或扫描电子送货单。核对采购组织与行号，选中到货行。只有余量全部到齐时才用“全选余量”。',
            '扫描实物码，按实点填写实收数量。展开“批次/详情”，点“添加供应商批次”登记批号和数量。',
            '需补行时进“异常 / 手工录入”，点“手工录入一行”，填写采购行号和不重复的送货行号，再点“加入待收清单”。复查行数后确认收货。',
            '刷新“今日收货与入库记录”，点“查看完整台账”，按待 IQC、待上架或待处理筛选。',
            '超收行点“采购匹配核对”，选匹配采购行，填写采购核对说明，点“确认”。看到“采购匹配核对已完成”后核实后续状态。',
            '质量人员依据要求“登记证书”，刷新或发布收货标准，完成来料检验。待上架行点“扫码上架”，核对本行条码，扫库位码并确认。',
            '期初账从“期初库存登记”填来源行、批号、实盘量和质量依据。点“预览并生成 30 分钟凭据”，核对后“确认过账”。',
        ],
        issues: [
            ['短收、超量或匹配失败', '保留实际数量，核对采购行剩余可收量和已收批次。超出可用量时联系采购处理，再重新核对。'],
            ['待检或凭据过期', '先补齐证书与收货标准，核实 IQC 结论。期初凭据过期时重新预览并确认。'],
        ],
        figures: [
            ['delivery-batch', '电子送货单的实收数量与供应商批次'],
            ['review-before', '选择匹配采购行并填写核对说明'],
            ['putaway-scan', '上架前核实物料条码和目标库位'],
            ['opening-preview', '期初库存过账前的预览与凭据'],
            ['ledger-kpi-4', '按待处理异常定位收货记录'],
        ],
    },
    {
        title: '领料、发料与差异处理', role: '装配人员、仓库收发员、工艺与质量人员', path: 'warehouse/issues',
        steps: [
            '点击“生产发起领料单”，查询并选中领料工单，核对物料行和数量后提交。按状态、单号或物料查询队列。',
            '仓库打开对应单据，按 ERP 任务号展开，导出或“打印备料单”。选择“仓库扫码发料”，核对仓库和批次后输入本次发料量。',
            '需逐件追溯时点“去补录本批零件 SN”，确认可补数量并录入。按台套发料时输入台套数，点“按当前台套数重算用量”。',
            '核对每行库存与批号，点“确认仓库发料”。取得 ERP 凭证后用“登记 ERP 凭证号”记录状态、单号及备注。',
            '产线点“产线扫码核量签收”，扫描批次并清点。按实收量签收，短签时填写差异原因，再核实剩余数量。',
            '在“差异补签/核销”选原批次。到货补齐用“补签”，确认缺失后由仓库“核销”并按原单补发。余料在“产线退料”点“登记退料”。',
            '超额用料点“申请超领”，锁定物料行并说明原因，交工程和质量审核。临时替代由工程师“登记替代料”，按要求完成“质量确认”。',
        ],
        issues: [
            ['短签或退料被拒', '扫描原发料批次，核对待核差异、可退余额和处理数量，填写原因。补发后重新签收。'],
            ['跨仓批号或替代料不符', '核实批次仓库、物料、已放行数量与审批范围。需要质量确认时待确认后再发。'],
        ],
        figures: [
            ['request-form', '按工单发起领料并检查物料行'],
            ['batch-one', '按台套重算本次发料需求'],
            ['short-scanned', '短签时按现场实收量填写差异'],
            ['writeoff-confirm', '核销原发料批次前复核数量和原因'],
            ['substitute-form', '工单替代料的批准范围与质量确认要求'],
        ],
    },
    {
        title: '库存查询、库位与对账', role: '仓库收发员、仓库主管、管理员', path: 'warehouse/inventory',
        steps: [
            '点“原料批次库存”，按批次状态筛选已放行批次，再在“搜索原料批次”中输入物料或批号，核对库位和余量。',
            '在对应行打开“补录 / 打印 SN”。逐个核对已登记号和剩余容量，按实物录入，或选择“按规则自动生成并打印”。',
            '切换到“成品整机库存”，在“搜索成品”输入在库整机 SN。核对状态、工单与库位，点工单号打开对应工单。',
            '维护库位时点“新建库位”，选所属仓库，填写唯一库位编码和名称，核实隔离属性，再点“保存库位”。',
            '查看 ERP 库存快照的时间与同步状态。具备权限时按需发起只读同步，点“查看明细”核对结果。',
            '对未回执的库存单据点“人工对账”，核实实际 ERP 凭证号、数量和依据后提交，重新查询该单状态。',
        ],
        issues: [
            ['找不到成品或补录受限', '在库表不显示已发运整机，可从追溯查询历史。补录时检查角色、批次状态与已占用数量。'],
            ['快照过期或未回执', '先查看最近同步明细并向 ERP 核验原单。确认已过账前勿重复提交同一业务。'],
        ],
        figures: [
            ['01-serial-warehouse-released', '筛选已放行的原料库存'],
            ['02-serial-warehouse-manual', '在批次内补录并打印单件序列号'],
            ['04-finished-search', '从成品整机所在行打开关联工单'],
            ['05-bin-create', '库位归属与隔离设置'],
            ['06-erp-status', '比对库存快照的同步时间'],
        ],
    },
    {
        title: '生产工单与单台流转卡', role: '计划员、装配人员、主管、过程质量员', path: 'orders',
        steps: [
            '按整机、产线与状态查询工单。点“齐套诊断”及“刷新诊断”。需暂停、恢复或发起变更时打开“工单控制与变更”，填写依据。',
            '在工单内点“首站发号/建台”，核对数量与工位。进入“批量打印标签”，点“全选未贴码”或逐台选择，打印贴好后点“贴码回扫确认”。',
            '点击工序流转图中的可执行节点，进入“工艺与执行”。点“认领工位”“开工”或“恢复 / 接续作业”，扫描本台 SN。协作者另行签到。',
            '按物料行点“绑定组件”，录入实际批次码或组件 SN。核对预装件实装记录。余料点“退回未用工位物料”，填写原批次及凭据。',
            '逐项填写实测结果，点“保存过程检验”。用“手机拍照二维码”补齐证据。质量员完成 IPQC 复核，本人自检后由另一人互检。',
            '点“完工确认”，检查工位和必检项。测试工序可“导入 JSONL 日志”，核对运行号和工位。批准人工实测时按表登记实测值。',
            '核实终检放行后到包装工位，点“开新箱”“确认装入容器”，再“封箱”和“扫码上架”。按箱号追查已装整机。',
        ],
        issues: [
            ['标签不可选或未回扫', '核对计划余量与在制状态。无待贴码整机时先按计划建台。误发号时核实后使用“取消待确认 SN”。'],
            ['工序锁定或无法完工', '查看前置节点、欠料、检验照片、签字及冻结状态。补齐记录或按第 16 章办理返工。'],
        ],
        figures: [
            ['01-list-readiness', '工单齐套诊断和物料准备情况'],
            ['04-labels-pending', '批量打印前勾选未贴码整机'],
            ['10-bind-batch', '按当前工序绑定实际物料批次'],
            ['15-finish-confirm', '工序完工前核对各项条件'],
            ['19-packing-sealed', '封箱后的整机归属与入库入口'],
        ],
    },
    {
        title: '预装支线与主工单交接', role: '主管、仓库收发员、装配人员、过程质量员', path: 'preassembly',
        steps: [
            '点击“新建通用预装批次”，选择预装件、版本及支线，指定交接库位和批次数量，核对后创建批次并记下支线工单。',
            '打开该工单领料单，仓库点“仓库扫码发料”，选批次并确认。产线点“产线扫码核量签收”，复核批号和实收量。',
            '在支线工单点“首站发号/建台”，打印并贴标，再点“贴码回扫确认”，扫描实物标签。后续交接沿用同一 SN 或 PSN。',
            '选“阀组准备”，点“开工”，选择预装工位并回扫件号，再“完工确认”。进入“预装与交接”，重新开工、完成检查并确认完工。',
            '回到预装批次点“完工接收入台账”，录入完工 SN 或 PSN，核对已接收件数和“待质量放行”状态。',
            '独立质量人员点“独立质量放行检验”，填写检验结论与记录，提交后在已放行列表复查。通过后方可作为可用预装件。',
            '点“分配/预留给主工单”，查找主工单并核对调配数量。取消预留用“归还预留至通用库存”。拆除实装件时选择拆除工位并留存原因。',
        ],
        issues: [
            ['完工件无法接收', '核对支线工单、件号、标签与各节点完工状态，检查是否已经接收入账。'],
            ['质量拒收或预留冲突', '保存拒收结论和证据，请质量人员跟踪处置。检查现有预留与实装关系后再调配。'],
        ],
        figures: [
            ['01-create-draft', '预装批次的版本、支线与交接库位'],
            ['03-branch-check', '预装与交接工序的完工检查项'],
            ['04-receive-receive', '按完工件号接收入台账'],
            ['04-inspect-accept', '独立质量人员登记预装检验结论'],
            ['02-allocate-parts', '按预装单件核对主工单分配'],
            ['06-release-return', '将工单预留件归还通用库存'],
        ],
    },
    {
        title: '线边仓与实物盘点', role: '获授权的线边仓管理人员', path: 'lineside',
        steps: [
            '按仓库名称和产线选“线边仓”。新区域点“新建线边仓”，核实归属范围，填写名称及编码，点“创建线边仓”。',
            '期初登记点“手工录入/核销”，记账类型选期初，填写物料类别、编码、数量、项目号及记账原因，再“确认记账”。',
            '手工耗用时更换记账类型。进入“扣账与异动流水”，选异动类型，输入项目号点“查询流水”，确认数量和记账依据。',
            '在“余料统计与账面库存”点“一键余料统计”。按项目、类别或物料筛选，核对高值标记与仓库设置中的高值阈值。',
            '勾选盘点范围，点“发起线边盘点”，填写备注并“创建盘点单”。逐行录入现场实盘量，点“保存实盘量”。',
            '复点有差异的行，点击“确认盘点”，核实增减量和原因后“确认调账”。刷新列表，再查一次库存和流水。',
        ],
        issues: [
            ['账面余料与实物不符', '按项目号核查领用、退回和手工耗用记录。对差异行复盘后按盘点单调账。'],
            ['高值筛选或范围不符', '重置筛选，检查当前仓库所属产线、物料类别和手工标记，核实阈值后再保存设置。'],
        ],
        figures: [
            ['01-opening-entry', '填写期初记账数量和项目依据'],
            ['03-balance-high-value', '按高值标记查看账面库存'],
            ['04-count-selected', '确认参加盘点的物料范围'],
            ['04-count-confirm', '核对实盘差异和调账量'],
            ['05-settings-edit', '仓库归属与高值判定设置'],
        ],
    },
    {
        title: '工位终端与手机传图', role: '装配人员、签收员、过程质量员、包装人员', path: 'terminal',
        steps: [
            '管理员在“工位终端”选择装配工位，点“绑定并进入终端”后退出个人登录。员工在锁屏页刷本人工牌，核对上岗姓名。',
            '点“物料签收”，核实签收人并“刷新队列”。逐批回扫，实收不符时切换“实收有差异 / 核量签收”，核实数量后“完成并退出签收”。',
            '扫描整机 SN，按提示再次扫描或“登记开工”。核对工程图纸与待打标签，点“展开作业指导”，点击参考图放大，核实后重置并关闭大图。',
            '按物料行扫描水泵单件 SN 和管材批号，核对已装数量。无码时打开“无码应急”，按实物补录并绑定，或生成并打印补录 SN 标签后回扫。',
            '确有欠料时点“主管授权欠料放行”，填写原因，请授权人刷卡核验。到料后按实际状态“扫码补齐”，或经核实“撤销放行”再正常绑定。',
            '在工序检验表录入实测值和判断结果，点“保存检验记录”。选择对应照片项，点“手机扫码传图”，手机扫码选图并“上传照片”，在终端核对原图。',
            '点“质检员现场复核（IPQC）”，由质量员刷卡、“识别签核人”、核实复测值并“核验并签认”。本人“自检签认”后，另一人点“互检签认”核验工牌。',
            '交班点“换人交接”，接班人刷本人工牌。结束作业点“离岗”并刷当前工牌。包装岗在 WS-PACK 扫已放行整机，“开新箱”后回扫装箱，“封箱并排入标签”，按提示扫描成品库位码。',
        ],
        issues: [
            ['工牌、错码或传图失败', '核对绑定工位、上岗人员和物料行。重复扫码先查已装记录。上传链接失效时从原照片项重新生成。'],
            ['停工、坏件或 NG', '工位故障点“异常 / 停工”，恢复后填处理记录解除。坏件按在制或开箱登记。NG 时“提交 NG 冻结并登记异常”，回扫返工台，签收、记录修复并提交复测。'],
        ],
        figures: [
            ['02-sign-desk-verify', '核量签收模式下复核实收差异'],
            ['05-sop-lightbox', '放大核对工序作业指导图片'],
            ['12-inspection-readings', '逐项核对实测值与合格判定'],
            ['13-mobile-mobile-preview', '手机端上传前检查照片和对应项目'],
            ['16-ng-reason', '冻结前填写缺陷与异常说明'],
            ['18-pack-put-away', '包装工位回扫后核对成品入库结果'],
            ['04-unit-job', '确认整机与当前工序一致'],
            ['16-rework-open', '待修复整机及复测要求'],
        ],
    },
    {
        title: '质量检验、冻结与复测', role: '过程质量员、终检人员、字典维护人员', path: 'quality · /mes/ipqc',
        steps: [
            '打开“来料检验方案”，点“新建方案”“添加项目”，标记必检项，保存草稿并复核后发布。来料检验按方案保存检验值和抽样记录，完成检验后提交处置，分批时核对合计。',
            '进入过程检测的“待复核队列”，在“扫描或输入 SN / PSN”中回扫，核对扭矩等实测项。平板巡检可提交现场抽检、上传照片、保存 IPQC 复核并完成互检签字。',
            '点“+ 登记坏件”，选在制整机或“开箱坏件（无整机）”。明确工单、物料及已签收批次，填条码、数量、缺陷代码和说明后登记，上传坏件照片。',
            '核实待处理隔离库位后点“确认隔离入库”。如需替换，点“发起紧急补发单”。在制件按实际来源复装绑定，登记 IPQC 复检结论，选合格依据后“复检关闭”。',
            '终检选目标整机点“签署 FQC 放行”。核对关键物料绑定、台架测试和每项证据，选择工位，点“确认清单并进入签署”。本人签署后核实签名回执。',
            '终检不合格时选“FQC 不合格 / 打回返工”，指定返工工序并写明原因，点“确认打回返工”。从“返工与复测”追查流转卡和复测结果。',
            '质量异常涉及同批物料时打开“批次停用与影响范围追查”，查受影响整机，注明原因后停用。解除时点“解冻批次”，录入依据并进入签署。',
            '按权限维护缺陷代码、复核路线并独立签核。分析页按周或月查看报废原因分布。获授权的共享字典维护人员可“新建报废原因”、保存、停用或删除未使用条目。',
        ],
        issues: [
            ['签署失败或复核未完成', '核对必检项、原件和本人身份。挑战失效时点“重新获取挑战”。禁止代签，返工后按要求重新复测。'],
            ['整机报废或拆件回收', '核实冻结对象，点“登记整机报废”，填写企业报废批准编号及原因。拆件前核实批准范围和回收去向。'],
        ],
        figures: [
            ['02-iqc-sampling', '按检验方案保存来料抽样记录'],
            ['01-ipqc', '以单件标识调取巡检详情'],
            ['05-quarantine-quarantine', '坏件隔离库位及补发入口'],
            ['07-fqc-release-checklist', '签署放行前核对终检清单'],
            ['08-reject-reason', '指定返工工序并说明打回原因'],
            ['10-stop-impact', '批次停用前核实受影响整机'],
            ['15-reasons-draft', '报废原因编码和名称'],
            ['14-analytics-month', '按月查看质量异常的分布'],
        ],
    },
    {
        title: '装车与发运管理', role: '获发运授权的仓库主管、发运员', path: 'shipping',
        steps: [
            '在“新建受控销售发运清单”的“清单扫描”框逐一扫描实物。从待建单容器检查箱、托和整机数。下列示范条码仅用于说明操作。',
            '选择“ERP 销售单”，展开容器，按每台整机选择销售行，核对剩余可发量。选择“运输方式”，填写承运、交接及适用的 ERP 出库信息。',
            '点“创建装车单”，核对单号与“待装车”。在“扫码装车与发运确认”使用“物理容器回扫”。首件有效回扫后状态变为“装车中”。',
            '核对每个容器的“已扫”标记与现场实装数。装错时点对应行“卸下”，复查待扫数量后重新扫描。全部装齐后点“确认装车并发运过账”。',
            '看到“装车已确认，发运已过账”后记录成品出库单号和过账时间。刷新后按装车单查询，核实出库单仍可见。点“编辑物流信息”，补录后“保存物流信息”。',
        ],
        modes: [
            ['整托专车', '扫描 PAL-WT-001，选专车并填写承运商、车牌、司机及联系方式。建单后回扫整托，核对整托内全部整机。'],
            ['多箱零担', '依次加入 CTN-WT-001 和 CTN-WT-002，选零担。分别回扫两箱，确认两行均已扫再过账。'],
            ['成品 SN 归箱快递', '扫 CDU200-SU-001，确认提示已归入整箱 CTN-WT-003。核对箱内全数，选快递，装车时扫箱码。'],
            ['混装分行自提', '加入 PAL-WT-002 与 CTN-WT-004，选同一销售单。将不同整机分配到各自销售行，选自提，逐容器回扫，核对装箱单分行。'],
            ['取消装车重扫', '过账前点“取消装车”并在弹窗确认，核实状态已取消且已扫标记清除。将 PAL-WT-CANCEL 重新加入新清单，建单后重新回扫。'],
        ],
        issues: [
            ['条码未识别', '如 UNKNOWN-BARCODE-999，核实码制、完整编号和容器登记。首次错扫应保持待装车，已扫数为零。'],
            ['容器不在清单', '整托专车误扫 CTN-WT-001 时核对装车单与实物。移开错箱，改扫本单容器，清单和已扫数保持原值。'],
            ['重复回扫或未装齐', '重复回扫不增加件数。核对“待扫”，误扫先“卸下”再重扫。已扫数与清单不一致时不能过账。'],
            ['销售行余量不足', '核对该行剩余可发量、其他占用和归箱后的整箱数量。重新分配有效销售行或拆分发运。'],
            ['未封装或未入库', '整机未归入有效箱托时回包装岗核实装箱、封箱和成品上架，完成后再扫描。'],
            ['未终检、冻结或欠料', '查终检回执、活动冻结及欠料记录，分别完成 FQC 放行、返工复测解冻和实物补齐后复核。'],
            ['箱托含报废整机', '暂停整托发运，核实报废记录并交质量和仓库按批准结果处理。重新核对实物和有效装箱明细。'],
            ['整机或托盘已发运', '按原成品 SN 或托盘码查历史装车单和成品出库单。先核实原过账，避免重复发运。'],
            ['跨销售单冲突', 'PAL-WT-CANCEL 对应 SO-2026-001，CTN-WT-OTHER-SO 对应 SO-2026-002。无共同销售单时保留原清单，按单另建。'],
        ],
        figures: [
            ['03-pallet-dedicated-manifest', '专车整托建单前核对销售行和运输资料'],
            ['03-pallet-dedicated-unexpected', '错扫清单外容器时保持待装车'],
            ['05-loose-loaded', '零担双箱均已完成物理回扫'],
            ['06-unit-promoted', '按成品序列号归入整箱的提示'],
            ['07-mixed-manifest', '自提混装下逐台选择销售行'],
            ['08-cancel-cancelled', '取消后已扫标记清除，复核释放结果'],
            ['04-logistics-reloaded', '重载已确认装车单并检查出库凭据'],
            ['17-cross-order', '不同销售单的容器无法混入同一清单'],
            ['02-capacity', '销售行余量不足时建单受限'],
        ],
    },
    {
        title: '内部追溯与售后档案', role: '获授权的内部人员、售后服务员', path: 'trace',
        steps: [
            '进入内部追溯，在“标识类型”中选择整机序列号、关键件 SN、物料批次、生产工单、托盘或预装件。',
            '在“追溯标识”扫描或输入对应条码并回车，核对结果标题，确认查询的是目标实物。按需换关键件或批次反查影响范围。',
            '查看“实际用料与预装追溯”。切换“嵌套 BOM 树”，展开预装节点，再用“平铺清单”核对实际装配的单件和批号。',
            '售后人员进入出厂档案，扫描“出厂 SN”。核对型号、出厂记录和可见的物料明细，确认档案归属。',
            '展开检验照片分组，点“查看原图”，使用“放大原图”核对细节，再点“适合窗口”。查看“返工与坏件记录”。',
            '在“测试报告与原件”点“下载原件”。有装箱单时点击“下载出厂装箱单 PDF”，复核文件中的整机与箱托信息。',
        ],
        issues: [
            ['查无结果或范围不符', '核对标识类型、出厂状态和账号范围。组件码、整机码及批次码应按相应类型分别查询。'],
            ['照片或原件无法打开', '核实上传是否结束、记录归属与下载权限。重新打开档案后再获取文件，勿转发临时链接。'],
        ],
        figures: [
            ['01-serial-unit', '整机标识及追溯结果'],
            ['03-lot', '按物料批次追查关联对象'],
            ['07-tree-expanded', '售后档案内展开的嵌套用料树'],
            ['08-photos-zoom', '查看检验照片原图和细节'],
            ['09-reports-history', '检索返工和坏件历史'],
        ],
    },
    {
        title: '生产大屏、交接班与设备接入', role: '主管、设备接入管理员', path: 'wallboard · /mes/connectivity',
        steps: [
            '选择产线与班次，切换深色 TV 大屏或亮色办公模式。点“暂停轮询”查看当前数据，“手动刷新”后“恢复轮询”。按需进入或退出全屏。',
            '打开“班组出勤填报”，点“读取所选班次”。录入应到、实到、工时系数及计划产量，检查班次后点“保存出勤”。',
            '批量填报时导出当前产线 JSON 模板。按模板录入后点“导入 JSON 模板”和“预览校验”，更正异常行后再确认。',
            '打开“交接班记录”，点“刷新本班预览”。核对产量、异常和未完成任务，写交接备注，点“确认交接班”，再查历史台账。',
            '进入设备接入，点“新增连接”配置 MQTT。保存后“新增主题”，填写主题模式，按上报数据配置字段路径并保存。',
            '点“注册计数器”，核对关联对象，填变更说明并保存配置。调试时使用“模拟脉冲”，点“查看读数”，复核异常读数并记录说明。',
            '手动切换状态时说明原因。设备授权用“签发令牌”，妥善保存后关闭。停用设备时核实对象并“确认吊销”。',
        ],
        issues: [
            ['未排班或模板校验失败', '核对生产日期、产线及班次设置。重新下载同产线模板，检查必填值、数字类型与格式。'],
            ['读数异常或连接中断', '检查连接、主题映射和最近读数。复核异常后再决定是否重置计数基线，并记录原因。'],
        ],
        figures: [
            ['01-display-initial', '按班次查看生产大屏'],
            ['03-staffing-headcount', '出勤与计划产量填报'],
            ['05-handover-preview', '交接确认前核对本班预览'],
            ['07-counter-readings', '核实计数器上报与模拟读数'],
            ['04-json-invalid', '模板预览中的格式校验反馈'],
        ],
    },
    {
        title: '系统设置', role: '管理员、班组主管、个人账号持有人', path: 'settings',
        steps: [
            '在“工位终端”核实绑定关系。进“车间工人与工牌”点“录入工人”或批量解析表格，确认工号、技能与资质，按工号发牌或重绑。遗失工牌及时吊销。',
            '进入“工作台账号与权限”，点“新增用户”或“批量注册”。解析待注册列表后核对岗位与授权。个人在“账号安全”更新密码、PIN 和双因素认证，妥善保存恢复码。',
            '在“班次设置”点“新建班次”，核对起止、工作日及启用状态。调整排班后，打开“交接班记录”刷新本班预览。',
            '在“班报与工时补正”选产线、生产日期和班次，点“应用班次”“刷新班报”。按整机 SN 搜索扫码工时段，核实人员和工位后点“发起补正”。',
            '申请主管修改起止时间，填写补正原因并“提交补正”。另一位主管在待审批列表核实原时段与申请，点“审核通过”及“通过补正”，或点“驳回”，填写驳回原因后“确认驳回”。',
            '新建“标签模板”，用“实时预览样张”检查版式，保存后“预览 PDF”。维护发号规则时核对适用产品与预览号码，在“计量单位别名”核实映射。',
            '在“ERP 同步状态”核对运行明细。回调配置点“新建 Webhook”，核实允许的地址后“测试推送”，在“投递日志”刷新结果。按需创建、停用或吊销 API 密钥。',
            '进入“审计日志”，按业务对象搜索并展开字段差异。恢复误删记录时在“回收站”按类型筛选，核实编码和关联对象后确认恢复。',
        ],
        issues: [
            ['补正冲突或被驳回', '核实工厂生产日期、原扫码段、时段重叠与待审批状态。申请人不能自审。按驳回意见核实后另行提交。'],
            ['回调失败或凭据遗失', '核对地址白名单、投递日志与接收端响应。凭据遗失时先停用或吊销，再按权限重新签发。'],
        ],
        figures: [
            ['01-terminals', '核实工位终端绑定和当前上岗状态'],
            ['07-shifts-create', '核对班次工作日和起止时间'],
            ['09-correct-prefill', '根据原扫码时段发起工时补正'],
            ['10-reject-review', '另一位主管填写驳回原因'],
            ['12-labels-draft-pdf', '保存前预览标签模板版式'],
            ['18-audit-results', '按业务对象查找审计记录'],
            ['10-approve-review', '独立审核补正前核对审批备注'],
            ['13-sequences-preview', '核对发号规则和预览号码'],
        ],
    },
];

const json = async file => JSON.parse(await readFile(join(out, file), 'utf8'));
const [manifest, audit] = await Promise.all([json('screenshot-manifest.json'), json('audit-report.json')]);
if (!Array.isArray(manifest) || !Array.isArray(audit.steps) || !Array.isArray(audit.chapters)
    || audit.steps.length !== audit.totalSteps || manifest.length !== audit.screenshotCount
    || audit.steps.filter(step => step.status === 'failed').length !== audit.failedSteps) {
    throw new Error('截图清单和验收报告不完整，请使用同一次全站走查的输出。');
}
const passed = new Set(audit.steps.filter(step => step.status === 'passed').map(step => step.id));
const images = new Map(manifest.map(item => [item.filename, item]));
const pngHeader = Buffer.from('89504e470d0a1a0a', 'hex');

async function illustrations(chapter) {
    const result = [];
    const limit = [15, 16, 17, 20].includes(chapter.n) ? 6 : 4;
    for (const [suffix, caption] of chapter.figures) {
        const filename = chapter.id + '-' + suffix + '.png';
        const item = images.get(filename);
        if (!item || !passed.has(item.step) || !item.step.startsWith(chapter.id + '-')
            || !(filename === item.step + '.png' || filename.startsWith(item.step + '-'))) continue;
        // Only resolve filenames from the fixed list above, never a manifest-supplied path or URL.
        const data = await readFile(join(out, 'screenshots', filename));
        if (!pngHeader.equals(data.subarray(0, 8)) || data.length < 24 || data.toString('ascii', 12, 16) !== 'IHDR') {
            throw new Error('截图文件不是有效 PNG ' + filename);
        }
        const width = data.readUInt32BE(16);
        const height = data.readUInt32BE(20);
        if (!width || !height) throw new Error('截图尺寸异常 ' + filename);
        result.push({
            caption, ratio: width / height, source: './screenshots/' + encodeURIComponent(filename),
            number: '图 ' + chapter.n + '-' + (result.length + 1),
        });
        if (result.length === limit) break;
    }
    if (result.length < 3) throw new Error(chapter.id + ' 的有效配图不足 3 张，请补齐该章走查并重新生成。');
    return result;
}

function metrics(steps, includeBackground = false) {
    const records = includeBackground ? [...steps, audit.background ?? {}] : steps;
    const health = records.flatMap(step => step.health ?? []);
    const count = field => records.reduce((sum, step) => sum + (step[field]?.length ?? 0), 0);
    return {
        total: steps.length, ok: steps.filter(step => step.status === 'passed').length,
        errors: count('http500'), client: count('unexpected4xx'), exceptions: count('pageErrors'),
        samples: health.length,
        layout: health.filter(h => h.horizontalOverflow || h.topbarWrapped || h.brokenImages?.length || h.obscuredToasts?.length).length,
        language: health.filter(h => h.badTextMatches?.length).length,
        disabled: health.filter(h => h.unexplainedDisabledButtons?.length).length,
    };
}

const pages = [];
function addPage(id, content, type = '') {
    pages.push(`<section id="${id}" class="sheet ${type}">${content}</section>`);
    return pages.length;
}
const heading = (tag, title) => `<div class="eyebrow">${tag}</div><h1>${title}</h1>`;
const table = (headers, rows, type = '') => `<table class="${type}"><thead><tr>${headers.map(value => '<th>' + value + '</th>').join('')}</tr></thead>
    <tbody>${rows.map(row => '<tr>' + row.map(value => '<td>' + value + '</td>').join('') + '</tr>').join('')}</tbody></table>`;
const ref = (key, text) => `<a href="#${key}">${text}</a>`;

function cover(count) {
    return `<div class="cover-mark">OpenMES <b>v2</b><span>生产运营手册</span></div>
        <svg viewBox="0 0 640 240" aria-hidden="true">
          <defs><pattern id="grid" width="32" height="32" patternUnits="userSpaceOnUse">
            <path d="M32 0H0V32" fill="none" stroke="#28445c"/></pattern></defs>
          <rect width="640" height="240" fill="url(#grid)"/>
          <g fill="none" stroke="#5eead4" stroke-width="3" stroke-linejoin="round">
            <path d="M32 192H608 M48 192V112L160 48V112L272 48V112L384 48V192 M384 112H576V192"/>
            <path d="M416 112V16H448V112 M480 112V48H512V112 M80 192V144H144V192 M192 192V144H256V192 M304 192V144H352V192"/>
            <path stroke="#c9e8ed" d="M0 224H640 M448 144H544V176H448Z M496 144V176"/>
          </g>
          <g fill="#0d9488"><circle cx="112" cy="224" r="8"/><circle cx="320" cy="224" r="8"/><circle cx="528" cy="224" r="8"/></g>
        </svg>
        <div class="cover-copy"><h1>OpenMES v2 生产执行系统<br>全功能操作说明书</h1>
        <p>从产品建档、现场装配到质量放行与出厂追溯</p></div>
        <div class="scope">覆盖 24+ 个页面 · 16 类岗位角色 · 全流程发运与异常处理</div>
        <div class="cover-foot"><div>版本 2.0　/　第二轮走查版　·　20 章　·　${count} 幅图</div>
        <div>生成时间　${date(Date.now())}　北京时间</div></div>`;
}

function flowchart() {
    const stages = ['产品与工艺', '计划与排程', '收货与领料', '预装与装配', '质量放行', '包装入库', '装车发运', '售后追溯'];
    return `<svg class="flow" viewBox="0 0 670 112" role="img" aria-label="生产执行全流程">
        <defs><marker id="arrow" markerWidth="7" markerHeight="7" refX="6" refY="3" orient="auto"><path d="M0 0L6 3L0 6Z" fill="#0d9488"/></marker></defs>
        ${stages.map((stage, i) => {
            const x = i < 4 ? 2 + i * 176 : 2 + (7 - i) * 176;
            const y = i < 4 ? 2 : 72;
            const line = i === 3 ? 'M600 40v29' : i < 3 ? 'M' + (x + 140) + ' 21h33' : 'M' + x + ' 91h-33';
            return `<rect x="${x}" y="${y}" width="140" height="38" rx="5" fill="${i < 4 ? '#0f2740' : '#0e706c'}"/>
                <text x="${x + 70}" y="${y + 25}" text-anchor="middle" fill="white" font-size="15">${i + 1}　${stage}</text>
                ${i < 7 ? '<path d="' + line + '" stroke="#0d9488" stroke-width="2" marker-end="url(#arrow)"/>' : ''}`;
        }).join('')}</svg>`;
}

function matrix() {
    return heading('现场速查　/　流程与分工', '总览与岗位权限矩阵') + flowchart()
        + table(['示范岗位', '主要入口', '操作范围', '参阅章节'],
            roles.map(([role, path, action, ids]) => [role, '<code>/mes/' + path + '</code>', action, ids]), 'roles')
        + '<p class="note">矩阵列出示范岗位的主要操作。实际入口受组织、权限、产线和终端绑定限制。质量签署与工时审批需按业务要求由不同人员办理。</p>';
}

function contents(index, appendix) {
    const entry = (id, label, title, page) => ref(id, `<b>${label}</b><span>${title}</span><i></i><strong>${number(page)}</strong>`);
    return heading('阅读导航　/　点击条目跳转', '目录')
        + '<nav>' + entry('roles', '总览', '流程与岗位权限矩阵', 3)
        + chapters.map(c => entry(c.id, number(c.n), c.title, c.start)).join('')
        + entry('issues', '速查', '异常处理与排查索引', index)
        + entry('audit', '附录 A', '全站交互回归与缺陷修复验收摘要', appendix) + '</nav>';
}

function procedure(c) {
    return heading('第 ' + number(c.n) + ' 章　/　操作说明', c.title)
        + `<div class="meta"><div><b>适用岗位</b>${c.role}</div><div><b>入口路径</b><code>/mes/${c.path}</code></div></div>
        <h2>核心操作步骤</h2><ol>${c.steps.map((step, i) => `<li><span>${number(i + 1)}</span>${step}</li>`).join('')}</ol>`
        + (c.modes ? '<h2>五种发运操作</h2>' + table(['场景', '操作与复核重点'], c.modes, 'modes')
            : callout(c.issues))
        + `<div class="guide">${ref(c.id + '-fig-1', '查看关键界面图例　→')}${ref('issues', '异常索引')}${ref('toc', '返回目录')}</div>`;
}

function callout(items) {
    return '<aside><h2>异常处理与排查指南</h2>' + items.map(([key, body]) => `<p><b>${key}</b>　${body}</p>`).join('') + '</aside>';
}

function issuePage(c) {
    return heading('第 17 章　/　发运前复核', '装车与发运的九类拦截')
        + '<p>先核对原装车单、现场实物和当前状态。处理完成后重新读取清单，确认已扫数与实际装载一致。</p>'
        + callout(c.issues.map(([key, body], i) => [number(i + 1) + '　' + key, body]))
        + `<div class="guide">${ref(c.id, '返回五种发运操作')}${ref(c.id + '-fig-1', '查看发运图例　→')}</div>`;
}

function addFigures(c) {
    const queue = [...c.shots];
    let group = 0;
    while (queue.length) {
        const shots = [queue.shift()];
        // Full-page tables can be much taller than the viewport. Give these a sheet of their own.
        const tall = shot => shot.ratio >= 0.6 && shot.ratio < 1.12;
        if (queue.length && !tall(shots[0]) && !tall(queue[0])) shots.push(queue.shift());
        const figures = shots.map(shot => `<figure><div><img alt="${escape(shot.caption)}" src="${shot.source}"></div>
            <figcaption><b>${shot.number}</b>${shot.caption}</figcaption></figure>`);
        addPage(c.id + '-fig-' + (++group), `<div class="plate-title">${ref(c.id, '第 ' + number(c.n) + ' 章　' + c.title)}
            <span>关键界面截图</span></div>${figures.join('')}`, 'plate' + (shots.length === 1 ? ' single' : ''));
    }
}

function issueIndex() {
    return heading('现场速查　/　按现象定位', '异常处理与排查索引')
        + table(['章节', '异常现象与处理主题', '页码'], chapters.map(c => {
            const key = c.modes ? 'shipping-gates' : c.id;
            const topics = c.modes ? '装车错扫、未装齐、余量不足、质量与库存限制、跨销售单等九类拦截'
                : c.issues.map(([title]) => title).join('　/　');
            return [number(c.n), ref(key, topics), ref(key, number(c.issuesPage))];
        }), 'index')
        + '<p class="note">如需升级处理，记录单号、页面、工位、发生时间和提示文字。提供截图前请遮盖个人凭据和敏感资料。</p>';
}

function appendix() {
    const stats = metrics(audit.steps, true);
    const rate = stats.ok === stats.total ? '100%' : (100 * stats.ok / stats.total).toFixed(2) + '%';
    const fatal = audit.fatalErrors?.length ?? 0;
    const rows = chapters.map(c => {
        const s = metrics(audit.steps.filter(step => step.id.startsWith(c.id + '-')));
        return [ref(c.id, number(c.n) + '　' + c.title), s.total, s.ok, s.total - s.ok, s.errors,
            s.samples ? s.layout : '未采集', s.samples ? s.language : '未采集'];
    });
    const covered = rows.filter(row => row[1] && typeof row[5] === 'number').length;
    const clean = !fatal && covered === chapters.length && audit.chapters.length === chapters.length
        && stats.total === stats.ok && !stats.errors && !stats.exceptions && !stats.language && !stats.layout;
    const cards = [
        ['通过率', rate], ['通过 / 步骤', stats.ok + ' / ' + stats.total], ['HTTP 500 及以上', stats.errors],
        ['布局异常', stats.samples ? stats.layout : '未采集'], ['文案异常', stats.samples ? stats.language : '未采集'],
    ];
    return heading('附录 A　/　第二轮验收记录', '全站交互回归与缺陷修复验收摘要')
        + `<p class="summary ${clean ? '' : 'warn'}">${clean ? '步骤通过，未检出服务端、布局或文案异常' : '待复核，请结合本次审计报告查看异常与缺项'}
            <br>${date(audit.finishedAt)}　·　共 ${audit.chapters.length} 章　·　已采集 ${covered} 章　·　${stats.samples} 次页面检查</p>
            <div class="cards">${cards.map(([label, value]) => `<div>${label}<b>${value}</b></div>`).join('')}</div>`
        + table(['章节', '步骤', '通过', '未通过', '5xx', '布局', '文案'], rows, 'stats')
        + `<p class="note">总数包含后台请求，分章表按执行步骤归类。预期拦截按断言结果计入通过。布局统计横向溢出、顶栏换行、损坏图片或弹窗遮挡提示的采样次数，文案统计命中异常文本的采样次数。</p>
           <p class="note">另需核对　非预期 4xx 共 ${stats.client} 次　·　页面脚本异常 ${stats.exceptions} 次　·　无说明的禁用按钮涉及 ${stats.disabled} 次采样　·　运行器错误 ${fatal} 次</p>`;
}

const css = `
    :root { --navy:#0f2740; --teal:#0d9488; --ink:#152d42; --deep:#086963; --rule:#dbe6ec }
    * { box-sizing:border-box; print-color-adjust:exact; -webkit-print-color-adjust:exact }
    body { margin:0; color:var(--ink); font:10.5pt/1.65 ${fonts}; font-variant-numeric:tabular-nums }
    .sheet { width:181mm; height:264mm; break-after:page; position:relative; display:flow-root }
    .sheet:last-child { break-after:auto }
    h1,h2,p,figure,ol { margin:0 }
    a { color:inherit; text-decoration:none }
    h1 { font-size:22pt; line-height:1.38; color:var(--navy); margin:1.5mm 0 5mm }
    .eyebrow { color:var(--deep); font-size:9pt; letter-spacing:.4mm; font-weight:700; border-top:1mm solid var(--teal); padding-top:3mm }
    h2 { color:var(--deep); font-size:13pt; margin:5mm 0 3mm; line-height:1.4 }
    code { font:inherit; font-size:.95em; color:#325071 }
    .note { font-size:9pt; color:#415970; line-height:1.6; margin-top:3mm }
    .meta { padding:3mm 4mm; background:#edf5f8; border-left:1mm solid var(--navy); font-size:10pt }
    .meta b { display:inline-block; width:21mm }
    ol { padding:0; list-style:none }
    li { margin-bottom:2.5mm; position:relative; padding-left:11mm; break-inside:avoid }
    li span { display:block; position:absolute; top:.2mm; left:0; width:8mm; background:#e0f2ef;
        font-size:9pt; font-weight:bold; color:var(--deep); text-align:center; border-radius:1mm }
    aside { background:#fff7eb; border-left:1.2mm solid #ce771f; margin-top:5mm; padding:4mm 5mm; break-inside:avoid }
    aside h2 { color:#864005; margin-top:0 }
    aside p { font-size:10pt; line-height:1.65 }
    aside p+p { margin-top:2mm }
    aside b { color:#864005 }
    .gates aside p { margin:0; padding:3.1mm 0; border-top:1px solid #e9d7bb; font-size:10.5pt }
    .guide { display:flex; gap:8mm; margin-top:5mm; border-top:1px solid var(--rule); padding-top:2mm; font-size:9pt; color:var(--deep) }
    .guide a:first-child { margin-right:auto }
    .compact { font-size:9.7pt; line-height:1.52 }
    .compact h1 { margin-bottom:3mm }
    .compact li { margin-bottom:1.7mm }
    .compact h2 { margin-top:3mm; margin-bottom:2mm }
    .compact aside { margin-top:3mm; padding:3mm 4mm }
    .compact aside h2 { margin-top:0 }
    .compact aside p { font-size:9.5pt; line-height:1.52 }
    .compact.gates aside p { padding-block:2.3mm }
    .compact .guide { margin-top:3mm }
    .compact nav a { padding-block:1.5mm }
    .compact table :is(th,td) { padding-block:1.7mm }
    .compact .stats :is(th,td) { padding-block:1mm }
    .compact figure div { height:104mm }
    .compact.single figure div { height:222mm }
    table { width:100%; border-collapse:collapse; font-size:9.5pt; line-height:1.48 }
    th,td { text-align:left; padding:2.35mm 2.7mm; border-bottom:1px solid var(--rule) }
    th { color:white; background:var(--navy) }
    tbody tr:nth-child(even) { background:#eff5f7 }
    tbody td:first-child { font-weight:600; color:var(--navy) }
    tbody tr { break-inside:avoid }
    .roles { font-size:9pt }
    .roles code { font-size:8.3pt }
    .roles th,.roles td { padding:2.25mm 1.6mm }
    .flow { width:100%; display:block; margin:4mm auto 6mm }
    .modes td:first-child { width:38mm; color:var(--deep) }
    .index td:last-child,.index th:last-child { text-align:right; padding-right:5mm }
    nav a { display:flex; align-items:baseline; gap:4mm; padding:2mm 0; font-size:10pt; line-height:1.5 }
    nav a b { color:var(--deep); width:14mm }
    nav a i { border-top:1px dotted #aabeca; flex:1 }
    nav a strong { color:var(--navy); font-size:10pt }
    nav a:first-child,nav a:nth-last-child(-n+2) { background:#eef6f6; padding-inline:2mm }
    .cover { color:white; background:var(--navy); display:flex; flex-direction:column; padding:12mm 11mm 10mm; border-top:3mm solid var(--teal) }
    .cover-mark { display:flex; align-items:center; gap:2mm; font-size:17pt; font-weight:700 }
    .cover-mark b { color:#5eead4 }
    .cover-mark span { margin-left:auto; font-size:10pt; letter-spacing:1.3mm; color:#ccdde7 }
    .cover svg { margin:17mm 0 12mm; width:100% }
    .cover h1 { color:white; font-size:28pt; line-height:1.45; margin-bottom:4mm }
    .cover-copy p { color:#cbdce5; font-size:12pt }
    .scope { margin-top:10mm; border-left:1.5mm solid #5eead4; padding:2mm 4mm; background:#133955; font-size:11pt }
    .cover-foot { margin-top:auto; border-top:1px solid #568196; padding-top:5mm; color:#d9edf4; line-height:2; font-size:10pt }
    .plate-title { display:flex; align-items:center; justify-content:space-between; font-size:12pt; font-weight:bold;
        border-top:1mm solid var(--teal); padding-top:3mm; margin-bottom:4mm }
    .plate-title span { font-size:9pt; color:var(--deep); font-weight:normal }
    figure { break-inside:avoid; page-break-inside:avoid }
    figure+figure { margin-top:5mm }
    figure div { width:100%; height:108mm; background:#f2f6f9; padding:1mm; border:1px solid #cddde6 }
    .single figure div { height:227mm }
    figure img { width:100%; height:100%; display:block; object-fit:contain }
    figcaption { font-size:9.5pt; margin-top:2mm; color:#2a4256 }
    figcaption b { margin-right:3mm; display:inline-block; color:var(--deep) }
    .summary { padding:2mm 4mm; background:#e8f7f4; color:var(--deep); font-size:9pt }
    .summary.warn { background:#fff7eb; color:#87430c }
    .cards { display:flex; gap:2mm; margin:3mm 0 }
    .cards div { padding:2mm 1mm; text-align:center; background:#eef4f9; font-size:8pt; flex:1 }
    .cards b { display:block; color:var(--navy); font-size:13pt }
    .stats { font-size:8.8pt }
    .stats td,.stats th { padding:1.35mm 2mm }
    .stats td:not(:first-child),.stats th:not(:first-child) { text-align:right }
`;

let pictureCount = 0;
for (const [index, c] of chapters.entries()) {
    c.n = index + 1;
    c.id = 'ch' + number(c.n);
    c.shots = await illustrations(c);
    pictureCount += c.shots.length;
}
addPage('cover', cover(pictureCount), 'cover');
addPage('toc', '');
addPage('roles', matrix());
for (const c of chapters) {
    c.start = addPage(c.id, procedure(c), 'procedure');
    c.issuesPage = c.modes ? addPage('shipping-gates', issuePage(c), 'gates') : c.start;
    addFigures(c);
}
const index = addPage('issues', issueIndex());
const summary = addPage('audit', appendix());
pages[1] = '<section id="toc" class="sheet">' + contents(index, summary) + '</section>';

const running = (position, left, right) => `<div style='font-family:${fonts};font-size:9px;color:#40596e;
    width:100%;margin:0 14mm;display:flex;justify-content:space-between;padding:1.5mm 0;border-${position}:1px solid #cbd8e3'>
    <span>${left}</span><span>${right}</span></div>`;
const htmlPath = join(out, '.manual-render.html');
await writeFile(htmlPath, `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self' data: file:; style-src 'unsafe-inline'">
    <title>${name}</title><style>${css}</style></head><body>${pages.join('')}</body></html>`, { mode: 0o600, flag: 'wx' });
let browser;
try {
    browser = await chromium.launch({ headless: true, args: ['--no-sandbox'] });
    const page = await browser.newPage({ locale: 'zh-CN', viewport: { width: 794, height: 1123 } });
    await page.emulateMedia({ media: 'print' });
    await page.goto('file://' + htmlPath, { waitUntil: 'load', timeout: 120000 });
    const overflow = await page.evaluate(async () => {
        await document.fonts.ready;
        for (const img of document.images) {
            if (!img.complete) {
                try {
                    await img.decode();
                } catch (error) {
                    throw new Error('截图解码失败 ' + img.getAttribute('src') + ' ' + error.message);
                }
            }
            if (!img.complete || !img.naturalWidth) throw new Error('截图加载失败 ' + img.getAttribute('src'));
        }
        // The 181 × 264 mm sheet leaves 1 × 2 mm spare inside the A4 print margins.
        const excess = sheet => Math.max(sheet.scrollHeight - sheet.clientHeight, sheet.scrollWidth - sheet.clientWidth);
        const dense = [...document.querySelectorAll('.sheet')].filter(sheet => excess(sheet) > 0);
        for (const sheet of dense) sheet.classList.add('compact');
        return dense.filter(sheet => excess(sheet) > 2).map(sheet => sheet.id);
    });
    if (overflow.length) throw new Error('以下页面内容超出 A4 版心，请检查中文字体或分页 ' + overflow.join('、'));
    await mkdir(dirname(destination), { recursive: true });
    await page.pdf({
        path: destination, format: 'A4', printBackground: true, displayHeaderFooter: true,
        margin: { top: '15mm', bottom: '16mm', left: '14mm', right: '14mm' },
        headerTemplate: running('bottom', name, '操作与维护　/　第二轮走查版'),
        footerTemplate: running('top', 'OpenMES v2', '第 <span class="pageNumber"></span> 页 / 共 <span class="totalPages"></span> 页'),
    });
    console.log('操作说明书已生成 ' + destination + '　' + pages.length + ' 页　' + pictureCount + ' 幅图');
} finally {
    await Promise.all([browser?.close(), unlink(htmlPath)]);
}
