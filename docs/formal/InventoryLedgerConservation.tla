-------------------- MODULE InventoryLedgerConservation --------------------
(*
 * OpenMES Layer 4 Formal Specification: 3-Layer Inventory Ledger Conservation,
 * Precision (Decimilliunits = 10^-4), Exact Reversal, Canonical Lock Order,
 * and Consumption Mode Mutual Exclusion
 *
 * Maps 1:1 to Wave 1 hardened PHP implementation:
 *   - backend/app/Services/Material/StockMovementService.php
 *   - backend/app/Services/Warehouse/StockDocumentService.php
 *   - backend/app/Services/Warehouse/WarehouseStockService.php
 *   - backend/app/Services/Warehouse/WorkOrderStockDocumentService.php
 *   - backend/app/Services/Material/MaterialAllocationService.php
 *   - backend/app/Services/Production/PalletBackflushService.php
 *   - backend/app/Services/Execution/MaterialHandoffService.php
 *   - backend/database/migrations/2026_12_11_030000_harden_inventory_ledger_precision_and_uniqueness.php
 * Verified by: backend/tests/Feature/Warehouse/InventoryConservationInvariantTest.php
 *)
EXTENDS Integers, Sequences, FiniteSets

CONSTANTS
    Lots,           \* MaterialLot IDs in warehouse, e.g. {L1, L2}
    Docs,           \* StockDocument slots, e.g. {D1, D2}
    InitLotQty,     \* Initial quantity per lot in decimilliunits (e.g. 10000 = 1.0000)
    QtyChoices      \* Allowed 4-decimal line quantities in decimilliunits, e.g. {1234, 15000}

ASSUME Lots /= {}
ASSUME Docs /= {}
ASSUME InitLotQty \in Int /\ InitLotQty > 0
ASSUME \A q \in QtyChoices : q \in Int /\ q > 0

(*
 * Scale: 1 unit = 10,000 decimilliunits (numeric(18,4) in PostgreSQL).
 * Initial global stock equals the sum of initial lot quantities in the warehouse.
 *)
InitGlobalStock == Cardinality(Lots) * InitLotQty

LotStatuses == {"released", "consumed", "quarantine"}
DocStatuses == {"NONE", "DRAFT", "POSTED", "CANCELLED"}
ConsumptionModes == {"NULL", "allocation", "backflush", "execution_handoff"}

(*
 * Canonical lock order in StockDocumentService::lockEntitiesForDocument():
 *   1: WorkOrder -> 2: StockDocument -> 3: Material -> 4: MaterialLot (sorted)
 *   -> 5: WarehouseStock bulk (lot=0) -> 6: WarehouseStock lot (sorted)
 *)
LockRank(tag) ==
    CASE tag = "WO"      -> 1
      [] tag = "DOC"     -> 2
      [] tag = "MAT"     -> 3
      [] tag = "LOT"     -> 4
      [] tag = "WH_BULK" -> 5
      [] tag = "WH_LOT"  -> 6
      [] OTHER           -> 99

CanonicalOrderForDoc(hasWo) ==
    IF hasWo THEN <<"WO", "DOC", "MAT", "LOT", "WH_BULK", "WH_LOT">>
    ELSE <<"DOC", "MAT", "LOT", "WH_BULK", "WH_LOT">>

IsStrictlyIncreasingRanks(seq) ==
    \A i \in 1..(Len(seq) - 1) : LockRank(seq[i]) < LockRank(seq[i + 1])

RECURSIVE SumOver(_, _)
SumOver(S, f) ==
    IF S = {} THEN 0
    ELSE LET x == CHOOSE y \in S : TRUE IN f[x] + SumOver(S \ {x}, f)

VARIABLES
    blockNegativeStock,   \* system_settings.block_negative_stock
    globalStock,          \* materials.stock_quantity (decimilliunits)
    reservedQty,          \* materials.reserved_quantity (decimilliunits)
    whBulkQty,            \* warehouse_stocks.quantity where material_lot_id IS NULL
    whLotQty,             \* [Lots -> Int] warehouse_stocks.quantity per lot
    lotQty,               \* [Lots -> Int] material_lots.quantity_available
    lotStatus,            \* [Lots -> LotStatuses]
    lotStopped,           \* [Lots -> BOOLEAN] MaterialLotStopService::isStopped()
    lotExpired,           \* [Lots -> BOOLEAN] MaterialLot::isExpired()
    ledgerGlobalSum,      \* SUM(stock_movements.quantity WHERE affects_global = TRUE)
    ledgerLocationSum,    \* SUM(stock_movements.quantity WHERE affects_global = FALSE)
    locDeltaByLot,        \* [Lots -> Int] cumulative location-only delta per lot
    locMovedCount,        \* 0..2 bound on location-only movements
    docStatus,            \* [Docs -> DocStatuses]
    docDir,               \* [Docs -> {-1, 1}] (-1 = issue, +1 = receipt)
    docQty,               \* [Docs -> QtyChoices]
    docLot,               \* [Docs -> Lots]
    docBookedAtSource,    \* [Docs -> BOOLEAN] booked_at_source flag
    docIsAutoSource,      \* [Docs -> BOOLEAN] whether created with work-order source_key
    docAppliedNet,        \* [Docs -> Int] cumulative net delta applied by doc to global/wh/lot
    woMode,               \* work_orders.consumption_mode
    woAutoIssueCount,     \* Count of active auto-generated issue docs (source_key uniqueness)
    woAllocNet,           \* Net global delta from MaterialAllocationService (allocation)
    woBackflushNet,       \* Net global delta from PalletBackflushService (backflush)
    woHandoffActive,      \* TRUE iff MaterialHandoffService (execution_handoff) has executed
    lockOrderValid        \* Witness that lockEntitiesForDocument uses strict canonical order

vars == <<
    blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
    lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
    locDeltaByLot, locMovedCount, docStatus, docDir, docQty, docLot,
    docBookedAtSource, docIsAutoSource, docAppliedNet, woMode, woAutoIssueCount,
    woAllocNet, woBackflushNet, woHandoffActive, lockOrderValid
>>

TypeOK ==
    /\ blockNegativeStock \in BOOLEAN
    /\ globalStock \in Int
    /\ reservedQty \in Int /\ reservedQty >= 0
    /\ whBulkQty \in Int
    /\ whLotQty \in [Lots -> Int]
    /\ lotQty \in [Lots -> Int]
    /\ lotStatus \in [Lots -> LotStatuses]
    /\ lotStopped \in [Lots -> BOOLEAN]
    /\ lotExpired \in [Lots -> BOOLEAN]
    /\ ledgerGlobalSum \in Int
    /\ ledgerLocationSum \in Int
    /\ locDeltaByLot \in [Lots -> Int]
    /\ locMovedCount \in 0..2
    /\ docStatus \in [Docs -> DocStatuses]
    /\ docDir \in [Docs -> {-1, 1}]
    /\ docQty \in [Docs -> QtyChoices]
    /\ docLot \in [Docs -> Lots]
    /\ docBookedAtSource \in [Docs -> BOOLEAN]
    /\ docIsAutoSource \in [Docs -> BOOLEAN]
    /\ docAppliedNet \in [Docs -> Int]
    /\ woMode \in ConsumptionModes
    /\ woAutoIssueCount \in 0..2
    /\ woAllocNet \in Int
    /\ woBackflushNet \in Int
    /\ woHandoffActive \in BOOLEAN
    /\ lockOrderValid \in BOOLEAN

Init ==
    /\ blockNegativeStock \in BOOLEAN
    /\ globalStock = InitGlobalStock
    /\ reservedQty = 0
    /\ whBulkQty = InitGlobalStock
    /\ whLotQty = [l \in Lots |-> InitLotQty]
    /\ lotQty = [l \in Lots |-> InitLotQty]
    /\ lotStatus = [l \in Lots |-> "released"]
    /\ lotStopped = [l \in Lots |-> FALSE]
    /\ lotExpired = [l \in Lots |-> FALSE]
    /\ ledgerGlobalSum = InitGlobalStock
    /\ ledgerLocationSum = 0
    /\ locDeltaByLot = [l \in Lots |-> 0]
    /\ locMovedCount = 0
    /\ docStatus = [d \in Docs |-> "NONE"]
    /\ docDir = [d \in Docs |-> -1]
    /\ docQty = [d \in Docs |-> CHOOSE q \in QtyChoices : TRUE]
    /\ docLot = [d \in Docs |-> CHOOSE l \in Lots : TRUE]
    /\ docBookedAtSource = [d \in Docs |-> FALSE]
    /\ docIsAutoSource = [d \in Docs |-> FALSE]
    /\ docAppliedNet = [d \in Docs |-> 0]
    /\ woMode = "NULL"
    /\ woAutoIssueCount = 0
    /\ woAllocNet = 0
    /\ woBackflushNet = 0
    /\ woHandoffActive = FALSE
    /\ lockOrderValid = TRUE

(* ---- Lot Status Transition Helper (StockDocumentService::adjustLot) ---- *)

UpdatedLotStatus(oldStatus, newQty) ==
    IF newQty <= 0 /\ oldStatus = "released" THEN "consumed"
    ELSE IF newQty > 0 /\ oldStatus = "consumed" THEN "released"
    ELSE oldStatus

(* ---- StockDocumentService Actions ---- *)

CreateDraftDoc(d, dir, qty, lot) ==
    /\ docStatus[d] = "NONE"
    /\ dir \in {-1, 1}
    /\ qty \in QtyChoices
    /\ lot \in Lots
    /\ docStatus' = [docStatus EXCEPT ![d] = "DRAFT"]
    /\ docDir' = [docDir EXCEPT ![d] = dir]
    /\ docQty' = [docQty EXCEPT ![d] = qty]
    /\ docLot' = [docLot EXCEPT ![d] = lot]
    /\ docBookedAtSource' = [docBookedAtSource EXCEPT ![d] = FALSE]
    /\ docIsAutoSource' = [docIsAutoSource EXCEPT ![d] = FALSE]
    /\ UNCHANGED <<
        blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
        lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
        locDeltaByLot, locMovedCount, docAppliedNet, woMode, woAutoIssueCount,
        woAllocNet, woBackflushNet, woHandoffActive, lockOrderValid
       >>

CreateAutoWorkOrderIssueDoc(d, qty, lot) ==
    /\ docStatus[d] = "NONE"
    /\ woMode /= "execution_handoff"
    /\ woAutoIssueCount = 0
    /\ qty \in QtyChoices
    /\ lot \in Lots
    /\ docStatus' = [docStatus EXCEPT ![d] = "DRAFT"]
    /\ docDir' = [docDir EXCEPT ![d] = -1]
    /\ docQty' = [docQty EXCEPT ![d] = qty]
    /\ docLot' = [docLot EXCEPT ![d] = lot]
    /\ docBookedAtSource' = [docBookedAtSource EXCEPT ![d] = (woMode \in {"allocation", "backflush"})]
    /\ docIsAutoSource' = [docIsAutoSource EXCEPT ![d] = TRUE]
    /\ woAutoIssueCount' = woAutoIssueCount + 1
    /\ UNCHANGED <<
        blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
        lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
        locDeltaByLot, locMovedCount, docAppliedNet, woMode, woAllocNet,
        woBackflushNet, woHandoffActive, lockOrderValid
       >>

PostDoc(d) ==
    /\ docStatus[d] = "DRAFT"
    /\ IF docBookedAtSource[d] THEN
           /\ docStatus' = [docStatus EXCEPT ![d] = "POSTED"]
           /\ lockOrderValid' = (lockOrderValid /\ IsStrictlyIncreasingRanks(CanonicalOrderForDoc(docIsAutoSource[d])))
           /\ UNCHANGED <<
                blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
                lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
                locDeltaByLot, locMovedCount, docDir, docQty, docLot, docBookedAtSource,
                docIsAutoSource, docAppliedNet, woMode, woAutoIssueCount, woAllocNet,
                woBackflushNet, woHandoffActive
               >>
       ELSE
           LET signed == docDir[d] * docQty[d]
               lot == docLot[d]
               issuing == signed < 0
               newGlobal == globalStock + signed
               newWhBulk == whBulkQty + signed
               newWhLot == whLotQty[lot] + signed
               newLot == lotQty[lot] + signed
           IN
           /\ issuing =>
                  /\ lotStatus[lot] = "released"
                  /\ ~lotStopped[lot]
                  /\ ~lotExpired[lot]
                  /\ (blockNegativeStock =>
                         (newLot >= 0 /\ newWhLot >= 0 /\ newWhBulk >= 0 /\ newGlobal >= 0))
           /\ globalStock' = newGlobal
           /\ whBulkQty' = newWhBulk
           /\ whLotQty' = [whLotQty EXCEPT ![lot] = newWhLot]
           /\ lotQty' = [lotQty EXCEPT ![lot] = newLot]
           /\ lotStatus' = [lotStatus EXCEPT ![lot] = UpdatedLotStatus(lotStatus[lot], newLot)]
           /\ ledgerGlobalSum' = ledgerGlobalSum + signed
           /\ docStatus' = [docStatus EXCEPT ![d] = "POSTED"]
           /\ docAppliedNet' = [docAppliedNet EXCEPT ![d] = docAppliedNet[d] + signed]
           /\ lockOrderValid' = (lockOrderValid /\ IsStrictlyIncreasingRanks(CanonicalOrderForDoc(docIsAutoSource[d])))
           /\ UNCHANGED <<
                blockNegativeStock, reservedQty, lotStopped, lotExpired,
                ledgerLocationSum, locDeltaByLot, locMovedCount, docDir, docQty, docLot,
                docBookedAtSource, docIsAutoSource, woMode, woAutoIssueCount,
                woAllocNet, woBackflushNet, woHandoffActive
               >>

PostDocIdempotent(d) ==
    /\ docStatus[d] = "POSTED"
    /\ UNCHANGED vars

CancelDoc(d) ==
    /\ docStatus[d] \in {"DRAFT", "POSTED"}
    /\ IF docStatus[d] = "DRAFT" THEN
           /\ docStatus' = [docStatus EXCEPT ![d] = "CANCELLED"]
           /\ woAutoIssueCount' = IF docIsAutoSource[d] THEN woAutoIssueCount - 1 ELSE woAutoIssueCount
           /\ UNCHANGED <<
                blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
                lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
                locDeltaByLot, locMovedCount, docDir, docQty, docLot, docBookedAtSource,
                docIsAutoSource, docAppliedNet, woMode, woAllocNet, woBackflushNet,
                woHandoffActive, lockOrderValid
               >>
       ELSE IF docBookedAtSource[d] THEN
           /\ docStatus' = [docStatus EXCEPT ![d] = "CANCELLED"]
           /\ woAutoIssueCount' = IF docIsAutoSource[d] THEN woAutoIssueCount - 1 ELSE woAutoIssueCount
           /\ UNCHANGED <<
                blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
                lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
                locDeltaByLot, locMovedCount, docDir, docQty, docLot, docBookedAtSource,
                docIsAutoSource, docAppliedNet, woMode, woAllocNet, woBackflushNet,
                woHandoffActive, lockOrderValid
               >>
       ELSE
           LET rev == -1 * docDir[d] * docQty[d]
               lot == docLot[d]
               issuing == rev < 0
               newGlobal == globalStock + rev
               newWhBulk == whBulkQty + rev
               newWhLot == whLotQty[lot] + rev
               newLot == lotQty[lot] + rev
           IN
           /\ (issuing /\ blockNegativeStock) =>
                  (newLot >= 0 /\ newWhLot >= 0 /\ newWhBulk >= 0 /\ newGlobal >= 0)
           /\ globalStock' = newGlobal
           /\ whBulkQty' = newWhBulk
           /\ whLotQty' = [whLotQty EXCEPT ![lot] = newWhLot]
           /\ lotQty' = [lotQty EXCEPT ![lot] = newLot]
           /\ lotStatus' = [lotStatus EXCEPT ![lot] = UpdatedLotStatus(lotStatus[lot], newLot)]
           /\ ledgerGlobalSum' = ledgerGlobalSum + rev
           /\ docStatus' = [docStatus EXCEPT ![d] = "CANCELLED"]
           /\ docAppliedNet' = [docAppliedNet EXCEPT ![d] = docAppliedNet[d] + rev]
           /\ woAutoIssueCount' = IF docIsAutoSource[d] THEN woAutoIssueCount - 1 ELSE woAutoIssueCount
           /\ lockOrderValid' = (lockOrderValid /\ IsStrictlyIncreasingRanks(CanonicalOrderForDoc(docIsAutoSource[d])))
           /\ UNCHANGED <<
                blockNegativeStock, reservedQty, lotStopped, lotExpired,
                ledgerLocationSum, locDeltaByLot, locMovedCount, docDir, docQty, docLot,
                docBookedAtSource, docIsAutoSource, woMode, woAllocNet, woBackflushNet,
                woHandoffActive
               >>

CancelDocIdempotent(d) ==
    /\ docStatus[d] = "CANCELLED"
    /\ UNCHANGED vars

(* ---- Location-only StockMovement (adjustGlobal = FALSE) ---- *)

RecordLocationOnlyMovement(lot, qty) ==
    /\ locMovedCount < 2
    /\ qty \in QtyChoices
    /\ lot \in Lots
    /\ ~blockNegativeStock \/ (whBulkQty - qty >= 0 /\ whLotQty[lot] - qty >= 0)
    /\ whBulkQty' = whBulkQty - qty
    /\ whLotQty' = [whLotQty EXCEPT ![lot] = whLotQty[lot] - qty]
    /\ ledgerLocationSum' = ledgerLocationSum - qty
    /\ locDeltaByLot' = [locDeltaByLot EXCEPT ![lot] = locDeltaByLot[lot] - qty]
    /\ locMovedCount' = locMovedCount + 1
    /\ UNCHANGED <<
        blockNegativeStock, globalStock, reservedQty, lotQty, lotStatus,
        lotStopped, lotExpired, ledgerGlobalSum, docStatus, docDir, docQty, docLot,
        docBookedAtSource, docIsAutoSource, docAppliedNet, woMode, woAutoIssueCount,
        woAllocNet, woBackflushNet, woHandoffActive, lockOrderValid
       >>

(* ---- Consumption Mode Mutual Exclusion Actions ---- *)

AllocateForWorkOrder(qty) ==
    /\ qty \in QtyChoices
    /\ woAllocNet = 0
    /\ (woMode = "NULL" \/ woMode = "allocation")
    /\ (woMode = "NULL") => (woAutoIssueCount = 0)
    /\ blockNegativeStock => (globalStock - qty >= 0)
    /\ woMode' = "allocation"
    /\ globalStock' = globalStock - qty
    /\ reservedQty' = reservedQty + qty
    /\ ledgerGlobalSum' = ledgerGlobalSum - qty
    /\ woAllocNet' = woAllocNet - qty
    /\ UNCHANGED <<
        blockNegativeStock, whBulkQty, whLotQty, lotQty, lotStatus,
        lotStopped, lotExpired, ledgerLocationSum, locDeltaByLot, locMovedCount,
        docStatus, docDir, docQty, docLot, docBookedAtSource, docIsAutoSource,
        docAppliedNet, woAutoIssueCount, woBackflushNet, woHandoffActive, lockOrderValid
       >>

BackflushForPallet(qty) ==
    /\ qty \in QtyChoices
    /\ woBackflushNet = 0
    /\ (woMode = "NULL" \/ woMode = "backflush")
    /\ (woMode = "NULL") => (woAutoIssueCount = 0)
    /\ blockNegativeStock => (globalStock - qty >= 0 /\ whBulkQty - qty >= 0)
    /\ woMode' = "backflush"
    /\ globalStock' = globalStock - qty
    /\ whBulkQty' = whBulkQty - qty
    /\ ledgerGlobalSum' = ledgerGlobalSum - qty
    /\ woBackflushNet' = woBackflushNet - qty
    /\ UNCHANGED <<
        blockNegativeStock, reservedQty, whLotQty, lotQty, lotStatus,
        lotStopped, lotExpired, ledgerLocationSum, locDeltaByLot, locMovedCount,
        docStatus, docDir, docQty, docLot, docBookedAtSource, docIsAutoSource,
        docAppliedNet, woAutoIssueCount, woAllocNet, woHandoffActive, lockOrderValid
       >>

StartExecutionHandoff ==
    /\ ~woHandoffActive
    /\ (woMode = "NULL" \/ woMode = "execution_handoff")
    /\ (woMode = "NULL") => (woAutoIssueCount = 0)
    /\ woMode' = "execution_handoff"
    /\ woHandoffActive' = TRUE
    /\ UNCHANGED <<
        blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
        lotStatus, lotStopped, lotExpired, ledgerGlobalSum, ledgerLocationSum,
        locDeltaByLot, locMovedCount, docStatus, docDir, docQty, docLot,
        docBookedAtSource, docIsAutoSource, docAppliedNet, woAutoIssueCount,
        woAllocNet, woBackflushNet, lockOrderValid
       >>

(* ---- Quality Lot Stop & Expiry Environment ---- *)

ToggleLotStop(lot) ==
    /\ lotStopped' = [lotStopped EXCEPT ![lot] = ~lotStopped[lot]]
    /\ UNCHANGED <<
        blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
        lotStatus, lotExpired, ledgerGlobalSum, ledgerLocationSum,
        locDeltaByLot, locMovedCount, docStatus, docDir, docQty, docLot,
        docBookedAtSource, docIsAutoSource, docAppliedNet, woMode, woAutoIssueCount,
        woAllocNet, woBackflushNet, woHandoffActive, lockOrderValid
       >>

ExpireLot(lot) ==
    /\ ~lotExpired[lot]
    /\ lotExpired' = [lotExpired EXCEPT ![lot] = TRUE]
    /\ UNCHANGED <<
        blockNegativeStock, globalStock, reservedQty, whBulkQty, whLotQty, lotQty,
        lotStatus, lotStopped, ledgerGlobalSum, ledgerLocationSum,
        locDeltaByLot, locMovedCount, docStatus, docDir, docQty, docLot,
        docBookedAtSource, docIsAutoSource, docAppliedNet, woMode, woAutoIssueCount,
        woAllocNet, woBackflushNet, woHandoffActive, lockOrderValid
       >>

Next ==
    \/ \E d \in Docs, dir \in {-1, 1}, qty \in QtyChoices, lot \in Lots :
           CreateDraftDoc(d, dir, qty, lot)
    \/ \E d \in Docs, qty \in QtyChoices, lot \in Lots :
           CreateAutoWorkOrderIssueDoc(d, qty, lot)
    \/ \E d \in Docs : PostDoc(d) \/ PostDocIdempotent(d)
    \/ \E d \in Docs : CancelDoc(d) \/ CancelDocIdempotent(d)
    \/ \E lot \in Lots, qty \in QtyChoices : RecordLocationOnlyMovement(lot, qty)
    \/ \E qty \in QtyChoices : AllocateForWorkOrder(qty)
    \/ \E qty \in QtyChoices : BackflushForPallet(qty)
    \/ StartExecutionHandoff
    \/ \E lot \in Lots : ToggleLotStop(lot)
    \/ \E lot \in Lots : ExpireLot(lot)

Spec == Init /\ [][Next]_vars

(* ---- Safety Invariants ---- *)

GlobalLedgerConservation ==
    /\ globalStock = ledgerGlobalSum
    /\ globalStock = InitGlobalStock + SumOver(Docs, docAppliedNet) + woAllocNet + woBackflushNet
    /\ whBulkQty = InitGlobalStock + SumOver(Docs, docAppliedNet) + woBackflushNet + ledgerLocationSum
    /\ ledgerLocationSum = SumOver(Lots, locDeltaByLot)
    /\ lockOrderValid

NonNegativeReleasedLot ==
    /\ \A l \in Lots : (lotStatus[l] = "released") => (lotQty[l] > 0)
    /\ blockNegativeStock =>
           /\ globalStock >= 0
           /\ whBulkQty >= 0
           /\ \A l \in Lots : (lotQty[l] >= 0 /\ whLotQty[l] >= 0)

ConsumptionModeExclusive ==
    /\ woAutoIssueCount <= 1
    /\ (woAllocNet /= 0) => (woMode = "allocation" /\ woBackflushNet = 0 /\ ~woHandoffActive)
    /\ (woBackflushNet /= 0) => (woMode = "backflush" /\ woAllocNet = 0 /\ ~woHandoffActive)
    /\ woHandoffActive => (woMode = "execution_handoff" /\ woAllocNet = 0 /\ woBackflushNet = 0)

PostReverseIdentity ==
    /\ \A d \in Docs :
           (docStatus[d] \in {"NONE", "DRAFT", "CANCELLED"}) => (docAppliedNet[d] = 0)
    /\ \A d \in Docs :
           (docStatus[d] = "POSTED") =>
               (docAppliedNet[d] = IF docBookedAtSource[d] THEN 0 ELSE docDir[d] * docQty[d])
    /\ \A l \in Lots :
           lotQty[l] = InitLotQty + SumOver({d \in Docs : docLot[d] = l}, docAppliedNet)
    /\ \A l \in Lots :
           whLotQty[l] = lotQty[l] + locDeltaByLot[l]

=============================================================================
