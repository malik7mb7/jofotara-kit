#!/usr/bin/env node
// Runs Python with the given arguments: python3 where it exists (stock Linux and macOS have only python3),
// otherwise python (Windows). Usage: node scripts/python.mjs -m unittest discover -s python/tests

import { spawnSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import { resolve } from "node:path";

/** The first command that runs `--version` successfully, or null. */
export function findPython(candidates = ["python3", "python"], works = (cmd) => spawnSync(cmd, ["--version"], { stdio: "ignore" }).status === 0) {
  return candidates.find((cmd) => works(cmd)) ?? null;
}

function main() {
  const python = findPython();
  if (!python) {
    console.error("Python 3.10 or newer is needed: neither python3 nor python was found.");
    process.exit(1);
  }
  const r = spawnSync(python, process.argv.slice(2), { stdio: "inherit" });
  process.exit(r.status ?? 1);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) main();
