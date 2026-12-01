<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCA\EvaAi\Service\GeneratedImageStorage;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for Issue #1004: two simultaneous first-time image
 * requests must not fail when both observe a missing EVA folder and one wins
 * the creation race.
 */
final class GeneratedImageStorageTest extends TestCase {
    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void {
        parent::setUp();
        if (!defined('EVA_AI_OCP_AVAILABLE') || !EVA_AI_OCP_AVAILABLE) {
            $this->markTestSkipped('Nextcloud OCP interfaces are not available');
        }
    }

    private function image(): array {
        return ['bytes' => base64_decode(self::PNG_1X1, true), 'mime' => 'image/png'];
    }

    private function storageWithHome(\OCP\Files\IUserFolder $home): GeneratedImageStorage {
        $root = $this->createMock(\OCP\Files\IRootFolder::class);
        $root->method('getUserFolder')->with('alice')->willReturn($home);
        return new GeneratedImageStorage($root);
    }

    public function testConcurrentFolderCreationIsRecovered(): void {
        $created = false;
        $evaFolder = $this->createMock(\OCP\Files\Folder::class);
        $stored = $this->createMock(\OCP\Files\File::class);
        $stored->method('getId')->willReturn(1234);
        $evaFolder->expects(self::once())->method('newFile')->willReturn($stored);

        $home = $this->createMock(\OCP\Files\IUserFolder::class);
        $home->method('nodeExists')->willReturnCallback(static function () use (&$created): bool {
            return $created;
        });
        // The "other" request creates the folder first; our newFolder loses.
        $home->method('newFolder')->willReturnCallback(static function () use (&$created): never {
            $created = true;
            throw new \RuntimeException('Folder already exists');
        });
        $home->method('get')->with('EVA')->willReturn($evaFolder);

        $id = $this->storageWithHome($home)->store('alice', $this->image());

        self::assertSame(1234, $id);
    }

    public function testFileConflictAtEVAPathStillFails(): void {
        $fileNode = $this->createMock(\OCP\Files\File::class);
        $home = $this->createMock(\OCP\Files\IUserFolder::class);
        $home->method('nodeExists')->with('EVA')->willReturn(true);
        $home->method('get')->with('EVA')->willReturn($fileNode);
        $home->expects(self::never())->method('newFolder');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a folder');
        $this->storageWithHome($home)->store('alice', $this->image());
    }

    public function testRealFolderCreationErrorsAreNotSwallowed(): void {
        $home = $this->createMock(\OCP\Files\IUserFolder::class);
        $home->method('nodeExists')->with('EVA')->willReturn(false);
        $home->method('newFolder')->willThrowException(new \RuntimeException('storage backend failure'));
        $home->expects(self::never())->method('newFile');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('storage backend failure');
        $this->storageWithHome($home)->store('alice', $this->image());
    }
}
