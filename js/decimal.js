// Exact decimals with 9 places, kept in a BigInt. The ISTD guide allows up to 9 decimals.

import { JofotaraError } from "./errors.js";

export const SCALE = 1_000_000_000n;
/** No single value or total may exceed 100,000,000. */
export const LIMIT = 100_000_000n * SCALE;

/** Turn a decimal string ("12.5") or a non-negative number into a scaled BigInt. */
export function parseAmount(value, field) {
  const isText = typeof value === "string" && /^[0-9]{1,15}(\.[0-9]{1,9})?$/.test(value);
  const isNumber = typeof value === "number" && Number.isFinite(value) && value >= 0;
  if (!isText && !isNumber) {
    throw new JofotaraError(field, "must be a non-negative number, or a decimal string with at most 9 decimals");
  }
  // String(number) is the shortest exact form and may use an exponent, for example 1e-7.
  const [, int, frac = "", exp = "0"] = String(value).match(/^([0-9]+)(?:\.([0-9]+))?(?:e([+-][0-9]+))?$/) ?? [];
  if (int === undefined || Number(exp) > 15) throw new JofotaraError(field, "is too large");
  const digits = BigInt(int + frac);
  const shift = 9 + Number(exp) - frac.length;
  let scaled;
  if (shift >= 0) {
    scaled = digits * 10n ** BigInt(shift);
  } else {
    // Round half up at the ninth decimal.
    const divisor = 10n ** BigInt(-shift);
    scaled = (digits + divisor / 2n) / divisor;
  }
  return checkLimit(scaled, field);
}

export function checkLimit(scaled, field) {
  if (scaled > LIMIT) throw new JofotaraError(field, "is too large (the limit is 100,000,000)");
  return scaled;
}

export function multiply(a, b, field) {
  return checkLimit((a * b + SCALE / 2n) / SCALE, field);
}

/** `rate` is a whole percent (BigInt). */
export function percentOf(amount, rate) {
  return (amount * rate + 50n) / 100n;
}

/** At least 3 decimals (the dinar has 1000 fils), at most 9. */
export function format(scaled) {
  const frac = String(scaled % SCALE).padStart(9, "0").replace(/0{1,6}$/, "");
  return `${scaled / SCALE}.${frac}`;
}
