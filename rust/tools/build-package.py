#!/usr/bin/env python3
"""Build archives of the extension and of the application server.

The extension archive follows the names that PIE expects for binaries:
https://github.com/php/pie/blob/HEAD/docs/extension-maintainers.md
"""

import argparse
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[2]
RUST = ROOT / "rust"
SYSTEM_LIBRARIES = {
    "darwin": re.compile(r"^(/usr/lib/|/System/Library/)"),
    # The names of glibc and of the GCC runtime.
    "linux": re.compile(r"^(linux-vdso|ld-linux|ld-musl|lib(c|m|dl|rt|pthread|gcc_s)\.|libc\.musl)"),
}
# Short runs of the public calls: which code runs matters more than how often.
TRAINING = [
    *(("api-calls.php", group) for group in ("serializer", "validator", "yaml", "property", "json-path", "json-streamer", "mime", "error", "object-mapper", "uid")),
    *(("component-calls.php", group) for group in ("dispatcher", "container", "foundation")),
    ("json-controller.php",),
]
NOTICE = re.compile(r"^(licen[cs]e|copying|notice|unlicense)", re.IGNORECASE)


def run(*command, **options):
    return subprocess.run(command, check=True, text=True, capture_output=True, **options).stdout


def libc(system):
    if system == "darwin":
        return "bsdlibc"
    return "glibc" if platform.libc_ver()[0] == "glibc" else "musl"


def target(php, system, machine, library):
    """The part of an archive name that describes one PHP build."""
    arch = {"aarch64": "arm64", "AMD64": "x86_64"}.get(machine, machine)
    debug = "debug" if php["debug"] else "nodebug"
    threads = "zts" if php["zts"] else "nts"
    return f"php{php['version']}-{arch}-{system}-{library}-{debug}-{threads}"


def libraries(binary, system):
    """The shared libraries that a binary loads."""
    if system == "darwin":
        lines = run("otool", "-L", binary).splitlines()[1:]
        names = [line.split(" (")[0].strip() for line in lines]
        # The first entry of a library is its own name.
        return [name for name in names if name != "symfony_rust.so"]
    lines = run("readelf", "-d", binary).splitlines()
    return [line.split("[")[1].rstrip("]") for line in lines if "(NEEDED)" in line]


def foreign(names, system):
    return [name for name in names if not SYSTEM_LIBRARIES[system].match(name)]


def notices(manifest):
    """The licenses of the crates that the binary contains."""
    tree = run("cargo", "tree", "--locked", "--manifest-path", manifest, "--edges", "normal",
               "--prefix", "none", "--format", "{p}")
    used = {tuple(line.split()[:2]) for line in tree.splitlines() if line.strip()}
    metadata = json.loads(run("cargo", "metadata", "--locked", "--format-version", "1",
                              "--manifest-path", manifest))
    parts = []
    for package in sorted(metadata["packages"], key=lambda item: (item["name"], item["version"])):
        if package["source"] is None or (package["name"], f"v{package['version']}") not in used:
            continue
        folder = Path(package["manifest_path"]).parent
        texts = [path.read_text(errors="replace").strip()
                 for path in sorted(folder.iterdir()) if path.is_file() and NOTICE.match(path.name)]
        header = f"{package['name']} {package['version']} ({package['license']})"
        parts.append("\n\n".join([header, *(texts or [package["repository"] or ""])]))
    return ("\n\n" + "-" * 72 + "\n\n").join(parts) + "\n"


def archive(path, files):
    """Write the same bytes for the same content, whatever the date."""
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as output:
        for name, (content, mode) in sorted(files.items()):
            entry = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
            entry.compress_type = zipfile.ZIP_DEFLATED
            entry.external_attr = (0o100000 | mode) << 16
            output.writestr(entry, content)


def inspect_php(php):
    code = ('echo json_encode(["version" => PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION,'
            ' "zts" => (bool) PHP_ZTS, "debug" => (bool) PHP_DEBUG]);')
    return json.loads(run(php, "-n", "-r", code))


def check(php, extension, server):
    """Unpack both archives and use them as an installation would."""
    with tempfile.TemporaryDirectory() as folder:
        for path in (extension, server):
            with zipfile.ZipFile(path) as content:
                content.extractall(folder)
        module = Path(folder, "symfony_rust.so")
        loaded = run(php, "-n", "-d", f"extension={module}", "-r",
                     'echo extension_loaded("symfony_rust") && defined("SYMFONY_RUST_ABI_1") ? "yes" : "no";')
        if loaded != "yes":
            raise SystemExit(f"PHP does not load the extension: {loaded}")
        program = Path(folder, "symfony-server")
        program.chmod(0o755)
        if not run(program, "--help").startswith("Usage: symfony-server"):
            raise SystemExit("The server does not start.")


def profdata():
    """The tool that belongs to this version of Rust."""
    host = next(line.split()[1] for line in run("rustc", "-vV").splitlines() if line.startswith("host:"))
    tool = Path(run("rustc", "--print", "sysroot").strip(), "lib/rustlib", host, "bin/llvm-profdata")
    found = str(tool) if tool.is_file() else shutil.which("llvm-profdata")
    if found is None:
        raise SystemExit("llvm-profdata was not found: rustup component add llvm-tools")
    return found


def train(php, extension, folder):
    """Run the benchmarks with an instrumented extension and merge its counters."""
    components = RUST.parent / "src/Symfony/Component"
    environment = {**os.environ, "LLVM_PROFILE_FILE": str(folder / "%m-%p.profraw")}
    for script, *group in TRAINING:
        subprocess.run([php, "-d", "opcache.enable=1", "-d", "opcache.enable_cli=1",
                        "-d", "opcache.file_update_protection=0", "-d", f"extension={extension}",
                        RUST / "benchmarks" / script, "rust", components, *group, "200"],
                       check=True, cwd=ROOT, env=environment, stdout=subprocess.DEVNULL)
    counters = list(folder.glob("*.profraw"))
    if not counters:
        raise SystemExit("The instrumented extension did not write its counters.")
    profile = folder / "merged.profdata"
    subprocess.run([profdata(), "merge", "-o", profile, *counters], check=True)
    return profile


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--php-config", default="php-config")
    parser.add_argument("--output", type=Path, default=ROOT / "build/packages")
    parser.add_argument("--profile-guided", action="store_true",
                        help="Compile the extension a second time from the profile of a short benchmark. "
                             "Needs llvm-tools and the packages of rust/test-runtime.")
    arguments = parser.parse_args()
    system = platform.system().lower()
    if system not in SYSTEM_LIBRARIES:
        raise SystemExit("Only Linux and macOS are supported.")
    # ext-php-rs needs complete paths.
    for option in ("php", "php_config"):
        found = shutil.which(getattr(arguments, option))
        if found is None:
            raise SystemExit(f"{getattr(arguments, option)} was not found.")
        setattr(arguments, option, os.path.abspath(found))
    php = inspect_php(arguments.php)
    if run(arguments.php_config, "--version").rsplit(".", 1)[0] != php["version"]:
        raise SystemExit("--php and --php-config must belong to the same PHP version.")

    arguments.output.mkdir(parents=True, exist_ok=True)
    name = target(php, system, platform.machine(), libc(system))
    license_text = (ROOT / "LICENSE").read_bytes()
    # Panic messages contain source paths. Do not publish those of this computer.
    cargo = Path(os.environ.get("CARGO_HOME", Path.home() / ".cargo"))
    paths = {ROOT: "/symfony", cargo: "/cargo", Path.home(): "/home"}
    flags = [os.environ.get("RUSTFLAGS", "")]
    # The last matching prefix wins, so the most general one comes first.
    flags += [f"--remap-path-prefix={path}={name}" for path, name in sorted(
        paths.items(), key=lambda item: len(str(item[0])))]
    environment = {**os.environ, "PHP": arguments.php, "PHP_CONFIG": arguments.php_config,
                   "RUSTFLAGS": " ".join(flags).strip()}
    written = []
    for manifest, binary, entry, mode, prefix, suffix in (
        (RUST / "Cargo.toml", "libsymfony_rust", "symfony_rust.so", 0o644, "php_symfony_rust", f"_{name}"),
        (RUST / "server/Cargo.toml", "symfony-server", "symfony-server", 0o755, "symfony-server",
         f"_{name.split('-', 1)[1].rsplit('-', 2)[0]}"),
    ):
        command = ["cargo", "rustc", "--release", "--locked", "--manifest-path", manifest]
        if system == "darwin" and binary.startswith("lib"):
            # A macOS library records the place where it was built.
            command += ["--lib", "--", "-C", f"link-arg=-Wl,-install_name,{entry}"]
        metadata = json.loads(run("cargo", "metadata", "--locked", "--no-deps", "--format-version", "1",
                                  "--manifest-path", manifest))
        extension = binary.startswith("lib")
        if extension:
            binary += ".dylib" if system == "darwin" else ".so"
        built = Path(metadata["target_directory"], "release", binary)
        with tempfile.TemporaryDirectory() as folder:
            options = environment
            if extension and arguments.profile_guided:
                common = environment["RUSTFLAGS"]
                subprocess.run(command, check=True, env={
                    **environment, "RUSTFLAGS": f"{common} -Cprofile-generate={folder}"})
                profile = train(arguments.php, built, Path(folder))
                options = {**environment, "RUSTFLAGS": f"{common} -Cprofile-use={profile}"}
            subprocess.run(command, check=True, env=options)
        if unknown := foreign(libraries(built, system), system):
            raise SystemExit(f"{binary} needs libraries that other computers may not have: {unknown}")
        if str(Path.home()).encode() in built.read_bytes():
            raise SystemExit(f"{binary} contains the path of your home directory.")
        # PIE only names a debug build.
        suffix = suffix.replace("-nodebug", "")
        path = arguments.output / f"{prefix}-{metadata['packages'][0]['version']}{suffix}.zip"
        archive(path, {
            entry: (built.read_bytes(), mode),
            "LICENSE": (license_text, 0o644),
            "THIRD-PARTY.txt": (notices(manifest).encode(), 0o644),
        })
        written.append(path)
    check(arguments.php, *written)
    sums = "".join(f"{hashlib.sha256(path.read_bytes()).hexdigest()}  {path.name}\n" for path in written)
    (arguments.output / "SHA256SUMS").write_text(sums)
    print(sums, end="")


if __name__ == "__main__":
    main()
