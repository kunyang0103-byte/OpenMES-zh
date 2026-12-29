/**
 * OpenMES OPC UA Gateway
 * ----------------------
 * OpenMES cannot speak OPC UA natively (binary protocol, security policies,
 * X.509 secure channel). This sidecar connects to an OPC UA server, subscribes
 * to the nodes configured in OpenMES, and forwards every value change to the
 * OpenMES machine-signal ingest API — where it flows through the exact same
 * pipeline as Modbus and MQTT.
 *
 * Required env:
 *   OPENMES_API_URL        e.g. http://backend:8000
 *   OPENMES_API_TOKEN      machine gateway token (Settings → API Tokens)
 *   OPCUA_CONNECTION_ID    machine_connection id (protocol = opcua)
 * Optional:
 *   HEARTBEAT_MS           default 10000
 *   RECONNECT_MS           default 5000
 *   MAX_BACKOFF_MS         default 60000
 *   OUTBOX_FILE            default <tmpdir>/opcua-outbox-<id>.jsonl
 *   DRAIN_TIMEOUT_MS       default 5000
 */
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { pathToFileURL } from "node:url";

export const SECURITY_MODE_KEYS = Object.freeze({
  None: "None",
  Sign: "Sign",
  SignAndEncrypt: "SignAndEncrypt",
});

export const SECURITY_POLICY_KEYS = Object.freeze({
  None: "None",
  Basic256Sha256: "Basic256Sha256",
});

/**
 * Resolve OPC UA security mode & policy fail-closed: unknown, missing, or
 * mismatched combinations throw instead of silently downgrading to None.
 */
export function resolveSecurityConfig(opcuaCfg, opcuaEnums) {
  const modeKey = opcuaCfg?.security_mode;
  const policyKey = opcuaCfg?.security_policy;

  if (typeof modeKey !== "string" || !Object.hasOwn(SECURITY_MODE_KEYS, modeKey)) {
    throw new Error(`Unsupported or unknown OPC UA security_mode: ${String(modeKey)}`);
  }
  if (typeof policyKey !== "string" || !Object.hasOwn(SECURITY_POLICY_KEYS, policyKey)) {
    throw new Error(`Unsupported or unknown OPC UA security_policy: ${String(policyKey)}`);
  }
  if ((modeKey === "None") !== (policyKey === "None")) {
    throw new Error(`Incompatible OPC UA security_mode (${modeKey}) and security_policy (${policyKey})`);
  }

  const modeMap = opcuaEnums?.MessageSecurityMode;
  const policyMap = opcuaEnums?.SecurityPolicy;
  const securityMode = modeMap ? modeMap[modeKey] : modeKey;
  const securityPolicy = policyMap ? policyMap[policyKey] : policyKey;

  if (securityMode === undefined || securityPolicy === undefined) {
    throw new Error(`OPC UA security enum unavailable for ${modeKey}/${policyKey}`);
  }

  return { securityMode, securityPolicy };
}

/**
 * OPC UA StatusCode check: accept only Good status codes (severity bits 00).
 * Missing/Bad/Uncertain status codes are rejected fail-closed.
 */
export function isGoodStatusCode(statusCode) {
  if (!statusCode) return false;
  if (typeof statusCode.isGood === "function") {
    return Boolean(statusCode.isGood());
  }
  if (typeof statusCode.value === "number" && Number.isFinite(statusCode.value)) {
    return ((statusCode.value >>> 0) & 0xc0000000) === 0;
  }
  if (typeof statusCode.name === "string") {
    return statusCode.name === "Good" || statusCode.name.startsWith("Good");
  }
  return false;
}

/**
 * Full-jitter exponential backoff in [0, min(maxMs, baseMs * 2^(attempt-1))].
 */
export function computeBackoffMs(attempt, { baseMs = 2000, maxMs = 60000, random = Math.random } = {}) {
  const safeAttempt = Math.max(1, Number(attempt) || 1);
  const cap = Math.min(maxMs, baseMs * 2 ** (safeAttempt - 1));
  const factor = Math.min(1, Math.max(0, Number(random())));
  return Math.round(cap * factor);
}

/**
 * Durable JSONL-backed outbox queue. Appends each reading to disk as a JSON
 * line, compacts atomically via temp file + rename when trimmed or drained, and
 * skips corrupted lines on reload so one bad line never blocks recovery.
 */
export class JsonlOutbox {
  constructor({ filePath = null, maxItems = 10000, logger = console.log } = {}) {
    this.filePath = filePath;
    this.maxItems = Math.max(1, maxItems);
    this.logger = logger;
    this.items = [];
    if (this.filePath) {
      this.#load();
    }
  }

  #ensureDir() {
    if (!this.filePath) return;
    fs.mkdirSync(path.dirname(this.filePath), { recursive: true });
  }

  #writeAtomic() {
    if (!this.filePath) return;
    this.#ensureDir();
    const tmpPath = `${this.filePath}.tmp-${process.pid}-${Date.now()}`;
    const body = this.items.map((item) => JSON.stringify(item)).join("\n") + (this.items.length > 0 ? "\n" : "");
    fs.writeFileSync(tmpPath, body, "utf8");
    fs.renameSync(tmpPath, this.filePath);
  }

  #load() {
    if (!fs.existsSync(this.filePath)) return;
    const raw = fs.readFileSync(this.filePath, "utf8");
    const lines = raw.split(/\r?\n/);
    let hadCorrupt = false;
    for (const line of lines) {
      const trimmed = line.trim();
      if (!trimmed) continue;
      try {
        const parsed = JSON.parse(trimmed);
        if (parsed && typeof parsed === "object" && parsed.event_id) {
          this.items.push(parsed);
        } else {
          hadCorrupt = true;
        }
      } catch {
        hadCorrupt = true;
        this.logger(`outbox reload: skipping corrupt JSONL line`);
      }
    }
    if (this.items.length > this.maxItems) {
      const dropped = this.items.length - this.maxItems;
      this.items.splice(0, dropped);
      this.logger(`outbox reload: trimmed ${dropped} oldest readings`);
      this.#writeAtomic();
    } else if (hadCorrupt) {
      this.#writeAtomic();
    }
  }

  get length() {
    return this.items.length;
  }

  peek(limit) {
    return this.items.slice(0, limit);
  }

  all() {
    return [...this.items];
  }

  push(entry) {
    this.items.push(entry);
    if (this.items.length > this.maxItems) {
      const dropped = this.items.splice(0, this.items.length - this.maxItems);
      this.logger(`outbox full: dropped ${dropped.length} oldest readings`);
      this.#writeAtomic();
      return;
    }
    if (this.filePath) {
      this.#ensureDir();
      fs.appendFileSync(this.filePath, `${JSON.stringify(entry)}\n`, "utf8");
    }
  }

  /**
   * Remove posted entries by identity/event_id (safe even if overflow trimmed
   * head items while a post was in flight) and persist the compacted remainder.
   */
  remove(batch) {
    if (batch.length === 0) return;
    const sentRefs = new Set(batch);
    const sentIds = new Set(batch.map((item) => item.event_id).filter(Boolean));
    for (let i = this.items.length - 1; i >= 0; i--) {
      const item = this.items[i];
      if (sentRefs.has(item) || (item.event_id && sentIds.has(item.event_id))) {
        this.items.splice(i, 1);
      }
    }
    this.#writeAtomic();
  }
}

async function within(promise, ms, onTimeout = () => {}) {
  let timer;
  try {
    await Promise.race([
      promise,
      new Promise((resolve) => {
        timer = setTimeout(() => {
          onTimeout();
          resolve();
        }, ms);
      }),
    ]);
  } finally {
    clearTimeout(timer);
  }
}

const DEACTIVATED = "Connection is deactivated in OpenMES - not reading the machine";

/** Thrown to start over with the new settings; not an outage. */
export class ConfigChanged extends Error {}

const configKey = (cfg) =>
  JSON.stringify({ active: cfg.connection?.is_active, opcua: cfg.opcua, tags: cfg.tags });

export function createGateway(env = {}, deps = {}) {
  const API_URL = env.OPENMES_API_URL || "http://localhost:8000";
  const API_TOKEN = env.OPENMES_API_TOKEN || "";
  const CONNECTION_ID = String(env.OPCUA_CONNECTION_ID || "1");
  const HEARTBEAT_MS = parseInt(env.HEARTBEAT_MS || "10000", 10);
  const RECONNECT_MS = parseInt(env.RECONNECT_MS || "5000", 10);
  const CONFIG_REFRESH_MS = parseInt(env.CONFIG_REFRESH_MS || "60000", 10);
  const OUTBOX_MAX = parseInt(env.OUTBOX_MAX || "10000", 10);
  const BATCH_SIZE = parseInt(env.BATCH_SIZE || "500", 10);
  const RETRY_MS = parseInt(env.RETRY_MS || "2000", 10);
  const MAX_BACKOFF_MS = parseInt(env.MAX_BACKOFF_MS || "60000", 10);
  const REQUEST_TIMEOUT_MS = parseInt(env.REQUEST_TIMEOUT_MS || "5000", 10);
  const CLOSE_TIMEOUT_MS = parseInt(env.CLOSE_TIMEOUT_MS || "5000", 10);
  const DRAIN_TIMEOUT_MS = parseInt(env.DRAIN_TIMEOUT_MS || "5000", 10);
  const OUTBOX_FILE =
    env.OUTBOX_FILE !== undefined
      ? env.OUTBOX_FILE
      : path.join(os.tmpdir(), `opcua-outbox-${CONNECTION_ID}.jsonl`);

  const fetchImpl = deps.fetch ?? fetch;
  const randomImpl = deps.random ?? Math.random;
  const nowImpl = deps.now ?? Date.now;
  const log = deps.logger ?? ((...a) => console.log(new Date().toISOString(), ...a));
  const loadOpcua =
    deps.loadOpcua ??
    (deps.opcua ? async () => deps.opcua : () => import("node-opcua-client"));

  const outbox =
    deps.outbox ??
    new JsonlOutbox({
      filePath: OUTBOX_FILE,
      maxItems: OUTBOX_MAX,
      logger: log,
    });

  const api = (p) => `${API_URL}/api/v1${p}`;
  const authHeaders = {
    Authorization: `Bearer ${API_TOKEN}`,
    "Content-Type": "application/json",
    Accept: "application/json",
  };

  let opcuaProblem = null;
  let heartbeatTimer = null;
  let closeOpcua = null;
  let stopping = false;
  let shutdownPromise = null;
  let readingSeq = 0;
  let activeFlushPromise = null;
  let outboxFailures = 0;
  const stop = new AbortController();
  const sleepers = new Map();
  let activeDrainPromise = null;
  let drainDeadline = null;
  let posting = null;

  function interruptibleDelay(ms, loop) {
    return new Promise((resolve, reject) => {
      let timer;
      const wake = () => {
        sleepers.delete(wake);
        clearTimeout(timer);
        resolve();
      };
      sleepers.set(wake, loop);
      if (deps.delay) {
        Promise.resolve().then(() => deps.delay(ms)).then(wake, (error) => {
          sleepers.delete(wake);
          reject(error);
        });
      } else {
        timer = setTimeout(wake, ms);
      }
    });
  }

  function wakeSleepers(loop) {
    for (const [wake, owner] of sleepers) {
      if (!loop || owner === loop) wake();
    }
  }

  async function fetchConfig() {
    const res = await fetchImpl(api(`/machine-connections/${CONNECTION_ID}/gateway-config`), {
      headers: authHeaders,
      signal: AbortSignal.any([stop.signal, AbortSignal.timeout(REQUEST_TIMEOUT_MS)]),
    });
    if (res.status === 401) {
      throw new Error(
        "config fetch failed: 401 - OPENMES_API_TOKEN is invalid or revoked. " +
          "Create a machine gateway token in OpenMES (Settings → API Tokens)."
      );
    }
    if (res.status === 403) {
      throw new Error("config fetch failed: 403 - the token is not allowed to use the machine gateway API.");
    }
    if (res.status === 404) {
      throw new Error(`config fetch failed: 404 - no machine connection with id ${CONNECTION_ID} (OPCUA_CONNECTION_ID).`);
    }
    if (!res.ok) throw new Error(`config fetch failed: ${res.status}`);
    return res.json();
  }

  async function postBatch(batch, timeoutMs = REQUEST_TIMEOUT_MS * 2) {
    let res;
    posting = new AbortController();
    try {
      res = await fetchImpl(api(`/machine-connections/${CONNECTION_ID}/signals`), {
        method: "POST",
        headers: authHeaders,
        body: JSON.stringify({ readings: batch }),
        signal: AbortSignal.any([posting.signal, AbortSignal.timeout(Math.max(1, timeoutMs))]),
      });
    } catch (e) {
      outboxFailures += 1;
      const waitMs = computeBackoffMs(outboxFailures, {
        baseMs: RETRY_MS,
        maxMs: MAX_BACKOFF_MS,
        random: randomImpl,
      });
      log(`post readings error: ${e.message} - ${outbox.length} queued, retrying in ${waitMs}ms`);
      return { ok: false, waitMs };
    }

    if (res.ok) {
      outboxFailures = 0;
      outbox.remove(batch);
      const body = await res.json().catch(() => ({}));
      for (const r of body.rejected ?? []) {
        log(`reading rejected for tag ${r.tag_id}: ${String(r.error).slice(0, 200)}`);
      }
      return { ok: true, waitMs: 0 };
    }

    if (res.status === 422) {
      outboxFailures = 0;
      const body = await res.text().catch(() => "");
      log(`readings rejected (422), dropping ${batch.length}: ${body.slice(0, 300)}`);
      outbox.remove(batch);
      return { ok: true, waitMs: 0 };
    }

    // 401/403/404/429/5xx: readings stay durably queued; back off with jitter.
    outboxFailures += 1;
    const waitMs = computeBackoffMs(outboxFailures, {
      baseMs: RETRY_MS,
      maxMs: MAX_BACKOFF_MS,
      random: randomImpl,
    });
    log(`post readings failed: HTTP ${res.status} - ${outbox.length} queued, retrying in ${waitMs}ms`);
    return { ok: false, waitMs, status: res.status };
  }

  function flushOutbox() {
    if (activeFlushPromise) return activeFlushPromise;
    if (!outbox.length || (stopping && drainDeadline === null)) return Promise.resolve();

    activeFlushPromise = (async () => {
      // Publish the promise before any synchronous dependency can re-enter.
      await Promise.resolve();
      try {
        while (outbox.length > 0 && (!stopping || drainDeadline !== null)) {
          const remaining = drainDeadline === null ? Infinity : drainDeadline - nowImpl();
          if (remaining <= 0) break;
          const batch = outbox.peek(BATCH_SIZE);
          const result = await postBatch(batch, Math.min(REQUEST_TIMEOUT_MS * 2, remaining));
          posting = null;
          if (!result.ok) {
            if (drainDeadline !== null) {
              const wait = Math.min(result.waitMs, drainDeadline - nowImpl());
              if (wait <= 0) break;
              await interruptibleDelay(wait, "flush");
            } else if (!stopping) {
              await interruptibleDelay(result.waitMs, "flush");
            }
          }
        }
      } finally {
        posting = null;
        activeFlushPromise = null;
      }
    })();

    return activeFlushPromise;
  }

  function drainOutbox(timeoutMs = DRAIN_TIMEOUT_MS) {
    if (activeDrainPromise) return activeDrainPromise;
    // A drain changes the deadline of the one existing sender. Never start
    // another HTTP request for a batch still awaiting acknowledgement.
    drainDeadline = nowImpl() + timeoutMs;
    wakeSleepers("flush");
    activeDrainPromise = within(flushOutbox(), timeoutMs, () => {
      posting?.abort();
      wakeSleepers("flush");
    }).finally(() => {
      drainDeadline = null;
      activeDrainPromise = null;
    });
    return activeDrainPromise;
  }

  function queueReading(tag, value) {
    const at = new Date(nowImpl());
    outbox.push({
      tag_id: tag.id,
      value,
      ts: at.toISOString(),
      event_id: `opcua-${CONNECTION_ID}-${tag.id}-${at.getTime()}-${++readingSeq}`,
    });
    if (!stopping) {
      flushOutbox();
    }
  }

  function handleMonitoredValue(tag, dataValue) {
    if (!isGoodStatusCode(dataValue?.statusCode)) {
      const statusLabel = dataValue?.statusCode?.name ?? dataValue?.statusCode?.value ?? "missing";
      log(`ignoring non-Good reading for ${tag.name} (${tag.node_id}): status=${statusLabel}`);
      return false;
    }
    const val = dataValue?.value?.value;
    if (val === undefined) {
      return false;
    }
    queueReading(tag, val);
    return true;
  }

  async function heartbeat() {
    try {
      await fetchImpl(api(`/machine-connections/${CONNECTION_ID}/heartbeat`), {
        method: "POST",
        headers: authHeaders,
        signal: AbortSignal.any([stop.signal, AbortSignal.timeout(REQUEST_TIMEOUT_MS)]),
        body: JSON.stringify(opcuaProblem ? { status: "error", message: opcuaProblem.slice(0, 500) } : {}),
      });
    } catch (e) {
      log("heartbeat error:", e.message);
    }
  }

  function watchConnection(client, session, subscription) {
    return new Promise((_, reject) => {
      const lost = (reason) => () => reject(new Error(reason));
      client.once("connection_lost", lost("connection lost"));
      session.once("keepalive_failure", lost("server stopped responding"));
      session.once("session_closed", lost("session closed"));
      subscription.once("terminated", lost("subscription terminated"));
      subscription.once("internal_error", (e) => reject(e));
    });
  }

  async function subscribeTags(subscription, cfg, opcua) {
    for (const tag of cfg.tags) {
      const item = await subscription.monitor(
        { nodeId: tag.node_id, attributeId: opcua.AttributeIds.Value },
        { samplingInterval: cfg.opcua.publishing_interval_ms || 1000, discardOldest: true, queueSize: 10 },
        opcua.TimestampsToReturn.Both
      );
      item.on("changed", (dataValue) => {
        handleMonitoredValue(tag, dataValue);
      });
      log(`monitoring ${tag.name} (${tag.node_id}) → ${tag.signal_type}`);
    }
  }

  function watchConfig(cfg) {
    let timer;
    let onStop;
    const changed = new Promise((_, reject) => {
      onStop = () => reject(new Error("gateway stopping"));
      stop.signal.addEventListener("abort", onStop, { once: true });
      timer = setInterval(async () => {
        try {
          if (configKey(await fetchConfig()) !== configKey(cfg)) {
            reject(new ConfigChanged("configuration changed in OpenMES"));
          }
        } catch {}
      }, CONFIG_REFRESH_MS);
    });
    changed.catch(() => {});
    return {
      changed,
      stop: () => {
        clearInterval(timer);
        stop.signal.removeEventListener("abort", onStop);
      },
    };
  }

  async function closeClient(client, session, subscription) {
    const closeSession = async () => {
      try {
        await subscription?.terminate();
        await session?.close();
      } catch {}
    };
    await within(closeSession(), CLOSE_TIMEOUT_MS);
    await within(client.disconnect().catch(() => {}), CLOSE_TIMEOUT_MS);
  }

  async function runOnce() {
    if (stopping) return;
    const cfg = await fetchConfig();
    if (stopping) return;
    if (!cfg.opcua) throw new Error("connection has no OPC UA config");
    const endpoint = cfg.opcua.endpoint_url;

    heartbeatTimer ??= setInterval(heartbeat, HEARTBEAT_MS);
    const config = watchConfig(cfg);
    let session;
    let subscription;
    let established = false;
    let closing;

    try {
      if (!cfg.connection.is_active) {
        opcuaProblem = DEACTIVATED;
        log(`${cfg.connection.name} is deactivated in OpenMES - waiting`);
        await heartbeat();
        try {
          await config.changed;
        } catch {}
        return;
      }

      const opcua = await Promise.race([config.changed, loadOpcua()]);
      if (stopping) return;
      const { securityMode, securityPolicy } = resolveSecurityConfig(cfg.opcua, opcua);

      log(`config: ${cfg.connection.name}, ${cfg.tags.length} nodes, endpoint ${endpoint}`);
      if (opcuaProblem === DEACTIVATED) opcuaProblem = null;
      opcuaProblem ??= `Connecting to ${endpoint}`;

      const client = opcua.OPCUAClient.create({
        applicationName: "OpenMES-Gateway",
        securityMode,
        securityPolicy,
        endpointMustExist: false,
        keepSessionAlive: true,
        connectionStrategy: { maxRetry: 3, initialDelay: 1000, maxDelay: 10000 },
      });

      client.on("backoff", (retry, delayMs) => log(`retry ${retry}, next in ${delayMs}ms`));

      const userIdentity =
        cfg.opcua.auth_mode === "username" && cfg.opcua.username
          ? { userName: cfg.opcua.username, password: cfg.opcua.password ?? env.OPCUA_PASSWORD ?? "" }
          : undefined;

      closeOpcua = () => (closing ??= closeClient(client, session, subscription));

      await Promise.race([config.changed, client.connect(endpoint)]);
      log("connected to OPC UA server");
      session = await Promise.race([config.changed, client.createSession(userIdentity)]);
      log("session created");

      subscription = opcua.ClientSubscription.create(session, {
        requestedPublishingInterval: cfg.opcua.publishing_interval_ms || 1000,
        requestedMaxKeepAliveCount: 10,
        requestedLifetimeCount: 100,
        maxNotificationsPerPublish: 100,
        publishingEnabled: true,
        priority: 10,
      });

      const connectionLost = watchConnection(client, session, subscription);
      await Promise.race([connectionLost, config.changed, subscribeTags(subscription, cfg, opcua)]);

      established = true;
      opcuaProblem = null;
      await heartbeat();
      await Promise.race([connectionLost, config.changed]);
    } catch (e) {
      if (stopping) return;
      if (e instanceof ConfigChanged) {
        log(`${e.message} - reconnecting with the new settings`);
        return;
      }
      opcuaProblem = `${established ? "Lost connection to" : "Cannot connect to"} ${endpoint}: ${e.message}`;
      await heartbeat();
      throw e;
    } finally {
      config.stop();
      await closeOpcua?.();
      closeOpcua = null;
    }
  }

  function shutdown() {
    if (shutdownPromise) return shutdownPromise;
    shutdownPromise = (async () => {
      stopping = true;
      stop.abort();
      wakeSleepers();
      clearInterval(heartbeatTimer);
      heartbeatTimer = null;
      await closeOpcua?.();
      await drainOutbox(DRAIN_TIMEOUT_MS);
    })();
    return shutdownPromise;
  }

  async function start() {
    if (!API_TOKEN) {
      log(
        "fatal: OPENMES_API_TOKEN is not set. Create a machine gateway token in OpenMES " +
          "(Settings → API Tokens) and set it in the .env file next to docker-compose.yml."
      );
    }

    if (outbox.length > 0 && !stopping) {
      flushOutbox();
    }

    let connectFailures = 0;
    while (!stopping) {
      try {
        await runOnce();
        connectFailures = 0;
      } catch (e) {
        if (stopping) break;
        connectFailures += 1;
        const waitMs = computeBackoffMs(connectFailures, {
          baseMs: RECONNECT_MS,
          maxMs: MAX_BACKOFF_MS,
          random: randomImpl,
        });
        log("fatal:", e.message, `- retrying in ${waitMs}ms`);
        await interruptibleDelay(waitMs, "reconnect");
      }
    }
  }

  return {
    outbox,
    fetchConfig,
    queueReading,
    handleMonitoredValue,
    flushOutbox,
    drainOutbox,
    subscribeTags,
    runOnce,
    start,
    shutdown,
  };
}

async function main() {
  const gateway = createGateway(process.env);
  const onSignal = async () => {
    await gateway.shutdown();
    process.exit(0);
  };
  process.once("SIGINT", onSignal);
  process.once("SIGTERM", onSignal);
  await gateway.start();
}

const isMain = process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url;
if (isMain) {
  main();
}
