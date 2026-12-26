# Command line

```text
fastor init                    writes a main.php to start from
fastor dev [file] [options]    for development
fastor run [file] [options]    for production
fastor --version               shows the versions of Fastor, PHP and the server extension
```

The file is `main.php`, or `app.php` if there is none.

| | `dev` | `run` |
|---|---|---|
| Documentation | yes | no |
| Messages of exceptions | yes | no |
| Listens on | this computer | all interfaces |
| Restarts after a change | yes | no |

| Option | Variable | Default |
|---|---|---|
| `--host` | `FASTOR_HOST` | see above |
| `--port` | `PORT` | `8000` |
| `--workers` | `FASTOR_WORKERS` | one per CPU core |
| `--env` | `FASTOR_ENV` | `production` |
| `--no-reload` | | `dev` only: don't watch for changes |

The variables can be in a `.env` file next to `main.php`. Restarting after changes needs the `pcntl`
and `posix` extensions, and ignores `vendor/`, `node_modules/` and directories that start with a dot.

## Examples { #examples }

```bash
fastor dev api/server.php
fastor dev --port 9000
fastor run --host 127.0.0.1 --workers 4
```

## Which Fastor runs { #which }

Install the command once, with `composer global require fastor/fastor`. It looks for `vendor/autoload.php`
next to the file and in the directories above it:

- If the project has its own Fastor there, that version runs.
- If it only has other packages, they are loaded together with the global Fastor.
- If there is none, the global Fastor is all that is needed.

`vendor/bin/fastor` in a project does the same, for places without a global command, such as a Docker image.

`php main.php` works too, if the file itself loads `vendor/autoload.php`. It starts the server for
production.

## Update { #update }

```bash
composer global update fastor/fastor
```
