# kaly-di integration

The kaly-di integration is included by default when creating the extension:

```php
(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create()))->run();
```

Pass `analyzerPlugins: []` when a project does not use kaly-di:

```php
Kaly\Mago\KalyExtension::create(analyzerPlugins: []);
```

The integration does not require `lekoala/kaly-di` to be installed in the
project running the rule. The analyzed consumer normally has the package.

## Verified static coverage

The current plugin intentionally inspects explicit `Definitions::bind()` calls.
It does not try to prove the whole runtime container graph.

When both the abstract and concrete arguments are statically resolved class
constants, it can report a known incompatible implementation:

```php
$definitions->bind(LoggerInterface::class, FileLogger::class);
```

When the optional inline parameter array is a literal array with statically
known string keys, it compares those names with the concrete constructor:

```php
$definitions->bind(
    LoggerInterface::class,
    FileLogger::class,
    ['path' => '/var/log/app.log'],
);
```

Unknown constructor parameter names are reported. Values whose inferred and
declared scalar types cannot overlap are also reported. The type check covers
`bool`, `int`, `float`, `string`, `null` and their unions. The constructor's
native declaration supplies the expected type.

Each inline declaration is checked independently. For example, a later
`parameters()` call can overwrite a value at runtime, while the original
`bind()` still reports the invalid inline value.

## Deliberate boundaries

The plugin does not currently validate these kaly-di 0.7 behaviors:

- `parameter()`, `parameters()`, `defaults()` or `parametersFromEnv()` calls;
- `instance()` object services, `factory()` registrations and closure parameter
  values, including values wrapped in `Literal`;
- `remove()`, `rebind()`, `alias()`, `bindConvention()`, callbacks or merge
  collisions;
- closures and dynamically assembled arrays;
- incomplete class hierarchies, mixed or overlapping types;
- whether the complete container graph can be resolved at runtime.

kaly-di 0.7 has no separate `Deferred` API in the reviewed source: lazy service
construction uses `factory()` closures, and configured parameter closures are
evaluated when the consuming object is built unless wrapped in `Literal`. Those
results are only known when executed. Keep kaly-di's own fail-fast configuration
exceptions, composition tests and runtime validation for those behaviors.

Do not suppress valid kaly-di runtime errors because static analysis is quiet:
the plugin is an additional check for explicit literal bindings, not a container
proof.
