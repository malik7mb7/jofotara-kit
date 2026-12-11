import { test } from "node:test";
import assert from "node:assert/strict";
import { findPython } from "./python.mjs";

test("python3 is used when it exists, python otherwise", () => {
  assert.equal(findPython(["python3", "python"], () => true), "python3");
  assert.equal(findPython(["python3", "python"], (cmd) => cmd === "python"), "python");
  assert.equal(findPython(["python3", "python"], () => false), null);
});

test("npm run test:py does not call a bare python", async () => {
  const { readFile } = await import("node:fs/promises");
  const pkg = JSON.parse(await readFile(new URL("../package.json", import.meta.url), "utf8"));
  assert.match(pkg.scripts["test:py"], /^node scripts\/python\.mjs /);
});
