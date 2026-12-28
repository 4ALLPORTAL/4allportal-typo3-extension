<?php

declare(strict_types=1);

namespace Fourallportal\Fourallportalext\Endpoint;

use Exception;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\Exception\ExistingTargetFileNameException;
use TYPO3\CMS\Core\Resource\Exception\ExistingTargetFolderException;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\Exception\InsufficientFolderAccessPermissionsException;
use TYPO3\CMS\Core\Resource\Exception\InsufficientFolderWritePermissionsException;
use TYPO3\CMS\Core\Resource\File as ResourceFile;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;

/**
 * FAL operations behind the `/api/files` routes.
 *
 * Response payloads, error messages and status codes are part of the
 * connector API contract and must not change.
 */
final class FileEndpoint implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const ERROR_FILE_NOT_FOUND = 'File not found';
    private const ERROR_UID_REQUIRED = 'uid is required';
    private const ERROR_TARGET_PATH_REQUIRED = 'targetPath is required';

    public function __construct(
        private readonly ResourceFactory $resourceFactory,
        private readonly StorageRepository $storageRepository,
    ) {
    }

    public function upload(ServerRequestInterface $request): ResponseInterface
    {
        $uploadedFile = $this->extractFirstUploadedFile($request);

        $arguments = (array) ($request->getParsedBody() ?? []);
        $targetPath = (string) ($arguments['targetPath'] ?? '');
        $fileName = (string) ($arguments['fileName'] ?? '');
        $storageUid = (int) ($arguments['storageUid'] ?? 1);

        if (null === $uploadedFile) {
            return $this->errorResponse('No file uploaded', 400);
        }

        if ('' === $targetPath) {
            return $this->errorResponse(self::ERROR_TARGET_PATH_REQUIRED, 400);
        }

        // uid 0 resolves to the writable fallback storage rooted at the public
        // web root, which would allow writing anywhere below it - only accept
        // real, configured storages
        if ($storageUid < 1) {
            return $this->errorResponse('Invalid storageUid: '.$storageUid, 400);
        }

        $tempPath = null;
        try {
            $storage = $this->storageRepository->findByUid($storageUid);
            if (null === $storage) {
                return $this->errorResponse('Storage not found: '.$storageUid, 400);
            }

            $folder = $this->getOrCreateFolder($storage, $targetPath);

            if (UPLOAD_ERR_OK !== $uploadedFile->getError()) {
                return $this->errorResponse('Upload failed with error code: '.$uploadedFile->getError(), 400);
            }

            if (0 === $uploadedFile->getSize()) {
                return $this->errorResponse('Uploaded file is empty', 400);
            }

            $finalFileName = '' !== $fileName ? $fileName : ($uploadedFile->getClientFilename() ?? 'unnamed');
            $tempPath = $this->extractTempPath($uploadedFile);

            $fileObject = $storage->addFile(
                $tempPath,
                $folder,
                $finalFileName,
                DuplicationBehavior::REPLACE
            );

            return $this->jsonResponse($this->fileData($fileObject));
        } catch (ExistingTargetFileNameException) {
            return $this->errorResponse('File already exists', 409);
        } catch (\Exception $e) {
            return $this->serverError('Upload failed', $e);
        } finally {
            if (null !== $tempPath && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    public function get(int $uid): ResponseInterface
    {
        if (0 === $uid) {
            return $this->errorResponse(self::ERROR_UID_REQUIRED, 400);
        }

        try {
            $fileObject = $this->resourceFactory->getFileObject($uid);

            return $this->jsonResponse($this->fileData($fileObject));
        } catch (FileDoesNotExistException) {
            return $this->errorResponse(self::ERROR_FILE_NOT_FOUND, 404);
        } catch (\Exception $e) {
            return $this->serverError('Failed to retrieve file', $e);
        }
    }

    public function delete(int $uid): ResponseInterface
    {
        if (0 === $uid) {
            return $this->errorResponse(self::ERROR_UID_REQUIRED, 400);
        }

        try {
            $fileObject = $this->resourceFactory->getFileObject($uid);
            $parentFolder = $fileObject->getParentFolder();
            $storage = $fileObject->getStorage();

            $storage->deleteFile($fileObject);
            $this->deleteEmptyFolders($storage, $parentFolder);

            return $this->jsonResponse(['success' => true, 'message' => 'File deleted successfully']);
        } catch (FileDoesNotExistException) {
            return $this->errorResponse(self::ERROR_FILE_NOT_FOUND, 404);
        } catch (\Exception $e) {
            return $this->serverError('Failed to delete file', $e);
        }
    }

    public function rename(int $uid, ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->parseBody($request);
        $newFileName = (string) ($body['newFileName'] ?? '');
        $conflictStrategy = (string) ($body['conflictStrategy'] ?? 'RENAME');

        if (0 === $uid) {
            return $this->errorResponse(self::ERROR_UID_REQUIRED, 400);
        }

        if ('' === $newFileName) {
            return $this->errorResponse('newFileName is required', 400);
        }

        try {
            $fileObject = $this->resourceFactory->getFileObject($uid);
            $previousName = $fileObject->getName();

            $renamedFile = $fileObject->getStorage()->renameFile(
                $fileObject,
                $newFileName,
                $this->resolveDuplicationBehavior($conflictStrategy)
            );
            assert($renamedFile instanceof ResourceFile);

            return $this->jsonResponse([
                'uid' => $renamedFile->getUid(),
                'identifier' => $renamedFile->getIdentifier(),
                'name' => $renamedFile->getName(),
                'previousName' => $previousName,
                'modifiedAt' => date('c', $renamedFile->getModificationTime()),
            ]);
        } catch (FileDoesNotExistException) {
            return $this->errorResponse(self::ERROR_FILE_NOT_FOUND, 404);
        } catch (\Exception $e) {
            return $this->serverError('Failed to rename file', $e);
        }
    }

    public function move(int $uid, ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->parseBody($request);
        $targetPath = (string) ($body['targetPath'] ?? '');
        $newFileName = (string) ($body['newFileName'] ?? '');
        $conflictStrategy = (string) ($body['conflictStrategy'] ?? 'REPLACE');

        if (0 === $uid) {
            return $this->errorResponse(self::ERROR_UID_REQUIRED, 400);
        }

        if ('' === $targetPath) {
            return $this->errorResponse(self::ERROR_TARGET_PATH_REQUIRED, 400);
        }

        try {
            $fileObject = $this->resourceFactory->getFileObject($uid);
            $storage = $fileObject->getStorage();
            $previousPath = $fileObject->getIdentifier();
            $fileName = '' !== $newFileName ? $newFileName : $fileObject->getName();
            $oldParentFolder = $fileObject->getParentFolder();

            $targetFolder = $this->getOrCreateFolder($storage, $targetPath);

            $movedFile = $fileObject->moveTo(
                $targetFolder,
                $fileName,
                $this->resolveDuplicationBehavior($conflictStrategy)
            );
            assert($movedFile instanceof ResourceFile);

            $this->deleteEmptyFolders($storage, $oldParentFolder);

            return $this->jsonResponse([
                'uid' => $movedFile->getUid(),
                'identifier' => $movedFile->getIdentifier(),
                'name' => $movedFile->getName(),
                'previousPath' => $previousPath,
                'modifiedAt' => date('c', $movedFile->getModificationTime()),
            ]);
        } catch (FileDoesNotExistException) {
            return $this->errorResponse(self::ERROR_FILE_NOT_FOUND, 404);
        } catch (\Exception $e) {
            return $this->serverError('Failed to move file', $e);
        }
    }

    public function updateMetadata(int $uid, ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->parseBody($request);

        if (0 === $uid) {
            return $this->errorResponse(self::ERROR_UID_REQUIRED, 400);
        }

        if (empty($body)) {
            return $this->errorResponse('No metadata provided', 400);
        }

        try {
            $fileObject = $this->resourceFactory->getFileObject($uid);
            $metaData = $fileObject->getMetaData();

            $allowedFields = ['title', 'description', 'alternative', 'keywords', 'copyright'];
            foreach ($allowedFields as $field) {
                if (isset($body[$field])) {
                    $metaData[$field] = $body[$field];
                }
            }

            /*
             * @noinspection PhpInternalEntityUsedInspection save() is @internal, but the only
             * non-internal alternative (DataHandler) requires a backend user, which does not
             * exist in this frontend API context
             */
            $metaData->save();

            return $this->jsonResponse(['success' => true, 'message' => 'Metadata updated successfully']);
        } catch (FileDoesNotExistException) {
            return $this->errorResponse(self::ERROR_FILE_NOT_FOUND, 404);
        } catch (\Exception $e) {
            return $this->serverError('Failed to update metadata', $e);
        }
    }

    /**
     * JSON bodies must be decoded from the raw body: the core request factory
     * runs parse_str() over PUT/PATCH/DELETE bodies, which turns a JSON string
     * into a garbage form array instead of leaving the parsed body empty.
     *
     * @return array<mixed>
     */
    private function parseBody(ServerRequestInterface $request): array
    {
        if (!str_contains($request->getHeaderLine('Content-Type'), 'json')) {
            $parsed = $request->getParsedBody();
            if (is_array($parsed) && [] !== $parsed) {
                return $parsed;
            }
        }

        $decoded = json_decode((string) $request->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function extractFirstUploadedFile(ServerRequestInterface $request): ?UploadedFileInterface
    {
        $uploads = $request->getUploadedFiles();

        while (is_array($uploads) && [] !== $uploads) {
            $uploads = reset($uploads);
        }

        return $uploads instanceof UploadedFileInterface ? $uploads : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function fileData(ResourceFile $file): array
    {
        return [
            'uid' => $file->getUid(),
            'identifier' => $file->getIdentifier(),
            'name' => $file->getName(),
            'size' => $file->getSize(),
            'mimeType' => $file->getMimeType(),
            'extension' => $file->getExtension(),
            'storageUid' => $file->getStorage()->getUid(),
            'createdAt' => date('c', $file->getCreationTime()),
            'modifiedAt' => date('c', $file->getModificationTime()),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonResponse(array $data, int $statusCode = 200): ResponseInterface
    {
        return new JsonResponse($data, $statusCode);
    }

    private function errorResponse(string $message, int $statusCode): ResponseInterface
    {
        return $this->jsonResponse(
            [
                'error' => true,
                'message' => $message,
                'statusCode' => $statusCode,
            ],
            $statusCode
        );
    }

    /**
     * Logs the exception detail server-side and returns a generic 500 so
     * server paths and driver internals never reach the client.
     */
    private function serverError(string $message, \Exception $exception): ResponseInterface
    {
        $this->logger?->error('{message}: {detail}', [
            'message' => $message,
            'detail' => $exception->getMessage(),
            'exception' => $exception,
        ]);

        return $this->errorResponse($message, 500);
    }

    private function extractTempPath(UploadedFileInterface $uploadedFile): string
    {
        $stream = $uploadedFile->getStream();
        $uri = $stream->getMetadata('uri');

        if (is_string($uri) && file_exists($uri)) {
            return $uri;
        }

        $tempPath = sys_get_temp_dir().'/'.uniqid('upload_', true);
        $uploadedFile->moveTo($tempPath);

        return $tempPath;
    }

    private function resolveDuplicationBehavior(string $strategy): DuplicationBehavior
    {
        return match (strtoupper($strategy)) {
            'REPLACE' => DuplicationBehavior::REPLACE,
            'CANCEL' => DuplicationBehavior::CANCEL,
            default => DuplicationBehavior::RENAME,
        };
    }

    /**
     * @throws InsufficientFolderAccessPermissionsException
     * @throws InsufficientFolderWritePermissionsException
     * @throws ExistingTargetFolderException
     */
    private function getOrCreateFolder(ResourceStorage $storage, string $path): Folder
    {
        $path = trim($path, '/');

        if ('' === $path) {
            return $storage->getRootLevelFolder();
        }

        $pathSegments = array_filter(explode('/', $path), static fn (string $s): bool => '' !== $s);

        if (empty($pathSegments)) {
            return $storage->getRootLevelFolder();
        }

        $currentFolder = $storage->getRootLevelFolder();

        foreach ($pathSegments as $segment) {
            $currentFolder = $storage->hasFolderInFolder($segment, $currentFolder)
                ? $storage->getFolderInFolder($segment, $currentFolder)
                : $storage->createFolder($segment, $currentFolder);
        }

        return $currentFolder;
    }

    private function deleteEmptyFolders(ResourceStorage $storage, Folder $folder): void
    {
        try {
            if ($folder->getIdentifier() === $storage->getRootLevelFolder()->getIdentifier()) {
                return;
            }

            if ($folder->getFileCount() > 0 || count($folder->getSubfolders()) > 0) {
                return;
            }

            $parentFolder = $folder->getParentFolder();
            $storage->deleteFolder($folder, true);
            $this->deleteEmptyFolders($storage, $parentFolder);
        } catch (\Exception) {
            // Silent fail - folder cleanup is non-critical
        }
    }
}
