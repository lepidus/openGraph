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

        self::assertSame('cover_png_og.jpg', $reduced);
        [$width, $height, $type] = getimagesize($this->directory . '/' . $reduced);
        self::assertLessThan(600000, filesize($this->directory . '/' . $reduced));
        self::assertGreaterThanOrEqual(300, $width);
        self::assertEqualsWithDelta(1.3, $width / $height, 0.01);
        self::assertSame(IMAGETYPE_JPEG, $type);
        self::assertSame($originalHash, md5_file($this->directory . '/cover.png'));
        self::assertCount(2, glob($this->directory . '/*'));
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
        $reducedPath = $this->directory . '/' . $this->reducer->getReducedFileName($this->directory, 'cover.png');
        $originalTime = filemtime($this->directory . '/cover.png');
        file_put_contents($reducedPath, 'cached');
        touch($reducedPath, $originalTime);
        clearstatcache();

        $this->reducer->getReducedFileName($this->directory, 'cover.png');
        self::assertSame('cached', file_get_contents($reducedPath));

        touch($this->directory . '/cover.png', $originalTime + 10);
        clearstatcache();
        $this->reducer->getReducedFileName($this->directory, 'cover.png');
        self::assertSame(IMAGETYPE_JPEG, getimagesize($reducedPath)[2]);
    }

    public function testShouldKeepOriginalWhenFileIsNotAReadableImage(): void
    {
        file_put_contents($this->directory . '/cover.svg', '<svg>' . str_repeat(' ', 700000) . '</svg>');

        self::assertNull($this->reducer->getReducedFileName($this->directory, 'cover.svg'));
        self::assertNull($this->reducer->getReducedFileName($this->directory, 'missing.png'));
    }
}
