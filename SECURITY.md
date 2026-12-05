# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 0.x (latest minor) | ✅ |

## Reporting a vulnerability

Please **do not** open a public issue for security problems.

Report them privately through GitHub: [Report a vulnerability](https://github.com/inovector/xoauth-php/security/advisories/new). Include:

- the affected version
- a description and the impact
- steps or code to reproduce

We acknowledge reports within 3 working days and aim to ship a fix within 30 days, depending on severity. You will be credited in the advisory unless you prefer otherwise.

**Never include real tokens, secrets or user data in a report.** If you have accidentally exposed X credentials, rotate them in the X Developer Console right away.

## Scope

In scope: this package's code. For example:
- leaking tokens or secrets in logs, exceptions or debug output
- sending credentials to a host other than the configured API
- weak PKCE or state generation
- request smuggling through user-controlled paths or parameters

Out of scope:
- vulnerabilities in the X API itself; report those to X
- vulnerabilities in your PSR-18 client; report those to its maintainers
- vulnerabilities in applications that misuse the package, for example by storing tokens unencrypted
