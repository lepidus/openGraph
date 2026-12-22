<?php

namespace APP\plugins\generic\openGraph;

class OpenGraphImageReducer
{
    public const MAX_FILE_SIZE = 600000;
    public const MIN_WIDTH = 300;
    public const MAX_WIDTH = 1200;
    public const QUALITIES = [85, 75, 65];
    public const BYTES_PER_PIXEL = 5;

    public function getReducedFileName(string $directory, string $fileName): ?string
    {
        $sourcePath = $directory . '/' . $fileName;
        if (!is_file($sourcePath) || filesize($sourcePath) < self::MAX_FILE_SIZE) {
            return null;
        }

        $reducedFileName = str_replace('.', '_', $fileName) . '_og.jpg';
        $reducedPath = $directory . '/' . $reducedFileName;
        if (is_file($reducedPath) && filemtime($reducedPath) === filemtime($sourcePath)) {
            return $reducedFileName;
        }

        $contents = $this->reduce($sourcePath);
        if ($contents === null || !$this->store($contents, $sourcePath, $reducedPath)) {
            return null;
        }
        return $reducedFileName;
    }

    protected function reduce(string $sourcePath): ?string
    {
        $size = @getimagesize($sourcePath);
        if (!$size || !function_exists('imagecreatefromstring') || !$this->fitsInMemory($size[0], $size[1])) {
            return null;
        }
        $source = @imagecreatefromstring(file_get_contents($sourcePath));
        if (!$source) {
            return null;
        }

        $minimumWidth = min(self::MIN_WIDTH, $size[0]);
        $width = min(self::MAX_WIDTH, $size[0]);
        while (true) {
            $resized = $this->resize($source, $width);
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
        imagefill($resized, 0, 0, imagecolorallocate($resized, 255, 255, 255));
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
        return $resized;
    }

    protected function encode(\GdImage $image, int $quality): string
    {
        ob_start();
        imagejpeg($image, null, $quality);
        return (string) ob_get_clean();
    }

    protected function store(string $contents, string $sourcePath, string $reducedPath): bool
    {
        $directory = dirname($reducedPath);
        if (!is_writable($directory)) {
            return false;
        }
        $temporaryPath = tempnam($directory, 'og_');
        if ($temporaryPath === false) {
            return false;
        }
        $stored = file_put_contents($temporaryPath, $contents) === strlen($contents)
            && chmod($temporaryPath, fileperms($sourcePath) & 0666)
            && touch($temporaryPath, filemtime($sourcePath))
            && rename($temporaryPath, $reducedPath);
        if (!$stored) {
            @unlink($temporaryPath);
        }
        clearstatcache(true, $reducedPath);
        return $stored;
    }

    protected function fitsInMemory(int $width, int $height): bool
    {
        $limit = $this->getMemoryLimit();
        if ($limit <= 0) {
            return true;
        }
        $targetWidth = min(self::MAX_WIDTH, $width);
        $targetHeight = $height * $targetWidth / $width;
        $required = ($width * $height + $targetWidth * $targetHeight) * self::BYTES_PER_PIXEL;
        return memory_get_usage(true) + $required < $limit;
    }

    protected function getMemoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        $powers = ['k' => 1, 'm' => 2, 'g' => 3];
        return (int) $value * 1024 ** ($powers[strtolower(substr($value, -1))] ?? 0);
    }
}
