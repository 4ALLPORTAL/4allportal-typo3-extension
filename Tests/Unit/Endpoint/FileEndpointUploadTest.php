<?php

declare(strict_types=1);

namespace Fourallportal\Fourallportalext\Tests\Unit\Endpoint;

use Fourallportal\Fourallportalext\Endpoint\FileEndpoint;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;

final class FileEndpointUploadTest extends TestCase
{
    private string $uploadPath = '';

    protected function tearDown(): void
    {
        if (is_file($this->uploadPath)) {
            unlink($this->uploadPath);
        }
        parent::tearDown();
    }

    #[Test]
    public function emptyFileIsRejectedWithoutTouchingTheStorage(): void
    {
        $storage = $this->createMock(ResourceStorage::class);
        $storage->expects(self::never())->method('addFile');

        $response = $this->upload($storage, '');

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Uploaded file is empty', (string) $response->getBody());
    }

    #[Test]
    public function fileWithContentIsStored(): void
    {
        $storage = $this->createMock(ResourceStorage::class);
        $storage->expects(self::once())->method('addFile')->willReturn($this->createStub(File::class));

        self::assertSame(200, $this->upload($storage, 'content')->getStatusCode());
    }

    private function upload(ResourceStorage&MockObject $storage, string $content): ResponseInterface
    {
        $storage->method('getRootLevelFolder')->willReturn($this->createStub(Folder::class));
        $storage->method('hasFolderInFolder')->willReturn(true);
        $storage->method('getFolderInFolder')->willReturn($this->createStub(Folder::class));
        $storageRepository = $this->createStub(StorageRepository::class);
        $storageRepository->method('findByUid')->willReturn($storage);

        $this->uploadPath = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($this->uploadPath, $content);
        $request = (new ServerRequest('https://example.com/api/files', 'POST'))
            ->withUploadedFiles(['file' => new UploadedFile(new Stream($this->uploadPath), strlen($content), UPLOAD_ERR_OK, 'image.jpg')])
            ->withParsedBody(['targetPath' => '4ap']);

        return (new FileEndpoint($this->createStub(ResourceFactory::class), $storageRepository))->upload($request);
    }
}
