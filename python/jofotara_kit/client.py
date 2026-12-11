"""Sends an invoice to JoFotara and sorts the answer into one of four outcomes."""

import base64
import http.client
import json
import math
import re
import socket
import urllib.error
import urllib.parse
import urllib.request

from .errors import JofotaraError

ENDPOINT = "https://backend.jofotara.gov.jo/core/invoices/"

_LOOPBACK = {"localhost", "127.0.0.1", "::1"}
_VISIBLE = re.compile(r"[\x21-\x7e]+")


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    # urllib would otherwise forward the key headers to wherever the redirect points.
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def _credential(value, field):
    # The value is never put in an error message.
    if not isinstance(value, str) or _VISIBLE.fullmatch(value) is None:
        raise JofotaraError(field, "is required and may not contain spaces or line breaks")
    return value


def _check_endpoint(url):
    message = "must use https (plain http is allowed for localhost only)"
    if not isinstance(url, str) or _VISIBLE.fullmatch(url) is None or "\\" in url:
        raise JofotaraError("endpoint", message)
    try:
        parts = urllib.parse.urlsplit(url)
        host = parts.hostname
        parts.port  # raises on a bad port
    except ValueError:
        raise JofotaraError("endpoint", message) from None
    local = parts.scheme == "http" and host in _LOOPBACK
    if not host or (parts.scheme != "https" and not local) or "@" in parts.netloc:
        raise JofotaraError("endpoint", message)
    return url


def _entries(items):
    def text(entry, key):
        value = entry.get(key) if isinstance(entry, dict) else None
        return value if isinstance(value, str) else ""

    if not isinstance(items, list):
        return []
    return [
        {"code": text(e, "EINV_CODE"), "category": text(e, "EINV_CATEGORY"), "message": text(e, "EINV_MESSAGE")}
        for e in items
    ]


def _string(value):
    return value if isinstance(value, str) and value != "" else None


def classify_response(http_status: int, body_text: str) -> dict:
    """Read an HTTP answer from JoFotara.

    ``outcome`` is "accepted" (keep the QR), "rejected" (fix and resend with the same number and UUID),
    "unauthorized" (check the credentials) or "unknown" (it may or may not have arrived: resend the same XML).
    """
    body = None
    try:
        parsed = json.loads(body_text)
        if isinstance(parsed, dict):
            body = parsed
    except (ValueError, RecursionError):
        pass  # Not JSON: gateway pages and the like.
    data = body or {}
    status = _string(data.get("EINV_STATUS"))
    results = data.get("EINV_RESULTS") if isinstance(data.get("EINV_RESULTS"), dict) else {}
    errors = _entries(results.get("ERRORS")) + _entries(data.get("ERRORS"))
    if _string(data.get("EINV_MESSAGE")):
        errors.append({"code": "", "category": "", "message": data["EINV_MESSAGE"]})

    ok = 200 <= http_status < 300
    # The guide (p104) says EINV_STATUS decides, not the HTTP code: a 400 that says submitted is not a rejection.
    says_submitted = status in ("SUBMITTED", "ALREADY_SUBMITTED")
    qr = _string(data.get("EINV_QR"))
    outcome = "unknown"
    message = ""
    if http_status in (401, 403):
        outcome = "unauthorized"
        message = "JoFotara refused the Client-Id or Secret-Key"
    elif (ok and status == "NOT_SUBMITTED") or (http_status == 400 and not says_submitted):
        outcome = "rejected"
        message = (errors[0]["message"] if errors else "") or "JoFotara did not accept the invoice"
    elif ok and says_submitted:
        if qr:
            outcome = "accepted"
        else:
            message = "The answer says submitted but has no QR code"
    else:
        message = f"Unexpected answer (HTTP {http_status})"

    return {
        "outcome": outcome,
        "httpStatus": http_status,
        "status": status,
        "alreadySubmitted": outcome == "accepted" and status == "ALREADY_SUBMITTED",
        "qr": qr if outcome == "accepted" else None,
        "signedInvoice": _string(data.get("EINV_SINGED_INVOICE")),  # spelled this way by the API
        "number": _string(data.get("EINV_NUM")),
        "uuid": _string(data.get("EINV_INV_UUID")),
        "errors": errors,
        "warnings": _entries(results.get("WARNINGS")),
        "message": message,
        "body": body if body is not None else body_text[:2000],
    }


class JofotaraClient:
    """``client_id`` and ``secret_key`` come from the device-linking screen in the JoFotara portal."""

    def __init__(self, client_id: str, secret_key: str, endpoint: str = ENDPOINT, timeout: float = 30) -> None:
        self._client_id = _credential(client_id, "clientId")
        self._secret_key = _credential(secret_key, "secretKey")
        self._endpoint = _check_endpoint(endpoint)
        # Checked here: inside submit() a bad value would look like a send that may have arrived.
        valid = isinstance(timeout, (int, float)) and not isinstance(timeout, bool) and math.isfinite(timeout)
        if not valid or timeout <= 0:
            raise JofotaraError("timeout", "must be a number of seconds above 0")
        self._timeout = timeout
        handlers = [_NoRedirect()]
        if urllib.parse.urlsplit(endpoint).hostname in _LOOPBACK:
            handlers.append(urllib.request.ProxyHandler({}))  # a system proxy must not see local test calls
        self._opener = urllib.request.build_opener(*handlers)

    def __repr__(self) -> str:
        return f"JofotaraClient(endpoint={self._endpoint!r})"

    def submit(self, xml: str) -> dict:
        """Send the XML once. It never retries: after "unknown", resend the very same XML."""
        if not isinstance(xml, str) or not xml.startswith("<?xml"):
            raise JofotaraError("xml", "must be the XML from build_invoice")
        body = json.dumps({"invoice": base64.b64encode(xml.encode("utf-8")).decode("ascii")}).encode("ascii")
        request = urllib.request.Request(self._endpoint, data=body, method="POST")
        # urllib would send "Client-id" with add_header; header names are case-insensitive over HTTP.
        request.add_header("Client-Id", self._client_id)
        request.add_header("Secret-Key", self._secret_key)
        request.add_header("Content-Type", "application/json")
        try:
            try:
                with self._opener.open(request, timeout=self._timeout) as response:
                    status, answer = response.status, response.read()
            except urllib.error.HTTPError as error:
                with error:
                    status, answer = error.code, error.read()
        except (OSError, http.client.HTTPException) as error:
            reason = getattr(error, "reason", error)
            timed_out = isinstance(reason, (TimeoutError, socket.timeout))
            result = classify_response(0, "")
            result["httpStatus"] = None
            result["message"] = f"No answer from JoFotara ({'timeout' if timed_out else 'network error'})"
            return result
        return classify_response(status, answer.decode("utf-8", errors="replace"))
