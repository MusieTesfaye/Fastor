# Command line

```text
php vendor/bin/fastor init                    writes a main.php to start from
php vendor/bin/fastor dev [file] [options]    for development
php vendor/bin/fastor run [file] [options]    for production
php vendor/bin/fastor --version
```

The file is `main.php`, or `app.php` if there is none.

| | `dev` | `run`, `php main.php` |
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
