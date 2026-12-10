"""Exact decimals with 9 places, kept in an int. The ISTD guide allows up to 9 decimals."""

import math
import re

from .errors import JofotaraError

SCALE = 1_000_000_000
#: No single value or total may exceed 100,000,000.
LIMIT = 100_000_000 * SCALE

_TEXT = re.compile(r"[0-9]{1,15}(\.[0-9]{1,9})?")
_PARTS = re.compile(r"([0-9]+)(?:\.([0-9]+))?(?:e([+-][0-9]+))?")


def parse_amount(value, field: str) -> int:
    """Turn a decimal string ("12.5") or a non-negative number into a scaled int."""
    is_text = isinstance(value, str) and _TEXT.fullmatch(value) is not None
    is_number = (
        isinstance(value, (int, float))
        and not isinstance(value, bool)
        and (isinstance(value, int) or math.isfinite(value))
        and value >= 0
    )
    if not (is_text or is_number):
        raise JofotaraError(field, "must be a non-negative number, or a decimal string with at most 9 decimals")
    if isinstance(value, int) and value > LIMIT:
        raise JofotaraError(field, "is too large (the limit is 100,000,000)")
    if is_number and value == 0:
        return 0  # also -0.0, as in the other libraries
    # repr(float) is the shortest exact form and may use an exponent, for example 1e-07.
    parts = _PARTS.fullmatch(value if is_text else repr(float(value)) if isinstance(value, float) else str(int(value)))
    if parts is None or int(parts[3] or 0) > 15:
        raise JofotaraError(field, "is too large")
    fraction = parts[2] or ""
    digits = int(parts[1] + fraction)
    shift = 9 + int(parts[3] or 0) - len(fraction)
    if shift >= 0:
        scaled = digits * 10**shift
    else:
        # Round half up at the ninth decimal.
        divisor = 10**-shift
        scaled = (digits + divisor // 2) // divisor
    return check_limit(scaled, field)


def check_limit(scaled: int, field: str) -> int:
    if scaled > LIMIT:
        raise JofotaraError(field, "is too large (the limit is 100,000,000)")
    return scaled


def multiply(a: int, b: int, field: str) -> int:
    return check_limit((a * b + SCALE // 2) // SCALE, field)


def percent_of(amount: int, rate: int) -> int:
    """``rate`` is a whole percent."""
    return (amount * rate + 50) // 100


def format_amount(scaled: int) -> str:
    """At least 3 decimals (the dinar has 1000 fils), at most 9."""
    fraction = f"{scaled % SCALE:09d}"
    return f"{scaled // SCALE}.{fraction[:max(3, len(fraction.rstrip('0')))]}"
