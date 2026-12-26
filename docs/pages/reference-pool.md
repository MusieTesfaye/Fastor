# Pool

`Fastor\Runtime\Pool` lends connections. Each worker has its own. See [Databases](database.md).

## Options { #options }

| Option | Default | Meaning |
|---|---|---|
| `Closure $factory` | | opens a connection |
| `int $size` | `10` | how many can be open in one worker |
| `float $timeout` | `3.0` | seconds to wait for a free one. After that, the answer is 503 |
| `?Closure $check` | `SELECT 1` for PDO | does this connection still work? Returns true or false |
| `?Closure $reset` | rolls back open PDO transactions | cleans a connection before others get it |
| `float $maxLifetime` | `1800.0` | seconds after which a connection is replaced |
| `float $checkAfter` | `30.0` | seconds without use after which it is checked |

Without a `check`, a connection that is not PDO is replaced after an error or a long pause.

## Methods { #methods }

| Method | Meaning |
|---|---|
| `lease(): Generator` | for `provide()`: one connection for each request |
| `use(callable $callback): mixed` | borrow one for this function, and return its result |
| `get(): object`, `put(object $connection, bool $suspect)` | borrow and return by hand. `suspect` has it checked first |
| `clear(): void` | close those that nobody uses |
