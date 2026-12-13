mod attribute;
mod cookie;
mod flash;
mod metadata;
mod proxy;
mod runtime;

use ext_php_rs::prelude::ModuleBuilder;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    attribute::register(flash::register(proxy::register(metadata::register(
        runtime::register(cookie::register(module)),
    ))))
}
