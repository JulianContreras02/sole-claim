# 1. One package, not two

*2026-12-22*

The core works without any framework, and the integration with Laravel is a thin layer on top. They could be two packages.

## Decision

One repository and one package. The core is in `src/` and the bridge in `src/Laravel/`. No `illuminate/*` package is required: Composer only checks, through `conflict`, that the Laravel you already have is a supported one.

A tool fails the build if anything outside `src/Laravel/` names a class of Laravel, and the CI runs the tests of the core with Laravel uninstalled.

## Rejected

- **Two repositories.** Every change that touches both needs two reviews, two releases and an order between them.
- **One repository that publishes two packages through mirrors.** Three repositories and three releases to separate three files of PHP.
- **Only Laravel.** The hard part is SQL and does not need it.

## Consequences

Without Laravel you download a few files that are never loaded. And nobody sees two packages in Packagist, so the separation has to be explained here.
