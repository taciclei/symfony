mod attribute;
mod flash;
mod proxy;
mod runtime;

use ext_php_rs::prelude::ModuleBuilder;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    attribute::register(flash::register(proxy::register(runtime::register(module))))
}
