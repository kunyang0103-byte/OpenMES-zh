# OpenMES Layer 4 形式化规约与 TLC 模型校验指南

本目录存放 OpenMES 第一波（Wave 1）核心状态机、并发控制、账本守恒与分布式同步协议的 **Layer 4 TLA+ 形式化规约（`.tla`）与 TLC 模型校验配置（`.cfg`）**。

每一份规约均直接依据后端 Laravel 服务、数据库迁移约束、前端 JS 运行时与对应不变式测试逐行抽象，用于在有限状态空间内通过 **TLC** 对并发交错、异常中断、重连乱序与故障恢复执行穷举式状态空间验证。

---

## 一、规约总览与 1:1 映射矩阵

| 规约模块 | 覆盖的核心源码（Wave 1 加固实现） | 数据库约束迁移 | 对应的自动化不变式测试 | 核心安全不变式（`INVARIANT`）与时序/活性属性（`PROPERTY`） |
|---|---|---|---|---|
| [WorkOrderLifecycle.tla](./WorkOrderLifecycle.tla)<br>[WorkOrderLifecycle.cfg](./WorkOrderLifecycle.cfg) | `backend/app/Enums/WorkOrderStatus.php`<br>`backend/app/Enums/ChangeRequestStatus.php`<br>`backend/app/Enums/ChangeRequestType.php`<br>`backend/app/Models/WorkOrder.php`<br>`backend/app/Services/WorkOrder/WorkOrderService.php`<br>`backend/app/Services/WorkOrder/ChangeRequestService.php`<br>`backend/app/Services/WorkOrder/MachineProductionService.php`<br>`backend/app/Services/WorkOrder/BatchService.php`<br>`backend/app/Services/WorkOrder/WorkOrderStopService.php` | `2026_12_11_010000_add_work_order_state_and_stop_constraints.php` | `backend/tests/Feature/WorkOrder/WorkOrderStateMachineInvariantTest.php`<br>`backend/tests/Feature/WorkOrder/WorkOrderOutputLedgerTest.php` | 安全：`NoOutputUnderHold`、`SingleOpenStopInvariant`、`TerminalIrreversible`、`ApprovedChangeEquivalence`<br>时序/活性：`TerminalIrreversibleTemporal`、`ChangeHoldCanResolveOrCancel` |
| [SerialUnitQualityAndShippingGate.tla](./SerialUnitQualityAndShippingGate.tla)<br>[SerialUnitQualityAndShippingGate.cfg](./SerialUnitQualityAndShippingGate.cfg) | `backend/app/Services/Execution/UnitQualityService.php`<br>`backend/app/Services/Execution/BadPartWorkflowService.php`<br>`backend/app/Services/Execution/FinishedGoodsService.php`<br>`backend/app/Services/Execution/SalesDispatchService.php`<br>`backend/app/Services/Execution/Execution.php`<br>`backend/app/Services/Logistics/ShipmentLoadingService.php`<br>`backend/app/Enums/PalletStatus.php`<br>`backend/app/Models/Pallet.php` | `2026_12_11_020000_add_pallet_and_rework_state_constraints.php` | `backend/tests/Feature/Production/ExecutionQualityPalletGateTest.php`<br>`backend/tests/Feature/BadPartClosedLoopTest.php`<br>`backend/tests/Feature/Quality/PalletQualityTest.php` | 安全：`FqcRequiresCleanQualityAndBadPart`、`PalletShipGateMonotonicity`、`SingleOpenReworkInvariant`<br>时序：`PalletShippedIrreversibleTemporal` |
| [InventoryLedgerConservation.tla](./InventoryLedgerConservation.tla)<br>[InventoryLedgerConservation.cfg](./InventoryLedgerConservation.cfg) | `backend/app/Services/Material/StockMovementService.php`<br>`backend/app/Services/Warehouse/StockDocumentService.php`<br>`backend/app/Services/Warehouse/WarehouseStockService.php`<br>`backend/app/Services/Warehouse/WorkOrderStockDocumentService.php`<br>`backend/app/Services/Material/MaterialAllocationService.php`<br>`backend/app/Services/Production/PalletBackflushService.php`<br>`backend/app/Services/Execution/MaterialHandoffService.php` | `2026_12_11_030000_harden_inventory_ledger_precision_and_uniqueness.php` | `backend/tests/Feature/Warehouse/InventoryConservationInvariantTest.php`<br>`backend/tests/Feature/Warehouse/StockDocumentServiceTest.php`<br>`backend/tests/Unit/Services/StockMovementServiceTest.php`<br>`backend/tests/Unit/Services/PalletBackflushServiceTest.php` | 安全：`GlobalLedgerConservation`、`NonNegativeReleasedLot`、`ConsumptionModeExclusive`、`PostReverseIdentity` |
| [RealtimeCollectionSync.tla](./RealtimeCollectionSync.tla)<br>[RealtimeCollectionSync.cfg](./RealtimeCollectionSync.cfg) | `backend/app/Http/Controllers/Api/CollectionController.php`<br>`backend/app/Events/CollectionChanged.php`<br>`backend/app/Sync/CollectionBroadcaster.php`<br>`backend/resources/js/lib/realtimeCollection.js`<br>`backend/resources/js/lib/sharedChannels.js` | `2026_12_11_050000_add_sync_seq_and_outbox_hardening.php` | `backend/resources/js/lib/realtimeCollection.test.js`<br>`backend/resources/js/lib/sharedChannels.test.js`<br>`backend/tests/Feature/Sync/SyncAndOutboxProtocolTest.php` | 安全：`MonotonicClientVersion`、`SharedChannelRefCountSafe`<br>时序/活性：`MonotonicClientVersionTemporal`、`EventualConvergence` |
| [FiniteScheduleConcurrency.tla](./FiniteScheduleConcurrency.tla)<br>[FiniteScheduleConcurrency.cfg](./FiniteScheduleConcurrency.cfg) | `backend/app/Services/Schedule/Finite/ScheduleSimulationService.php`<br>`backend/app/Services/Schedule/Finite/FiniteScheduler.php`<br>`backend/app/Services/Schedule/SchedulePlannerService.php`<br>`backend/app/Services/Schedule/QualityHolds.php`<br>`backend/app/Models/WorkOrderPlacement.php` | — | `backend/tests/Feature/Schedule/FiniteScheduleLinearizationTest.php`<br>`backend/tests/Feature/Schedule/Finite/ScheduleSimulationServiceTest.php`<br>`backend/tests/Feature/Schedule/Finite/QualityHoldSchedulingTest.php` | 安全：`NoWorkstationOrLineOverlap`、`HoldAndMaterialSoundness`、`SerializedCommit` |
| [TransactionalWebhookOutbox.tla](./TransactionalWebhookOutbox.tla)<br>[TransactionalWebhookOutbox.cfg](./TransactionalWebhookOutbox.cfg) | `backend/app/Services/Webhooks/WebhookDispatcher.php`<br>`backend/app/Jobs/DeliverWebhookJob.php`<br>`backend/app/Console/Commands/SweepPendingWebhooksCommand.php`<br>`backend/app/Models/WebhookDelivery.php` | `2026_12_11_050000_add_sync_seq_and_outbox_hardening.php` | `backend/tests/Feature/Sync/SyncAndOutboxProtocolTest.php`<br>`backend/tests/Feature/Webhooks/WebhookDeliveryTest.php` | 安全：`OutboxCommitAtomicity`、`MutualExclusionClaim`<br>活性：`EventualDeliveryOrFailure` |

---

## 二、环境准备与 TLC 运行命令

### 1. 工具依赖

- **Java 运行时**：OpenJDK 17 或 21+（可通过 `java -version` 确认）。
- **TLA+ 工具包**：`tla2tools.jar`（来自官方 [tlaplus/tlaplus](https://github.com/tlaplus/tlaplus/releases) 发行版）或已安装到 `PATH` 的 `tlc` 包装命令。

> 建议运行时通过 `-metadir /tmp/tlc-meta` 将 TLC 状态队列与指纹临时文件输出到系统临时目录，并加上 `-cleanup -noGenerateSpecTE`，避免在 `docs/formal/` 下产生 `states/` 等运行产物。

### 2. 单独校验各规约的精确命令

若系统已直接配置 `tlc` 命令：

```bash
tlc -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta -config docs/formal/WorkOrderLifecycle.cfg docs/formal/WorkOrderLifecycle.tla
tlc -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta -config docs/formal/SerialUnitQualityAndShippingGate.cfg docs/formal/SerialUnitQualityAndShippingGate.tla
tlc -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta -config docs/formal/InventoryLedgerConservation.cfg docs/formal/InventoryLedgerConservation.tla
tlc -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta -config docs/formal/RealtimeCollectionSync.cfg docs/formal/RealtimeCollectionSync.tla
tlc -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta -config docs/formal/FiniteScheduleConcurrency.cfg docs/formal/FiniteScheduleConcurrency.tla
tlc -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta -config docs/formal/TransactionalWebhookOutbox.cfg docs/formal/TransactionalWebhookOutbox.tla
```

若通过 `java -cp` 直接调用 `tla2tools.jar`：

```bash
TLA_JAR=/path/to/tla2tools.jar
mkdir -p /tmp/tlc-meta

for spec in \
  WorkOrderLifecycle \
  SerialUnitQualityAndShippingGate \
  InventoryLedgerConservation \
  RealtimeCollectionSync \
  FiniteScheduleConcurrency \
  TransactionalWebhookOutbox
do
  echo "=== Running TLC for ${spec} ==="
  java -XX:+UseParallelGC -cp "${TLA_JAR}" tlc2.TLC \
    -workers auto -cleanup -noGenerateSpecTE -metadir /tmp/tlc-meta \
    -config "docs/formal/${spec}.cfg" \
    "docs/formal/${spec}.tla"
done
```

---

## 三、各规约详细说明与代码映射

### 1. `WorkOrderLifecycle.{tla,cfg}` — 工单生命周期、停线与受控工程变更

- **对应源码**：
  - 状态枚举与迁移矩阵：`WorkOrderStatus`（9 种状态：`PENDING`、`ACCEPTED`、`IN_PROGRESS`、`BLOCKED`、`PAUSED`、`CHANGE_HOLD`、`DONE`、`REJECTED`、`CANCELLED`），`ChangeRequestStatus`、`ChangeRequestType`。
  - 服务实现：`WorkOrderService::applyTransitionLocked()`、`closeOpenStopsLocked()`、`cancelOrderCleanupLocked()`；`WorkOrderStopService::stop()`、`resume()`、`resolveChangeRequest()`；`ChangeRequestService::create()`、`submit()`、`reviseFromIntegration()`、`approve()`、`reject()`、`cancel()`、`apply()`、`applyCancellation()`；`MachineProductionService::recordGoodCount()`、`recordAbsoluteCount()`、`isBlockedForOutput()`；`BatchService::startStep()`、`recordQuantity()`、`recordMachinePass()`、`updateWorkOrderStatus()`。
  - 数据库约束：`2026_12_11_010000` 迁移新增的 `work_order_stops_one_open_per_order_unique` 部分唯一索引（`WHERE resumed_at IS NULL`）以及 `work_orders_status_check`、`batches_status_check`、`issues_status_check`。
- **模型要点**：
  - `openStopIds` 模拟同一工单上 `resumed_at IS NULL` 的停线集合；`UpgradePauseToChangeHold` 镜像 `WorkOrderStopService::stop()` 在同一事务内先调用 `closeOpenStopsLocked()` 再写入新 `requires_change=TRUE` 停线记录的原子语义。
  - `crAppliesToOpenStop` 镜像 `WorkOrderStopService::resolveChangeRequest()` 中 `$changeRequest->applied_at >= $stop->stopped_at` 校验，确保历史已生效变更单不能用于解锁后续新触发的 `CHANGE_HOLD`。
  - `ReviseFromIntegration` 镜像 ERP 改版时清除原审批（`approved_by_id = NULL`、退回 `SUBMITTED`），防止旧审批被错误应用到新提案内容。
- **验证性质**：
  - `NoOutputUnderHold`：在 `PAUSED`、`CHANGE_HOLD`、`BLOCKED`、`REJECTED`、`CANCELLED` 或存在阻塞质量任务/未到计划开工时间时，报工与设备计数均严格禁止递增 `producedQty`。
  - `SingleOpenStopInvariant`：任何可达状态中最多存在一条未闭环停线记录，且终态 `REJECTED` / `CANCELLED` 无未闭环停线。
  - `TerminalIrreversible` & `TerminalIrreversibleTemporal`：`REJECTED`、`CANCELLED` 永不可逆；`DONE` 在已发运（`shipped = TRUE`）后亦不可逆。
  - `ApprovedChangeEquivalence`：处于 `APPLIED` 的 `CHANGE` 变更单对应的工单当前配置与批准时版本、计划数量完全一致，且 `plannedQty >= producedQty`。
  - `ChangeHoldCanResolveOrCancel`：在公平性假设下，满足 `CHANGE_HOLD ~> ((crStatus = "APPLIED" /\ crAppliesToOpenStop) \/ woStatus = "CANCELLED")`，即变更冻结状态绝不会产生永久死锁。

---

### 2. `SerialUnitQualityAndShippingGate.{tla,cfg}` — 逐台质量检验、不良件闭环与托盘发运门禁

- **对应源码**：
  - `UnitQualityService`：`ipqc()`、`holdProcessInspection()`、`finishSignature()`、`openRework()`、`repair()`、`capture()`、`signFinal()`，以及 `applyHold()` / `invalidateRework()` 对 `execution_cards.fqc_at` 的自动清零。
  - `BadPartWorkflowService`：6 步闭环（`registered -> quarantined -> reissued -> reinstalled -> closed` / `cancelled`）与 `assertNoOpenCases()`。
  - `FinishedGoodsService`：`assertPackable()`、`store()`、`validateDocument()`、`assertStored()`。
  - `PalletStatus` & `Pallet`：`Open` / `Closed` / `Shipped` 状态转换矩阵（禁止直接新建 `Shipped`、禁止 `Open -> Shipped`、允许非发运托盘 `Closed -> Open` 重开、`Shipped` 不可逆）、`recomputeQualityStatus()` 以及 `Pallet::saving()` 校验装车单与禁用/报废整机阻断。
  - `SalesDispatchService` & `ShipmentLoadingService::confirm()`：`assertShippingDocument()`、`reason()`（内部调用 `FinishedGoodsService::assertStored()` 复核 `fqc_at` 与未闭环不良件）与 `issue()`。
- **模型要点**：
  - 采用双单件集合 `Units = {U1, U2}`（配合 `SYMMETRY Symmetry`），同时建模**单台冻结**（`unitHold`）、**整批 IPQC 冻结**（`batchHold` 与 `assertBatchHoldReleasable()` 的全批返工与周期一致性校验）、**物料批次质量停用**（`unitMaterialHold`）、**逐台返工单唯一性**（`execution_reworks_open_card_unique`）以及**坏件 6 步闭环**。
  - 精确捕捉到：即使单件已完成 FQC 与入库，只要后续再次触发 `RaiseUnitHold` / `RaiseBatchIpqcHold`，`applyHold()` 会清空 `fqc_at` 并置为 `blocked`，随后即便仅解除冻结而未重签 FQC，发运确认流程中的 `SalesDispatchService::reason()` -> `FinishedGoodsService::assertStored()` 仍会拦截发运，必须重新签放行 `SignFinalFqc` 后才能通过发运门禁。
- **验证性质**：
  - `FqcRequiresCleanQualityAndBadPart`：所有有效 FQC 放行签名均在无冻结、无未关闭返工、无未关闭不良件处置单且检验结果为 `pass` 时授予；已发运整机必持有有效 `fqc_at`。
  - `PalletShipGateMonotonicity` & `PalletShippedIrreversibleTemporal`：托盘永不可直接创建为 `shipped`；一旦 `shipped` 永不可回退；且 `palletStatus = "shipped"` 蕴含 `palletQualityStatus = "pass"`、存在已过账销售出库凭证（`unitDispatchDocPosted`）、不存在 `blocked` / `scrapped` / 物料停用 / 未闭环不良件整机。
  - `SingleOpenReworkInvariant`：存在未关闭返工单的整机处于 `blocked` 或 `scrapped` 状态，且不可保留有效 `fqc_at`。

---

### 3. `InventoryLedgerConservation.{tla,cfg}` — 三层库存账本守恒、四位小数精度与消耗模式互斥

- **对应源码**：
  - `StockMovementService::record()`：`affects_global` 标记（区分全局库存在库变动与仅库位调整）及四舍五入至小数点后 4 位。
  - `StockDocumentService`：`createDraft()`、`post()`、`cancel()`、`applyLine()`、`adjustLot()`、`guardNegativeStock()`、`lockEntitiesForDocument()`；`WarehouseStockService::adjust()`；`WorkOrderStockDocumentService`（`source_key` 幂等与 `booked_at_source` 防重复扣减）。
  - `MaterialAllocationService`、`PalletBackflushService`、`MaterialHandoffService`：`work_orders.consumption_mode`（`allocation` / `backflush` / `execution_handoff`）排他互斥与同工单自动领料单冲突检查。
  - 迁移 `2026_12_11_030000`：`numeric(18,4)` 字段精度、`affects_global` 索引、`stock_documents_source_key_unique` 部分唯一索引及 `work_orders_consumption_mode_check`。
- **模型要点**：
  - 全部数量以 **十万分位整数（`decimilliunits`，$1 = 10000$，如 `1234` 表示 `0.1234`）** 精确建模，彻底消除浮点误差。
  - 显式建模 `blockNegativeStock = TRUE` 与 `FALSE` 两种工厂配置：关闭负库存拦截时允许超发形成负数（**无任何 `max(0)` 截断**），`adjustLot` 自动将 `released` 批次置为 `consumed`；冲销 `CancelDoc` 时按 `-1` 精确反向叠加并可恢复 `released` 状态。
  - `CanonicalOrderForDoc` 与 `IsStrictlyIncreasingRanks` 验证加锁顺序严格遵循 `WO -> DOC -> MAT -> LOT -> WH_BULK -> WH_LOT`。
- **验证性质**：
  - `GlobalLedgerConservation`：`materials.stock_quantity` 恒等于 `SUM(stock_movements.quantity WHERE affects_global = TRUE)`，且与各已过账单据净影响、预分配、倒冲之和严格相等；库位净变动恒等于 `affects_global = FALSE` 账本累计与库位明细变动之和。
  - `NonNegativeReleasedLot`：任何处于 `released` 状态的批次均满足 `lotQty > 0`；开启 `blockNegativeStock` 时全局、分仓、批次余额均非负。
  - `ConsumptionModeExclusive`：同一工单至多锁死为一种消耗模式，且至多存在一张有效自动源单（`woAutoIssueCount <= 1`）。
  - `PostReverseIdentity`：对任意单据执行 `Draft -> Posted -> Cancelled` 后，该单据对全局库存、分仓库存与批次可用量的净贡献严格归零（`docAppliedNet[d] = 0`），冲销草稿不影响任何库存，重复过账/重复冲销幂等。

---

### 4. `RealtimeCollectionSync.{tla,cfg}` — Reverb 增量与快照单调水位线同步协议

- **对应源码**：
  - 服务端：`CollectionController::index()`（在执行快照查询前先读取 `CollectionBroadcaster::currentSequence()` 作为 `watermarkSeq`）、`CollectionChanged` 事件、`CollectionBroadcaster::safeBroadcast()`（在 `DB::afterCommit()` 内分配单调 `nextSequence()`，回滚事务不递增序列号也不发射增量）。
  - 前端：`realtimeCollection.js`（先订阅后拉取快照的 `buffering` 缓冲机制、`inFlight` 与 `pendingReload` 重连合并、`generation` 代际淘汰、`applySnapshot` 与 `applyDelta` 的 `watermarkSeq` / `rowSeqs` 单调保护、有序重放 `seq > appliedWatermark` 的缓冲增量）、`sharedChannels.js`（引用计数管理，避免旧集合在 `gcTime` 销毁时误退订仍在使用的频道）。
- **验证性质**：
  - `MonotonicClientVersion` & `MonotonicClientVersionTemporal`：客户端 `lastWatermarkSeq` 与逐行 `clientRowSeq[k]` 严格单调不减且永不超过服务端已提交序列号 `serverSeq`；只要 `clientRowSeq[k] >= serverRowSeq[k]`，客户端行数据与服务端权威行数据完全一致（不会因慢响应快照回退或复活已删除行）。
  - `SharedChannelRefCountSafe`：只要主集合仍在订阅中，即便并发挂载的同频道集合卸载（Inertia 跳转过渡期），引用计数仍保持 `>= 1`，不会提前退订频道。
  - `EventualConvergence`：在服务端事务结束及短暂断线重连恢复后，客户端集合最终与服务端权威状态一致：`<>[](\A k \in Keys : clientRows[k] = serverRow[k] /\ clientRowSeq[k] >= serverRowSeq[k])`。

---

### 5. `FiniteScheduleConcurrency.{tla,cfg}` — 有限产能排程并发、指纹失效与咨询锁串行提交

- **对应源码**：
  - `ScheduleSimulationService`：`generate()`、`apply()`（获取 PostgreSQL 租户级事务咨询锁 `acquireTenantLock()`，锁内重载草稿并调用 `staleReasonFor()` 与 `validateNoApplyConflicts()`）、`overrideWorkstation()`（检查 `stationBusy()`、跨线阻塞与额外粗排程）。
  - `FiniteScheduler`：`inputsFingerprint()`（内容摘要而非仅秒级时间戳）、质量冻结与物料齐套约束。
  - `QualityHolds` & `WorkOrderPlacement`：未解除质量冻结工单与跨线额外排程段（`WorkOrderPlacement`）的冲突与指纹联动。
- **模型要点**：
  - 将 `ScheduleSimulationService::apply()` 拆分为 `BeginApplyDraft`（获取租户锁）与 `CommitApplyDraft` / `AbortApplyDraft`（在锁内重验状态、`inputsFingerprint`、冲突与齐套/冻结门禁），与并发的 `ToggleQualityHold`、`ToggleMaterialOk`、增删 `WorkOrderPlacement`、`GenerateDraft`、`OverrideCommittedWorkstation` 全交错执行。
- **验证性质**：
  - `NoWorkstationOrLineOverlap`：任意两个已提交排程工单不会在同一时间槽占用同一工位，也不会与外部工单的 `WorkOrderPlacement` 产线粗排程发生时间冲突。
  - `HoldAndMaterialSoundness`：草稿生成阶段与 `CommitApplyDraft` 提交阶段均严格保证已排入工单既无质量冻结也满足物料齐套，同秒内的冻结或缺料变更会立即令 `draftInputsValid` 失效从而阻断旧草稿提交。
  - `SerializedCommit`：任意时刻至多一个草稿持有租户提交锁，且任一草稿至多被应用一次（`appliedCount[d] <= 1`）。

---

### 6. `TransactionalWebhookOutbox.{tla,cfg}` — 事务型 Webhook 发件箱与崩溃恢复闭环

- **对应源码**：
  - `WebhookDispatcher::dispatch()`：在业务数据库事务**内部**持久化 `WebhookDelivery(status = 'pending')`，仅在 `DB::afterCommit()` 中投递 `DeliverWebhookJob`。
  - `DeliverWebhookJob::handle()`：原子条件抢占 `WHERE id = ? AND status = 'pending' -> 'delivering'`；校验激活状态、API Key 与 `WebhookUrlGuard::safeTarget()`；按退避重试直至 `success` 或达到上限转入 `failed`。
  - `SweepPendingWebhooksCommand`（`webhooks:sweep-pending`）：回收因 Worker 崩溃滞留超时的 `delivering` 认领（重置回 `pending`）并补派因崩溃或队列故障遗漏的 `pending` 记录。
- **验证性质**：
  - `OutboxCommitAtomicity`：业务实体与发件箱记录同生共灭；未提交或已回滚事务绝不会生成残留发件箱记录或触发队列派发与 HTTP 请求。
  - `MutualExclusionClaim`：多 Worker 并发消费（含重复派发队列消息）时，同一时刻至多有一个活跃 Worker 持有 `delivering` 认领，且成功投递次数 `httpSuccessCount <= 1`。
  - `EventualDeliveryOrFailure`：`(txStatus = "COMMITTED") ~> (outboxStatus \in {"success", "failed"})`——即便发生 `afterCommit` 派发丢失或 Worker 在持有 `delivering` 期间崩溃，扫表命令与重试机制也保证最终收敛至终态 `success` 或 `failed`。

---

## 四、本轮 TLC 穷举校验基线记录（TLC2 Version 2026.12.06）

| 规约 | 生成状态数（States Generated） | 不同状态数（Distinct States） | 搜索深度 | 耗时 | 结果 |
|---|---|---|---|---|---|
| `WorkOrderLifecycle` | 85,892 | 10,676 | 13 | 2s | 0 errors |
| `SerialUnitQualityAndShippingGate` | 35,724,374 | 3,344,075 | 39 | 2m 16s | 0 errors |
| `InventoryLedgerConservation` | 24,331,090 | 2,838,048 | 12 | 38s | 0 errors |
| `RealtimeCollectionSync` | 1,574,645 | 381,992 | 21 | 18s | 0 errors |
| `FiniteScheduleConcurrency` | 6,851,021 | 1,260,601 | 18 | 14s | 0 errors |
| `TransactionalWebhookOutbox` | 549 | 224 | 17 | <1s | 0 errors |

