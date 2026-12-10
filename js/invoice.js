// Builds the UBL 2.1 XML described in the ISTD technical guide, version 1.5.

import { JofotaraError } from "./errors.js";
import { SCALE, parseAmount, checkLimit, multiply, percentOf, format } from "./decimal.js";

export const KINDS = Object.freeze({ income: "1", sales: "2", special: "3" });
export const SCOPES = Object.freeze({ local: "0", export: "1", development: "2", transit: "3", foreign: "4", freezone: "5" });
export const PAYMENTS = Object.freeze({ cash: "1", receivable: "2" });
export const ID_TYPES = Object.freeze(["NIN", "PN", "TN"]);
export const GOVERNORATES = Object.freeze([
  "JO-AJ", "JO-AM", "JO-AQ", "JO-AT", "JO-AZ", "JO-BA", "JO-IR", "JO-JA", "JO-KA", "JO-MA", "JO-MD", "JO-MN",
]);
export const TAX_RATES = Object.freeze([0, 1, 2, 3, 4, 5, 7, 8, 10, 16]);

/** A cash invoice above this total needs the buyer's name. */
const NAME_THRESHOLD = 10_000n * SCALE;
/** The difference ISTD tolerates, 0.001. */
const TOLERANCE = SCALE / 1000n;

const KEYS = {
  invoice: ["number", "uuid", "date", "counter", "kind", "scope", "payment", "note", "seller", "buyer", "lines", "returnOf"],
  seller: ["taxNumber", "name", "incomeSourceSequence"],
  buyer: ["idType", "id", "name", "postalCode", "governorate", "phone"],
  line: ["id", "name", "quantity", "unitPrice", "discount", "taxRate", "taxCategory", "specialTax"],
  returnOf: ["number", "uuid", "total", "reason"],
};

const absent = (v) => v === undefined || v === null || v === "";

function object(value, field, keys) {
  if (value === null || typeof value !== "object" || Array.isArray(value)) {
    throw new JofotaraError(field, "must be an object");
  }
  for (const key of Object.keys(value)) {
    // A misspelled "discount" must not be silently ignored.
    if (!keys.includes(key)) throw new JofotaraError(field === "invoice" ? key : `${field}.${key}`, "is not a known field");
  }
  return value;
}

/** Free text: line breaks become spaces, characters XML cannot hold are refused. */
function text(value, field, { required = true, max = 1000 } = {}) {
  if (value !== undefined && value !== null && typeof value !== "string") {
    throw new JofotaraError(field, "must be a string");
  }
  const clean = (value ?? "").replace(/[\t\r\n]+/g, " ").replace(/^ +| +$/g, "");
  if (/[\x00-\x08\x0B\x0C\x0E-\x1F￾￿]|\p{Surrogate}/u.test(clean)) {
    throw new JofotaraError(field, "contains a character that XML cannot hold");
  }
  if ([...clean].length > max) throw new JofotaraError(field, `is longer than ${max} characters`);
  if (required && clean === "") throw new JofotaraError(field, "is required");
  return clean;
}

function matching(value, field, pattern, message) {
  if (typeof value !== "string" || !pattern.test(value)) throw new JofotaraError(field, message);
  return value;
}

const digits = (value, field) => matching(value, field, /^[0-9]{1,30}$/, "must be a string of digits");
const uuid = (value, field) =>
  matching(value, field, /^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/, "must be a UUID");

function choice(value, field, map, fallback) {
  const key = absent(value) ? fallback : value;
  if (typeof key !== "string" || !Object.hasOwn(map, key)) {
    throw new JofotaraError(field, `must be one of: ${Object.keys(map).join(", ")}`);
  }
  return key;
}

function date(value, field) {
  matching(value, field, /^[0-9]{4}-[0-9]{2}-[0-9]{2}$/, "must be a date as yyyy-mm-dd");
  const [y, m, d] = value.split("-").map(Number);
  const leap = (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0;
  const days = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
  if (y < 2000 || m < 1 || m > 12 || d < 1 || d > days[m - 1]) throw new JofotaraError(field, "is not a real date");
  return value;
}

function taxOf(raw, field, kind, scope) {
  if (kind === "income") {
    for (const key of ["taxRate", "taxCategory", "specialTax"]) {
      if (!absent(raw[key])) throw new JofotaraError(`${field}.${key}`, "is not allowed on an income invoice");
    }
    return null;
  }
  if (kind === "sales" && !absent(raw.specialTax)) {
    throw new JofotaraError(`${field}.specialTax`, "is only allowed when kind is special");
  }
  if (absent(raw.taxRate)) throw new JofotaraError(`${field}.taxRate`, "is required (use 0 for no tax)");
  const scaled = parseAmount(raw.taxRate, `${field}.taxRate`);
  const rate = scaled / SCALE;
  if (scaled % SCALE !== 0n || !TAX_RATES.includes(Number(rate))) {
    throw new JofotaraError(`${field}.taxRate`, `must be one of: ${TAX_RATES.join(", ")}`);
  }
  let category = absent(raw.taxCategory) ? null : raw.taxCategory;
  if (scope !== "local") {
    if (rate !== 0n) throw new JofotaraError(`${field}.taxRate`, "must be 0 when scope is not local");
    category ??= "O";
    if (category !== "O") throw new JofotaraError(`${field}.taxCategory`, "must be O when scope is not local");
  } else if (rate === 0n) {
    if (category !== "Z" && category !== "O") {
      throw new JofotaraError(`${field}.taxCategory`, "is required for a 0 rate: Z (exempt) or O (zero rated)");
    }
  } else {
    category ??= "S";
    if (category !== "S") throw new JofotaraError(`${field}.taxCategory`, "must be S for a rate above 0");
  }
  let special = 0n;
  if (kind === "special") {
    if (absent(raw.specialTax)) throw new JofotaraError(`${field}.specialTax`, "is required (use 0 for none)");
    special = parseAmount(raw.specialTax, `${field}.specialTax`);
  }
  return { rate, category, special };
}

function readLines(list, kind, scope, isReturn) {
  if (!Array.isArray(list) || list.length === 0) throw new JofotaraError("lines", "must be a list with at least one line");
  if (list.length > 1000) throw new JofotaraError("lines", "has more than 1000 lines");
  const seen = new Set();
  // Array.from visits the holes of a sparse array, which map() would skip.
  return Array.from(list, (item, index) => {
    const field = `lines[${index}]`;
    const raw = object(item, field, KEYS.line);
    let id = raw.id;
    if (absent(id)) {
      if (isReturn) throw new JofotaraError(`${field}.id`, "is required on a return: use the ID from the original invoice");
      id = index + 1;
    }
    if (Number.isSafeInteger(id) && id > 0) id = String(id);
    id = text(id, `${field}.id`, { max: 50 });
    if (seen.has(id)) throw new JofotaraError(`${field}.id`, "is repeated; line IDs must be unique");
    seen.add(id);

    const name = text(raw.name, `${field}.name`);
    const quantity = parseAmount(raw.quantity, `${field}.quantity`);
    if (quantity === 0n) throw new JofotaraError(`${field}.quantity`, "must be above 0");
    const unitPrice = parseAmount(raw.unitPrice, `${field}.unitPrice`);
    if (unitPrice === 0n) throw new JofotaraError(`${field}.unitPrice`, "must be above 0");
    const gross = multiply(quantity, unitPrice, field);
    const discount = absent(raw.discount) ? 0n : parseAmount(raw.discount, `${field}.discount`);
    if (discount > gross) throw new JofotaraError(`${field}.discount`, "is larger than quantity x unit price");
    const net = gross - discount;

    const tax = taxOf(raw, field, kind, scope);
    const special = tax ? tax.special : 0n;
    const general = tax ? percentOf(net + special, tax.rate) : 0n;
    const total = checkLimit(net + special + general, field);
    return { id, name, quantity, unitPrice, gross, discount, net, tax, special, general, total };
  });
}

function readBuyer(value, scope) {
  // PHP cannot tell an empty list from an empty object, so all three libraries read [] as no buyer.
  const empty = absent(value) || (Array.isArray(value) && value.length === 0);
  const raw = empty ? {} : object(value, "buyer", KEYS.buyer);
  const hasId = !absent(raw.id);
  if (hasId && absent(raw.idType)) throw new JofotaraError("buyer.idType", "is required with buyer.id");
  const idType = absent(raw.idType) ? "NIN" : raw.idType;
  if (!ID_TYPES.includes(idType)) throw new JofotaraError("buyer.idType", `must be one of: ${ID_TYPES.join(", ")}`);
  const buyer = {
    idType,
    id: hasId ? digits(raw.id, "buyer.id") : "",
    name: text(raw.name, "buyer.name", { required: false }),
    postalCode: absent(raw.postalCode)
      ? ""
      : matching(raw.postalCode, "buyer.postalCode", /^[0-9A-Za-z]{1,5}$/, "must be at most 5 letters or digits"),
    governorate: absent(raw.governorate) ? "" : raw.governorate,
    phone: absent(raw.phone) ? "" : matching(raw.phone, "buyer.phone", /^[0-9]{9,14}$/, "must be 9 to 14 digits"),
  };
  if (buyer.governorate !== "" && !GOVERNORATES.includes(buyer.governorate)) {
    throw new JofotaraError("buyer.governorate", `must be one of: ${GOVERNORATES.join(", ")}`);
  }
  if (scope === "development" && (buyer.idType !== "TN" || buyer.id === "")) {
    throw new JofotaraError("buyer.id", "a development area invoice needs the buyer's tax number (idType TN)");
  }
  return buyer;
}

const escape = (s) => s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");

/** An element. `body` is text (escaped here) or a list of child elements. */
function el(name, body, attributes = "") {
  const inner = Array.isArray(body) ? body.join("") : escape(body);
  return `<${name}${attributes}>${inner}</${name}>`;
}

const money = (name, value) => el(name, format(value), ' currencyID="JO"');

function taxSubtotal({ taxable, amount, category, percent, scheme }) {
  return el("cac:TaxSubtotal", [
    taxable === null ? "" : money("cbc:TaxableAmount", taxable),
    money("cbc:TaxAmount", amount),
    el("cac:TaxCategory", [
      el("cbc:ID", category, ' schemeAgencyID="6" schemeID="UN/ECE 5305"'),
      percent === null ? "" : el("cbc:Percent", format(percent * SCALE)),
      el("cac:TaxScheme", [el("cbc:ID", scheme, ' schemeAgencyID="6" schemeID="UN/ECE 5153"')]),
    ]),
  ]);
}

function allowance(reason, amount) {
  return el("cac:AllowanceCharge", [
    el("cbc:ChargeIndicator", "false"),
    el("cbc:AllowanceChargeReason", reason),
    money("cbc:Amount", amount),
  ]);
}

function lineXml(line, kind, isReturn) {
  let taxTotal = "";
  if (line.tax) {
    // The guide's templates put TaxableAmount on special invoices and on general sales returns.
    const taxable = kind === "special" || isReturn ? line.net : null;
    taxTotal = el("cac:TaxTotal", [
      money("cbc:TaxAmount", line.general),
      money("cbc:RoundingAmount", line.total),
      kind === "special"
        ? taxSubtotal({ taxable, amount: line.special, category: "S", percent: null, scheme: "OTH" })
        : "",
      taxSubtotal({ taxable, amount: line.general, category: line.tax.category, percent: line.tax.rate, scheme: "VAT" }),
    ]);
  }
  return el("cac:InvoiceLine", [
    el("cbc:ID", line.id),
    el("cbc:InvoicedQuantity", format(line.quantity), ' unitCode="PCE"'),
    money("cbc:LineExtensionAmount", line.net),
    taxTotal,
    el("cac:Item", [el("cbc:Name", line.name)]),
    el("cac:Price", [
      money("cbc:PriceAmount", line.unitPrice),
      kind === "sales" && isReturn ? el("cbc:BaseQuantity", "1", ' unitCode="C62"') : "",
      allowance("DISCOUNT", line.discount),
    ]),
  ]);
}

function customerXml(buyer) {
  return el("cac:AccountingCustomerParty", [
    el("cac:Party", [
      el("cac:PartyIdentification", [el("cbc:ID", buyer.id, ` schemeID="${buyer.idType}"`)]),
      el("cac:PostalAddress", [
        buyer.postalCode === "" ? "" : el("cbc:PostalZone", buyer.postalCode),
        buyer.governorate === "" ? "" : el("cbc:CountrySubentityCode", buyer.governorate),
        el("cac:Country", [el("cbc:IdentificationCode", "JO")]),
      ]),
      el("cac:PartyTaxScheme", [el("cac:TaxScheme", [el("cbc:ID", "VAT")])]),
      el("cac:PartyLegalEntity", [el("cbc:RegistrationName", buyer.name)]),
    ]),
    buyer.phone === "" ? "" : el("cac:AccountingContact", [el("cbc:Telephone", buyer.phone)]),
  ]);
}

/**
 * Check the input and build the invoice.
 * @param {object} input See the README for the fields.
 * @returns {{ xml: string, totals: { taxExclusive: string, discount: string, specialTax: string, tax: string, payable: string } }}
 * @throws {JofotaraError}
 */
export function buildInvoice(input) {
  const raw = object(input, "invoice", KEYS.invoice);
  const kind = choice(raw.kind, "kind", KINDS);
  const scope = choice(raw.scope, "scope", SCOPES, "local");
  const payment = choice(raw.payment, "payment", PAYMENTS, "cash");
  const number = text(raw.number, "number", { max: 100 });
  const id = uuid(raw.uuid, "uuid");
  const issued = date(raw.date, "date");
  if (!Number.isSafeInteger(raw.counter) || raw.counter < 1) throw new JofotaraError("counter", "must be a whole number from 1");
  const note = text(raw.note, "note", { required: false });

  const seller = object(raw.seller, "seller", KEYS.seller);
  const taxNumber = digits(seller.taxNumber, "seller.taxNumber");
  const sellerName = text(seller.name, "seller.name");
  const sequence = digits(seller.incomeSourceSequence, "seller.incomeSourceSequence");

  let original = null;
  if (!absent(raw.returnOf)) {
    const r = object(raw.returnOf, "returnOf", KEYS.returnOf);
    original = {
      number: text(r.number, "returnOf.number", { max: 100 }),
      uuid: uuid(r.uuid, "returnOf.uuid"),
      total: parseAmount(r.total, "returnOf.total"),
      reason: text(r.reason, "returnOf.reason"),
    };
    if (original.total === 0n) throw new JofotaraError("returnOf.total", "must be above 0");
  }

  const buyer = readBuyer(raw.buyer, scope);
  const lines = readLines(raw.lines, kind, scope, original !== null);
  const sum = (pick) => checkLimit(lines.reduce((total, line) => total + pick(line), 0n), "lines");
  const taxExclusive = sum((l) => l.gross);
  const discount = sum((l) => l.discount);
  const special = sum((l) => l.special);
  const tax = sum((l) => l.general);
  const payable = sum((l) => l.total);

  if (buyer.name === "" && (payment === "receivable" || payable > NAME_THRESHOLD)) {
    throw new JofotaraError("buyer.name", "is required for a receivable invoice or a total above 10,000 JOD");
  }
  if (original && payable > original.total + TOLERANCE) {
    throw new JofotaraError("returnOf.total", "the return is larger than the original invoice");
  }

  // The guide wants the whole opening tag on one line.
  const root = el(
    "Invoice",
    [
      el("cbc:ProfileID", "reporting:1.0"),
      el("cbc:ID", number),
      el("cbc:UUID", id),
      el("cbc:IssueDate", issued),
      el("cbc:InvoiceTypeCode", original ? "381" : "388", ` name="${SCOPES[scope]}${PAYMENTS[payment]}${KINDS[kind]}"`),
      note === "" ? "" : el("cbc:Note", note),
      el("cbc:DocumentCurrencyCode", "JOD"),
      el("cbc:TaxCurrencyCode", "JOD"),
      original
        ? el("cac:BillingReference", [
            el("cac:InvoiceDocumentReference", [
              el("cbc:ID", original.number),
              el("cbc:UUID", original.uuid),
              el("cbc:DocumentDescription", format(original.total)),
            ]),
          ])
        : "",
      el("cac:AdditionalDocumentReference", [el("cbc:ID", "ICV"), el("cbc:UUID", String(raw.counter))]),
      el("cac:AccountingSupplierParty", [
        el("cac:Party", [
          el("cac:PostalAddress", [el("cac:Country", [el("cbc:IdentificationCode", "JO")])]),
          el("cac:PartyTaxScheme", [el("cbc:CompanyID", taxNumber), el("cac:TaxScheme", [el("cbc:ID", "VAT")])]),
          el("cac:PartyLegalEntity", [el("cbc:RegistrationName", sellerName)]),
        ]),
      ]),
      customerXml(buyer),
      el("cac:SellerSupplierParty", [el("cac:Party", [el("cac:PartyIdentification", [el("cbc:ID", sequence)])])]),
      original
        ? el("cac:PaymentMeans", [
            el("cbc:PaymentMeansCode", "10", ' listID="UN/ECE 4461"'),
            el("cbc:InstructionNote", original.reason),
          ])
        : "",
      allowance("discount", discount),
      kind === "income" ? "" : el("cac:TaxTotal", [money("cbc:TaxAmount", tax)]),
      el("cac:LegalMonetaryTotal", [
        money("cbc:TaxExclusiveAmount", taxExclusive),
        money("cbc:TaxInclusiveAmount", payable),
        money("cbc:AllowanceTotalAmount", discount),
        money("cbc:PayableAmount", payable),
      ]),
      ...lines.map((line) => lineXml(line, kind, original !== null)),
    ],
    ' xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"' +
      ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"' +
      ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"' +
      ' xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2"',
  );

  return {
    xml: `<?xml version="1.0" encoding="UTF-8"?>${root}`,
    totals: {
      taxExclusive: format(taxExclusive),
      discount: format(discount),
      specialTax: format(special),
      tax: format(tax),
      payable: format(payable),
    },
  };
}
