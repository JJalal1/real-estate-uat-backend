# Reproduce the local moderation comparison

The comparison uses PureText **2.2.0**, reviewed at commit
[`b6228b52f54e6245cdcb33c888927fefa8cd6cc5`](https://github.com/YasserElgammal/pure-text/tree/b6228b52f54e6245cdcb33c888927fefa8cd6cc5).
Its dependency constraints permit Illuminate 13. No downgrade or project dependency change is required.

The harness loads four reviewed upstream files from a separate checkout after checking their SHA-256 hashes. It uses the existing backend vendor autoloader, an isolated container, in-memory configuration and a log spy. It does not boot Laravel, contact a service, inspect a database, or use production content. The password/token probe contains only fixed synthetic strings and demonstrates the third-party middleware's default behavior.

## Run

From the repository root, with PHP 8.4 and the existing backend lock dependencies installed:

```bash
git clone https://github.com/YasserElgammal/pure-text.git /tmp/aqer-pure-text-review
git -C /tmp/aqer-pure-text-review checkout --detach b6228b52f54e6245cdcb33c888927fefa8cd6cc5
php docs/fixtures/content-moderation-puretext-benchmark.php --pure-text=/tmp/aqer-pure-text-review --out=/tmp/aqer-moderation-comparison.json
```

If dependencies are absent, install the existing backend lock without running application setup scripts:

```bash
composer --working-dir=backend-api-runtime install --prefer-dist --no-interaction --no-scripts
```

Omit `--out` to print the full JSON to stdout. A summary goes to stderr. The benchmark reports observations; the application Unit tests remain the regression gate. Result hashes identify the harness, reviewed upstream files and exact local candidate files. Compare those hashes before attributing these results to a changed source.

## Interpretation

The 13-case synthetic corpus covers literal Arabic and English text, diacritics, mixed-script word boundaries, presentation forms, zero-width characters and scoped phrase exceptions. In the recorded run the candidate matched all 13 expected outcomes; PureText matched 11. The differences concern an Arabic exception containing diacritics and Arabic presentation forms. These counts are **not** real-world accuracy, precision, recall or comprehensive Yemeni-dialect coverage. The fixtures are not an approved production dictionary.

Performance measurements use 1,344 bytes of benign Arabic text and synthetic dictionaries of 100, 1,000 and 5,000 terms. Each warm result is the median of ten sequential calls on this host. PureText's default configuration and chunk size 25 encountered PCRE expression-size errors for these dictionary terms; its fail-closed response must not be interpreted as a successful benign classification. Chunk size 1 is measured separately as a supported adjustment. Timing depends on the host, dictionary and PCRE cache; these measurements are not capacity guarantees.

The candidate deliberately avoids automatic spelling/dialect/leetspeak policy guesses. Additional variants require explicitly approved rules. Neither this benchmark nor the disabled candidate engine completes the pending administration, human-review, retention and production-integration specification.
