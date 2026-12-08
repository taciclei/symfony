mod filter;
mod headers;
mod input_bag;
mod parameter_bag;

use ext_php_rs::prelude::ModuleBuilder;

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    headers::register(input_bag::register(filter::register(
        parameter_bag::register(module),
    )))
}
