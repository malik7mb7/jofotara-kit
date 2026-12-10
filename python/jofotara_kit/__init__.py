"""Build and send Jordan JoFotara e-invoices."""

from .client import ENDPOINT, JofotaraClient, classify_response
from .errors import JofotaraError
from .invoice import GOVERNORATES, ID_TYPES, KINDS, PAYMENTS, SCOPES, TAX_RATES, build_invoice

__version__ = "0.1.0"

__all__ = [
    "ENDPOINT",
    "GOVERNORATES",
    "ID_TYPES",
    "KINDS",
    "PAYMENTS",
    "SCOPES",
    "TAX_RATES",
    "JofotaraClient",
    "JofotaraError",
    "build_invoice",
    "classify_response",
]
