"""Send random requests to the original Symfony and to this library, and compare each answer.

python3 tests/symfony/compare.py SYMFONY/src VENDOR/autoload.php [--requests 10000] [--seed 1]

PHP must run without the extension. The requests avoid the differences that the README lists."""

import argparse
import json
import os
import random
import subprocess
import sys
import tempfile
from pathlib import Path
from urllib.parse import quote, quote_plus

HERE = Path(__file__).resolve().parent
TOKEN = {"Authorization": "Bearer jeton-essai"}
JSON = {"Accept": "application/json"}
BODY = {**JSON, "Content-Type": "application/json"}
FORM = {**JSON, "Content-Type": "application/x-www-form-urlencoded"}

TEXTS = ["", "a", "ab", "abc", "abcd", "a@b.c", "ada@example.com", "é", "ééé", "<&>\"'/\\", "0", "1", "2", " 3", "1.5", "-1", "true", "off", "null",
         "\u2028", "😀", "a\nb", "x" * 21, "a@b", "NaN", "1e3", ".5", "5.", "+1", "-", "INF", "yes ", "\t1", "$", "{{ value }}", "|", "\x7f", "a\0b"]
NUMBERS = ["0", "1", "2", "3", "-1", "-2", "-3", "4", "9", "10", "-0", "0.0", "-0.0", "0.5", "0.49999999999999994", "1.5", "2.0", "2.5", "3.5", "1e0", "1E+2", "1e-7",
           "1e400", "123456789.123456789", "9223372036854775807", "9223372036854775808", "-9223372036854775808", "-9223372036854775809", "1234567890123456"]
WORDS = ["a", "z", "A", "&", "a&b", "a\n", "a\n\n", "1", "aé", "é", "éa", "a²", "a_", "a/", "a\u0301", "a\u200d", "\u203fa", "ſa", "a٣", "<script", "<SCRIPT>", "a$", "a$b"]
UUIDS = ["0189d6f0-1b2c-7abc-8def-0123456789ab", "00000000-0000-0000-0000-000000000000", "FFFFFFFF-ffff-ffff-ffff-ffffffffffff", "0189d6f01b2c7abc8def0123456789ab",
         "{0189-d6f0-1b2c-7abc-8def-0123-4567-89ab}", "[0189d6f01b2c-7abc-8def0123456789ab]", "01ARZ3NDEKTSV4RRFFQ69G5FAV", "01arz3ndektsv4rrffq69g5fav", "81ARZ3NDEKTSV4RRFFQ69G5FAV",
         "2AifFTC3zXgZzK5fPrrprL", "zzzzzzzzzzzzzzzzzzzzzz", "abcdefghijklmnop", "éééééééé", "x"]
HOSTS = ["example.com", "a.b", "localhost", "127.0.0.1", "1.2.3.4.", "999.1.1.1", "a..b", ".a", "a.", "é.fr", "例え.jp", "a.xn--p1ai", "a_b.c-d", "a$.b", "a.b$", "-", "[::1]", "[::ffff:1.2.3.4]", "[1:2:3:4:5:6:7:8]",
         "[1:2:3:4:5:6:7:8:9]", "[1::2::3]", "[::1.2.3.256]", "[1:2:3:4:5:6:1.2.3.4]", "[fe80::]", "[12345::]", "a b.c", ""]

VERSIONS = ["10", "10.0", "1e1", " 10", "10 ", "+10", "010", "9", "9.99", "11", "1", "1.0", "1.", "1.00", "01", "+1.0e0", ".1e1", "1x", "abc", "b", "ba", "B", "~", "~a", "é", "", " ", "-0", "0", "9223372036854775807", "9223372036854775808",
            "9223372036854775809", "-9223372036854775809", "1e400", "-1e400", "1e5.5", "0x1", "1_0", "1 0", "\n1", "\v1\f"]
IPS = ["127.0.0.1", "1.2.3.4", "8.8.8.8", "10.0.0.1", "192.168.1.1", "172.16.0.1", "172.32.0.1", "100.64.0.1", "198.18.0.1", "203.0.113.9", "224.0.0.1", "01.2.3.4", "1.2.3", "256.1.1.1", "::", "::1", "1::", "fe80::1", "fd00::1", "2001:db8::1",
       "2001:4860:4860::8888", "::ffff:1.2.3.4", "::1.2.3.4", "1:2:3:4:5:6:7:8", "1:2:3:4:5:6:7::", "::2:3:4:5:6:7:8", "1:2:3:4:5:6:1.2.3.4", "1:2:3:4:5::1.2.3.4", "1:2:3:4::5:6:7:8", "1::2::3", "12345::", "64:ff9b::1", "2002::1", "2001:2::1", "100::1"]
DATES = ["after", "within", "past", "future", "exact", "other", "period"]
BOUNDS = [*DATES, "word", "version", "same", "different", "three", "notFive", "fourth", "step", "tenth", "third", "accepted", "refused", "date", "time", "minutes", "moment", "written", "ip", "ipv6", "anyIp", "publicIp"]
LISTS = ["texts", "integers", "floats", "booleans", "states", "days", "links", "groups", "prices", "emails"]


class Requests:
    def __init__(self, seed):
        self.random = random.Random(seed)
        self.choice = self.random.choice

    def chance(self, share):
        return self.random.random() < share

    # The texts of each kind of property.

    def date(self):
        two = lambda limit: "%02d" % self.random.randint(0, limit)
        text = self.choice(["2026", "2024", "1970", "2000", "1900", "0000", "9999", "%04d" % self.random.randint(0, 9999)]) + "-" + two(13) + "-" + two(32)
        if self.chance(0.9):
            text += self.choice("TTT ") + two(25) + ":" + two(60)
            if self.chance(0.8):
                text += ":" + two(61)
                if self.chance(0.3):
                    text += "." + "".join(self.choice("0123456789") for _ in range(self.random.randint(1, 9)))
            if self.chance(0.8):
                text += self.choice(["Z", "Z", "z", "+" + two(14) + ":" + two(60), "-" + two(14) + ":" + two(60), "+" + two(14) + two(60), "-" + two(14)])
        return text

    def uuid(self):
        text = self.choice(UUIDS[:1] * 3 + UUIDS)
        if self.chance(0.4):
            at = self.random.randrange(len(text))
            text = text[:at] + self.choice(["-", "0", "4", "8", "c", "F", "g", "é", ""]) + text[at + self.random.randint(0, 1):]
        return text

    def url(self):
        text = self.choice(["http://", "https://", "HTTP://", "ftp://", "//", "http:/", "", "a+b://"]) + self.choice(["", "", "", "u@", "u:p@", "u:@", ":p@", "é%20:a:b@", "@"]) + self.choice(HOSTS)
        text += self.choice(["", "", "", ":80", ":", ":0", ":65535", ":65536", ":00080", ":000080", ":a"]) + self.choice(["", "", "/", "/a//b", "/é%20;:@", "/%2", "/a b", "/a|b", "/a:80"])
        return text + self.choice(["", "", "?", "?a[]=b&c=/?", "?a|b", "?é@"]) + self.choice(["", "", "#", "#a/?#b", "#[", "#é"])

    def text(self, name):
        pools = {"word": WORDS, "wide": WORDS, "clean": WORDS, "status": ["draft", "live", "Live", "live ", ""], "level": ["1", "0", "-2", " 1", "1.0", "1.9", "-2.5", "1e0", "01", "1x", "2"], "sort": ["name", "price"]}
        if name in ("url", "link"):
            return self.url()
        if name in ("id", "parent", "uuid", "random", "dated", "loose", "links"):
            return self.uuid()
        if name in ("at", "end", "days"):
            # PHP reads other texts, such as "1".
            return self.date()
        pools["states"], pools["other"] = pools["status"], pools["level"]
        return self.choice(pools.get(name, TEXTS) if self.chance(0.9) else TEXTS)

    def bound(self, name):
        """A text for a property of Bounds."""
        two = lambda limit: self.choice(["%d", "%02d", "%02d", "%02d", "%02d"]) % self.random.randint(0, limit)
        year = self.choice(["2026", "2026", "2024", "1900", "2000", "0000", "26", "%d" % self.random.randint(0, 10100)])
        day, time = [year, two(13), two(32)], [two(24), two(60), two(60)]
        if name == "future":
            # The message about another one has the current time.
            return "90" + self.date()[2:]
        if name in DATES:
            near = ["2026-01-01T00:00:00Z", "2026-01-01T01:00:00+01:00", "2026-01-01T10:00:00Z", "2026-05-01", "2026-05-01T09:30:00Z", "2026-05-01T09:30:00.5Z", "2026-06-30", "2026-12-31T23:59:59.5Z", "1500-02-01", "1582-10-04", "1582-10-15"]
            # The validator of Symfony cannot write the year 10000.
            return self.choice(near) if self.chance(0.4) else self.date().replace("9999", "9998")
        texts = {"date": "-".join(day), "time": ":".join(time), "minutes": ":".join(time[:2]), "moment": "-".join(day) + " " + ":".join(time), "written": f"{day[2]}/{day[1]}/{day[0]} at {time[0]}:{time[1]}"}
        if name in texts or name.lower().endswith("ip") or name == "ipv6":
            text = texts.get(name) or self.choice(IPS)
            if self.chance(0.15):
                at = self.random.randrange(len(text))
                text = text[:at] + self.choice(["-", "0", "5", ":", ".", " ", "a", "\t", "\0", "é", "T", ""]) + text[at + self.random.randint(0, 1):]
            return text
        return self.choice(VERSIONS + ["a", "true", "3", "5", "6", "-8", "0.3", "0.5", "NaN", "INF", "-INF"])

    def list_value(self, name):
        pools = {"texts": ['"a"', '"b"', '"é"', '"abcd"', '""', '"1"', '"01"'], "integers": ["1", "2", "3", "0", "-1", "9223372036854775807"], "floats": ["0.5", "1", "1.0", "0.0", "-0.0", "0.3", "1e0", "1.5"], "booleans": ["true", "false"],
                 "states": ['"draft"', '"live"'], "emails": ['"a@b.c"', '"a"', '""'], "links": [f'"{text}"' for text in UUIDS[:3]], "days": ['"2026-01-01"', '"2026-02-01"', '"2026-02-01T01:00:00+01:00"', '"2026-02-01T00:00:00.5Z"', '"2027-01-01"'],
                 "prices": ['{"amount":1,"currency":"EUR"}'], "groups": ["[]", '["a"]', '["b"]', '["a","b"]', '["c","a"]', '[""]']}
        if self.chance(0.02):
            return self.scalar(name)
        return "[" + ",".join(self.choice(pools[name]) for _ in range(self.random.randint(0, 4))) + "]"

    def part(self):
        good = {"name": '"a"', "size": "1", "code": '"ab"', "own": '"x"'}
        wrong = {"name": '""', "size": "0", "code": '"abc"', "own": '""'}
        return "{" + ",".join(f'"{name}":{(good if self.chance(0.6) else wrong)[name]}' for name in good if self.chance(0.7)) + "}"

    def grouped(self):
        values = {"title": lambda: self.choice(['""', '"abc"', '"abcd"']), "count": lambda: self.choice(["-1", "0", "1", "4", "5"]), "tags": lambda: self.choice(["[]", '["a"]', '["","abc"]', '["a","","ab"]']),
                  "days": lambda: self.choice(["[]", '["2026-02-01"]', '["2025-01-01","2026-02-01","2025-01-01"]']), "parts": lambda: "[" + ",".join(self.part() for _ in range(self.random.randint(0, 3))) + "]",
                  "main": lambda: self.part() if self.chance(0.8) else "null", "spare": lambda: self.part() if self.chance(0.8) else "null", "own": lambda: self.choice(['""', '"a"', "null"])}
        return "{" + ",".join(f'"{name}":{value()}' for name, value in values.items() if self.chance(0.7)) + "}"

    def extended(self):
        """A request for the comparisons, the lists, the groups, or the optional parameters."""
        kind = self.random.random()
        if kind < 0.3:
            numbers = {"three": ["3", "4", "3.0"], "notFive": ["5", "-1", "0", "6"], "fourth": ["4", "-4", "-7", "0", "8", "-9223372036854775808"], "step": ["1", "0", "-7", "9223372036854775807", "1234567890123"],
                       "tenth": ["0.1", "0.3", "0.5", "0.35", "1.1", "1e15", "1e-9", "123456.7", "0.30000000000000004", "-2.3", "0.1000000000001", "0.10000000000001"], "third": ["6", "-6", "-3.0", "1.5", "1e22", "-9.000000000001", "3e300"], "accepted": ["true", "false"], "refused": ["true", "false"]}
            number = lambda name: self.choice(numbers[name]) if self.chance(0.8) else str(self.random.randint(-100, 100) / self.choice([1, 2, 4, 10]))
            names = self.random.sample(BOUNDS, self.random.randint(1, 6))
            pairs = [f'"{name}":' + (number(name) if name in numbers else self.written(self.bound(name))) for name in names]
            return "POST", "/check/bounds", BODY, "{" + ",".join(pairs) + "}"
        if kind < 0.38:
            names = self.random.sample(BOUNDS, self.random.randint(1, 6))
            return "GET", "/check/bounds?" + "&".join(name + "=" + quote(self.bound(name)) for name in names), JSON, ""
        if kind < 0.55:
            return "POST", "/check/lists", BODY, "{" + ",".join(f'"{name}":{self.list_value(name)}' for name in LISTS if self.chance(0.4)) + "}"
        if kind < 0.75:
            return "POST", "/check/groups" + self.choice(["", "/create", "/update", "/all", "/own"]), BODY, self.grouped()
        if kind < 0.9:
            route = self.choice(["posts", "archive", "files", "important", "middle", "free"])
            parts = ["/", "/", "/", "1", "2026", "a", "x", "live", ".", ".xml", "b", "0", "%2F", "%C3%A9", "-"]
            end = "".join(self.choice(parts) for _ in range(self.random.randint(0, 7)))
            return self.choice(["GET", "GET", "GET", "HEAD", "PUT", "POST"]), f"/check/{route}{end}", JSON, ""
        names = {"posts": ["page"], "archive": ["year", "month", "status"], "file": ["name", "format"], "important": ["page"], "middle": ["first", "second"], "free": ["text"], "post": ["slug"]}
        route = self.choice(list(names))
        names = [name for name in [*names[route], "q", "r s"] if self.chance(0.6)]
        values = [self.choice(["", "1", "2026", "a", "b", "json", "none", "live", "xml", "é", "a/b", "a.b", ".", "..", "/", "%2F", "%2e", "a b", "?", "&=", "/..", "01"]) for _ in names]
        return "POST", "/check/urls", BODY, json.dumps({"route": route, "names": names, "values": values})

    # The JSON bodies.

    def written(self, text):
        """A JSON text with some useless escape sequences."""
        output = json.dumps(text, ensure_ascii=self.chance(0.3))
        return output.replace("/", "\\/") if self.chance(0.2) else output

    def scalar(self, name):
        kind = self.random.random()
        if kind < 0.1:
            return "null"
        if kind < 0.18:
            return self.choice(["true", "false"])
        if kind < 0.5:
            return self.choice(NUMBERS)
        return self.written(self.text(name))

    def value(self, name):
        good = {"code": '"abc"', "name": '"ab"', "ratio": "0.5", "active": "true", "title": '"t"', "rank": "3", "short": '"a@b.c"', "one": '"a"', "level": "1", "email": '"a@b.c"', "note": '"n"', "sku": '"s"',
                "quantity": "1", "amount": "3", "currency": '"EUR"', "id": '"0189d6f0-1b2c-7abc-8def-0123456789ab"', "at": '"2026-01-02T03:04:05+02:00"', "status": '"live"', "other": "0", "count": "5", "offset": "1"}
        if name == "lines":
            return self.items(lambda: self.object(["sku", "quantity"]) if self.chance(0.9) else self.scalar(name), name)
        if name == "price" and self.chance(0.7):
            return self.object(["amount", "currency"])
        if name in ("tags", "pair", "states", "days", "links"):
            return self.items(lambda: self.scalar(name) if self.chance(0.5) or name not in ("tags", "pair") else {"tags": '"a"', "pair": "1"}[name], name)
        if name in good and self.chance(0.65):
            return good[name]
        if self.chance(0.04):
            return self.choice(["[]", "[1]", "[[]]", "{}", '{"a":1}'])
        return self.scalar(name)

    def items(self, item, name):
        if self.chance(0.1):
            return self.scalar(name)
        return "[" + ",".join(item() for _ in range(self.random.randint(0, 3))) + "]"

    def object(self, names):
        names = [name for name in names if self.chance(0.92)]
        if names and self.chance(0.1):
            names.append(self.choice(names))
        if self.chance(0.1):
            names.append(self.choice(["", "x", "EMAIL", "a\0", "é"]))
        if self.chance(0.3):
            self.random.shuffle(names)
        space = lambda: self.choice(["", "", "", " ", "\n\t\r"])
        pairs = [space() + self.written(name) + space() + ":" + space() + self.value(name) + space() for name in names]
        return "{" + ",".join(pairs) + "}"

    def broken(self, body):
        for _ in range(self.random.randint(1, 2)):
            at = self.random.randrange(len(body) + 1)
            part = self.choice(["", '"', ",", ":", "{", "}", "[", "]", "\\", "\0", "0", "-", ".", "e", " ", "\ufeff", "\\u", "\\ud800", "\\udc00", "\\ud83d\\ude00", "//", "TRUE", "1"])
            body = body[:at] + part + body[at + self.random.randint(0, 1):]
        return body

    # The requests.

    def fields(self, names):
        pairs = []
        for name in names:
            if not self.chance(0.9):
                continue
            good = {"code": "abc", "name": "ab", "ratio": "0.5", "active": "1", "tags": "a", "level": "1", "id": UUIDS[0], "at": "2026-01-02", "status": "live", "end": "", "parent": "", "count": "2"}
            value = good.get(name, "") if self.chance(0.6) else self.text(name)
            if name in ("tags", "pair", "states", "days", "links"):
                name += self.choice(["[]", "[]", "[]", "[0]", ""])
            elif name == "price":
                name += self.choice(["[amount]", "[currency]", ""])
            pairs.append(quote(name, safe="[]") + "=" + self.choice([quote, quote_plus])(value))
        self.random.shuffle(pairs)
        return "&".join(pairs)

    def request(self):
        if self.chance(0.4):
            return self.extended()
        sample = ["code", "name", "ratio", "active", "tags", "title", "rank", "short", "price", "pair", "one", "level"]
        event = ["id", "at", "status", "end", "parent", "level", "states", "days", "links", "other"]
        rules = ["set", "word", "wide", "clean", "url", "link", "uuid", "random", "dated", "loose", "count", "ratio", "offset"]
        path, names = self.choice([("/check", sample), ("/check/event", event), ("/check/event", event), ("/check/rules", rules), ("/check/rules", rules), ("/api/orders", ["email", "lines", "note"])])
        kind = self.random.random()
        if kind < 0.55:
            body = self.object(names)
            return "POST", path, {**BODY, **(TOKEN if self.chance(0.95) else {})}, body if names is event or self.chance(0.8) else self.broken(body)
        if kind < 0.62 and path != "/api/orders":
            return "POST", path, FORM, self.fields(names)
        if kind < 0.8:
            path, names = self.choice([("/check/query", sample), ("/check/event", event), ("/check/rules", rules)])
            return "GET", path + "?" + self.fields(names), JSON, ""
        if kind < 0.86:
            names = self.random.sample(["page", "limit", "sort"], self.random.randint(0, 3))
            query = "&".join(name + "=" + quote(self.choice(TEXTS + ["name", "price", "5", "99", "101"])) for name in names)
            return "GET", "/api/products?" + query, {**TOKEN, **JSON}, ""
        if kind < 0.94:
            zeros = "0" * self.choice([0, 0, 1, 18, 19, 20, 30])
            number = self.choice(["", "-", "+", " "]) + zeros + self.choice(["", "7", "42", "9223372036854775807", "9223372036854775808", "1.5", "1e2", "x", ".5", "7 ", "é"])
            path = "/check/items/" + quote(number)
            if self.chance(0.4):
                parts = [self.uuid(), self.text("status"), self.text("level")]
                path = "/check/ids/" + "/".join(quote(part, safe="") for part in parts)
            return self.choice(["GET", "PUT", "PATCH", "DELETE"]), path, JSON, ""
        parts = ["a", ".", "/", ".txt", "%2F", "%C3%A9", "%20", "%25", "+", "&", "=", ";", "~", "end", ".csv", "%3F", "-", "%5C", "%0A"]
        end = "".join(self.choice(parts) for _ in range(self.random.randint(0, 6)))
        return self.choice(["GET", "GET", "HEAD", "POST"]), "/check/" + self.choice(["words/", "paths/", "slash", "query/", "words"]) + end, self.choice([JSON, {}]), ""


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("source", type=Path)
    parser.add_argument("vendor", type=Path)
    parser.add_argument("--requests", type=int, default=10000)
    parser.add_argument("--seed", type=int, default=1)
    options = parser.parse_args()
    requests = Requests(options.seed)
    cases = {}
    for index in range(options.requests):
        method, uri, headers, body = requests.request()
        cases[f"{index:06} {method} {uri[:60]}"] = {"method": method, "uri": uri, "headers": headers, "body": body}
    with tempfile.TemporaryDirectory() as directory:
        files = [str(Path(directory) / name) for name in ("cases.json", "responses.json")]
        Path(files[0]).write_text(json.dumps(cases))
        environment = {**os.environ, "CACHE": str(Path(directory) / "cache")}
        record = ["php", "-d", "memory_limit=-1", "-d", "display_errors=0", "-d", "error_reporting=24575", str(HERE / "record.php"), str(options.source.resolve()), str(options.vendor.resolve()), *files]
        subprocess.run(record, env=environment, check=True)
        statuses = [answer["status"] for answer in json.loads(Path(files[1]).read_text()).values()]
        print(f"seed {options.seed}:", ", ".join(f"{statuses.count(status)} x {status}" for status in sorted(set(statuses))), flush=True)
        environment = {**os.environ, "CASES": files[0], "RESPONSES": files[1]}
        test = ["cargo", "test", "--quiet", "--test", "symfony", "--", "--ignored", "random_answers"]
        return subprocess.run(test, cwd=HERE.parent.parent, env=environment).returncode


if __name__ == "__main__":
    sys.exit(main())
