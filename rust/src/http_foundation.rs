mod accept_header;
mod accept_item;
mod cookie;
mod file;
mod file_bag;
mod filter;
mod header_utils;
mod headers;
mod input_bag;
mod ip;
mod parameter_bag;
mod request;
mod response;
mod server_bag;

use ext_php_rs::prelude::ModuleBuilder;

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = ip::register(file::register(accept_header::register(module)));
    let module = accept_item::register(header_utils::register(cookie::register(module)));
    response::register(request::register(file_bag::register(server_bag::register(
        headers::register(input_bag::register(filter::register(
            parameter_bag::register(module),
        ))),
    ))))
}
