<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;

/**
 * Secure file upload handler (Section 5.3).
 * - Public images: JPEG/PNG/WebP <= 5 MB, max 4000x4000 px, reject animated WebP, EXIF orientation, GD re-encode.
 * - Private proofs: JPEG/PNG/WebP or PDF (%PDF-) <= 5 MB, stored outside webroot in proofsDir().
 */
final class Upload
{
    public const MAX_BYTES = 5 * 1024 * 1024; // 5 MB
    public const MAX_DIMENSION = 4000;

    /** @var string[] */
    private const ALLOWED_PUBLIC_FOLDERS = ['products', 'categories', 'blog', 'slides'];

    /**
     * @param array<string, mixed> $file $_FILES entry
     * @return string Stored random filename (basename only)
     */
    public static function savePublicImage(array $file, string $folder): string
    {
        if (!in_array($folder, self::ALLOWED_PUBLIC_FOLDERS, true)) {
            throw new ApiException(422, 'INVALID_UPLOAD_FOLDER', 'Unsupported image folder.');
        }

        $tmpPath = self::validateBaseUpload($file);
        self::rejectDangerousName((string) ($file['name'] ?? ''));

        $mime = self::detectImageMime($tmpPath);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new ApiException(422, 'INVALID_FILE_TYPE', 'Only JPEG, PNG, and WebP images are allowed.');
        }

        $destDir = MANASFRESH_ROOT . '/uploads/images/' . $folder;
        if (!is_dir($destDir) && !mkdir($destDir, 0755, true) && !is_dir($destDir)) {
            throw new ApiException(500, 'UPLOAD_FAILED', 'Unable to prepare upload directory.');
        }

        $ext = self::mimeToExt($mime);
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $destPath = $destDir . '/' . $filename;

        self::reencodeImage($tmpPath, $mime, $destPath);
        @chmod($destPath, 0644);
        return $filename;
    }

    /**
     * Saves a payment proof or wallet top-up screenshot to the private proofs directory.
     * Allows JPEG, PNG, WebP (re-encoded) or PDF (%PDF- verified, stored raw as attachment).
     *
     * @param array<string, mixed> $file $_FILES entry
     * @return string Stored random filename (basename only)
     */
    public static function savePrivateProof(array $file): string
    {
        $tmpPath = self::validateBaseUpload($file);
        self::rejectDangerousName((string) ($file['name'] ?? ''));

        $destDir = Config::proofsDir();
        if (!is_dir($destDir) && !mkdir($destDir, 0750, true) && !is_dir($destDir)) {
            throw new ApiException(500, 'UPLOAD_FAILED', 'Unable to prepare private storage directory.');
        }

        // Check PDF magic bytes first
        $head = self::readBytes($tmpPath, 16);
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->file($tmpPath);

        if (str_starts_with($head, '%PDF-') && $detectedMime === 'application/pdf') {
            $filename = bin2hex(random_bytes(16)) . '.pdf';
            $destPath = $destDir . '/' . $filename;
            $copied = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $destPath) : copy($tmpPath, $destPath);
            if (!$copied) {
                throw new ApiException(500, 'UPLOAD_FAILED', 'Failed to store uploaded PDF proof.');
            }
            @chmod($destPath, 0600);
            return $filename;
        }

        $mime = self::detectImageMime($tmpPath);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new ApiException(422, 'INVALID_FILE_TYPE', 'Payment proof must be a JPEG, PNG, WebP image or PDF (max 5 MB).');
        }

        $ext = self::mimeToExt($mime);
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $destPath = $destDir . '/' . $filename;

        self::reencodeImage($tmpPath, $mime, $destPath);
        @chmod($destPath, 0600);
        return $filename;
    }

    /**
     * Checks VP8X header animation bit (bit 1 of byte 20) in a WebP file.
     */
    public static function isAnimatedWebp(string $filePath): bool
    {
        $bytes = self::readBytes($filePath, 64);
        if (strlen($bytes) < 21) {
            return false;
        }
        if (substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            return false;
        }
        $chunkType = substr($bytes, 12, 4);
        if ($chunkType === 'VP8X') {
            $flags = ord($bytes[20]);
            // Animation flag is bit 1 (0x02)
            if (($flags & 0x02) !== 0) {
                return true;
            }
        }
        // Fallback check for ANIM chunk near start
        return str_contains($bytes, 'ANIM');
    }

    public static function streamPrivateProof(string $filename, ?string $downloadName = null): never
    {
        $safe = basename($filename);
        $path = Config::proofsDir() . '/' . $safe;
        if ($safe === '' || !is_file($path)) {
            throw new ApiException(404, 'FILE_NOT_FOUND', 'Proof file not found.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($path);
        $allowed = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mime, $allowed, true)) {
            $mime = 'application/octet-stream';
        }

        $display = $downloadName !== null ? basename($downloadName) : $safe;
        $display = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $display);

        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $display . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }

    /**
     * @param array<string, mixed> $file
     */
    private static function validateBaseUpload(array $file): string
    {
        if (!isset($file['error']) || is_array($file['error'])) {
            throw new ApiException(422, 'INVALID_UPLOAD', 'Invalid file upload.');
        }
        $err = (int) $file['error'];
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException(413, 'FILE_TOO_LARGE', 'File exceeds the 5 MB limit.');
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new ApiException(422, 'UPLOAD_ERROR', 'File upload failed. Please try again.');
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            throw new ApiException(422, 'EMPTY_FILE', 'Uploaded file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            throw new ApiException(413, 'FILE_TOO_LARGE', 'File must be 5 MB or smaller.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new ApiException(422, 'UPLOAD_ERROR', 'Temporary upload file is missing.');
        }
        return $tmp;
    }

    private static function rejectDangerousName(string $originalName): void
    {
        $base = basename($originalName);
        if ($base === '') {
            return;
        }
        if (preg_match('/\.(php[0-9]?|phtml|phar|svg|svgz|html|htm|js|sh|exe|htaccess)\b/i', $base)) {
            throw new ApiException(422, 'INVALID_FILE_TYPE', 'File type is not allowed.');
        }
    }

    private static function detectImageMime(string $path): string
    {
        $head = self::readBytes($path, 16);
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $finfoMime = (string) $finfo->file($path);

        if (str_starts_with($head, "\xFF\xD8\xFF") && $finfoMime === 'image/jpeg') {
            return 'image/jpeg';
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n") && $finfoMime === 'image/png') {
            return 'image/png';
        }
        if (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP' && $finfoMime === 'image/webp') {
            return 'image/webp';
        }

        return '';
    }

    private static function reencodeImage(string $tmpPath, string $mime, string $destPath): void
    {
        $info = @getimagesize($tmpPath);
        if (!is_array($info)) {
            throw new ApiException(422, 'INVALID_IMAGE', 'Uploaded file is not a valid image.');
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width <= 0 || $height <= 0 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new ApiException(422, 'IMAGE_DIMENSIONS_EXCEEDED', 'Image dimensions must be 4000 × 4000 px or smaller.');
        }

        if ($mime === 'image/webp' && self::isAnimatedWebp($tmpPath)) {
            throw new ApiException(422, 'ANIMATED_WEBP_NOT_ALLOWED', 'Animated WebP images are not supported. Please upload a static image.');
        }

        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmpPath),
            'image/png' => @imagecreatefrompng($tmpPath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmpPath) : false,
            default => false,
        };
        if (!$src) {
            throw new ApiException(422, 'INVALID_IMAGE', 'Unable to decode uploaded image.');
        }

        // Apply EXIF orientation for JPEGs before re-encoding strips metadata
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($tmpPath);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
            $rotated = match ($orientation) {
                3 => imagerotate($src, 180, 0),
                6 => imagerotate($src, -90, 0),
                8 => imagerotate($src, 90, 0),
                default => false,
            };
            if ($rotated !== false) {
                imagedestroy($src);
                $src = $rotated;
            }
        }

        $ok = false;
        if ($mime === 'image/jpeg') {
            $ok = imagejpeg($src, $destPath, 88);
        } elseif ($mime === 'image/png') {
            imagealphablending($src, false);
            imagesavealpha($src, true);
            $ok = imagepng($src, $destPath, 6);
        } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
            imagepalettetotruecolor($src);
            imagealphablending($src, true);
            imagesavealpha($src, true);
            $ok = imagewebp($src, $destPath, 86);
        }

        imagedestroy($src);

        if (!$ok || !is_file($destPath)) {
            throw new ApiException(500, 'UPLOAD_FAILED', 'Failed to save processed image.');
        }
    }

    private static function mimeToExt(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'bin',
        };
    }

    private static function readBytes(string $path, int $length): string
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return '';
        }
        $data = fread($fh, $length);
        fclose($fh);
        return is_string($data) ? $data : '';
    }
}
