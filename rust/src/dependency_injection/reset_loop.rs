//! Visit the services that a container has created and reset each of them.
//! The runtime finds the services and makes the calls.

/// The runtime stopped the loop: it must return without another call.
#[derive(Debug, PartialEq, Eq)]
pub(super) struct Stopped;

pub(super) trait Services {
    type Calls;

    /// Move to the service at this position, and release the previous one.
    /// Return false, without moving, if the container has not created it. An
    /// earlier call can create or remove a service.
    fn select(&mut self, position: usize) -> Result<bool, Stopped>;

    /// All the calls that reset the selected service, or None if the caller
    /// must read the methods itself.
    fn plan(&self, position: usize) -> Option<Self::Calls>;

    /// Make the calls. A failure does not prevent the next ones.
    fn call(&mut self, calls: Self::Calls) -> Result<(), Stopped>;
}

/// Reset the services at these positions. Return the first position whose
/// selected service the caller must reset: none of its methods was called.
pub(super) fn run(
    services: &mut impl Services,
    positions: std::ops::Range<usize>,
) -> Result<Option<usize>, Stopped> {
    for position in positions {
        if services.select(position)? {
            let Some(calls) = services.plan(position) else {
                return Ok(Some(position));
            };
            services.call(calls)?;
        }
    }
    Ok(None)
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The services are numbers. An odd one needs the caller.
    struct Fake {
        entries: Vec<Option<u32>>,
        current: Option<u32>,
        log: Vec<String>,
        stop: Option<u32>,
    }

    impl Services for Fake {
        type Calls = u32;

        fn select(&mut self, position: usize) -> Result<bool, Stopped> {
            let Some(service) = self.entries[position] else {
                return Ok(false);
            };
            if let Some(previous) = self.current.replace(service) {
                self.log.push(format!("release {previous}"));
            }
            Ok(true)
        }

        fn plan(&self, _: usize) -> Option<u32> {
            self.current.filter(|service| service.is_multiple_of(2))
        }

        fn call(&mut self, service: u32) -> Result<(), Stopped> {
            self.log.push(format!("call {service}"));
            if service == 8 {
                self.entries[3] = Some(10);
            }
            if self.stop == Some(service) {
                Err(Stopped)
            } else {
                Ok(())
            }
        }
    }

    fn fake(entries: &[Option<u32>]) -> Fake {
        Fake {
            entries: entries.to_vec(),
            current: None,
            log: Vec::new(),
            stop: None,
        }
    }

    #[test]
    fn missing_services_are_skipped_and_new_ones_are_seen() {
        let mut services = fake(&[None, Some(8), None, None]);
        assert_eq!(run(&mut services, 0..4), Ok(None));
        assert_eq!(services.log, ["call 8", "release 8", "call 10"]);
        // The caller releases the last service.
        assert_eq!(services.current, Some(10));
    }

    #[test]
    fn the_caller_resumes_after_the_service_that_it_reset() {
        let mut services = fake(&[Some(2), Some(3), Some(4)]);
        assert_eq!(run(&mut services, 0..3), Ok(Some(1)));
        assert_eq!(services.current, Some(3));
        assert_eq!(services.log, ["call 2", "release 2"]);
        services.log.clear();
        assert_eq!(run(&mut services, 2..3), Ok(None));
        assert_eq!(services.log, ["release 3", "call 4"]);
    }

    #[test]
    fn nothing_is_called_once_the_runtime_stops() {
        let mut services = fake(&[Some(2), Some(4), Some(6)]);
        services.stop = Some(4);
        assert_eq!(run(&mut services, 0..3), Err(Stopped));
        assert_eq!(services.log, ["call 2", "release 2", "call 4"]);
    }
}
