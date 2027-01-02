<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Static analysis declarations only. The SAPI or the extension provides these functions at runtime.
function headers_send(int $statusCode = 0): void
{
}

function litespeed_finish_request(): bool
{
}

/**
 * @template T of object
 *
 * @param T $event
 *
 * @return T
 */
function symfony_rust_dispatch(array $properties, array $optimized, mixed $dispatcher, mixed $event, mixed $name, mixed $optimize, mixed $call): mixed
{
}

function symfony_rust_call_listeners(mixed &$listeners, array $arguments, bool $stoppable): void
{
}

function symfony_rust_add_listener(mixed &$listeners, mixed $event_name, mixed $listener, int $priority): void
{
}

function symfony_rust_get_listeners(array $properties, mixed $event_name): mixed
{
}

function symfony_rust_has_listeners(array $properties, mixed $event_name, mixed $dispatcher): bool
{
}

function symfony_rust_get_listener_priority(array $properties, mixed $event_name, mixed $needle): ?int
{
}

function symfony_rust_remove_listener(array $properties, mixed $event_name, mixed $needle, mixed $invalidate): void
{
}

function symfony_rust_sort_listeners(array $properties, mixed $event_name): void
{
}

function symfony_rust_sort_priorities(mixed &$priorities): void
{
}

function symfony_rust_optimize_listeners(array $properties, mixed $event_name, mixed $make_lazy, mixed $to_closure): mixed
{
}

function symfony_rust_call_lazy_listener(array $references, array $arguments, mixed $to_closure): void
{
}

function symfony_rust_add_subscriber(mixed $dispatcher, mixed $subscriber, mixed $default_priority, mixed $iterate): void
{
}

function symfony_rust_remove_subscriber(mixed $dispatcher, mixed $subscriber): void
{
}

function symfony_rust_subscriber_has_constraints(array $params): bool
{
}

function symfony_rust_generic_get(mixed $event, mixed $name, mixed $arguments, mixed $missing): mixed
{
}

function symfony_rust_generic_has(array $arguments, mixed $name): bool
{
}

function symfony_rust_generic_unset(mixed $event, mixed $name, mixed $unset): void
{
}

function symfony_rust_immutable_call(mixed $dispatcher, string $method, array $arguments): mixed
{
}

function symfony_rust_scoped_call(array $properties, mixed $dispatcher, mixed $name, string $method, mixed $parent, array $arguments): mixed
{
}

function symfony_rust_scoped_merge(array $properties, mixed $dispatcher, mixed $name, mixed $add): void
{
}

function symfony_rust_compiled_store(array $properties, mixed $name, int $index, mixed $callable): void
{
}

function symfony_rust_compiled_dispatch(array $properties, array $arguments, mixed $optimize, bool $stoppable): mixed
{
}

function symfony_rust_compiled_has(array $properties, array $listeners, mixed $name): bool
{
}

function symfony_rust_compiled_delegate(array $properties, string $method, array $arguments, mixed $thaw): mixed
{
}

function symfony_rust_compiled_shutdown(array $properties): void
{
}

function symfony_rust_compiled_service(array $properties, mixed $locator, mixed $id): mixed
{
}

/**
 * Runs a resolved wrapper, or the first dispatch of an event when it receives a dispatcher, an event and its name.
 */
function symfony_rust_compiled_call(array|object $properties, mixed $name, mixed $index, mixed $service = null, mixed $to_closure = null, array $arguments = []): ?bool
{
}

function symfony_rust_compiled_optimize(array $properties, mixed $listeners, mixed $name, mixed $make_lazy, mixed $iterate): mixed
{
}

function symfony_rust_compiled_thaw(array $properties, mixed $listeners, mixed $create, mixed $make_lazy, mixed $iterate): mixed
{
}

function symfony_rust_wrapped_prepare(array $properties, mixed $get_priority): void
{
}

function symfony_rust_wrapped_info(array $properties, mixed $dispatcher, mixed $listener, array $metadata): mixed
{
}

function symfony_rust_debug_call(mixed $listener, array $arguments, mixed $invalid): void
{
}

function symfony_rust_wrapped_finish(array $properties, mixed $event, bool $stoppable): void
{
}

function symfony_rust_debug_pre_process(array $properties, mixed $dispatcher, mixed $name, mixed $wrap, mixed $track): mixed
{
}

function symfony_rust_debug_collect(array $properties, mixed $listener, mixed $name): void
{
}

function symfony_rust_debug_post_process(array $properties, mixed $name, array $listeners, mixed $collect, mixed $iterate_stack): void
{
}

function symfony_rust_debug_called(array $infos, mixed $hash): mixed
{
}

function symfony_rust_debug_orphaned(array $orphaned, mixed $hash): mixed
{
}

function symfony_rust_debug_flatten(array $listeners, bool $priorities): mixed
{
}

function symfony_rust_debug_not_called(array $listeners, array $originals, mixed $hash, mixed $wrap): mixed
{
}

function symfony_rust_debug_reset(array $properties): void
{
}

function symfony_rust_add_event_aliases(mixed $container, array $properties): void
{
}

function symfony_rust_compile_listeners(mixed $container, array $callbacks): void
{
}

function symfony_rust_register_listeners(mixed $container, array $properties, array $callbacks): void
{
}

function symfony_rust_infer_events(mixed $container, mixed $id, mixed $method, mixed $invalid): mixed
{
}

function symfony_rust_extract_subscriber(array $properties, mixed $subscriber, mixed $typed_constraints, mixed $iterate): void
{
}

function symfony_rust_compiler_constraints(mixed $params): mixed
{
}

function symfony_rust_extract_events(array $properties, mixed $declarations): mixed
{
}

function symfony_rust_emit_listener_calls(mixed $calls, mixed $sort): void
{
}

function symfony_rust_check_listener_targets(mixed $constraints, mixed $aliases, mixed $event, mixed $invalid): void
{
}

function symfony_rust_order_listener_calls(mixed $container, mixed $calls, mixed $group, array $callbacks): mixed
{
}

function symfony_rust_parameter_all(mixed $name, mixed $all, mixed $read, mixed $invalid): mixed
{
}

function symfony_rust_parameter_get(mixed $name, mixed $default, mixed $read): mixed
{
}

function symfony_rust_parameter_has(mixed $name, mixed $read): bool
{
}

function symfony_rust_parameter_keys(mixed $read): mixed
{
}

function symfony_rust_parameter_string(mixed $bag, mixed $name, mixed $default, mixed $invalid): mixed
{
}

function symfony_rust_parameter_characters(mixed $bag, mixed $name, mixed $default, mixed $pattern): mixed
{
}

function symfony_rust_parameter_convert(mixed $bag, mixed $name, mixed $default, mixed $filter, mixed $options, mixed $invalid): mixed
{
}

function symfony_rust_parameter_callback(mixed $bag, mixed $name, mixed $callback, mixed $default, int $flags, int $filter): mixed
{
}

function symfony_rust_parameter_filter(mixed $bag, mixed $name, mixed $default, int $filter, mixed $options, array $errors): mixed
{
}

function symfony_rust_input_get(mixed $bag, mixed $default, mixed $read, mixed $invalid_default, mixed $invalid_value, mixed $method): mixed
{
}

function symfony_rust_input_set(mixed $value, mixed $assign, mixed $invalid, mixed $method): void
{
}

function symfony_rust_input_add(mixed $bag, mixed $inputs): void
{
}

function symfony_rust_input_replace(mixed $bag, mixed $inputs, mixed $clear): void
{
}

function symfony_rust_input_string(mixed $bag, mixed $name, mixed $default): mixed
{
}

function symfony_rust_input_filter(mixed $bag, mixed $name, mixed $default, int $filter, mixed $options, array $errors): mixed
{
}

function symfony_rust_header_initial(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] array $headers): mixed
{
}

function symfony_rust_header_map(#[SensitiveParameter] array $headers): mixed
{
}

function symfony_rust_server_extract(#[SensitiveParameter] array $parameters): mixed
{
}

function symfony_rust_header_add(mixed $bag, mixed $headers): void
{
}

function symfony_rust_header_all(mixed $name, mixed $all, mixed $one): mixed
{
}

function symfony_rust_header_keys(mixed $bag): mixed
{
}

function symfony_rust_header_get(mixed $bag, mixed $name, mixed $default): mixed
{
}

function symfony_rust_header_has(mixed $bag, mixed $name): bool
{
}

function symfony_rust_header_contains(mixed $bag, mixed $name, mixed $needle): bool
{
}

function symfony_rust_header_set(mixed $name, mixed $values, bool $replace, array $calls): void
{
}

function symfony_rust_header_replace(mixed $bag, mixed $headers, array $calls): void
{
}

function symfony_rust_header_remove(mixed $name, mixed $remove, mixed $clear): void
{
}

function symfony_rust_header_cache_change(mixed $bag, mixed $mutate, mixed $format): void
{
}

function symfony_rust_header_cache_string(mixed $sort, mixed $read): mixed
{
}

function symfony_rust_header_cache_parse(mixed $header): mixed
{
}

function symfony_rust_header_string(mixed $bag, mixed $iterate): mixed
{
}

function symfony_rust_header_date(mixed $bag, mixed $name, mixed $default, mixed $parse, mixed $invalid): mixed
{
}

function symfony_rust_header_date_parse(mixed $value, mixed $matches, mixed $current_year): mixed
{
}

function symfony_rust_response_init(mixed $bag, array $calls): void
{
}

function symfony_rust_response_replace(mixed $bag, mixed $headers, array $calls): void
{
}

function symfony_rust_response_preserve(mixed $bag, mixed $name): mixed
{
}

function symfony_rust_response_without_cookies(mixed $bag, array $calls): mixed
{
}

function symfony_rust_response_all(mixed $bag, mixed $name, array $calls): mixed
{
}

function symfony_rust_response_set(mixed $bag, mixed $name, mixed $values, bool $replace, array $calls): void
{
}

function symfony_rust_response_remove(mixed $name, array $calls): void
{
}

function symfony_rust_response_cookie_remove(mixed $name, mixed $path, mixed $domain, array $calls): void
{
}

function symfony_rust_response_cookies(mixed $format, mixed $read, mixed $invalid, mixed $iterate): mixed
{
}

function symfony_rust_response_cache_compute(array $calls): mixed
{
}

function symfony_rust_response_cache_string(array $calls): mixed
{
}

function symfony_rust_response_cache_parse(mixed $header, array $calls): mixed
{
}

function symfony_rust_server_headers(array $calls): mixed
{
}

function symfony_rust_empty_uploads(#[SensitiveParameter] array $files): ?array
{
}

function symfony_rust_file_set(mixed $bag, mixed $name, mixed $value, array $calls): void
{
}

function symfony_rust_file_convert(mixed $bag, mixed $file, array $calls): mixed
{
}

function symfony_rust_file_fix(mixed $bag, mixed $data, array $calls): mixed
{
}

function symfony_rust_request_clone_bags(): bool
{
}

function symfony_rust_request_replacements(#[SensitiveParameter] mixed $receiver, #[SensitiveParameter] mixed $body, #[SensitiveParameter] mixed $query, #[SensitiveParameter] mixed $attributes, #[SensitiveParameter] mixed $cookies, #[SensitiveParameter] mixed $files, #[SensitiveParameter] mixed $server): bool
{
}

function symfony_rust_request_inherit_format(#[SensitiveParameter] mixed $source, #[SensitiveParameter] mixed $duplicate): ?bool
{
}

function symfony_rust_request_bags(#[SensitiveParameter] mixed $receiver, #[SensitiveParameter] mixed $body, #[SensitiveParameter] mixed $query, #[SensitiveParameter] mixed $attributes, #[SensitiveParameter] mixed $cookies, #[SensitiveParameter] mixed $files, #[SensitiveParameter] mixed $server): bool
{
}

function symfony_rust_request_initialize(array $calls): void
{
}

function symfony_rust_request_duplicate_bags(array $values, array $calls): void
{
}

function symfony_rust_request_duplicate_format(mixed $source, mixed $duplicate, array $calls): void
{
}

function symfony_rust_request_factory(mixed $read, mixed $invoke, mixed $construct, mixed $invalid): mixed
{
}

function symfony_rust_request_prepare(#[SensitiveParameter] mixed $uri, #[SensitiveParameter] mixed $method, #[SensitiveParameter] mixed $parameters, #[SensitiveParameter] array $server, #[SensitiveParameter] mixed $factory, #[SensitiveParameter] mixed $decode = null): mixed
{
}

function symfony_rust_request_create(mixed $uri, mixed $method, mixed $parameters, array $calls): mixed
{
}

function symfony_rust_parse_globals(#[SensitiveParameter] mixed $server): ?bool
{
}

function symfony_rust_request_globals(array $calls): mixed
{
}

function symfony_rust_request_content(bool $as_resource, array $calls): mixed
{
}

function symfony_rust_request_payload(bool $payload, array $calls): mixed
{
}

function symfony_rust_request_method(array $calls): mixed
{
}

function symfony_rust_request_real_method(mixed $read): mixed
{
}

function symfony_rust_http_disallowed(mixed $methods): ?bool
{
}

function symfony_rust_request_allowed_methods(mixed $methods, mixed $invalid): void
{
}

function symfony_rust_request_method_matches(mixed $request, string $kind, mixed $expected): bool
{
}

function symfony_rust_request_normalize_query(mixed $qs, array $calls): mixed
{
}

function symfony_rust_request_publish(array $calls): void
{
}

function symfony_rust_request_proxies(array $calls): void
{
}

function symfony_rust_request_subrequest_mask(array $calls): mixed
{
}

function symfony_rust_request_from_proxy(array $calls): bool
{
}

function symfony_rust_request_client_ips(array $calls): mixed
{
}

function symfony_rust_request_filter_ips(mixed $ips, mixed $ip, array $calls): mixed
{
}

function symfony_rust_request_trusted_values(int $kind, mixed $ip, array $calls): mixed
{
}

function symfony_rust_request_secure(array $calls): bool
{
}

function symfony_rust_request_scheme(mixed $request): mixed
{
}

function symfony_rust_request_port(array $calls): mixed
{
}

function symfony_rust_request_host(array $calls): mixed
{
}

function symfony_rust_request_http_host(mixed $request, mixed $compare): mixed
{
}

function symfony_rust_request_protocol(array $calls): mixed
{
}

function symfony_rust_request_host_valid(mixed $host, array $calls): bool
{
}

function symfony_rust_request_hosts(mixed $patterns, array $calls): void
{
}

function symfony_rust_request_compile_hosts(mixed $patterns, mixed $check): mixed
{
}

function symfony_rust_request_iis(array $calls): mixed
{
}

function symfony_rust_request_prepare_uri(array $calls): mixed
{
}

function symfony_rust_request_url_prefix(mixed $value, mixed $prefix, array $calls): mixed
{
}

function symfony_rust_request_prepare_base(string $separator, array $calls): mixed
{
}

function symfony_rust_request_base_url(array $calls): mixed
{
}

function symfony_rust_request_prepare_base_path(string $separator, array $calls): mixed
{
}

function symfony_rust_request_path_info(mixed $uri, mixed $base): mixed
{
}

function symfony_rust_request_prepare_path(array $calls): mixed
{
}

function symfony_rust_request_relative_uri(mixed $request, mixed $path): mixed
{
}

function symfony_rust_request_assemble_uri(mixed $request, string $kind, mixed $path): mixed
{
}

function symfony_rust_request_query(mixed $normalize): mixed
{
}

function symfony_rust_request_user_info(mixed $request): mixed
{
}

function symfony_rust_request_mime(bool $all, array $calls): mixed
{
}

function symfony_rust_request_set_format(array $calls): void
{
}

function symfony_rust_request_format(mixed $mime, bool $fallback, array $calls): mixed
{
}

function symfony_rust_request_suffix(mixed $mime, mixed $suffixes): mixed
{
}

function symfony_rust_request_preferred_format(mixed $request, mixed $default, array $calls): mixed
{
}

function symfony_rust_request_accept_values(mixed $parse): mixed
{
}

function symfony_rust_request_safe_content(array $calls): mixed
{
}

function symfony_rust_etag_split_builtin(): bool
{
}

function symfony_rust_request_etags(mixed $request): ?array
{
}

function symfony_rust_request_no_cache(array $calls): bool
{
}

function symfony_rust_request_language_components(mixed $locale, mixed $parse): mixed
{
}

function symfony_rust_request_locale(mixed $locale, mixed $components, bool $combinations): mixed
{
}

function symfony_rust_request_languages(array $calls): mixed
{
}

function symfony_rust_request_preferred_language(mixed $request, array $calls): mixed
{
}

function symfony_rust_request_session(mixed $request, array $calls): mixed
{
}

function symfony_rust_request_has_session(bool $skip, array $calls): bool
{
}

function symfony_rust_request_previous_session(mixed $request, mixed $cookies): bool
{
}

function symfony_rust_request_default_locale(array $calls): void
{
}

function symfony_rust_locale_builtin(): bool
{
}

function symfony_rust_request_php_locale(mixed $apply): void
{
}

function symfony_rust_request_render(mixed $request, array $calls): mixed
{
}

function symfony_rust_http_response_initialize(mixed $response, mixed $content, int $status): void
{
}

function symfony_rust_http_response_status(mixed $response, array $calls): void
{
}

function symfony_rust_http_response_matches(string $kind, mixed $read): bool
{
}

function symfony_rust_http_response_redirect(bool $any, array $calls): bool
{
}

function symfony_rust_http_response_render(mixed $response, array $calls): mixed
{
}

function symfony_rust_http_response_prepare(mixed $response, mixed $request, array $calls): void
{
}

function symfony_rust_http_response_ie(mixed $request, array $calls): void
{
}

function symfony_rust_http_response_safe(mixed $response, bool $safe, mixed $headers): void
{
}

function symfony_rust_http_response_cache_test(mixed $response, string $kind, array $calls): bool
{
}

function symfony_rust_http_response_cache_change(mixed $response, string $kind, mixed $value, mixed $headers): void
{
}

function symfony_rust_http_response_cache_options(mixed $response, array $options, array $directives, array $calls): void
{
}

function symfony_rust_http_response_etag(mixed $etag, bool $weak, mixed $headers): void
{
}

function symfony_rust_http_response_ttl(mixed $response): mixed
{
}

function symfony_rust_http_response_set_ttl(mixed $response, int $seconds, bool $client): void
{
}

function symfony_rust_http_response_not_modified(mixed $response, mixed $request, array $calls): bool
{
}

function symfony_rust_http_response_make_not_modified(mixed $response, mixed $headers): void
{
}

function symfony_rust_http_response_age(array $calls): mixed
{
}

function symfony_rust_http_response_max_age(array $calls): mixed
{
}

function symfony_rust_http_response_date(bool $remove, mixed $name, array $calls): void
{
}

function symfony_rust_http_response_vary(array $calls): mixed
{
}

function symfony_rust_http_response_send(mixed $response, bool $flush, string $sapi, array $calls): void
{
}

function symfony_rust_http_response_close_buffers(int $target, int $flags, array $slots, array $calls): void
{
}

function symfony_rust_http_response_headers(mixed $status, string $sapi, array $slots, array $calls): void
{
}

function symfony_rust_http_json_initialize(bool $raw, array $calls): void
{
}

/**
 * @template T of object
 *
 * @param array{update: \Closure(): T, ...} $calls
 *
 * @return T
 */
function symfony_rust_http_json_callback(mixed $callback, array $reserved, array $calls): mixed
{
}

function symfony_rust_http_json_exception(mixed $error): mixed
{
}

/**
 * @template T of object
 *
 * @param array{set: \Closure(): T, ...} $calls
 *
 * @return T
 */
function symfony_rust_http_json_data(int $throwFlag, int $noError, array $calls): mixed
{
}

/**
 * @template T of object
 *
 * @param array{jsonp: \Closure(): T, data: \Closure(): T, ...} $calls
 *
 * @return T
 */
function symfony_rust_http_json_update(array $calls): mixed
{
}

function symfony_rust_http_redirect_initialize(mixed $response, mixed $url, int $code, array $calls): void
{
}

function symfony_rust_http_redirect_target(mixed $response, mixed $url, array $calls): void
{
}

function symfony_rust_http_stream_initialize(mixed $response, mixed $value, array $calls): void
{
}

function symfony_rust_http_stream_headers(mixed $code, array $calls): mixed
{
}

function symfony_rust_http_stream_content(array $calls): void
{
}

function symfony_rust_http_stream_set_content(mixed $content, array $calls): void
{
}

function symfony_rust_http_stream_chunks(array $slots, array $calls): void
{
}

function symfony_rust_http_stream_json_type(mixed $headers): void
{
}

function symfony_rust_http_stream_json_start(int $options, int $throwFlag, int $numericFlag, mixed $stream): void
{
}

function symfony_rust_http_stream_json_data(mixed $data, array $calls): void
{
}

/** @return array{array, list<object>}|null */
function symfony_rust_http_stream_json_prepare(#[SensitiveParameter] mixed $data, string $marker): ?array
{
}

function symfony_rust_http_stream_json_leaf(mixed $key, string $placeholder, array $slots, array $calls): void
{
}

function symfony_rust_http_stream_json_array(string $placeholder, array $slots, array $calls): void
{
}

function symfony_rust_http_stream_json_iterable(mixed $iterable, array $slots, array $calls): void
{
}

function symfony_rust_http_sse_headers(mixed $headers): array
{
}

function symfony_rust_http_sse_callback(array $calls): mixed
{
}

function symfony_rust_http_sse_events(array $slots, array $calls): void
{
}

function symfony_rust_http_sse_send(mixed $event, string $sapi, array $slots, array $calls): void
{
}

function symfony_rust_http_sse_head(array $calls): string
{
}

function symfony_rust_http_sse_data(array $calls): int
{
}

function symfony_rust_http_binary_initialize(mixed $response, mixed $file, mixed $disposition, bool $etag, bool $modified, bool $public): void
{
}

function symfony_rust_http_binary_file(mixed $response, array $slots, mixed $disposition, bool $etag, bool $modified, array $calls): void
{
}

function symfony_rust_http_binary_chunk(int $size, array $calls): void
{
}

function symfony_rust_http_binary_modified(array $calls): void
{
}

function symfony_rust_http_binary_disposition(array $slots, array $calls): void
{
}

function symfony_rust_http_binary_content(mixed $content, mixed $invalid): void
{
}

function symfony_rust_http_binary_prepare(mixed $response, mixed $request, array $slots, array $calls): void
{
}

function symfony_rust_http_binary_if_range(mixed $response, mixed $header, array $slots, array $calls): bool
{
}

function symfony_rust_http_binary_send(mixed $response, array $slots, array $calls): void
{
}

function symfony_rust_http_binary_delete(array $calls): void
{
}

function symfony_rust_cookie_name(mixed $name, bool $raw, mixed $invalid): void
{
}

function symfony_rust_cookie_attribute(mixed $value, mixed $invalid): void
{
}

function symfony_rust_cookie_prefix(mixed $name, mixed $secure, mixed $domain, mixed $path, bool $httpOnly, array $calls): void
{
}

function symfony_rust_cookie_path(mixed $path, bool $falsey): mixed
{
}

function symfony_rust_cookie_same_site(mixed $value, mixed $invalid): mixed
{
}

function symfony_rust_cookie_session(mixed $name, mixed $path, mixed $domain, bool $raw, mixed $same_site): bool
{
}

function symfony_rust_cookie_init(mixed $name, mixed $path, array $calls): void
{
}

function symfony_rust_cookie_expires(array $slots, bool $wide, array $calls): mixed
{
}

function symfony_rust_cookie_age(array $calls): mixed
{
}

function symfony_rust_cookie_cleared(array $calls): bool
{
}

function symfony_rust_cookie_render(mixed $cookie, array $calls): string
{
}

function symfony_rust_cookie_parse(mixed $cookie, bool $decode, array $calls): mixed
{
}

function symfony_rust_limiter_reset(#[SensitiveParameter] array $sources, #[SensitiveParameter] Closure $fallback): void
{
}

function symfony_rust_rate_limit_has_reset(): bool
{
}

function symfony_rust_rate_limit_pick(#[SensitiveParameter] mixed $current, #[SensitiveParameter] mixed $candidate): ?bool
{
}

function symfony_rust_header_utils_directives(#[SensitiveParameter] mixed $header, bool $combine): mixed
{
}

function symfony_rust_header_utils_pairs(#[SensitiveParameter] array $matches): mixed
{
}

function symfony_rust_header_utils_map(#[SensitiveParameter] array $parts): mixed
{
}

function symfony_rust_header_utils_join(#[SensitiveParameter] array $assoc, #[SensitiveParameter] mixed $separator): mixed
{
}

function symfony_rust_response_field(#[SensitiveParameter] mixed $name, bool $write): mixed
{
}

function symfony_rust_cache_target(#[SensitiveParameter] mixed $target): ?string
{
}

function symfony_rust_targeted_update(#[SensitiveParameter] mixed $directives, #[SensitiveParameter] mixed $name, #[SensitiveParameter] mixed $value): mixed
{
}

function symfony_rust_header_utils_split(mixed $separators, array $calls): array
{
}

function symfony_rust_header_utils_combine(mixed $parts, array $slots, array $calls): array
{
}

function symfony_rust_header_utils_render(mixed $assoc, mixed $separator, array $slots, mixed $quote): string
{
}

function symfony_rust_header_utils_quote(mixed $value, array $calls): string
{
}

function symfony_rust_header_utils_disposition(mixed $disposition, mixed $filename, array $slots, array $calls): string
{
}

function symfony_rust_header_utils_group(mixed $matches, mixed $separators, bool $first, array $calls): array
{
}

function symfony_rust_header_utils_query(mixed $query, bool $ignore, mixed $separator, array $slots, array $calls): array
{
}

function symfony_rust_accept_item_init(mixed $attributes, array $slots, mixed $setter): void
{
}

function symfony_rust_accept_item_parse(array $calls): mixed
{
}

function symfony_rust_accept_item_render(array $calls): string
{
}

function symfony_rust_accept_item_attribute(mixed $name, array $calls): void
{
}

function symfony_rust_accept_header_init(mixed $items, array $slots, mixed $add): void
{
}

function symfony_rust_accept_header_parse(array $slots, array $calls): mixed
{
}

function symfony_rust_accept_header_add(array $calls): void
{
}

function symfony_rust_accept_header_filter(mixed $items, mixed $predicate): array
{
}

function symfony_rust_accept_header_get(array $calls): mixed
{
}

function symfony_rust_accept_header_compare(array $calls): int
{
}

function symfony_rust_accept_header_sort(array $calls): void
{
}

function symfony_rust_accept_header_params(array $slots, mixed $normalize): array
{
}

function symfony_rust_accept_header_canonical(array $slots, array $calls): string
{
}

function symfony_rust_accept_header_matches(array $calls): bool
{
}

function symfony_rust_accept_header_parameters(array $slots, array $calls): bool
{
}

function symfony_rust_accept_header_specificity(array $calls): int
{
}

function symfony_rust_file_init(bool $checkPath, array $calls): void
{
}

function symfony_rust_file_extension(array $calls): mixed
{
}

function symfony_rust_file_mime(array $calls): mixed
{
}

function symfony_rust_file_move(array $calls): mixed
{
}

function symfony_rust_file_content(array $calls): mixed
{
}

function symfony_rust_file_target(string $directory, ?string $name, string $separator, array $calls): mixed
{
}

function symfony_rust_file_name(string $name): string
{
}

function symfony_rust_upload_init(string $name, ?string $mime, ?int $error, array $calls): void
{
}

function symfony_rust_upload_valid(int $error, bool $testMode, mixed $probe): bool
{
}

function symfony_rust_upload_move(array $calls): mixed
{
}

function symfony_rust_upload_extension(array $calls): mixed
{
}

function symfony_rust_upload_error(int $error, mixed $message): mixed
{
}

function symfony_rust_upload_message(int $error, array $calls): mixed
{
}

function symfony_rust_upload_size(string $size, array $calls): mixed
{
}

function symfony_rust_upload_max_size(int $unlimited, array $calls): mixed
{
}

function symfony_rust_ip_check(string $request, string|array $ranges, array $slots, array $calls): bool
{
}

function symfony_rust_ip_check_4(string $request, string $ip, array $calls): mixed
{
}

function symfony_rust_ip_check_6(string $request, string $ip, array $slots, array $calls): mixed
{
}

function symfony_rust_ip_anonymize(string $ip, int $v4Bytes, int $v6Bytes, array $calls): mixed
{
}

function symfony_rust_ip_private(string $request, array $calls): mixed
{
}

function symfony_rust_ip_embedded(string $ip, array $calls): mixed
{
}

/**
 * @return string|list<string>|null
 */
function symfony_rust_ip_cached_keys_4(string $request, string|array $ranges, #[SensitiveParameter] array $checked): string|array|null
{
}

function symfony_rust_ip_match(string $request, string|array $ranges): ?bool
{
}

function symfony_rust_ip_cached_4(string $request, string|array $ranges, #[SensitiveParameter] array $slots): ?bool
{
}

function symfony_rust_ip_cache_get(array $calls): mixed
{
}

function symfony_rust_ip_cache_set(array $slots, array $calls): mixed
{
}

function symfony_rust_stack_initialize(array $requests, array $slots, Closure $push): void
{
}

/** @return Symfony\Component\HttpFoundation\Session\SessionInterface|null */
function symfony_rust_stack_ready_session(#[SensitiveParameter] mixed $stack): ?object
{
}

function symfony_rust_mime_list(): array|false
{
}

function symfony_rust_mime_write(): bool
{
}

function symfony_rust_mime_row(#[SensitiveParameter] mixed $mimeTypes): array
{
}

function symfony_rust_mime_first(#[SensitiveParameter] mixed $formats, mixed $format): mixed
{
}

function symfony_rust_mime_all(#[SensitiveParameter] mixed $formats, mixed $format): mixed
{
}

function symfony_rust_format_read(#[SensitiveParameter] mixed $formats, mixed $mime, mixed $suffixes): mixed
{
}

function symfony_rust_format_subtype(#[SensitiveParameter] mixed $formats, mixed $mime, mixed $suffixes): mixed
{
}

function symfony_rust_suffix_read(#[SensitiveParameter] mixed $mime, mixed $suffixes): mixed
{
}

function symfony_rust_preferred_read(#[SensitiveParameter] mixed $request, mixed $fallback, mixed $suffixes): mixed
{
}

function symfony_rust_language_read(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $locales): mixed
{
}

function symfony_rust_preference_read(#[SensitiveParameter] mixed $request, mixed $key): ?bool
{
}

/**
 * @return array<string, \Symfony\Component\HttpFoundation\AcceptHeaderItem>|null
 */
function symfony_rust_accept_items(string $header): ?array
{
}

/**
 * @param array<string, \Symfony\Component\HttpFoundation\AcceptHeaderItem> $items
 */
function symfony_rust_accept_find(array $items, string $value): \Symfony\Component\HttpFoundation\AcceptHeaderItem|false|null
{
}

function symfony_rust_accept_bound(string $site): bool
{
}

function symfony_rust_body_bound(bool $payload, bool $diagnostic): bool
{
}

function symfony_rust_accept_read(#[SensitiveParameter] mixed $request, mixed $key): ?array
{
}

function symfony_rust_request_list(): array
{
}

function symfony_rust_request_predicate(): bool
{
}

function symfony_rust_request_string(): string
{
}

function symfony_rust_suffix_resolve(#[SensitiveParameter] mixed $mime): ?string
{
}

function symfony_rust_route_resolve(#[SensitiveParameter] mixed $fallback): ?string
{
}

function symfony_rust_preferred_resolve(#[SensitiveParameter] mixed $fallback): ?string
{
}

function symfony_rust_locale_write(): void
{
}

function symfony_rust_locale_write_default(): void
{
}

function symfony_rust_route_format(#[SensitiveParameter] mixed $request): mixed
{
}

function symfony_rust_locale_default(#[SensitiveParameter] mixed $request, mixed $locale): ?bool
{
}

function symfony_rust_response_redirected(#[SensitiveParameter] mixed $response, #[SensitiveParameter] mixed $location): bool
{
}

function symfony_rust_response_test(#[SensitiveParameter] mixed $response, mixed $kind): ?bool
{
}

function symfony_rust_response_reason(mixed $code, mixed $text, mixed $table): ?string
{
}

function symfony_rust_response_initial(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $headers): ?array
{
}

function symfony_rust_response_case(#[SensitiveParameter] mixed $bag, mixed $withoutCookies): ?array
{
}

function symfony_rust_response_policy(#[SensitiveParameter] mixed $response, mixed $kind): mixed
{
}

function symfony_rust_response_change(#[SensitiveParameter] mixed $target, mixed $kind, #[SensitiveParameter] mixed $value): bool
{
}

function symfony_rust_response_write(#[SensitiveParameter] mixed $bag, mixed $name, #[SensitiveParameter] mixed $value): bool
{
}

function symfony_rust_header_drop(#[SensitiveParameter] mixed $bag, mixed $name): bool
{
}

function symfony_rust_response_conditional(#[SensitiveParameter] mixed $response, #[SensitiveParameter] mixed $request): ?bool
{
}

function symfony_rust_response_date_input(#[SensitiveParameter] mixed $bag, mixed $name): ?string
{
}

function symfony_rust_response_default_type(#[SensitiveParameter] mixed $response, #[SensitiveParameter] mixed $request): ?string
{
}

function symfony_rust_response_age(#[SensitiveParameter] mixed $response): mixed
{
}

function symfony_rust_response_prepared(#[SensitiveParameter] mixed $response, #[SensitiveParameter] mixed $request): bool
{
}

function symfony_rust_response_json_type(#[SensitiveParameter] mixed $bag, mixed $callback): ?bool
{
}

function symfony_rust_render_text(#[SensitiveParameter] mixed $source, mixed $part): ?string
{
}

function symfony_rust_path_read(#[SensitiveParameter] mixed $request, mixed $operation, #[SensitiveParameter] mixed $value): mixed
{
}

function symfony_rust_query_normalize(#[SensitiveParameter] mixed $source, mixed $nullable): mixed
{
}

function symfony_rust_body_read(#[SensitiveParameter] mixed $request, mixed $resource): mixed
{
}

function symfony_rust_body_decode(#[SensitiveParameter] mixed $request, mixed $payload): mixed
{
}

function symfony_rust_network_read(#[SensitiveParameter] mixed $request, mixed $key): mixed
{
}

function symfony_rust_network_reads(#[SensitiveParameter] mixed $request, mixed $keys): ?array
{
}

function symfony_rust_http_method(#[SensitiveParameter] mixed $request, mixed $real): ?string
{
}

function symfony_rust_http_method_test(#[SensitiveParameter] mixed $request, mixed $kind, #[SensitiveParameter] mixed $expected): ?bool
{
}

/** @return Symfony\Component\HttpFoundation\Session\SessionInterface|null */
function symfony_rust_session_ready(#[SensitiveParameter] mixed $request): ?object
{
}

function symfony_rust_session_has(): bool
{
}

function symfony_rust_session_get(): ?Symfony\Component\HttpFoundation\Session\SessionInterface
{
}

function symfony_rust_stack_get_session(): ?Symfony\Component\HttpFoundation\Session\SessionInterface
{
}

function symfony_rust_session_cookies(#[SensitiveParameter] mixed $request): ?bool
{
}

/** @return Symfony\Component\HttpFoundation\Session\SessionInterface|bool|null */
function symfony_rust_session_target(#[SensitiveParameter] mixed $request): mixed
{
}

/** @return Symfony\Component\HttpFoundation\Session\SessionInterface|Symfony\Component\HttpFoundation\Request|false|null */
function symfony_rust_stack_session_target(#[SensitiveParameter] mixed $stack): mixed
{
}

function symfony_rust_session_present(#[SensitiveParameter] mixed $request, bool $initializedOnly): ?bool
{
}

function symfony_rust_header_write_key(#[SensitiveParameter] mixed $key): ?string
{
}

function symfony_rust_header_values(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key): ?array
{
}

function symfony_rust_header_exists(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key): ?bool
{
}

function symfony_rust_header_first(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key, #[SensitiveParameter] mixed $default): mixed
{
}

function symfony_rust_header_includes(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key, #[SensitiveParameter] mixed $value): ?bool
{
}

function symfony_rust_bag_contains(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key): ?bool
{
}

function symfony_rust_parameter_array(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key): ?array
{
}

function symfony_rust_parameter_value(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key, #[SensitiveParameter] mixed $default): mixed
{
}

function symfony_rust_bag_integer(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key, #[SensitiveParameter] mixed $default): mixed
{
}

function symfony_rust_input_plain(#[SensitiveParameter] mixed $value): bool
{
}

function symfony_rust_input_scalar(#[SensitiveParameter] mixed $bag, #[SensitiveParameter] mixed $key, #[SensitiveParameter] mixed $default): mixed
{
}

function symfony_rust_parameter_contains(#[SensitiveParameter] array $parameters, #[SensitiveParameter] mixed $key): bool
{
}

function symfony_rust_stack_reset(): bool
{
}

function symfony_rust_stack_read(): ?Symfony\Component\HttpFoundation\Request
{
}

function symfony_rust_stack_head(#[SensitiveParameter] array $requests): mixed
{
}

function symfony_rust_stack_pop(#[SensitiveParameter] mixed $stack): mixed
{
}

function symfony_rust_stack_seed(#[SensitiveParameter] mixed $stack, #[SensitiveParameter] array $requests): bool
{
}

function symfony_rust_stack_lookup(#[SensitiveParameter] array $requests, int $offset): mixed
{
}

function symfony_rust_stack_offset(int $offset, array $calls): mixed
{
}

function symfony_rust_stack_nonempty(array $calls): mixed
{
}

function symfony_rust_stack_session(array $slots, array $calls): mixed
{
}

function symfony_rust_attribute_debug(bool $isolate, bool $debug): bool
{
}

function symfony_rust_attribute_get(string $name, mixed $default, array $calls): mixed
{
}

function symfony_rust_attribute_set(mixed $value, array $calls): void
{
}

function symfony_rust_attribute_all(array $slots, array $calls): mixed
{
}

function symfony_rust_attribute_replace(array $values, array $slots, array $calls): void
{
}

function symfony_rust_attribute_remove(string $name, array $slots, array $calls): mixed
{
}

function symfony_rust_attribute_clear(array $slots, array $calls): mixed
{
}

function symfony_rust_attribute_report(array $slots, array $calls): void
{
}

function symfony_rust_attribute_isolated(string $name, array $slots, array $calls): mixed
{
}

function symfony_rust_attribute_clone(array $calls): mixed
{
}

function symfony_rust_attribute_payload(mixed $value, array $calls): mixed
{
}

function symfony_rust_flash_initialize(array $calls): void
{
}

function symfony_rust_flash_has(string $name, array $calls): bool
{
}

function symfony_rust_flash_peek(array $default, array $calls): mixed
{
}

function symfony_rust_flash_peek_all(array $calls): mixed
{
}

function symfony_rust_flash_get(bool $guarded, array $slots, array $calls): mixed
{
}

function symfony_rust_flash_all(array $slots, array $calls): mixed
{
}

function symfony_rust_session_reporter(?callable $reporter, callable $create): mixed
{
}

function symfony_rust_proxy_get(array $calls): mixed
{
}

function symfony_rust_proxy_empty(array $calls): bool
{
}

function symfony_rust_proxy_initialize(array $calls): void
{
}

function symfony_rust_session_construct(array $slots): void
{
}

function symfony_rust_session_empty(array $calls): bool
{
}

function symfony_rust_session_invalidate(array $calls): mixed
{
}

function symfony_rust_session_save(array $calls): void
{
}

function symfony_rust_session_set_id(string $id, array $calls): void
{
}

function symfony_rust_session_metadata(array $calls): mixed
{
}

function symfony_rust_active_session_bag(mixed $name, #[SensitiveParameter] mixed $storage, #[SensitiveParameter] mixed $session): ?Symfony\Component\HttpFoundation\Session\SessionBagInterface
{
}

function symfony_rust_session_bag(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_metadata_initialize(array $slots): void
{
}

function symfony_rust_metadata_stamp(?int $lifetime, array $slots): void
{
}

function symfony_rust_session_cookie(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_storage_start(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_storage_regenerate(bool $destroy, ?int $lifetime, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_bag_storage_register(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_bag_storage_bag(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_bag_storage_clear(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_bag_storage_load(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_bag_storage_save(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_bag_storage_restore(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_config_storage_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_config_storage_options(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_config_storage_handler(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_handler_proxy_active(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_handler_proxy_set(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_handler_proxy_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_handler_proxy_id(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_handler_proxy_validate(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_handler_proxy_update(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mock_storage_start(bool $file, #[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_mock_storage_regenerate(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_mock_storage_id(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_storage_save(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_storage_bag(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mock_storage_clear(bool $reset, #[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_storage_load(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_file_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_file_regenerate(bool $destroy, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mock_file_id(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_file_save(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_file_persist(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mock_file_path(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mock_file_read(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_bridge_storage_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_bridge_storage_start(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_factory_storage_create(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_open(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_core_handler_id(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_validate(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_core_handler_read(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_write(bool $update, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_destroy(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_core_handler_strict_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_core_handler_strict_destroy(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_clear(bool $migrate, #[SensitiveParameter] array $slots): void
{
}

function symfony_rust_core_handler_migrate_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_core_handler_migrate(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_decode(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_encode(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_core_handler_identity(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_native_file_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_native_file_clear(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_handler_factory_create(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_handler_factory_filter(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_redis_handler_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_redis_handler_read(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_redis_handler_write(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_redis_handler_destroy(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_redis_handler_unlink(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_redis_handler_timestamp(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_redis_handler_clear(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_redis_handler_shutdown(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_memcached_handler_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_memcached_handler_read(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_memcached_handler_timestamp(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_memcached_handler_ttl(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_memcached_handler_destroy(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_pdo_connection_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_connection_dsn(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_connection_open(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_connection_connection(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_transaction_begin(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_transaction_finish(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_transaction_commit(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_transaction_rollback(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_transaction_close(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_pdo_schema_configure(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_schema_build(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_schema_legacy(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_schema_create(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_pdo_schema_index(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_lock_select(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_lock_integer(#[SensitiveParameter] mixed $string, #[SensitiveParameter] mixed $short): mixed
{
}

function symfony_rust_pdo_lock_advisory(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_statement_insert(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_statement_update(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_statement_merge(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_io_ttl(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_io_retry(bool $read, #[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_pdo_io_write(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_pdo_io_read(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_mutation_sql(int $operation, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_mutation_execute(bool $timestamp, #[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_pdo_mutation_expiry(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_pdo_mutation_timestamp(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mongodb_construct(#[SensitiveParameter] array $slots): void
{
}

function symfony_rust_mongodb_clock(int $seconds, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mongodb_ttl(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mongodb_timestamp(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mongodb_document(int $operation, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mongodb_execute(int $operation, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_mongodb_read(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_matcher_chain(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_member(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_port(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_headers(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_query(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_ips(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_list(#[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_matcher_head(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_pattern(#[SensitiveParameter] mixed $regexp, bool $host): mixed
{
}

function symfony_rust_matcher_cache(#[SensitiveParameter] mixed $regexp, bool $host, #[SensitiveParameter] array $slots): mixed
{
}

function symfony_rust_matcher_prepare(#[SensitiveParameter] array $rules, #[SensitiveParameter] mixed $previous, #[SensitiveParameter] mixed $frames, #[SensitiveParameter] mixed $bag): mixed
{
}

function symfony_rust_matcher_extend(#[SensitiveParameter] mixed $rules, #[SensitiveParameter] mixed $previous, #[SensitiveParameter] mixed $bag): mixed
{
}

function symfony_rust_matcher_compare(#[SensitiveParameter] mixed $pattern, #[SensitiveParameter] mixed $value): ?bool
{
}

function symfony_rust_matcher_direct(#[SensitiveParameter] mixed $request): bool
{
}

function symfony_rust_matcher_path(#[SensitiveParameter] mixed $pattern, #[SensitiveParameter] mixed $path): string|bool|null
{
}

function symfony_rust_matcher_decode(#[SensitiveParameter] mixed $path): ?string
{
}

function symfony_rust_matcher_run(#[SensitiveParameter] mixed $rules, #[SensitiveParameter] mixed $plan, #[SensitiveParameter] mixed $request): mixed
{
}

function symfony_rust_matcher_cached(#[SensitiveParameter] array $rules, #[SensitiveParameter] array $previous, #[SensitiveParameter] mixed $frames, #[SensitiveParameter] mixed $request): mixed
{
}

function symfony_rust_matcher_attribute_map(#[SensitiveParameter] array $frames, #[SensitiveParameter] array $attributes): bool
{
}

function symfony_rust_matcher_attributes(#[SensitiveParameter] array $slots): bool
{
}

function symfony_rust_matcher_reader_modes(#[SensitiveParameter] array $modes, #[SensitiveParameter] mixed $request): mixed
{
}

function symfony_rust_matcher_values(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $method, #[SensitiveParameter] mixed $path, #[SensitiveParameter] mixed $host, #[SensitiveParameter] mixed $ip, #[SensitiveParameter] mixed $attributes): array
{
}

function symfony_rust_matcher_context_shape(): mixed
{
}

function symfony_rust_matcher_context(#[SensitiveParameter] array $slots, #[SensitiveParameter] mixed $current = null): mixed
{
}

function symfony_rust_uri_secrets(#[SensitiveParameter] mixed $source): bool
{
}

function symfony_rust_uri_builtin_parser(): bool
{
}

function symfony_rust_uri_builtin_digest(): bool
{
}

function symfony_rust_uri_digest(#[SensitiveParameter] mixed $secret, #[SensitiveParameter] mixed $uri, #[SensitiveParameter] mixed $version): mixed
{
}

function symfony_rust_uri_payload(#[SensitiveParameter] mixed $uri, #[SensitiveParameter] mixed $version): mixed
{
}

function symfony_rust_uri_build(#[SensitiveParameter] array $url): mixed
{
}

function symfony_rust_uri_request(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $query): mixed
{
}

function symfony_rust_uri_builtin_query(): bool
{
}

function symfony_rust_uri_signed(#[SensitiveParameter] array $slots): ?string
{
}

function symfony_rust_uri_sign(#[SensitiveParameter] array $slots): void
{
}

/**
 * Only the eight-slot form can decline the operation and return zero.
 *
 * @template T of array
 *
 * @param T $slots
 *
 * @return (T is array{mixed, mixed, mixed} ? 1|2|3|4 : 0|1|2|3|4)
 */
function symfony_rust_uri_verify(#[SensitiveParameter] array $slots): int
{
}

function symfony_rust_url_plan(#[SensitiveParameter] mixed $helper, #[SensitiveParameter] mixed $path): ?int
{
}

function symfony_rust_url_route(#[SensitiveParameter] mixed $helper, #[SensitiveParameter] mixed $path, bool $absolute): ?int
{
}

function symfony_rust_url_suffix(#[SensitiveParameter] mixed $uri, #[SensitiveParameter] mixed $info, #[SensitiveParameter] mixed $path): mixed
{
}

function symfony_rust_url_directory(#[SensitiveParameter] mixed $prefix, #[SensitiveParameter] mixed $path, #[SensitiveParameter] array $operations): mixed
{
}

function symfony_rust_url_request(#[SensitiveParameter] mixed $stack, #[SensitiveParameter] mixed $path, #[SensitiveParameter] ?array $operations, #[SensitiveParameter] bool $resolved): mixed
{
}

function symfony_rust_url_context(#[SensitiveParameter] mixed $context, #[SensitiveParameter] mixed $path, #[SensitiveParameter] array $operations): mixed
{
}

function symfony_rust_stack_main(#[SensitiveParameter] array $requests): mixed
{
}

function symfony_rust_request_direct_host(#[SensitiveParameter] mixed $host): mixed
{
}

function symfony_rust_request_direct_authority(#[SensitiveParameter] mixed $host, #[SensitiveParameter] mixed $https): mixed
{
}

function symfony_rust_route_sort_builtin(): bool
{
}

function symfony_rust_route_order(#[SensitiveParameter] mixed $routes, #[SensitiveParameter] mixed $priorities): ?array
{
}

function symfony_rust_declared_class(mixed $code): ?string
{
}

function symfony_rust_route_relative(#[SensitiveParameter] mixed $base_path, #[SensitiveParameter] mixed $target_path, mixed &$sites): mixed
{
}

function symfony_rust_route_path_builtin(): bool
{
}

function symfony_rust_route_path(#[SensitiveParameter] mixed $pattern): ?string
{
}

function symfony_rust_route_path_sites(int $sites, bool $escapes, bool $dots): int
{
}

function symfony_rust_route_localized(#[SensitiveParameter] mixed $rows, mixed $name, mixed $locale): string|false|null
{
}

function symfony_rust_route_localized_object(#[SensitiveParameter] mixed $collection, mixed $name, mixed $locale): Symfony\Component\Routing\Route|false|null
{
}

function symfony_rust_route_parameter_builtins(): bool
{
}

function symfony_rust_route_query_defaults_builtin(): bool
{
}

function symfony_rust_route_filter_query(#[SensitiveParameter] mixed $extra, #[SensitiveParameter] mixed $defaults): ?array
{
}

function symfony_rust_route_parameter_slot(mixed $variables, #[SensitiveParameter] mixed $parameters, #[SensitiveParameter] mixed $defaults = null): int|bool|null
{
}

function symfony_rust_route_context_path(#[SensitiveParameter] mixed $tokens, #[SensitiveParameter] mixed $defaults, #[SensitiveParameter] mixed $context, #[SensitiveParameter] mixed $parameters): string|array|null
{
}

function symfony_rust_route_optional_path(#[SensitiveParameter] mixed $tokens, #[SensitiveParameter] mixed $defaults, #[SensitiveParameter] mixed $parameters): array|string|null
{
}

function symfony_rust_route_validation_builtin(): bool
{
}

function symfony_rust_route_validation_pattern(#[SensitiveParameter] mixed $token): ?string
{
}

function symfony_rust_route_authority(#[SensitiveParameter] mixed $context, #[SensitiveParameter] mixed $scheme, #[SensitiveParameter] mixed $host, mixed $network): ?string
{
}

function symfony_rust_route_static_url(#[SensitiveParameter] mixed $tokens): ?string
{
}

function symfony_rust_route_encode_path(#[SensitiveParameter] mixed $value, mixed $sites): ?string
{
}

function symfony_rust_route_encode(#[SensitiveParameter] mixed $value, mixed $fragment): ?string
{
}

function symfony_rust_route_scalar_parameters(#[SensitiveParameter] mixed $parameters): bool
{
}

function symfony_rust_route_walk_builtin(): bool
{
}

function symfony_rust_route_encoding_builtin(bool $fragment): bool
{
}

function symfony_rust_route_host_builtin(): bool
{
}

function symfony_rust_route_host(#[SensitiveParameter] mixed $pattern): ?string
{
}

function symfony_rust_route_static_prefix(#[SensitiveParameter] mixed $route, #[SensitiveParameter] mixed $tokens): ?string
{
}

function symfony_rust_route_entry(#[SensitiveParameter] mixed $route, #[SensitiveParameter] mixed $name, #[SensitiveParameter] mixed $vars, #[SensitiveParameter] mixed $hasTrailingSlash, #[SensitiveParameter] mixed $hasTrailingVar): ?array
{
}

function symfony_rust_route_static_conflict(#[SensitiveParameter] mixed $groups, #[SensitiveParameter] mixed $url): int
{
}

function symfony_rust_route_hostless(#[SensitiveParameter] mixed $entries): bool
{
}

function symfony_rust_route_cache_export(#[SensitiveParameter] mixed $value, mixed $sites): string|int|null
{
}

function symfony_rust_route_prefix_candidate(#[SensitiveParameter] mixed $prefix, #[SensitiveParameter] mixed $literal, #[SensitiveParameter] mixed $parent, #[SensitiveParameter] mixed $prefixes, #[SensitiveParameter] mixed $literals, #[SensitiveParameter] mixed $items): ?int
{
}

function symfony_rust_route_common_prefix(#[SensitiveParameter] mixed $prefix, #[SensitiveParameter] mixed $anotherPrefix, mixed $baseLength, mixed $sites): array|int
{
}

function symfony_rust_route_expression(#[SensitiveParameter] mixed $tokens, mixed $firstOptional, mixed $host, mixed $sites): string|int
{
}

function symfony_rust_route_default_pattern(#[SensitiveParameter] mixed $following, mixed $host, mixed $utf8, mixed $sites): string|int
{
}

function symfony_rust_route_capture_groups(#[SensitiveParameter] mixed $regex, mixed $sites): string|int
{
}

function symfony_rust_route_requirement(#[SensitiveParameter] mixed $regex, mixed $sites): string|int
{
}

function symfony_rust_route_map_builtin(): bool
{
}

function symfony_rust_route_methods(#[SensitiveParameter] mixed $input): ?array
{
}

function symfony_rust_route_schemes(#[SensitiveParameter] mixed $input): ?array
{
}

function symfony_rust_route_alias_builtin(): bool
{
}

function symfony_rust_route_compiler_search_builtin(): bool
{
}

function symfony_rust_route_alias(#[SensitiveParameter] mixed $collection, #[SensitiveParameter] mixed $name): string|array|null
{
}

function symfony_rust_route_attributes_builtin(): bool
{
}

function symfony_rust_controller_attribute(#[SensitiveParameter] mixed $request, mixed $key): mixed
{
}

function symfony_rust_variadic_attribute(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $argument): ?array
{
}

function symfony_rust_named_arguments(#[SensitiveParameter] mixed $signature, #[SensitiveParameter] mixed $arguments): ?array
{
}

function symfony_rust_cached_parameters(#[SensitiveParameter] mixed $function, #[SensitiveParameter] mixed $entries): ?array
{
}

function symfony_rust_argument_metadata(#[SensitiveParameter] mixed $parameters): ?array
{
}

function symfony_rust_definition_export(mixed $properties): ?array
{
}

function symfony_rust_reference_export(mixed $properties): ?array
{
}

function symfony_rust_alias_export(mixed $properties): ?array
{
}

function symfony_rust_argument_export(mixed $properties): ?array
{
}

function symfony_rust_definition_inherit(mixed $definition, mixed $child): bool
{
}

function symfony_rust_class_resolution(mixed $definition): ?bool
{
}

function symfony_rust_definition_visibility(mixed $definition): ?bool
{
}

function symfony_rust_attribute_targets(mixed $names): ?int
{
}

function symfony_rust_attribute_registration(mixed $definition): ?bool
{
}

function symfony_rust_attribute_recursive(mixed $definition): ?bool
{
}

function symfony_rust_attribute_lookup(mixed &$configurators, mixed $name): ?array
{
}

function symfony_rust_autoconfigure(mixed $class, mixed $rules, mixed $candidates, mixed $types): ?array
{
}

function symfony_rust_rule_lists(mixed $rules): ?array
{
}

function symfony_rust_rule_tags(mixed $tags): ?array
{
}

function symfony_rust_autowire_type(mixed $value): ?string
{
}

function symfony_rust_autowire_target(mixed $value): ?string
{
}

function symfony_rust_autowire_common(mixed $builder, mixed $types, mixed $prefix, mixed $suffix): ?string
{
}

function symfony_rust_autowire_alias(mixed $id): ?array
{
}

function symfony_rust_definition_id(mixed $builder, mixed $id): ?string
{
}

/** @return Symfony\Component\DependencyInjection\Definition|string|null */
function symfony_rust_find_definition(mixed $builder, mixed $id): object|string|null
{
}

function symfony_rust_config_defaults(mixed $children): ?array
{
}

function symfony_rust_config_finalize(mixed $children, mixed $input): ?array
{
}

function symfony_rust_config_fresh(mixed $resources, mixed $checkers, mixed $timestamp): ?bool
{
}

/** @return list<string>|null */
function symfony_rust_composer_candidates(mixed $classes): ?array
{
}

function symfony_rust_config_tracking(mixed $serialized): ?string
{
}

function symfony_rust_directory_times(mixed $directory, mixed $pattern, mixed $since): ?array
{
}

function symfony_rust_surrogate_body(#[SensitiveParameter] mixed $content, #[SensitiveParameter] mixed $boundary, bool $esi): ?string
{
}

function symfony_rust_cached_entry(#[SensitiveParameter] mixed $entries, #[SensitiveParameter] mixed $headers): string|false|null
{
}

function symfony_rust_directory_files(mixed $directory, mixed $pattern, int $skip, array $excluded): ?array
{
}

function symfony_rust_class_files(mixed $class, mixed $vendors): ?array
{
}

function symfony_rust_config_values(mixed $node, mixed $input): ?array
{
}

function symfony_rust_config_prototype(mixed $node, mixed $input, mixed $list): ?array
{
}

function symfony_rust_config_prototype_defaults(mixed $node, mixed $names, mixed $value): ?array
{
}

function symfony_rust_config_prototype_final(mixed $node, mixed $input): ?array
{
}

function symfony_rust_config_append(mixed $node, mixed $left, mixed $right): ?array
{
}

function symfony_rust_config_xml(mixed $value, mixed $mappings): ?array
{
}

function symfony_rust_config_merge(mixed $node, mixed $left, mixed $right): ?array
{
}

function symfony_rust_config_keys(mixed $value): ?array
{
}

function symfony_rust_config_group(mixed $value, mixed $key, mixed $siblings): ?array
{
}

function symfony_rust_invalid_references(mixed $builder, mixed $current, mixed $values, mixed $root, mixed $depth): array|false|null
{
}

function symfony_rust_plain_log(mixed $message): bool
{
}

function symfony_rust_build_parameters(mixed $bag): ?array
{
}

function symfony_rust_next_resource(mixed $definitions, mixed $after): string|int|false|null
{
}

function symfony_rust_pass_resource_plan(mixed $passes): ?array
{
}

function symfony_rust_reusable_pass_resource(mixed $resource): bool
{
}

function symfony_rust_no_preload(mixed $builder): ?array
{
}

function symfony_rust_connected_definitions(mixed $builder): array|true|null
{
}

function symfony_rust_definition_references(mixed $definition): ?array
{
}

function symfony_rust_alias_order(mixed $aliases): ?array
{
}

function symfony_rust_alias_replacement(mixed $value, mixed $replacements, mixed $offset): array|int|string|true|null
{
}

function symfony_rust_hot_path(mixed $definitions): array|int|string|true|null
{
}

function symfony_rust_subscriber_type(mixed $value): ?bool
{
}

function symfony_rust_subscriber_name(mixed $value): ?string
{
}

function symfony_rust_subscriber_walk(mixed $value): int|string|true|null
{
}

function symfony_rust_auto_alias(mixed $builder, mixed $format): string|false|null
{
}

function symfony_rust_factory_builder_cycle(mixed $builder): array|true|null
{
}

function symfony_rust_callable_idle(mixed $definitions): bool
{
}

function symfony_rust_callable_methods(mixed $className): ?array
{
}

function symfony_rust_callable_declarations(mixed $tags): ?array
{
}

function symfony_rust_callable_scalars(mixed $attributes): bool
{
}

function symfony_rust_decorator_candidate(mixed $definition): ?bool
{
}

/** 0 for none, 1 for services, 2 for a tag, 3 plus the tag index for both. */
function symfony_rust_decorator_attributes(mixed $className): ?int
{
}

function symfony_rust_decorator_constraints(mixed $attribute): ?array
{
}

function symfony_rust_tag_decorator_mode(mixed $services, mixed $behavior): ?int
{
}

function symfony_rust_tag_decorator_reusable(mixed $payload): bool
{
}

function symfony_rust_decorator_bindings(bool $pop): bool
{
}

function symfony_rust_decorator_stacks(mixed $definitions): ?array
{
}

function symfony_rust_decorator_stack(mixed $stacks, mixed $root, mixed $bound): ?array
{
}

function symfony_rust_placeholder_parameters(array $parameters): bool
{
}

function symfony_rust_placeholder_bindings(int $bound): int
{
}

function symfony_rust_placeholder_values(mixed $groups, mixed $context, mixed $bound): ?array
{
}

function symfony_rust_processor_types(mixed $declarations, mixed $allowed): ?array
{
}

function symfony_rust_missing_dependencies(mixed $builder, mixed $tagged, mixed $offset): array|bool|null
{
}

function symfony_rust_missing_alias(mixed $aliases, mixed $id, mixed $offset): array|true|null
{
}

function symfony_rust_alias_removal(mixed $builder, mixed $aliases, mixed $offset): array|true|null
{
}

function symfony_rust_abstract_removal(mixed $definitions, mixed $offset): array|true|null
{
}

function symfony_rust_plain_abstract(mixed $builder, mixed $properties): bool
{
}

function symfony_rust_lazy_proxy_target(mixed $builder, mixed $id): string|true|null
{
}

function symfony_rust_required_walk(mixed $definitions, mixed $offset): array|int|string|true|null
{
}

function symfony_rust_autowire_inline_walk(mixed $definitions, mixed $offset): array|int|string|true|null
{
}

/** @return array<int, int|string|null>|null */
function symfony_rust_autowire_inline(mixed $method, mixed $arguments, mixed $child): ?array
{
}

/** @return list<string>|null */
function symfony_rust_required_members(mixed $className, mixed $methods): ?array
{
}

function symfony_rust_tagged_iterator_walk(mixed $definitions, mixed $offset): array|int|string|true|null
{
}

function symfony_rust_definition_errors(mixed $definitions): array|int|string|true|null
{
}

function symfony_rust_private_references(mixed $value, mixed $aliases): array|int|string|true|null
{
}

function symfony_rust_subscriber_plan(mixed $value, mixed $locator): array|int|string|true|null
{
}

function symfony_rust_inline_leaf(mixed $definition): bool
{
}

function symfony_rust_inline_service(mixed $graph, mixed $id, mixed $definition, mixed $current): array|string|bool|null
{
}

function symfony_rust_inline_roots(mixed $builder, mixed $analyzed, mixed $graph, mixed $selected): ?array
{
}

function symfony_rust_required_references(mixed $builder, mixed $value): int|string|true|null
{
}

function symfony_rust_service_alternatives(mixed $id, mixed $current, mixed $names): ?array
{
}

function symfony_rust_reference_analysis(mixed $pass, mixed $builder, mixed $definition): ?array
{
}

/** Returns the final node or null before changing an unsupported graph. */
function symfony_rust_clear_graph(mixed $graph): ?object
{
}

/* Null requests a single retry after PHP creates the first pair. */
function symfony_rust_connect_aliases(mixed $pass, mixed $builder, mixed $after): ?bool
{
}

/* Returns false before any graph changes when PHP must handle this root. */
function symfony_rust_connect_references(mixed $pass, mixed $builder, mixed $definition): bool
{
}

function symfony_rust_reference_cycles(mixed $nodes, mixed $deferred, mixed $bound): ?array
{
}

/** @return true|array{0: array}|array{1: array}|int|string|null Unchanged, resolved, pending, final key or PHP fallback. */
function symfony_rust_runtime_resolution(mixed $builder, mixed $arguments, mixed $inlineServices): array|true|int|string|null
{
}

/** Whether the factory or constructor can skip parameter and service resolution for this array. */
function symfony_rust_runtime_arguments(mixed $bag, mixed $arguments): bool
{
}

/** @return array{array, array}|null Deferred expression arguments and their provided types. */
function symfony_rust_expression_arguments(mixed $bag, mixed $arguments): ?array
{
}

/** @return array{array, array}|null Deferred locator arguments and their provided types. */
function symfony_rust_runtime_locators(mixed $values): ?array
{
}

/** @return array{object|string, string}|string|true|null Resolved pair, service ID, inline construction or PHP resolution. */
function symfony_rust_runtime_receivers(mixed $builder, mixed $bag, mixed $callable, mixed $inlineServices): array|string|true|null
{
}

function symfony_rust_constructor_keys(mixed $builder, mixed $arguments): ?array
{
}

/** @return array{int|string|null, array}|null */
function symfony_rust_runtime_withers(mixed $calls): ?array
{
}

/** True for literal arguments, false for unconditional resolution, null for the full PHP path. */
function symfony_rust_runtime_setter(mixed $builder, mixed $call): ?bool
{
}

function symfony_rust_extension_overrides(mixed $current, mixed $definitions, mixed $aliases): ?array
{
}

/**
 * False keeps a previously bound builtin call for PHP property hooks.
 *
 * @return array<int, string>|false|null
 */
function symfony_rust_listed_service_ids(mixed $container, mixed $builder): array|false|null
{
}

/** True for array union, false for direct setters, null for PHP callbacks. */
function symfony_rust_bulk_definitions(mixed $container, mixed $definitions): ?bool
{
}

/** True for array union, false for direct setters, null for PHP callbacks. */
function symfony_rust_alias_imports(mixed $container, mixed $aliases): ?bool
{
}

/** True for array union, false for direct setters, null for PHP callbacks. */
function symfony_rust_definition_imports(mixed $container, mixed $definitions): ?bool
{
}

function symfony_rust_extension_merge(mixed $container, mixed $definitions, mixed $aliases): ?array
{
}

function symfony_rust_extension_passes(mixed $container): ?array
{
}

function symfony_rust_compiler_passes(mixed $passes): ?array
{
}

function symfony_rust_factory_class(mixed $definition): array|true|null
{
}

function symfony_rust_decorator_arguments(#[SensitiveParameter] mixed $definition): bool|int
{
}

/**
 * Return the outer and inner tags, an empty array for no matches,
 * or null if the original PHP loop must handle the transfer.
 *
 * @return array{array, array}|array{}|null
 */
function symfony_rust_decorator_transfer(#[SensitiveParameter] mixed $tags, mixed $names): ?array
{
}

function symfony_rust_decorator_order(#[SensitiveParameter] mixed $builder): ?array
{
}

function symfony_rust_tagged_entry(#[SensitiveParameter] mixed $attributes, mixed $id, mixed $needsDefault): ?array
{
}

function symfony_rust_tagged_order(#[SensitiveParameter] mixed $rows): ?array
{
}

function symfony_rust_tagged_references(#[SensitiveParameter] mixed $rows): ?array
{
}

function symfony_rust_tagged_class_map(#[SensitiveParameter] mixed $rows): ?array
{
}

/**
 * Tag names keep their PHP array key type, including numeric keys.
 * False preserves global functions already selected by the PHP method.
 */
function symfony_rust_service_tag_names(#[SensitiveParameter] mixed $builder, mixed $unused): array|false|null
{
}

/**
 * Merge the behavior tags of two bundles. False requests the global PHP
 * functions, null leaves function resolution to the original call site.
 */
function symfony_rust_behavior_tags(mixed $existing, mixed $added): array|false|null
{
}

function symfony_rust_tagged_services(#[SensitiveParameter] mixed $builder, mixed $name, mixed $throwOnAbstract): ?array
{
}

function symfony_rust_tagged_resources(#[SensitiveParameter] mixed $builder, mixed $name, mixed $throwOnAbstract): ?array
{
}

function symfony_rust_locator_leaf(#[SensitiveParameter] mixed $value): bool
{
}

function symfony_rust_locator_keys(#[SensitiveParameter] mixed $values): ?array
{
}

function symfony_rust_binding_leaf(mixed $definition): bool
{
}

function symfony_rust_alias_entries(mixed $aliases): ?string
{
}

function symfony_rust_factory_tables(mixed $dumper): string|array|null
{
}

function symfony_rust_factory_entries(mixed $definitions, mixed $ids, mixed $used, mixed $tag, mixed $mode): string|array|null
{
}

function symfony_rust_constructor_arguments(mixed $dumper, mixed $values, mixed $bound): array|int|null
{
}

function symfony_rust_inline_graph(mixed $builder, mixed $definition, mixed $minBound): array|true|null
{
}

function symfony_rust_inline_variables(mixed $dumper, mixed $id, mixed $input): array|true|null
{
}

function symfony_rust_container_header(mixed $dumper, mixed $code, mixed $bound): string|int|null
{
}

function symfony_rust_parameter_block(mixed $code, mixed $section, mixed $bound): ?string
{
}

function symfony_rust_parameter_defaults(mixed $dumper, mixed $bag, mixed $bound): array|int|null
{
}

function symfony_rust_parameter_dump(mixed $dumper, mixed $name, mixed $bound): string|int|null
{
}

function symfony_rust_parameter_export(mixed $dumper, mixed $values, mixed $indent, mixed $bound): string|array|int|null
{
}

function symfony_rust_parameter_metadata(mixed $values, mixed $deprecated, mixed $bound): string|int|null
{
}

function symfony_rust_array_dump(mixed $dumper, mixed $values, mixed $interpolate, mixed $bound): string|int|null
{
}

function symfony_rust_closure_dump(mixed $dumper, mixed $value, mixed $bound): string|array|int|null
{
}

function symfony_rust_env_closure_dump(mixed $dumper, mixed $argument, mixed $bound): string|int|null
{
}

function symfony_rust_iterator_dump(mixed $dumper, mixed $values, mixed $bound): string|array|int|null
{
}

function symfony_rust_expression_dump(mixed $dumper, mixed $definition, mixed $bound): string|array|int|null
{
}

function symfony_rust_locator_dump(mixed $dumper, mixed $argument, mixed $bound): string|array|int|null
{
}

function symfony_rust_service_conditionals(mixed $dumper, mixed $value, mixed $bound): array|int|false|null
{
}

function symfony_rust_function_configurator(mixed $name, mixed $variable): ?string
{
}

function symfony_rust_service_configurator(mixed $dumper, mixed $values, mixed $variable, mixed $bound): string|int|null
{
}

function symfony_rust_service_accessor(mixed $dumper, mixed $id, mixed $bound, mixed $setup = null): string|false|null
{
}

function symfony_rust_unshared_factory(mixed $definition, mixed $key, mixed $bound, mixed $body = null): string|false|null
{
}

function symfony_rust_proxy_factory(mixed $dumper, mixed $definition, mixed $id, mixed $factoryCode, mixed $bound): string|int|null
{
}

function symfony_rust_service_class(mixed $dumper, mixed $definition, mixed $bound): string|int|true|null
{
}

function symfony_rust_service_header(mixed $dumper, mixed $id, mixed $definition, mixed $bound): array|int|null
{
}

function symfony_rust_service_block(mixed $code, mixed $bound): string|false|null
{
}

function symfony_rust_circular_methods(mixed $dumper, mixed $values, mixed $definition, mixed $id, mixed $bound): array|int|null
{
}

function symfony_rust_service_methods(mixed $dumper, mixed $values, mixed $variable, mixed $bound): string|int|null
{
}

function symfony_rust_service_properties(mixed $dumper, mixed $values, mixed $variable, mixed $bound): string|int|null
{
}

function symfony_rust_service_call(mixed $dumper, mixed $id, mixed $reference): object|string|array|true|null
{
}

function symfony_rust_include_builtins(): bool
{
}

function symfony_rust_service_includes(mixed $files, mixed $included, mixed $layout): string|array|null
{
}

/**
 * @return ($exported is true ? list<string>|string|null : string|bool|null)
 */
function symfony_rust_dumper_text(mixed $value = null, mixed $exported = false): string|array|bool|null
{
}

function symfony_rust_literal_builtins(): bool
{
}

function symfony_rust_object_factory(mixed $dumper, mixed $callable, mixed $bound): string|int|null
{
}

function symfony_rust_instance_binding(mixed $dumper, mixed $target, mixed $prefix): ?int
{
}

function symfony_rust_instance_expression(mixed $dumper, mixed $target, mixed $arguments): string|bool|null
{
}

function symfony_rust_instance_guard(mixed $slot, mixed $simple): ?string
{
}

function symfony_rust_instance_sharing(mixed $dumper, mixed $id, mixed $definition, mixed $simple, mixed $proxy, mixed $bound): array|false|null
{
}

function symfony_rust_directory_plan(mixed $pattern, mixed $optional): ?array
{
}

function symfony_rust_relative_path(mixed $dumper, mixed $value, mixed $bound): string|int|false|null
{
}

function symfony_rust_simple_root(mixed $dumper, mixed $id, mixed $definition): ?bool
{
}

function symfony_rust_instance_statement(mixed $dumper, mixed $definition, mixed $prefix, mixed $bound, bool $expressions = false): string|int|false|null
{
}

function symfony_rust_literal_class(mixed $literal): ?string
{
}

function symfony_rust_proxy_candidates(mixed $definitions): bool|int|null
{
}

function symfony_rust_trivial_instance(mixed $definition): bool|int|null
{
}

function symfony_rust_synthetic_entries(mixed $definitions): ?string
{
}

function symfony_rust_preload_classes(mixed $dumper, mixed $definition, mixed $bound): array|int|null
{
}

function symfony_rust_private_ids(mixed $ids, mixed $definitions): ?array
{
}

function symfony_rust_finalize_ids(mixed $ids, mixed $definitions, mixed $aliases): ?array
{
}

function symfony_rust_removed_entries(mixed $ids, mixed $files): ?string
{
}

function symfony_rust_inherited_methods(mixed $class): ?array
{
}

function symfony_rust_dumper_method(#[SensitiveParameter] mixed $id, #[SensitiveParameter] mixed $used): ?string
{
}

function symfony_rust_dumper_variable(mixed $index, mixed $reserved): string|array|null
{
}

function symfony_rust_order_constraints(#[SensitiveParameter] mixed $items, mixed $constraints, mixed $aliases, mixed $before, mixed $after, mixed $priorities): ?array
{
}

function symfony_rust_service_binding(#[SensitiveParameter] mixed $bindings, mixed $hint, mixed $target, mixed $parsed, mixed $variable): object|false|null
{
}

function symfony_rust_positional_definition(mixed $definition): bool
{
}

function symfony_rust_definition_arguments(#[SensitiveParameter] mixed $signature, #[SensitiveParameter] mixed $arguments): ?array
{
}

function symfony_rust_checked_arguments(mixed $definition): bool
{
}

function symfony_rust_checked_references(mixed $builder, mixed $value, mixed $root): bool
{
}

function symfony_rust_reference_skip(mixed $definition): ?bool
{
}

function symfony_rust_definition_calls(mixed $definition, mixed $calls, mixed $current): ?array
{
}

function symfony_rust_definition_has(mixed $calls, mixed $method): ?bool
{
}

function symfony_rust_definition_without(mixed $calls, mixed $method): array|false|null
{
}

function symfony_rust_parameter_escape(mixed $value): array|string|null
{
}

function symfony_rust_parameter_unescape(mixed $value): array|string|null
{
}

function symfony_rust_parameter_failed(): void
{
}

function symfony_rust_parameter_walk(#[SensitiveParameter] mixed $values, #[SensitiveParameter] mixed $bag, mixed $root): array|int|string|true|null
{
}

function symfony_rust_parameter_tokens(string $value): array|string|false|null
{
}

function symfony_rust_factory_begin(): Closure|array|null
{
}

function symfony_rust_factory_message(string $id, ?string $caller, array $factories): ?string
{
}

function symfony_rust_factory_types(): ?array
{
}

function symfony_rust_locator_service(): mixed
{
}

function symfony_rust_locator_types(array $map): ?array
{
}

/**
 * Compile one service's kernel.reset declarations into method tuples.
 */
function symfony_rust_reset_methods(mixed $tags, mixed $substring): ?array
{
}

function symfony_rust_tagged_reset(mixed $service, mixed $methods, mixed $shutdown): array|false|null
{
}

/**
 * Name the only method to call on a service, or list the calls: a name, or
 * the tuple of a method that receives the shutdown flag. False means that
 * there is nothing to call, and null that PHP must read the list of methods.
 *
 * @return non-empty-string|non-empty-list<non-empty-string|array{string, bool, 'flag'}>|false|null
 */
function symfony_rust_reset_call(mixed $service, mixed $methods, mixed $shutdown): array|string|false|null
{
}

/**
 * Call the reset methods of the services that a compiled container holds,
 * from the given position. True means that all the services are reset, and
 * false that PHP must run the iterator: no method was called. Otherwise, PHP
 * must reset the service at the returned position, and call again with the
 * next one. The variable $service always holds the current service, as in a
 * loop. The variable $throwable receives the first exception if it is null.
 *
 * @param list<array{bool, string, string}> $sources
 */
function symfony_rust_reset_services(mixed $resetter, mixed $container, mixed $sources, mixed $position, mixed &$service, mixed &$throwable): int|bool
{
}

/**
 * Build the URI of an exact RequestContext with a normalized query string.
 */
function symfony_rust_context_uri(mixed $context, #[SensitiveParameter] mixed $query): ?string
{
}

/**
 * Add the parameters of a route to the attributes of a request, with those
 * of the URL in "_route_params". False means that PHP must do it.
 */
function symfony_rust_route_assign(#[SensitiveParameter] mixed $attributes, #[SensitiveParameter] mixed $parameters): bool
{
}

function symfony_rust_container_reset(mixed $service, mixed $shutdown, mixed $resetter): ?int
{
}

function symfony_rust_container_rollback(): ?bool
{
}

function symfony_rust_container_creation(): array|string|bool|null
{
}

function symfony_rust_container_service(): object|string|null
{
}

function symfony_rust_container_available(): bool
{
}

function symfony_rust_exception_status(#[SensitiveParameter] mixed $response): ?bool
{
}

function symfony_rust_default_argument(#[SensitiveParameter] mixed $argument): ?array
{
}

function symfony_rust_session_argument(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $argument): object|false|null
{
}

function symfony_rust_request_argument(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $argument): array|false|null
{
}

function symfony_rust_resolve_attributes(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $parameters, #[SensitiveParameter] mixed $resolvers): ?array
{
}

function symfony_rust_resolve_plain_arguments(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $parameters, #[SensitiveParameter] mixed $resolvers): ?array
{
}

function symfony_rust_leading_resolvers(mixed $resolvers, #[SensitiveParameter] mixed $parameters): ?array
{
}

function symfony_rust_argument_attribute(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $argument, mixed $sites): ?array
{
}

function symfony_rust_dispatch_cached(#[SensitiveParameter] mixed $dispatcher, #[SensitiveParameter] mixed $event, #[SensitiveParameter] mixed $eventName): bool
{
}

function symfony_rust_kernel_event_required(#[SensitiveParameter] mixed $dispatcher, #[SensitiveParameter] mixed $name): bool
{
}

function symfony_rust_route_plain_match(#[SensitiveParameter] mixed $matcher, #[SensitiveParameter] mixed $route, #[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $methods): ?bool
{
}

function symfony_rust_route_attributes(#[SensitiveParameter] mixed $route, #[SensitiveParameter] mixed $name, #[SensitiveParameter] mixed $captures): ?array
{
}

function symfony_rust_route_defaults(#[SensitiveParameter] mixed $params, #[SensitiveParameter] mixed $defaults): ?array
{
}

function symfony_rust_route_dynamic_selection(#[SensitiveParameter] mixed $rows, #[SensitiveParameter] mixed $matches, #[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $context = null): ?array
{
}

function symfony_rust_route_host_selection(#[SensitiveParameter] mixed $rows, #[SensitiveParameter] mixed $host, #[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $context = null): array|int|null
{
}

function symfony_rust_route_path_selection(#[SensitiveParameter] mixed $rows, #[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $context): array|int|null
{
}

function symfony_rust_route_static_selection(#[SensitiveParameter] mixed $rows, #[SensitiveParameter] mixed $host, #[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $context = null): array|int|null
{
}

function symfony_rust_route_scheme_builtin(): bool
{
}

function symfony_rust_route_scheme(#[SensitiveParameter] mixed $query, #[SensitiveParameter] mixed $route): ?bool
{
}

function symfony_rust_route_method_builtin(): bool
{
}

function symfony_rust_route_method(#[SensitiveParameter] mixed $request, #[SensitiveParameter] mixed $methods): ?bool
{
}

function symfony_rust_route_prefix_builtin(): bool
{
}

function symfony_rust_route_prefix(#[SensitiveParameter] mixed $path, #[SensitiveParameter] mixed $compiled): ?bool
{
}

function symfony_rust_yaml_document(#[SensitiveParameter] mixed $yaml, int $limit, bool $tags): ?array
{
}

function symfony_rust_route_slash_builtin(): bool
{
}

function symfony_rust_route_slash(#[SensitiveParameter] mixed $pattern): ?array
{
}

function symfony_rust_alias_import(#[SensitiveParameter] mixed $collection, #[SensitiveParameter] mixed $aliases): object|false
{
}

function symfony_rust_route_import(#[SensitiveParameter] mixed $collection, #[SensitiveParameter] mixed $routes): object|false
{
}

function symfony_rust_route_values(#[SensitiveParameter] mixed $values): bool
{
}

function symfony_rust_route_generate(object $generator, string $name, #[SensitiveParameter] array $parameters, int $kind): ?string
{
}

/**
 * Match a path with the tables of a CompiledUrlMatcher.
 *
 * Null means that PHP must do it. The other results are the parameters of a
 * route, the allowed methods, the path of the error when there is no route,
 * false without any route for "/", or the path, the parameters and the scheme
 * of a redirection.
 */
function symfony_rust_route_match(object $matcher, string $path): array|string|false|null
{
}

function symfony_rust_route_url(object $generator, string $name, #[SensitiveParameter] array $parameters, int $kind): ?string
{
}

/**
 * The same with a number that has decimals and with a relative path.
 *
 * Null means that PHP must generate the URL. False means that no route has
 * this name. A router only gets a URL or null.
 */
function symfony_rust_route_link(object $generator, string $name, #[SensitiveParameter] array $parameters, int $kind): string|false|null
{
}

/**
 * Do the work of UrlGenerator::doGenerate(), including its errors.
 *
 * Null means that PHP must do it. An array is an error: it contains the missing
 * parameters, the message of the exception, or a message for the logger with
 * its context.
 *
 * @return string|array{list<string>|string}|array{string, array<string, mixed>}|null
 */
function symfony_rust_route_render(object $generator, array $variables, array $defaults, array $tokens, #[SensitiveParameter] array $parameters, string $name, int $kind, array $hostTokens, array $schemes): string|array|null
{
}

function symfony_rust_validates(object $validator, #[SensitiveParameter] mixed $value, ?array $initialized, string|object|array|null $groups = null): bool|array
{
}

function symfony_rust_violations(object $validator, #[SensitiveParameter] mixed $value, ?array $initialized, string|object|array|null $groups = null): bool|array
{
}

function symfony_rust_validate_value(object $validator, #[SensitiveParameter] mixed $value, ?array $initialized, string|object|array|null $groups = null): bool|array|null
{
}

function symfony_rust_validate_constraints(object $validator, #[SensitiveParameter] mixed $value, object|array $constraints, string|object|array|null $groups = null): bool|array|null
{
}

function symfony_rust_validate_properties(object $context, #[SensitiveParameter] object $object, object $metadata, string $path, array $groups, int $position): int|false|null
{
}

function symfony_rust_read_path(object|array $root, #[SensitiveParameter] mixed $path, array $cache): mixed
{
}

function symfony_rust_normalize_object(object $normalizer, mixed $data, ?string $format, array $context): ?array
{
}

function symfony_rust_denormalize_object(object $normalizer, mixed $data, string $class, ?string $format, array $context): ?object
{
}

function symfony_rust_json_path(string $query, #[SensitiveParameter] string $json, bool $functions): ?array
{
}

function symfony_rust_csv_decode(#[SensitiveParameter] string $data, mixed $delimiter, mixed $enclosure, mixed $separator, ?array $names): ?array
{
}

function symfony_rust_csv_encode(#[SensitiveParameter] array $data, mixed $delimiter, mixed $enclosure, mixed $separator, array $headers, mixed $formulas, mixed $bom, mixed $endOfLine, bool $headerRow): ?string
{
}

function symfony_rust_normalize_list(object $serializer, mixed $data, ?string $format, array $context): ?array
{
}

/** @return string|array{mixed}|null */
function symfony_rust_serialize_json(object $serializer, mixed $data, ?string $format, array $context): string|array|null
{
}

function symfony_rust_xml_decode(#[SensitiveParameter] string $data, array $context, array $defaults): array|string|null
{
}

function symfony_rust_xml_encode(#[SensitiveParameter] array $data, array $context, array $defaults): ?string
{
}

function symfony_rust_json_boundaries(#[SensitiveParameter] string $contents, int $offset, bool $isDict, int $skip, int $limit): ?array
{
}

function symfony_rust_json_duplicate_keys(#[SensitiveParameter] string $contents, #[SensitiveParameter] mixed $data): ?bool
{
}

function symfony_rust_json_split(#[SensitiveParameter] string $chunk, int $position, int $offset, int $limit): ?array
{
}

/**
 * @param list<string> $parameters
 */
function symfony_rust_mime_header(string $name, #[SensitiveParameter] string $body, #[SensitiveParameter] array $parameters, int $maxLineLength): ?string
{
}

function symfony_rust_mime_plain(#[SensitiveParameter] string $text): bool
{
}

function symfony_rust_mime_qp(#[SensitiveParameter] string $string, string $charset, int $firstLineOffset, int $maxLineLength, bool $isHeader): ?string
{
}

function symfony_rust_mime_parameter(#[SensitiveParameter] string $string, string $charset, int $firstLineOffset, int $maxLineLength): ?string
{
}

/**
 * @param class-string $class
 */
function symfony_rust_error_plain_class(string $class): bool
{
}

function symfony_rust_error_trace(#[SensitiveParameter] array $trace, array $model): ?array
{
}

function symfony_rust_json_split_dict(#[SensitiveParameter] string $chunk, int $position, int $offset, int $limit): ?array
{
}

function symfony_rust_object_mapper_read(#[SensitiveParameter] object $source, array $names, int $start, array $metadata, ?object $accessor): ?array
{
}

function symfony_rust_object_mapper_arguments(#[SensitiveParameter] object $source, array $parameters, array $metadata, ?object $accessor): array
{
}

function symfony_rust_object_mapper_write(object $target, #[SensitiveParameter] array $values): int
{
}

function symfony_rust_object_mapper_set(object $target, #[SensitiveParameter] array $values, array $delegated, array $metadata, ?object $accessor): int
{
}

/**
 * @template T of object
 *
 * @param class-string<T> $target
 *
 * @return T|null
 */
function symfony_rust_object_mapper_copy(#[SensitiveParameter] object $source, string $target, array $names, array $metadata, ?object $accessor, array $dates): ?object
{
}

/**
 * @return list<mixed>|null
 */
function symfony_rust_object_mapper_construct(#[SensitiveParameter] object $source, array $parameters, array $names, array $metadata, ?object $accessor, array $dates): ?array
{
}

function symfony_rust_uid_convert(string $uid, int $length): ?string
{
}

/**
 * Create the object that Uuid::fromString() returns. Null means that PHP must
 * do it: the identifier is not valid, or its class is not loaded yet.
 */
function symfony_rust_uuid_create(#[SensitiveParameter] mixed $uuid): mixed
{
}

/**
 * Create the object that Ulid::fromString() returns, under the same conditions.
 */
function symfony_rust_ulid_create(#[SensitiveParameter] mixed $ulid): mixed
{
}

/**
 * Write a UUID of the RFC 9562 format in lower case. False means that it does
 * not have this format.
 */
function symfony_rust_uuid_normalize(#[SensitiveParameter] mixed $uuid): string|false
{
}

/**
 * Read the 16 bytes of a UUID of the RFC 9562 format. Null means that it does
 * not have this format.
 */
function symfony_rust_uuid_to_binary(#[SensitiveParameter] mixed $uuid): ?string
{
}

/**
 * Read the 16 bytes of a ULID in upper case. Null means that it is not valid.
 */
function symfony_rust_ulid_to_binary(#[SensitiveParameter] mixed $ulid): ?string
{
}

function symfony_rust_json_stream_plan(string $path): ?int
{
}

/**
 * @return string|array{string, array}|null
 */
function symfony_rust_json_stream_start(int $plan, #[SensitiveParameter] mixed $data, object $transformers, array $options): string|array|null
{
}

function symfony_rust_json_stream_chunk(int $plan, #[SensitiveParameter] mixed $data, object $transformers, array $options, mixed &$state, mixed &$key): ?string
{
}

function symfony_rust_json_stream_error(int $plan): string
{
}

/**
 * Returns the accessor when getValue() must do the whole call, and the object when only readProperty() can read the name.
 */
function symfony_rust_read_value(object $accessor, #[SensitiveParameter] object|array $root, #[SensitiveParameter] mixed $path): mixed
{
}

/**
 * Returns the same, and PHP_INT_MIN when symfony_rust_read_last() tells what to do.
 */
function symfony_rust_get_value(object $accessor, #[SensitiveParameter] object|array $root, #[SensitiveParameter] mixed $path): mixed
{
}

/**
 * @return array{list<string>, list<int>, list<bool>, list<bool>}|null
 */
function symfony_rust_path_parts(string $path): ?array
{
}

/**
 * Returns true after a write, false when PHP must do everything, or the name of the method to call or of the key to write.
 * Returns an array for an object and its method, or for two keys.
 *
 * @return array{object|string, string}|string|bool
 */
function symfony_rust_write_value(object $accessor, #[SensitiveParameter] object|array $root, #[SensitiveParameter] mixed $path, #[SensitiveParameter] mixed $value): array|string|bool
{
}

/**
 * Returns the value, or an object and the name that readProperty() must read, or null when PHP must follow the path.
 *
 * @return array{0: mixed, 1?: string}|null
 */
function symfony_rust_read_last(object $accessor, #[SensitiveParameter] object|array $root, #[SensitiveParameter] mixed $path): ?array
{
}

/**
 * Returns null when PHP must call supportsEncoding() and needsNormalization() for JSON.
 *
 * Otherwise both return true without any effect: this tells whether the encoder is a JsonEncoder.
 */
function symfony_rust_encodes_json(object $serializer): ?bool
{
}

/**
 * Returns false when the fallback converter decides.
 */
function symfony_rust_converted_name(object $converter, string $property, string $class, array $context): string|false|null
{
}

/**
 * Returns the same, or the key of the names in an array when PHP must find this name.
 *
 * @return string|false|array{string}|null
 */
function symfony_rust_name_or_key(object $converter, string $property, string $class, array $context): string|false|array|null
{
}

/**
 * @return array<int, bool>|null
 */
function symfony_rust_known_normalizers(array $cache, #[SensitiveParameter] mixed $value, ?string $format): ?array
{
}

/**
 * Reads and normalizes the attributes of an object, or returns null before it calls any PHP code when they need the PHP implementation.
 */
function symfony_rust_normalize_attributes(object $normalizer, #[SensitiveParameter] object $data, string $class, ?string $format, array $context, array $attributes): array|ArrayObject|null
{
}

/**
 * Returns 0, 1 when the attributes have nothing of their own, or 3 when some values can also skip the serializer.
 */
function symfony_rust_attribute_steps(object $normalizer, #[SensitiveParameter] object $data, string $class, ?string $format, array $context, ?array $metadata, array $attributes): int
{
}

function symfony_rust_is_normalized(#[SensitiveParameter] mixed $value, object $serializer, ?string $format): bool
{
}

function symfony_rust_child_context(object $normalizer, array $context, string $attribute): ?array
{
}
