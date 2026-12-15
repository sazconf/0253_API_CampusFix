<?php

declare(strict_types=1);

namespace App\Utils;

use finfo;
use InvalidArgumentException;
use RuntimeException;

/**
 * Validates and stores uploaded images in a private server filesystem directory outside public/.
 */
final class ImageStorage
{
    private const ALLOWED_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const ALLOWED_SUBDIRECTORIES = ['complaints', 'completions'];

    private string $baseDir;
    private int $maxSizeBytes;

    /** @var string[] */
    private array $allowedMimeTypes;

    /**
     * @param string[]|null $allowedMimeTypes
     */
    public function __construct(
        ?string $baseDir = null,
        ?int $maxSizeBytes = null,
        ?array $allowedMimeTypes = null
    ) {
        $projectRoot = dirname(__DIR__, 2);
        $configuredBase = $baseDir ?? (string) Config::get('upload.base_path', 'storage/uploads');
        $resolvedBase = self::isAbsolutePath($configuredBase)
            ? rtrim($configuredBase, '/\\')
            : $projectRoot . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configuredBase), '/\\');

        $publicRoot = $projectRoot . DIRECTORY_SEPARATOR . 'public';
        $normBase = strtolower(str_replace('\\', '/', $resolvedBase));
        $normPublic = strtolower(str_replace('\\', '/', $publicRoot));
        if ($normBase === $normPublic || str_starts_with($normBase, $normPublic . '/')) {
            throw new RuntimeException('Upload storage directory must reside outside public document root.');
        }

        $this->baseDir = $resolvedBase;
        $this->maxSizeBytes = $maxSizeBytes ?? (int) Config::get('upload.max_size_bytes', 5242880);
        $configuredMimes = $allowedMimeTypes ?? (array) Config::get('upload.allowed_mime_types', array_keys(self::ALLOWED_EXTENSIONS));
        $this->allowedMimeTypes = array_values(array_intersect(
            array_map(static fn (mixed $m): string => strtolower(trim((string) $m)), $configuredMimes),
            array_keys(self::ALLOWED_EXTENSIONS)
        ));
    }

    public function getBaseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * Validate actual image content, size, and MIME type and persist under private storage.
     *
     * @param array<string, mixed> $file Standard $_FILES item (or synthetic test equivalent)
     * @return string Relative storage path (e.g. "complaints/abc123.png")
     */
    public function store(array $file, string $subdirectory): string
    {
        if (!in_array($subdirectory, self::ALLOWED_SUBDIRECTORIES, true)) {
            throw new InvalidArgumentException("Invalid upload subdirectory: {$subdirectory}");
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw HttpException::unprocessableEntity('Validation failed.', [
                    'photo' => ['The uploaded image exceeds the 5 MB maximum allowed size.'],
                ]);
            }

            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['Invalid or incomplete image upload.'],
            ]);
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['Uploaded image file could not be read.'],
            ]);
        }

        $actualSize = filesize($tmpName);
        if ($actualSize === false || $actualSize <= 0) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['Uploaded image file is empty.'],
            ]);
        }

        if ($actualSize > $this->maxSizeBytes) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['The uploaded image must not exceed 5 MB.'],
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string) $finfo->file($tmpName));
        if (!in_array($detectedMime, $this->allowedMimeTypes, true)) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['Only valid JPEG, PNG, and WebP images are allowed.'],
            ]);
        }

        $imageInfo = @getimagesize($tmpName);
        if (!is_array($imageInfo) || strtolower((string) ($imageInfo['mime'] ?? '')) !== $detectedMime) {
            throw HttpException::unprocessableEntity('Validation failed.', [
                'photo' => ['Uploaded file failed actual image content validation.'],
            ]);
        }

        $extension = self::ALLOWED_EXTENSIONS[$detectedMime];
        $targetDir = $this->baseDir . DIRECTORY_SEPARATOR . $subdirectory;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Failed to create private upload directory.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = $targetDir . DIRECTORY_SEPARATOR . $filename;

        $moved = is_uploaded_file($tmpName)
            ? @move_uploaded_file($tmpName, $destination)
            : @copy($tmpName, $destination);

        if (!$moved) {
            throw new RuntimeException('Failed to persist uploaded image.');
        }

        return $subdirectory . '/' . $filename;
    }

    /**
     * Safely resolve a stored relative path strictly within the private upload root.
     */
    public function resolveSafePath(string $relativePath): ?string
    {
        if (
            $relativePath === ''
            || str_contains($relativePath, "\0")
            || str_contains($relativePath, '..')
            || str_starts_with($relativePath, '/')
            || str_starts_with($relativePath, '\\')
            || preg_match('/^[a-zA-Z]:/', $relativePath) === 1
        ) {
            return null;
        }

        $realBase = realpath($this->baseDir);
        if ($realBase === false) {
            return null;
        }

        $candidate = $this->baseDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
        $realTarget = realpath($candidate);
        if ($realTarget === false || !is_file($realTarget)) {
            return null;
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/') . '/';
        $normalizedTarget = str_replace('\\', '/', $realTarget);
        if (!str_starts_with($normalizedTarget, $normalizedBase)) {
            return null;
        }

        return $realTarget;
    }

    /**
     * Detect actual MIME type of a stored safe image file.
     */
    public function detectMimeType(string $safeAbsolutePath): string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = strtolower((string) $finfo->file($safeAbsolutePath));
        return in_array($mime, array_keys(self::ALLOWED_EXTENSIONS), true) ? $mime : 'application/octet-stream';
    }

    /**
     * Remove a previously stored relative file if it safely resolves inside the upload base.
     */
    public function delete(?string $relativePath): void
    {
        if ($relativePath === null || trim($relativePath) === '') {
            return;
        }

        $safePath = $this->resolveSafePath($relativePath);
        if ($safePath !== null && is_file($safePath)) {
            @unlink($safePath);
        }
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[a-zA-Z]:[\\\\\\/]/', $path) === 1;
    }
}
