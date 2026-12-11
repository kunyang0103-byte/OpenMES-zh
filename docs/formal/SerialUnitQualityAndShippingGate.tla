----------------- MODULE SerialUnitQualityAndShippingGate -----------------
(*
 * OpenMES Layer 4 Formal Specification: Serial Unit Quality, Bad-Part Closed Loop,
 * Finished Goods Storage, and Pallet Ship Gate
 *
 * Maps 1:1 to Wave 1 hardened PHP implementation:
 *   - backend/app/Services/Execution/UnitQualityService.php
 *   - backend/app/Services/Execution/BadPartWorkflowService.php
 *   - backend/app/Services/Execution/FinishedGoodsService.php
 *   - backend/app/Services/Execution/SalesDispatchService.php
 *   - backend/app/Services/Execution/Execution.php
 *   - backend/app/Enums/PalletStatus.php
 *   - backend/app/Models/Pallet.php
 *   - backend/database/migrations/2026_12_11_020000_add_pallet_and_rework_state_constraints.php
 * Verified by: backend/tests/Feature/Production/ExecutionQualityPalletGateTest.php
 *)
EXTENDS Naturals, FiniteSets, TLC

CONSTANTS
    Units,      \* Set of serial units on the batch/pallet, e.g. {"U1", "U2"}
    MaxCycle    \* Maximum rework/inspection cycle bound, e.g. 2

ASSUME Units /= {}
ASSUME MaxCycle \in Nat /\ MaxCycle >= 2

Symmetry == Permutations(Units)

UnitStatuses == {"in_production", "completed", "blocked", "scrapped", "shipped"}
TerminalUnitStatuses == {"scrapped", "shipped"}
TestVerdicts == {"pending", "pass", "fail"}
ReworkStatuses == {"none", "open", "claimed", "awaiting_retest", "closed"}
BadPartStatuses == {"none", "registered", "quarantined", "reissued", "reinstalled", "closed", "cancelled"}
OpenBadPartStatuses == {"registered", "quarantined", "reissued", "reinstalled"}
PalletStatuses == {"not_created", "open", "closed", "shipped"}
PalletQualityStatuses == {"pending", "pass", "fail"}

VARIABLES
    unitStatus,             \* [Units -> UnitStatuses]
    unitCycle,              \* [Units -> 1..MaxCycle]
    unitTestVerdict,        \* [Units -> TestVerdicts]
    unitHold,               \* [Units -> BOOLEAN] unit-scoped hold in execution_holds
    batchHold,              \* BOOLEAN batch-scoped IPQC hold (card_id IS NULL)
    batchHoldCycle,         \* 0..MaxCycle inspection_cycle recorded on batch hold
    unitMaterialHold,       \* [Units -> BOOLEAN] MaterialLotStopService::holds($unit)
    unitRework,             \* [Units -> ReworkStatuses] open/closed execution_reworks
    unitBadPart,            \* [Units -> BadPartStatuses] execution_bad_part_cases
    unitFqcSigned,          \* [Units -> BOOLEAN] execution_cards.fqc_at IS NOT NULL
    unitPacked,             \* [Units -> BOOLEAN] unit is placed on the pallet
    unitStored,             \* [Units -> BOOLEAN] posted FinishedGoods receipt (execution_stock_units)
    unitDispatchDocPosted,  \* [Units -> BOOLEAN] posted SalesDispatch issue (execution_dispatch_units)
    palletStatus,           \* Pallet.status ("not_created" before insert)
    palletQualityStatus,    \* Pallet.quality_status
    palletCheckFailed,      \* Pallet-level QualityCheck failure flag
    fqcGrantedClean,        \* [Units -> BOOLEAN] witness that every FQC signature passed clean gates
    gateChecksClean,        \* Witness that StoreFinishedGood & IssueDispatchDocument enforced clean gates
    createdDirectlyShipped, \* Safety witness: TRUE if pallet was ever created directly as shipped
    everShipped             \* History witness: TRUE once pallet reached Shipped

vars == <<
    unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
    unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
    unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
    fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
>>

(*
 * Mirrors Pallet::recomputeQualityStatus():
 * - Failed pallet check => "fail"
 * - Any non-scrapped packed unit blocked or verdict="fail" => "fail"
 * - Any non-scrapped packed unit verdict="pending" => "pending"
 * - Non-empty non-scrapped packed units all "pass" => "pass"
 * - No non-scrapped packed units => "pending" unless pallet check passed
 *)
ComputePalletQuality(uStatus, uVerdict, uPacked, pCheckFailed) ==
    LET packedActive == {u \in Units : uPacked[u] /\ uStatus[u] /= "scrapped"} IN
    IF pCheckFailed THEN "fail"
    ELSE IF \E u \in packedActive : (uStatus[u] = "blocked" \/ uVerdict[u] = "fail") THEN "fail"
    ELSE IF \E u \in packedActive : uVerdict[u] = "pending" THEN "pending"
    ELSE IF packedActive /= {} THEN "pass"
    ELSE "pending"

TypeOK ==
    /\ unitStatus \in [Units -> UnitStatuses]
    /\ unitCycle \in [Units -> 1..MaxCycle]
    /\ unitTestVerdict \in [Units -> TestVerdicts]
    /\ unitHold \in [Units -> BOOLEAN]
    /\ batchHold \in BOOLEAN
    /\ batchHoldCycle \in 0..MaxCycle
    /\ unitMaterialHold \in [Units -> BOOLEAN]
    /\ unitRework \in [Units -> ReworkStatuses]
    /\ unitBadPart \in [Units -> BadPartStatuses]
    /\ unitFqcSigned \in [Units -> BOOLEAN]
    /\ unitPacked \in [Units -> BOOLEAN]
    /\ unitStored \in [Units -> BOOLEAN]
    /\ unitDispatchDocPosted \in [Units -> BOOLEAN]
    /\ palletStatus \in PalletStatuses
    /\ palletQualityStatus \in PalletQualityStatuses
    /\ palletCheckFailed \in BOOLEAN
    /\ fqcGrantedClean \in [Units -> BOOLEAN]
    /\ gateChecksClean \in BOOLEAN
    /\ createdDirectlyShipped \in BOOLEAN
    /\ everShipped \in BOOLEAN

Init ==
    /\ unitStatus = [u \in Units |-> "in_production"]
    /\ unitCycle = [u \in Units |-> 1]
    /\ unitTestVerdict = [u \in Units |-> "pending"]
    /\ unitHold = [u \in Units |-> FALSE]
    /\ batchHold = FALSE
    /\ batchHoldCycle = 0
    /\ unitMaterialHold = [u \in Units |-> FALSE]
    /\ unitRework = [u \in Units |-> "none"]
    /\ unitBadPart = [u \in Units |-> "none"]
    /\ unitFqcSigned = [u \in Units |-> FALSE]
    /\ unitPacked = [u \in Units |-> FALSE]
    /\ unitStored = [u \in Units |-> FALSE]
    /\ unitDispatchDocPosted = [u \in Units |-> FALSE]
    /\ palletStatus = "not_created"
    /\ palletQualityStatus = "pending"
    /\ palletCheckFailed = FALSE
    /\ fqcGrantedClean = [u \in Units |-> TRUE]
    /\ gateChecksClean = TRUE
    /\ createdDirectlyShipped = FALSE
    /\ everShipped = FALSE

UnitEligible(u) ==
    /\ ~unitMaterialHold[u]
    /\ unitStatus[u] \notin {"blocked", "scrapped", "shipped"}
    /\ ~unitHold[u]
    /\ ~batchHold
    /\ unitRework[u] \in {"none", "closed"}

NoOpenBadPartCases(u) ==
    unitBadPart[u] \in {"none", "closed", "cancelled"}

HasOpenRework(u) ==
    unitRework[u] \in {"open", "claimed", "awaiting_retest"}

SyncUnitStatus(u, newHold, newBatchHold, newRework, curStatus) ==
    IF curStatus = "blocked" /\ ~newHold /\ ~newBatchHold /\ (newRework \in {"none", "closed"})
    THEN IF unitPacked[u] THEN "completed" ELSE "in_production"
    ELSE curStatus

(* ---- Quality Tests, IPQC, Holds, and Rework (UnitQualityService) ---- *)

RecordTestOrIpqcPass(u) ==
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ unitRework[u] \notin {"open", "claimed"}
    /\ LET nextRework == IF unitRework[u] = "awaiting_retest" THEN [unitRework EXCEPT ![u] = "closed"] ELSE unitRework
           nextHold == IF unitRework[u] = "awaiting_retest" THEN [unitHold EXCEPT ![u] = FALSE] ELSE unitHold
           nextVerdict == [unitTestVerdict EXCEPT ![u] = "pass"]
           nextStatus == [unitStatus EXCEPT ![u] = SyncUnitStatus(u, nextHold[u], batchHold, nextRework[u], unitStatus[u])]
       IN
       /\ unitRework' = nextRework
       /\ unitHold' = nextHold
       /\ unitTestVerdict' = nextVerdict
       /\ unitStatus' = nextStatus
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, nextVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, batchHold, batchHoldCycle, unitMaterialHold, unitBadPart,
        unitFqcSigned, unitPacked, unitStored, unitDispatchDocPosted,
        palletStatus, palletCheckFailed, fqcGrantedClean, gateChecksClean,
        createdDirectlyShipped, everShipped
       >>

RaiseUnitHold(u) ==
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ palletStatus /= "shipped"
    /\ LET nextHold == [unitHold EXCEPT ![u] = TRUE]
           nextVerdict == [unitTestVerdict EXCEPT ![u] = "fail"]
           nextFqc == [unitFqcSigned EXCEPT ![u] = FALSE]
           nextStatus == [unitStatus EXCEPT ![u] = "blocked"]
           nextRework == IF unitRework[u] = "awaiting_retest"
                         THEN [unitRework EXCEPT ![u] = "open"]
                         ELSE unitRework
       IN
       /\ unitHold' = nextHold
       /\ unitTestVerdict' = nextVerdict
       /\ unitFqcSigned' = nextFqc
       /\ unitStatus' = nextStatus
       /\ unitRework' = nextRework
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, nextVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, batchHold, batchHoldCycle, unitMaterialHold, unitBadPart,
        unitPacked, unitStored, unitDispatchDocPosted, palletStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

RaiseBatchIpqcHold(u) ==
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ ~batchHold
    /\ palletStatus /= "shipped"
    /\ LET nextStatus == [x \in Units |-> IF unitStatus[x] \in TerminalUnitStatuses THEN unitStatus[x] ELSE "blocked"]
           nextFqc == [x \in Units |-> FALSE]
           nextVerdict == [unitTestVerdict EXCEPT ![u] = "fail"]
       IN
       /\ batchHold' = TRUE
       /\ batchHoldCycle' = unitCycle[u]
       /\ unitStatus' = nextStatus
       /\ unitFqcSigned' = nextFqc
       /\ unitTestVerdict' = nextVerdict
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, nextVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, unitHold, unitMaterialHold, unitRework, unitBadPart,
        unitPacked, unitStored, unitDispatchDocPosted, palletStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ClearUnitHoldByConcession(u) ==
    /\ unitHold[u] = TRUE
    /\ ~HasOpenRework(u)
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ LET nextHold == [unitHold EXCEPT ![u] = FALSE]
           nextVerdict == [unitTestVerdict EXCEPT ![u] = "pass"]
           nextStatus == [unitStatus EXCEPT ![u] = SyncUnitStatus(u, FALSE, batchHold, unitRework[u], unitStatus[u])]
       IN
       /\ unitHold' = nextHold
       /\ unitTestVerdict' = nextVerdict
       /\ unitStatus' = nextStatus
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, nextVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, batchHold, batchHoldCycle, unitMaterialHold, unitRework, unitBadPart,
        unitFqcSigned, unitPacked, unitStored, unitDispatchDocPosted, palletStatus,
        palletCheckFailed, fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ReleaseBatchHold ==
    /\ batchHold = TRUE
    \* assertBatchHoldReleasable(): no active unit has open rework, and all active cycles match batchHoldCycle
    /\ \A x \in Units : (unitStatus[x] \notin TerminalUnitStatuses) =>
           (~HasOpenRework(x) /\ unitCycle[x] = batchHoldCycle)
    /\ LET nextStatus == [x \in Units |-> SyncUnitStatus(x, unitHold[x], FALSE, unitRework[x], unitStatus[x])] IN
       /\ batchHold' = FALSE
       /\ batchHoldCycle' = 0
       /\ unitStatus' = nextStatus
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, unitTestVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, unitTestVerdict, unitHold, unitMaterialHold, unitRework, unitBadPart,
        unitFqcSigned, unitPacked, unitStored, unitDispatchDocPosted, palletStatus,
        palletCheckFailed, fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

OpenRework(u) ==
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ ~unitPacked[u]
    /\ ~unitStored[u]
    /\ ~HasOpenRework(u)
    /\ unitCycle[u] < MaxCycle
    /\ LET nextCycle == [unitCycle EXCEPT ![u] = unitCycle[u] + 1]
           nextHold == [unitHold EXCEPT ![u] = TRUE]
           nextRework == [unitRework EXCEPT ![u] = "open"]
           nextFqc == [unitFqcSigned EXCEPT ![u] = FALSE]
           nextStatus == [unitStatus EXCEPT ![u] = "blocked"]
       IN
       /\ unitCycle' = nextCycle
       /\ unitHold' = nextHold
       /\ unitRework' = nextRework
       /\ unitFqcSigned' = nextFqc
       /\ unitStatus' = nextStatus
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, unitTestVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitTestVerdict, batchHold, batchHoldCycle, unitMaterialHold, unitBadPart,
        unitPacked, unitStored, unitDispatchDocPosted, palletStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ClaimRework(u) ==
    /\ unitRework[u] = "open"
    /\ unitRework' = [unitRework EXCEPT ![u] = "claimed"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

CompleteRepair(u) ==
    /\ unitRework[u] = "claimed"
    /\ unitRework' = [unitRework EXCEPT ![u] = "awaiting_retest"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

(* ---- Material Lot Stop & Unit Scrap ---- *)

ToggleMaterialLotHold(u) ==
    /\ unitStatus[u] /= "shipped"
    /\ palletStatus /= "shipped"
    /\ unitMaterialHold' = [unitMaterialHold EXCEPT ![u] = ~unitMaterialHold[u]]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ScrapUnit(u) ==
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ palletStatus /= "shipped"
    /\ LET nextStatus == [unitStatus EXCEPT ![u] = "scrapped"]
           nextFqc == [unitFqcSigned EXCEPT ![u] = FALSE]
       IN
       /\ unitStatus' = nextStatus
       /\ unitFqcSigned' = nextFqc
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, unitTestVerdict, unitPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

(* ---- BadPartWorkflowService 6-Step Closed Loop ---- *)

RegisterBadPart(u, raiseHold) ==
    /\ ~unitPacked[u]
    /\ unitStatus[u] \notin TerminalUnitStatuses
    /\ NoOpenBadPartCases(u)
    /\ (~unitFqcSigned[u] \/ raiseHold)
    /\ unitBadPart' = [unitBadPart EXCEPT ![u] = "registered"]
    /\ IF raiseHold /\ ~HasOpenRework(u) /\ ~unitStored[u] /\ unitCycle[u] < MaxCycle THEN
           LET nextCycle == [unitCycle EXCEPT ![u] = unitCycle[u] + 1]
               nextHold == [unitHold EXCEPT ![u] = TRUE]
               nextRework == [unitRework EXCEPT ![u] = "open"]
               nextFqc == [unitFqcSigned EXCEPT ![u] = FALSE]
               nextStatus == [unitStatus EXCEPT ![u] = "blocked"]
           IN
           /\ unitCycle' = nextCycle
           /\ unitHold' = nextHold
           /\ unitRework' = nextRework
           /\ unitFqcSigned' = nextFqc
           /\ unitStatus' = nextStatus
           /\ palletQualityStatus' = ComputePalletQuality(nextStatus, unitTestVerdict, unitPacked, palletCheckFailed)
       ELSE
           /\ ~unitFqcSigned[u]
           /\ UNCHANGED <<unitCycle, unitHold, unitRework, unitFqcSigned, unitStatus, palletQualityStatus>>
    /\ UNCHANGED <<
        unitTestVerdict, batchHold, batchHoldCycle, unitMaterialHold,
        unitPacked, unitStored, unitDispatchDocPosted, palletStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

QuarantineBadPart(u) ==
    /\ unitBadPart[u] = "registered"
    /\ unitBadPart' = [unitBadPart EXCEPT ![u] = "quarantined"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ReissueBadPart(u) ==
    /\ unitBadPart[u] = "quarantined"
    /\ unitBadPart' = [unitBadPart EXCEPT ![u] = "reissued"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ReinstallBadPart(u) ==
    /\ unitBadPart[u] = "reissued"
    /\ unitBadPart' = [unitBadPart EXCEPT ![u] = "reinstalled"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

CloseBadPart(u) ==
    /\ unitBadPart[u] = "reinstalled"
    /\ ~HasOpenRework(u)
    /\ ~unitHold[u]
    /\ unitTestVerdict[u] = "pass"
    /\ unitBadPart' = [unitBadPart EXCEPT ![u] = "closed"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

CancelBadPart(u) ==
    /\ unitBadPart[u] \in OpenBadPartStatuses
    /\ unitBadPart' = [unitBadPart EXCEPT ![u] = "cancelled"]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

(* ---- FQC Final Signature (UnitQualityService::signFinal) ---- *)

SignFinalFqc(u) ==
    /\ ~unitFqcSigned[u]
    /\ UnitEligible(u)
    /\ NoOpenBadPartCases(u)
    /\ unitTestVerdict[u] = "pass"
    /\ unitFqcSigned' = [unitFqcSigned EXCEPT ![u] = TRUE]
    /\ fqcGrantedClean' = [fqcGrantedClean EXCEPT ![u] =
           (fqcGrantedClean[u] /\ UnitEligible(u) /\ NoOpenBadPartCases(u) /\ unitTestVerdict[u] = "pass")]
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        gateChecksClean, createdDirectlyShipped, everShipped
       >>

(* ---- Pallet Creation, Packing, Storage, Dispatch & Ship Gate ---- *)

CreatePallet(initStatus) ==
    /\ palletStatus = "not_created"
    \* Pallet::saving forbids creating a brand-new pallet directly as shipped
    /\ initStatus \in {"open", "closed"}
    /\ palletStatus' = initStatus
    /\ createdDirectlyShipped' = (createdDirectlyShipped \/ (initStatus = "shipped"))
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, everShipped
       >>

PackUnit(u) ==
    /\ palletStatus = "open"
    /\ ~unitPacked[u]
    /\ UnitEligible(u)
    /\ NoOpenBadPartCases(u)
    /\ unitFqcSigned[u]
    /\ LET nextPacked == [unitPacked EXCEPT ![u] = TRUE]
           nextStatus == [unitStatus EXCEPT ![u] = "completed"]
       IN
       /\ unitPacked' = nextPacked
       /\ unitStatus' = nextStatus
       /\ palletQualityStatus' = ComputePalletQuality(nextStatus, unitTestVerdict, nextPacked, palletCheckFailed)
    /\ UNCHANGED <<
        unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitStored,
        unitDispatchDocPosted, palletStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ClosePallet ==
    /\ palletStatus = "open"
    /\ palletStatus' = "closed"
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

ReopenPallet ==
    /\ palletStatus = "closed"
    /\ palletStatus' = "open"
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped, everShipped
       >>

StoreFinishedGood(u) ==
    /\ ~unitStored[u]
    /\ palletStatus = "closed"
    /\ unitPacked[u]
    /\ UnitEligible(u)
    /\ NoOpenBadPartCases(u)
    /\ unitFqcSigned[u]
    /\ unitStored' = [unitStored EXCEPT ![u] = TRUE]
    /\ gateChecksClean' = (gateChecksClean /\ UnitEligible(u) /\ NoOpenBadPartCases(u) /\ unitFqcSigned[u])
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked,
        unitDispatchDocPosted, palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, createdDirectlyShipped, everShipped
       >>

IssueDispatchDocument(u) ==
    /\ ~unitDispatchDocPosted[u]
    /\ palletStatus = "closed"
    /\ unitPacked[u]
    /\ unitStored[u]
    /\ UnitEligible(u)
    /\ NoOpenBadPartCases(u)
    /\ unitFqcSigned[u]
    /\ unitDispatchDocPosted' = [unitDispatchDocPosted EXCEPT ![u] = TRUE]
    /\ gateChecksClean' = (gateChecksClean /\ unitStored[u] /\ UnitEligible(u) /\ NoOpenBadPartCases(u) /\ unitFqcSigned[u])
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        palletStatus, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, createdDirectlyShipped, everShipped
       >>

TogglePalletCheckFail ==
    /\ palletStatus \in {"open", "closed"}
    /\ LET nextFail == ~palletCheckFailed IN
       /\ palletCheckFailed' = nextFail
       /\ palletQualityStatus' = ComputePalletQuality(unitStatus, unitTestVerdict, unitPacked, nextFail)
    /\ UNCHANGED <<
        unitStatus, unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletStatus, fqcGrantedClean, gateChecksClean,
        createdDirectlyShipped, everShipped
       >>

ShipPallet ==
    /\ palletStatus = "closed"
    /\ palletQualityStatus = "pass"
    /\ \E u \in Units : unitPacked[u]
    \* Pallet::saving() + SalesDispatchService::assertShippingDocument() + reason()->assertStored() gates:
    /\ \A u \in Units : unitPacked[u] =>
           /\ unitStatus[u] \notin {"blocked", "scrapped"}
           /\ ~unitMaterialHold[u]
           /\ ~unitHold[u]
           /\ ~batchHold
           /\ ~HasOpenRework(u)
           /\ NoOpenBadPartCases(u)
           /\ unitFqcSigned[u]
           /\ unitDispatchDocPosted[u]
    /\ palletStatus' = "shipped"
    /\ everShipped' = TRUE
    /\ unitStatus' = [u \in Units |-> IF unitPacked[u] THEN "shipped" ELSE unitStatus[u]]
    /\ UNCHANGED <<
        unitCycle, unitTestVerdict, unitHold, batchHold, batchHoldCycle,
        unitMaterialHold, unitRework, unitBadPart, unitFqcSigned, unitPacked, unitStored,
        unitDispatchDocPosted, palletQualityStatus, palletCheckFailed,
        fqcGrantedClean, gateChecksClean, createdDirectlyShipped
       >>

TerminalStutter ==
    /\ palletStatus = "shipped"
    /\ UNCHANGED vars

Next ==
    \/ \E u \in Units :
           \/ RecordTestOrIpqcPass(u)
           \/ RaiseUnitHold(u)
           \/ RaiseBatchIpqcHold(u)
           \/ ClearUnitHoldByConcession(u)
           \/ OpenRework(u)
           \/ ClaimRework(u)
           \/ CompleteRepair(u)
           \/ ToggleMaterialLotHold(u)
           \/ ScrapUnit(u)
           \/ \E rh \in BOOLEAN : RegisterBadPart(u, rh)
           \/ QuarantineBadPart(u)
           \/ ReissueBadPart(u)
           \/ ReinstallBadPart(u)
           \/ CloseBadPart(u)
           \/ CancelBadPart(u)
           \/ SignFinalFqc(u)
           \/ PackUnit(u)
           \/ StoreFinishedGood(u)
           \/ IssueDispatchDocument(u)
    \/ ReleaseBatchHold
    \/ \E st \in {"open", "closed"} : CreatePallet(st)
    \/ ClosePallet
    \/ ReopenPallet
    \/ TogglePalletCheckFail
    \/ ShipPallet
    \/ TerminalStutter

Spec == Init /\ [][Next]_vars

(* ---- Safety Invariants ---- *)

FqcRequiresCleanQualityAndBadPart ==
    /\ gateChecksClean
    /\ \A u \in Units : fqcGrantedClean[u]
    /\ \A u \in Units : unitFqcSigned[u] =>
           /\ unitStatus[u] \notin {"blocked", "scrapped"}
           /\ ~unitHold[u]
           /\ ~batchHold
           /\ ~HasOpenRework(u)
           /\ NoOpenBadPartCases(u)
           /\ unitTestVerdict[u] = "pass"
    /\ \A u \in Units : (unitStatus[u] = "shipped") => unitFqcSigned[u]

PalletShipGateMonotonicity ==
    /\ ~createdDirectlyShipped
    /\ everShipped => (palletStatus = "shipped")
    /\ (palletStatus = "shipped") =>
           /\ palletQualityStatus = "pass"
           /\ \E u \in Units : unitPacked[u]
           /\ \A u \in Units : unitPacked[u] =>
                  /\ unitStatus[u] = "shipped"
                  /\ unitStatus[u] \notin {"blocked", "scrapped"}
                  /\ ~unitMaterialHold[u]
                  /\ ~unitHold[u]
                  /\ ~batchHold
                  /\ ~HasOpenRework(u)
                  /\ NoOpenBadPartCases(u)
                  /\ unitFqcSigned[u]
                  /\ unitDispatchDocPosted[u]

SingleOpenReworkInvariant ==
    \A u \in Units : HasOpenRework(u) =>
        (unitStatus[u] \in {"blocked", "scrapped"} /\ ~unitFqcSigned[u])

PalletShippedIrreversibleTemporal ==
    [][ (palletStatus = "shipped") => (palletStatus' = "shipped") ]_vars

=============================================================================
