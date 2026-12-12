mod cookie;
mod file_bag;
mod filter;
mod headers;
mod input_bag;
mod parameter_bag;
mod request;
mod response;
mod server_bag;

use ext_php_rs::prelude::ModuleBuilder;

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = cookie::register(module);
    response::register(request::register(file_bag::register(server_bag::register(
        headers::register(input_bag::register(filter::register(
            parameter_bag::register(module),
        ))),
    ))))
}
