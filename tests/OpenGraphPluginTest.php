<?php

import('lib.pkp.tests.PKPTestCase');
import('classes.publication.Publication');
import('plugins.generic.openGraph.OpenGraphPlugin');

class OpenGraphPluginTest extends PKPTestCase
{
    private $directory;
    private $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/' . uniqid('openGraph', true);
        foreach ([1, 2] as $contextId) {
            mkdir($this->directory . '/' . $contextId . '/openGraph', 0777, true);
            foreach (['old.png', 'other.png'] as $fileName) {
                $path = $this->directory . '/' . $contextId . '/' . $fileName;
                file_put_contents($path, str_repeat('a', 600000));
                touch($path, 1000);
                touch($this->directory . '/' . $contextId . '/openGraph/' . $fileName . '.1000.jpg');
            }
        }
        $this->plugin = new class () extends OpenGraphPlugin {
            public $settings = [];
            public $directory;

            public function getSetting($contextId, $name)
            {
                return $this->settings[$contextId][$name] ?? null;
            }

            public function updateSetting($contextId, $name, $value, $type = null)
            {
                $this->settings[$contextId][$name] = $value;
            }

            public function getCurrentContextId()
            {
                return 1;
            }

            protected function getImagesDirectory(int $contextId): string
            {
                return $this->directory . '/' . $contextId;
            }

            protected function getPublicationContextId($publication): int
            {
                return 2;
            }
        };
        $this->plugin->pluginPath = 'plugins/generic/openGraph';
        $this->plugin->directory = $this->directory;
    }

    protected function tearDown(): void
    {
        foreach ([1, 2] as $contextId) {
            array_map('unlink', glob($this->directory . '/' . $contextId . '/openGraph/*'));
            rmdir($this->directory . '/' . $contextId . '/openGraph');
            array_map('unlink', glob($this->directory . '/' . $contextId . '/*'));
            rmdir($this->directory . '/' . $contextId);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    private function getCopies(int $contextId): array
    {
        return array_map('basename', glob($this->directory . '/' . $contextId . '/openGraph/*'));
    }

    public function testShouldUseReducedImageUnlessItIsTurnedOff(): void
    {
        $url = 'http://localhost/public/1/old.png';

        self::assertSame('http://localhost/public/1/openGraph/old.png.1000.jpg', $this->plugin->getShareableImageUrl($url, 1));

        $this->plugin->setUsesReducedImage(1, false);

        self::assertFalse($this->plugin->usesReducedImage(1));
        self::assertSame($url, $this->plugin->getShareableImageUrl($url, 1));
    }

    public function testShouldRemoveCopiesOfTheContextWhenTurnedOff(): void
    {
        $this->plugin->setUsesReducedImage(1, false);

        self::assertSame([], $this->getCopies(1));
        self::assertCount(2, $this->getCopies(2));
    }

    public function testShouldRemoveCopiesAndKeepThePreferenceWhenDisabled(): void
    {
        $this->plugin->settings[1]['useReducedImage'] = true;

        $this->plugin->setEnabled(false);

        self::assertSame([], $this->getCopies(1));
        self::assertCount(2, $this->getCopies(2));
        self::assertTrue($this->plugin->settings[1]['useReducedImage']);
        self::assertFalse($this->plugin->settings[1]['enabled']);
    }

    public function testShouldRemoveCopyOfReplacedCoverFromThePublicationContext(): void
    {
        $publication = new Publication();
        $publication->setData('coverImage', ['en' => ['uploadName' => 'old.png'], 'fr_CA' => null]);

        $this->plugin->removeReplacedCovers('Publication::edit', [new Publication(), $publication, ['coverImage' => []], null]);

        self::assertSame(['other.png.1000.jpg'], $this->getCopies(2));
        self::assertCount(2, $this->getCopies(1));
    }

    public function testShouldKeepTheCopyWhenTheSameCoverIsSaved(): void
    {
        $publication = new Publication();
        $publication->setData('coverImage', ['en' => ['uploadName' => 'old.png']]);

        $this->plugin->removeReplacedCovers('Publication::edit', [clone $publication, $publication, ['coverImage' => []], null]);

        self::assertCount(2, $this->getCopies(2));
    }

    public function testShouldNotScanCopiesWhenTheCoverIsNotEdited(): void
    {
        touch($this->directory . '/2/openGraph/deleted.png.1.jpg');

        $this->plugin->removeReplacedCovers('Publication::edit', [new Publication(), new Publication(), ['title' => []], null]);

        self::assertCount(3, $this->getCopies(2));
    }

    public function testShouldRemoveLateCopiesWhenTurnedOff(): void
    {
        $this->plugin->settings[2]['useReducedImage'] = false;

        $this->plugin->removeReplacedCovers('Publication::edit', [new Publication(), new Publication(), ['coverImage' => []], null]);

        self::assertSame([], $this->getCopies(2));
    }
}
