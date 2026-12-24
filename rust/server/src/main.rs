use std::process::ExitCode;

fn main() -> ExitCode {
    symfony_server::Server::new().run()
}
