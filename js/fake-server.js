#!/usr/bin/env node
// A pretend JoFotara on localhost, for development and tests.
// It follows the answers shown in the ISTD guide. It does NOT run ISTD's validation rules.

import { createServer } from "node:http";
import { readFileSync, realpathSync } from "node:fs";
import { fileURLToPath } from "node:url";

const PATH = "/core/invoices/";

const unescapeXml = (s) => s.replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&amp;/g, "&");

const results = (status, errors) => ({
  status,
  INFO: [{ type: "INFO", status: "PASS", EINV_CODE: "FAKE", EINV_CATEGORY: "fake server", EINV_MESSAGE: "Fake server: nothing was validated" }],
  WARNINGS: [],
  ERRORS: errors,
});

const rejected = (code, message) => ({
  EINV_RESULTS: results("ERROR", [{ type: "ERROR", status: "ERROR", EINV_CODE: code, EINV_CATEGORY: "invoice", EINV_MESSAGE: message }]),
  EINV_STATUS: "NOT_SUBMITTED",
  EINV_SINGED_INVOICE: null,
  EINV_QR: null,
  EINV_NUM: null,
  EINV_INV_UUID: null,
});

/**
 * @param {{ port?: number, clientId?: string, secretKey?: string }} [options]
 * @returns {Promise<{ url: string, requests: object[], queue: object[], close: () => Promise<void> }>}
 * Push { status, body, delayMs, headers } on `queue` to force the next answer.
 */
export async function startFakeServer({ port = 0, clientId = "test-client", secretKey = "test-secret" } = {}) {
  const seen = new Set();
  const requests = [];
  const queue = [];

  const server = createServer((request, response) => {
    const chunks = [];
    let size = 0;
    request.on("data", (chunk) => {
      size += chunk.length;
      if (size > 5_000_000) request.destroy();
      else chunks.push(chunk);
    });
    request.on("end", () => {
      const reply = (status, body, headers = {}) => {
        response.writeHead(status, { "Content-Type": "application/json", ...headers });
        response.end(typeof body === "string" ? body : JSON.stringify(body));
      };
      const raw = Buffer.concat(chunks).toString("utf8");
      requests.push({ method: request.method, path: request.url, headers: request.headers, body: raw });

      const forced = queue.shift();
      if (forced) {
        setTimeout(() => reply(forced.status ?? 200, forced.body ?? "", forced.headers), forced.delayMs ?? 0);
        return;
      }
      if (request.url !== PATH) return reply(404, { message: "Not found" });
      if (request.method !== "POST") return reply(405, { message: "Method not allowed" });
      if (request.headers["client-id"] !== clientId || request.headers["secret-key"] !== secretKey) {
        return reply(403, { message: "Forbidden" });
      }
      let xml = "";
      try {
        xml = Buffer.from(JSON.parse(raw).invoice, "base64").toString("utf8");
      } catch {
        return reply(400, rejected("BAD_REQUEST", 'The body is not {"invoice": base64}'));
      }
      const match = xml.match(/<cbc:ID>([^<]*)<\/cbc:ID><cbc:UUID>([^<]*)<\/cbc:UUID>/);
      if (!xml.startsWith("<?xml") || !xml.includes("<Invoice ") || !match) {
        return reply(400, rejected("BAD_INVOICE", "Not an invoice XML"));
      }
      const [number, uuid] = [match[1], match[2]].map(unescapeXml);
      const key = JSON.stringify([number, uuid]);
      const status = seen.has(key) ? "ALREADY_SUBMITTED" : "SUBMITTED";
      seen.add(key);
      return reply(200, {
        EINV_RESULTS: results("PASS", []),
        EINV_STATUS: status,
        EINV_SINGED_INVOICE: Buffer.from(xml, "utf8").toString("base64"),
        EINV_QR: Buffer.from(`FAKE-QR ${uuid}`, "utf8").toString("base64"),
        EINV_NUM: number,
        EINV_INV_UUID: uuid,
      });
    });
  });

  await new Promise((resolve, reject) => {
    server.once("error", reject);
    server.listen(port, "127.0.0.1", resolve);
  });
  return {
    url: `http://127.0.0.1:${server.address().port}${PATH}`,
    requests,
    queue,
    close: () =>
      new Promise((resolve) => {
        server.closeAllConnections();
        server.close(() => resolve());
      }),
  };
}

function isMain() {
  try {
    return Boolean(process.argv[1]) && realpathSync(process.argv[1]) === realpathSync(fileURLToPath(import.meta.url));
  } catch {
    return false;
  }
}

const USAGE = `Usage: jofotara-fake [port]

Starts a fake JoFotara server at http://127.0.0.1:<port>/core/invoices/ (default port 8765).
It accepts Client-Id test-client and Secret-Key test-secret.

Options:
  -h, --help     Show this help
  -v, --version  Show the version

Exit codes: 0 stopped normally, 1 could not start, 2 wrong usage.`;

/** Read the command line. Returns { help }, { version }, { port } or { error }. */
export function parseCliArgs(args) {
  if (args.length === 1 && (args[0] === "-h" || args[0] === "--help")) return { help: true };
  if (args.length === 1 && (args[0] === "-v" || args[0] === "--version")) return { version: true };
  if (args.length > 1) return { error: "Too many arguments." };
  if (args.length === 0) return { port: 8765 };
  const [arg] = args;
  if (!/^\d{1,5}$/.test(arg) || Number(arg) > 65535) return { error: `Not a port number from 0 to 65535: ${arg}` };
  return { port: Number(arg) };
}

async function main() {
  const cli = parseCliArgs(process.argv.slice(2));
  if (cli.help) {
    console.log(USAGE);
    return;
  }
  if (cli.version) {
    const pkg = JSON.parse(readFileSync(new URL("../package.json", import.meta.url), "utf8"));
    console.log(pkg.version);
    return;
  }
  if (cli.error) {
    console.error(`${cli.error}\n\n${USAGE}`);
    process.exitCode = 2;
    return;
  }
  let fake;
  try {
    fake = await startFakeServer({ port: cli.port });
  } catch (e) {
    const reason = e?.code === "EADDRINUSE" ? `port ${cli.port} is already in use. Stop the other program or pass another port, such as: jofotara-fake 9000` : e?.message ?? String(e);
    console.error(`jofotara-fake: ${reason}`);
    process.exitCode = 1;
    return;
  }
  console.log(`Fake JoFotara at ${fake.url}\nClient-Id: test-client\nSecret-Key: test-secret\nStop with Ctrl+C.`);
}

if (isMain()) await main();
