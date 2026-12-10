"""Builds the UBL 2.1 XML described in the ISTD technical guide, version 1.5."""

import datetime
import re

from .decimals import SCALE, check_limit, format_amount, multiply, parse_amount, percent_of
from .errors import JofotaraError

KINDS = {"income": "1", "sales": "2", "special": "3"}
SCOPES = {"local": "0", "export": "1", "development": "2", "transit": "3", "foreign": "4", "freezone": "5"}
PAYMENTS = {"cash": "1", "receivable": "2"}
ID_TYPES = ("NIN", "PN", "TN")
GOVERNORATES = (
    "JO-AJ", "JO-AM", "JO-AQ", "JO-AT", "JO-AZ", "JO-BA", "JO-IR", "JO-JA", "JO-KA", "JO-MA", "JO-MD", "JO-MN",
)
TAX_RATES = (0, 1, 2, 3, 4, 5, 7, 8, 10, 16)

# A cash invoice above this total needs the buyer's name.
_NAME_THRESHOLD = 10_000 * SCALE
# The difference ISTD tolerates, 0.001.
_TOLERANCE = SCALE // 1000

_KEYS = {
    "invoice": ("number", "uuid", "date", "counter", "kind", "scope", "payment", "note", "seller", "buyer", "lines",
                "returnOf"),
    "seller": ("taxNumber", "name", "incomeSourceSequence"),
    "buyer": ("idType", "id", "name", "postalCode", "governorate", "phone"),
    "line": ("id", "name", "quantity", "unitPrice", "discount", "taxRate", "taxCategory", "specialTax"),
    "returnOf": ("number", "uuid", "total", "reason"),
}

_BAD_CHARS = re.compile("[\x00-\x08\x0b\x0c\x0e-\x1f\ud800-\udfff￾￿]")
_DIGITS = re.compile(r"[0-9]{1,30}")
_UUID = re.compile(r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}")
_DATE = re.compile(r"[0-9]{4}-[0-9]{2}-[0-9]{2}")


def _absent(value) -> bool:
    return value is None or (isinstance(value, str) and value == "")


def _object(value, field, keys):
    if not isinstance(value, dict):
        raise JofotaraError(field, "must be an object")
    for key in value:
        # A misspelled "discount" must not be silently ignored.
        if key not in keys:
            raise JofotaraError(str(key) if field == "invoice" else f"{field}.{key}", "is not a known field")
    return value


def _text(value, field, required=True, max_length=1000):
    """Free text: line breaks become spaces, characters XML cannot hold are refused."""
    if value is not None and not isinstance(value, str):
        raise JofotaraError(field, "must be a string")
    clean = re.sub(r"[\t\r\n]+", " ", value or "").strip(" ")
    if _BAD_CHARS.search(clean):
        raise JofotaraError(field, "contains a character that XML cannot hold")
    if len(clean) > max_length:
        raise JofotaraError(field, f"is longer than {max_length} characters")
    if required and clean == "":
        raise JofotaraError(field, "is required")
    return clean


def _matching(value, field, pattern, message):
    if not isinstance(value, str) or pattern.fullmatch(value) is None:
        raise JofotaraError(field, message)
    return value


def _digits(value, field):
    return _matching(value, field, _DIGITS, "must be a string of digits")


def _uuid(value, field):
    return _matching(value, field, _UUID, "must be a UUID")


def _choice(value, field, mapping, fallback=None):
    key = fallback if _absent(value) else value
    if not isinstance(key, str) or key not in mapping:
        raise JofotaraError(field, f"must be one of: {', '.join(mapping)}")
    return key


def _date(value, field):
    _matching(value, field, _DATE, "must be a date as yyyy-mm-dd")
    try:
        parsed = datetime.date(*(int(part) for part in value.split("-")))
    except ValueError:
        raise JofotaraError(field, "is not a real date") from None
    if parsed.year < 2000:
        raise JofotaraError(field, "is not a real date")
    return value


def _whole(value):
    """JSON may write a whole number as 1.0; JavaScript cannot tell the two apart."""
    return int(value) if type(value) is float and value.is_integer() else value


def _tax(raw, field, kind, scope):
    if kind == "income":
        for key in ("taxRate", "taxCategory", "specialTax"):
            if not _absent(raw.get(key)):
                raise JofotaraError(f"{field}.{key}", "is not allowed on an income invoice")
        return None
    if kind == "sales" and not _absent(raw.get("specialTax")):
        raise JofotaraError(f"{field}.specialTax", "is only allowed when kind is special")
    if _absent(raw.get("taxRate")):
        raise JofotaraError(f"{field}.taxRate", "is required (use 0 for no tax)")
    scaled = parse_amount(raw["taxRate"], f"{field}.taxRate")
    rate = scaled // SCALE
    if scaled % SCALE != 0 or rate not in TAX_RATES:
        raise JofotaraError(f"{field}.taxRate", f"must be one of: {', '.join(map(str, TAX_RATES))}")
    category = None if _absent(raw.get("taxCategory")) else raw["taxCategory"]
    if scope != "local":
        if rate != 0:
            raise JofotaraError(f"{field}.taxRate", "must be 0 when scope is not local")
        category = "O" if category is None else category
        if category != "O":
            raise JofotaraError(f"{field}.taxCategory", "must be O when scope is not local")
    elif rate == 0:
        if category not in ("Z", "O"):
            raise JofotaraError(f"{field}.taxCategory", "is required for a 0 rate: Z (exempt) or O (zero rated)")
    else:
        category = "S" if category is None else category
        if category != "S":
            raise JofotaraError(f"{field}.taxCategory", "must be S for a rate above 0")
    special = 0
    if kind == "special":
        if _absent(raw.get("specialTax")):
            raise JofotaraError(f"{field}.specialTax", "is required (use 0 for none)")
        special = parse_amount(raw["specialTax"], f"{field}.specialTax")
    return {"rate": rate, "category": category, "special": special}


def _lines(items, kind, scope, is_return):
    if not isinstance(items, (list, tuple)) or not items:
        raise JofotaraError("lines", "must be a list with at least one line")
    if len(items) > 1000:
        raise JofotaraError("lines", "has more than 1000 lines")
    seen = set()
    lines = []
    for index, item in enumerate(items):
        field = f"lines[{index}]"
        raw = _object(item, field, _KEYS["line"])
        line_id = raw.get("id")
        if _absent(line_id):
            if is_return:
                raise JofotaraError(f"{field}.id", "is required on a return: use the ID from the original invoice")
            line_id = index + 1
        line_id = _whole(line_id)
        if type(line_id) is int and 0 < line_id <= 9_007_199_254_740_991:
            line_id = str(line_id)
        line_id = _text(line_id, f"{field}.id", max_length=50)
        if line_id in seen:
            raise JofotaraError(f"{field}.id", "is repeated; line IDs must be unique")
        seen.add(line_id)

        name = _text(raw.get("name"), f"{field}.name")
        quantity = parse_amount(raw.get("quantity"), f"{field}.quantity")
        if quantity == 0:
            raise JofotaraError(f"{field}.quantity", "must be above 0")
        unit_price = parse_amount(raw.get("unitPrice"), f"{field}.unitPrice")
        if unit_price == 0:
            raise JofotaraError(f"{field}.unitPrice", "must be above 0")
        gross = multiply(quantity, unit_price, field)
        discount = 0 if _absent(raw.get("discount")) else parse_amount(raw["discount"], f"{field}.discount")
        if discount > gross:
            raise JofotaraError(f"{field}.discount", "is larger than quantity x unit price")
        net = gross - discount

        tax = _tax(raw, field, kind, scope)
        special = tax["special"] if tax else 0
        general = percent_of(net + special, tax["rate"]) if tax else 0
        total = check_limit(net + special + general, field)
        lines.append({
            "id": line_id, "name": name, "quantity": quantity, "unitPrice": unit_price, "gross": gross,
            "discount": discount, "net": net, "tax": tax, "special": special, "general": general, "total": total,
        })
    return lines


def _buyer(value, scope):
    # PHP cannot tell an empty list from an empty object, so all three libraries read [] as no buyer.
    empty = _absent(value) or (isinstance(value, (list, tuple)) and not value)
    raw = {} if empty else _object(value, "buyer", _KEYS["buyer"])
    has_id = not _absent(raw.get("id"))
    if has_id and _absent(raw.get("idType")):
        raise JofotaraError("buyer.idType", "is required with buyer.id")
    id_type = "NIN" if _absent(raw.get("idType")) else raw["idType"]
    if id_type not in ID_TYPES:
        raise JofotaraError("buyer.idType", f"must be one of: {', '.join(ID_TYPES)}")

    def optional(key, pattern, message):
        return "" if _absent(raw.get(key)) else _matching(raw[key], f"buyer.{key}", re.compile(pattern), message)

    buyer = {
        "idType": id_type,
        "id": _digits(raw["id"], "buyer.id") if has_id else "",
        "name": _text(raw.get("name"), "buyer.name", required=False),
        "postalCode": optional("postalCode", r"[0-9A-Za-z]{1,5}", "must be at most 5 letters or digits"),
        "governorate": "" if _absent(raw.get("governorate")) else raw["governorate"],
        "phone": optional("phone", r"[0-9]{9,14}", "must be 9 to 14 digits"),
    }
    if buyer["governorate"] != "" and buyer["governorate"] not in GOVERNORATES:
        raise JofotaraError("buyer.governorate", f"must be one of: {', '.join(GOVERNORATES)}")
    if scope == "development" and (buyer["idType"] != "TN" or buyer["id"] == ""):
        raise JofotaraError("buyer.id", "a development area invoice needs the buyer's tax number (idType TN)")
    return buyer


def _escape(text):
    return text.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").replace('"', "&quot;")


def _el(name, body, attributes=""):
    """An element. ``body`` is text (escaped here) or a list of child elements."""
    inner = "".join(body) if isinstance(body, list) else _escape(body)
    return f"<{name}{attributes}>{inner}</{name}>"


def _money(name, value):
    return _el(name, format_amount(value), ' currencyID="JO"')


def _subtotal(taxable, amount, category, percent, scheme):
    return _el("cac:TaxSubtotal", [
        "" if taxable is None else _money("cbc:TaxableAmount", taxable),
        _money("cbc:TaxAmount", amount),
        _el("cac:TaxCategory", [
            _el("cbc:ID", category, ' schemeAgencyID="6" schemeID="UN/ECE 5305"'),
            "" if percent is None else _el("cbc:Percent", format_amount(percent * SCALE)),
            _el("cac:TaxScheme", [_el("cbc:ID", scheme, ' schemeAgencyID="6" schemeID="UN/ECE 5153"')]),
        ]),
    ])


def _allowance(reason, amount):
    return _el("cac:AllowanceCharge", [
        _el("cbc:ChargeIndicator", "false"),
        _el("cbc:AllowanceChargeReason", reason),
        _money("cbc:Amount", amount),
    ])


def _line(line, kind, is_return):
    tax_total = ""
    if line["tax"] is not None:
        # The guide's templates put TaxableAmount on special invoices and on general sales returns.
        taxable = line["net"] if kind == "special" or is_return else None
        tax_total = _el("cac:TaxTotal", [
            _money("cbc:TaxAmount", line["general"]),
            _money("cbc:RoundingAmount", line["total"]),
            _subtotal(taxable, line["special"], "S", None, "OTH") if kind == "special" else "",
            _subtotal(taxable, line["general"], line["tax"]["category"], line["tax"]["rate"], "VAT"),
        ])
    return _el("cac:InvoiceLine", [
        _el("cbc:ID", line["id"]),
        _el("cbc:InvoicedQuantity", format_amount(line["quantity"]), ' unitCode="PCE"'),
        _money("cbc:LineExtensionAmount", line["net"]),
        tax_total,
        _el("cac:Item", [_el("cbc:Name", line["name"])]),
        _el("cac:Price", [
            _money("cbc:PriceAmount", line["unitPrice"]),
            _el("cbc:BaseQuantity", "1", ' unitCode="C62"') if kind == "sales" and is_return else "",
            _allowance("DISCOUNT", line["discount"]),
        ]),
    ])


def _customer(buyer):
    return _el("cac:AccountingCustomerParty", [
        _el("cac:Party", [
            _el("cac:PartyIdentification", [_el("cbc:ID", buyer["id"], f' schemeID="{buyer["idType"]}"')]),
            _el("cac:PostalAddress", [
                "" if buyer["postalCode"] == "" else _el("cbc:PostalZone", buyer["postalCode"]),
                "" if buyer["governorate"] == "" else _el("cbc:CountrySubentityCode", buyer["governorate"]),
                _el("cac:Country", [_el("cbc:IdentificationCode", "JO")]),
            ]),
            _el("cac:PartyTaxScheme", [_el("cac:TaxScheme", [_el("cbc:ID", "VAT")])]),
            _el("cac:PartyLegalEntity", [_el("cbc:RegistrationName", buyer["name"])]),
        ]),
        "" if buyer["phone"] == "" else _el("cac:AccountingContact", [_el("cbc:Telephone", buyer["phone"])]),
    ])


def build_invoice(data: dict) -> dict:
    """Check the input and build the invoice.

    Returns ``{"xml": str, "totals": {...}}``. The keys of ``data`` are the same as in the
    JavaScript and PHP libraries. Raises :class:`JofotaraError`.
    """
    raw = _object(data, "invoice", _KEYS["invoice"])
    kind = _choice(raw.get("kind"), "kind", KINDS)
    scope = _choice(raw.get("scope"), "scope", SCOPES, "local")
    payment = _choice(raw.get("payment"), "payment", PAYMENTS, "cash")
    number = _text(raw.get("number"), "number", max_length=100)
    uuid = _uuid(raw.get("uuid"), "uuid")
    date = _date(raw.get("date"), "date")
    counter = _whole(raw.get("counter"))
    # 2^53 - 1, the same bound as the JavaScript and PHP libraries.
    if type(counter) is not int or not 1 <= counter <= 9_007_199_254_740_991:
        raise JofotaraError("counter", "must be a whole number from 1")
    note = _text(raw.get("note"), "note", required=False)

    seller = _object(raw.get("seller"), "seller", _KEYS["seller"])
    tax_number = _digits(seller.get("taxNumber"), "seller.taxNumber")
    seller_name = _text(seller.get("name"), "seller.name")
    sequence = _digits(seller.get("incomeSourceSequence"), "seller.incomeSourceSequence")

    original = None
    if not _absent(raw.get("returnOf")):
        r = _object(raw["returnOf"], "returnOf", _KEYS["returnOf"])
        original = {
            "number": _text(r.get("number"), "returnOf.number", max_length=100),
            "uuid": _uuid(r.get("uuid"), "returnOf.uuid"),
            "total": parse_amount(r.get("total"), "returnOf.total"),
            "reason": _text(r.get("reason"), "returnOf.reason"),
        }
        if original["total"] == 0:
            raise JofotaraError("returnOf.total", "must be above 0")

    buyer = _buyer(raw.get("buyer"), scope)
    lines = _lines(raw.get("lines"), kind, scope, original is not None)

    def total_of(key):
        return check_limit(sum(line[key] for line in lines), "lines")

    tax_exclusive = total_of("gross")
    discount = total_of("discount")
    special = total_of("special")
    tax = total_of("general")
    payable = total_of("total")

    if buyer["name"] == "" and (payment == "receivable" or payable > _NAME_THRESHOLD):
        raise JofotaraError("buyer.name", "is required for a receivable invoice or a total above 10,000 JOD")
    if original and payable > original["total"] + _TOLERANCE:
        raise JofotaraError("returnOf.total", "the return is larger than the original invoice")

    # The guide wants the whole opening tag on one line.
    root = _el(
        "Invoice",
        [
            _el("cbc:ProfileID", "reporting:1.0"),
            _el("cbc:ID", number),
            _el("cbc:UUID", uuid),
            _el("cbc:IssueDate", date),
            _el("cbc:InvoiceTypeCode", "381" if original else "388",
                f' name="{SCOPES[scope]}{PAYMENTS[payment]}{KINDS[kind]}"'),
            "" if note == "" else _el("cbc:Note", note),
            _el("cbc:DocumentCurrencyCode", "JOD"),
            _el("cbc:TaxCurrencyCode", "JOD"),
            _el("cac:BillingReference", [
                _el("cac:InvoiceDocumentReference", [
                    _el("cbc:ID", original["number"]),
                    _el("cbc:UUID", original["uuid"]),
                    _el("cbc:DocumentDescription", format_amount(original["total"])),
                ]),
            ]) if original else "",
            _el("cac:AdditionalDocumentReference", [_el("cbc:ID", "ICV"), _el("cbc:UUID", str(counter))]),
            _el("cac:AccountingSupplierParty", [
                _el("cac:Party", [
                    _el("cac:PostalAddress", [_el("cac:Country", [_el("cbc:IdentificationCode", "JO")])]),
                    _el("cac:PartyTaxScheme", [
                        _el("cbc:CompanyID", tax_number),
                        _el("cac:TaxScheme", [_el("cbc:ID", "VAT")]),
                    ]),
                    _el("cac:PartyLegalEntity", [_el("cbc:RegistrationName", seller_name)]),
                ]),
            ]),
            _customer(buyer),
            _el("cac:SellerSupplierParty", [
                _el("cac:Party", [_el("cac:PartyIdentification", [_el("cbc:ID", sequence)])]),
            ]),
            _el("cac:PaymentMeans", [
                _el("cbc:PaymentMeansCode", "10", ' listID="UN/ECE 4461"'),
                _el("cbc:InstructionNote", original["reason"]),
            ]) if original else "",
            _allowance("discount", discount),
            "" if kind == "income" else _el("cac:TaxTotal", [_money("cbc:TaxAmount", tax)]),
            _el("cac:LegalMonetaryTotal", [
                _money("cbc:TaxExclusiveAmount", tax_exclusive),
                _money("cbc:TaxInclusiveAmount", payable),
                _money("cbc:AllowanceTotalAmount", discount),
                _money("cbc:PayableAmount", payable),
            ]),
            *(_line(line, kind, original is not None) for line in lines),
        ],
        ' xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"'
        ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"'
        ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"'
        ' xmlns:ext="urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2"',
    )

    return {
        "xml": f'<?xml version="1.0" encoding="UTF-8"?>{root}',
        "totals": {
            "taxExclusive": format_amount(tax_exclusive),
            "discount": format_amount(discount),
            "specialTax": format_amount(special),
            "tax": format_amount(tax),
            "payable": format_amount(payable),
        },
    }
