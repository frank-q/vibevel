# vibevel

> **Laravel, but make it vibes.**

**vibevel** is a port of [laravel/framework](https://github.com/laravel/framework) into **VIBES**, a programming language that sounds like a group chat and compiles to PHP 8.3. Every VIBES construct maps onto one PHP construct, so a ported class is still the same class at runtime.

This repository holds:

- the converted framework source, in [`src/Illuminate/`](src/Illuminate/), one `.vibe` file per PHP file in `laravel/framework`;
- the converter that produced it, in [`tools/`](tools/);
- the reports from the last conversion run, in [`reports/`](reports/).

The language itself is specified in its own repository: **[frank-q/vibe-spec](https://github.com/frank-q/vibe-spec)**.

> **Status: a draft port of source text.** Nothing here has been compiled or run. There is no compiler yet, so Laravel's own test suite has not been run against this code. Read [Status](#status) before relying on any of it.

## What VIBES looks like

Here is the first half of `Arr::get` from [`src/Illuminate/Collections/Arr.vibe`](src/Illuminate/Collections/Arr.vibe), as the converter wrote it:

```
out loud always can get(array, key, default = ghosted) {
    if not whoever.accessible(array) {
        serve value(default)
    }
    if is_null(key) {
        serve array
    }
    if whoever.exists(array, key) {
        serve array[key]
    }
    if not str_contains(key, '.') {
        serve value(default)
    }
    go thru explode('.', key) as segment {
        ...
```

The same lines in PHP, from `laravel/framework`:

```php
public static function get($array, $key, $default = null)
{
    if (! static::accessible($array)) {
        return value($default);
    }

    if (is_null($key)) {
        return $array;
    }

    if (static::exists($array, $key)) {
        return $array[$key];
    }

    if (! str_contains($key, '.')) {
        return value($default);
    }

    foreach (explode('.', $key) as $segment) {
        // ...
```

The rules are small. `.` replaces `->` and `::`. `$` is gone. `null`, `true` and `false` are `ghosted`, `yeah` and `nah`. `static` is `whoever`, and `self` is `my type`. Classes are characters, interfaces are expectations, and traits are energy. The full mapping is in the spec.

## Status

| | |
| --- | --- |
| PHP files in `laravel/framework` `src/Illuminate` | 1,678 |
| Converted to `.vibe` | 1,678 (1,676 converter output as it came out, 2 handled by hand) |
| Excluded | Blade templates and `resources/` view stubs (not application code) |
| Compiled or run | **No.** There is no compiler. |
| Read by hand | A sample only: `Support/Arr`, `Support/Str` (`slug`, `snake`, `trim`), `Collections/Traits/EnumeratesValues` (`operatorForWhere`), `Database/Schema/BlueprintState` (`update`) |
| Laravel test suite passing | Not checked. It cannot run without a compiler. |

The hand edits are `src/Illuminate/Support/helpers.vibe` (the `goto` in `retry` became a loop) and `src/Illuminate/Database/Schema/BlueprintState.vibe` (converted with the nested-`break` check relaxed, then read by hand). The two files the converter could not handle are listed in [`reports/port-failures.txt`](reports/port-failures.txt).

What is not decided yet, and where it is written down: operator precedence for the word operators, a form for `goto`, and what to do with attributes (`#[...]`). These are the open questions at the end of the spec.

## Repository layout

The top level mirrors [`laravel/framework`](https://github.com/laravel/framework). Every file in that repo, except files and directories whose names start with a dot, has a counterpart here at the same path:

- **A PHP file** `Foo.php` becomes `Foo.vibe`. The ported ones are real VIBES code; the rest are placeholders.
- **Any other file** `foo.json` becomes `foo.json.vibe`, so the extension stays visible.

A placeholder is two comment lines saying it is not ported and where the original is. Nothing else is in it. Files that were already here (our README, `tools/`, `reports/`) were not overwritten.

```
src/Illuminate/   ported framework (VIBES), same paths as laravel/framework's src/Illuminate
tools/            the converter (port.php), the batch driver (port-all.php), and mirror.py
reports/          output of the last full conversion run
tests/, types/, config/, ...   placeholders mirroring laravel/framework
reference/        (not committed) a shallow clone of laravel/framework
```

To regenerate the placeholders after the reference clone changes, run `python3 tools/mirror.py`. It never overwrites an existing file.

## Reproducing the port

Everything runs in the stock `php:8.3-cli` container. Nothing needs to be installed on the host except Docker and git.

```sh
# 1. Get the source the port was made from (not committed; ~280k lines of PHP)
git clone --depth 1 https://github.com/laravel/framework reference/laravel-framework

# 2. Convert the whole tree; writes src/ and reports/
docker run --rm --user "$(id -u):$(id -g)" -v "$PWD":/w -w /w php:8.3-cli \
  php tools/port-all.php /w/reference/laravel-framework/src /w/src \
  > reports/port-report.txt 2>&1
```

`port-all.php` writes `reports/port-failures.txt` with one line per file it could not convert, and the exception message for each.

Converting a single file:

```sh
docker run --rm --user "$(id -u):$(id -g)" -v "$PWD":/w -w /w php:8.3-cli \
  php tools/port.php /w/reference/laravel-framework/src/Illuminate/Support/Arr.php /w/out.vibe
```

Set `PORT_RELAX_BREAK=1` to skip the nested-`break` check in switch arms, for reviewing a file by hand.

## How the converter works

`tools/port.php` uses PHP's own tokenizer (`token_get_all`). It does not build a syntax tree. It walks the tokens, and it knows enough about statements, expressions, signatures and classes to write the VIBES form of each one. Where it can't, it stops and says why, rather than guessing.

Some things it does on purpose:

- Assignments are split by whether the name is already declared in the function, so `honestly` appears only on the first assignment.
- `switch` becomes `depends on x loosely`, because PHP compares `switch` cases with `==`. `match` stays `depends on x`, which is strict.
- A switch arm must end in `serve`, `yeet`, `skip` or a trailing `break`. Fallthrough is rejected.
- Docblocks are copied as `tea: … :tea` blocks, so PHPStan and Larastan still see them.

## Status of the tools

| Tool | Status |
| --- | --- |
| `tools/port.php` | Works on the whole tree; output is not verified by compiling. |
| `tools/port-all.php` | Works. |
| `vibec` (VIBES to PHP compiler) | **Not built.** Not planned for now. |
| `vibe port`, `vibe lint`, `vibe test` | **Not built.** |

## Contributing

Issues and pull requests are welcome, especially:

- reading a `.vibe` file against its PHP source and reporting a mistranslation;
- decisions on the open questions in the spec;
- ways to get the Laravel suite running against VIBES output.

Please keep changes to the spec in [vibe-spec](https://github.com/frank-q/vibe-spec), and changes to the converter or the port here.
