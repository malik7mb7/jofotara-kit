// Sends an invoice to JoFotara and sorts the answer into one of four outcomes.

import { JofotaraError } from "./errors.js";

export const ENDPOINT = "https://backend.jofotara.gov.jo/core/invoices/";

const LOOPBACK = new Set(["localhost", "127.0.0.1", "[::1]"]);

function credential(value, field) {
  // The value is never put in an error message.
  if (typeof value !== "string" || !/^[\x21-\x7E]+$/.test(value)) {
    throw new JofotaraError(field, "is required and may not contain spaces or line breaks");
  }
  return value;
}

function checkEndpoint(value) {
  let url;
  try {
    url = new URL(value);
  } catch {
    throw new JofotaraError("endpoint", "is not a URL");
  }
  const local = url.protocol === "http:" && LOOPBACK.has(url.hostname);
  if ((url.protocol !== "https:" && !local) || url.username || url.password) {
    throw new JofotaraError("endpoint", "must use https (plain http is allowed for localhost only)");
  }
  return url.href;
}

const entries = (list) =>
  (Array.isArray(list) ? list : []).map((e) => ({
    code: typeof e?.EINV_CODE === "string" ? e.EINV_CODE : "",
    category: typeof e?.EINV_CATEGORY === "string" ? e.EINV_CATEGORY : "",
    message: typeof e?.EINV_MESSAGE === "string" ? e.EINV_MESSAGE : "",
  }));

const stringOrNull = (v) => (typeof v === "string" && v !== "" ? v : null);

/**
 * Read an HTTP answer from JoFotara.
 * outcome: "accepted" (keep the QR), "rejected" (fix and resend with the same number and UUID),
 * "unauthorized" (check the credentials), "unknown" (it may or may not have arrived: resend the same XML).
 */
export function classifyResponse(httpStatus, bodyText) {
  let body = null;
  try {
    const parsed = JSON.parse(bodyText);
    if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) body = parsed;
  } catch {
    // Not JSON: gateway pages and the like.
  }
  const status = stringOrNull(body?.EINV_STATUS);
  const results = body?.EINV_RESULTS;
  const errors = entries(results?.ERRORS).concat(entries(body?.ERRORS));
  if (stringOrNull(body?.EINV_MESSAGE)) errors.push({ code: "", category: "", message: body.EINV_MESSAGE });

  const ok = httpStatus >= 200 && httpStatus < 300;
  // The guide (p104) says EINV_STATUS decides, not the HTTP code: a 400 that says submitted is not a rejection.
  const saysSubmitted = status === "SUBMITTED" || status === "ALREADY_SUBMITTED";
  const qr = stringOrNull(body?.EINV_QR);
  let outcome = "unknown";
  let message = "";
  if (httpStatus === 401 || httpStatus === 403) {
    outcome = "unauthorized";
    message = "JoFotara refused the Client-Id or Secret-Key";
  } else if ((ok && status === "NOT_SUBMITTED") || (httpStatus === 400 && !saysSubmitted)) {
    outcome = "rejected";
    message = errors[0]?.message || "JoFotara did not accept the invoice";
  } else if (ok && saysSubmitted) {
    if (qr) outcome = "accepted";
    else message = "The answer says submitted but has no QR code";
  } else {
    message = `Unexpected answer (HTTP ${httpStatus})`;
  }

  return {
    outcome,
    httpStatus,
    status,
    alreadySubmitted: outcome === "accepted" && status === "ALREADY_SUBMITTED",
    qr: outcome === "accepted" ? qr : null,
    signedInvoice: stringOrNull(body?.EINV_SINGED_INVOICE), // spelled this way by the API
    number: stringOrNull(body?.EINV_NUM),
    uuid: stringOrNull(body?.EINV_INV_UUID),
    errors,
    warnings: entries(results?.WARNINGS),
    message,
    body: body ?? String(bodyText).slice(0, 2000),
  };
}

export class JofotaraClient {
  #clientId;
  #secretKey;
  #endpoint;
  #timeoutMs;
  #fetch;

  /**
   * @param {object} options
   * @param {string} options.clientId From the device-linking screen in the JoFotara portal.
   * @param {string} options.secretKey
   * @param {string} [options.endpoint] Defaults to the official address.
   * @param {number} [options.timeoutMs]
   * @param {typeof fetch} [options.fetch]
   */
  constructor({ clientId, secretKey, endpoint = ENDPOINT, timeoutMs = 30_000, fetch: send = globalThis.fetch } = {}) {
    this.#clientId = credential(clientId, "clientId");
    this.#secretKey = credential(secretKey, "secretKey");
    this.#endpoint = checkEndpoint(endpoint);
    // Checked here: inside submit() a bad value would look like a send that may have arrived.
    if (!Number.isSafeInteger(timeoutMs) || timeoutMs < 1) {
      throw new JofotaraError("timeoutMs", "must be a whole number of milliseconds from 1");
    }
    if (typeof send !== "function") throw new JofotaraError("fetch", "must be a function");
    this.#timeoutMs = timeoutMs;
    this.#fetch = send;
  }

  /**
   * Send the XML once. It never retries: after "unknown", resend the very same XML.
   * @param {string} xml The `xml` returned by buildInvoice.
   */
  async submit(xml) {
    if (typeof xml !== "string" || !xml.startsWith("<?xml")) throw new JofotaraError("xml", "must be the XML from buildInvoice");
    let response;
    let text;
    try {
      response = await this.#fetch(this.#endpoint, {
        method: "POST",
        headers: {
          "Client-Id": this.#clientId,
          "Secret-Key": this.#secretKey,
          "Content-Type": "application/json",
        },
        body: JSON.stringify({ invoice: Buffer.from(xml, "utf8").toString("base64") }),
        redirect: "manual", // a redirect must not carry the keys elsewhere
        signal: AbortSignal.timeout(this.#timeoutMs),
      });
      text = await response.text();
    } catch (error) {
      const reason = error?.name === "TimeoutError" ? "timeout" : (error?.cause?.code ?? "network error");
      return { ...classifyResponse(0, ""), httpStatus: null, message: `No answer from JoFotara (${reason})` };
    }
    return classifyResponse(response.status, text);
  }
}
