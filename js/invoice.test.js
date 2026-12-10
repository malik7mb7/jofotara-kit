import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { buildInvoice, JofotaraError } from "./index.js";
import { parseAmount, format } from "./decimal.js";

const dir = new URL("../tests/cases/", import.meta.url);
const read = (name) => readFileSync(new URL(name, dir), "utf8");
const input = (name) => JSON.parse(read(`${name}.json`));
const names = readdirSync(dir).filter((f) => f.endsWith(".json") && !f.startsWith("_")).map((f) => f.slice(0, -5));
const xmlOf = (name) => buildInvoice(input(name)).xml;

// The golden files come from this library: they prove the three languages agree, not that the XML is right.
for (const name of names) {
  test(`golden XML: ${name}`, () => {
    assert.equal(xmlOf(name) + "\n", read(`${name}.xml`));
  });
}

export function patched(spec) {
  const data = input(spec.base);
  if (spec.set) return Object.assign(data, spec.set);
  const keys = spec.path.split(".");
  const last = keys.pop();
  const target = keys.reduce((node, key) => node[key], data);
  if ("value" in spec) target[last] = spec.value;
  else delete target[last];
  return data;
}

for (const spec of JSON.parse(read("_invalid.json"))) {
  test(`refused: ${spec.name}`, () => {
    assert.throws(
      () => buildInvoice(patched(spec)),
      (error) => error instanceof JofotaraError && error.field === spec.field,
    );
  });
}

// The totals below are the numbers printed in the worked examples of the ISTD guide (v1.5).
const guideTotals = [
  ["income-cash", "116.000", "7.000", "0.000", "109.000"], // p19
  ["income-return", "132.000", "4.000", "0.000", "128.000"], // p29
  ["sales-cash", "116.000", "2.000", "4.480", "118.480"], // p40
  ["sales-return", "116.000", "2.000", "9.480", "123.480"], // p52
  ["special-cash", "1000.000", "10.000", "101.000", "1111.000"], // p66
  ["special-return", "1000.000", "10.000", "101.000", "1111.000"], // p79
];
for (const [name, taxExclusive, discount, tax, payable] of guideTotals) {
  test(`totals match the guide example: ${name}`, () => {
    const { totals } = buildInvoice(input(name));
    assert.deepEqual(
      { taxExclusive: totals.taxExclusive, discount: totals.discount, tax: totals.tax, payable: totals.payable },
      { taxExclusive, discount, tax, payable },
    );
  });
}

// Fragments typed from the guide, with 3 decimals and no indentation.
test("general sales line matches the guide (p43)", () => {
  const expected = `<cac:InvoiceLine><cbc:ID>1</cbc:ID>
    <cbc:InvoicedQuantity unitCode="PCE">33.000</cbc:InvoicedQuantity>
    <cbc:LineExtensionAmount currencyID="JO">64.000</cbc:LineExtensionAmount>
    <cac:TaxTotal><cbc:TaxAmount currencyID="JO">4.480</cbc:TaxAmount>
    <cbc:RoundingAmount currencyID="JO">68.480</cbc:RoundingAmount>
    <cac:TaxSubtotal><cbc:TaxAmount currencyID="JO">4.480</cbc:TaxAmount>
    <cac:TaxCategory><cbc:ID schemeAgencyID="6" schemeID="UN/ECE 5305">S</cbc:ID><cbc:Percent>7.000</cbc:Percent>
    <cac:TaxScheme><cbc:ID schemeAgencyID="6" schemeID="UN/ECE 5153">VAT</cbc:ID></cac:TaxScheme></cac:TaxCategory>
    </cac:TaxSubtotal></cac:TaxTotal>
    <cac:Item><cbc:Name>Biscuit</cbc:Name></cac:Item>
    <cac:Price><cbc:PriceAmount currencyID="JO">2.000</cbc:PriceAmount>
    <cac:AllowanceCharge><cbc:ChargeIndicator>false</cbc:ChargeIndicator><cbc:AllowanceChargeReason>DISCOUNT</cbc:AllowanceChargeReason>
    <cbc:Amount currencyID="JO">2.000</cbc:Amount></cac:AllowanceCharge></cac:Price></cac:InvoiceLine>`;
  assert.ok(xmlOf("sales-cash").includes(expected.replace(/\n\s*/g, "")));
});

test("special sales line matches the guide (p69)", () => {
  const expected = `<cac:TaxTotal><cbc:TaxAmount currencyID="JO">50.500</cbc:TaxAmount>
    <cbc:RoundingAmount currencyID="JO">555.500</cbc:RoundingAmount>
    <cac:TaxSubtotal><cbc:TaxableAmount currencyID="JO">495.000</cbc:TaxableAmount>
    <cbc:TaxAmount currencyID="JO">10.000</cbc:TaxAmount>
    <cac:TaxCategory><cbc:ID schemeAgencyID="6" schemeID="UN/ECE 5305">S</cbc:ID>
    <cac:TaxScheme><cbc:ID schemeAgencyID="6" schemeID="UN/ECE 5153">OTH</cbc:ID></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal>
    <cac:TaxSubtotal><cbc:TaxableAmount currencyID="JO">495.000</cbc:TaxableAmount>
    <cbc:TaxAmount currencyID="JO">50.500</cbc:TaxAmount>
    <cac:TaxCategory><cbc:ID schemeAgencyID="6" schemeID="UN/ECE 5305">S</cbc:ID><cbc:Percent>10.000</cbc:Percent>
    <cac:TaxScheme><cbc:ID schemeAgencyID="6" schemeID="UN/ECE 5153">VAT</cbc:ID></cac:TaxScheme></cac:TaxCategory></cac:TaxSubtotal></cac:TaxTotal>`;
  assert.ok(xmlOf("special-cash").includes(expected.replace(/\n\s*/g, "")));
});

test("return invoice carries the original and the reason (p24, p27)", () => {
  const xml = xmlOf("income-return");
  assert.ok(xml.includes('<cbc:InvoiceTypeCode name="011">381</cbc:InvoiceTypeCode>'));
  assert.ok(
    xml.includes(
      "<cac:BillingReference><cac:InvoiceDocumentReference><cbc:ID>EIN00001</cbc:ID>" +
        "<cbc:UUID>0043e15e-740b-4e1b-889d-504afdb1d1d2</cbc:UUID><cbc:DocumentDescription>128.000</cbc:DocumentDescription>" +
        "</cac:InvoiceDocumentReference></cac:BillingReference>",
    ),
  );
  assert.ok(xml.includes('<cac:PaymentMeans><cbc:PaymentMeansCode listID="UN/ECE 4461">10</cbc:PaymentMeansCode><cbc:InstructionNote>'));
});

test("the opening tag is on one line and the document has no line breaks (p102)", () => {
  for (const name of names) assert.ok(!/[\r\n]/.test(xmlOf(name)), name);
});

test("income invoices carry no tax elements", () => {
  assert.ok(!xmlOf("income-cash").includes("TaxTotal>"));
  assert.ok(!xmlOf("income-cash").includes("RoundingAmount"));
});

test("elements follow the UBL 2.1 order", () => {
  const xml = xmlOf("sales-return");
  const order = ["cbc:ProfileID", "cbc:ID", "cbc:UUID", "cbc:IssueDate", "cbc:InvoiceTypeCode", "cbc:DocumentCurrencyCode",
    "cbc:TaxCurrencyCode", "cac:BillingReference", "cac:AdditionalDocumentReference", "cac:AccountingSupplierParty",
    "cac:AccountingCustomerParty", "cac:SellerSupplierParty", "cac:PaymentMeans", "cac:AllowanceCharge", "cac:TaxTotal",
    "cac:LegalMonetaryTotal", "cac:InvoiceLine"];
  const positions = order.map((tag) => xml.indexOf(`<${tag}`));
  assert.deepEqual(positions, [...positions].sort((a, b) => a - b));
  assert.ok(positions.every((p) => p > 0));
});

test("text is escaped and line breaks are collapsed", () => {
  const xml = xmlOf("escaping-and-decimals");
  assert.ok(xml.includes("<cbc:ID>A&amp;B/&lt;1&gt;</cbc:ID>"));
  assert.ok(xml.includes("<cbc:Note>سطر أول سطر ثانٍ</cbc:Note>"));
  assert.ok(xml.includes("محل &quot;الأمل&quot; &amp; شركاه"));
  assert.ok(!xml.includes("<خاصة>"));
});

test("a cash total of exactly 10,000 needs no buyer name", () => {
  const data = input("sales-cash");
  delete data.buyer;
  data.lines = [{ name: "x", quantity: 1, unitPrice: 10000, taxRate: 0, taxCategory: "Z" }];
  assert.ok(buildInvoice(data).xml.includes('<cbc:ID schemeID="NIN"></cbc:ID>'));
});

test("amounts are exact and rounded half up at the ninth decimal", () => {
  const show = (v) => format(parseAmount(v, "x"));
  assert.equal(show(0.1), "0.100");
  assert.equal(show(0.1 + 0.2), "0.300");
  assert.equal(show("12.3456"), "12.3456");
  assert.equal(show(1e-7), "0.0000001");
  assert.equal(show(5e-10), "0.000000001");
  assert.equal(show(4e-10), "0.000");
  assert.equal(show("99999999.999999999"), "99999999.999999999");
});

test("negative zero and whole-number floats are accepted", () => {
  const data = input("sales-cash");
  data.counter = 1.0;
  data.lines[0].id = 1.0;
  data.lines[0].discount = -0;
  assert.ok(buildInvoice(data).xml.includes("<cac:InvoiceLine><cbc:ID>1</cbc:ID>"));
});

test("buildInvoice does not change its input", () => {
  const data = input("sales-return");
  const copy = structuredClone(data);
  buildInvoice(data);
  assert.deepEqual(data, copy);
});

test("a sparse list of lines is refused", () => {
  for (const lines of [new Array(1), new Array(3)]) {
    assert.throws(() => buildInvoice({ ...input("sales-cash"), lines }), (e) => e.field === "lines[0]");
  }
});

test("an empty list is read as no buyer, as PHP must", () => {
  const data = input("sales-cash");
  delete data.buyer;
  assert.equal(buildInvoice({ ...data, buyer: [] }).xml, buildInvoice(data).xml);
});

test("an object that is not an invoice is refused", () => {
  for (const bad of [null, undefined, [], "x", 5]) assert.throws(() => buildInvoice(bad), JofotaraError);
});
