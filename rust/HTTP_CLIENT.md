# HttpClient without the extension

HttpClient stays in PHP. Most of a request is spent in curl and on the network, so there is no native code here. One part was expensive for no reason: `CurlResponse::getInfo()` collected about 45 fields from curl, and merged them twice, each time Symfony needed one of them. A normal response did this three times before its first byte of content was returned.

[CurlResponse](../src/Symfony/Component/HttpClient/Response/CurlResponse.php) now asks curl for the single field when it is `error` or `http_code`, and for the three logged fields. It does so only while curl still has to complete the response. A completed response keeps its final state on the first read, as before. The fields also keep their order in the full array.

This applies with and without the extension.

## Checks

The [added tests](tests/CurlResponseInfoTest.php) pass on pinned PHP too. A local comparison of random calls on random responses (redirects, errors, compressed and slow bodies, cancellations, failed connections) covered 15,000 requests in each of three modes. The only differences were durations printed in connection errors.

## Measurements

The API Platform demo publishes an update and purges a cache when a review is created, which takes three HTTP requests. In-process medians of 200 requests with the extension, in millions of instructions:

| Request | PHP | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Create a review | 17.36 | 16.36 | 15.83 |
