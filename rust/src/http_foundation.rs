mod filter;
mod parameter_bag;

use ext_php_rs::prelude::ModuleBuilder;

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    filter::register(parameter_bag::register(module))
}
