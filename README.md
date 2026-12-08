<p align="center">
  <img alt="FastLara" src="resources/branding/logo-banner.png" width="500">
</p>

<p align="center"><strong>FastLara Serializable Closure</strong></p>
<p align="center">Efficient closure serialization for PHP.</p>

<p align="center"><strong>Fully sponsored by</strong></p>
<p align="center">
  <a href="https://layeron.dev">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="resources/branding/layeron-dark.png">
      <img alt="Layeron" src="resources/branding/layeron-light.png" width="160">
    </picture>
  </a>
</p>

## About

An optimized distribution of Laravel Serializable Closure for PHP 8.1 and later.

- Faster repeated deserialization of eligible capture-free closures.
- Bounded template caching with a fresh closure for each deserialization.
- Existing serialization formats, namespaces and signature validation.

## Installation

```bash
composer require fastlara/serializable-closure
```

Public Composer releases will be available after publication on Packagist. Release versions follow the corresponding upstream Serializable Closure versions.

### Migrating from Laravel Serializable Closure

If `laravel/serializable-closure` is a direct dependency, remove its requirement before installing the replacement:

```bash
composer remove laravel/serializable-closure --no-update
composer require fastlara/serializable-closure --with-all-dependencies
```

If it is only a transitive dependency, use the installation command above.

## Usage

```php
use Laravel\SerializableClosure\SerializableClosure;

SerializableClosure::setSecretKey($secret);

$serialized = serialize(new SerializableClosure(fn () => 'Hello'));
$closure = unserialize($serialized)->getClosure();

echo $closure();
```

As with the original package, only deserialize data from trusted sources. Closures defined in a REPL are not supported; place otherwise identical closures on separate source lines.

## License

FastLara Serializable Closure builds on Laravel Serializable Closure and the original [Opis Closure](https://github.com/opis/closure) project. It is independent of Laravel.

Licensed under the [MIT license](LICENSE.md).
