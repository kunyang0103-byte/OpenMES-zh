import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { EventEmitter } from "node:events";

import {
  computeBackoffMs,
  createGateway,
  isGoodStatusCode,
  JsonlOutbox,
  resolveSecurityConfig,
} from "./index.js";

const fakeEnums = {
  MessageSecurityMode: {
    None: 1,
    Sign: 2,
    SignAndEncrypt: 3,
  },
  SecurityPolicy: {
    None: "http://opcfoundation.org/UA/SecurityPolicy#None",
    Basic256Sha256: "http://opcfoundation.org/UA/SecurityPolicy#Basic256Sha256",
  },
  AttributeIds: { Value: 13 },
  TimestampsToReturn: { Both: 2 },
};

function makeTempOutboxPath(name = "outbox.jsonl") {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "opcua-gw-test-"));
  return { dir, filePath: path.join(dir, name) };
}

test("resolveSecurityConfig fails closed on unknown, missing, or mismatched security settings", () => {
  assert.deepEqual(
    resolveSecurityConfig({ security_mode: "None", security_policy: "None" }, fakeEnums),
    { securityMode: 1, securityPolicy: fakeEnums.SecurityPolicy.None }
  );
  assert.deepEqual(
    resolveSecurityConfig({ security_mode: "SignAndEncrypt", security_policy: "Basic256Sha256" }, fakeEnums),
    { securityMode: 3, securityPolicy: fakeEnums.SecurityPolicy.Basic256Sha256 }
  );

  for (const badCfg of [
    {},
    { security_mode: "UnknownMode", security_policy: "None" },
    { security_mode: "None", security_policy: "UnknownPolicy" },
    { security_mode: "Basic128", security_policy: "Basic128Rsa15" },
    { security_mode: "toString", security_policy: "None" },
    { security_mode: "SignAndEncrypt", security_policy: "None" },
    { security_mode: "None", security_policy: "Basic256Sha256" },
    { security_mode: null, security_policy: null },
  ]) {
    assert.throws(() => resolveSecurityConfig(badCfg, fakeEnums), /Unsupported|Incompatible/);
  }
});

test("isGoodStatusCode filters non-Good OPC UA DataValue status codes", () => {
  assert.equal(isGoodStatusCode({ isGood: () => true, value: 0, name: "Good" }), true);
  assert.equal(isGoodStatusCode({ value: 0x00000000 }), true);
  assert.equal(isGoodStatusCode({ name: "Good" }), true);

  assert.equal(isGoodStatusCode({ isGood: () => false, value: 0x80000000, name: "Bad" }), false);
  assert.equal(isGoodStatusCode({ isGood: () => false, value: 0x40000000, name: "Uncertain" }), false);
  assert.equal(isGoodStatusCode({ value: 0x80870000 }), false);
  assert.equal(isGoodStatusCode({ value: 0x40920000 }), false);
  assert.equal(isGoodStatusCode({ name: "BadNodeIdUnknown" }), false);
  assert.equal(isGoodStatusCode(null), false);
  assert.equal(isGoodStatusCode(undefined), false);
});

test("subscribeTags drops non-Good status codes and queues Good readings", async () => {
  const { dir, filePath } = makeTempOutboxPath();
  try {
    const item = new EventEmitter();
    const fakeSub = { monitor: async () => item };
    const sent = [];

    const gw = createGateway(
      { OPENMES_API_TOKEN: "tok", OPCUA_CONNECTION_ID: "7", OUTBOX_FILE: filePath },
      {
        fetch: async (url, init) => {
          if (url.endsWith("/signals")) {
            sent.push(JSON.parse(init.body));
            return { ok: true, status: 200, json: async () => ({ accepted: 1, rejected: [] }) };
          }
          return { ok: true, status: 200, json: async () => ({}) };
        },
        now: () => 1700000000000,
      }
    );

    const cfg = {
      opcua: { publishing_interval_ms: 500 },
      tags: [{ id: 9, name: "Counter", node_id: "ns=2;s=Counter", signal_type: "good_count" }],
    };

    await gw.subscribeTags(fakeSub, cfg, fakeEnums);

    item.emit("changed", { statusCode: { isGood: () => false, name: "BadSensorFailure", value: 0x80000000 }, value: { value: 0 } });
    item.emit("changed", { statusCode: { isGood: () => false, name: "UncertainInitialValue", value: 0x40000000 }, value: { value: 12 } });
    item.emit("changed", { statusCode: null, value: { value: 55 } });
    item.emit("changed", { statusCode: { isGood: () => true, name: "Good", value: 0 }, value: { value: 42 } });

    await gw.flushOutbox();

    assert.equal(sent.length, 1);
    assert.equal(sent[0].readings.length, 1);
    assert.equal(sent[0].readings[0].value, 42);
    assert.equal(sent[0].readings[0].tag_id, 9);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("JsonlOutbox persists to disk, skips corrupt lines on reload, and compacts after removal", () => {
  const { dir, filePath } = makeTempOutboxPath();
  try {
    const logs = [];
    const ob1 = new JsonlOutbox({ filePath, maxItems: 3, logger: (m) => logs.push(m) });
    ob1.push({ tag_id: 1, value: 10, ts: "2026-12-10T00:00:00Z", event_id: "e1" });
    ob1.push({ tag_id: 1, value: 11, ts: "2026-12-10T00:00:01Z", event_id: "e2" });

    // Simulate corrupt partial trailing line from an unclean power loss.
    fs.appendFileSync(filePath, '{"broken": \n', "utf8");

    const ob2 = new JsonlOutbox({ filePath, maxItems: 3, logger: (m) => logs.push(m) });
    assert.equal(ob2.length, 2);
    assert.deepEqual(
      ob2.all().map((r) => r.event_id),
      ["e1", "e2"]
    );
    assert.ok(logs.some((m) => m.includes("corrupt")));

    // Pushing past maxItems drops oldest and compacts disk file.
    ob2.push({ tag_id: 1, value: 12, ts: "2026-12-10T00:00:02Z", event_id: "e3" });
    ob2.push({ tag_id: 1, value: 13, ts: "2026-12-10T00:00:03Z", event_id: "e4" });
    assert.deepEqual(
      ob2.all().map((r) => r.event_id),
      ["e2", "e3", "e4"]
    );

    // Removing acknowledged batch removes them from disk too.
    ob2.remove([ob2.peek(2)[0], ob2.peek(2)[1]]);
    const ob3 = new JsonlOutbox({ filePath, maxItems: 3 });
    assert.deepEqual(
      ob3.all().map((r) => r.event_id),
      ["e4"]
    );
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("flushOutbox uses jittered exponential backoff on 401/403/5xx without losing readings", async () => {
  const { dir, filePath } = makeTempOutboxPath();
  try {
    const waits = [];
    const statuses = [401, 403, 500, 503, 200];
    let idx = 0;

    const gw = createGateway(
      {
        OPENMES_API_TOKEN: "tok",
        OPCUA_CONNECTION_ID: "3",
        OUTBOX_FILE: filePath,
        RETRY_MS: "100",
        MAX_BACKOFF_MS: "1000",
      },
      {
        random: () => 0.5, // deterministic midpoint jitter check
        delay: async (ms) => {
          waits.push(ms);
        },
        fetch: async () => {
          const status = statuses[idx++] ?? 200;
          return {
            ok: status >= 200 && status < 300,
            status,
            json: async () => ({ accepted: 1, rejected: [] }),
            text: async () => "error",
          };
        },
      }
    );

    gw.queueReading({ id: 5 }, 100);
    await gw.flushOutbox();

    // Attempts 1..4: caps 100, 200, 400, 800 * 0.5 jitter => 50, 100, 200, 400
    assert.deepEqual(waits, [50, 100, 200, 400]);
    assert.equal(gw.outbox.length, 0);

    // Verify full jitter helper bounds across attempts.
    assert.equal(computeBackoffMs(1, { baseMs: 1000, maxMs: 8000, random: () => 0 }), 0);
    assert.equal(computeBackoffMs(3, { baseMs: 1000, maxMs: 8000, random: () => 1 }), 4000);
    assert.equal(computeBackoffMs(10, { baseMs: 1000, maxMs: 8000, random: () => 1 }), 8000);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("shutdown drains queued outbox readings gracefully and keeps unsent readings persisted on timeout", async () => {
  // Case 1: Backend accepts readings during shutdown drain.
  {
    const { dir, filePath } = makeTempOutboxPath();
    try {
      const delivered = [];
      let allowFlush = false;
      const gw = createGateway(
        {
          OPENMES_API_TOKEN: "tok",
          OPCUA_CONNECTION_ID: "4",
          OUTBOX_FILE: filePath,
          DRAIN_TIMEOUT_MS: "2000",
          BATCH_SIZE: "2",
        },
        {
          delay: async () => {},
          fetch: async (_url, init) => {
            if (!allowFlush) {
              return { ok: false, status: 503, text: async () => "unavailable" };
            }
            delivered.push(JSON.parse(init.body).readings);
            return { ok: true, status: 200, json: async () => ({ accepted: 2, rejected: [] }) };
          },
        }
      );

      // Persist readings while backend is unavailable.
      gw.outbox.push({ tag_id: 1, value: 1, ts: "2026-12-10T00:00:00Z", event_id: "d1" });
      gw.outbox.push({ tag_id: 1, value: 2, ts: "2026-12-10T00:00:01Z", event_id: "d2" });
      gw.outbox.push({ tag_id: 1, value: 3, ts: "2026-12-10T00:00:02Z", event_id: "d3" });

      allowFlush = true;
      await gw.shutdown();

      assert.equal(delivered.flat().length, 3);
      assert.equal(gw.outbox.length, 0);
      assert.equal(new JsonlOutbox({ filePath }).length, 0);
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  }

  // Case 2: Backend remains down past drain timeout; readings remain safely on disk.
  {
    const { dir, filePath } = makeTempOutboxPath();
    try {
      let fakeTime = 1000;
      const gw = createGateway(
        {
          OPENMES_API_TOKEN: "tok",
          OPCUA_CONNECTION_ID: "4",
          OUTBOX_FILE: filePath,
          DRAIN_TIMEOUT_MS: "500",
          RETRY_MS: "300",
        },
        {
          now: () => fakeTime,
          random: () => 1,
          delay: async (ms) => {
            fakeTime += ms;
          },
          fetch: async () => ({ ok: false, status: 503, text: async () => "down" }),
        }
      );

      gw.outbox.push({ tag_id: 1, value: 9, ts: "2026-12-10T00:00:00Z", event_id: "persist-1" });
      await gw.shutdown();

      const reloaded = new JsonlOutbox({ filePath });
      assert.equal(reloaded.length, 1);
      assert.equal(reloaded.all()[0].event_id, "persist-1");
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  }
});

test("runOnce refuses to connect when OPC UA security settings are unknown", async () => {
  const { dir, filePath } = makeTempOutboxPath();
  let gw;
  try {
    let clientCreated = false;
    gw = createGateway(
      { OPENMES_API_TOKEN: "tok", OPCUA_CONNECTION_ID: "1", OUTBOX_FILE: filePath },
      {
        opcua: {
          ...fakeEnums,
          OPCUAClient: {
            create: () => {
              clientCreated = true;
              return {};
            },
          },
        },
        fetch: async (url) => {
          if (url.endsWith("/gateway-config")) {
            return {
              ok: true,
              status: 200,
              json: async () => ({
                connection: { id: 1, name: "PLC", is_active: true },
                opcua: {
                  endpoint_url: "opc.tcp://plc:4840",
                  security_mode: "BogusMode",
                  security_policy: "None",
                },
                tags: [],
              }),
            };
          }
          return { ok: true, status: 200, json: async () => ({}) };
        },
      }
    );

    await assert.rejects(() => gw.runOnce(), /Unsupported or unknown OPC UA security_mode/);
    assert.equal(clientCreated, false);
  } finally {
    await gw?.shutdown().catch(() => {});
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
