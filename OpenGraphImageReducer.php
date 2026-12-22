<?php

namespace APP\plugins\generic\openGraph;

use PKP\file\FileManager;

class OpenGraphImageReducer
{
    public const MAX_FILE_SIZE = 600000;
    public const MAX_SOURCE_SIZE = 30000000;
    public const MAX_PIXELS = 25000000;
    public const MIN_WIDTH = 300;
    public const MAX_WIDTH = 1200;
    public const QUALITIES = [85, 75, 65];
    public const BYTES_PER_PIXEL = 10;

    public const COPIES_DIRECTORY = 'openGraph';
    public const TEMPORARY_FILE_LIFETIME = 3600;

    public function getReducedFileName(string $directory, string $fileName): ?string
    {
        $sourcePath = $directory . '/' . $fileName;
        if (!$this->isTooHeavy($sourcePath)) {
            return null;
        }

        $reducedFileName = self::COPIES_DIRECTORY . '/' . $fileName . '.' . filemtime($sourcePath) . '.jpg';
        $reducedPath = $directory . '/' . $reducedFileName;
        if (is_file($reducedPath)) {
            return $reducedFileName;
        }

        $fileSize = filesize($sourcePath);
        if (!$this->canReduce($sourcePath, $fileSize) || !$this->prepareDirectory(dirname($reducedPath))) {
            return null;
        }

        $contents = $this->reduce($sourcePath, $fileSize);
        if ($contents === null || !$this->store($contents, $reducedPath)) {
            return null;
        }
        return $reducedFileName;
    }

    public function removeStaleCopies(string $directory): void
    {
        foreach ($this->getCopies($directory) as $copyPath => [$fileName, $modifiedTime]) {
            $sourcePath = $directory . '/' . $fileName;
            if (!$this->isTooHeavy($sourcePath) || filemtime($sourcePath) !== $modifiedTime) {
                @unlink($copyPath);
            }
        }
        foreach ($this->getTemporaryFiles($directory) as $temporaryPath) {
            if ((int) @filemtime($temporaryPath) < time() - self::TEMPORARY_FILE_LIFETIME) {
                @unlink($temporaryPath);
            }
        }
    }

    public function removeCopiesOf(string $directory, array $fileNames): void
    {
        foreach ($this->getCopies($directory) as $copyPath => [$fileName]) {
            if (in_array($fileName, $fileNames, true)) {
                @unlink($copyPath);
            }
        }
    }

    public function removeAllCopies(string $directory): void
    {
        foreach (array_merge(array_keys($this->getCopies($directory)), $this->getTemporaryFiles($directory)) as $path) {
            @unlink($path);
        }
    }

    protected function getCopies(string $directory): array
    {
        $copies = [];
        foreach ($this->getFileNames($directory) as $name) {
            if (preg_match('/^(.+)\.(\d+)\.jpg$/', $name, $matches)) {
                $copies[$directory . '/' . self::COPIES_DIRECTORY . '/' . $name] = [$matches[1], (int) $matches[2]];
            }
        }
        return $copies;
    }

    protected function getTemporaryFiles(string $directory): array
    {
        $names = preg_grep('/\.\d+\.jpg\.[^\/]+\.tmp$/', $this->getFileNames($directory));
        return array_map(function ($name) use ($directory) {
            return $directory . '/' . self::COPIES_DIRECTORY . '/' . $name;
        }, array_values($names));
    }

    protected function getFileNames(string $directory): array
    {
        $copiesDirectory = $directory . '/' . self::COPIES_DIRECTORY;
        return is_dir($copiesDirectory) ? (scandir($copiesDirectory) ?: []) : [];
    }

    protected function isTooHeavy(string $path): bool
    {
        clearstatcache(true, $path);
        return is_file($path) && filesize($path) >= self::MAX_FILE_SIZE;
    }

    protected function canReduce(string $sourcePath, int $fileSize): bool
    {
        return $this->isSupported()
            && $fileSize <= self::MAX_SOURCE_SIZE
            && $this->canDecode(@getimagesize($sourcePath), $fileSize);
    }

    protected function canDecode($size, int $unreadBytes): bool
    {
        return $size
            && $size[0] > 0
            && $size[1] > 0
            && $size[0] * $size[1] <= self::MAX_PIXELS
            && $this->fitsInMemory($size[0], $size[1], $unreadBytes);
    }

    protected function isSupported(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
    }

    protected function reduce(string $sourcePath, int $fileSize): ?string
    {
        $contents = (string) @file_get_contents($sourcePath, false, null, 0, $fileSize + 1);
        if (strlen($contents) !== $fileSize) {
            return null;
        }
        $size = @getimagesizefromstring($contents);
        if (!$this->canDecode($size, 0)) {
            return null;
        }
        $source = @imagecreatefromstring($contents);
        unset($contents);
        if (!$source) {
            return null;
        }

        $orientation = $this->getOrientation($sourcePath, $size[2]);
        $minimumWidth = min(self::MIN_WIDTH, $size[0]);
        $width = min(self::MAX_WIDTH, $size[0]);
        while (true) {
            $resized = null;
            $resized = $this->orient($this->resize($source, $width), $orientation);
            foreach (self::QUALITIES as $quality) {
                $contents = $this->encode($resized, $quality);
                if (strlen($contents) > 0 && strlen($contents) < self::MAX_FILE_SIZE) {
                    return $contents;
                }
            }
            if ($width <= $minimumWidth) {
                return null;
            }
            $width = max($minimumWidth, (int) ($width * 0.75));
        }
    }

    protected function resize(\GdImage $source, int $width): \GdImage
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $height = max(1, (int) round($sourceHeight * $width / $sourceWidth));
        $resized = imagecreatetruecolor($width, $height);
        imagefilledrectangle($resized, 0, 0, $width, $height, imagecolorallocate($resized, 255, 255, 255));
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
        return $resized;
    }

    protected function getOrientation(string $path, int $imageType): int
    {
        if ($imageType !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path);
        return (int) ($exif['Orientation'] ?? 1);
    }

    protected function orient(\GdImage $image, int $orientation): \GdImage
    {
        $angles = [3 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90];
        if (isset($angles[$orientation])) {
            $image = imagerotate($image, $angles[$orientation], 0);
        }
        if (in_array($orientation, [2, 5, 7])) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        return $image;
    }

    protected function encode(\GdImage $image, int $quality): string
    {
        ob_start();
        imagejpeg($image, null, $quality);
        return (string) ob_get_clean();
    }

    protected function prepareDirectory(string $directory): bool
    {
        if (!is_dir($directory) && is_writable(dirname($directory))) {
            @(new FileManager())->mkdir($directory);
            clearstatcache(true, $directory);
        }
        return is_dir($directory) && is_writable($directory);
    }

    protected function store(string $contents, string $reducedPath): bool
    {
        $temporaryPath = $this->getTemporaryPath($reducedPath);
        $file = @fopen($temporaryPath, 'xb');
        if (!$file) {
            return false;
        }
        $written = fwrite($file, $contents) === strlen($contents);
        $stored = fclose($file)
            && $written
            && (new FileManager())->setMode($temporaryPath, FileManager::FILE_MODE_MASK)
            && @rename($temporaryPath, $reducedPath);
        if (!$stored) {
            @unlink($temporaryPath);
        }
        return $stored;
    }

    protected function getTemporaryPath(string $reducedPath): string
    {
        return $reducedPath . '.' . uniqid('', true) . '.tmp';
    }

    protected function fitsInMemory(int $width, int $height, int $unreadBytes): bool
    {
        $limit = $this->getMemoryLimit();
        if ($limit <= 0) {
            return true;
        }
        $targetWidth = min(self::MAX_WIDTH, $width);
        $targetHeight = $height * $targetWidth / $width;
        $required = ($width * $height + $targetWidth * $targetHeight) * self::BYTES_PER_PIXEL + $unreadBytes;
        return memory_get_usage(true) + $required < $limit;
    }

    protected function getMemoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        $powers = ['k' => 1, 'm' => 2, 'g' => 3];
        return (int) $value * 1024 ** ($powers[strtolower(substr($value, -1))] ?? 0);
    }
}
