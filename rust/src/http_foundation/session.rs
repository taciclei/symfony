mod attribute;
mod flash;

use ext_php_rs::prelude::ModuleBuilder;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    attribute::register(flash::register(module))
}
