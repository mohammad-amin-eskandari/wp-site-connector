# Security Policy

## Supported version

Security fixes should target the latest published release. Older versions may not receive backported fixes.

## Reporting a vulnerability

Please do not publish suspected vulnerabilities in a public issue. Use GitHub's **Private vulnerability reporting / Security Advisories** feature for this repository when it is enabled. Include the affected version, a clear impact description, reproducible steps, and any relevant logs with credentials and personal data removed.

Do not include live site credentials, OAuth client secrets, Bearer tokens, customer records, or database dumps in a report.

## Scope notes

The plugin handles WordPress content, Google OAuth tokens, site analytics, and (optionally) WooCommerce data. A report involving authentication, authorization, data exposure, token handling, SQL injection, stored/reflected XSS, CSRF, or unsafe write operations is especially relevant.

The project has not yet undergone an independent security audit. Please test security reports against the latest release and a supported WordPress/PHP environment where possible.
