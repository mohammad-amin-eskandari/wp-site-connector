# Contributing

Thanks for considering a contribution to WP Site Connector.

## Before opening a pull request

1. Describe the problem and expected behavior.
2. Keep changes focused and preserve backward compatibility for existing option keys, database tables, and the legacy MCP route unless a migration is included.
3. Do not commit OAuth credentials, Bearer tokens, customer data, database dumps, or production URLs containing private information.
4. Escape and validate values at WordPress trust boundaries; use WordPress APIs and capability/nonce checks for admin actions.
5. Update the English and Persian documentation when behavior or settings change.
6. Run the available PHP syntax check:

   ```bash
   find . -type f -name '*.php' -print0 | xargs -0 -n1 php -l
   ```

7. Test on a staging WordPress site, including without WooCommerce and, when relevant, with WooCommerce active.

## Pull request checklist

- [ ] The change is scoped and documented.
- [ ] No secrets or personal data are included.
- [ ] Existing installations and legacy route behavior have been considered.
- [ ] PHP syntax checks pass.
- [ ] Relevant WordPress/WooCommerce behavior has been tested on staging, or the untested area is stated clearly.

By contributing, you agree that your contributions are distributed under the repository's GPL-2.0-or-later license.
