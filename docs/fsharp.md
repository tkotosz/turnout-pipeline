# Where it comes from

The library is **railway-oriented programming**: a flow as two tracks, steps that can fail
composed one after another, the error track running past the steps to where errors are handled.
The idea and the name are Scott Wlaschin's, from his talk and article
[Railway Oriented Programming](https://fsharpforfunandprofit.com/rop/) (F# for Fun and Profit,
2014). It is at home in F#, where it is written with a `Result` type and a few combinators. The
library follows it where it helps, and differs where PHP makes things simpler.

## The same things, by their other names

| Here | In F# and functional programming |
| --- | --- |
| a step returning `Value\|SomeError` | a switch function returning `Result<'Value, 'Error>` |
| `pipe()` | `bind`, Kleisli composition `>=>`; `map` for a step that cannot fail |
| `tee()` | `tee` |
| `pipeError()` | `mapError`, `orElse`, recovering |
| `BrokenPipe` | `tryCatch`, here for every step |
| `Pipeline<Request, Response, never>` | an exhaustive match on the error type |
| `Pipeline::choose()` | `choose` in Suave and Giraffe (a handler giving `None` declines); `Alternative`, `<\|>` |
| `Pipeline::each()` | `traverse`, stopping at the first error |
| `Pipeline::all()` | applicative combination of a record: `sequenceS` in fp-ts, `Effect.all({…})`; with positional parts `mapN`, `liftA2` |
| `Pipeline::validateAll()`, `validateEach()` | applicative validation: `Validation`, `Validated` |

## What is different

- **No `Result` type.** A step returns `User|UserNotFound`: PHP's union types already tell the
  value from the error, so there is nothing to wrap and unwrap.
- **Errors grow by themselves.** In F# a workflow's errors are mapped by hand into a bigger error
  type; here the union grows as steps are added, and shrinks as handlers take errors.
- **Exceptions are errors by default.** Every exception becomes a `BrokenPipe` on the error
  track, except in code marked `#[NoThrow]`, whose claim PHPStan checks.
- **The values come by name, and combining them is a step.** `all(['user' => $findUser,
  'orders' => $findOrders])` gives `array{user: User, orders: Orders}`, a record of the values,
  as in TypeScript's `Effect.all({ user, orders })`; F#, Haskell and Scala combine positionally,
  with a function (`mapN`). Here the function is the next step, so any work it does shows on the
  board like any step's.
- **Validation collects domain errors only.** `validateAll` and `validateEach` gather every
  problem into one `Invalid`; a `BrokenPipe` is not a validation problem, and is given as it is.
