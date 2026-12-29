# 3. Its own small database port

*2026-12-22, completed on 2026-12-28*

The outcome of a unit and your own writes are committed together, so the library has to work inside **your** connection and respect the transaction that you may have open.

## Decision

An internal interface with six operations, and two adapters: PDO and the connection of Laravel. The rules of the transactions are written once, above them, and the same tests run through both.

- What the library does alone uses short transactions in `READ COMMITTED`, and refuses to start inside one of yours.
- Those are repeated up to five times, only after a deadlock or a serialization failure.
- What you write in `complete()` is never repeated.
- Before the commit it asks the engine whether the transaction is still valid: an error that somebody hid would make it save nothing, in silence.

The interface is `@internal`. Opening it later is compatible; closing it is not.

## Rejected

- **PDO alone.** Laravel counts its transactions in its own object. Behind its back, `DB::transaction()` and `DB::afterCommit()` would not know what is happening.
- **`doctrine/dbal`.** It keeps that count too, and in an application with Laravel it would be a second count over the same connection.
- **`illuminate/database` in the core.** It would be a dependency on Laravel for those who do not use it.

## Consequences

Asking before the commit costs one more query in each transaction. On MySQL there is one case that cannot be seen: a listener of `TransactionCommitting` that hides an error.
