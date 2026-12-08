# Contribution Guide

Thank you for considering contributing to Laravel Sitemap! Please review the following guidelines before submitting a pull request.

For significant changes, please open an issue first so we can discuss the approach.

## Process

1. Fork the project
2. Create a new branch
3. Code, test, commit, and push
4. Open a pull request detailing your changes

## Guidelines

- Ensure the coding style passes by running `composer lint`.
- Send a coherent commit history, making sure each commit in your pull request is meaningful.
- You may need to [rebase](https://git-scm.com/book/en/v2/Git-Branching-Rebasing) to avoid merge conflicts.
- Please remember that we follow [SemVer](http://semver.org/).

## Setup

Clone your fork, then install the dev dependencies:

```bash
composer install
```

## Lint

Lint your code:

```bash
composer lint
```

## Tests

Run all tests:

```bash
composer test
```

CI runs lint and type coverage once on PHP 8.5 and Laravel 13 with Pest 5
and type-coverage plugin 5.0.1 or newer, which includes the cache-locking fix.
PHPStan and the test suite still run across the full compatibility matrix.
The type-coverage threshold remains 100%.

For local PHP 8.3 or Pest 4 compatibility testing, run the checks without type
coverage instead of `composer test`:

```bash
composer analyse
composer lint:check
composer test:unit
```
