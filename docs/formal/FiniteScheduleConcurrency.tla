---------------------- MODULE FiniteScheduleConcurrency ----------------------
(*
 * OpenMES Layer 4 Formal Specification: Finite-Capacity Schedule Concurrency,
 * Stale-Draft Invalidation, Quality Holds / Material Soundness, and Advisory Lock Serialization
 *
 * Maps 1:1 to Wave 1 hardened PHP implementation:
 *   - backend/app/Services/Schedule/Finite/ScheduleSimulationService.php
 *     (generate, apply, overrideWorkstation, acquireTenantLock, staleReasonFor, validateNoApplyConflicts)
 *   - backend/app/Services/Schedule/Finite/FiniteScheduler.php
 *     (inputsFingerprint, commitments, quality holds & material cover)
 *   - backend/app/Services/Schedule/QualityHolds.php
 *   - backend/app/Models/WorkOrderPlacement.php
 * Verified by:
 *   - backend/tests/Feature/Schedule/FiniteScheduleLinearizationTest.php
 *   - backend/tests/Feature/Schedule/Finite/ScheduleSimulationServiceTest.php
 *   - backend/tests/Feature/Schedule/Finite/QualityHoldSchedulingTest.php
 *)
EXTENDS Naturals, FiniteSets, TLC

CONSTANTS
    Orders,     \* Work orders to schedule, e.g. {O1, O2}
    Stations,   \* Active workstations, e.g. {W1, W2}
    Lines,      \* Active lines, e.g. {L1, L2}
    Slots,      \* Discrete time slots, e.g. {1, 2}
    DraftIds    \* Simulation draft slots, e.g. {D1, D2}

ASSUME Orders /= {} /\ Stations /= {} /\ Lines /= {} /\ Slots /= {} /\ DraftIds /= {}

OrdersSymmetry == Permutations(Orders)

(* Fixed topology: assign each station to a line deterministically *)
StationLine(w) ==
    IF w = CHOOSE x \in Stations : TRUE
    THEN CHOOSE l \in Lines : TRUE
    ELSE CHOOSE l \in Lines : \E l2 \in Lines : l /= l2

DraftStatuses == {"NONE", "DRAFT", "APPLIED", "DISCARDED"}
ApplyPhases == {"IDLE", "LOCKED"}
NoStation == "NONE"
NoSlot == 0

OpPlans ==
    ({[scheduled |-> TRUE, station |-> w, slot |-> t] : w \in Stations, t \in Slots})
    \cup {[scheduled |-> FALSE, station |-> NoStation, slot |-> NoSlot]}

VARIABLES
    (* Live committed schedule & shop-floor state *)
    committedScheduled,     \* [Orders -> BOOLEAN]
    committedStation,       \* [Orders -> Stations \cup {NoStation}]
    committedSlot,          \* [Orders -> Slots \cup {NoSlot}]
    orderQualityHold,       \* [Orders -> BOOLEAN] QualityHolds (blocking QC task or blocking issue)
    orderMaterialOk,        \* [Orders -> BOOLEAN] material stock covers order BOM
    extraPlacements,        \* Subset of (Orders \X Lines \X Slots) representing WorkOrderPlacement rows

    (* Simulation drafts (ScheduleSimulation) *)
    draftStatus,            \* [DraftIds -> DraftStatuses]
    draftScheduled,         \* [DraftIds \X Orders -> BOOLEAN]
    draftStation,           \* [DraftIds \X Orders -> Stations \cup {NoStation}]
    draftSlot,              \* [DraftIds \X Orders -> Slots \cup {NoSlot}]
    draftInputsValid,       \* [DraftIds -> BOOLEAN] TRUE iff inputsFingerprint still matches live DB
    draftSnapHold,          \* [DraftIds \X Orders -> BOOLEAN] hold snapshot at generate()
    draftSnapMaterial,      \* [DraftIds \X Orders -> BOOLEAN] material snapshot at generate()

    (* Advisory lock & serialized apply state (pg_advisory_xact_lock) *)
    tenantLockHolder,       \* "NONE" or d \in DraftIds
    applyPhase,             \* [DraftIds -> ApplyPhases]
    appliedCount,           \* [DraftIds -> 0..2]
    holdMaterialSoundOk,    \* Witness: every generate & commit respected hold & material rules
    serializedCommitOk      \* Witness: no concurrent commit or double-apply ever occurred

vars == <<
    committedScheduled, committedStation, committedSlot,
    orderQualityHold, orderMaterialOk, extraPlacements,
    draftStatus, draftScheduled, draftStation, draftSlot,
    draftInputsValid, draftSnapHold, draftSnapMaterial,
    tenantLockHolder, applyPhase, appliedCount,
    holdMaterialSoundOk, serializedCommitOk
>>

TypeOK ==
    /\ committedScheduled \in [Orders -> BOOLEAN]
    /\ committedStation \in [Orders -> Stations \cup {NoStation}]
    /\ committedSlot \in [Orders -> Slots \cup {NoSlot}]
    /\ orderQualityHold \in [Orders -> BOOLEAN]
    /\ orderMaterialOk \in [Orders -> BOOLEAN]
    /\ extraPlacements \subseteq (Orders \X Lines \X Slots)
    /\ draftStatus \in [DraftIds -> DraftStatuses]
    /\ draftScheduled \in [DraftIds \X Orders -> BOOLEAN]
    /\ draftStation \in [DraftIds \X Orders -> Stations \cup {NoStation}]
    /\ draftSlot \in [DraftIds \X Orders -> Slots \cup {NoSlot}]
    /\ draftInputsValid \in [DraftIds -> BOOLEAN]
    /\ draftSnapHold \in [DraftIds \X Orders -> BOOLEAN]
    /\ draftSnapMaterial \in [DraftIds \X Orders -> BOOLEAN]
    /\ tenantLockHolder \in DraftIds \cup {"NONE"}
    /\ applyPhase \in [DraftIds -> ApplyPhases]
    /\ appliedCount \in [DraftIds -> 0..2]
    /\ holdMaterialSoundOk \in BOOLEAN
    /\ serializedCommitOk \in BOOLEAN

Init ==
    /\ committedScheduled = [o \in Orders |-> FALSE]
    /\ committedStation = [o \in Orders |-> NoStation]
    /\ committedSlot = [o \in Orders |-> NoSlot]
    /\ orderQualityHold = [o \in Orders |-> FALSE]
    /\ orderMaterialOk = [o \in Orders |-> TRUE]
    /\ extraPlacements = {}
    /\ draftStatus = [d \in DraftIds |-> "NONE"]
    /\ draftScheduled = [x \in DraftIds \X Orders |-> FALSE]
    /\ draftStation = [x \in DraftIds \X Orders |-> NoStation]
    /\ draftSlot = [x \in DraftIds \X Orders |-> NoSlot]
    /\ draftInputsValid = [d \in DraftIds |-> TRUE]
    /\ draftSnapHold = [x \in DraftIds \X Orders |-> FALSE]
    /\ draftSnapMaterial = [x \in DraftIds \X Orders |-> TRUE]
    /\ tenantLockHolder = "NONE"
    /\ applyPhase = [d \in DraftIds |-> "IDLE"]
    /\ appliedCount = [d \in DraftIds |-> 0]
    /\ holdMaterialSoundOk = TRUE
    /\ serializedCommitOk = TRUE

(* ---- Conflict predicates (mirror ScheduleSimulationService & SchedulePlannerService) ---- *)

ExtraLineBusy(l, t, excludedOrders) ==
    \E o \in (Orders \ excludedOrders) : <<o, l, t>> \in extraPlacements

HasIntraDraftConflict(sched, st, sl) ==
    \E o1, o2 \in Orders :
        /\ o1 /= o2
        /\ sched[o1] /\ sched[o2]
        /\ sl[o1] = sl[o2]
        /\ st[o1] = st[o2]

HasExternalConflict(sched, st, sl) ==
    \E o \in Orders :
        /\ sched[o]
        /\ ExtraLineBusy(StationLine(st[o]), sl[o], {o})

(* ---- Shop-floor / ERP Input Mutations (invalidate inputsFingerprint even in same second) ---- *)

ToggleQualityHold(o) ==
    /\ tenantLockHolder = "NONE"
    /\ orderQualityHold' = [orderQualityHold EXCEPT ![o] = ~orderQualityHold[o]]
    /\ draftInputsValid' = [d \in DraftIds |-> FALSE]
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderMaterialOk, extraPlacements,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftSnapHold, draftSnapMaterial,
        tenantLockHolder, applyPhase, appliedCount,
        holdMaterialSoundOk, serializedCommitOk
       >>

ToggleMaterialOk(o) ==
    /\ tenantLockHolder = "NONE"
    /\ orderMaterialOk' = [orderMaterialOk EXCEPT ![o] = ~orderMaterialOk[o]]
    /\ draftInputsValid' = [d \in DraftIds |-> FALSE]
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderQualityHold, extraPlacements,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftSnapHold, draftSnapMaterial,
        tenantLockHolder, applyPhase, appliedCount,
        holdMaterialSoundOk, serializedCommitOk
       >>

AddExtraPlacement(o, l, t) ==
    /\ tenantLockHolder = "NONE"
    /\ <<o, l, t>> \notin extraPlacements
    /\ Cardinality(extraPlacements) < 2
    /\ ~(\E o2 \in (Orders \ {o}) :
             committedScheduled[o2]
             /\ committedSlot[o2] = t
             /\ StationLine(committedStation[o2]) = l)
    /\ extraPlacements' = extraPlacements \cup {<<o, l, t>>}
    /\ draftInputsValid' = [d \in DraftIds |-> FALSE]
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderQualityHold, orderMaterialOk,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftSnapHold, draftSnapMaterial,
        tenantLockHolder, applyPhase, appliedCount,
        holdMaterialSoundOk, serializedCommitOk
       >>

RemoveExtraPlacement(p) ==
    /\ tenantLockHolder = "NONE"
    /\ p \in extraPlacements
    /\ extraPlacements' = extraPlacements \ {p}
    /\ draftInputsValid' = [d \in DraftIds |-> FALSE]
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderQualityHold, orderMaterialOk,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftSnapHold, draftSnapMaterial,
        tenantLockHolder, applyPhase, appliedCount,
        holdMaterialSoundOk, serializedCommitOk
       >>

(* ---- ScheduleSimulationService::generate() ---- *)

GenerateDraft(d, plan) ==
    /\ draftStatus[d] = "NONE"
    /\ tenantLockHolder = "NONE"
    /\ LET sched == [o \in Orders |-> plan[o].scheduled]
           st == [o \in Orders |-> plan[o].station]
           sl == [o \in Orders |-> plan[o].slot]
       IN
       \* FiniteScheduler: held or material-short orders cannot be placed; feasible ops have no overlap
       /\ \A o \in Orders :
              sched[o] =>
                  /\ ~orderQualityHold[o]
                  /\ orderMaterialOk[o]
                  /\ ~ExtraLineBusy(StationLine(st[o]), sl[o], Orders)
       /\ ~HasIntraDraftConflict(sched, st, sl)
       /\ draftStatus' = [x \in DraftIds |->
              IF x = d THEN "DRAFT"
              ELSE IF draftStatus[x] = "DRAFT" THEN "DISCARDED"
              ELSE draftStatus[x]]
       /\ draftScheduled' = [x \in DraftIds \X Orders |->
              IF x[1] = d THEN sched[x[2]]
              ELSE IF draftStatus[x[1]] = "DRAFT" THEN FALSE
              ELSE draftScheduled[x]]
       /\ draftStation' = [x \in DraftIds \X Orders |->
              IF x[1] = d THEN st[x[2]]
              ELSE IF draftStatus[x[1]] = "DRAFT" THEN NoStation
              ELSE draftStation[x]]
       /\ draftSlot' = [x \in DraftIds \X Orders |->
              IF x[1] = d THEN sl[x[2]]
              ELSE IF draftStatus[x[1]] = "DRAFT" THEN NoSlot
              ELSE draftSlot[x]]
       /\ draftInputsValid' = [x \in DraftIds |->
              IF x = d THEN TRUE
              ELSE IF draftStatus[x] = "DRAFT" THEN FALSE
              ELSE draftInputsValid[x]]
       /\ draftSnapHold' = [x \in DraftIds \X Orders |->
              IF x[1] = d THEN orderQualityHold[x[2]]
              ELSE IF draftStatus[x[1]] = "DRAFT" THEN FALSE
              ELSE draftSnapHold[x]]
       /\ draftSnapMaterial' = [x \in DraftIds \X Orders |->
              IF x[1] = d THEN orderMaterialOk[x[2]]
              ELSE IF draftStatus[x[1]] = "DRAFT" THEN TRUE
              ELSE draftSnapMaterial[x]]
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderQualityHold, orderMaterialOk, extraPlacements,
        tenantLockHolder, applyPhase, appliedCount,
        holdMaterialSoundOk, serializedCommitOk
       >>

(* ---- Two-Phase Serialized ScheduleSimulationService::apply() ---- *)

BeginApplyDraft(d) ==
    /\ tenantLockHolder = "NONE"
    /\ applyPhase[d] = "IDLE"
    /\ draftStatus[d] = "DRAFT"
    /\ tenantLockHolder' = d
    /\ applyPhase' = [applyPhase EXCEPT ![d] = "LOCKED"]
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderQualityHold, orderMaterialOk, extraPlacements,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftInputsValid, draftSnapHold, draftSnapMaterial,
        appliedCount, holdMaterialSoundOk, serializedCommitOk
       >>

CommitApplyDraft(d) ==
    /\ tenantLockHolder = d
    /\ applyPhase[d] = "LOCKED"
    /\ draftStatus[d] = "DRAFT"
    \* staleReasonFor() inside lock: inputsFingerprint, holds, material, and conflicts must all match
    /\ draftInputsValid[d]
    /\ LET dSched == [o \in Orders |-> draftScheduled[d, o]]
           dStat == [o \in Orders |-> draftStation[d, o]]
           dSlot == [o \in Orders |-> draftSlot[d, o]]
           soundNow == \A o \in Orders : dSched[o] => (~orderQualityHold[o] /\ orderMaterialOk[o])
       IN
       /\ ~HasIntraDraftConflict(dSched, dStat, dSlot)
       /\ ~HasExternalConflict(dSched, dStat, dSlot)
       /\ soundNow
       /\ committedScheduled' = dSched
       /\ committedStation' = dStat
       /\ committedSlot' = dSlot
       /\ draftStatus' = [draftStatus EXCEPT ![d] = "APPLIED"]
       /\ draftScheduled' = [x \in DraftIds \X Orders |-> IF x[1] = d THEN FALSE ELSE draftScheduled[x]]
       /\ draftStation' = [x \in DraftIds \X Orders |-> IF x[1] = d THEN NoStation ELSE draftStation[x]]
       /\ draftSlot' = [x \in DraftIds \X Orders |-> IF x[1] = d THEN NoSlot ELSE draftSlot[x]]
       /\ draftSnapHold' = [x \in DraftIds \X Orders |-> IF x[1] = d THEN FALSE ELSE draftSnapHold[x]]
       /\ draftSnapMaterial' = [x \in DraftIds \X Orders |-> IF x[1] = d THEN TRUE ELSE draftSnapMaterial[x]]
       /\ draftInputsValid' = [x \in DraftIds |-> FALSE]
       /\ appliedCount' = [appliedCount EXCEPT ![d] = appliedCount[d] + 1]
       /\ applyPhase' = [applyPhase EXCEPT ![d] = "IDLE"]
       /\ tenantLockHolder' = "NONE"
       /\ holdMaterialSoundOk' = (holdMaterialSoundOk /\ soundNow)
       /\ serializedCommitOk' = (serializedCommitOk /\ (appliedCount[d] = 0))
    /\ UNCHANGED <<
        orderQualityHold, orderMaterialOk, extraPlacements
       >>

AbortApplyDraft(d) ==
    /\ tenantLockHolder = d
    /\ applyPhase[d] = "LOCKED"
    /\ LET dSched == [o \in Orders |-> draftScheduled[d, o]]
           dStat == [o \in Orders |-> draftStation[d, o]]
           dSlot == [o \in Orders |-> draftSlot[d, o]]
       IN
       /\ (draftStatus[d] /= "DRAFT")
          \/ (~draftInputsValid[d])
          \/ HasIntraDraftConflict(dSched, dStat, dSlot)
          \/ HasExternalConflict(dSched, dStat, dSlot)
    /\ applyPhase' = [applyPhase EXCEPT ![d] = "IDLE"]
    /\ tenantLockHolder' = "NONE"
    /\ UNCHANGED <<
        committedScheduled, committedStation, committedSlot,
        orderQualityHold, orderMaterialOk, extraPlacements,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftInputsValid, draftSnapHold, draftSnapMaterial,
        appliedCount, holdMaterialSoundOk, serializedCommitOk
       >>

(* ---- ScheduleSimulationService::overrideWorkstation() ---- *)

OverrideCommittedWorkstation(o, targetStation) ==
    /\ tenantLockHolder = "NONE"
    /\ committedScheduled[o]
    /\ targetStation /= committedStation[o]
    /\ LET t == committedSlot[o]
           targetLine == StationLine(targetStation)
       IN
       \* stationBusy() checks both other committed ops on targetStation AND extra placements on targetLine
       /\ ~\E o2 \in (Orders \ {o}) :
              committedScheduled[o2] /\ committedSlot[o2] = t /\ committedStation[o2] = targetStation
       /\ ~ExtraLineBusy(targetLine, t, {o})
       /\ committedStation' = [committedStation EXCEPT ![o] = targetStation]
       /\ draftInputsValid' = [x \in DraftIds |-> FALSE]
    /\ UNCHANGED <<
        committedScheduled, committedSlot,
        orderQualityHold, orderMaterialOk, extraPlacements,
        draftStatus, draftScheduled, draftStation, draftSlot,
        draftSnapHold, draftSnapMaterial,
        tenantLockHolder, applyPhase, appliedCount,
        holdMaterialSoundOk, serializedCommitOk
       >>

Next ==
    \/ \E o \in Orders : ToggleQualityHold(o) \/ ToggleMaterialOk(o)
    \/ \E o \in Orders, l \in Lines, t \in Slots : AddExtraPlacement(o, l, t)
    \/ \E p \in extraPlacements : RemoveExtraPlacement(p)
    \/ \E d \in DraftIds, plan \in [Orders -> OpPlans] : GenerateDraft(d, plan)
    \/ \E d \in DraftIds : BeginApplyDraft(d) \/ CommitApplyDraft(d) \/ AbortApplyDraft(d)
    \/ \E o \in Orders, w \in Stations : OverrideCommittedWorkstation(o, w)

Spec == Init /\ [][Next]_vars

(* ---- Safety Invariants ---- *)

NoWorkstationOrLineOverlap ==
    /\ \A o1, o2 \in Orders :
           (o1 /= o2 /\ committedScheduled[o1] /\ committedScheduled[o2] /\ committedSlot[o1] = committedSlot[o2])
               => (committedStation[o1] /= committedStation[o2])
    /\ \A o \in Orders :
           committedScheduled[o] =>
               ~ExtraLineBusy(StationLine(committedStation[o]), committedSlot[o], {o})

HoldAndMaterialSoundness ==
    /\ holdMaterialSoundOk
    /\ \A d \in DraftIds, o \in Orders :
           (draftStatus[d] = "DRAFT" /\ draftScheduled[d, o]) =>
               (~draftSnapHold[d, o] /\ draftSnapMaterial[d, o])

SerializedCommit ==
    /\ serializedCommitOk
    /\ Cardinality({d \in DraftIds : applyPhase[d] = "LOCKED"}) <= 1
    /\ \A d \in DraftIds : (applyPhase[d] = "LOCKED") => (tenantLockHolder = d)
    /\ \A d \in DraftIds : appliedCount[d] <= 1

=============================================================================
