<?php

declare(strict_types=1);

namespace Fastor\Http;

use Fastor\Exceptions\HttpException;

/** Serves the files of a directory. See HttpVerbs::static(). @internal */
final readonly class StaticFiles
{
    private string $root;

    public function __construct(string $directory, private ?int $maxAge = null)
    {
        $root = realpath($directory);
        if ($root === false || !is_dir($root)) {
            throw new \InvalidArgumentException("$directory is not a directory");
        }
        $this->root = $root;
    }

    public function __invoke(Request $request, Response $response, string $path): Response
    {
        // Neither .env and .git, nor source code, end up in public on purpose.
        $file = preg_match('~(^|/)\.|\.php$|\0~i', $path) === 1 ? false : realpath("$this->root/$path");
        if ($file === false || !str_starts_with($file, $this->root . DIRECTORY_SEPARATOR) || !is_file($file)) {
            throw new HttpException(404);
        }

        clearstatcache(true, $file); // Workers live long, and files change.
        $etag = sprintf('W/"%x-%x"', filemtime($file), filesize($file));
        $response
            ->header('ETag', $etag)
            ->header('Cache-Control', $this->maxAge === null ? 'no-cache' : "public, max-age=$this->maxAge")
            ->header('X-Content-Type-Options', 'nosniff');
        $known = array_map(trim(...), explode(',', (string) $request->header('if-none-match', '')));

        return in_array($etag, $known, true) ? $response->status(304)->end() : $response->file($file);
    }
}
