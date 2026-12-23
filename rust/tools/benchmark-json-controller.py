"""Measure service lookups, routed requests, kernel events, controllers and arguments against pinned PHP."""

import argparse
import importlib.util
import json
from pathlib import Path
import statistics
import subprocess
import sys
import tempfile


ROOT = Path(__file__).resolve().parents[2]
COMPONENTS = Path("src/Symfony/Component")
JSON_CASES = ["item", "list", "float", "invalid"]
KERNEL_CASES = ["plain", "early", "response", "nested", "exception", "observed", "controller", "all"]

ARGUMENT_CASES = [
    "missing", "skip variadic", "int", "padded", "negative", "string",
    "float", "float text", "union", "untyped", "nullable", "bool",
    "stringify", "object", "variadic", "keys", "empty", "request",
    "shadowed", "other class", "controller",
]

CONTROLLER_CASES = [
    "missing", "null", "closure", "flag false", "invokable", "pair",
    "function", "class", "method", "class pair", "allowed",
]

OPTIONAL_ARGUMENT_CASES = [
    "scalar", "null", "array", "object", "none",
    "untyped", "nullable", "variadic", "no session", "ready",
    "shadowed", "other class", "concrete", "concrete shadow",
]

METADATA_CASES = [
    "zero", "one", "three", "six", "variadic",
    "invokable", "method", "function", "named", "closure",
    "empty closure", "defaults", "attribute", "mixed",
]

NAMED_ARGUMENT_CASES = [
    "zero", "one", "three", "method", "inherited",
    "static", "invokable", "first class", "variadic", "empty tail",
    "references", "defaults", "supplied", "object default", "sparse",
    "keyed tail", "internal", "cached",
]

RESOLVER_CHAIN_CASES = [
    "zero", "one", "int", "three", "typed",
    "four", "nullable", "method", "invokable", "cache",
    "request", "default", "partial", "variadic", "with tail",
    "custom first", "custom next", "custom fallback", "named key",
]

EXCEPTION_STATUS_CASES = [
    "ok", "created", "empty", "multiple",
    "redirect", "not modified", "temporary", "permanent",
    "client", "server", "http", "http redirect",
    "replaced", "allowed", "json", "subrequest",
]

CONFIG_RESOURCE_CASES = [
    f"resources {case}"
    for case in ("empty", "file", "public", "private", "nested", "wide", "skip", "select", "fresh", "stale", "exists", "write")
]
CONFIG_VALUE_CASES = [
    f"values {case}"
    for case in ("empty", "single", "variable", "scalar", "boolean", "strings", "unknown", "dropped",
                 "mixed", "sparse", "public", "prototype list", "prototype map", "prototype keys",
                 "prototype append", "prototype defaults", "prototype named", "prototype finalize")
]
CONFIG_DEFAULT_CASES = [
    f"defaults {case}"
    for case in ("empty", "one", "absent", "all", "mixed", "null", "nested", "final empty", "final one",
                 "final absent", "final defaults", "final present", "final mixed", "final nested",
                 "final strings", "final numeric", "public")
]
CONFIG_ARRAY_CASES = [
    f"arrays {case}"
    for case in ("empty", "absent", "misses", "scalar", "list", "map", "wrap", "plural", "chain", "many",
                 "normalize", "merge empty", "merge single", "merge new", "merge existing", "merge auto",
                 "merge mixed", "merge public")
]
CONFIG_KEY_CASES = [
    f"config {case}"
    for case in ("empty", "single", "rename", "plain", "dashes", "mixed", "collisions", "packed",
                 "sparse", "negative", "binary", "long", "wrap", "partition", "xml", "normalize")
]
INSTANCE_STATEMENTS_CASES = [
    f"statement {kind}"
    for kind in (
        "plain", "inline", "nested", "scalars", "named", "strings", "empty factory",
        "static", "named factory", "wide", "prefix", "variable",
    )
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("construction", "relative")
    for layout in ("single", "split")
]
DUMPER_TEXT_CASES = [
    f"{scope} {kind}"
    for scope in ("text", "relative")
    for kind in (
        "short", "empty", "method", "class", "multiline", "path", "binary", "whole",
        "suffix", "embedded", "escaped", "mixed", "percent", "prefix", "long", "numeric",
    )
] + [
    f"{scope} dump {layout} {size}"
    for size in (4, 64, 256)
    for scope in ("text", "relative")
    for layout in ("single", "split")
]
REFERENCE_ROOTS_CASES = [
    f"{scope} {kind}"
    for scope in ("root", "service")
    for kind in (
        "reference", "container", "multiple", "typed", "nested", "named",
        "method", "argument", "function", "static", "callable", "invokable",
    )
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("construction", "relative")
    for layout in ("single", "split")
]
DYNAMIC_FACTORIES_CASES = [
    f"{family} {kind}"
    for family in ("variable", "service")
    for kind in (
        "empty", "integer", "named", "nested", "variable", "minimum",
        "binary", "boolean", "several", "many", "prefix", "pair",
    )
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("construction", "relative")
    for layout in ("single", "split")
]
SPECIAL_FACTORIES_CASES = [
    f"current {kind}"
    for kind in (
        "single", "empty", "multiple", "nested", "variable", "minimum",
        "binary", "boolean", "nil", "text", "many", "prefix",
    )
] + [
    f"closure {kind}"
    for kind in (
        "plain", "qualified", "relative", "static", "leading", "pair",
        "root", "binary", "function", "long", "prefix", "current",
    )
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("construction", "relative")
    for layout in ("single", "split")
]
FUNCTION_CALLS_CASES = [
    f"{stage} {kind}"
    for stage in ("factory", "configure")
    for kind in (
        "plain", "qualified", "relative", "binary", "scalar", "mixed",
        "named", "nested", "many", "prefix", "long", "variable",
    )
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("construction", "relative")
    for layout in ("single", "split")
]
SIMPLE_ROOTS_CASES = [
    f"{stage} {kind}"
    for stage in ("root", "service")
    for kind in (
        "plain", "unshared", "scalars", "nested", "named", "static", "function",
        "property", "setter", "wither", "configure", "mixed",
    )
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("construction", "relative")
    for layout in ("single", "split")
]
RELATIVE_PATHS_CASES = [
    f"path {kind}"
    for kind in (
        "class", "plain", "outside", "exact", "parent", "root", "file", "uri",
        "list", "sibling", "prefix", "binary",
    )
] + INSTANCE_STATEMENTS_CASES
REFERENCE_CYCLES_CASES = [
    f"graph {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("chain", "diamond", "lazy", "weak", "numeric", "cycle")
] + [f"graph compile {size}" for size in (4, 64, 256)]
DECORATOR_TRANSFER_CASES = [
    f"{kind} {size}"
    for size in (1, 6, 32, 128, 1024)
    for kind in ("default", "none", "keep", "role", "mix", "collision", "numeric", "binary")
]
BEHAVIOR_TAG_CASES = [
    "empty", "default", "services", "repeated", "singleton",
    *(f"{kind} {size}" for size in (1, 6, 32, 256, 1024)
      for kind in ("unique", "defaults", "same", "mixed", "sparse", "numeric", "binary")),
]
RESETTABLE_PASS_CASES = [
    f"{kind} {size}"
    for size in (1, 4, 64, 256, 1024)
    for kind in ("shared", "optional", "shutdown", "multi", "full", "unshared", "mixed", "sparse")
]
SERVICE_TAG_NAME_CASES = [
    f"{method} {kind} {size}"
    for size in (0, 1, 4, 64, 256, 1024)
    for kind in (
        ("none", "rare", "same", "unique", "numeric", "mixed", "wide", "queried", "sparse")
        if size else ("empty",)
    )
    for method in ("findTags", "findUnusedTags")
]
LISTED_SERVICE_ID_CASES = [
    f"listed IDs {kind} {size}"
    for size in (0, 1, 4, 64, 256, 1024)
    for kind in (
        ("builder", "aliases", "overlap", "runtime", "loaded", "numeric", "sparse", "mixed", "hidden", "duplicates")
        if size else ("builder", "runtime")
    )
]
BULK_DEFINITION_CASES = [
    f"bulk definitions {kind} {size}"
    for size in (4, 64, 256, 1024)
    for kind in ("fresh", "replace", "alias", "excluded", "removed", "numeric", "sparse", "mixed", "reused", "reset", "copy", "compile")
]
ALIAS_IMPORT_CASES = [
    f"alias import {kind} {size}"
    for size in (4, 64, 256, 1024)
    for kind in ("fresh", "replace", "service", "strings", "removed", "numeric", "sparse", "mixed", "reused", "reset", "merge", "compile")
]
DEFINITION_IMPORT_CASES = [
    f"import {kind} {size}"
    for size in (4, 64, 256, 1024)
    for kind in ("fresh", "populated", "numeric", "sparse", "excluded", "mixed", "replace", "aliases", "removed", "missing", "overlap", "compile")
]
TRACKED_DEFINITION_CASES = [
    f"tracking {kind} {size}"
    for size in (4, 64, 256, 1024)
    for kind in ("ordinary", "first", "middle", "last", "every16", "alternate", "all", "numeric", "sparse", "compile")
]
COMPILE_FINALIZATION_CASES = [
    f"finalize {kind} {size}"
    for size in (4, 64, 256)
    for kind in ("private", "public", "mixed", "aliases", "hidden", "numeric", "removed", "sparse", "tracked", "compile")
]
TAGGED_REFERENCES_CASES = [
    f"references {kind} {size}"
    for size in (1, 4, 64, 256)
    for kind in ("plain", "priority", "typed", "numeric", "named", "duplicates")
] + [f"references compile {size}" for size in (4, 64, 256)]
GRAPH_CLEANUP_CASES = [
    f"cleanup {kind} {size}"
    for size in (1, 4, 64, 256)
    for kind in ("aliases", "direct", "dense", "self", "snapshot", "retained")
]
GRAPH_ALIASES_CASES = [
    f"aliases {kind} {size}"
    for size in (1, 4, 64, 256)
    for kind in ("direct", "missing", "chain", "reverse", "consumers", "numeric")
]
REFERENCE_ANALYSIS_CASES = [
    f"analysis {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("empty", "direct", "alias", "iterator", "wither", "nested")
] + [f"analysis compile {size}" for size in (4, 64, 256)]
UNUSED_DEFINITIONS_CASES = [
    f"retention {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("chain", "fanout", "cycle", "alias", "weak", "mixed")
] + [f"retention compile {size}" for size in (4, 64, 256)]
ALIAS_REPLACEMENT_CASES = [
    f"aliases {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("idle", "public", "priority", "single", "many", "nested")
] + [f"aliases compile {size}" for size in (4, 64, 256)]
REQUIRED_REFERENCES_CASES = [
    f"required {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("direct", "alias", "optional", "nested", "mixed", "missing")
] + [f"required compile {size}" for size in (4, 64, 256)]
INLINE_SERVICES_CASES = [
    f"inline {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("public", "lazy", "shared", "cloned", "multiple", "weak")
] + [f"inline compile {size}" for size in (4, 64, 256)]
SERVICE_SUBSCRIBERS_CASES = [
    f"subscriber {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("plain", "constructor", "properties", "methods", "mixed", "scoped")
] + [f"subscriber compile {size}" for size in (4, 64, 256)]
SUBSCRIBER_REGISTRATION_CASES = [
    f"register {kind} {size}"
    for size in (4, 32, 128)
    for kind in ("plain", "single", "compound", "named", "attributes", "mixed")
] + [f"register compile {size}" for size in (4, 64, 256)]
HOT_PATH_CASES = [
    f"hot {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("plain", "chain", "reverse", "cycle", "weak", "mixed")
] + [f"hot compile {size}" for size in (4, 64, 256)]
NO_PRELOAD_CASES = [
    f"preload {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("plain", "public", "chain", "alias", "weak", "mixed")
] + [f"preload compile {size}" for size in (4, 64, 256)]
TAGGED_ITERATORS_CASES = [
    f"iterator {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("plain", "nested", "first", "last", "mixed", "dense")
] + [f"iterator compile {size}" for size in (4, 64, 256)]
TAGGED_CLASS_MAPS_CASES = [
    f"class map {kind} {size}"
    for size in (4, 64, 512)
    for kind in ("plain", "nested", "first", "last", "mixed", "dense", "ordered", "duplicates")
] + [f"class map compile {size}" for size in (4, 64, 256)]
PARAMETER_RESOLUTION_CASES = [
    f"parameters {kind} {size}"
    for size in (4, 64, 256)
    for kind in ("plain", "references", "nested", "first", "last", "mixed", "dense", "indexed")
] + [f"parameters compile {size}" for size in (4, 64, 256)]
EXTENSION_PASS_CASES = ["extension pass empty 0"] + [
    f"extension pass {kind} {size}"
    for kind in ("plain", "automatic", "scheduled", "mixed", "duplicate", "distant")
    for size in (1, 8, 64, 256)
]
EXTENSION_MERGE_CASES = [
    f"extension merge {kind} {size}"
    for kind in ("services", "aliases", "active", "overrides")
    for size in (8, 32, 128, 1024)
]
RUNTIME_RESOLUTION_CASES = [
    f"runtime resolution {kind} {size}"
    for kind in ("literal", "nested", "mixed", "shared", "parameters", "deferred")
    for size in (1, 8, 64, 512)
]
RUNTIME_WITHERS_CASES = [
    f"runtime withers {kind} {size}"
    for kind in ("setters", "first", "last", "strings", "parameters", "references")
    for size in (1, 8, 64, 256)
]
CONSTRUCTOR_KEYS_CASES = [
    f"constructor keys {kind} {size}"
    for kind in ("plain", "named", "typed", "duplicates", "numeric", "factory")
    for size in (1, 8, 64, 256)
]
RUNTIME_RECEIVER_CASES = [
    f"receivers {operation} {kind}"
    for operation in ("factory", "configurator", "both")
    for kind in ("static", "parameter", "reference", "typed", "alias", "chain", "inline", "unshared")
]
RUNTIME_LOCATOR_CASES = [
    f"runtime locator {kind} {size}"
    for kind in ("named", "numeric", "typed", "mixed", "sparse", "literal")
    for size in (1, 8, 64, 256)
]
EXPRESSION_DUMP_CASES = [
    f"factory {kind} {layout}"
    for kind in ("empty", "one", "boolean", "named", "typed", "sparse", "eight", "large")
    for layout in ("inline", "return")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files", "inline")
]
INLINE_RECEIVER_CASES = [
    f"receiver {kind} {layout}"
    for kind in ("empty", "mixed", "parameter", "service", "array", "static", "function", "chain", "reset", "mapped")
    for layout in ("inline", "return")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files", "inline")
]
CONTAINER_HEADER_CASES = [
    f"header {kind} {layout}"
    for kind in ("empty", "deprecated", "required", "both", "escaped", "lines", "tokens", "eight", "large")
    for layout in ("single", "files", "inline", "target")
] + [
    f"container dump {size} {layout}"
    for size in (0, 1, 8, 64)
    for layout in ("single", "files", "target")
]
PARAMETER_METADATA_CASES = [
    f"parameter {kind} {style} {size} {order}"
    for style in ("plain", "escaped", "binary")
    for size in (1, 8, 64)
    for order in ("ordered", "reversed")
    for kind in ("deprecated", "required")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
PARAMETER_DEFAULT_CASES = [
    f"parameter defaults {kind} {size} {cache}"
    for kind in ("strings", "list", "nested", "enum", "env", "mixed")
    for size in (1, 8, 64)
    for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
PARAMETER_EXPORT_CASES = [
    f"parameter export {kind} {size} {cache}"
    for kind in ("list", "map", "sparse", "nested", "repeated", "enum", "flags")
    for size in (1, 8, 64)
    for cache in ("fresh", "warm")
] + [
    f"parameter export empty 0 {cache}" for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
PARAMETER_DUMP_CASES = [
    f"parameter dump {name} {cache}"
    for name in ("text", "quote", "percent", "integer", "float", "boolean", "null", "empty", "dynamic", "dynamic_array",
                 "list1", "map1", "nested1", "list8", "map8", "nested8", "list64", "map64", "nested64", "absent")
    for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
CLASS_MAP_DUMP_CASES = [
    f"class map dump {kind} {size} {cache}"
    for kind in ("named", "list", "sparse", "repeated", "escaped", "nested", "references")
    for size in (1, 8, 64)
    for cache in ("fresh", "warm")
] + [
    f"class map dump empty 0 {cache}" for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
ENV_CLOSURE_DUMP_CASES = [
    f"env closure dump {kind} {target} {cache}"
    for kind in ("plain", "prefix", "suffix", "middle", "repeated", "pair")
    for target in ("direct", "default", "stringable")
    for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
CLOSURE_DUMP_CASES = [
    f"closure dump {kind} {target} {cache}"
    for kind in ("typed", "plain", "nullable", "compound", "optional", "long")
    for target in ("shared", "prototype", "alias")
    for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
ITERATOR_DUMP_CASES = [
    f"iterator dump {kind} {size} {cache}"
    for kind in ("typed", "plain", "numeric", "literal", "optional", "mixed")
    for size in (1, 8, 64)
    for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
LOCATOR_DUMP_CASES = [
    f"locator dump {kind} {size} {cache}"
    for kind in ("typed", "plain", "numeric", "literal", "optional", "mixed")
    for size in (1, 8, 64)
    for cache in ("fresh", "warm")
] + [
    f"container dump {size} {layout}"
    for size in (1, 8, 64)
    for layout in ("single", "files")
]
EXPRESSION_FACTORY_CASES = [
    f"expression {bag} {kind}"
    for bag in ("default", "frozen")
    for kind in ("empty", "scalar", "named", "typed", "unused", "service", "count", "many", "parameter", "placeholder", "nested", "sparse")
]
DEFINITION_ERROR_CASES = [
    f"definition error {kind} {size}"
    for kind in ("plain", "chain", "tagged", "runtime", "uninitialized", "cycle", "nested", "mixed", "wrapper", "strict")
    for size in (1, 8, 64)
]
PRIVATE_REFERENCE_CASES = [
    f"private reference {kind} {size}"
    for kind in ("plain", "untagged", "private", "absent", "argument", "property", "method", "mixed", "nested", "typed")
    for size in (1, 8, 64)
]
AUTO_ALIAS_CASES = [
    f"auto alias {kind} {size}"
    for kind in ("plain", "literal", "alias", "absent", "whole", "embedded", "multi", "nested", "missing", "fallback")
    for size in (1, 8, 64)
]
FACTORY_BUILDER_CASES = [
    f"builder {kind} {size}"
    for kind in ("plain", "static", "empty", "inline", "named", "alias", "nested", "lazy", "cycle", "indirect")
    for size in (1, 8, 64)
]
CALLABLE_SERVICE_CASES = [
    f"callables {kind} {size}"
    for kind in ("plain", "ignored", "unmarked", "scan", "register", "cached", "rules", "direct", "static", "nested", "inherited", "many")
    for size in (1, 8, 64)
]
TAG_DECORATOR_CASES = [
    f"tag decorators {kind} {size}"
    for kind in ("plain", "ignored", "nullable", "scalar", "ordered", "repeated", "nested", "reference")
    for size in (1, 8, 64)
]
DECORATOR_ATTRIBUTE_CASES = [
    f"attributes {kind} {size}"
    for kind in ("plain", "ignored", "autowired", "single", "ordered", "multiple", "tagged", "mixed")
    for size in (1, 8, 64)
]
AUTOWIRE_INLINE_CASES = [
    f"inline {kind} {size}"
    for kind in ("plain", "autowired", "supplied", "named", "setters", "annotated", "child", "nested")
    for size in (1, 8, 64)
]
DECORATOR_STACK_CASES = [
    f"stacks {kind} {size}" for kind in ("plain", "tags") for size in (4, 64, 512)
] + [
    f"stacks {kind} {size}" for kind in ("flat", "references", "nested") for size in (1, 8, 64)
] + [f"stacks chain {size}" for size in (2, 8, 32)]
PLACEHOLDER_VALUE_CASES = [
    f"placeholders {kind} {size}" for kind in ("raw", "typed", "default", "nested", "mixed") for size in (1, 16, 256)
]
PROCESSOR_TYPE_CASES = [
    f"processors {kind}" for kind in ("plain", "defaults", "single", "override", "builtins", "invalid")
] + [
    f"processors {kind} {size}" for kind in ("scalar", "union") for size in (4, 64, 256)
] + ["processors first compile", "processors repeated compile"] + [f"processors compile {size}" for size in (0, 4, 64)]
MISSING_DEPENDENCY_CASES = [
    f"conditional {kind} {size}"
    for size in (4, 64, 256)
    for kind in ("plain", "present", "alternatives", "class", "mixed", "missing", "forward", "reverse", "alias", "tree")
] + [f"conditional compile {size}" for size in (4, 64, 256)]
REMOVAL_CASES = [
    f"remove {group} {kind} {size}"
    for size in (4, 64, 256)
    for group in ("abstract", "aliases")
    for kind in ("keep", "first", "last", "mixed", "dense")
] + [f"remove compile {size}" for size in (4, 64, 256)]
LAZY_PROXY_CASES = [
    f"lazy proxy {kind} {size}"
    for size in (4, 64, 256)
    for kind in ("plain", "nested", "first", "last", "mixed", "dense", "aliases", "lazy", "explicit")
] + [f"lazy proxy compile {size}" for size in (4, 64, 256)]
REQUIRED_MEMBERS_CASES = [
    f"required {kind} {size}"
    for size in (4, 64, 256)
    for kind in ("plain", "references", "nested", "first", "last", "empty", "dense", "single")
] + [f"required compile {size}" for size in (4, 64, 256)]
SERVICE_CLASSES_CASES = [
    f"class {kind}"
    for kind in ("short", "qualified", "root", "binary", "long", "mixed", "new", "new qualified")
] + [
    f"{kind} dump {layout} {size}"
    for size in (4, 64, 256)
    for kind in ("class", "relative")
    for layout in ("single", "split")
]
INSTANCE_SHARING_CASES = [
    f"instance {kind}"
    for kind in (
        "public", "private", "unshared", "single", "withers", "setters", "circular",
        "private cycle", "wither cycle", "factory", "long id", "lazy",
    )
] + [
    f"sharing dump {layout} {size}"
    for size in (4, 64, 256)
    for layout in ("single", "split")
]
PROXY_CANDIDATES_CASES = [
    f"candidate {kind}" for kind in ("plain", "factory", "closure", "lazy", "near")
] + [
    f"scan {kind} {size}"
    for size in (1, 4, 64, 256)
    for kind in ("eager", "closure", "late", "early")
] + [
    f"proxy dump {layout} {size}"
    for size in (4, 64, 256)
    for layout in ("single", "split")
]
SERVICE_INCLUDES_CASES = [
    f"includes {layout} {size}"
    for size in (0, 1, 4, 64, 256)
    for layout in ("service", "inline_proxy", "hot_proxy")
] + [
    f"includes dump {layout} {size}"
    for size in (4, 64, 256)
    for layout in ("single", "split")
]
PRELOAD_CLASSES_CASES = [
    f"preload {case}"
    for case in ("empty", "class", "factory", "reference", "string", "tags", "nested")
] + [
    f"preload dump {layout} {size}"
    for size in (4, 64, 256)
    for layout in ("single", "split")
]
FACTORY_TABLES_CASES = [
    f"tables {case} {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
    for case in ("build", "repeat", "dump")
]
SERVICE_HEADERS_CASES = [
    f"header {layout} {case}"
    for layout in ("single", "split")
    for case in ("class", "parameter", "long")
] + [
    f"header {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
]
PROXY_FACTORIES_CASES = [
    f"proxy {case} {sharing}"
    for case in ("ghost", "proxy", "alias", "case", "interface", "abstract", "internal", "tag", "ancestor", "object")
    for sharing in ("shared", "fresh")
] + [
    f"proxy {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
]
UNSHARED_FACTORIES_CASES = [
    f"factory {case}" for case in ("public", "private", "zero", "numeric", "leading", "namespaced", "quote", "binary", "line", "short", "medium", "large")
] + [
    f"factory {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"factory pairs {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
SERVICE_ACCESSORS_CASES = [
    f"slot {case}" for case in ("public", "private", "zero", "numeric", "leading", "namespaced", "quote", "binary", "empty", "short", "medium", "large")
] + [
    f"slot {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"slot pairs {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
SERVICE_BLOCKS_CASES = [
    f"wrap {case}" for case in ("empty", "zero", "plain", "blank", "binary", "return", "two", "four", "eight", "mixed", "medium", "large")
] + [
    f"wrap {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"wrap pairs {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
CIRCULAR_SERVICES_CASES = [
    f"loop {case}" for case in ("setter", "public", "private", "quote", "named", "shared", "typed", "values", "nested", "twice", "next", "cycle")
] + [
    f"loop {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"loop pairs {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
OBJECT_FACTORIES_CASES = [
    f"make {case}" for case in ("local", "container", "shared", "synthetic", "alias", "typed", "named", "mixed", "method", "fresh", "optional", "list")
] + [
    f"make {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"make nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
SERVICE_CONDITIONALS_CASES = [
    f"cond {case}" for case in ("plain", "required", "direct", "initialized", "available", "private", "missing", "alias", "numeric", "mixed", "nested", "repeated")
] + [
    f"cond {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"cond nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
SERVICE_SETUP_CASES = [
    f"init {case}" for case in ("integer", "text", "mixed", "map", "shared", "setter", "wither", "calls", "inject", "static", "local", "service")
] + [
    f"init {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"init nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
INSTANCE_EXPRESSIONS_CASES = [
    f"expr {case}" for case in ("empty", "qualified", "binary", "named", "text", "local", "nested", "shared", "static", "factory")
] + [
    f"expr {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"expr nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
CONSTRUCTOR_ARGUMENTS_CASES = [
    f"args {case}" for case in ("integer", "float", "scalar", "text", "named", "sparse", "list", "map", "alias", "mixed", "current", "factory", "setter")
] + [
    f"args {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"args nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
SERVICE_CALLS_CASES = [
    f"call {case}" for case in ("container", "missing", "optional", "uninitialized", "synthetic", "inline", "alias", "method", "file", "fresh")
] + [
    f"call {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"call nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
INLINE_VARIABLES_CASES = [
    f"local {case}" for case in ("empty", "scalar", "list", "once", "fresh", "container", "repeat", "mixed", "many")
] + [
    f"local {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"local nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
INLINE_GRAPH_CASES = [
    f"inline {case}" for case in ("empty", "one", "scalar", "aliases", "cycle", "shared", "many")
] + [
    f"inline {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
] + [
    f"inline nested {layout} {size}"
    for size in (4, 64)
    for layout in ("single", "split")
]
LITERAL_CLASS_CASES = [
    f"literal {case}" for case in ("short", "plain", "root", "class", "binary", "long")
] + [
    f"literal {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
]
TRIVIAL_INSTANCE_CASES = [
    f"constructor {case}" for case in ("empty", "setup", "numeric", "nested", "limit", "errors")
] + [
    f"constructor {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
]
SERVICE_ID_CASES = [
    f"ids {case} {size}"
    for size in (1, 4, 64, 256)
    for case in ("synthetic", "private", "inline", "single", "split")
]
FACTORY_MAP_CASES = [
    f"factories {case} {layout} {size}"
    for size in (1, 4, 64, 256)
    for layout in ("single", "split")
    for case in ("build", "repeat", "dump")
]
CONTAINER_MAP_CASES = [
    f"aliases {case}"
    for case in ("empty", "one", "small", "medium", "large", "chained", "deprecated", "qualified",
                 "single 4", "split 4", "single 64", "split 64")
]
INHERITED_METHOD_CASES = [
    f"inherited {case}"
    for case in ("empty", "child", "internal", "container", "builder", "single 4", "split 4", "single 64", "split 64")
]
DUMPER_NAME_CASES = [
    f"dumper {case}"
    for case in ("plain", "controllers", "collisions", "locals", "long", "reserved", "single", "split")
]
ORDER_CONSTRAINT_CASES = [
    f"order {case}"
    for case in ("empty", "single", "limits", "pair", "chain", "reverse", "fixed", "aliases",
                 "custom", "branches", "equal", "mixed", "free", "wide", "deep", "large")
]
TAGGED_ORDER_CASES = [
    f"iterator {case}"
    for case in ("empty", "single", "pair", "defaults", "limits", "strings", "exclude", "constraints",
                 "typed", "repeated", "sorted", "reverse", "ties", "mixed", "large", "indexed")
]
TAGGED_SERVICE_CASES = [
    f"tags {case}"
    for case in ("empty", "miss", "hit", "excluded", "numeric", "child", "binary", "resource",
                 "abstract", "sparse", "dense", "none", "mixed", "resources")
]
DECORATOR_ORDER_CASES = [
    f"decorator {case}"
    for case in ("empty", "plain", "child", "one", "tie", "reverse", "extremes", "inner", "nested", "alias", "ignored",
                 "parameter", "custom", "constraint", "services", "mixed", "chain", "many")
]
LOCATOR_TAG_CASES = [
    f"locator {case}"
    for case in ("empty", "plain", "arguments", "child", "empty map", "pair", "strings", "typed", "collision", "gap",
                 "scalar", "wrapped", "nested", "argument", "wide", "services", "mixed", "many")
]
SERVICE_BINDING_CASES = [
    f"bindings {case}"
    for case in ("empty", "plain", "arguments", "explicit", "class", "name", "typed", "target", "parsed", "variable",
                 "gap", "calls", "factory", "child", "nested", "services", "mixed", "many")
]
DEFINITION_ARGUMENT_CASES = [
    f"arguments {case}"
    for case in ("empty", "plain", "numeric", "sparse", "named", "gap", "auto", "mixed keys", "variadic", "typed",
                 "calls", "factory", "child", "nested", "services", "mixed", "many")
]
FACTORY_CLASS_CASES = [
    f"factory {case}"
    for case in ("empty", "plain", "implicit", "explicit", "receiver", "function", "child", "arguments", "calls",
                 "configurator", "inline", "property", "excluded", "services", "mixed", "many")
]
CLASS_RESOLUTION_CASES = [
    f"class {case}"
    for case in ("empty", "assigned", "synthetic", "error", "dotted", "falsey", "resolve", "classes",
                 "provided", "errors", "identifiers", "children", "custom", "mixed", "large")
]
BUILD_PARAMETER_CASES = [
    f"build {case}"
    for case in ("empty", "one public", "one removed", "one array", "pair", "binary", "public", "prefix", "suffix",
                 "mixed", "arrays", "remove arrays", "all removed", "many public", "many mixed")
]
PASS_RESOURCE_CASES = [f"{case} {size}" for case in ("public", "custom", "pairs") for size in (4, 64)]
COMPILER_ORDER_CASES = [
    f"passes {case}"
    for case in ("default", "empty", "single", "packed", "one priority", "all phases", "ascending", "descending",
                 "mixed", "phase", "ties", "wide phase", "compile", "batch")
]
ARGUMENT_VALIDITY_CASES = [
    f"arguments {case}"
    for case in ("empty", "single", "packed", "wide", "named", "binary", "mixed", "empty methods",
                 "methods", "setters", "combined", "batch")
]
REFERENCE_VALIDITY_CASES = [
    f"references {case}"
    for case in ("empty", "scalar", "single", "typed", "missing", "alias", "nested", "properties",
                 "methods", "factory", "iterator", "inline", "batch")
]
DEFINITION_VALIDITY_CASES = [
    f"validity {case}"
    for case in ("private", "public", "abstract", "synthetic", "locator", "errored", "flat", "nested", "lists",
                 "mixed", "batch")
]
ATTRIBUTE_TARGET_CASES = [
    f"attributes {case}"
    for case in ("disabled", "match", "ignore", "parent", "alias", "none", "class", "union", "all",
                 "recursive", "pass")
]
AUTOCONFIGURATION_CASES = [
    f"autoconfigure {case}"
    for case in ("empty", "one", "unrelated", "inherited", "alias", "many", "unresolved", "wrap", "group",
                 "explicit", "pass")
]
AUTOWIRING_CASES = [
    f"autowire {case}"
    for case in ("plain", "words", "binary", "class", "named", "invalid", "missing", "union", "intersection",
                 "nullable", "target", "chain", "pass")
]
INVALID_CASES = [
    f"resolve {case}"
    for case in ("empty", "scalar", "one", "valid", "typed", "alias", "missing", "optional",
                 "ignore", "excluded", "decorated", "properties", "calls", "collection", "sparse", "wide")
]
ALIAS_CASES = [
    f"find {case}"
    for case in ("direct", "one", "two", "short", "long", "numeric", "leading", "missing",
                 "unrelated", "dangling", "unresolved")
] + [f"pass {case}" for case in ("direct", "one", "short", "mixed", "long")]
INHERITANCE_CASES = [
    f"resolve {case}"
    for case in ("empty", "append", "named", "replace", "property", "numeric", "list", "positions",
                 "properties", "sparse", "combined", "large")
]
EXPORT_CASES = [
    f"{method} {case}"
    for case in ("empty", "service", "child", "reference", "optional", "typed", "zero", "alias", "public", "blank",
                 "argument", "binding", "iterator", "closure", "env", "map", "proxy", "locator", "tagged")
    for method in ("fields", "serialize")
] + ["serialize graph", "locator pass"]
CALL_CASES = []
for shape in ("empty", "one", "short", "child", "mixed", "large", "false", "repeated", "holes"):
    CALL_CASES.append(f"set {shape}")
    positions = ("miss",) if shape == "empty" else ("miss", "first") if shape == "one" else ("miss", "first", "last")
    for position in positions:
        CALL_CASES.extend([f"has {shape} {position}", f"remove {shape} {position}"])

ESCAPE_CASES = [
    f"{method} {case}"
    for case in (
        "empty", "plain", "single", "pair", "odd", "host", "frozen", "env", "literal", "sparse",
        "run", "dense", "many", "pairs", "list", "map", "inherited",
    )
    for method in ("escape", "unescape")
]
PARAMETER_CASES = [
    "plain", "long plain", "whole", "typed", "false", "null", "single", "pair", "newline", "chain",
    "escaped", "repeated", "template", "binary", "long", "environment", "frozen", "keys", "cycle",
    "missing", "resolve bag", "compiler pass",
]

FACTORY_CASES = [
    "object", "context", "self", "null", "numeric", "binary", "nested", "chain", "fresh",
    "invoke", "cached types", "new types", "iterator", "cycle", "missing", "empty miss", "110 numbers",
]

TAGGED_RESET_CASES = [
    name + suffix
    for name in ("string", "tuple", "flag", "only", "optional", "missing", "legacy", "lazy",
                 "tracked", "mixed", "repeated", "batch")
    for suffix in ("", " stop")
]

LOCATOR_CASES = [
    "constant", "object", "null", "numeric", "binary", "public", "private", "optional",
    "skipped", "container", "method", "file", "custom", "cached types", "new types",
]

RESET_CASES = [
    name + suffix
    for name in ("empty", "regular", "plain", "flagged", "lazy", "dedicated", "ignored", "mixed", "batch", "pairs")
    for suffix in ("", " stop")
]

RECOVERY_CASES = [
    "success", "short", "long", "numeric", "sparse", "nested", "empty", "public", "private", "both",
]

SERVICE_CASES = [
    "empty", "own", "shared", "overlap", "alias", "self", "declared", "lazy", "skipped",
    "factory", "aliased factory", "missing", "unknown", "numeric", "binary", "null",
    "default alias", "default shared", "default own", "default declared",
]

CONTAINER_CASES = [
    f"{method} {name}"
    for name in (
        "empty", "own", "shared", "alias", "self", "lazy", "file",
        "method", "factory", "missing", "unknown", "numeric", "binary",
    )
    for method in ("has", "init")
]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    library = "libsymfony_rust.dylib" if sys.platform == "darwin" else "libsymfony_rust.so"
    parser.add_argument("--extension", type=Path, default=ROOT / "rust/target/release" / library)
    parser.add_argument("--rounds", type=int, default=11)
    parser.add_argument("--iterations", type=int, default=2500)
    parser.add_argument("--json", type=Path, help="Record the raw samples.")
    workload = parser.add_mutually_exclusive_group()
    workload.add_argument("--kernel-events", action="store_true", help="Measure the request and termination stages.")
    workload.add_argument("--kernel-controllers", action="store_true", help="Measure controller resolution.")
    workload.add_argument("--kernel-optional-arguments", action="store_true", help="Measure defaults and sessions.")
    workload.add_argument("--config-resources", action="store_true", help="Measure Config cache metadata and freshness.")
    workload.add_argument("--config-values", action="store_true", help="Measure Config normalization and prototypes.")
    workload.add_argument("--config-defaults", action="store_true", help="Measure Config defaults and finalization.")
    workload.add_argument("--config-arrays", action="store_true", help="Measure Config XML remapping and array merging.")
    workload.add_argument("--config-keys", action="store_true", help="Measure Config key normalization and grouping.")
    workload.add_argument("--container-dumper-text", action="store_true", help="Measure parameter interpolation and complete dumps.")
    workload.add_argument("--container-reference-roots", action="store_true", help="Measure reference roots and complete dumps.")
    workload.add_argument("--container-dynamic-factories", action="store_true", help="Measure dynamic factories and complete dumps.")
    workload.add_argument("--container-special-factories", action="store_true", help="Measure special factories and complete dumps.")
    workload.add_argument("--container-function-calls", action="store_true", help="Measure function calls and complete dumps.")
    workload.add_argument("--container-simple-roots", action="store_true", help="Measure simple roots and complete dumps.")
    workload.add_argument("--container-relative-paths", action="store_true", help="Measure relative paths and complete dumps.")
    workload.add_argument("--container-instance-statements", action="store_true", help="Measure instance statements and complete dumps.")
    workload.add_argument("--container-reference-cycles", action="store_true", help="Measure reference graph traversal and compilation.")
    workload.add_argument("--container-decorator-transfer", action="store_true", help="Measure tag transfer from a service to its decorator.")
    workload.add_argument("--container-behavior-tags", action="store_true", help="Measure the merge of behavior-describing tags.")
    workload.add_argument("--container-resettable-pass", action="store_true", help="Measure compilation of kernel.reset declarations.")
    workload.add_argument("--container-service-tag-names", action="store_true", help="Measure listing all or unused tags on live definitions.")
    workload.add_argument("--container-listed-service-ids", action="store_true", help="Measure service ID enumeration in builders and runtime containers.")
    workload.add_argument("--container-bulk-definitions", action="store_true", help="Measure bulk definition registration, reset and container compilation.")
    workload.add_argument("--container-alias-imports", action="store_true", help="Measure alias imports, merge and container compilation.")
    workload.add_argument("--container-definition-imports", action="store_true", help="Measure importing service definitions from another builder.")
    workload.add_argument("--container-tracked-definitions", action="store_true", help="Measure reflection of lazy services during compilation.")
    workload.add_argument("--container-compile-finalization", action="store_true", help="Measure final service visibility and full container compilation.")
    workload.add_argument("--container-tagged-references", action="store_true", help="Measure tagged service reference creation and compilation.")
    workload.add_argument("--container-graph-cleanup", action="store_true", help="Measure cleanup of service reference graphs.")
    workload.add_argument("--container-graph-aliases", action="store_true", help="Measure alias resolution and graph insertion.")
    workload.add_argument("--container-reference-analysis", action="store_true", help="Measure service reference analysis and compilation.")
    workload.add_argument("--container-unused-definitions", action="store_true", help="Measure unused service removal and compilation.")
    workload.add_argument("--container-alias-replacement", action="store_true", help="Measure alias replacement and compilation.")
    workload.add_argument("--container-required-references", action="store_true", help="Measure required reference checks and full compilation.")
    workload.add_argument("--container-inline-services", action="store_true", help="Measure service inlining and full compilation.")
    workload.add_argument("--container-service-subscribers", action="store_true", help="Measure service subscriber resolution and full compilation.")
    workload.add_argument("--container-subscriber-registration", action="store_true", help="Measure service subscriber registration and full compilation.")
    workload.add_argument("--container-hot-path", action="store_true", help="Measure hot path propagation and full compilation.")
    workload.add_argument("--container-no-preload", action="store_true", help="Measure preload exclusions and full compilation.")
    workload.add_argument("--container-tagged-iterators", action="store_true", help="Measure tagged iterators and full compilation.")
    workload.add_argument("--container-tagged-class-maps", action="store_true", help="Measure tagged class maps and full compilation.")
    workload.add_argument("--container-parameter-resolution", action="store_true", help="Measure parameter resolution and full compilation.")
    workload.add_argument("--container-extension-passes", action="store_true", help="Measure compiler pass selection for registered extensions.")
    workload.add_argument("--container-extension-merge", action="store_true", help="Measure service and alias restoration after merging bundle configuration.")
    workload.add_argument("--container-runtime-resolution", action="store_true", help="Measure argument resolution in ContainerBuilder.")
    workload.add_argument("--container-runtime-withers", action="store_true", help="Measure service setup with setters and immutable methods.")
    workload.add_argument("--container-constructor-keys", action="store_true", help="Measure named arguments during service construction.")
    workload.add_argument("--container-expression-dumps", action="store_true", help="Measure expression locators and complete container dumps.")
    workload.add_argument("--container-inline-receivers", action="store_true", help="Measure inline factory receivers and complete container dumps.")
    workload.add_argument("--container-header", action="store_true", help="Measure class headers and complete container dumps.")
    workload.add_argument("--container-parameter-metadata", action="store_true", help="Measure deprecated and required parameter metadata and complete container dumps.")
    workload.add_argument("--container-parameter-defaults", action="store_true", help="Measure static and dynamic default parameters and complete container dumps.")
    workload.add_argument("--container-parameter-exports", action="store_true", help="Measure default parameter exports and complete container dumps.")
    workload.add_argument("--container-parameter-dumps", action="store_true", help="Measure frozen parameters, dynamic lookups and complete PHP container dumps.")
    workload.add_argument("--container-class-map-dumps", action="store_true", help="Measure tagged class maps, nested arrays and complete PHP container dumps.")
    workload.add_argument("--container-env-closure-dumps", action="store_true", help="Measure environment closures and complete PHP container dumps.")
    workload.add_argument("--container-closure-dumps", action="store_true", help="Measure service closures and complete PHP container dumps.")
    workload.add_argument("--container-iterator-dumps", action="store_true", help="Measure iterator expressions and complete PHP container dumps.")
    workload.add_argument("--container-locator-dumps", action="store_true", help="Measure locator expressions and complete PHP container dumps.")
    workload.add_argument("--container-expression-factories", action="store_true", help="Measure repeated expression factories with deferred arguments.")
    workload.add_argument("--container-runtime-locators", action="store_true", help="Measure deferred service locator construction.")
    workload.add_argument("--container-runtime-receivers", action="store_true", help="Measure factories and configurators during service construction.")
    workload.add_argument("--container-definition-errors", action="store_true", help="Measure service definition errors and deferred dependencies.")
    workload.add_argument("--container-private-references", action="store_true", help="Measure deprecated public aliases and reference replacement.")
    workload.add_argument("--container-auto-aliases", action="store_true", help="Measure automatic aliases, target lookups and parameter expansion.")
    workload.add_argument("--container-factory-builder-cycles", action="store_true", help="Measure cycle checks for services created through factory builders.")
    workload.add_argument("--container-callable-services", action="store_true", help="Measure callable attributes, inherited rules and closure registration.")
    workload.add_argument("--container-tag-decorators", action="store_true", help="Measure tag decorator lookup and service cloning.")
    workload.add_argument("--container-decorator-attributes", action="store_true", help="Measure decorator and tag decorator attribute resolution.")
    workload.add_argument("--container-autowire-inline", action="store_true", help="Measure inline service attribute resolution.")
    workload.add_argument("--container-decorator-stacks", action="store_true", help="Measure decorator stack discovery and expansion.")
    workload.add_argument("--container-placeholder-values", action="store_true", help="Measure configuration placeholder validation.")
    workload.add_argument("--container-processor-types", action="store_true", help="Measure processor type registration and compilation.")
    workload.add_argument("--container-missing-dependencies", action="store_true", help="Measure conditional services, cascading removals and compilation.")
    workload.add_argument("--container-removals", action="store_true", help="Measure removal of abstract definitions and private aliases.")
    workload.add_argument("--container-lazy-proxy", action="store_true", help="Measure lazy proxy resolution and full compilation.")
    workload.add_argument("--container-required-members", action="store_true", help="Measure required methods and properties and full compilation.")
    workload.add_argument("--container-service-classes", action="store_true", help="Measure service class exports and complete dumps.")
    workload.add_argument("--container-instance-sharing", action="store_true", help="Measure instance sharing and complete dumps.")
    workload.add_argument("--container-proxy-candidates", action="store_true", help="Measure proxy candidates and complete dumps.")
    workload.add_argument("--container-service-includes", action="store_true", help="Measure service includes and complete dumps.")
    workload.add_argument("--container-preload-classes", action="store_true", help="Measure preload classes and complete dumps.")
    workload.add_argument("--container-factory-tables", action="store_true", help="Measure constructor tables and complete dumps.")
    workload.add_argument("--container-service-headers", action="store_true", help="Measure service headers and complete dumps.")
    workload.add_argument("--container-proxy-factories", action="store_true", help="Measure proxy factories and complete dumps.")
    workload.add_argument("--container-unshared-factories", action="store_true", help="Measure unshared factories and complete dumps.")
    workload.add_argument("--container-service-accessors", action="store_true", help="Measure service accessors and complete dumps.")
    workload.add_argument("--container-service-blocks", action="store_true", help="Measure service blocks and complete dumps.")
    workload.add_argument("--container-circular-services", action="store_true", help="Measure circular services and complete dumps.")
    workload.add_argument("--container-object-factories", action="store_true", help="Measure object factories and complete dumps.")
    workload.add_argument("--container-service-conditionals", action="store_true", help="Measure optional service conditions and complete dumps.")
    workload.add_argument("--container-service-setup", action="store_true", help="Measure service setup and complete dumps.")
    workload.add_argument("--container-instance-expressions", action="store_true", help="Measure instance expressions and complete dumps.")
    workload.add_argument("--container-constructor-arguments", action="store_true", help="Measure constructor arguments and complete dumps.")
    workload.add_argument("--container-service-calls", action="store_true", help="Measure service call expressions and complete dumps.")
    workload.add_argument("--container-inline-variables", action="store_true", help="Measure temporary variables and complete dumps.")
    workload.add_argument("--container-inline-graph", action="store_true", help="Measure inline definitions, references and complete dumps.")
    workload.add_argument("--container-literal-class", action="store_true", help="Measure literal class names and complete dumps.")
    workload.add_argument("--container-trivial-instance", action="store_true", help="Measure private service construction decisions and complete dumps.")
    workload.add_argument("--container-service-ids", action="store_true", help="Measure synthetic and removed service IDs and complete dumps.")
    workload.add_argument("--container-factory-maps", action="store_true", help="Measure factory maps and full container dumps.")
    workload.add_argument("--container-maps", action="store_true", help="Measure alias maps and full container dumps.")
    workload.add_argument("--container-inherited-methods", action="store_true", help="Measure inherited method tables and dumps.")
    workload.add_argument("--container-dumper-names", action="store_true", help="Measure naming and complete container dumps.")
    workload.add_argument("--container-order-constraints", action="store_true", help="Measure before/after sorting and priorities.")
    workload.add_argument("--container-tagged-order", action="store_true", help="Measure tagged iterator preparation and sorting.")
    workload.add_argument("--container-tagged-services", action="store_true", help="Measure service and resource tag lookups.")
    workload.add_argument("--container-decorator-order", action="store_true", help="Measure service decorator ordering.")
    workload.add_argument("--container-locator-tags", action="store_true", help="Measure tagged service locators.")
    workload.add_argument("--container-service-bindings", action="store_true", help="Measure service binding resolution.")
    workload.add_argument("--container-named-arguments", action="store_true", help="Measure service argument resolution.")
    workload.add_argument("--container-factory-class", action="store_true", help="Measure factory class resolution passes.")
    workload.add_argument("--container-class-resolution", action="store_true", help="Measure class resolution passes.")
    workload.add_argument("--container-build-parameters", action="store_true", help="Measure build parameter removal and array preservation.")
    workload.add_argument("--container-pass-resources", action="store_true", help="Measure compilation with resource tracking.")
    workload.add_argument("--container-compiler-order", action="store_true", help="Measure compiler pass ordering and execution.")
    workload.add_argument("--container-argument-validity", action="store_true", help="Measure constructor and method argument checks.")
    workload.add_argument("--container-reference-validity", action="store_true", help="Measure reference checks for abstract targets.")
    workload.add_argument("--container-definition-validity", action="store_true", help="Measure service definition and tag validation.")
    workload.add_argument("--container-attribute-targets", action="store_true", help="Measure attribute targets, inheritance and definition filters.")
    workload.add_argument("--container-autoconfiguration", action="store_true", help="Measure rule matching, grouping and tag order.")
    workload.add_argument("--container-autowiring", action="store_true", help="Measure name parsing and autowiring resolution.")
    workload.add_argument("--container-invalid", action="store_true", help="Measure optional and missing service reference resolution.")
    workload.add_argument("--container-aliases", action="store_true", help="Measure service alias resolution and reference rewriting.")
    workload.add_argument("--container-inheritance", action="store_true", help="Measure the child definition compiler pass.")
    workload.add_argument("--container-export", action="store_true", help="Measure container field selection and serialization.")
    workload.add_argument("--container-calls", action="store_true", help="Measure service definition method calls.")
    workload.add_argument("--container-escaping", action="store_true", help="Measure escaping and unescaping of container values.")
    workload.add_argument("--container-parameters", action="store_true", help="Measure compiler parameter resolution.")
    workload.add_argument("--container-factory", action="store_true", help="Measure service factories and type discovery.")
    workload.add_argument("--container-tagged-reset", action="store_true", help="Measure tagged reset methods.")
    workload.add_argument("--container-locator", action="store_true", help="Measure generated service locators.")
    workload.add_argument("--container-reset", action="store_true", help="Measure service reset and shutdown.")
    workload.add_argument("--container-recovery", action="store_true", help="Measure service cycles and cleanup after a failure.")
    workload.add_argument("--container-service", action="store_true", help="Measure container service retrieval.")
    workload.add_argument("--container-availability", action="store_true", help="Measure container availability checks.")
    workload.add_argument("--kernel-exception-status", action="store_true", help="Measure handled exceptions.")
    workload.add_argument("--kernel-resolver-chain", action="store_true", help="Measure the controller resolver chain.")
    workload.add_argument("--kernel-named-arguments", action="store_true", help="Measure named event arguments.")
    workload.add_argument("--kernel-metadata", action="store_true", help="Measure argument metadata creation.")
    workload.add_argument("--kernel-arguments", action="store_true", help="Measure argument resolution.")
    parser.add_argument("--report-only", action="store_true", help="Report slower medians without failing the run.")
    parser.add_argument("--preload-compiler", action="store_true", help="Preload the container and standard passes for runtime, compiler and dumper comparisons.")
    args = parser.parse_args()
    if args.preload_compiler and not (args.container_availability or args.container_service or args.container_recovery or args.container_locator or args.container_factory or args.container_decorator_transfer or args.container_behavior_tags or args.container_resettable_pass or args.container_service_tag_names or args.container_listed_service_ids or args.container_bulk_definitions or args.container_alias_imports or args.container_definition_imports or args.container_tracked_definitions or args.container_compile_finalization or args.container_tagged_references or args.container_graph_cleanup or args.container_graph_aliases or args.container_reference_analysis or args.container_processor_types or args.container_placeholder_values or args.container_decorator_stacks or args.container_autowire_inline or args.container_extension_passes or args.container_extension_merge or args.container_runtime_resolution or args.container_runtime_withers or args.container_constructor_keys or args.container_runtime_receivers or args.container_runtime_locators or args.container_expression_factories or args.container_expression_dumps or args.container_inline_receivers or args.container_header or args.container_parameter_metadata or args.container_parameter_defaults or args.container_parameter_exports or args.container_parameter_dumps or args.container_class_map_dumps or args.container_env_closure_dumps or args.container_closure_dumps or args.container_iterator_dumps or args.container_locator_dumps or args.container_definition_errors or args.container_private_references or args.container_auto_aliases or args.container_factory_builder_cycles or args.container_callable_services or args.container_tag_decorators or args.container_decorator_attributes):
        parser.error("--preload-compiler requires --container-availability, --container-service, --container-recovery, --container-locator, --container-factory, --container-decorator-transfer, --container-behavior-tags, --container-resettable-pass, --container-service-tag-names, --container-listed-service-ids, --container-bulk-definitions, --container-alias-imports, --container-definition-imports, --container-tracked-definitions, --container-compile-finalization, --container-tagged-references, --container-graph-cleanup, --container-graph-aliases, --container-reference-analysis, --container-processor-types, --container-placeholder-values, --container-decorator-stacks, --container-autowire-inline, --container-decorator-attributes, --container-tag-decorators, --container-callable-services, --container-factory-builder-cycles, --container-auto-aliases, --container-private-references, --container-definition-errors, --container-extension-passes, --container-extension-merge, --container-runtime-resolution, --container-runtime-withers, --container-constructor-keys, --container-runtime-receivers, --container-runtime-locators, --container-expression-factories, --container-locator-dumps, --container-iterator-dumps, --container-closure-dumps, --container-env-closure-dumps, --container-class-map-dumps, --container-parameter-dumps, --container-parameter-exports, --container-parameter-defaults, --container-parameter-metadata, --container-header, --container-expression-dumps or --container-inline-receivers")
    config = args.config_keys or args.config_arrays or args.config_defaults or args.config_values or args.config_resources
    if args.kernel_controllers:
        cases, script = CONTROLLER_CASES, "kernel-controllers.php"
    elif args.kernel_optional_arguments:
        cases, script = OPTIONAL_ARGUMENT_CASES, "kernel-optional-arguments.php"
    elif args.config_resources:
        cases, script = CONFIG_RESOURCE_CASES, "config-resources.php"
    elif args.config_values:
        cases, script = CONFIG_VALUE_CASES, "config-values.php"
    elif args.config_defaults:
        cases, script = CONFIG_DEFAULT_CASES, "config-defaults.php"
    elif args.config_arrays:
        cases, script = CONFIG_ARRAY_CASES, "config-arrays.php"
    elif args.config_keys:
        cases, script = CONFIG_KEY_CASES, "config-keys.php"
    elif args.container_dumper_text:
        cases, script = DUMPER_TEXT_CASES, "di-dumper-text.php"
    elif args.container_reference_roots:
        cases, script = REFERENCE_ROOTS_CASES, "di-reference-roots.php"
    elif args.container_dynamic_factories:
        cases, script = DYNAMIC_FACTORIES_CASES, "di-dynamic-factories.php"
    elif args.container_special_factories:
        cases, script = SPECIAL_FACTORIES_CASES, "di-special-factories.php"
    elif args.container_function_calls:
        cases, script = FUNCTION_CALLS_CASES, "di-function-calls.php"
    elif args.container_simple_roots:
        cases, script = SIMPLE_ROOTS_CASES, "di-simple-roots.php"
    elif args.container_relative_paths:
        cases, script = RELATIVE_PATHS_CASES, "di-relative-paths.php"
    elif args.container_instance_statements:
        cases, script = INSTANCE_STATEMENTS_CASES, "di-instance-statements.php"
    elif args.container_reference_cycles:
        cases, script = REFERENCE_CYCLES_CASES, "di-reference-cycles.php"
    elif args.container_decorator_transfer:
        cases, script = DECORATOR_TRANSFER_CASES, "di-decorator-transfer.php"
    elif args.container_behavior_tags:
        cases, script = BEHAVIOR_TAG_CASES, "di-behavior-tags.php"
    elif args.container_resettable_pass:
        cases, script = RESETTABLE_PASS_CASES, "di-resettable-pass.php"
    elif args.container_service_tag_names:
        cases, script = SERVICE_TAG_NAME_CASES, "di-service-tag-names.php"
    elif args.container_listed_service_ids:
        cases, script = LISTED_SERVICE_ID_CASES, "di-listed-service-ids.php"
    elif args.container_bulk_definitions:
        cases, script = BULK_DEFINITION_CASES, "di-bulk-definitions.php"
    elif args.container_alias_imports:
        cases, script = ALIAS_IMPORT_CASES, "di-alias-imports.php"
    elif args.container_definition_imports:
        cases, script = DEFINITION_IMPORT_CASES, "di-definition-imports.php"
    elif args.container_tracked_definitions:
        cases, script = TRACKED_DEFINITION_CASES, "di-tracked-definitions.php"
    elif args.container_compile_finalization:
        cases, script = COMPILE_FINALIZATION_CASES, "di-compile-finalization.php"
    elif args.container_tagged_references:
        cases, script = TAGGED_REFERENCES_CASES, "di-tagged-references.php"
    elif args.container_graph_cleanup:
        cases, script = GRAPH_CLEANUP_CASES, "di-graph-cleanup.php"
    elif args.container_graph_aliases:
        cases, script = GRAPH_ALIASES_CASES, "di-graph-aliases.php"
    elif args.container_reference_analysis:
        cases, script = REFERENCE_ANALYSIS_CASES, "di-reference-analysis.php"
    elif args.container_unused_definitions:
        cases, script = UNUSED_DEFINITIONS_CASES, "di-unused-definitions.php"
    elif args.container_alias_replacement:
        cases, script = ALIAS_REPLACEMENT_CASES, "di-alias-replacement.php"
    elif args.container_required_references:
        cases, script = REQUIRED_REFERENCES_CASES, "di-required-references.php"
    elif args.container_inline_services:
        cases, script = INLINE_SERVICES_CASES, "di-inline-services.php"
    elif args.container_service_subscribers:
        cases, script = SERVICE_SUBSCRIBERS_CASES, "di-service-subscribers.php"
    elif args.container_subscriber_registration:
        cases, script = SUBSCRIBER_REGISTRATION_CASES, "di-subscriber-registration.php"
    elif args.container_hot_path:
        cases, script = HOT_PATH_CASES, "di-hot-path.php"
    elif args.container_no_preload:
        cases, script = NO_PRELOAD_CASES, "di-no-preload.php"
    elif args.container_tagged_iterators:
        cases, script = TAGGED_ITERATORS_CASES, "di-tagged-iterators.php"
    elif args.container_tagged_class_maps:
        cases, script = TAGGED_CLASS_MAPS_CASES, "di-tagged-class-maps.php"
    elif args.container_parameter_resolution:
        cases, script = PARAMETER_RESOLUTION_CASES, "di-parameter-resolution.php"
    elif args.container_extension_passes:
        cases, script = EXTENSION_PASS_CASES, "di-extension-passes.php"
    elif args.container_extension_merge:
        cases, script = EXTENSION_MERGE_CASES, "di-extension-merge.php"
    elif args.container_runtime_resolution:
        cases, script = RUNTIME_RESOLUTION_CASES, "di-runtime-resolution.php"
    elif args.container_runtime_withers:
        cases, script = RUNTIME_WITHERS_CASES, "di-runtime-withers.php"
    elif args.container_constructor_keys:
        cases, script = CONSTRUCTOR_KEYS_CASES, "di-constructor-keys.php"
    elif args.container_runtime_receivers:
        cases, script = RUNTIME_RECEIVER_CASES, "di-runtime-receivers.php"
    elif args.container_runtime_locators:
        cases, script = RUNTIME_LOCATOR_CASES, "di-runtime-locators.php"
    elif args.container_expression_factories:
        cases, script = EXPRESSION_FACTORY_CASES, "di-expression-factories.php"
    elif args.container_locator_dumps:
        cases, script = LOCATOR_DUMP_CASES, "di-locator-dumps.php"
    elif args.container_iterator_dumps:
        cases, script = ITERATOR_DUMP_CASES, "di-deferred-dumps.php"
    elif args.container_closure_dumps:
        cases, script = CLOSURE_DUMP_CASES, "di-closure-dumps.php"
    elif args.container_env_closure_dumps:
        cases, script = ENV_CLOSURE_DUMP_CASES, "di-env-closure-dumps.php"
    elif args.container_class_map_dumps:
        cases, script = CLASS_MAP_DUMP_CASES, "di-class-map-dumps.php"
    elif args.container_parameter_dumps:
        cases, script = PARAMETER_DUMP_CASES, "di-parameter-dumps.php"
    elif args.container_parameter_exports:
        cases, script = PARAMETER_EXPORT_CASES, "di-parameter-exports.php"
    elif args.container_parameter_defaults:
        cases, script = PARAMETER_DEFAULT_CASES, "di-parameter-defaults.php"
    elif args.container_parameter_metadata:
        cases, script = PARAMETER_METADATA_CASES, "di-parameter-metadata.php"
    elif args.container_header:
        cases, script = CONTAINER_HEADER_CASES, "di-container-header.php"
    elif args.container_inline_receivers:
        cases, script = INLINE_RECEIVER_CASES, "di-inline-receivers.php"
    elif args.container_expression_dumps:
        cases, script = EXPRESSION_DUMP_CASES, "di-expression-dumps.php"
    elif args.container_definition_errors:
        cases, script = DEFINITION_ERROR_CASES, "di-definition-errors.php"
    elif args.container_private_references:
        cases, script = PRIVATE_REFERENCE_CASES, "di-private-references.php"
    elif args.container_auto_aliases:
        cases, script = AUTO_ALIAS_CASES, "di-auto-aliases.php"
    elif args.container_factory_builder_cycles:
        cases, script = FACTORY_BUILDER_CASES, "di-factory-builder-cycles.php"
    elif args.container_callable_services:
        cases, script = CALLABLE_SERVICE_CASES, "di-callable-services.php"
    elif args.container_tag_decorators:
        cases, script = TAG_DECORATOR_CASES, "di-tag-decorators.php"
    elif args.container_decorator_attributes:
        cases, script = DECORATOR_ATTRIBUTE_CASES, "di-decorator-attributes.php"
    elif args.container_autowire_inline:
        cases, script = AUTOWIRE_INLINE_CASES, "di-autowire-inline.php"
    elif args.container_decorator_stacks:
        cases, script = DECORATOR_STACK_CASES, "di-decorator-stacks.php"
    elif args.container_placeholder_values:
        cases, script = PLACEHOLDER_VALUE_CASES, "di-placeholder-values.php"
    elif args.container_processor_types:
        cases, script = PROCESSOR_TYPE_CASES, "di-processor-types.php"
    elif args.container_missing_dependencies:
        cases, script = MISSING_DEPENDENCY_CASES, "di-missing-dependencies.php"
    elif args.container_removals:
        cases, script = REMOVAL_CASES, "di-removal-passes.php"
    elif args.container_lazy_proxy:
        cases, script = LAZY_PROXY_CASES, "di-lazy-proxy.php"
    elif args.container_required_members:
        cases, script = REQUIRED_MEMBERS_CASES, "di-required-members.php"
    elif args.container_service_classes:
        cases, script = SERVICE_CLASSES_CASES, "di-service-classes.php"
    elif args.container_instance_sharing:
        cases, script = INSTANCE_SHARING_CASES, "di-instance-sharing.php"
    elif args.container_proxy_candidates:
        cases, script = PROXY_CANDIDATES_CASES, "di-proxy-candidates.php"
    elif args.container_service_includes:
        cases, script = SERVICE_INCLUDES_CASES, "di-service-includes.php"
    elif args.container_preload_classes:
        cases, script = PRELOAD_CLASSES_CASES, "di-preload-classes.php"
    elif args.container_factory_tables:
        cases, script = FACTORY_TABLES_CASES, "di-factory-tables.php"
    elif args.container_service_headers:
        cases, script = SERVICE_HEADERS_CASES, "di-service-headers.php"
    elif args.container_proxy_factories:
        cases, script = PROXY_FACTORIES_CASES, "di-proxy-factories.php"
    elif args.container_unshared_factories:
        cases, script = UNSHARED_FACTORIES_CASES, "di-unshared-factories.php"
    elif args.container_service_accessors:
        cases, script = SERVICE_ACCESSORS_CASES, "di-service-accessors.php"
    elif args.container_service_blocks:
        cases, script = SERVICE_BLOCKS_CASES, "di-service-blocks.php"
    elif args.container_circular_services:
        cases, script = CIRCULAR_SERVICES_CASES, "di-circular-services.php"
    elif args.container_object_factories:
        cases, script = OBJECT_FACTORIES_CASES, "di-object-factories.php"
    elif args.container_service_conditionals:
        cases, script = SERVICE_CONDITIONALS_CASES, "di-service-conditionals.php"
    elif args.container_service_setup:
        cases, script = SERVICE_SETUP_CASES, "di-service-setup.php"
    elif args.container_instance_expressions:
        cases, script = INSTANCE_EXPRESSIONS_CASES, "di-instance-expressions.php"
    elif args.container_constructor_arguments:
        cases, script = CONSTRUCTOR_ARGUMENTS_CASES, "di-constructor-arguments.php"
    elif args.container_service_calls:
        cases, script = SERVICE_CALLS_CASES, "di-service-calls.php"
    elif args.container_inline_variables:
        cases, script = INLINE_VARIABLES_CASES, "di-inline-variables.php"
    elif args.container_inline_graph:
        cases, script = INLINE_GRAPH_CASES, "di-inline-graph.php"
    elif args.container_literal_class:
        cases, script = LITERAL_CLASS_CASES, "di-literal-class.php"
    elif args.container_trivial_instance:
        cases, script = TRIVIAL_INSTANCE_CASES, "di-trivial-instance.php"
    elif args.container_service_ids:
        cases, script = SERVICE_ID_CASES, "di-service-ids.php"
    elif args.container_factory_maps:
        cases, script = FACTORY_MAP_CASES, "di-factory-maps.php"
    elif args.container_maps:
        cases, script = CONTAINER_MAP_CASES, "di-container-maps.php"
    elif args.container_inherited_methods:
        cases, script = INHERITED_METHOD_CASES, "di-inherited-methods.php"
    elif args.container_dumper_names:
        cases, script = DUMPER_NAME_CASES, "di-dumper-names.php"
    elif args.container_order_constraints:
        cases, script = ORDER_CONSTRAINT_CASES, "di-order-constraints.php"
    elif args.container_tagged_order:
        cases, script = TAGGED_ORDER_CASES, "di-tagged-order.php"
    elif args.container_tagged_services:
        cases, script = TAGGED_SERVICE_CASES, "di-tagged-services.php"
    elif args.container_decorator_order:
        cases, script = DECORATOR_ORDER_CASES, "di-decorator-order.php"
    elif args.container_locator_tags:
        cases, script = LOCATOR_TAG_CASES, "di-locator-tags.php"
    elif args.container_service_bindings:
        cases, script = SERVICE_BINDING_CASES, "di-service-bindings.php"
    elif args.container_named_arguments:
        cases, script = DEFINITION_ARGUMENT_CASES, "di-named-arguments.php"
    elif args.container_factory_class:
        cases, script = FACTORY_CLASS_CASES, "di-factory-class.php"
    elif args.container_class_resolution:
        cases, script = CLASS_RESOLUTION_CASES, "di-class-resolution.php"
    elif args.container_build_parameters:
        cases, script = BUILD_PARAMETER_CASES, "di-build-parameters.php"
    elif args.container_pass_resources:
        cases, script = PASS_RESOURCE_CASES, "di-pass-resources.php"
    elif args.container_compiler_order:
        cases, script = COMPILER_ORDER_CASES, "di-compiler-order.php"
    elif args.container_argument_validity:
        cases, script = ARGUMENT_VALIDITY_CASES, "di-argument-validity.php"
    elif args.container_reference_validity:
        cases, script = REFERENCE_VALIDITY_CASES, "di-reference-validity.php"
    elif args.container_definition_validity:
        cases, script = DEFINITION_VALIDITY_CASES, "di-definition-validity.php"
    elif args.container_attribute_targets:
        cases, script = ATTRIBUTE_TARGET_CASES, "di-attribute-targets.php"
    elif args.container_autoconfiguration:
        cases, script = AUTOCONFIGURATION_CASES, "di-autoconfiguration.php"
    elif args.container_autowiring:
        cases, script = AUTOWIRING_CASES, "di-autowiring.php"
    elif args.container_invalid:
        cases, script = INVALID_CASES, "container-invalid.php"
    elif args.container_aliases:
        cases, script = ALIAS_CASES, "container-aliases.php"
    elif args.container_inheritance:
        cases, script = INHERITANCE_CASES, "container-inheritance.php"
    elif args.container_export:
        cases, script = EXPORT_CASES, "container-export.php"
    elif args.container_calls:
        cases, script = CALL_CASES, "container-calls.php"
    elif args.container_escaping:
        cases, script = ESCAPE_CASES, "container-escaping.php"
    elif args.container_parameters:
        cases, script = PARAMETER_CASES, "container-parameters.php"
    elif args.container_factory:
        cases, script = FACTORY_CASES, "container-factory.php"
    elif args.container_tagged_reset:
        cases, script = TAGGED_RESET_CASES, "container-tagged-reset.php"
    elif args.container_locator:
        cases, script = LOCATOR_CASES, "container-locator.php"
    elif args.container_reset:
        cases, script = RESET_CASES, "container-reset.php"
    elif args.container_recovery:
        cases, script = RECOVERY_CASES, "container-recovery.php"
    elif args.container_service:
        cases, script = SERVICE_CASES, "container-service.php"
    elif args.container_availability:
        cases, script = CONTAINER_CASES, "container-availability.php"
    elif args.kernel_exception_status:
        cases, script = EXCEPTION_STATUS_CASES, "kernel-exception-status.php"
    elif args.kernel_resolver_chain:
        cases, script = RESOLVER_CHAIN_CASES, "kernel-resolver-chain.php"
    elif args.kernel_named_arguments:
        cases, script = NAMED_ARGUMENT_CASES, "kernel-named-arguments.php"
    elif args.kernel_metadata:
        cases, script = METADATA_CASES, "kernel-metadata.php"
    elif args.kernel_arguments:
        cases, script = ARGUMENT_CASES, "kernel-arguments.php"
    elif args.kernel_events:
        cases, script = KERNEL_CASES, "kernel-events.php"
    else:
        cases, script = JSON_CASES, "json-controller.php"
    args.extension = args.extension.resolve(strict=True)
    if args.rounds < 3 or args.iterations < 1:
        parser.error("Use at least three rounds and one timed operation.")

    # Use the component runner for identical PHP options and timing validation.
    spec = importlib.util.spec_from_file_location("http_bench", Path(__file__).with_name("benchmark-http-foundation.py"))
    bench = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(bench)
    commit = json.loads((ROOT / "rust/baseline.json").read_text())["commit"]
    container = (
        args.container_availability or args.container_service or args.container_recovery
        or args.container_reset or args.container_locator or args.container_tagged_reset or args.container_factory
        or args.container_parameters or args.container_escaping or args.container_calls
        or args.container_export or args.container_inheritance or args.container_aliases or args.container_invalid
        or args.container_autowiring or args.container_autoconfiguration
        or args.container_attribute_targets or args.container_definition_validity
        or args.container_reference_validity
        or args.container_argument_validity
        or args.container_pass_resources
        or args.container_compiler_order
        or args.container_build_parameters
        or args.container_class_resolution
        or args.container_factory_class
        or args.container_named_arguments
        or args.container_service_bindings
        or args.container_locator_tags
        or args.container_decorator_order
        or args.container_tagged_services
        or args.container_tagged_order
        or args.container_order_constraints
        or args.container_dumper_names
        or args.container_inherited_methods
        or args.container_maps
        or args.container_factory_maps
        or args.container_service_ids
        or args.container_trivial_instance
        or args.container_literal_class
        or args.container_inline_graph
        or args.container_inline_variables
        or args.container_service_calls
        or args.container_constructor_arguments
        or args.container_instance_expressions
        or args.container_service_setup
        or args.container_service_conditionals
        or args.container_object_factories
        or args.container_circular_services
        or args.container_service_blocks
        or args.container_service_accessors
        or args.container_dumper_text
        or args.container_reference_roots
        or args.container_dynamic_factories
        or args.container_special_factories
        or args.container_function_calls
        or args.container_simple_roots
        or args.container_relative_paths
        or args.container_instance_statements
        or args.container_reference_cycles
        or args.container_decorator_transfer
        or args.container_behavior_tags
        or args.container_resettable_pass
        or args.container_service_tag_names
        or args.container_listed_service_ids
        or args.container_bulk_definitions
        or args.container_alias_imports
        or args.container_definition_imports
        or args.container_tracked_definitions
        or args.container_compile_finalization
        or args.container_tagged_references
        or args.container_graph_cleanup
        or args.container_graph_aliases
        or args.container_reference_analysis
        or args.container_unused_definitions
        or args.container_alias_replacement
        or args.container_required_references
        or args.container_inline_services
        or args.container_service_subscribers
        or args.container_subscriber_registration
        or args.container_hot_path
        or args.container_no_preload
        or args.container_tagged_iterators
        or args.container_tagged_class_maps
        or args.container_parameter_resolution
        or args.container_extension_passes
        or args.container_extension_merge
        or args.container_runtime_resolution
        or args.container_runtime_withers
        or args.container_constructor_keys
        or args.container_runtime_receivers
        or args.container_runtime_locators
        or args.container_expression_factories
        or args.container_expression_dumps
        or args.container_inline_receivers
        or args.container_header
        or args.container_parameter_metadata
        or args.container_parameter_defaults
        or args.container_parameter_exports
        or args.container_parameter_dumps
        or args.container_class_map_dumps
        or args.container_env_closure_dumps
        or args.container_closure_dumps
        or args.container_iterator_dumps
        or args.container_locator_dumps
        or args.container_definition_errors
        or args.container_private_references
        or args.container_auto_aliases
        or args.container_factory_builder_cycles
        or args.container_callable_services
        or args.container_tag_decorators
        or args.container_decorator_attributes
        or args.container_autowire_inline
        or args.container_decorator_stacks
        or args.container_placeholder_values
        or args.container_processor_types
        or args.container_missing_dependencies
        or args.container_removals
        or args.container_lazy_proxy
        or args.container_required_members
        or args.container_service_classes
        or args.container_instance_sharing
        or args.container_proxy_candidates
        or args.container_service_includes
        or args.container_preload_classes
        or args.container_factory_tables
        or args.container_service_headers
        or args.container_proxy_factories
        or args.container_unshared_factories
    )
    samples = {"php": [], "rust": []}
    with tempfile.TemporaryDirectory(prefix="symfony-json-reference-") as tmp:
        reference = Path(tmp).resolve()
        # Pin the complete request path, including the kernel and router loaded by Composer.
        components = ("EventDispatcher", "HttpFoundation", "HttpKernel", "Routing")
        tracked_sources = args.container_pass_resources or args.container_processor_types or args.container_placeholder_values or args.container_decorator_stacks or args.container_autowire_inline or args.container_extension_passes or args.container_extension_merge or args.container_runtime_resolution or args.container_runtime_withers or args.container_constructor_keys or args.container_runtime_receivers or args.container_runtime_locators or args.container_expression_factories or args.container_expression_dumps or args.container_inline_receivers or args.container_header or args.container_parameter_metadata or args.container_parameter_defaults or args.container_parameter_exports or args.container_parameter_dumps or args.container_class_map_dumps or args.container_env_closure_dumps or args.container_closure_dumps or args.container_iterator_dumps or args.container_locator_dumps or args.container_definition_errors or args.container_private_references or args.container_auto_aliases or args.container_factory_builder_cycles or args.container_callable_services or args.container_tag_decorators or args.container_decorator_attributes
        if tracked_sources:
            components = ("DependencyInjection", "Config")
            if args.container_expression_factories or args.container_expression_dumps:
                components += ("ExpressionLanguage", "Cache")
        elif container:
            components = ("DependencyInjection",)
        elif config:
            components = ("Config",)
        source = [f"{commit}:{COMPONENTS}", *components]
        if tracked_sources:
            # Archiving a tree stamps every file with the current time. A commit
            # retains its timestamp, so FileResource sees installed sources on both sides.
            source = [commit, "--", *(str(COMPONENTS / name) for name in components)]
        with tempfile.TemporaryFile() as archive:
            subprocess.run(["git", "archive", "--format=tar", *source],
                           cwd=ROOT, stdout=archive, check=True)
            archive.seek(0)
            subprocess.run(["tar", "-xf", "-"], cwd=reference, stdin=archive, check=True)
        if tracked_sources:
            reference = reference / COMPONENTS
        for component in components:
            if not (reference / component / "composer.json").is_file():
                raise RuntimeError(f"Incomplete PHP reference for {component}")
        preload = None
        if args.preload_compiler:
            # Resolve the same DI sources at startup and during the measured request.
            preload = reference / "preload.php"
            preload.write_text(r"""<?php
$loader = require getcwd().'/rust/test-runtime/vendor/autoload.php';
if (!extension_loaded('symfony_rust')) {
    $loader->addPsr4('Symfony\\Component\\', __DIR__, true);
}
require getcwd().'/rust/preload/di-compiler.php';
""")
            if args.container_expression_dumps or args.container_inline_receivers:
                with preload.open("a") as stream:
                    stream.write("require getcwd().'/rust/preload/di-dumper.php';\n")
        for index in range(args.rounds):
            for mode in (("rust", "php") if index % 2 else ("php", "rust")):
                directory = reference if mode == "php" else ROOT / COMPONENTS
                row, _ = bench.collect(args, mode, directory, [(script, len(cases))], None, preload=preload)
                if list(row) != cases:
                    raise ValueError(f"Unexpected {mode} controller cases")
                samples[mode].append(row)

    if args.json:
        args.json.write_text(json.dumps({"reference": commit, "iterations": args.iterations,
                                        **({"preload_compiler": True} if args.preload_compiler else {}),
                                        "samples": samples}, indent=2) + "\n")
    resolution = (
        args.kernel_controllers or args.kernel_arguments or args.kernel_metadata
        or args.kernel_optional_arguments or args.kernel_named_arguments or args.kernel_resolver_chain
    )
    unit = "lookups" if container else "resolutions" if resolution else "requests"
    if (args.container_class_resolution or args.container_factory_class or args.container_named_arguments
            or args.container_service_bindings or args.container_locator_tags or args.container_decorator_order):
        unit = f"passes ({max(10, args.iterations // 32)} medium and {max(10, args.iterations // 256)} large)"
    elif args.container_dumper_text:
        unit = "parameter interpolation and complete dumps with 4, 64 and 256 public services"
    elif args.container_reference_roots:
        unit = "reference roots and complete dumps with 4, 64 and 256 public services"
    elif args.container_dynamic_factories:
        unit = "dynamic factories and complete dumps with 4, 64 and 256 public services"
    elif args.container_special_factories:
        unit = "special factories and complete dumps with 4, 64 and 256 public services"
    elif args.container_function_calls:
        unit = "function calls and complete dumps with 4, 64 and 256 public services"
    elif args.container_simple_roots:
        unit = "simple roots and complete dumps with 4, 64 and 256 public services"
    elif args.container_relative_paths:
        unit = "relative paths and complete dumps with 4, 64 and 256 public services"
    elif args.container_instance_statements:
        unit = "instance statements and complete dumps with 4, 64 and 256 public services"
    elif args.container_reference_cycles:
        unit = "reference graph traversals and compilations with 4, 64 and 256 consumers"
    elif args.container_decorator_transfer:
        unit = "transferring tags in DecoratorServicePass with up to 1024 names"
    elif args.container_behavior_tags:
        unit = "merging behavior tags for bundles with 0 to 1024 additions"
    elif args.container_resettable_pass:
        unit = "compiling reset methods for 1 to 1024 definitions"
    elif args.container_service_tag_names:
        unit = "listing all and unused tag names for 0 to 1024 definitions"
    elif args.container_listed_service_ids:
        unit = "listing service IDs in builders and runtime containers"
    elif args.container_bulk_definitions:
        unit = "adding, resetting and compiling 4, 64, 256 and 1024 service definitions"
    elif args.container_alias_imports:
        unit = "importing aliases and full compilation with 4, 64, 256 and 1024 aliases"
    elif args.container_definition_imports:
        unit = "merging service definitions and full compilation with 4, 64, 256 and 1024 definitions"
    elif args.container_tracked_definitions:
        unit = "lazy service resource tracking and full compilation with 4, 64, 256 and 1024 definitions"
    elif args.container_compile_finalization:
        unit = "final service visibility and full compilation with 4, 64 and 256 services"
    elif args.container_tagged_references:
        unit = "tagged iterators with 1, 4, 64 and 256 services and full compilation"
    elif args.container_graph_cleanup:
        unit = "service graph cleanup with 1, 4, 64 and 256 source nodes"
    elif args.container_graph_aliases:
        unit = "service graph passes with 1, 4, 64 and 256 aliases"
    elif args.container_reference_analysis:
        unit = "service reference analyses and compilations with 4, 64 and 256 consumers"
    elif args.container_unused_definitions:
        unit = "unused service removal passes and compilations with 4, 64 and 256 consumers"
    elif args.container_alias_replacement:
        unit = "alias replacement passes and compilations with 4, 64 and 256 consumers"
    elif args.container_required_references:
        unit = "required reference passes and compilations with 4, 64 and 256 consumers"
    elif args.container_inline_services:
        unit = "service inlining passes and compilations with 4, 64 and 256 consumers"
    elif args.container_service_subscribers:
        unit = "service subscriber resolution passes and compilations with 4, 64 and 256 consumers"
    elif args.container_subscriber_registration:
        unit = "work units (registration with 4, 32 and 128 definitions, compilation with 4, 64 and 256 consumers)"
    elif args.container_hot_path:
        unit = "work units (hot path with 4, 64 and 512 definitions, compilation with 4, 64 and 256 consumers)"
    elif args.container_no_preload:
        unit = "work units (preload exclusions with 4, 64 and 512 definitions, compilation with 4, 64 and 256 consumers)"
    elif args.container_tagged_iterators:
        unit = "work units (tagged iterators with 4, 64 and 512 definitions, compilation with 4, 64 and 256 consumers)"
    elif args.container_tagged_class_maps:
        unit = "work units (tagged class maps with 4, 64 and 512 definitions, compilation with 4, 64 and 256 consumers)"
    elif args.container_parameter_resolution:
        unit = "work units (parameter resolution and compilation with 4, 64 and 256 definitions)"
    elif args.container_extension_passes:
        unit = "registered extensions"
    elif args.container_extension_merge:
        unit = "initial services"
    elif args.container_runtime_resolution:
        unit = "arguments"
    elif args.container_runtime_withers:
        unit = "method calls"
    elif args.container_constructor_keys:
        unit = "constructor arguments"
    elif args.container_runtime_receivers:
        unit = "service creations"
    elif args.container_runtime_locators:
        unit = "locator arguments"
    elif args.container_expression_factories:
        unit = "expression factories"
    elif args.container_locator_dumps:
        unit = "locator and container dumps"
    elif args.container_iterator_dumps:
        unit = "iterator and container dumps"
    elif args.container_closure_dumps:
        unit = "closure and container dumps"
    elif args.container_env_closure_dumps:
        unit = "environment closure and container dumps"
    elif args.container_class_map_dumps:
        unit = "class map, array and container dumps"
    elif args.container_parameter_dumps:
        unit = "parameter and container dumps"
    elif args.container_parameter_exports:
        unit = "parameter exports and container dumps"
    elif args.container_parameter_defaults:
        unit = "parameter defaults and container dumps"
    elif args.container_parameter_metadata:
        unit = "parameter metadata and container dumps"
    elif args.container_header:
        unit = "class headers and container dumps"
    elif args.container_inline_receivers:
        unit = "inline factory receivers and container dumps"
    elif args.container_expression_dumps:
        unit = "expression factories and container dumps"
    elif args.container_definition_errors:
        unit = "consumers (definition errors)"
    elif args.container_private_references:
        unit = "consumers (private service references)"
    elif args.container_auto_aliases:
        unit = "services (automatic alias resolution)"
    elif args.container_factory_builder_cycles:
        unit = "products (factory builder checks and cycle paths)"
    elif args.container_callable_services:
        unit = "services (discovery, registration and both callable passes)"
    elif args.container_tag_decorators:
        unit = "targets (plain, ignored, nullable, scalar, ordered, repeated, nested and reference)"
    elif args.container_decorator_attributes:
        unit = "services (plain, ignored, autowired, single, ordered, multiple, tagged and mixed)"
    elif args.container_autowire_inline:
        unit = "services (plain, autowired, supplied, named, setters, annotated, child and nested)"
    elif args.container_decorator_stacks:
        unit = "work units (ordinary services and flat, referenced or nested decorator stacks)"
    elif args.container_placeholder_values:
        unit = "work units (raw, typed, defaulted, nested and mixed placeholders)"
    elif args.container_processor_types:
        unit = "work units (processor type declarations and full compilation)"
    elif args.container_missing_dependencies:
        unit = "work units (conditional services and compilation with 4, 64 and 256 definitions)"
    elif args.container_removals:
        unit = "work units (removal passes and compilation with 4, 64 and 256 entries per pass)"
    elif args.container_lazy_proxy:
        unit = "work units (lazy proxies and compilation with 4, 64 and 256 consumers)"
    elif args.container_required_members:
        unit = "work units (required methods and properties and compilation with 4, 64 and 256 definitions)"
    elif args.container_service_classes:
        unit = "service class exports and complete dumps with 4, 64 and 256 public services"
    elif args.container_instance_sharing:
        unit = "instance sharing and complete dumps with 4, 64 and 256 public services"
    elif args.container_proxy_candidates:
        unit = "proxy candidates and complete dumps with 4, 64 and 256 public services"
    elif args.container_service_includes:
        unit = "service includes and complete dumps with 4, 64 and 256 public services"
    elif args.container_preload_classes:
        unit = "preload classes and complete dumps with 4, 64 and 256 public services"
    elif args.container_factory_tables:
        unit = "constructor tables and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_service_headers:
        unit = "service headers and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_proxy_factories:
        unit = "proxy factories and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_unshared_factories:
        unit = "unshared factories and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_service_accessors:
        unit = "service accessors and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_service_blocks:
        unit = "service blocks and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_circular_services:
        unit = "circular services and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_object_factories:
        unit = "object factories and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_service_conditionals:
        unit = "optional service conditions and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_service_setup:
        unit = "service setup and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_instance_expressions:
        unit = "instance expressions and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_constructor_arguments:
        unit = "constructor arguments and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_service_calls:
        unit = "service call expressions and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_inline_variables:
        unit = "temporary variables and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_inline_graph:
        unit = "inline definitions, references and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_literal_class:
        unit = "literal class names and complete dumps with 1, 4, 64 and 256 public services"
    elif args.container_trivial_instance:
        unit = "constructor decisions and complete dumps with 1, 4, 64 and 256 private services"
    elif args.container_service_ids:
        unit = "service ID tables and complete dumps with 1, 4, 64 and 256 services"
    elif args.container_factory_maps:
        unit = "factory maps and complete dumps with 1, 4, 64 and 256 services"
    elif args.container_maps:
        unit = f"alias maps ({max(1, args.iterations // 8)} small and {max(1, args.iterations // 64)} large dumps)"
    elif args.container_inherited_methods:
        unit = f"method tables ({max(1, args.iterations // 8)} small and {max(1, args.iterations // 64)} large dumps)"
    elif args.container_dumper_names:
        unit = f"batches of 64 ({max(1, args.iterations // 4)} collision batches and {max(1, args.iterations // 64)} full dumps)"
    elif args.container_order_constraints or args.container_tagged_order:
        unit = f"queries ({max(10, args.iterations // 8)} medium and {max(10, args.iterations // 64)} large)"
    elif args.container_build_parameters:
        unit = f"passes ({max(2, args.iterations // 32)} small batches, {max(2, args.iterations // 1024)} large batches of 32)"
    elif args.container_pass_resources:
        unit = f"iterations ({max(3, args.iterations // 32)} small and {max(3, args.iterations // 128)} large compilations)"
    elif args.container_compiler_order:
        unit = f"compiler schedules ({args.iterations} small schedules, {max(10, args.iterations // 9)} large batches)"
    elif args.container_argument_validity:
        unit = f"argument lists ({max(10, args.iterations // 8)} small passes, {max(10, args.iterations // 128)} batches)"
    elif args.container_reference_validity:
        unit = f"reference sources ({max(10, args.iterations // 8)} small passes, {max(10, args.iterations // 128)} batches)"
    elif args.container_definition_validity:
        unit = f"target definitions ({max(10, args.iterations // 8)} small passes, {max(10, args.iterations // 128)} batches)"
    elif args.container_attribute_targets:
        unit = f"attribute operations ({max(10, args.iterations // 20)} recursive and full passes)"
    elif args.container_autoconfiguration:
        unit = f"autoconfiguration operations ({max(10, args.iterations // 40)} full passes)"
    elif args.container_autowiring:
        unit = f"autowiring lookups ({max(10, args.iterations // 20)} full passes)"
    elif args.config_resources:
        unit = f"tracking operations ({max(10, args.iterations // 10)} reads, {max(10, args.iterations // 100)} writes)"
    elif args.config_values:
        unit = "Config value and prototype calls"
    elif args.config_defaults:
        unit = "Config defaults and finalization calls"
    elif args.config_arrays:
        unit = "Config array operations"
    elif args.config_keys:
        unit = "Config normalizations"
    elif args.container_invalid:
        unit = f"compiler passes ({max(10, args.iterations // 4)} for the wide case)"
    if args.preload_compiler:
        unit += " with compiler preload"
    print(f"PHP reference {commit}, {args.rounds} rounds of {args.iterations} {unit}")
    scale, label = (1, "ns") if resolution or container or config else (1000, "us")
    print(f"{'Case':<16} {'PHP ' + label:>10} {'Rust ' + label:>10} {'Rust/PHP':>10}")
    slower = []
    for case in cases:
        php, rust = [statistics.median(row[case] for row in samples[mode]) / scale for mode in ("php", "rust")]
        print(f"{case:<16} {php:10.2f} {rust:10.2f} {rust/php:10.2f}")
        if rust >= php:
            slower.append(case)
    if slower:
        print("Cases without a measured gain: " + ", ".join(slower))
        return 0 if args.report_only else 1
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except subprocess.CalledProcessError as error:
        sys.exit(f"Benchmark command failed: {error.stdout or ''}{error.stderr or ''}")
