"""Why PHP takes more processor time on this machine: its settings, its speed, its system calls."""

import argparse
import glob
import os
import stat
import subprocess
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path.cwd() / "benchmarks"))
import sqlite

symfony, server, extension = map(Path, sys.argv[1:4])
settings = [part for one in sqlite.PHP for part in ("-d", one)]
code = """
$s = opcache_get_status(false); echo PHP_VERSION, ' ', PHP_OS, ' opcache=', json_encode($s['opcache_enabled'] ?? null), ' jit=', json_encode($s['jit']['on'] ?? null),
' assertions=', ini_get('zend.assertions'), ' debug=', PHP_DEBUG, ' zts=', PHP_ZTS, "\\n", implode(' ', get_loaded_extensions()), "\\n", implode(' ', get_loaded_extensions(true)), "\\n";
function f($n) { return $n < 2 ? $n : f($n - 1) + f($n - 2); }
class A { private array $v = []; function add(string $k, int $i): static { $this->v[$k] = ($this->v[$k] ?? 0) + $i; return $this; } }
for ($r = 0; $r < 3; ++$r) {
    $t = hrtime(true); f(30); $a = hrtime(true); $o = new A(); for ($i = 0; $i < 2000000; ++$i) { $o->add('k'.($i & 1023), $i); } $b = hrtime(true);
    for ($i = 0; $i < 300000; ++$i) { preg_match('/^(?<a>[a-z]+)-(\\d+)$/', 'product-'.$i, $m); } $c = hrtime(true);
    printf("calls %.0f ms, objects and arrays %.0f ms, regex %.0f ms\\n", ($a - $t) / 1e6, ($b - $a) / 1e6, ($c - $b) / 1e6);
}"""
with tempfile.NamedTemporaryFile("w", suffix=".php") as file:
    file.write("<?php " + code)
    file.flush()
    subprocess.run(["php", *settings, file.name], check=True)

if sys.platform != "darwin":
    libraries, programs = sqlite.build()
    with tempfile.TemporaryDirectory(dir=sqlite.WORK) as directory:
        php = subprocess.check_output(["which", "php"], text=True).strip()
        wrapper = Path(directory) / "php-strace"
        wrapper.write_text(f'#!/bin/sh\n[ "$1" = -r ] && exec {php} "$@"\nexec strace -f -o {directory}/calls.$$ {php} "$@"\n')
        wrapper.chmod(wrapper.stat().st_mode | stat.S_IEXEC)
        options = argparse.Namespace(php=str(wrapper), symfony=symfony, server=server, extension=None)
        servers = {"symfony": sqlite.commands(options, libraries, programs, directory)["symfony"].replace("--workers 4", "--workers 1")}
        headers = {"Accept": "application/json", "Authorization": "Bearer jeton-essai"}
        with sqlite.run(servers) as connections:
            for _ in range(3000):
                sqlite.answer(connections["symfony"], ("GET", "/api/products/42", headers, None))
        import collections, re
        for path in glob.glob(f"{directory}/calls.*"):
            lines = Path(path).read_text().splitlines()
            print("lines", len(lines), *lines[-60:], sep="\n")
            last = [re.search(r"\b(\w+)\(", line) for line in lines[len(lines) // 2:]]
            print("CALLS of the last half", collections.Counter(one[1] for one in last if one).most_common(15))
