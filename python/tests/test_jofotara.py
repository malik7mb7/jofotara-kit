import base64
import copy
import json
import pathlib
import sys
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "python"))

from jofotara_kit import ENDPOINT, JofotaraClient, JofotaraError, build_invoice, classify_response  # noqa: E402
from jofotara_kit.decimals import format_amount, parse_amount  # noqa: E402

CASES = ROOT / "tests" / "cases"


def read(name):
    return (CASES / name).read_text(encoding="utf-8")


def load(name):
    return json.loads(read(name))


class InvoiceTests(unittest.TestCase):
    def test_golden_xml(self):
        paths = [p for p in sorted(CASES.glob("*.json")) if not p.name.startswith("_")]
        self.assertTrue(paths)
        for path in paths:
            with self.subTest(path.stem):
                built = build_invoice(load(path.name))["xml"] + "\n"
                self.assertEqual(built, read(f"{path.stem}.xml"))

    def test_invalid_inputs_are_refused(self):
        for spec in load("_invalid.json"):
            with self.subTest(spec["name"]):
                data = load(f"{spec['base']}.json")
                if "set" in spec:
                    data.update(spec["set"])
                else:
                    *keys, last = spec["path"].split(".")
                    node = data
                    for key in keys:
                        node = node[int(key)] if isinstance(node, list) else node[key]
                    if "value" in spec:
                        node[last] = spec["value"]
                    else:
                        del node[last]
                with self.assertRaises(JofotaraError) as caught:
                    build_invoice(data)
                self.assertEqual(caught.exception.field, spec["field"])

    def test_amounts(self):
        def show(value):
            return format_amount(parse_amount(value, "x"))

        self.assertEqual(show(0.1), "0.100")
        self.assertEqual(show(0.1 + 0.2), "0.300")
        self.assertEqual(show("12.3456"), "12.3456")
        self.assertEqual(show(1e-7), "0.0000001")
        self.assertEqual(show(5e-10), "0.000000001")
        self.assertEqual(show(4e-10), "0.000")
        self.assertEqual(show("99999999.999999999"), "99999999.999999999")
        bad_values = (1e30, float("inf"), float("nan"), 10**5000, None, [], True, "1\n", "1e3", chr(0x661), -0.5)
        for index, bad in enumerate(bad_values):
            with self.subTest(index=index), self.assertRaises(JofotaraError):
                parse_amount(bad, "x")

    def test_negative_zero_and_whole_floats(self):
        data = load("sales-cash.json")
        data["counter"] = 1.0
        data["lines"][0]["id"] = 1.0
        data["lines"][0]["discount"] = -0.0
        self.assertIn("<cac:InvoiceLine><cbc:ID>1</cbc:ID>", build_invoice(data)["xml"])

    def test_empty_list_is_no_buyer(self):
        data = load("sales-cash.json")
        del data["buyer"]
        self.assertEqual(build_invoice({**data, "buyer": []}), build_invoice(data))

    def test_input_is_not_changed(self):
        data = load("sales-return.json")
        before = copy.deepcopy(data)
        build_invoice(data)
        self.assertEqual(data, before)

    def test_lone_surrogate_is_refused(self):
        data = load("sales-cash.json")
        data["lines"][0]["name"] = "\ud800"
        with self.assertRaises(JofotaraError):
            build_invoice(data)


class Handler(BaseHTTPRequestHandler):
    seen = []

    def log_message(self, *args):
        pass

    def reply(self, status, body, headers=()):
        self.send_response(status)
        for name, value in headers:
            self.send_header(name, value)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        raw = self.rfile.read(int(self.headers["Content-Length"]))
        Handler.seen.append((self.path, dict(self.headers), raw))
        if self.path == "/redirect":
            return self.reply(307, b"", [("Location", "/core/invoices/")])
        if self.path == "/slow":
            time.sleep(1)
            return None
        if self.path == "/drop":
            self.close_connection = True
            return None
        if self.headers["Secret-Key"] != "test-secret":
            return self.reply(403, b'{"message":"Forbidden"}')
        return self.reply(200, b'{"EINV_STATUS":"SUBMITTED","EINV_QR":"abc"}')


class ClientTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        cls.server.daemon_threads = True
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.base = f"http://127.0.0.1:{cls.server.server_address[1]}"
        cls.xml = build_invoice(load("sales-cash.json"))["xml"]

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()

    def setUp(self):
        Handler.seen.clear()

    def client(self, path="/core/invoices/", **kwargs):
        kwargs.setdefault("secret_key", "test-secret")
        return JofotaraClient("test-client", endpoint=self.base + path, **kwargs)

    def test_answers(self):
        for spec in load("_responses.json"):
            with self.subTest(spec["name"]):
                result = classify_response(spec["httpStatus"], spec["body"])
                self.assertEqual(result["outcome"], spec["outcome"])
                self.assertEqual(result["alreadySubmitted"], spec["alreadySubmitted"])
                self.assertEqual(result["message"], spec["message"])
                self.assertEqual(result["qr"] is not None, spec["outcome"] == "accepted")
                if "errorCount" in spec:
                    self.assertEqual(len(result["errors"]), spec["errorCount"])
                if "bodyType" in spec:
                    self.assertEqual("text" if isinstance(result["body"], str) else "object", spec["bodyType"])

    def test_request_matches_the_guide(self):
        result = self.client().submit(self.xml)
        self.assertEqual(result["outcome"], "accepted")
        (path, headers, raw), = Handler.seen
        lower = {name.lower(): value for name, value in headers.items()}
        self.assertEqual(path, "/core/invoices/")
        self.assertEqual(lower["client-id"], "test-client")
        self.assertEqual(lower["secret-key"], "test-secret")
        self.assertEqual(lower["content-type"], "application/json")
        body = json.loads(raw)
        self.assertEqual(list(body), ["invoice"])
        self.assertEqual(base64.b64decode(body["invoice"]).decode("utf-8"), self.xml)

    def test_wrong_keys(self):
        self.assertEqual(self.client(secret_key="nope").submit(self.xml)["outcome"], "unauthorized")

    def test_redirect_is_not_followed(self):
        result = self.client("/redirect").submit(self.xml)
        self.assertEqual((result["outcome"], result["httpStatus"]), ("unknown", 307))
        self.assertEqual(len(Handler.seen), 1)

    def test_timeout_is_unknown(self):
        result = self.client("/slow", timeout=0.2).submit(self.xml)
        self.assertEqual(result["outcome"], "unknown")
        self.assertIsNone(result["httpStatus"])
        self.assertEqual(result["message"], "No answer from JoFotara (timeout)")
        self.assertEqual(len(Handler.seen), 1)

    def test_dropped_connection_is_unknown(self):
        result = self.client("/drop").submit(self.xml)
        self.assertEqual((result["outcome"], result["httpStatus"]), ("unknown", None))

    def test_secret_is_hidden(self):
        client = JofotaraClient("id", "TOPSECRET")
        self.assertNotIn("TOPSECRET", repr(client))
        for bad in ("", "a b", "abc\r\nX: 1", None):
            with self.assertRaises(JofotaraError) as caught:
                JofotaraClient("id", bad)
            self.assertNotIn("X: 1", str(caught.exception))

    def test_endpoint_must_be_https_or_local(self):
        for bad in ("http://example.com/", "http://localhost.example.com/", "ftp://localhost/",
                    "https://u:p@example.com/", "nonsense", "http://localhost:abc/", "http://localhost\\@example.com/"):
            with self.subTest(bad), self.assertRaises(JofotaraError):
                JofotaraClient("id", "k", endpoint=bad)
        for good in (ENDPOINT, "http://localhost:1/", "http://127.0.0.1:1/", "http://[::1]:1/"):
            JofotaraClient("id", "k", endpoint=good)
        self.assertEqual(ENDPOINT, "https://backend.jofotara.gov.jo/core/invoices/")

    def test_bad_timeout_is_refused_at_once(self):
        # A timeout of 0 or None would fail or hang inside submit(), where it looks like a send that may have arrived.
        for bad in (0, -1, None, True, "30", float("inf"), float("nan")):
            with self.subTest(bad), self.assertRaises(JofotaraError):
                JofotaraClient("id", "k", timeout=bad)
        JofotaraClient("id", "k", timeout=0.5)

    def test_only_built_xml_is_sent(self):
        for bad in ("<Invoice/>", None):
            with self.assertRaises(JofotaraError):
                self.client().submit(bad)


if __name__ == "__main__":
    unittest.main()
