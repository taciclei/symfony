import contextlib
import runpy
import sqlite3
import tempfile
from pathlib import Path
import unittest


BENCH = runpy.run_path(str(Path(__file__).resolve().parents[1] / "tools/benchmark-storefront.py"))
HTML = [b"Content-Type: text/html; charset=UTF-8", b"X-Storefront-Worker: 42"]


class StorefrontBenchmarkTest(unittest.TestCase):
    def test_requires_the_product_page_and_the_same_worker(self):
        verify = BENCH["verify"]
        body = BENCH["EXPECTED"]
        self.assertEqual(42, verify((200, HTML, body + b"\n", ""), None))
        for response in (
            (500, HTML, body, ""),
            (200, HTML, body.replace(b"&amp;", b"&"), ""),
            (200, HTML, body, "warning"),
            (200, HTML[:1], body, ""),
            (200, HTML[1:], body, ""),
            (200, HTML[:1] + [b"X-Storefront-Worker: 1234"], body, ""),
        ):
            with self.subTest(response=response), self.assertRaises(RuntimeError):
                verify(response, 42)

    def test_rates_include_elapsed_client_time_and_steady_latency_keeps_slow_requests(self):
        serial = [{"duration_ns": [1, 2], "elapsed_ns": 5_000_000}]
        paced = [{
            "duration_ns": [i * 1_000_000 for i in range(1, 21)],
            "scheduled_ns": [i * 1_000_000 for i in range(3, 23)],
            "rss_kib": 32768,
        }]
        result = BENCH["summarize"]({
            "serial": {m: serial for m in BENCH["MODES"]},
            "steady": {m: paced for m in BENCH["MODES"]},
        })
        for row in result.values():
            self.assertEqual({
                "serial_requests_per_second": 400, "p50_ms": 10, "p95_ms": 19,
                "scheduled_p95_ms": 21, "over_20ms": 2, "worker_rss_mib": 32,
            }, row)

    def test_strict_result_cannot_hide_a_slower_metric_or_a_tie(self):
        php = dict(serial_requests_per_second=800, p50_ms=1.2, p95_ms=1.6, worker_rss_mib=28, over_20ms=0)
        rust = dict(serial_requests_per_second=900, p50_ms=1.0, p95_ms=1.2, worker_rss_mib=20, over_20ms=0)
        self.assertEqual([], BENCH["regressions"]({"php": php, "rust": rust}))
        for metric in php:
            with self.subTest(metric=metric):
                changed = {**rust, metric: 1 if metric == "over_20ms" else php[metric]}
                self.assertEqual([metric], BENCH["regressions"]({"php": php, "rust": changed}))

    def test_catalog_is_available_to_the_existing_in_memory_connection(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "catalog.sqlite"
            BENCH["seed"](path)
            with contextlib.closing(sqlite3.connect(":memory:")) as db:
                db.execute("ATTACH DATABASE ? AS catalog", (str(path),))
                db.execute("PRAGMA query_only = ON")
                self.assertEqual(("A&B <1>", "books"), db.execute(
                    "SELECT p.name, c.name FROM product p JOIN category c ON c.id = p.category_id WHERE p.id = 1"
                ).fetchone())
                with self.assertRaises(sqlite3.OperationalError):
                    db.execute("DELETE FROM product")


if __name__ == "__main__":
    unittest.main()
