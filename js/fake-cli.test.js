// The jofotara-fake command: help, version, a bad port and a busy port end with a clear message, not a stack trace.
import { test } from "node:test";
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { createServer } from "node:net";
import { fileURLToPath } from "node:url";

const CLI = fileURLToPath(new URL("./fake-server.js", import.meta.url));
const VERSION = JSON.parse(readFileSync(new URL("../package.json", import.meta.url), "utf8")).version;

function run(...args) {
  const r = spawnSync(process.execPath, [CLI, ...args], { encoding: "utf8", timeout: 10_000 });
  return { code: r.status, out: r.stdout, err: r.stderr };
}

test("--help and -h print the usage and exit 0", () => {
  for (const flag of ["--help", "-h"]) {
    const r = run(flag);
    assert.equal(r.code, 0, flag);
    assert.match(r.out, /Usage: jofotara-fake \[port\]/);
  }
});

test("--version prints the version from package.json", () => {
  const r = run("--version");
  assert.equal(r.code, 0);
  assert.equal(r.out.trim(), VERSION);
});

test("a port that is not a number from 0 to 65535 is a usage error (exit 2)", () => {
  for (const port of ["abc", "-1", "65536", "80.5", ""]) {
    const r = run(port);
    assert.equal(r.code, 2, `port ${JSON.stringify(port)}`);
    assert.match(r.err, /Usage: jofotara-fake \[port\]/);
    assert.doesNotMatch(r.err, /\n\s+at /, "no stack trace");
  }
});

test("an unknown option and a second argument are usage errors (exit 2)", () => {
  assert.equal(run("--port").code, 2);
  assert.equal(run("9000", "9001").code, 2);
});

test("a busy port gives a one-line message and exit 1", async () => {
  const busy = createServer();
  await new Promise((resolve) => busy.listen(0, "127.0.0.1", resolve));
  try {
    const { port } = busy.address();
    const r = await new Promise((resolve) => {
      // spawnSync would block the event loop that keeps the busy port open, so this one is async.
      import("node:child_process").then(({ execFile }) => {
        execFile(process.execPath, [CLI, String(port)], { encoding: "utf8", timeout: 10_000 }, (error, out, err) =>
          resolve({ code: error ? error.code : 0, out, err }),
        );
      });
    });
    assert.equal(r.code, 1);
    assert.match(r.err, new RegExp(`port ${port} is already in use`));
    assert.doesNotMatch(r.err, /\n\s+at /, "no stack trace");
  } finally {
    busy.close();
  }
});
