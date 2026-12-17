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
mod pcre;
mod rate_limiter;
mod request;
mod request_stack;
mod response;
mod server_bag;
mod session;
mod uri_signer;
mod url_guard;
mod url_helper;

use ext_php_rs::prelude::ModuleBuilder;

unsafe extern "C" {
    fn symfony_zend_http_startup(module_type: i32, module_number: i32) -> i32;
}

unsafe extern "C" fn reset_resolution(_kind: i32, _number: i32) -> i32 {
    request_stack::reset_stack_resolution();
    url_guard::reset();
    0
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .startup_function(symfony_zend_http_startup)
        .request_startup_function(reset_resolution);
    let module = url_helper::register(uri_signer::register(module));
    let module = matcher::register(rate_limiter::register(session::register(module)));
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
