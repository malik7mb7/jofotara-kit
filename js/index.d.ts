export type Amount = number | string;

export interface InvoiceInput {
  number: string;
  uuid: string;
  /** yyyy-mm-dd */
  date: string;
  /** The invoice counter (ICV), starting at 1. */
  counter: number;
  kind: "income" | "sales" | "special";
  scope?: "local" | "export" | "development" | "transit" | "foreign" | "freezone";
  payment?: "cash" | "receivable";
  note?: string;
  seller: { taxNumber: string; name: string; incomeSourceSequence: string };
  buyer?: {
    idType?: "NIN" | "PN" | "TN";
    id?: string;
    name?: string;
    postalCode?: string;
    governorate?: string;
    phone?: string;
  };
  lines: Array<{
    id?: string | number;
    name: string;
    quantity: Amount;
    unitPrice: Amount;
    discount?: Amount;
    taxRate?: Amount;
    taxCategory?: "S" | "Z" | "O";
    specialTax?: Amount;
  }>;
  /** Present on a return (credit) invoice. */
  returnOf?: { number: string; uuid: string; total: Amount; reason: string };
}

export interface BuiltInvoice {
  xml: string;
  totals: { taxExclusive: string; discount: string; specialTax: string; tax: string; payable: string };
}

export interface ResultEntry {
  code: string;
  category: string;
  message: string;
}

export interface SubmitResult {
  outcome: "accepted" | "rejected" | "unauthorized" | "unknown";
  httpStatus: number | null;
  status: string | null;
  alreadySubmitted: boolean;
  qr: string | null;
  signedInvoice: string | null;
  number: string | null;
  uuid: string | null;
  errors: ResultEntry[];
  warnings: ResultEntry[];
  message: string;
  body: unknown;
}

export class JofotaraError extends Error {
  constructor(field: string, message: string);
  field: string;
}

export function buildInvoice(input: InvoiceInput): BuiltInvoice;
export function classifyResponse(httpStatus: number, bodyText: string): SubmitResult;

export class JofotaraClient {
  constructor(options: {
    clientId: string;
    secretKey: string;
    endpoint?: string;
    timeoutMs?: number;
    fetch?: typeof fetch;
  });
  submit(xml: string): Promise<SubmitResult>;
}

export const ENDPOINT: string;
export const KINDS: Readonly<Record<string, string>>;
export const SCOPES: Readonly<Record<string, string>>;
export const PAYMENTS: Readonly<Record<string, string>>;
export const ID_TYPES: readonly string[];
export const GOVERNORATES: readonly string[];
export const TAX_RATES: readonly number[];
