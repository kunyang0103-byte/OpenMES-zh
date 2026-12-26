# OpenMES 个人业务助理

用钉钉本人私聊查询生产、采购和质量进度。OpenClaw 负责选择角色和调用 35 个工具，Python 服务负责取数、确认与投递。主动哨兵独立运行，正常时静默，发现异常才发一张卡。哨兵不调用模型。

```mermaid
flowchart LR
    U[本人钉钉私聊] --> C[钉钉连接器]
    subgraph LAN[受控业务网络]
      C --> A[总管 / 生产 / 采购 / 质量]
      A <--> L[内网兼容模型网关]
      A --> M[生产工具 16]
      A --> B[采购工具 12]
      A --> X[跨系统与确认工具 7]
      M <--> MES[OpenMES]
      B <--> BOM[bom-final]
      X <--> MES
      X <--> BOM
      M --> G[(本机待办与审计)]
      B --> G
      X <--> G
      MES -->|签名通知| W[事件接收器]
      H[定时巡检] --> MES
      H --> BOM
      W --> D[(告警冷却表)]
      H --> D
      D --> P[钉钉卡片与文件客户端]
      M --> P
      B --> P
      X --> P
    end
    P --> U
```

## 上线前确认边界

- **模型数据不出内网的前提**是内网推理、内网日志、受控网络出口以及没有外发的上游转发。先审查模型地址、路由、留存策略和出站白名单。初始化仅保留选定的提供方，关闭模型回退。脚本不会验证某个域名实际属于企业内网。
- 钉钉是独立的数据出口。用户消息、卡片、业务文件与确认操作会经过钉钉。未获批准的字段和文件不要发送。若所有业务数据均禁止外传，请勿接入钉钉。外网模型仅用于隔离的开发环境、测试机器人和模拟数据。切勿复用生产账号、工作区、状态库或历史会话。
- 每套实例只服务一人。使用独立系统账号、最小权限的生产访问令牌、采购账号和钉钉应用。生产侧需启用 `/api/v1/agent/*` 及相应业务接口。采购侧需允许登录来源和所需动作。专职角色的工具清单限制模型可调用的功能，最终权限由业务系统校验。
- 在钉钉申请机器人单聊、流式连接、卡片创建投放和更新、文件上传与机器人发文件权限，接收人使用连接器可信事件中的员工标识。启用前实测白名单外账号与群聊被拒绝。连接器用传统回复模式并隐藏元数据，业务卡片由客户端直接构造，无需导入自定义卡片模板。

## 安装与一键初始化

以下以 Linux、Python 3.12 及以上、OpenClaw 2026.12.17 和钉钉连接器 0.8.27 为例。在本目录操作。使用独立的 OpenClaw 用户目录，先安装与系统兼容且已修补的 Node.js。若已有网关，先备份并检查现有配置、工作区和插件注册信息。

```bash
umask 077
python3 -m venv "$HOME/.venvs/personal-agent"
. "$HOME/.venvs/personal-agent/bin/activate"
python3 -m pip install .
openclaw plugins install @dingtalk-real-ai/dingtalk-connector@0.8.27 --pin
mkdir -p "$HOME/.config/personal-agent"
install -m 600 .env.example "$HOME/.config/personal-agent/settings.env"
```

只在首次安装时复制示例。用受控编辑器或密钥管理器填入仓库外的 `settings.env`。不要把值放入命令参数、聊天、仓库或终端日志。建议将网关、巡检与接收器所需的变量分别注入各自服务。

| 配置组 | 填写说明 |
| --- | --- |
| 生产 | `OPENMES_BASE_URL` 填根地址，`OPENMES_API_TOKEN` 填本人受限令牌。客户端会自行添加业务路径。 |
| 采购 | `BOM_FINAL_BASE_URL`、`BOM_FINAL_USERNAME`、`BOM_FINAL_PASSWORD` 必填。`BOM_FINAL_ORIGIN` 默认同根地址。先完成首次改密。 |
| 钉钉 | `DINGTALK_CLIENT_ID`、`DINGTALK_CLIENT_SECRET`、`DINGTALK_OWNER_USER_ID` 必填。`DINGTALK_DIRECT_CONNECT=true` 表示客户端忽略环境代理。 |
| 内网模型 | 默认 `PERSONAL_AGENT_MODEL_PROFILE=intranet`。设置 `INTRANET_MODEL_BASE_URL`、`INTRANET_MODEL_API_KEY` 和 `INTRANET_MODEL_ID`。选择支持工具调用的 OpenAI 兼容聊天模型。 |
| 开发模型 | 显式设置 `PERSONAL_AGENT_MODEL_PROFILE=development` 并填写 `DEVELOPMENT_MODEL_BASE_URL`、`DEVELOPMENT_MODEL_API_KEY`、`DEVELOPMENT_MODEL_ID`。业务根地址及采购来源限本机回环模拟服务。 |
| 状态与时限 | `PERSONAL_AGENT_DB_PATH` 默认 `~/.local/share/openmes-personal-agent/state.sqlite3`。使用仓库外的本机文件，目录权限 0700，库权限 0600。`PERSONAL_AGENT_HTTP_TIMEOUT` 默认 20 秒。 |
| 网关认证 | `OPENCLAW_GATEWAY_TOKEN` 为空时初始化随机生成，覆盖时会轮换。网关只监听本机回环。 |

地址使用 HTTPS，仅本机回环允许 HTTP。模型地址需带网关要求的版本前缀。文件格式为每行一个 `KEY=value`，支持成对单引号或双引号、独占一行的注释，不执行命令或变量替换。环境变量覆盖文件值。以下操作中不要开启命令跟踪。

```bash
python3 openclaw/scripts/bootstrap_openclaw.py --env-file "$HOME/.config/personal-agent/settings.env" --dry-run
python3 openclaw/scripts/bootstrap_openclaw.py --env-file "$HOME/.config/personal-agent/settings.env"
openclaw config validate --json
```

也可通过进程环境提供全部参数并省略 `--env-file`。预检只输出脱敏摘要。默认写入 `~/.openclaw/openclaw.json`，`--output` 可指定仓库外的独立目标。配置所在目录的 `workspaces/{main,mes,procurement,quality}` 各有 `SOUL.md`，三个专职角色另有各自的 `AGENTS.md`。配置和人设文件均以 0600 写入。配置含明文凭据，禁止分享。已有文件默认拒绝覆盖，安装插件若已创建配置，先用独立目标生成并审核差异，确认可整套替换后再加 `--overwrite`。脚本不会合并历史配置、启动或重启服务。

确保**网关服务自己的** `PATH` 首先找到上面虚拟环境的 `python3`。改用自定义输出时，将 `OPENCLAW_CONFIG_PATH` 指向生成的文件。按环境的服务管理方式启动网关，首次可前台检查，另开终端验证工具发现。

```bash
openclaw gateway
```

```bash
openclaw mcp doctor openmes --probe
openclaw mcp doctor bom-final --probe
openclaw mcp doctor cross-domain --probe
```

三项探测确认工具服务可启动。再以测试账号逐个检查只读查询、本人收卡和取消待办。探测通过不代表业务账号已获授权。可参阅 [OpenClaw 配置](https://docs.openclaw.ai/gateway/configuration)、[多角色路由](https://docs.openclaw.ai/concepts/multi-agent)、[工具服务接入](https://docs.openclaw.ai/tools/mcp)及[钉钉插件配置定义](https://github.com/DingTalk-Real-AI/dingtalk-openclaw-connector/blob/main/src/config/schema.ts)。

## 本人私聊与确认闸门

默认由总管接收消息。别名后加空格，每条消息选一个角色，避免多人重复回卡。试发以下只读问题。

- `@总管 哪些物料已发货但还没查到入库？`
- `@MES 当前有哪些欠料申请等我审批？`
- `@采购 最近的供应商数据是否过期？`
- `@质量 哪些首件或巡检还没处理？`

先给结论，再给最多三个短要点。工具已送卡时不再复述。缺失数据、过期快照和同物料推测必须说明范围。模型不得根据聊天文字自行认定操作者身份。

1. 欠料决定、合同确认、合规函下载先准备再确认。准备结果仅表示已创建待办，卡片只发本人。驳回欠料必须有原因。要改业务字段请取消后重新预览。
2. 本人核对后在两小时内确认或取消。连接器须把已验证的操作者、待办标识、对应决定的口令送到正确工具。安装后先验证按钮回调链路。本套件没有提供通用的钉钉回调转发服务，按钮未接通时可在可信本人私聊中回复卡上对应口令。多个待办不能唯一定位时先澄清。
3. 闸门核对本人身份、决定、口令、有效期和待办状态，合同与合规函另核对预览摘要。单次领取后执行并留审计。失败或超时可能已在远端生效，先查上游记录，禁止自动重放。通用表单和审批卡只记录反馈。
4. 文件直发仅限本人明确索取。生产报告、出库单、备料清单、序列号标签和送货单导出不经过上述持久化审批。送货单无单号时可能取号，先核对明细并取得明确指令。没有回执不能承诺送达。不代签、不支付、不止付、不代为放行。

## 主动哨兵

这两个独立进程通过环境变量读取配置。初始化脚本的 `--env-file` 不会为它们设置环境。部署时用服务管理器的 `EnvironmentFile=` 指向仓库外的受限文件，或通过密钥管理器注入所需变量。二者均需钉钉三个必填变量和相同的状态库路径。直接设置钉钉变量，避免依赖旧渠道名的配置回读。回环联调专用的 `DINGTALK_API_BASE` 会改变鉴权和投递目标，生产环境请留空。

### 即时事件

1. 将 OpenMES 出站订阅密钥单独注入 `OPENMES_WEBHOOK_SECRET`。接收器只需该密钥、接收人和钉钉配置，不需要业务登录凭据。先在回环上启动，再由受限的 HTTPS 反向代理转发，限制来源、频率和请求大小。示例端口仅用于本机演示。

```bash
python3 -m personal_agent.sentinel.webhook_server --host 127.0.0.1 --port 8788
curl --fail http://127.0.0.1:8788/health
```

2. 在 OpenMES 配置可达的代理入口，路径为 `POST /webhooks/openmes`，不得将回环地址注册为出站目标。私网地址须由管理员在 Webhook 网络允许列表中授权。代理保持原始请求体和签名头，禁止记录正文或认证信息。健康检查仅返回 `{"ok": true}`，不验证下游权限。
3. 默认同时订阅 `quality_issue.created`、`issue.created`、`work_order.status_changed` 和 `shipment.confirmed`。`SENTINEL_OPENMES_EVENTS` 用英文逗号分隔，必须与实际订阅一致。工单问题会同时产生两类事件，双订阅时只发质量版。仅订阅简版时要从列表移除质量版。忽略低优先级、已解决问题、正常工单流转及无差异装车。只提醒受阻、暂停、变更暂挂、驳回、取消及装车差异。
4. 默认校验 `X-OpenMES-Timestamp` 的 Unix 秒数，容差前后 300 秒。`X-OpenMES-Signature` 等于 `sha256=` 加上用订阅密钥对“时间戳字节 + 点号 + 原始正文”计算的 HMAC-SHA256 小写十六进制。以签名体中的 `event` 和 `data` 为准。仅对后端明确配置旧签名的独立订阅设置 `SENTINEL_LEGACY_SIGNATURE=true`。旧版只签正文，无法验证时间戳新鲜度，建议迁回默认模式。
5. 成功返回 200，降噪和冷却返回 202，缺密钥或验签失败返回 401，格式错误返回 400，超过 1 MiB 返回 413，投递未确认返回 503。后端对非成功响应会重试。注意后端单次投递超时为 10 秒，请为钉钉鉴权和投递留足时间并监控积压。

### 静默巡检

定时任务和常驻模式二选一。使用已注入环境的同一 Python 环境，切勿将密钥写入定时任务命令。

```bash
python3 -m personal_agent.sentinel.heartbeat_runner --once
python3 -m personal_agent.sentinel.heartbeat_runner --daemon --interval 1800
```

单次模式适合 cron，正常退出码为 0，有子项失败或投递失败为 1。常驻模式每轮结束后等待指定秒数。上游错误仅记录项目名，继续检查其他项。无红线时即使有权限错误也不发卡，务必独立监控退出码和日志。

| 范围 | 命中条件 |
| --- | --- |
| 生产与质量 | 生产根地址与令牌齐备才启用。待审批欠料、可处理的首件或巡检、已逾期或七日内到期的校准任一非零。全局预警按后端返回的 `total` 判定，含未结异常、维护、设备离线、逾期或受阻工单等，需相应角色。 |
| 采购范围 | 采购根地址、账号及密码齐备才启用。优先显式指定 `SENTINEL_BOM_ENTITIES`，多个主体用英文逗号分隔。留空则从可见项目提取，未识别主体时仅查采集及全局同步。 |
| 同步与采集 | 检查停用计划、失败或受阻的任务、最新同步失败和当前供应商批次过期。采集及同步权限返回 403 时跳过。`SENTINEL_SRM_MAX_AGE_HOURS` 默认 36 小时，优先使用采集时间，无时区时间按上海时间解析。 |
| 供应商门户 | 待核送货、发票及合规回传按订单分类计项，不计全部可见订单。多个分类可能涉及同一订单。 |
| 应付风险 | 未标记处理的应付逾期至少 7 天、逾期且单笔大额或已标高风险时提醒。今天至未来 3 天含边界的单笔大额也提醒。`SENTINEL_OVERDUE_DAYS`、`SENTINEL_DUE_SOON_DAYS`、`SENTINEL_LARGE_AMOUNT` 默认分别为 7、3、100000。按原币逐笔比较，不换汇、不合计跨币种金额。请按业务口径调整。 |

巡检一次至多一张卡，同类合并，按严重度显示前三类。`SENTINEL_COOLDOWN_SECONDS` 默认 3600 秒。事件按类型与业务对象冷却，巡检按整体异常指纹冷却。冷却到期或数量、状态等有效内容变化时重新通知，时间戳变化不会单独触发。仅确认投递后记账。并发控制使用本机文件锁，不支持多主机共享文件系统。钉钉已接收但回执丢失或本地记账失败时仍可能重复投递。

## 35 个 MCP 工具速查

下表使用服务原始工具名。OpenClaw 展示时可能加上服务名前缀。详细入参以服务的 `tools/list` 为准。

### openmes · 16 个

| 工具 | 用途与关键输入 |
| --- | --- |
| `openmes_work_orders` | 工单列表、按编号查详情或排程看板 |
| `openmes_order_readiness` | 按工单查齐套和缺口 |
| `openmes_pending_shortages` | 本人可审批的欠料申请，支持分页 |
| `openmes_lineside_summary` | 线边仓目录、库存和项目余料，明细需仓库或产线 |
| `openmes_vouchers` | 发料单查询及明细 |
| `openmes_quality_overview` | 质量汇总、冻结、检验、异常与批号影响 |
| `openmes_ipqc_queue` | 首件及过程巡检队列，默认可处理项 |
| `openmes_bad_parts` | 按状态或关键词查不良件 |
| `openmes_trace_search` | 按序列号、批号、工单或单元编号追溯 |
| `openmes_lot_genealogy` | 批次正反向谱系与装机去向 |
| `openmes_oee_downtime` | 产线设备效率和停机时段 |
| `openmes_alerts_and_calibration` | 预警、数量和校准到期 |
| `openmes_team_day` | 按日期查班组工作 |
| `openmes_send_factory_test_report_pdf` | 按序列号发送出厂检测报告 PDF |
| `openmes_send_voucher_pdf` | 按发料单发送出库单或备料清单 PDF |
| `openmes_prepare_shortage_decision` | 准备批准或驳回欠料，驳回须有原因 |

### bom-final · 12 个

| 工具 | 用途与关键输入 |
| --- | --- |
| `bom_projects_and_coverage` | 授权项目、覆盖、漏单对照和看板 |
| `bom_inbox_and_shortages` | 本人采购待办、项目工作队列及未下单项 |
| `bom_orders_and_srm` | 按主体核查订单、供应商跟踪、到货和历史价格 |
| `bom_cost_down_and_prices` | 降本范围、分组统计与目标价 |
| `bom_budget_and_invoices` | 月预算、每日应付、入库未付及发票 |
| `bom_supplier_portal_and_sync` | 门户待办、送货申报、同步历史及采集情况 |
| `bom_rd_tc_progress_and_diff` | 研发需求进展、物料清单及舱型快照差异 |
| `bom_parse_supplier_quote` | 按项目与物料解析报价文本，不保存 |
| `bom_send_sn_label_pdf` | 发送指定序列号的标签 PDF |
| `bom_send_delivery_note_xlsx` | 生成并发送有条码的送货单，需批次及行明细，可能取号 |
| `bom_prepare_contract_confirmation` | 按主体和订单键预览合同，确认后获取 RTF |
| `bom_prepare_compliance_letter` | 选定请购行与供应商，预览合规函后确认获取 RTF |

### cross-domain · 7 个

| 工具 | 用途与关键输入 |
| --- | --- |
| `cross_material_lifecycle` | 核对物料采购、到货、待检、余料及发料缺口 |
| `cross_quality_containment_impact` | 追溯批次或序列号，筛出应付复核项，不执行止付 |
| `cross_delivery_reconcile` | 按主体与送货信息核对申报、收料及待检 |
| `dingtalk_send_interactive_card` | 向本人发送预警、摘要或反馈卡，通用卡无业务写权限 |
| `gate_list_pending` | 本人待办摘要，不含口令或完整业务载荷 |
| `gate_commit_pending_action` | 仅凭可信本人事件、待办标识和对应确认口令提交 |
| `gate_cancel_pending_action` | 以对应取消口令关闭待办并保留审计 |

## 离线验收与排障

从仓库根目录执行定向检查。测试仅使用合成数据、临时文件和本机回环服务。

```bash
python3 -m pip install './personal-agent[test]'
python3 -m pytest -q personal-agent/tests/test_sentinel.py
```

- 工具缺失时先核查网关进程使用的 Python 环境、服务名和角色清单。配置预检不会验证真实服务连通性。
- 收不到事件时依次核查代理原始正文、时钟、订阅密钥、事件列表、后端队列与冷却记录。不要在排障中输出签名、正文或整份配置。
- 卡片无响应时先确认应用权限、接收人及回调绑定。写入结果不明时核查待办审计、业务记录和钉钉回执，保留原状态库，禁止通过清库重新执行。
