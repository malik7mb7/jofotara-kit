// Rewrites tests/cases/*.xml from the JavaScript library. Read the diff before keeping it.
// These files only prove that the three libraries agree with each other, not that the XML is right.
// Correctness against the ISTD guide is checked by the totals and fragments in js/invoice.test.js.
import { readFileSync, writeFileSync, readdirSync } from "node:fs";
import { buildInvoice } from "../js/index.js";

const dir = new URL("./cases/", import.meta.url);
for (const file of readdirSync(dir).filter((f) => f.endsWith(".json") && !f.startsWith("_"))) {
  const input = JSON.parse(readFileSync(new URL(file, dir), "utf8"));
  writeFileSync(new URL(file.replace(".json", ".xml"), dir), buildInvoice(input).xml + "\n");
}
