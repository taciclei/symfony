from pathlib import Path
import unittest


SOURCE = Path(__file__).resolve().parents[1] / "src"


class ZendBridgeTest(unittest.TestCase):
    def test_native_code_stays_in_rust_as_the_bridge_shrinks(self):
        bridge = SOURCE / "zend_bridge.c"
        sources = sorted(path for path in SOURCE.rglob("*") if path.suffix.lower() in {
            ".c", ".cc", ".cpp", ".cxx", ".h", ".hpp", ".inc",
        })
        self.assertEqual([bridge], sources, "Keep new Symfony implementation code in Rust.")
        # Lower the ceiling as existing Zend helpers move into Rust.
        lines = bridge.read_text(encoding="utf-8").splitlines()
        self.assertLessEqual(len(lines), 22_540, "The Zend bridge grew. Move the implementation into Rust.")


if __name__ == "__main__":
    unittest.main()
