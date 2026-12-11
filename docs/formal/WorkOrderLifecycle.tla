------------------------- MODULE WorkOrderLifecycle -------------------------
(*
 * OpenMES Layer 4 Formal Specification: Work Order Lifecycle, Stop/Change Control
 *
 * Maps 1:1 to Wave 1 hardened PHP implementation:
 *   - backend/app/Enums/WorkOrderStatus.php
 *   - backend/app/Enums/ChangeRequestStatus.php
 *   - backend/app/Enums/ChangeRequestType.php
 *   - backend/app/Models/WorkOrder.php
 *   - backend/app/Services/WorkOrder/WorkOrderService.php
 *   - backend/app/Services/WorkOrder/WorkOrderStopService.php
 *   - backend/app/Services/WorkOrder/ChangeRequestService.php
 *   - backend/app/Services/WorkOrder/MachineProductionService.php
 *   - backend/app/Services/WorkOrder/BatchService.php
 *   - backend/database/migrations/2026_12_11_010000_add_work_order_state_and_stop_constraints.php
 * Verified by: backend/tests/Feature/WorkOrder/WorkOrderStateMachineInvariantTest.php
 *)
EXTENDS Naturals, FiniteSets

CONSTANTS
    MaxQty,         \* Maximum planned/produced quantity in bounded model (e.g. 2)
    Configs         \* Set of configuration snapshot versions (e.g. {"C1", "C2"})

ASSUME MaxQty \in Nat /\ MaxQty >= 1
ASSUME Configs /= {}

StopSlotIds == {"S1", "S2"}
Statuses == {"PENDING", "ACCEPTED", "IN_PROGRESS", "BLOCKED", "PAUSED", "CHANGE_HOLD", "DONE", "REJECTED", "CANCELLED"}
HeldOrBlockedStatuses == {"PAUSED", "CHANGE_HOLD", "BLOCKED"}
IrreversibleTerminalStatuses == {"REJECTED", "CANCELLED"}
ApplicableCrStatuses == {"PAUSED", "BLOCKED", "CHANGE_HOLD", "PENDING", "ACCEPTED"}
CrStatuses == {"NONE", "DRAFT", "SUBMITTED", "APPROVED", "APPLIED", "REJECTED", "CANCELLED"}
CrTypes == {"NONE", "CHANGE", "CANCEL"}

VARIABLES
    woStatus,                 \* Current WorkOrder.status
    statusBeforeBlock,        \* WorkOrder.status_before_block
    blockingIssue,            \* TRUE iff an open blocking Issue exists (WorkOrder::isBlocked())
    blockingQc,               \* TRUE iff an open blocking QC task exists (QualityControlTask::hasOpenBlockingForBatch())
    plannedStartBlocked,      \* TRUE iff planned_start_at is in the future (WorkOrder::plannedStartBlocker())
    shipped,                  \* TRUE iff goods were shipped/dispatched (WorkOrder::hasShippedOrDispatchedGoods())
    plannedQty,               \* WorkOrder.planned_qty (1..MaxQty)
    producedQty,              \* WorkOrder.produced_qty (0..MaxQty)
    activeConfig,             \* Current committed process_snapshot configuration
    openStopIds,              \* Set of open rows in work_order_stops (WHERE resumed_at IS NULL)
    stopRequiresChange,       \* [StopSlotIds -> BOOLEAN] requires_change flag per stop slot
    crStatus,                 \* Current WorkOrderChangeRequest.status
    crType,                   \* Current WorkOrderChangeRequest.type
    crProposedConfig,         \* Proposed configuration in CR
    crProposedQty,            \* Proposed planned_qty in CR
    crApprovedConfig,         \* Configuration snapshot that received approval ("NONE" if unapproved/voided)
    crApprovedQty,            \* Planned qty that received approval (0 if unapproved/voided)
    crAppliesToOpenStop,      \* TRUE iff the APPLIED CR satisfies applied_at >= stop.stopped_at
    heldBaselineQty,          \* produced_qty photographed at entry to hold/block/terminal state
    lastOutputValid,          \* Auxiliary safety witness: TRUE iff every output increment occurred unheld/unblocked
    everIrreversible,         \* History witness: "NONE", "REJECTED", or "CANCELLED"
    everShippedDone           \* History witness: TRUE if DONE was observed with shipped = TRUE

vars == <<
    woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
    shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
    crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
    crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
>>

TypeOK ==
    /\ woStatus \in Statuses
    /\ statusBeforeBlock \in {"NONE", "PENDING", "ACCEPTED", "IN_PROGRESS"}
    /\ blockingIssue \in BOOLEAN
    /\ blockingQc \in BOOLEAN
    /\ plannedStartBlocked \in BOOLEAN
    /\ shipped \in BOOLEAN
    /\ plannedQty \in 1..MaxQty
    /\ producedQty \in 0..MaxQty
    /\ activeConfig \in Configs
    /\ openStopIds \subseteq StopSlotIds
    /\ stopRequiresChange \in [StopSlotIds -> BOOLEAN]
    /\ crStatus \in CrStatuses
    /\ crType \in CrTypes
    /\ crProposedConfig \in Configs
    /\ crProposedQty \in 1..MaxQty
    /\ crApprovedConfig \in Configs \cup {"NONE"}
    /\ crApprovedQty \in 0..MaxQty
    /\ crAppliesToOpenStop \in BOOLEAN
    /\ heldBaselineQty \in 0..MaxQty
    /\ lastOutputValid \in BOOLEAN
    /\ everIrreversible \in {"NONE", "REJECTED", "CANCELLED"}
    /\ everShippedDone \in BOOLEAN

Init ==
    \E c \in Configs, q \in 1..MaxQty :
        /\ woStatus = "PENDING"
        /\ statusBeforeBlock = "NONE"
        /\ blockingIssue = FALSE
        /\ blockingQc = FALSE
        /\ plannedStartBlocked \in BOOLEAN
        /\ shipped = FALSE
        /\ plannedQty = q
        /\ producedQty = 0
        /\ activeConfig = c
        /\ openStopIds = {}
        /\ stopRequiresChange = [s \in StopSlotIds |-> FALSE]
        /\ crStatus = "NONE"
        /\ crType = "NONE"
        /\ crProposedConfig = c
        /\ crProposedQty = q
        /\ crApprovedConfig = "NONE"
        /\ crApprovedQty = 0
        /\ crAppliesToOpenStop = FALSE
        /\ heldBaselineQty = 0
        /\ lastOutputValid = TRUE
        /\ everIrreversible = "NONE"
        /\ everShippedDone = FALSE

NextStopSlot ==
    IF "S1" \notin openStopIds THEN "S1" ELSE "S2"

NeedsAppliedChange ==
    (woStatus = "CHANGE_HOLD") \/ (\E s \in openStopIds : stopRequiresChange[s])

(* ---- Environment / Auxiliary State Actions ---- *)

PlannedStartArrives ==
    /\ plannedStartBlocked = TRUE
    /\ plannedStartBlocked' = FALSE
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

ToggleBlockingQc ==
    /\ woStatus \notin IrreversibleTerminalStatuses
    /\ blockingQc' = ~blockingQc
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

ShipGoodsWhenDone ==
    /\ woStatus = "DONE"
    /\ shipped = FALSE
    /\ shipped' = TRUE
    /\ everShippedDone' = TRUE
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible
       >>

(* ---- WorkOrderService Lifecycle Actions ---- *)

AcceptOrder ==
    /\ woStatus = "PENDING"
    /\ woStatus' = "ACCEPTED"
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

RejectOrder ==
    /\ woStatus \in {"PENDING", "ACCEPTED"}
    /\ woStatus' = "REJECTED"
    /\ everIrreversible' = "REJECTED"
    /\ heldBaselineQty' = producedQty
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, lastOutputValid, everShippedDone
       >>

PauseOrderDirect ==
    /\ woStatus = "IN_PROGRESS"
    /\ woStatus' = "PAUSED"
    /\ heldBaselineQty' = producedQty
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, lastOutputValid, everIrreversible, everShippedDone
       >>

CompleteOrder ==
    /\ woStatus = "IN_PROGRESS"
    /\ ~plannedStartBlocked
    /\ woStatus' = "DONE"
    /\ everShippedDone' = (everShippedDone \/ shipped)
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible
       >>

ReopenOrder ==
    /\ woStatus = "DONE"
    /\ ~shipped
    /\ ~plannedStartBlocked
    /\ woStatus' = "IN_PROGRESS"
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

CancelOrder(allowChangeHold) ==
    /\ woStatus \in ({"PENDING", "ACCEPTED", "IN_PROGRESS", "BLOCKED", "PAUSED"}
                     \cup (IF allowChangeHold THEN {"CHANGE_HOLD"} ELSE {}))
    /\ woStatus' = "CANCELLED"
    /\ statusBeforeBlock' = "NONE"
    /\ openStopIds' = {}
    /\ stopRequiresChange' = [s \in StopSlotIds |-> FALSE]
    /\ crAppliesToOpenStop' = FALSE
    /\ heldBaselineQty' = producedQty
    /\ everIrreversible' = "CANCELLED"
    \* WorkOrderService::cancelOrderCleanupLocked cancels remaining open change requests
    /\ crStatus' = IF crStatus \in {"DRAFT", "SUBMITTED", "APPROVED"} THEN "CANCELLED" ELSE crStatus
    /\ crApprovedConfig' = IF crStatus \in {"DRAFT", "SUBMITTED", "APPROVED"} THEN "NONE" ELSE crApprovedConfig
    /\ crApprovedQty' = IF crStatus \in {"DRAFT", "SUBMITTED", "APPROVED"} THEN 0 ELSE crApprovedQty
    /\ UNCHANGED <<
        blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, crType, crProposedConfig, crProposedQty,
        lastOutputValid, everShippedDone
       >>

(* ---- Blocking Issue / BatchService::updateWorkOrderStatus ---- *)

RaiseBlockingIssue ==
    /\ blockingIssue = FALSE
    /\ woStatus \in {"PENDING", "ACCEPTED", "IN_PROGRESS"}
    /\ blockingIssue' = TRUE
    /\ statusBeforeBlock' = IF statusBeforeBlock = "NONE" THEN woStatus ELSE statusBeforeBlock
    /\ woStatus' = "BLOCKED"
    /\ heldBaselineQty' = producedQty
    /\ UNCHANGED <<
        blockingQc, plannedStartBlocked, shipped, plannedQty, producedQty,
        activeConfig, openStopIds, stopRequiresChange, crStatus, crType,
        crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, lastOutputValid, everIrreversible, everShippedDone
       >>

ResolveBlockingIssue ==
    /\ blockingIssue = TRUE
    /\ blockingIssue' = FALSE
    \* updateWorkOrderStatus never reverts terminal or held (PAUSED, CHANGE_HOLD) statuses
    /\ IF woStatus = "BLOCKED" THEN
           /\ woStatus' = IF statusBeforeBlock /= "NONE" THEN statusBeforeBlock ELSE "PENDING"
           /\ statusBeforeBlock' = "NONE"
       ELSE
           /\ UNCHANGED <<woStatus, statusBeforeBlock>>
    /\ UNCHANGED <<
        blockingQc, plannedStartBlocked, shipped, plannedQty, producedQty,
        activeConfig, openStopIds, stopRequiresChange, crStatus, crType,
        crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

(* ---- WorkOrderStopService::stop() and resume() ---- *)

StopOperational ==
    /\ woStatus = "IN_PROGRESS"
    /\ openStopIds = {}
    /\ LET slot == NextStopSlot IN
       /\ openStopIds' = {slot}
       /\ stopRequiresChange' = [stopRequiresChange EXCEPT ![slot] = FALSE]
    /\ woStatus' = "PAUSED"
    /\ heldBaselineQty' = producedQty
    /\ crAppliesToOpenStop' = FALSE
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, crStatus, crType,
        crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        lastOutputValid, everIrreversible, everShippedDone
       >>

StopRequiresChange ==
    /\ woStatus = "IN_PROGRESS"
    /\ openStopIds = {}
    /\ LET slot == NextStopSlot IN
       /\ openStopIds' = {slot}
       /\ stopRequiresChange' = [stopRequiresChange EXCEPT ![slot] = TRUE]
    /\ woStatus' = "CHANGE_HOLD"
    /\ heldBaselineQty' = producedQty
    /\ crAppliesToOpenStop' = FALSE
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, crStatus, crType,
        crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        lastOutputValid, everIrreversible, everShippedDone
       >>

UpgradePauseToChangeHold ==
    /\ woStatus = "PAUSED"
    /\ LET slot == NextStopSlot IN
       \* Atomically close existing open stops (closeOpenStopsLocked) before opening new stop
       /\ openStopIds' = {slot}
       /\ stopRequiresChange' = [s \in StopSlotIds |-> IF s = slot THEN TRUE ELSE FALSE]
    /\ woStatus' = "CHANGE_HOLD"
    /\ heldBaselineQty' = producedQty
    /\ crAppliesToOpenStop' = FALSE
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, crStatus, crType,
        crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        lastOutputValid, everIrreversible, everShippedDone
       >>

ResumeFromStop ==
    /\ woStatus \in HeldOrBlockedStatuses
    /\ ~blockingIssue
    /\ ~plannedStartBlocked
    /\ (NeedsAppliedChange => (crStatus = "APPLIED" /\ crAppliesToOpenStop = TRUE))
    /\ openStopIds' = {}
    /\ stopRequiresChange' = [s \in StopSlotIds |-> FALSE]
    /\ crAppliesToOpenStop' = FALSE
    /\ woStatus' = "IN_PROGRESS"
    /\ statusBeforeBlock' = "NONE"
    /\ UNCHANGED <<
        blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig, crStatus, crType,
        crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

(* ---- Production Output (MachineProductionService & BatchService) ---- *)

RecordProductionOutput ==
    /\ woStatus \in {"PENDING", "ACCEPTED", "IN_PROGRESS"}
    /\ ~blockingIssue
    /\ ~blockingQc
    /\ ~plannedStartBlocked
    /\ producedQty < plannedQty
    /\ producedQty' = producedQty + 1
    /\ woStatus' = IF producedQty + 1 >= plannedQty THEN "DONE" ELSE "IN_PROGRESS"
    /\ lastOutputValid' = (lastOutputValid /\ woStatus \in {"PENDING", "ACCEPTED", "IN_PROGRESS"}
                           /\ ~blockingIssue /\ ~blockingQc /\ ~plannedStartBlocked)
    /\ everShippedDone' = (everShippedDone \/ ((producedQty + 1 >= plannedQty) /\ shipped))
    /\ UNCHANGED <<
        statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, activeConfig, openStopIds, stopRequiresChange,
        crStatus, crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, everIrreversible
       >>

(* ---- ChangeRequestService Actions ---- *)

CreateChangeRequest(kind, cfg, qty) ==
    /\ woStatus \notin {"DONE", "REJECTED", "CANCELLED"}
    /\ crStatus \in {"NONE", "APPLIED", "REJECTED", "CANCELLED"}
    /\ kind \in {"CHANGE", "CANCEL"}
    /\ cfg \in Configs
    /\ qty \in 1..MaxQty
    /\ crType' = kind
    /\ crStatus' = "DRAFT"
    /\ crProposedConfig' = cfg
    /\ crProposedQty' = qty
    /\ crApprovedConfig' = "NONE"
    /\ crApprovedQty' = 0
    /\ crAppliesToOpenStop' = FALSE
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

SubmitChangeRequest ==
    /\ crStatus = "DRAFT"
    /\ crStatus' = "SUBMITTED"
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        crAppliesToOpenStop, heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

ReviseFromIntegration(cfg, qty) ==
    /\ crStatus \in {"DRAFT", "SUBMITTED", "APPROVED"}
    /\ crType = "CHANGE"
    /\ cfg \in Configs
    /\ qty \in 1..MaxQty
    \* Revision voids prior approval so unreviewed payload cannot be applied
    /\ crStatus' = "SUBMITTED"
    /\ crProposedConfig' = cfg
    /\ crProposedQty' = qty
    /\ crApprovedConfig' = "NONE"
    /\ crApprovedQty' = 0
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crType, crAppliesToOpenStop, heldBaselineQty, lastOutputValid,
        everIrreversible, everShippedDone
       >>

ApproveChangeRequest ==
    /\ crStatus = "SUBMITTED"
    /\ crStatus' = "APPROVED"
    /\ crApprovedConfig' = crProposedConfig
    /\ crApprovedQty' = crProposedQty
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crType, crProposedConfig, crProposedQty, crAppliesToOpenStop,
        heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

RejectChangeRequest ==
    /\ crStatus = "SUBMITTED"
    /\ crStatus' = "REJECTED"
    /\ crApprovedConfig' = "NONE"
    /\ crApprovedQty' = 0
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crType, crProposedConfig, crProposedQty, crAppliesToOpenStop,
        heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

CancelChangeRequest ==
    /\ crStatus \in {"DRAFT", "SUBMITTED", "APPROVED"}
    /\ crStatus' = "CANCELLED"
    /\ crApprovedConfig' = "NONE"
    /\ crApprovedQty' = 0
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, plannedQty, producedQty, activeConfig, openStopIds, stopRequiresChange,
        crType, crProposedConfig, crProposedQty, crAppliesToOpenStop,
        heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

ApplyChangeRequest ==
    /\ crStatus = "APPROVED"
    /\ crType = "CHANGE"
    /\ woStatus \in ApplicableCrStatuses
    /\ crProposedQty >= producedQty
    /\ activeConfig' = crProposedConfig
    /\ plannedQty' = crProposedQty
    /\ crStatus' = "APPLIED"
    /\ crAppliesToOpenStop' = (openStopIds /= {})
    /\ UNCHANGED <<
        woStatus, statusBeforeBlock, blockingIssue, blockingQc, plannedStartBlocked,
        shipped, producedQty, openStopIds, stopRequiresChange,
        crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        heldBaselineQty, lastOutputValid, everIrreversible, everShippedDone
       >>

ApplyCancellationRequest ==
    /\ crStatus = "APPROVED"
    /\ crType = "CANCEL"
    /\ woStatus \notin {"DONE", "REJECTED", "CANCELLED"}
    /\ woStatus' = "CANCELLED"
    /\ statusBeforeBlock' = "NONE"
    /\ openStopIds' = {}
    /\ stopRequiresChange' = [s \in StopSlotIds |-> FALSE]
    /\ crStatus' = "APPLIED"
    /\ crAppliesToOpenStop' = FALSE
    /\ heldBaselineQty' = producedQty
    /\ everIrreversible' = "CANCELLED"
    /\ UNCHANGED <<
        blockingIssue, blockingQc, plannedStartBlocked, shipped,
        plannedQty, producedQty, activeConfig,
        crType, crProposedConfig, crProposedQty, crApprovedConfig, crApprovedQty,
        lastOutputValid, everShippedDone
       >>

(* ---- Next-State Relation ---- *)

TerminalStutter ==
    /\ woStatus \in IrreversibleTerminalStatuses
    /\ UNCHANGED vars

Next ==
    \/ PlannedStartArrives
    \/ ToggleBlockingQc
    \/ ShipGoodsWhenDone
    \/ AcceptOrder
    \/ RejectOrder
    \/ PauseOrderDirect
    \/ CompleteOrder
    \/ ReopenOrder
    \/ \E allow \in BOOLEAN : CancelOrder(allow)
    \/ RaiseBlockingIssue
    \/ ResolveBlockingIssue
    \/ StopOperational
    \/ StopRequiresChange
    \/ UpgradePauseToChangeHold
    \/ ResumeFromStop
    \/ RecordProductionOutput
    \/ \E kind \in {"CHANGE", "CANCEL"}, cfg \in Configs, q \in 1..MaxQty :
           CreateChangeRequest(kind, cfg, q)
    \/ SubmitChangeRequest
    \/ \E cfg \in Configs, q \in 1..MaxQty : ReviseFromIntegration(cfg, q)
    \/ ApproveChangeRequest
    \/ RejectChangeRequest
    \/ CancelChangeRequest
    \/ ApplyChangeRequest
    \/ ApplyCancellationRequest
    \/ TerminalStutter

(*
 * Fairness for liveness:
 * If an order enters CHANGE_HOLD, the resolution workflow (creating a resolution CR
 * if none is open or cancelling an un-applicable CR, submitting, approving, and
 * applying) or cancelling the order makes progress rather than stuttering forever.
 *)
ResolveInvalidApprovedCr ==
    /\ woStatus = "CHANGE_HOLD"
    /\ crStatus = "APPROVED"
    /\ crType = "CHANGE"
    /\ crProposedQty < producedQty
    /\ CancelChangeRequest

CreateValidHoldCr ==
    /\ woStatus = "CHANGE_HOLD"
    /\ crStatus \in {"NONE", "APPLIED", "REJECTED", "CANCELLED"}
    /\ ~crAppliesToOpenStop
    /\ \E cfg \in Configs : CreateChangeRequest("CHANGE", cfg, MaxQty)

Fairness ==
    /\ SF_vars(CreateValidHoldCr)
    /\ SF_vars(SubmitChangeRequest)
    /\ SF_vars(ApproveChangeRequest)
    /\ SF_vars(ApplyChangeRequest)
    /\ SF_vars(ApplyCancellationRequest)
    /\ SF_vars(ResolveInvalidApprovedCr)
    /\ WF_vars(CancelOrder(TRUE))

Spec == Init /\ [][Next]_vars /\ Fairness

(* ---- Safety Invariants ---- *)

NoOutputUnderHold ==
    /\ lastOutputValid
    /\ (woStatus \in {"PAUSED", "CHANGE_HOLD", "BLOCKED", "REJECTED", "CANCELLED"})
          => (producedQty = heldBaselineQty)

SingleOpenStopInvariant ==
    /\ Cardinality(openStopIds) <= 1
    /\ (woStatus \in {"REJECTED", "CANCELLED"}) => (openStopIds = {})

TerminalIrreversible ==
    /\ (everIrreversible /= "NONE") => (woStatus = everIrreversible)
    /\ everShippedDone => (woStatus = "DONE")

ApprovedChangeEquivalence ==
    /\ (crStatus = "APPROVED" /\ crType = "CHANGE")
          => (crApprovedConfig = crProposedConfig /\ crApprovedQty = crProposedQty)
    /\ (crStatus = "APPLIED" /\ crType = "CHANGE")
          => (activeConfig = crApprovedConfig /\ plannedQty = crApprovedQty /\ plannedQty >= producedQty)
    /\ (crStatus = "APPLIED" /\ crType = "CANCEL")
          => (woStatus = "CANCELLED")

(* ---- Temporal Safety & Liveness Properties ---- *)

TerminalIrreversibleTemporal ==
    /\ [][ (woStatus \in IrreversibleTerminalStatuses) => (woStatus' = woStatus) ]_vars
    /\ [][ (woStatus = "DONE" /\ shipped) => (woStatus' = "DONE") ]_vars

ChangeHoldCanResolveOrCancel ==
    (woStatus = "CHANGE_HOLD") ~>
        ((crStatus = "APPLIED" /\ crAppliesToOpenStop) \/ (woStatus = "CANCELLED"))

=============================================================================
