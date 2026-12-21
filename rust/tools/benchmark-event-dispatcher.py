#!/usr/bin/env python3
"""Compare warm EventDispatcher or Routing operations against the pinned PHP sources."""

import argparse
import json
import math
from pathlib import Path
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
EVENT_CASES = ["empty", "missing", "absent", "argument", "present"] + [
    f"{operation} {width}" for width in (1, 4, 16)
    for operation in ("dispatch", "stoppable", "stopped", "has", "get", "priority")
]
ROUTING_CASES = [f"{operation} {size}" for size in (1, 2, 8, 32, 256, 1024)
                 for operation in ("all", "iterate", "replace")]

RELATIVE_CASES = [
    "sibling", "parent", "directory", "root", "different", "unrooted", "empty",
    "double slash", "first colon", "other colon", "space", "backslash", "binary",
    "partial", "deep common", "deep parent", "generate item", "generate cart",
]


PATTERN_CASES = [
    f"{operation} {name}"
    for name in ("root", "absolute", "relative", "slashes", "empty", "spaces", "binary", "wide", "inline")
    for operation in ("path", "new")
] + [f"host {name}" for name in ("absent", "empty", "name", "variable", "inline")]


REQUIREMENT_CASES = [
    f"{operation} {name}"
    for name in ("plain", "caret", "dollar", "both", "absolute", "mixed", "inner", "binary", "wide")
    for operation in ("require", "add")
]


RULE_CASES = [
    f"{operation} {name}"
    for name in ("empty", "single", "upper", "list", "lower", "mixed", "keys", "binary", "wide", "eight", "many")
    for operation in ("methods", "schemes")
]


ALIAS_CASES = [
    f"{operation} chain {size}"
    for size in (0, 1, 2, 4, 8, 32, 128, 512)
    for operation in ("route", "absent")
] + [f"cycle {size}" for size in (2, 4, 8, 32, 128, 512)] + [
    f"compile aliases {size}" for size in (2, 8, 32, 128)
]


DEFAULT_CASES = [
    f"capture {name}" for name in (
        "empty", "numbers", "null", "new", "replace", "binary", "host", "path", "both", "wide", "collisions"
    )
] + [f"match {name}" for name in ("page", "item", "news")]


SLASH_CASES = [
    f"{operation} {name}"
    for name in ("root", "file", "directory", "item", "end", "extension", "prefix", "many", "wide")
    for operation in ("slash", "trace")
]


VALUE_CASES = [
    f"{operation} {name}"
    for name in ("empty", "single", "named", "mixed", "packed", "wide")
    for operation in ("set defaults", "add defaults", "set options", "add options", "construct")
]


LONG_RULE_CASES = [
    f"{operation} bytes {length}"
    for length in (33, 63, 64, 200, 255, 256, 257, 1024, 4096, 65536)
    for operation in ("methods", "schemes")
]


REQUIREMENT_MAP_CASES = [
    f"{operation} requirements {name}"
    for name in ("empty", "single", "anchor", "absolute", "packed", "mixed", "plain", "wide")
    for operation in ("set", "add", "new")
]


SINGLE_VALUE_CASES = [
    f"replace {field} {name}"
    for name in ("integer", "string", "flag", "mixed", "list")
    for field in ("default", "option")
]


IMPORT_CASES = [
    f"import {case} {size}"
    for size in (1, 4, 16, 64, 256, 1024)
    for case in ("single", "disjoint", "overlap", "resource", "alias", "priority")
]


ALIAS_IMPORT_CASES = [
    f"import aliases {case} {size}"
    for size in (1, 4, 16, 64, 256, 1024)
    for case in ("single", "disjoint", "overlap", "hide", "restore")
]


PREFIX_CASES = [
    f"prefix {case} {size}"
    for size in (1, 8, 64, 256, 1024)
    for case in ("match", "trace")
]


EXPRESSION_CASES = [
    f"expression {case} {size}"
    for size in (1, 8, 32, 64, "wide")
    for case in ("match", "trace")
]


METHOD_CASES = [
    f"method {case} {method} {size}"
    for method in ("GET", "HEAD", "PATCH", "PROPFIND")
    for size in (0, 1, 8, 32)
    for case in ("match", "trace")
]


SCHEME_CASES = [
    f"scheme check {name}"
    for name in ("hit", "case", "http", "empty", "late", "custom", "wide")
] + [
    f"scheme {case} {scheme} {size}"
    for scheme in ("http", "https", "wss")
    for size in (0, 1, 8, 32)
    for case in ("match", "trace")
]


HOST_CASES = [
    f"host {case} {host} {kind} {size}"
    for host in ("plain", "host", "vars", "mixed")
    for size in ((0,) if host == "plain" else (0, 8, 32))
    for kind in ("static", "dynamic")
    for case in ("match", "compiled", "trace")
]


COMPILED_METHOD_CASES = [
    f"compiled method {kind} {method} {size}"
    for kind in ("static", "dynamic")
    for method in ("GET", "HEAD", "POST", "PROPFIND")
    for size in (0, 1, 8, 32)
]


COMPILED_SCHEME_CASES = [
    f"compiled scheme {kind} {scheme} {size}"
    for kind in ("static", "dynamic")
    for scheme in ("http", "https", "custom")
    for size in (0, 1, 8, 32)
]


ENCODING_CASES = [
    f"encoding {kind} {case} {part}"
    for kind in ("regular", "compiled")
    for case in ("plain", "reserved", "mixed", "unicode", "binary", "long")
    for part in ("query", "fragment", "both")
]


HOST_CAPTURE_CASES = [
    f"host capture {kind} {shape}"
    for kind in ("first", "middle", "pair", "triple")
    for shape in ("append", "replace", "mixed")
]


ATTRIBUTE_CASES = [
    f"attributes {operation} {kind} {shape}"
    for kind in ("static", "single", "pair", "many")
    for shape in ("plain", "canonical", "mapping", "replace")
    for operation in ("match", "trace")
]


CACHED_HOST_CASES = [
    f"cached host {kind} {width}"
    for kind in ("first", "after", "fallback")
    for width in (1, 4, 16, 32)
]


GENERATED_PATH_CASES = [
    f"generated path {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("static", "plain", "literal", "reserved", "escaped", "bytes", "hidden", "dots", "mixed", "long")
]


LOCALIZED_CASES = [
    f"localized {kind} {case} {width}"
    for width in (1, 16, 512)
    for kind in ("regular", "compiled")
    for case in ("base", "exact", "regional", "parent", "multi", "missing", "fallback", "other", "alias", "alias parent")
]


GENERATION_PARAMETER_CASES = [
    f"parameters {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("fixed", "fixed query", "one", "context", "override", "two", "reverse", "default",
                 "partial", "host", "locale", "four", "eight", "nine", "extra", "query")
]


QUERY_DEFAULT_CASES = [
    f"query defaults {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("one", "many", "disjoint", "same", "loose", "changed", "mixed", "explicit",
                 "fragment", "numeric", "nested", "empty")
]


OPTIONAL_PATH_CASES = [
    f"optional path {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("prefix", "required", "empty", "mixed", "changed", "extra keys", "encoded", "several",
                 "index", "one", "root", "two", "four", "six", "important", "custom", "context",
                 "equal", "string", "provided", "partial", "inner", "query", "extra")
]


EMITTED_PATH_CASES = [
    f"emitted path {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("slug", "number", "string", "lookaround", "letters", "utf8", "spaces", "slash",
                 "escaped", "dot", "several", "suffix", "optional", "host")
]


CAPTURE_GROUP_CASES = [
    f"capture groups {kind} {case}"
    for kind in ("path", "host")
    for case in ("number", "letters", "escaped", "plain", "nested", "named", "angle", "quote",
                 "lookaround", "atomic", "utf8", "many")
]


DEFAULT_PATTERN_CASES = [
    f"default pattern {kind} {case}"
    for kind in ("path", "host")
    for case in ("last", "literal", "slash", "dot", "dash", "tilde", "optional", "adjacent",
                 "important", "following", "several", "unicode", "multiple", "long")
]


COMPILED_PATTERN_CASES = [
    f"compiled pattern {case}"
    for case in ("literal", "symbols", "long", "bytes", "required", "optional", "important", "trailing",
                 "nested", "leading", "format", "alternate", "unicode", "host", "domain", "both")
]


STATIC_PREFIX_CASES = [
    f"static prefix {case}"
    for case in ("literal", "variable", "optional", "important", "slash", "dot", "default", "dash",
                 "space", "adjacent", "followed", "lang", "multi", "unicode", "binary", "long")
]


COMMON_PREFIX_CASES = [
    f"common prefix {case}"
    for case in ("one", "siblings", "unrelated", "long", "nested", "escape", "incomplete", "utf8",
                 "bytes", "group", "optional", "fixed", "variable", "order", "wide", "deep")
]


PREFIX_ORDER_CASES = [
    f"prefix order {case}"
    for case in ("short", "eight", "wide", "alphabet", "first", "middle", "last", "parent",
                 "dynamic", "barrier", "group", "class", "bytes", "utf8", "escape", "nested")
]


CACHE_EXPORT_CASES = [
    f"cache export {case}"
    for case in ("path", "name", "regex", "multibyte", "binary", "integer", "flag", "long",
                 "ids", "sequential", "sparse", "defaults", "entry", "matcher", "generator", "aliases")
]


HOST_TREE_CASES = [
    f"host tree {case}"
    for case in ("pair", "small", "static", "large", "shared", "binary", "utf8", "defaults",
                 "methods", "priorities", "requirements", "optional", "dynamic", "localized", "mixed", "dump")
]


STATIC_CONFLICT_CASES = [
    f"static conflict {case}"
    for case in ("first batch", "short", "many", "large", "few static", "many static", "long", "unicode",
                 "binary", "slash", "late", "middle", "methods", "host", "reject", "priority")
]


MATCH_ENTRY_CASES = [
    f"matcher entry {case}"
    for case in ("empty", "fixed", "dynamic", "host", "get", "post", "methods", "scheme", "both",
                 "duplicates", "numeric", "binary", "canonical", "localized", "defaults", "nested")
]


CACHE_STRING_CASES = [
    f"cache string {case}"
    for case in ("boundary", "local", "spill", "page", "controller", "joined", "early", "late",
                 "binary", "multibyte", "line", "path", "regex", "defaults", "localized", "large")
]


TEXT_QUOTE_CASES = [
    f"text quote {case}"
    for case in ("boundary", "short", "plain", "path", "dots", "dash", "mixed", "nul",
                 "binary", "slashes", "linked", "unicode", "pattern", "punctuation", "end", "large")
]


AUTHORITY_CASES = [
    f"authority {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("http", "https", "port", "secure", "ipv6", "network", "network port", "custom",
                 "no scheme", "no host", "required", "blog", "tenant", "query", "fragment", "plain")
]


OPTIONAL_CONTEXT_CASES = [
    f"optional context {kind} {case}"
    for kind in ("regular", "compiled")
    for case in ("root", "default", "identical", "null", "changed", "overridden", "cast", "explicit",
                 "important", "important override", "unicode", "query")
]


MATCH_REQUIREMENTS_CASES = [
    f"match requirements {kind} {case}"
    for case in ("root", "fixed", "variable", "head", "explicit head", "custom", "host", "tenant", "slash",
                 "one rejection", "several rejections", "host rejections")
    for kind in ("regular", "trace")
]


def sample(args, mode, directory, script, cases):
    command = [args.php, "-n", "-d", "opcache.enable_cli=1", "-d", "opcache.file_update_protection=0"]
    if mode == "rust":
        command.extend(["-d", f"extension={args.extension}"])
    command.extend([f"rust/benchmarks/{script}", mode, str(directory), str(args.iterations)])
    result = subprocess.run(command, cwd=ROOT, check=True, capture_output=True, text=True, timeout=120)
    if result.stderr:
        raise RuntimeError(result.stderr)
    pairs = json.loads(result.stdout, object_pairs_hook=list)
    if [name for name, _ in pairs] != cases:
        raise ValueError(f"Unexpected {mode} benchmark cases")
    for name, ns in pairs:
        if type(ns) not in (int, float) or not math.isfinite(ns) or ns <= 0:
            raise ValueError(f"Invalid timing for {mode} case {name}")
    return dict(pairs)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    library = "libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so"
    parser.add_argument("--extension", type=Path, default=ROOT / "rust/target/release" / library)
    parser.add_argument("--rounds", type=int, default=7)
    parser.add_argument("--iterations", type=int, default=10000)
    parser.add_argument("--json", type=Path, help="Record the raw samples.")
    parser.add_argument("--summary", type=Path, help="Append a Markdown report.")
    parser.add_argument("--report-only", action="store_true", help="Report regressions without failing.")
    parser.add_argument("--routing", action="store_true", help="Compare prioritized collections, relative URLs and route patterns.")
    args = parser.parse_args()
    if args.routing:
        name = "Routing"
        scripts = [("route-collection.php", ROUTING_CASES), ("route-relative.php", RELATIVE_CASES),
                   ("route-pattern.php", PATTERN_CASES), ("route-requirement.php", REQUIREMENT_CASES),
                   ("route-rules.php", RULE_CASES), ("route-alias.php", ALIAS_CASES),
                   ("route-defaults.php", DEFAULT_CASES), ("route-slash.php", SLASH_CASES),
                   ("route-values.php", VALUE_CASES), ("route-long-rule.php", LONG_RULE_CASES),
                   ("route-requirement-map.php", REQUIREMENT_MAP_CASES),
                   ("route-single-value.php", SINGLE_VALUE_CASES),
                   ("route-import.php", IMPORT_CASES),
                   ("route-alias-import.php", ALIAS_IMPORT_CASES),
                   ("route-prefix.php", PREFIX_CASES),
                   ("route-expression.php", EXPRESSION_CASES),
                   ("route-method-match.php", METHOD_CASES),
                   ("route-scheme-match.php", SCHEME_CASES),
                   ("route-host-match.php", HOST_CASES),
                   ("route-compiled-method.php", COMPILED_METHOD_CASES),
                   ("route-compiled-scheme.php", COMPILED_SCHEME_CASES),
                   ("route-url-encoding.php", ENCODING_CASES),
                   ("route-host-capture.php", HOST_CAPTURE_CASES),
                   ("route-attributes.php", ATTRIBUTE_CASES),
                   ("route-cached-host.php", CACHED_HOST_CASES),
                   ("route-generated-path.php", GENERATED_PATH_CASES),
                   ("route-localized-generation.php", LOCALIZED_CASES),
                   ("route-generation-parameters.php", GENERATION_PARAMETER_CASES),
                   ("route-query-defaults.php", QUERY_DEFAULT_CASES),
                   ("route-optional-path.php", OPTIONAL_PATH_CASES),
                   ("route-emitted-path.php", EMITTED_PATH_CASES),
                   ("route-capture-groups.php", CAPTURE_GROUP_CASES),
                   ("route-default-pattern.php", DEFAULT_PATTERN_CASES),
                   ("route-compiled-pattern.php", COMPILED_PATTERN_CASES),
                   ("route-static-prefix.php", STATIC_PREFIX_CASES),
                   ("route-common-prefix.php", COMMON_PREFIX_CASES),
                   ("route-prefix-order.php", PREFIX_ORDER_CASES),
                   ("route-cache-export.php", CACHE_EXPORT_CASES),
                   ("route-host-tree.php", HOST_TREE_CASES),
                   ("route-static-conflict.php", STATIC_CONFLICT_CASES),
                   ("route-match-entry.php", MATCH_ENTRY_CASES),
                   ("route-cache-string.php", CACHE_STRING_CASES),
                   ("route-text-quote.php", TEXT_QUOTE_CASES),
                   ("route-authority.php", AUTHORITY_CASES),
                   ("route-optional-context.php", OPTIONAL_CONTEXT_CASES),
                   ("route-match-requirements.php", MATCH_REQUIREMENTS_CASES)]
        files = ("Route.php", "RouteCollection.php", "RequestContext.php", "RequestContextAwareInterface.php",
                 "Matcher/TraceableUrlMatcher.php", "Matcher/CompiledUrlMatcher.php",
                 "Matcher/Dumper/CompiledUrlMatcherTrait.php", "Matcher/Dumper/CompiledUrlMatcherDumper.php",
                 "Matcher/Dumper/MatcherDumper.php", "Matcher/Dumper/MatcherDumperInterface.php",
                 "Matcher/Dumper/StaticPrefixCollection.php", "Matcher/RedirectableUrlMatcherInterface.php",
                 "Matcher/UrlMatcher.php", "Matcher/RequestMatcherInterface.php", "Matcher/UrlMatcherInterface.php",
                 "RouteCompiler.php", "Alias.php", "Exception/RouteCircularReferenceException.php",
                 "Exception/RuntimeException.php", "Exception/ExceptionInterface.php",
                 "Generator/Dumper/CompiledUrlGeneratorDumper.php", "Generator/Dumper/GeneratorDumper.php",
                 "Generator/Dumper/GeneratorDumperInterface.php",
                 "RouteCompilerInterface.php", "CompiledRoute.php", "Generator/UrlGenerator.php",
                 "Generator/CompiledUrlGenerator.php", "Generator/UrlGeneratorInterface.php",
                 "Generator/ConfigurableRequirementsInterface.php")
    else:
        name = "EventDispatcher"
        scripts = [("event-dispatcher.php", EVENT_CASES)]
        files = ("EventDispatcherInterface.php", "EventDispatcher.php", "GenericEvent.php")
    cases = [case for _, expected in scripts for case in expected]
    if len(cases) != len(set(cases)):
        raise ValueError("Duplicate benchmark cases")
    component = Path("src/Symfony/Component") / name
    args.extension = args.extension.resolve(strict=True)
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    samples = {"php": [], "rust": []}
    with tempfile.TemporaryDirectory(prefix="symfony-component-reference-") as tmp:
        reference = Path(tmp).resolve()
        for filename in files:
            source = subprocess.check_output(["git", "show", f"{commit}:{component}/{filename}"], cwd=ROOT)
            (reference / filename).parent.mkdir(parents=True, exist_ok=True)
            (reference / filename).write_bytes(source)
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                directory = reference if mode == "php" else ROOT / component
                row = {}
                for script, expected in scripts:
                    row.update(sample(args, mode, directory, script, expected))
                samples[mode].append(row)

    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "iterations": args.iterations,
                                        "samples": samples}, indent=2) + "\n")
    slower = []
    rows = []
    for case in cases:
        php, rust = [statistics.median(row[case] for row in samples[mode]) for mode in ("php", "rust")]
        if rust >= php:
            slower.append(case)
        rows.append(f"| {case} | {php:.1f} | {rust:.1f} | {rust/php:.2f} |")
    count = f"{args.iterations} operations"
    if args.routing:
        count = f"up to {args.iterations} operations scaled by collection size"
    report = "\n".join([
        f"## {name} performance", "",
        f"Lower native median in **{len(cases) - len(slower)} of {len(cases)}** cases.",
        f"PHP reference {commit}, {args.rounds} rounds of {count} per backend with OPcache.",
        "Shared runners are noisy. Check the raw samples before drawing conclusions.", "",
        "| Case | PHP (ns) | Rust (ns) | Rust / PHP |", "| --- | ---: | ---: | ---: |", *rows, "",
    ])
    print(report)
    if args.summary:
        with args.summary.open("a", encoding="utf-8") as out:
            print(report, file=out)
    if slower:
        print("Cases without a measured gain: " + ", ".join(slower))
        if not args.report_only:
            return 1
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except subprocess.CalledProcessError as error:
        sys.exit(f"Benchmark command failed: {error.stdout or ''}{error.stderr or ''}")
