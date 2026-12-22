<?php

namespace APP\plugins\generic\openGraph\tests;

use APP\plugins\generic\openGraph\OpenGraphImageReducer;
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
}
