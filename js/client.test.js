import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { JofotaraClient, JofotaraError, classifyResponse, buildInvoice, ENDPOINT } from "./index.js";
import { startFakeServer } from "./fake-server.js";

const cases = new URL("../tests/cases/", import.meta.url);
const xml = buildInvoice(JSON.parse(readFileSync(new URL("sales-cash.json", cases), "utf8"))).xml;

let fake;
const client = (extra = {}) => new JofotaraClient({ clientId: "test-client", secretKey: "test-secret", endpoint: fake.url, ...extra });
before(async () => {
  fake = await startFakeServer();
});
after(() => fake.close());

for (const spec of JSON.parse(readFileSync(new URL("_responses.json", cases), "utf8"))) {
  test(`answer: ${spec.name}`, () => {
    const result = classifyResponse(spec.httpStatus, spec.body);
    assert.equal(result.outcome, spec.outcome);
    assert.equal(result.alreadySubmitted, spec.alreadySubmitted);
    assert.equal(result.message, spec.message);
    assert.equal(result.qr !== null, spec.outcome === "accepted");
    if ("errorCount" in spec) assert.equal(result.errors.length, spec.errorCount);
    if ("bodyType" in spec) assert.equal(typeof result.body === "string" ? "text" : "object", spec.bodyType);
  });
}

test("the request is the one the guide describes (p96)", async () => {
  fake.requests.length = 0;
  const result = await client().submit(xml);
  assert.equal(result.outcome, "accepted");
  const [request] = fake.requests;
  assert.equal(request.method, "POST");
  assert.equal(request.path, "/core/invoices/");
  assert.equal(request.headers["client-id"], "test-client");
  assert.equal(request.headers["secret-key"], "test-secret");
  assert.equal(request.headers["content-type"], "application/json");
  const body = JSON.parse(request.body);
  assert.deepEqual(Object.keys(body), ["invoice"]);
  assert.equal(Buffer.from(body.invoice, "base64").toString("utf8"), xml);
});

test("sending the same invoice again says already submitted", async () => {
  const again = await client().submit(xml);
  assert.equal(again.alreadySubmitted, true);
  assert.equal(again.outcome, "accepted");
});

test("the fake server returns the invoice number unescaped", async () => {
  const data = JSON.parse(readFileSync(new URL("escaping-and-decimals.json", cases), "utf8"));
  const result = await client().submit(buildInvoice(data).xml);
  assert.equal(result.number, "A&B/<1>");
});

test("wrong keys", async () => {
  const result = await client({ secretKey: "nope" }).submit(xml);
  assert.equal(result.outcome, "unauthorized");
});

test("a timeout is unknown, not rejected, and is not retried", async () => {
  fake.requests.length = 0;
  fake.queue.push({ status: 200, body: "{}", delayMs: 500 });
  const result = await client({ timeoutMs: 60 }).submit(xml);
  assert.equal(result.outcome, "unknown");
  assert.equal(result.httpStatus, null);
  assert.match(result.message, /timeout/);
  assert.equal(fake.requests.length, 1);
});

test("a redirect is not followed", async () => {
  fake.requests.length = 0;
  fake.queue.push({ status: 307, headers: { Location: fake.url }, body: "" });
  const result = await client().submit(xml);
  assert.equal(result.outcome, "unknown");
  assert.equal(fake.requests.length, 1);
});

test("a refused connection is unknown and does not leak the secret", async () => {
  const closed = await startFakeServer();
  const url = closed.url;
  await closed.close();
  const result = await new JofotaraClient({ clientId: "id", secretKey: "TOPSECRET", endpoint: url }).submit(xml);
  assert.equal(result.outcome, "unknown");
  assert.ok(!JSON.stringify(result).includes("TOPSECRET"));
});

test("the secret is not visible on the client object", () => {
  const made = new JofotaraClient({ clientId: "id", secretKey: "TOPSECRET" });
  assert.ok(!JSON.stringify(made).includes("TOPSECRET"));
  assert.ok(!Object.values(made).includes("TOPSECRET"));
});

test("bad credentials are refused without echoing them", () => {
  for (const secretKey of ["", "a b", "abc\r\nX: 1", undefined, 5]) {
    assert.throws(
      () => new JofotaraClient({ clientId: "id", secretKey }),
      (e) => e instanceof JofotaraError && e.field === "secretKey" && !e.message.includes("X: 1"),
    );
  }
});

test("the endpoint must be https, or http on this computer", () => {
  const make = (endpoint) => new JofotaraClient({ clientId: "id", secretKey: "k", endpoint });
  for (const bad of ["http://example.com/", "http://localhost.example.com/", "ftp://localhost/", "https://u:p@example.com/", "nonsense"]) {
    assert.throws(() => make(bad), JofotaraError, bad);
  }
  for (const good of [ENDPOINT, "http://localhost:1/", "http://127.0.0.1:1/", "http://[::1]:1/"]) make(good);
  assert.equal(ENDPOINT, "https://backend.jofotara.gov.jo/core/invoices/");
});

test("a bad timeout or fetch is refused at once, not reported later as a send that may have arrived", () => {
  const make = (options) => new JofotaraClient({ clientId: "a", secretKey: "b", ...options });
  for (const timeoutMs of [-1, 0, 1.5, Infinity, "30", null]) {
    assert.throws(() => make({ timeoutMs }), (e) => e instanceof JofotaraError && e.field === "timeoutMs", String(timeoutMs));
  }
  assert.throws(() => make({ fetch: "nope" }), (e) => e instanceof JofotaraError && e.field === "fetch");
  make({ timeoutMs: 1 });
});

test("only built XML can be sent", async () => {
  await assert.rejects(client().submit("<Invoice/>"), JofotaraError);
  await assert.rejects(client().submit({}), JofotaraError);
});
