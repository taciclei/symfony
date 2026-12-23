# Rust core work

Read README.md, DEVELOPMENT_PLAN.md and baseline.json before extending the port.
Follow the repository's existing contribution skills.

- Work on EventDispatcher until its component gate is complete, then follow the component order in DEVELOPMENT_PLAN.md.
- Keep every upstream test, fixture and PHPUnit configuration unchanged. Do not edit them even temporarily for negative verification; use additional fixtures under rust/tests or break only the candidate implementation.
- Keep Doctrine, Twig and their bundles in PHP.
- Preserve public and protected Symfony contracts, including inheritance, callback identity, references and exceptions.
- Do not claim a whole component is native when only a slice is implemented.
- Run the complete unchanged suite of the component being ported, in PHP and native modes. Never add a filter or excluded group to make the gate pass.
- Run rust/tools/check-tests.py before and after validation.
- Add native boundary tests under rust/tests without replacing original tests.
- Keep PHP values visible to Zend's garbage collector; avoid hidden persistent Rust ownership of PHP objects.
- Prefix every Cargo command with CC=/usr/bin/cc and use the php-config matching the test PHP binary.
- Do not install the development extension into the user's global php.ini.
- Refresh the affected workloads in `rust/PERFORMANCE.md` using `rust/tools/report-performance.py` after validating a port. Publish the paired measurements with the report and retain slower cases.
- Use isolated commits and the dedicated worktree. Publish to the user's fork only, following the repository's publication rule.
