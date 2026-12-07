<div align="center">
    <h1>Laravel Sitemap</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/v/skyraptor/laravel-sitemap.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/php-v/skyraptor/laravel-sitemap.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://badge.laravel.cloud/badge/skyraptor/laravel-sitemap?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/skyraptor/laravel-sitemap/actions"><img alt="GitHub Workflow Status (master)" src="https://img.shields.io/github/actions/workflow/status/skyraptor/laravel-sitemap/tests.yml?branch=master&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/dt/skyraptor/laravel-sitemap.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Opinionated wrapper for Spatie Laravel Sitemap.

## Installation

You can install the package via Composer:

```bash
composer require skyraptor/laravel-sitemap
```

You may publish all of the package's resources at once:

```bash
php artisan vendor:publish --tag="laravel-sitemap"
```

Or, you may publish each resource individually:

### Publishing the Configuration File

```bash
php artisan vendor:publish --tag="laravel-sitemap-config"
```

### Publishing and Running the Migrations

```bash
php artisan vendor:publish --tag="laravel-sitemap-migrations"
php artisan migrate
```

## Usage

<!-- Add a basic usage example here. -->

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to Laravel Sitemap! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [Patrick Henninger](https://github.com/skyraptor)
- [All Contributors](../../contributors)

## License

Laravel Sitemap is open-sourced software licensed under the [MIT license](LICENSE.md).
