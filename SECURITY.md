# Security

## Reporting a vulnerability

Please do not open a public issue. Use **Report a vulnerability** in the Security tab of this repository: [how it works](https://docs.github.com/en/code-security/security-advisories/guidance-on-reporting-and-writing-information-about-vulnerabilities/privately-reporting-a-security-vulnerability). Only the maintainer sees it.

Say which version you use, what an attacker could do and how to reproduce it. One person maintains this project in their own time.

## Which versions receive fixes

The latest one. While the library is `0.x`, there are no fixes for older versions.

## What the library trusts

- **The SQL of `Source::query()` is run as it is.** Do not build it with text from outside: pass the values as parameters.
- The name of the table is checked, and it comes from your configuration.
- The keys of the units, the outcomes and the reasons of the failures are stored as text and passed as parameters. A reason can contain the message of an exception: if yours carry secrets, pass your own text to `fail()`.
