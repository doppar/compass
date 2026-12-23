<p align="center">
    <a href="https://doppar.com" target="_blank">
        <img src="https://raw.githubusercontent.com/doppar/doppar/7138fb0e72cd55256769be6947df3ac48c300700/public/logo.png" width="400">
    </a>
</p>

<p align="center">
<a href="https://github.com/doppar/compass/actions/workflows/tests.yml"><img src="https://github.com/doppar/compass/actions/workflows/tests.yml/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/doppar/compass"><img src="https://img.shields.io/packagist/dt/doppar/compass" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/doppar/compass"><img src="https://img.shields.io/packagist/v/doppar/compass" alt="Latest Stable Version"></a>
<a href="https://github.com/doppar/compass/blob/HEAD/LICENSE.md"><img src="https://img.shields.io/github/license/doppar/compass" alt="License"></a>
</p>

## About Doppar Compass

Doppar Compass adds full-text search to your models. Mark the fields to search with `#[Indexed]`, and Compass keeps the search index in step with your data.

```php
#[Indexed('title', weight: 3)]
#[Indexed('body')]
#[Indexed('status', searchable: false, filterable: true)]
class Post extends Model
{
    use Searchable;
}

$posts = Post::locate('fast framework')->where('status', 'published')->paginate(15);
```

It searches your own MySQL, PostgreSQL or SQLite database out of the box. Meilisearch, Typesense, Elasticsearch, Algolia and TNTSearch are one setting away, with no change to your code.

## Installation

```bash
composer require doppar/compass
```

Register the launcher in `runtime/config/app.php`:

```php
"launchers" => [
    // ...
    \Doppar\Compass\CompassLauncher::class,
],
```

## Documentation

Read the documentation from doppar official site [Doppar Compass](https://doppar.com/versions/4.x/doppar-compass)

---

## Contributing

Thank you for considering contributing to the Doppar framework! The contribution guide can be found in the [Doppar documentation](https://doppar.com/versions/4.x/contributions).

## Code of Conduct

In order to ensure that the Doppar community is welcoming to all, please review and abide by the [Code of Conduct](https://doppar.com/versions/4.x/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/doppar/framework/security/policy) on how to report security vulnerabilities.

## License

The Doppar framework is open-sourced software licensed under the [MIT license](LICENSE.md).
