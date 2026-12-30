# HttpClient without the extension

HttpClient stays in PHP. Most of a request is spent in curl and on the network, so there is no native code here. One part was expensive for no reason: `CurlResponse::getInfo()` collected about 45 fields from curl, and merged them twice, each time Symfony needed one of them. A normal response did this twice before its first byte of content was returned, or three times with a logger.

[CurlResponse](../src/Symfony/Component/HttpClient/Response/CurlResponse.php) now makes a few small calls to curl when the field is `error` or `http_code`, and for the three logged fields. The first such read of a process still collects everything once, to learn the order of the fields. It does so only while curl still has to complete the response. A completed response keeps its final state on the first read, as before. The fields also keep their order in the full array.

Two cases need care. curl resets its status code when it retries a broken connection, so each short read refreshes the code that the response keeps. A response that asks for its sent headers with `CURLINFO_HEADER_OUT` has one more field, so it always takes the full read.

This applies with and without the extension.

## Checks

The [field tests](tests/CurlResponseInfoTest.php) and [state tests](tests/CurlResponseStateTest.php) pass on pinned PHP too. A local comparison of random calls on random responses (redirects, errors, compressed and slow bodies, cancellations, failed connections) covered 15,000 requests in each of three modes. The only differences were durations printed in connection errors.

## Measurements

The API Platform demo publishes an update and purges a cache when a review is created, which takes three HTTP requests. Instructions in millions, in one process on macOS arm64 with PHP 8.5, as the mean of two medians of 60 requests. Original Symfony takes 17.17:

| Create a review | Before | Now |
| --- | ---: | ---: |
| Without the extension | 17.29 | 16.56 |
| With the extension | 15.45 | 14.96 |
