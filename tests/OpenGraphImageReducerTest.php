<?php

namespace APP\plugins\generic\openGraph\tests;

use APP\plugins\generic\openGraph\OpenGraphImageReducer;
use PKP\config\Config;
use PKP\tests\PKPTestCase;

class OpenGraphImageReducerTest extends PKPTestCase
{
    private string $directory;
    private OpenGraphImageReducer $reducer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/' . uniqid('openGraph', true);
        mkdir($this->directory);
        $this->reducer = new OpenGraphImageReducer();
    }

    protected function tearDown(): void
    {
        $this->reducer->removeAllCopies($this->directory);
        @rmdir($this->directory . '/openGraph');
        array_map('unlink', glob($this->directory . '/*'));
        rmdir($this->directory);
        parent::tearDown();
    }

    private function createNoisyPng(string $fileName, int $width, int $height): void
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(1);
        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        imagepng($image, $this->directory . '/' . $fileName, 1);
    }

    public function testShouldReduceHeavyImageWithinWhatsAppLimits(): void
    {
        $this->createNoisyPng('cover.png', 1300, 1000);
        $originalHash = md5_file($this->directory . '/cover.png');

        $reduced = $this->reducer->getReducedFileName($this->directory, 'cover.png');

        self::assertMatchesRegularExpression('#^openGraph/cover\.png\.\d+\.jpg$#', $reduced);
        [$width, $height, $type] = getimagesize($this->directory . '/' . $reduced);
        self::assertLessThan(600000, filesize($this->directory . '/' . $reduced));
        self::assertGreaterThanOrEqual(300, $width);
        self::assertEqualsWithDelta(1.3, $width / $height, 0.01);
        self::assertSame(IMAGETYPE_JPEG, $type);
        self::assertSame($originalHash, md5_file($this->directory . '/cover.png'));
        self::assertCount(1, glob($this->directory . '/openGraph/*'));
    }

    public function testShouldKeepOriginalWhenItIsAlreadyLight(): void
    {
        imagepng(imagecreatetruecolor(400, 600), $this->directory . '/light.png');

        self::assertNull($this->reducer->getReducedFileName($this->directory, 'light.png'));
        self::assertCount(1, glob($this->directory . '/*'));
    }

    public function testShouldReuseReducedImageUntilOriginalChanges(): void
    {
        $this->createNoisyPng('cover.png', 600, 600);
        $reduced = $this->reducer->getReducedFileName($this->directory, 'cover.png');
        file_put_contents($this->directory . '/' . $reduced, 'cached');

        self::assertSame($reduced, $this->reducer->getReducedFileName($this->directory, 'cover.png'));
        self::assertSame('cached', file_get_contents($this->directory . '/' . $reduced));

        touch($this->directory . '/cover.png', time() + 10);
        $renewed = $this->reducer->getReducedFileName($this->directory, 'cover.png');
        $this->reducer->removeStaleCopies($this->directory);

        self::assertNotSame($reduced, $renewed);
        self::assertSame([$this->directory . '/' . $renewed], glob($this->directory . '/openGraph/*'));
    }

    public function testShouldRemoveOnlyCopiesOfDeletedImages(): void
    {
        $this->createNoisyPng('deleted.png', 600, 600);
        $this->createNoisyPng('kept.png', 600, 600);
        $this->reducer->getReducedFileName($this->directory, 'deleted.png');
        $kept = $this->reducer->getReducedFileName($this->directory, 'kept.png');
        unlink($this->directory . '/deleted.png');

        $this->reducer->removeStaleCopies($this->directory);

        self::assertSame([$this->directory . '/' . $kept], glob($this->directory . '/openGraph/*'));
        self::assertFileExists($this->directory . '/kept.png');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('orientations')]
    public function testShouldKeepTheDisplayedOrientation(int $orientation, int $width, int $height, array $redCorner): void
    {
        $this->createNoisyPng('noise.png', 1200, 800);
        $image = imagecreatefrompng($this->directory . '/noise.png');
        imagefilledrectangle($image, 0, 0, 300, 300, 0xFF0000);
        ob_start();
        imagejpeg($image, null, 98);
        $jpeg = ob_get_clean();
        $exif = "Exif\0\0II*\0" . pack('VvvvVvvV', 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
        file_put_contents($this->directory . '/photo.jpg', substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        $reduced = imagecreatefromjpeg($this->directory . '/' . $this->reducer->getReducedFileName($this->directory, 'photo.jpg'));

        self::assertSame($width > $height, imagesx($reduced) > imagesy($reduced));
        $x = $redCorner[0] ? imagesx($reduced) - 40 : 40;
        $y = $redCorner[1] ? imagesy($reduced) - 40 : 40;
        $color = imagecolorsforindex($reduced, imagecolorat($reduced, $x, $y));
        self::assertGreaterThan(200, $color['red']);
        self::assertLessThan(60, $color['green'] + $color['blue']);
    }

    public static function orientations(): array
    {
        return [
            [1, 1200, 800, [0, 0]], [2, 1200, 800, [1, 0]], [3, 1200, 800, [1, 1]], [4, 1200, 800, [0, 1]],
            [5, 800, 1200, [0, 0]], [6, 800, 1200, [1, 0]], [7, 800, 1200, [1, 1]], [8, 800, 1200, [0, 1]],
        ];
    }

    public function testShouldKeepOriginalWhenFileIsNotAReadableImage(): void
    {
        file_put_contents($this->directory . '/cover.svg', '<svg>' . str_repeat(' ', 700000) . '</svg>');

        self::assertNull($this->reducer->getReducedFileName($this->directory, 'cover.svg'));
        self::assertNull($this->reducer->getReducedFileName($this->directory, 'missing.png'));
    }

    private function createPngHeader(string $fileName, int $width, int $height, int $fileSize = 700000): void
    {
        $header = pack('N', 13) . 'IHDR' . pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);
        file_put_contents($this->directory . '/' . $fileName, "\x89PNG\r\n\x1a\n" . $header . str_repeat("\0", 700000));
        $file = fopen($this->directory . '/' . $fileName, 'r+');
        ftruncate($file, $fileSize);
        fclose($file);
    }

    private function createReducerThatMustNotReduce(int $memoryLimit): OpenGraphImageReducer
    {
        $reducer = new class () extends OpenGraphImageReducer {
            public $memoryLimit;

            protected function getMemoryLimit(): int
            {
                return $this->memoryLimit;
            }

            protected function reduce(string $sourcePath, int $fileSize): ?string
            {
                throw new \Exception('The image should not be decoded');
            }
        };
        $reducer->memoryLimit = $memoryLimit;
        return $reducer;
    }

    public function testShouldKeepOriginalWhenDimensionsAreInvalid(): void
    {
        $this->createPngHeader('width.png', 0, 100);
        $this->createPngHeader('height.png', 100, 0);
        $reducer = $this->createReducerThatMustNotReduce(256 * 1024 ** 2);

        self::assertNull($reducer->getReducedFileName($this->directory, 'width.png'));
        self::assertNull($reducer->getReducedFileName($this->directory, 'height.png'));
    }

    public function testShouldKeepOriginalWhenItIsTooLargeEvenWithUnlimitedMemory(): void
    {
        $this->createPngHeader('pixels.png', 6000, 5000);
        $this->createPngHeader('bytes.png', 1000, 1000, 30000001);
        $reducer = $this->createReducerThatMustNotReduce(-1);

        self::assertNull($reducer->getReducedFileName($this->directory, 'pixels.png'));
        self::assertNull($reducer->getReducedFileName($this->directory, 'bytes.png'));
    }

    public function testShouldKeepOriginalWhenMemoryIsInsufficient(): void
    {
        $this->createPngHeader('cover.png', 3307, 4677);

        self::assertNull($this->createReducerThatMustNotReduce(128 * 1024 ** 2)->getReducedFileName($this->directory, 'cover.png'));
    }

    public function testShouldDetectMissingJpegSupport(): void
    {
        $script = 'function import($class) {} require $argv[1]; $method = new ReflectionMethod($argv[2], "isSupported");'
            . ' $method->setAccessible(true); echo json_encode($method->invoke(new $argv[2]()));';
        $file = (new \ReflectionClass(OpenGraphImageReducer::class))->getFileName();
        $run = function (string $disabledFunctions) use ($script, $file) {
            return shell_exec(implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, '-d', 'disable_functions=' . $disabledFunctions, '-r', $script, '--', $file, OpenGraphImageReducer::class,
            ])));
        };

        self::assertSame('true', $run(''));
        self::assertSame('false', $run('imagejpeg'));
    }

    public function testShouldValidateTheSameContentsThatAreDecoded(): void
    {
        $this->createNoisyPng('cover.png', 500, 500);
        $reducer = new class () extends OpenGraphImageReducer {
            public $memoryLimit;

            protected function getMemoryLimit(): int
            {
                return $this->memoryLimit;
            }

            protected function prepareDirectory(string $directory): bool
            {
                $path = dirname($directory) . '/cover.png';
                $fileSize = filesize($path);
                imagepng(imagecreatetruecolor(1200, 1200), $path);
                file_put_contents($path, str_pad(file_get_contents($path), $fileSize, "\0"));
                return parent::prepareDirectory($directory);
            }
        };
        $reducer->memoryLimit = memory_get_usage(true) + 20 * 1024 ** 2;

        self::assertNull($reducer->getReducedFileName($this->directory, 'cover.png'));
    }

    public function testShouldNotDecodeTheImageWhenTheCopyCannotBeStored(): void
    {
        $this->createNoisyPng('cover.png', 600, 600);
        file_put_contents($this->directory . '/openGraph', '');

        self::assertNull($this->createReducerThatMustNotReduce(-1)->getReducedFileName($this->directory, 'cover.png'));
    }

    public function testShouldFollowTheProcessUmaskWhenNoneIsConfigured(): void
    {
        $this->createNoisyPng('cover.png', 600, 600);
        $configData = & Config::getData();
        $configuredUmask = $configData['files']['umask'] ?? null;
        $configData['files']['umask'] = '';
        $processUmask = umask(0022);

        $reduced = $this->reducer->getReducedFileName($this->directory, 'cover.png');

        umask($processUmask);
        $configData['files']['umask'] = $configuredUmask;
        self::assertSame(0644, fileperms($this->directory . '/' . $reduced) & 0777);
    }

    public function testShouldPreserveTemporaryFileOfAnotherRequest(): void
    {
        $this->createNoisyPng('cover.png', 600, 600);
        mkdir($this->directory . '/openGraph');
        $reducer = new class () extends OpenGraphImageReducer {
            protected function getTemporaryPath(string $reducedPath): string
            {
                return dirname($reducedPath) . '/cover.png.1.jpg.1.tmp';
            }
        };
        $temporaryPath = $this->directory . '/openGraph/cover.png.1.jpg.1.tmp';
        file_put_contents($temporaryPath, 'in use');

        self::assertNull($reducer->getReducedFileName($this->directory, 'cover.png'));
        self::assertSame('in use', file_get_contents($temporaryPath));
    }

    public function testShouldRemoveOnlyAbandonedTemporaryFiles(): void
    {
        mkdir($this->directory . '/openGraph');
        touch($this->directory . '/openGraph/a.png.1.jpg.1.tmp', time() - 7200);
        touch($this->directory . '/openGraph/b.png.1.jpg.2.tmp');
        touch($this->directory . '/openGraph/unrelated.txt', time() - 7200);

        $this->reducer->removeStaleCopies($this->directory);

        self::assertSame(['b.png.1.jpg.2.tmp', 'unrelated.txt'], array_values(array_diff(scandir($this->directory . '/openGraph'), ['.', '..'])));
        unlink($this->directory . '/openGraph/unrelated.txt');
    }

    public function testShouldRemoveCopiesWhenThePathHasBrackets(): void
    {
        $directory = $this->directory . '/public[1]';
        mkdir($directory . '/openGraph', 0777, true);
        touch($directory . '/openGraph/deleted.png.1.jpg');

        $this->reducer->removeStaleCopies($directory);

        self::assertFileDoesNotExist($directory . '/openGraph/deleted.png.1.jpg');
        rmdir($directory . '/openGraph');
        rmdir($directory);
    }
}
