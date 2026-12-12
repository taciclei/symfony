fn main() {
    println!("cargo:rerun-if-changed=src/zend_bridge.c");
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
    bridge.compile("symfony_zend_bridge");
    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("macos") {
        println!("cargo:rustc-link-arg=-undefined");
        println!("cargo:rustc-link-arg=dynamic_lookup");
    }
}
