# Native Mago contracts

Kaly Mago extends Mago's guarantees rather than duplicating its existing
capabilities.

Before introducing a custom architectural attribute, consider whether native
PHP syntax, PHPDoc annotations, Mago analysis, or Mago Guard already expresses
the required contract. This document describes native capabilities relevant to
Kaly Mago and explains when its additional contracts are useful.

For the broader decision guide covering PHP, analyzer, Guard, lint and Kaly
contracts, see [the kaly-mago agent skill](../skills/kaly-mago/SKILL.md).

## Inheritance restrictions: `@inheritors` and `@sealed`

Mago 1.67.0 supports two equivalent PHPDoc annotations for restricting
inheritance:

- `@inheritors`
- `@sealed`

Both populate the same native `permitted_inheritors` metadata.

### Restricting interface implementations

```php
/** @inheritors Success|Failure */
interface Result
{
}

final class Success implements Result
{
}

final class Failure implements Result
{
}

final class Pending implements Result
{
    // reported as invalid-implement
}
```

The equivalent declaration using `@sealed` is:

```php
/** @sealed Success|Failure */
interface Result
{
}
```

These annotations are interpreted by Mago's native analyzer. No extension or
additional architectural plugin is required:

```sh
vendor/bin/mago analyze
```

### Restricting class inheritance

```php
/** @inheritors SpecializedService */
class Service
{
}

class SpecializedService extends Service
{
}

class OtherService extends Service
{
    // reported as invalid-extend
}
```

Use PHP's native `final` keyword instead when no subclass should be permitted.

### Restricting trait usage

Native inheritance annotations also support restricting the consumers of a
trait:

```php
/** @inheritors Entity */
trait PersistenceHelpers
{
}

class Entity
{
    use PersistenceHelpers;
}

class Controller
{
    use PersistenceHelpers;
    // reported as invalid-trait-use
}
```

Kaly Mago's `#[Sealed]` attribute does not cover trait usage. Prefer native
Mago annotations for this requirement.

### Native inheritance semantics

Native Mago inheritance restrictions are not strict direct-descendant
allowlists. In Mago 1.67.0:

- abstract classes and traits always pass the immediate native permission
  check; for an abstract class inheriting a restriction, that restriction
  propagates and may instead be reported on its concrete descendants;
- interface-to-interface inheritance itself is not diagnosed, although the
  inherited restriction is still enforced when a concrete class implements the
  child interface;
- a concrete declaration may inherit when its own identity is permitted;
- it may also inherit when one of its parent classes, parent interfaces, or
  used traits is permitted;
- permitted-inheritor metadata is propagated through class and interface
  inheritance.

Consequently, the native annotation does not expose a strict direct-boundary
model. Unauthorized abstract or interface intermediates may be accepted at
their own declaration while the restriction reappears on concrete inheritors;
conversely, descendants of a permitted branch may be allowed even when they
are not themselves listed. In particular, a descendant that explicitly repeats
a root `implements` clause can still be permitted natively when one of its
ancestors is permitted.

Native permitted-inheritor metadata also participates in certain type
reconciliation operations. These annotations therefore serve both
architectural and type-analysis purposes.

The executable fixtures in `tests/native-contracts.php` verify the native
behaviors above with Mago alone, without loading Kaly Mago.

## Comparison with Kaly Mago's `#[Sealed]`

| Capability                                                    | Native `@inheritors` / `@sealed` | Kaly Mago `#[Sealed]`      |
| ------------------------------------------------------------- | -------------------------------- | -------------------------- |
| Restrict unauthorized concrete implementations                | Yes                              | Yes, for direct relations  |
| Reject an unauthorized abstract class at its own declaration  | No, exempted immediately         | Yes                        |
| Control strictly direct inheritance relationships             | No                               | Yes                        |
| Restrict interface-to-interface inheritance                   | No                               | Yes                        |
| Allow indirect descendants through a permitted open branch    | Yes                              | Yes                        |
| Compose branch-local contracts                                | Inherited metadata               | Independent contracts      |
| Restrict trait consumers                                      | Yes                              | No                         |
| Close every implementation of an interface with an empty list | No dedicated empty form          | Yes                        |
| Validate permissions as direct declarations                   | No                               | Yes                        |
| Participate in native type inference                          | Yes                              | No                         |
| Require Kaly Mago                                             | No                               | Yes                        |

## When to use Kaly Mago's `#[Sealed]`

Kaly Mago provides a different, declaration-level contract:

```php
use Kaly\Mago\Attribute\Sealed;

#[Sealed(Success::class, Failure::class)]
interface Result
{
}

final class Success implements Result
{
}

abstract class Failure implements Result
{
}
```

Only the explicitly permitted declarations may directly extend or implement
the sealed declaration. An unauthorized abstract class is rejected just like
an unauthorized concrete class:

```php
abstract class AlternativeResult implements Result
{
    // reported as kaly/sealed-violation
}
```

Permitted branches may remain deliberately open:

```php
final class NetworkFailure extends Failure
{
    // Allowed: not a direct implementation of Result.
}
```

An indirect descendant that explicitly repeats `implements Result` is treated
as a direct implementation of the root contract in Mago's native metadata and
must be authorized there. Alternatively, a permitted branch can declare its
own independent `Sealed` contract.

### Empty contracts

An empty `Sealed` attribute permits no direct descendants:

```php
#[Sealed]
interface InternalProtocol
{
}
```

PHP has no native final-interface declaration. This contract expresses that
no implementation should exist within the analyzed codebase.

### Declaration validation

Kaly Mago additionally validates that permitted declarations exist and
directly inherit from the sealed declaration. Invalid permissions, malformed
arguments, and redundant use on final classes produce explicit contract
diagnostics.

### Limitations

`#[Sealed]` is a static architectural contract. It does not:

- perform runtime enforcement;
- restrict trait usage;
- automatically close indirect branches;
- provide exhaustiveness guarantees;
- modify Mago's native type inference.

## Choosing the appropriate contract

| Requirement                                                   | Preferred mechanism        |
| ------------------------------------------------------------- | -------------------------- |
| Prevent all class inheritance                                 | PHP `final`                |
| Restrict permitted inheritors using native analyzer semantics | `@inheritors` or `@sealed` |
| Restrict trait consumers                                      | `@inheritors`              |
| Provide inheritance information to native type analysis       | `@inheritors` or `@sealed` |
| Restrict direct descendants without abstract-class exemptions | Kaly Mago `#[Sealed]`      |
| Restrict interface-to-interface inheritance                   | Kaly Mago `#[Sealed]`      |
| Independently control extension points in a hierarchy         | Kaly Mago `#[Sealed]`      |
| Disallow every implementation of an interface                 | Kaly Mago `#[Sealed]`      |

Do not mechanically replace native inheritance annotations with `#[Sealed]`.
They express different contracts, and neither is universally preferable.

## Expanding this document

Before adding another custom architectural contract, document the closest
native PHP, PHPDoc, analyzer, or Guard capability first. Verify the claimed
behavior with Mago-only fixtures where practical. Future sections can apply
the same discipline to visibility, purity, return values, API contracts,
architectural boundaries, and exhaustiveness.

## References

The behavior described here is based on Mago 1.67.0:

- [Native class-like metadata and inheritance permissions](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/metadata/class_like.rs)
- [PHPDoc annotation scanning](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/scanner/class_like.rs)
- [Inherited metadata propagation](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/populator/merge.rs)
- [Native inheritance diagnostics](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/src/statement/class_like/mod.rs)
- [Type reconciliation](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/src/reconciler/simple_negated_assertion_reconciler.rs)

Native behavior may evolve. Reassess the need for custom contracts when
upgrading Mago.
