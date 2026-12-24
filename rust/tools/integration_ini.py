"""Give PHPUnit and its child processes the same working PHP configuration."""

import json
from pathlib import Path
import re
import subprocess


REQUIRED = set("""ctype curl dom fileinfo igbinary intl mbstring memcached mongodb
                  pcntl pdo_sqlite redis session simplexml sockets xml xmlwriter""".split())
PROBE = r"""
    echo json_encode([
        php_ini_loaded_file(), php_ini_scanned_files(), ini_get('extension_dir'),
        get_loaded_extensions(), get_loaded_extensions(true),
    ], JSON_THROW_ON_ERROR);
"""
MISSING = re.compile(r"(?:Failed loading Zend extension|Unable to load dynamic library) '([\w.-]+\.so)'")
DIRECTIVE = re.compile(r"""^\s*(?:zend_)?extension\s*=\s*['"]?([\w.-]+\.so)['"]?\s*(?:;.*)?$""", re.I)


def probe(php, env):
    proc = subprocess.run([php, "-d", "display_errors=stderr", "-r", PROBE], env=env,
                          capture_output=True, text=True, check=True)
    return json.loads(proc.stdout), proc.stderr


def integration_env(php, directory, source):
    env = source.copy()
    (main, scanned, modules, loaded, zend), diagnostics = probe(php, env)
    missing = REQUIRED.difference(name.lower() for name in loaded)
    if missing:
        raise RuntimeError(f"Missing integration extensions: {sorted(missing)}")
    if not diagnostics:
        return env

    # A runner can retain .ini files for optional modules after removing
    # their libraries. Only remove directives PHP failed to load and whose
    # shared object is actually absent. Keep settings and scan order.
    absent = {name for name in MISSING.findall(diagnostics) if not (Path(modules) / name).exists()}
    if not absent:
        raise RuntimeError(diagnostics)
    scan = directory / "conf.d"
    scan.mkdir(parents=True)
    files = [Path(p.strip()) for p in (scanned or "").split(",\n") if p.strip()]
    for index, src in enumerate(([Path(main)] if main else []) + files):
        dst = directory / "php.ini" if main and index == 0 else scan / f"{index:05}.ini"
        lines = src.read_bytes().splitlines(keepends=True)
        dst.write_bytes(b"".join(line for line in lines
                                 if not ((match := DIRECTIVE.match(line.decode("latin1")))
                                         and match[1] in absent)))
    if main:
        env["PHPRC"] = str(directory / "php.ini")
    env["PHP_INI_SCAN_DIR"] = str(scan)
    after, warnings = probe(php, env)
    if warnings or after[3:] != [loaded, zend]:
        raise RuntimeError("PHP startup diagnostics or changed extensions after isolating INI files. " + warnings)
    print("Omitted unavailable PHP modules from temporary INI files: " + ", ".join(sorted(absent)), flush=True)
    return env
