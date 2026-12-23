use sha2::{Digest, Sha256};
use std::path::Path;

// Zend's disk cache can contain references to native handlers. Include all
// extension sources so two incompatible builds cannot share cached opcodes.
fn fingerprint(path: &Path, hash: &mut Sha256) {
    if path.is_dir() {
        let mut files: Vec<_> = path
            .read_dir()
            .expect("Read extension sources")
            .map(|entry| entry.expect("Read source directory entry").path())
            .collect();
        files.sort();
        for file in files {
            fingerprint(&file, hash);
        }
    } else {
        let bytes = std::fs::read(path).expect("Read build input");
        hash.update(path.as_os_str().as_encoded_bytes());
        hash.update([0]);
        hash.update((bytes.len() as u64).to_le_bytes());
        hash.update(bytes);
    }
}

fn main() {
    let mut hash = Sha256::new();
    for input in ["Cargo.toml", "Cargo.lock", "build.rs", "src"] {
        println!("cargo:rerun-if-changed={input}");
        fingerprint(Path::new(input), &mut hash);
    }
    let out = std::env::var_os("OUT_DIR").expect("Cargo build output directory");
    std::fs::write(Path::new(&out).join("build-id"), hash.finalize()).expect("Write build ID");
    println!("cargo:rerun-if-env-changed=PHP_CONFIG");
    let php_config = std::env::var("PHP_CONFIG").unwrap_or_else(|_| "php-config".into());
    let includes = std::process::Command::new(php_config)
        .arg("--includes")
        .output()
        .expect("Unable to run php-config");
    assert!(includes.status.success(), "php-config --includes failed");
    let mut bridge = cc::Build::new();
    bridge.file("src/zend_bridge.c").warnings_into_errors(true);
    for include in String::from_utf8(includes.stdout)
        .expect("Invalid PHP include paths")
        .split_whitespace()
    {
        if let Some(path) = include.strip_prefix("-I") {
            bridge.flag("-isystem").flag(path);
        }
    }
    // PHP can use system PCRE2 headers outside php-config's include paths.
    // Only the optional Zend cache lookup needs them. Link to PHP as usual.
    println!("cargo:rerun-if-env-changed=PKG_CONFIG_PATH");
    if let Ok(flags) = std::process::Command::new("pkg-config")
        .args(["--cflags-only-I", "libpcre2-8"])
        .output()
        && flags.status.success()
    {
        for arg in String::from_utf8_lossy(&flags.stdout).split_whitespace() {
            if let Some(dir) = arg.strip_prefix("-I") {
                bridge.flag("-isystem").flag(dir);
            }
        }
    }
    bridge.compile("symfony_zend_bridge");
    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("macos") {
        // On Apple Silicon the classic lazy binding table can leave the
        // string pool misaligned when it has an odd number of entries.
        if std::env::var("CARGO_CFG_TARGET_ARCH").as_deref() == Ok("aarch64") {
            println!("cargo:rustc-link-arg=-Wl,-fixup_chains");
        }
        println!("cargo:rustc-link-arg=-undefined");
        println!("cargo:rustc-link-arg=dynamic_lookup");
    }
}
