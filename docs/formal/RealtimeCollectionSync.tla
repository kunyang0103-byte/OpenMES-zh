----------------------- MODULE RealtimeCollectionSync -----------------------
(*
 * OpenMES Layer 4 Formal Specification: Monotonic Watermark Sync & Reference-Counted
 * Shared Channel Protocol
 *
 * Maps 1:1 to Wave 1 hardened PHP & JS implementation:
 *   - backend/app/Http/Controllers/Api/CollectionController.php
 *   - backend/app/Events/CollectionChanged.php
 *   - backend/app/Sync/CollectionBroadcaster.php
 *   - backend/resources/js/lib/realtimeCollection.js
 *   - backend/resources/js/lib/sharedChannels.js
 *   - backend/database/migrations/2026_12_11_050000_add_sync_seq_and_outbox_hardening.php
 * Verified by:
 *   - backend/resources/js/lib/realtimeCollection.test.js
 *   - backend/resources/js/lib/sharedChannels.test.js
 *   - backend/tests/Feature/Sync/SyncAndOutboxProtocolTest.php
 *)
EXTENDS Integers, Sequences, FiniteSets

CONSTANTS
    Keys,       \* Collection row IDs, e.g. {K1, K2}
    Values,     \* Domain of row payload versions, e.g. {"V1", "V2"}
    MaxSeq,     \* Bound on committed server sequence numbers, e.g. 3
    MaxDrops    \* Bound on offline disconnects/rollbacks for finite-state convergence, e.g. 1

ASSUME Keys /= {}
ASSUME Values /= {}
ASSUME MaxSeq \in Nat /\ MaxSeq >= 1
ASSUME MaxDrops \in Nat /\ MaxDrops >= 1

RowVals == Values \cup {"ABSENT"}
FetchStates == {"IDLE", "REQUESTED", "READY"}

VARIABLES
    (* Server / PostgreSQL state *)
    serverRow,          \* [Keys -> RowVals] authoritative committed state
    serverRowSeq,       \* [Keys -> 0..MaxSeq] last committed seq touching each key
    serverSeq,          \* 0..MaxSeq monotonic collection_sync_seq
    uncommittedTx,      \* BOOLEAN: uncommitted DB write currently open
    rollbackCount,      \* 0..MaxDrops bound on aborted transactions

    (* Network / Reverb WebSocket wire *)
    wireDeltas,         \* Set of committed CollectionChanged events [key, val, seq] in transit

    (* HTTP snapshot request/response state (CollectionController::index) *)
    fetchState,         \* FetchStates
    fetchGen,           \* 0..10 generation captured when load() initiated
    respWatermark,      \* 0..MaxSeq watermarkSeq captured BEFORE query
    respRows,           \* [Keys -> RowVals] snapshot rows returned by server

    (* Client TanStack DB + realtimeCollection.js + sharedChannels.js state *)
    channelRefCount,    \* 0..2 sharedChannels users.get(channel)
    siblingMounted,     \* BOOLEAN: overlapping mount during Inertia gcTime
    clientSubscribed,   \* BOOLEAN: active Echo listener bound to channel
    offline,            \* BOOLEAN: temporary WebSocket disconnection
    disconnectCount,    \* 0..MaxDrops bound on transient disconnects
    clientRows,         \* [Keys -> RowVals] client TanStack DB projection
    clientRowSeq,       \* [Keys -> -1..MaxSeq] per-row monotonic rowSeqs map
    lastWatermarkSeq,   \* -1..MaxSeq client lastWatermarkSeq
    inFlight,           \* BOOLEAN load() concurrency lock
    pendingReload,      \* BOOLEAN coalesced reconnect reload flag
    buffering,          \* BOOLEAN subscribe-before-snapshot buffering flag
    generation,         \* 0..10 monotonically bumped generation counter
    deltaBuffer,        \* Set of buffered deltas [key, val, seq]
    monotonicWitness    \* Safety witness: TRUE iff neither rowSeqs nor lastWatermarkSeq ever regressed

vars == <<
    serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
    wireDeltas, fetchState, fetchGen, respWatermark, respRows,
    channelRefCount, siblingMounted, clientSubscribed, offline, disconnectCount,
    clientRows, clientRowSeq, lastWatermarkSeq, inFlight, pendingReload,
    buffering, generation, deltaBuffer, monotonicWitness
>>

TypeOK ==
    /\ serverRow \in [Keys -> RowVals]
    /\ serverRowSeq \in [Keys -> 0..MaxSeq]
    /\ serverSeq \in 0..MaxSeq
    /\ uncommittedTx \in BOOLEAN
    /\ rollbackCount \in 0..MaxDrops
    /\ wireDeltas \subseteq [key: Keys, val: RowVals, seq: 1..MaxSeq]
    /\ fetchState \in FetchStates
    /\ fetchGen \in 0..10
    /\ respWatermark \in 0..MaxSeq
    /\ respRows \in [Keys -> RowVals]
    /\ channelRefCount \in 0..2
    /\ siblingMounted \in BOOLEAN
    /\ clientSubscribed \in BOOLEAN
    /\ offline \in BOOLEAN
    /\ disconnectCount \in 0..MaxDrops
    /\ clientRows \in [Keys -> RowVals]
    /\ clientRowSeq \in [Keys -> -1..MaxSeq]
    /\ lastWatermarkSeq \in -1..MaxSeq
    /\ inFlight \in BOOLEAN
    /\ pendingReload \in BOOLEAN
    /\ buffering \in BOOLEAN
    /\ generation \in 0..10
    /\ deltaBuffer \subseteq [key: Keys, val: RowVals, seq: 1..MaxSeq]
    /\ monotonicWitness \in BOOLEAN

Init ==
    /\ serverRow = [k \in Keys |-> "ABSENT"]
    /\ serverRowSeq = [k \in Keys |-> 0]
    /\ serverSeq = 0
    /\ uncommittedTx = FALSE
    /\ rollbackCount = 0
    /\ wireDeltas = {}
    /\ fetchState = "IDLE"
    /\ fetchGen = 0
    /\ respWatermark = 0
    /\ respRows = [k \in Keys |-> "ABSENT"]
    /\ channelRefCount = 0
    /\ siblingMounted = FALSE
    /\ clientSubscribed = FALSE
    /\ offline = FALSE
    /\ disconnectCount = 0
    /\ clientRows = [k \in Keys |-> "ABSENT"]
    /\ clientRowSeq = [k \in Keys |-> -1]
    /\ lastWatermarkSeq = -1
    /\ inFlight = FALSE
    /\ pendingReload = FALSE
    /\ buffering = FALSE
    /\ generation = 0
    /\ deltaBuffer = {}
    /\ monotonicWitness = TRUE

(* ---- Helper: Apply single delta with per-row seq monotonicity (applyDelta) ---- *)

ApplyOneDelta(rows, rSeqs, d) ==
    IF d.seq <= rSeqs[d.key]
    THEN [rows |-> rows, rSeqs |-> rSeqs]
    ELSE [rows |-> [rows EXCEPT ![d.key] = d.val],
          rSeqs |-> [rSeqs EXCEPT ![d.key] = d.seq]]

(* ---- Helper: Apply snapshot with watermarkSeq & per-row rowSeq guard (applySnapshot) ---- *)

ApplySnapshotRows(rows, rSeqs, wm, snapRows) ==
    [k \in Keys |->
        IF wm < rSeqs[k] THEN rows[k] ELSE snapRows[k]]

ApplySnapshotSeqs(rSeqs, wm, snapRows) ==
    [k \in Keys |->
        IF wm < rSeqs[k] THEN rSeqs[k] ELSE wm]

(* ---- Helper: Flush deltaBuffer sorted ascending by seq where seq > watermark (flushBuffer) ---- *)

RECURSIVE FlushSorted(_, _, _, _)
FlushSorted(rows, rSeqs, buf, wm) ==
    IF buf = {} THEN [rows |-> rows, rSeqs |-> rSeqs]
    ELSE
        LET minDelta == CHOOSE d \in buf : \A other \in buf : d.seq <= other.seq
            nextState == IF minDelta.seq <= wm
                         THEN [rows |-> rows, rSeqs |-> rSeqs]
                         ELSE ApplyOneDelta(rows, rSeqs, minDelta)
        IN FlushSorted(nextState.rows, nextState.rSeqs, buf \ {minDelta}, wm)

(* ---- Server Write & DB::afterCommit Broadcast (CollectionBroadcaster) ---- *)

ServerBeginTx ==
    /\ ~uncommittedTx
    /\ serverSeq < MaxSeq \/ rollbackCount < MaxDrops
    /\ uncommittedTx' = TRUE
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, rollbackCount,
        wireDeltas, fetchState, fetchGen, respWatermark, respRows,
        channelRefCount, siblingMounted, clientSubscribed, offline, disconnectCount,
        clientRows, clientRowSeq, lastWatermarkSeq, inFlight, pendingReload,
        buffering, generation, deltaBuffer, monotonicWitness
       >>

ServerCommitMutation(k, v) ==
    /\ uncommittedTx
    /\ serverSeq < MaxSeq
    /\ v \in RowVals
    /\ v /= serverRow[k]
    /\ LET nextSeq == serverSeq + 1 IN
       /\ uncommittedTx' = FALSE
       /\ serverSeq' = nextSeq
       /\ serverRow' = [serverRow EXCEPT ![k] = v]
       /\ serverRowSeq' = [serverRowSeq EXCEPT ![k] = nextSeq]
       \* DB::afterCommit fires CollectionChanged with monotonic seq
       /\ wireDeltas' = wireDeltas \cup {[key |-> k, val |-> v, seq |-> nextSeq]}
    /\ UNCHANGED <<
        rollbackCount, fetchState, fetchGen, respWatermark, respRows,
        channelRefCount, siblingMounted, clientSubscribed, offline, disconnectCount,
        clientRows, clientRowSeq, lastWatermarkSeq, inFlight, pendingReload,
        buffering, generation, deltaBuffer, monotonicWitness
       >>

ServerRollbackTx ==
    /\ uncommittedTx
    /\ rollbackCount < MaxDrops
    /\ uncommittedTx' = FALSE
    /\ rollbackCount' = rollbackCount + 1
    \* Rolled-back DB transaction NEVER advances serverSeq or emits CollectionChanged
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq,
        wireDeltas, fetchState, fetchGen, respWatermark, respRows,
        channelRefCount, siblingMounted, clientSubscribed, offline, disconnectCount,
        clientRows, clientRowSeq, lastWatermarkSeq, inFlight, pendingReload,
        buffering, generation, deltaBuffer, monotonicWitness
       >>

(* ---- sharedChannels.js Refcounting & Reconnect Lifecycle ---- *)

MountSiblingCollection ==
    /\ ~siblingMounted
    /\ channelRefCount < 2
    /\ siblingMounted' = TRUE
    /\ channelRefCount' = channelRefCount + 1
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, fetchState, fetchGen, respWatermark, respRows,
        clientSubscribed, offline, disconnectCount, clientRows, clientRowSeq,
        lastWatermarkSeq, inFlight, pendingReload, buffering, generation,
        deltaBuffer, monotonicWitness
       >>

UnmountSiblingCollection ==
    /\ siblingMounted
    /\ siblingMounted' = FALSE
    /\ channelRefCount' = channelRefCount - 1
    \* Note: clientSubscribed stays TRUE while primary collection holds refCount >= 1
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, fetchState, fetchGen, respWatermark, respRows,
        clientSubscribed, offline, disconnectCount, clientRows, clientRowSeq,
        lastWatermarkSeq, inFlight, pendingReload, buffering, generation,
        deltaBuffer, monotonicWitness
       >>

ClientDisconnect ==
    /\ clientSubscribed
    /\ ~offline
    /\ disconnectCount < MaxDrops
    /\ offline' = TRUE
    /\ disconnectCount' = disconnectCount + 1
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, fetchState, fetchGen, respWatermark, respRows,
        channelRefCount, siblingMounted, clientSubscribed, clientRows, clientRowSeq,
        lastWatermarkSeq, inFlight, pendingReload, buffering, generation,
        deltaBuffer, monotonicWitness
       >>

ClientReconnect ==
    /\ clientSubscribed
    /\ offline
    /\ offline' = FALSE
    \* pusher:subscription_succeeded calls load(); if already inFlight, coalesces via pendingReload
    /\ IF inFlight THEN
           /\ pendingReload' = TRUE
           /\ UNCHANGED <<inFlight, buffering, generation, deltaBuffer, fetchState, fetchGen>>
       ELSE IF generation < 10 /\ fetchState = "IDLE" THEN
           /\ inFlight' = TRUE
           /\ buffering' = TRUE
           /\ deltaBuffer' = {}
           /\ generation' = generation + 1
           /\ fetchState' = "REQUESTED"
           /\ fetchGen' = generation + 1
           /\ UNCHANGED pendingReload
       ELSE
           UNCHANGED <<inFlight, pendingReload, buffering, generation, deltaBuffer, fetchState, fetchGen>>
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, respWatermark, respRows, channelRefCount, siblingMounted,
        clientSubscribed, disconnectCount, clientRows, clientRowSeq, lastWatermarkSeq,
        monotonicWitness
       >>

(* ---- Client load() / Subscribe-Before-Snapshot / Server Snapshot / Apply & Flush ---- *)

ClientStartLoad ==
    /\ ~clientSubscribed
    /\ ~inFlight
    /\ fetchState = "IDLE"
    /\ generation < 10
    /\ clientSubscribed' = TRUE
    /\ channelRefCount' = channelRefCount + 1
    /\ inFlight' = TRUE
    /\ buffering' = TRUE
    /\ deltaBuffer' = {}
    /\ generation' = generation + 1
    /\ fetchState' = "REQUESTED"
    /\ fetchGen' = generation + 1
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, respWatermark, respRows, siblingMounted, offline, disconnectCount,
        clientRows, clientRowSeq, lastWatermarkSeq, pendingReload, monotonicWitness
       >>

ServerServeSnapshot ==
    /\ fetchState = "REQUESTED"
    /\ fetchState' = "READY"
    \* CollectionController::index reads currentSequence() BEFORE executing $query->get()
    /\ respWatermark' = serverSeq
    /\ respRows' = serverRow
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, fetchGen, channelRefCount, siblingMounted, clientSubscribed,
        offline, disconnectCount, clientRows, clientRowSeq, lastWatermarkSeq,
        inFlight, pendingReload, buffering, generation, deltaBuffer, monotonicWitness
       >>

ClientReceiveSnapshot ==
    /\ fetchState = "READY"
    /\ IF fetchGen /= generation THEN
           \* Stale generation discarded
           /\ fetchState' = "IDLE"
           /\ UNCHANGED <<
                clientRows, clientRowSeq, lastWatermarkSeq, inFlight,
                pendingReload, buffering, deltaBuffer, monotonicWitness
               >>
       ELSE
           LET canApplySnap == (respWatermark >= lastWatermarkSeq)
               postSnapRows == IF canApplySnap THEN ApplySnapshotRows(clientRows, clientRowSeq, respWatermark, respRows) ELSE clientRows
               postSnapSeqs == IF canApplySnap THEN ApplySnapshotSeqs(clientRowSeq, respWatermark, respRows) ELSE clientRowSeq
               nextWm == IF canApplySnap THEN respWatermark ELSE lastWatermarkSeq
               appliedWm == IF nextWm >= 0 THEN nextWm ELSE -1
               flushed == FlushSorted(postSnapRows, postSnapSeqs, deltaBuffer, appliedWm)
               validMono == (nextWm >= lastWatermarkSeq) /\ (\A k \in Keys : flushed.rSeqs[k] >= clientRowSeq[k])
           IN
           /\ clientRows' = flushed.rows
           /\ clientRowSeq' = flushed.rSeqs
           /\ lastWatermarkSeq' = nextWm
           /\ buffering' = FALSE
           /\ deltaBuffer' = {}
           /\ fetchState' = "IDLE"
           /\ monotonicWitness' = (monotonicWitness /\ validMono)
           /\ inFlight' = FALSE
           /\ UNCHANGED pendingReload
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, fetchGen, respWatermark, respRows, channelRefCount,
        siblingMounted, clientSubscribed, offline, disconnectCount, generation
       >>

ClientTriggerPendingReload ==
    /\ clientSubscribed
    /\ ~offline
    /\ ~inFlight
    /\ fetchState = "IDLE"
    /\ generation < 10
    /\ pendingReload
    /\ ~buffering
    /\ inFlight' = TRUE
    /\ buffering' = TRUE
    /\ deltaBuffer' = {}
    /\ pendingReload' = FALSE
    /\ generation' = generation + 1
    /\ fetchState' = "REQUESTED"
    /\ fetchGen' = generation + 1
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        wireDeltas, respWatermark, respRows, channelRefCount, siblingMounted,
        clientSubscribed, offline, disconnectCount, clientRows, clientRowSeq,
        lastWatermarkSeq, monotonicWitness
       >>

(* ---- Wire Delivery (Out-of-Order, Buffered, Direct, or Dropped While Offline) ---- *)

DeliverDeltaFromWire(d) ==
    /\ d \in wireDeltas
    /\ wireDeltas' = wireDeltas \ {d}
    /\ IF ~clientSubscribed \/ offline THEN
           \* Client missed delta while disconnected or unsubscribed; reconnect reload covers gap
           UNCHANGED <<clientRows, clientRowSeq, deltaBuffer, monotonicWitness>>
       ELSE IF buffering THEN
           \* Subscribe-before-snapshot buffering
           /\ deltaBuffer' = deltaBuffer \cup {d}
           /\ UNCHANGED <<clientRows, clientRowSeq, monotonicWitness>>
       ELSE
           LET res == ApplyOneDelta(clientRows, clientRowSeq, d)
               validMono == (\A k \in Keys : res.rSeqs[k] >= clientRowSeq[k])
           IN
           /\ clientRows' = res.rows
           /\ clientRowSeq' = res.rSeqs
           /\ monotonicWitness' = (monotonicWitness /\ validMono)
           /\ UNCHANGED deltaBuffer
    /\ UNCHANGED <<
        serverRow, serverRowSeq, serverSeq, uncommittedTx, rollbackCount,
        fetchState, fetchGen, respWatermark, respRows, channelRefCount,
        siblingMounted, clientSubscribed, offline, disconnectCount,
        lastWatermarkSeq, inFlight, pendingReload, buffering, generation
       >>

Next ==
    \/ ServerBeginTx
    \/ \E k \in Keys, v \in RowVals : ServerCommitMutation(k, v)
    \/ ServerRollbackTx
    \/ MountSiblingCollection
    \/ UnmountSiblingCollection
    \/ ClientDisconnect
    \/ ClientReconnect
    \/ ClientStartLoad
    \/ ServerServeSnapshot
    \/ ClientReceiveSnapshot
    \/ ClientTriggerPendingReload
    \/ \E d \in wireDeltas : DeliverDeltaFromWire(d)

(*
 * Fairness for EventualConvergence:
 * Once server transactions settle and transient disconnects recover, live deltas
 * and snapshot/reconnect loads make progress until the client matches the server.
 *)
DeliverAnyDelta ==
    \E d \in wireDeltas : DeliverDeltaFromWire(d)

CommitOrRollbackPending ==
    ServerRollbackTx \/ (\E k \in Keys, v \in RowVals : ServerCommitMutation(k, v))

Fairness ==
    /\ WF_vars(CommitOrRollbackPending)
    /\ WF_vars(ClientStartLoad)
    /\ WF_vars(ClientReconnect)
    /\ WF_vars(ServerServeSnapshot)
    /\ WF_vars(ClientReceiveSnapshot)
    /\ WF_vars(ClientTriggerPendingReload)
    /\ WF_vars(DeliverAnyDelta)

Spec == Init /\ [][Next]_vars /\ Fairness

(* ---- Safety Invariants ---- *)

MonotonicClientVersion ==
    /\ monotonicWitness
    /\ lastWatermarkSeq <= serverSeq
    /\ \A k \in Keys : clientRowSeq[k] <= serverSeq
    /\ \A k \in Keys : (clientRowSeq[k] >= serverRowSeq[k]) => (clientRows[k] = serverRow[k])
    /\ clientSubscribed => (channelRefCount >= 1)

SharedChannelRefCountSafe ==
    clientSubscribed =>
        /\ channelRefCount = (IF siblingMounted THEN 2 ELSE 1)
        /\ channelRefCount >= 1

(* ---- Temporal Safety & Liveness Properties ---- *)

MonotonicClientVersionTemporal ==
    [][ (lastWatermarkSeq' >= lastWatermarkSeq)
        /\ (\A k \in Keys : clientRowSeq'[k] >= clientRowSeq[k]) ]_vars

EventualConvergence ==
    <>[](\A k \in Keys : clientRows[k] = serverRow[k] /\ clientRowSeq[k] >= serverRowSeq[k])

=============================================================================
