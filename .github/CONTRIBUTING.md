# Contributing to Siteinel for Laravel

Thank you for helping. Every change comes in as a pull request from your own fork, as either a **bug fix** or a **feature**. Please follow the [code of conduct](https://github.com/Siteinel/.github/blob/main/CODE_OF_CONDUCT.md).

**Found a security problem, or a way past the protection?** Do not open an issue or a pull request. [Report it privately](https://github.com/Siteinel/siteinel-laravel/security/advisories/new).

## Before you start

- **Bug:** look through the [issues](https://github.com/Siteinel/siteinel-laravel/issues) first, and open one if it is new.
- **Feature:** open an issue and wait for an answer before you write code, so that you do not work on something we cannot take.
- **A typo or a small fix:** open the pull request right away.

## Set up

You need PHP 8.5 or newer with `sodium` and `pdo_sqlite`, plus Composer and Git. When you fork, keep **Copy the `main` branch only** unchecked: you need `dev`.

```bash
git clone https://github.com/YOUR-NAME/siteinel-laravel.git && cd siteinel-laravel
git remote add upstream https://github.com/Siteinel/siteinel-laravel.git && git fetch upstream
git switch -c bug/short-name upstream/dev       # or feature/short-name
composer install
```

## Make a change

1. Start from the newest `dev`, never from `main`. `main` holds the released version.
2. Keep it to one bug or one feature, and add a test that fails without your change.
3. Run the checks. All three have to pass:

   ```bash
   composer test      # Pest
   composer format    # Pint
   composer analyse   # PHPStan
   ```

4. Push the branch to your fork and open a pull request into **`dev`**, with a title that starts with `fix:` or `feat:`.

The first test run waits until the maintainer allows it. Only the maintainer merges and makes releases. Your commits are combined into one, with you as its author.

- Do not change the version number.
- Never put real visitors' IP addresses, keys or setup codes in code, tests or issues. For examples use `192.0.2.1` or `2001:db8::1`.
- You may use AI tools. Say so in the pull request, and only send code that you understand and have tested yourself.

## License

Your contribution is licensed under [GPL-2.0-or-later](../LICENSE.txt), like the package.
