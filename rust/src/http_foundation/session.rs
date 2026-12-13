mod attribute;

use ext_php_rs::prelude::ModuleBuilder;

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    attribute::register(module)
}
