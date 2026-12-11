--------------------- MODULE TransactionalWebhookOutbox ---------------------
(*
 * OpenMES Layer 4 Formal Specification: Transactional Webhook Outbox,
 * Atomic Pending-to-Delivering Claim, and Sweeper Crash Recovery
 *
 * Maps 1:1 to Wave 1 hardened PHP implementation:
 *   - backend/app/Services/Webhooks/WebhookDispatcher.php
 *   - backend/app/Jobs/DeliverWebhookJob.php
 *   - backend/app/Console/Commands/SweepPendingWebhooksCommand.php
 *   - backend/app/Models/WebhookDelivery.php
 *   - backend/database/migrations/2026_12_11_050000_add_sync_seq_and_outbox_hardening.php
 * Verified by: backend/tests/Feature/Sync/SyncAndOutboxProtocolTest.php
 *)
EXTENDS Naturals, FiniteSets

CONSTANTS
    Workers,        \* Concurrent queue workers, e.g. {W1, W2}
    MaxAttempts,    \* DeliverWebhookJob::$tries bound (e.g. 3)
    MaxCrashes      \* Bound on simulated worker crashes / lost queue pushes, e.g. 1

ASSUME Workers /= {}
ASSUME MaxAttempts \in Nat /\ MaxAttempts >= 2
ASSUME MaxCrashes \in Nat /\ MaxCrashes >= 1

TxStatuses == {"NONE", "IN_TX", "COMMITTED", "ROLLED_BACK"}
DeliveryStatuses == {"ABSENT", "pending", "delivering", "success", "failed"}
WorkerStates == {"IDLE", "CLAIMED", "IN_HTTP"}

VARIABLES
    txStatus,             \* Transaction lifecycle state
    bizPersisted,         \* TRUE iff domain entity exists in current DB view
    outboxStatus,         \* WebhookDelivery.status ("ABSENT" before insert / after rollback)
    attempts,             \* 0..MaxAttempts recorded on WebhookDelivery
    afterCommitPending,   \* TRUE iff DB::afterCommit callback is registered awaiting execution
    queuedJobs,           \* 0..4 number of DeliverWebhookJob items on queue
    workerState,          \* [Workers -> WorkerStates]
    httpSuccessCount,     \* Count of 2xx HTTP deliveries actually completed (safety witness <= 1)
    crashCount,           \* 0..MaxCrashes bound on post-commit crashes/lost enqueues
    dupDispatchCount,     \* 0..1 bound on duplicate queue dispatches (sweeper/queue at-least-once)
    webhookActive,        \* TRUE iff webhook + owning API key + URL allowlist are valid
    orphanedClaim         \* TRUE iff a worker crashed while holding outboxStatus = "delivering"

vars == <<
    txStatus, bizPersisted, outboxStatus, attempts, afterCommitPending,
    queuedJobs, workerState, httpSuccessCount, crashCount, dupDispatchCount,
    webhookActive, orphanedClaim
>>

TypeOK ==
    /\ txStatus \in TxStatuses
    /\ bizPersisted \in BOOLEAN
    /\ outboxStatus \in DeliveryStatuses
    /\ attempts \in 0..MaxAttempts
    /\ afterCommitPending \in BOOLEAN
    /\ queuedJobs \in 0..4
    /\ workerState \in [Workers -> WorkerStates]
    /\ httpSuccessCount \in 0..2
    /\ crashCount \in 0..MaxCrashes
    /\ dupDispatchCount \in 0..1
    /\ webhookActive \in BOOLEAN
    /\ orphanedClaim \in BOOLEAN

Init ==
    /\ txStatus = "NONE"
    /\ bizPersisted = FALSE
    /\ outboxStatus = "ABSENT"
    /\ attempts = 0
    /\ afterCommitPending = FALSE
    /\ queuedJobs = 0
    /\ workerState = [w \in Workers |-> "IDLE"]
    /\ httpSuccessCount = 0
    /\ crashCount = 0
    /\ dupDispatchCount = 0
    /\ webhookActive \in BOOLEAN
    /\ orphanedClaim = FALSE

(* ---- Transaction & Outbox Creation (WebhookDispatcher::dispatch) ---- *)

BeginBusinessTxAndCreateOutbox ==
    /\ txStatus = "NONE"
    /\ txStatus' = "IN_TX"
    /\ bizPersisted' = TRUE
    \* WebhookDelivery::create(['status' => 'pending']) runs INSIDE the DB transaction
    /\ outboxStatus' = "pending"
    \* DB::afterCommit callback registered, NOT dispatched yet!
    /\ afterCommitPending' = TRUE
    /\ UNCHANGED <<
        attempts, queuedJobs, workerState, httpSuccessCount,
        crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

CommitBusinessTx ==
    /\ txStatus = "IN_TX"
    /\ txStatus' = "COMMITTED"
    /\ UNCHANGED <<
        bizPersisted, outboxStatus, attempts, afterCommitPending,
        queuedJobs, workerState, httpSuccessCount, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

RollbackBusinessTx ==
    /\ txStatus = "IN_TX"
    /\ txStatus' = "ROLLED_BACK"
    \* Atomic DB rollback removes BOTH biz row and outbox row; afterCommit never runs
    /\ bizPersisted' = FALSE
    /\ outboxStatus' = "ABSENT"
    /\ afterCommitPending' = FALSE
    /\ UNCHANGED <<
        attempts, queuedJobs, workerState, httpSuccessCount,
        crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

(* ---- DB::afterCommit Enqueue (or Lost Enqueue rescued by sweeper) ---- *)

RunAfterCommitEnqueue ==
    /\ txStatus = "COMMITTED"
    /\ afterCommitPending
    /\ queuedJobs < 4
    /\ afterCommitPending' = FALSE
    /\ queuedJobs' = queuedJobs + 1
    /\ UNCHANGED <<
        txStatus, bizPersisted, outboxStatus, attempts,
        workerState, httpSuccessCount, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

AfterCommitEnqueueFailure ==
    /\ txStatus = "COMMITTED"
    /\ afterCommitPending
    /\ crashCount < MaxCrashes
    /\ afterCommitPending' = FALSE
    /\ crashCount' = crashCount + 1
    \* Row remains durable in outboxStatus = "pending" for webhooks:sweep-pending
    /\ UNCHANGED <<
        txStatus, bizPersisted, outboxStatus, attempts, queuedJobs,
        workerState, httpSuccessCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

(* ---- DeliverWebhookJob Atomic Claim & Execution ---- *)

WorkerClaimJob(w) ==
    /\ workerState[w] = "IDLE"
    /\ queuedJobs > 0
    /\ queuedJobs' = queuedJobs - 1
    \* Atomic SQL: WHERE id = deliveryId AND status = 'pending' UPDATE status = 'delivering'
    /\ IF outboxStatus = "pending" /\ ~orphanedClaim THEN
           /\ outboxStatus' = "delivering"
           /\ workerState' = [workerState EXCEPT ![w] = "CLAIMED"]
       ELSE
           \* Contention / duplicate job sees status /= 'pending' and returns immediately
           /\ UNCHANGED <<outboxStatus, workerState>>
    /\ UNCHANGED <<
        txStatus, bizPersisted, attempts, afterCommitPending,
        httpSuccessCount, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

WorkerValidateAndStartHttp(w) ==
    /\ workerState[w] = "CLAIMED"
    /\ IF ~webhookActive THEN
           \* Inactive webhook / revoked API key / unsafe URL => terminal failed
           /\ outboxStatus' = "failed"
           /\ workerState' = [workerState EXCEPT ![w] = "IDLE"]
           /\ UNCHANGED <<attempts>>
       ELSE IF attempts < MaxAttempts THEN
           /\ attempts' = attempts + 1
           /\ workerState' = [workerState EXCEPT ![w] = "IN_HTTP"]
           /\ UNCHANGED outboxStatus
       ELSE
           /\ outboxStatus' = "failed"
           /\ workerState' = [workerState EXCEPT ![w] = "IDLE"]
           /\ UNCHANGED attempts
    /\ UNCHANGED <<
        txStatus, bizPersisted, afterCommitPending, queuedJobs,
        httpSuccessCount, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

WorkerHttpSuccess(w) ==
    /\ workerState[w] = "IN_HTTP"
    /\ outboxStatus' = "success"
    /\ workerState' = [workerState EXCEPT ![w] = "IDLE"]
    /\ httpSuccessCount' = httpSuccessCount + 1
    /\ UNCHANGED <<
        txStatus, bizPersisted, attempts, afterCommitPending,
        queuedJobs, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

WorkerHttpTransientFail(w) ==
    /\ workerState[w] = "IN_HTTP"
    /\ workerState' = [workerState EXCEPT ![w] = "IDLE"]
    /\ IF attempts < MaxAttempts THEN
           /\ outboxStatus' = "pending"
           /\ queuedJobs' = IF queuedJobs < 4 THEN queuedJobs + 1 ELSE queuedJobs
       ELSE
           \* Retries exhausted -> failed() marks terminal failed
           /\ outboxStatus' = "failed"
           /\ UNCHANGED queuedJobs
    /\ UNCHANGED <<
        txStatus, bizPersisted, attempts, afterCommitPending,
        httpSuccessCount, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

WorkerCrashMidClaim(w) ==
    /\ workerState[w] \in {"CLAIMED", "IN_HTTP"}
    /\ crashCount < MaxCrashes
    /\ workerState' = [workerState EXCEPT ![w] = "IDLE"]
    /\ orphanedClaim' = TRUE
    /\ crashCount' = crashCount + 1
    \* outboxStatus stays "delivering" until SweepPendingWebhooksCommand releases stale claim
    /\ UNCHANGED <<
        txStatus, bizPersisted, outboxStatus, attempts, afterCommitPending,
        queuedJobs, httpSuccessCount, dupDispatchCount, webhookActive
       >>

(* ---- SweepPendingWebhooksCommand (`webhooks:sweep-pending`) & At-Least-Once Duplicate Queue Delivery ---- *)

DuplicateQueueDelivery ==
    /\ txStatus = "COMMITTED"
    /\ outboxStatus \in {"pending", "delivering", "success"}
    /\ dupDispatchCount < 1
    /\ queuedJobs < 4
    /\ queuedJobs' = queuedJobs + 1
    /\ dupDispatchCount' = dupDispatchCount + 1
    /\ UNCHANGED <<
        txStatus, bizPersisted, outboxStatus, attempts, afterCommitPending,
        workerState, httpSuccessCount, crashCount, webhookActive, orphanedClaim
       >>

SweepReleaseStaleClaim ==
    /\ txStatus = "COMMITTED"
    /\ outboxStatus = "delivering"
    /\ orphanedClaim = TRUE
    /\ \A w \in Workers : workerState[w] = "IDLE"
    /\ outboxStatus' = "pending"
    /\ orphanedClaim' = FALSE
    /\ queuedJobs' = IF queuedJobs < 4 THEN queuedJobs + 1 ELSE queuedJobs
    /\ UNCHANGED <<
        txStatus, bizPersisted, attempts, afterCommitPending,
        workerState, httpSuccessCount, crashCount, dupDispatchCount, webhookActive
       >>

SweepRedispatchPending ==
    /\ txStatus = "COMMITTED"
    /\ outboxStatus = "pending"
    /\ queuedJobs = 0
    /\ ~afterCommitPending
    /\ queuedJobs' = 1
    /\ UNCHANGED <<
        txStatus, bizPersisted, outboxStatus, attempts, afterCommitPending,
        workerState, httpSuccessCount, crashCount, dupDispatchCount, webhookActive, orphanedClaim
       >>

TerminalStutter ==
    /\ (txStatus = "ROLLED_BACK")
       \/ (txStatus = "COMMITTED" /\ outboxStatus \in {"success", "failed"} /\ queuedJobs = 0 /\ \A w \in Workers : workerState[w] = "IDLE")
    /\ UNCHANGED vars

Next ==
    \/ BeginBusinessTxAndCreateOutbox
    \/ CommitBusinessTx
    \/ RollbackBusinessTx
    \/ RunAfterCommitEnqueue
    \/ AfterCommitEnqueueFailure
    \/ DuplicateQueueDelivery
    \/ \E w \in Workers :
           \/ WorkerClaimJob(w)
           \/ WorkerValidateAndStartHttp(w)
           \/ WorkerHttpSuccess(w)
           \/ WorkerHttpTransientFail(w)
           \/ WorkerCrashMidClaim(w)
    \/ SweepReleaseStaleClaim
    \/ SweepRedispatchPending
    \/ TerminalStutter

Fairness ==
    /\ WF_vars(CommitBusinessTx \/ RollbackBusinessTx)
    /\ WF_vars(RunAfterCommitEnqueue)
    /\ \A w \in Workers :
           /\ WF_vars(WorkerClaimJob(w))
           /\ WF_vars(WorkerValidateAndStartHttp(w))
           /\ WF_vars(WorkerHttpSuccess(w) \/ WorkerHttpTransientFail(w))
    /\ WF_vars(SweepReleaseStaleClaim)
    /\ WF_vars(SweepRedispatchPending)

Spec == Init /\ [][Next]_vars /\ Fairness

(* ---- Safety Invariants ---- *)

OutboxCommitAtomicity ==
    /\ (txStatus \in {"NONE", "ROLLED_BACK"}) =>
           (~bizPersisted /\ outboxStatus = "ABSENT" /\ ~afterCommitPending /\ queuedJobs = 0 /\ httpSuccessCount = 0)
    /\ (txStatus = "IN_TX") =>
           (bizPersisted /\ outboxStatus = "pending" /\ queuedJobs = 0 /\ httpSuccessCount = 0)
    /\ (txStatus = "COMMITTED") =>
           (bizPersisted /\ outboxStatus \in {"pending", "delivering", "success", "failed"})

MutualExclusionClaim ==
    LET activeWorkers == {w \in Workers : workerState[w] /= "IDLE"} IN
    /\ Cardinality(activeWorkers) <= 1
    /\ (Cardinality(activeWorkers) = 1) => (outboxStatus = "delivering" /\ ~orphanedClaim)
    /\ (outboxStatus = "delivering") => ((Cardinality(activeWorkers) = 1) \/ orphanedClaim)
    /\ httpSuccessCount <= 1
    /\ (httpSuccessCount = 1) => (outboxStatus = "success")

(* ---- Liveness Property ---- *)

EventualDeliveryOrFailure ==
    (txStatus = "COMMITTED") ~> (outboxStatus \in {"success", "failed"})

=============================================================================
