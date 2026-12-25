<?php

declare(strict_types=1);

namespace Fastor\Http;

/**
 * A file of a multipart form. The server deletes it after the request, so move
 * it or read it before that.
 *
 *     $app->post('/avatar', function (UploadedFile $avatar) {
 *         $avatar->moveTo('/data/avatars/' . bin2hex(random_bytes(16)));
 *     });
 */
final readonly class UploadedFile
{
    /**
     * @param string $path Where the server stored it for now.
     * @param string $name Name the client gave it. Never use it as a path.
     * @param string $type Content type according to the client. It may be wrong on purpose.
     */
    public function __construct(
        public string $path,
        public string $name,
        public string $type,
        public int $size,
        public int $error = UPLOAD_ERR_OK,
    ) {}

    /** @internal @param array<string, mixed> $file One entry in the shape of $_FILES. */
    public static function fromArray(array $file): self
    {
        return new self(
            (string) ($file['tmp_name'] ?? ''),
            (string) ($file['name'] ?? ''),
            (string) ($file['type'] ?? ''),
            (int) ($file['size'] ?? 0),
            (int) ($file['error'] ?? UPLOAD_ERR_OK),
        );
    }

    public function contents(): string
    {
        $contents = $this->error === UPLOAD_ERR_OK ? @file_get_contents($this->path) : false;

        return $contents === false ? throw new \RuntimeException('The uploaded file is not available') : $contents;
    }

    /** Replaces an existing file. The directory must exist. */
    public function moveTo(string $target): void
    {
        if ($this->error !== UPLOAD_ERR_OK || !@rename($this->path, $target)) {
            throw new \RuntimeException("The uploaded file could not be moved to $target");
        }
        // Temporary files are only readable by their owner.
        @chmod($target, 0o666 & ~umask());
    }
}
