# Working on naf/cache

Read [composer.json](composer.json), the
[shared workflow](https://github.com/nafphp/docs/blob/main/AGENT_WORKFLOW.md) and
[release procedure](https://github.com/nafphp/docs/blob/main/RELEASING.md).
In the workspace, those documents live under sibling `docs/`. Use an RC branch
for package changes and leave the merge to the maintainer.

NAF discovers this Composer `naf-plugin` and loads `src/config.php`,
`src/functions.php` and `bootstrap.php`. Cache pools are opened lazily.
`Psr\SimpleCache\CacheInterface` resolves to the default pool. Named pools
use `Naf\Cache\cache()` or `CacheManager`. Register PSR-6 pool factories
through `AdapterRegistry` before first resolving a pool.

Keep the data and tag markers in the same isolated store. Missing markers
must cause a miss. `remember()` captures tag markers before loading the value.
Keep markers out of the default item TTL and never reuse a marker on invalidation.
The consuming service controls transaction boundaries and authorization.

Run `composer test`, `composer style:check` and `composer validate --strict`.
To include Redis in the test run, point `NAF_CACHE_TEST_REDIS_DSN` at a disposable
Redis instance and install PhpRedis or Predis. CI covers PHP 8.3 through 8.5.
Follow the [shared PHP style](https://github.com/nafphp/docs/blob/main/CODE_STYLE.md).
