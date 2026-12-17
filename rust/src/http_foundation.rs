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
mod matcher;
mod parameter_bag;
mod request;
mod request_stack;
mod response;
mod server_bag;
mod session;
mod uri_signer;

use ext_php_rs::prelude::ModuleBuilder;

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = uri_signer::register(matcher::register(session::register(module)));
    let module = request_stack::register(ip::register(file::register(accept_header::register(
        module,
    ))));
    let module = accept_item::register(header_utils::register(cookie::register(module)));
    response::register(request::register(file_bag::register(server_bag::register(
        headers::register(input_bag::register(filter::register(
            parameter_bag::register(module),
        ))),
    ))))
}
