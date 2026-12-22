# Analyze kaly-tpl views with Mago

Mago can read `.phtml` files using its native PHP analyzer. Include the
directories that hold your templates and add `phtml` to the source
extensions. The full consumer setup — worker, extension host, template
extensions, and the two exclusions templates need — is:

```php
// .mago/worker.php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [new Kaly\Mago\Rule\TplEscapedOutputRule()],
)))->run();
```

```toml
version = "1.68"
php-version = "8.4"

[source]
paths = ["src", "modules", "templates"]
includes = [
    "vendor/lekoala/kaly-tpl/src",
    "vendor/lekoala/kaly-contracts/src",
]
extensions = ["php", "phtml"]
# kaly scaffold stubs under vendor are templates, not PHP: parsing them
# only produces noise.
excludes = ["**/scaffold/**"]

[extension-hosts.kaly]
command = ["php", ".mago/worker.php"]

[linter.rules.strict-types]
exclude = ["**/*.phtml"]
```


The narrow `includes` entries expose the template types without indexing every
vendor package. Add other vendor sources when template docblocks reference
their types.

That configuration is the price of entry for the lint track: a worker
file, an extension-host entry, `.phtml` in `extensions`, a `strict-types`
exclusion for templates, and a scaffold exclusion under `vendor`. A
runtime check inside kaly-tpl would need none of it, but would only cover
templates that actually render.

In a development environment, enable `ViewEngine::autoDocblock()` and render
the views you want to analyze. Managed PHPDoc generation does not require
`ViewEngine::debug()`; keep `debug()` for template freshness and error detail
when you need those behaviors. kaly-tpl writes PHPDoc for the observed
variables, including the view helpers, globals and shared capabilities. You can
also supply the `@var` annotations by hand. Run `vendor/bin/mago analyze` and
`vendor/bin/mago lint`.

With the supported Mago versions, the analyzer accepts a direct echo of a
`Kaly\Tpl\Html` value (`Stringable`); the `(string)` cast workaround is not
needed. Note that type analysis is not an escaping check: with
`@var array{title: string} $item`, `<?= $item['title'] ?>` analyzes cleanly while remaining unescaped — that is what
`kaly/tpl-escaped-output` reports. See the
[template escaping rule](rules.md#kalytpl-escaped-output) reference for exact
accepted forms and limitations.
