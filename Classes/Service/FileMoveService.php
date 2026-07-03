<?php

declare(strict_types=1);

namespace Plan2net\MoveUnreferencedFiles\Service;

use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceStorage;

final class FileMoveService
{
    /**
     * @psalm-suppress PossiblyUnusedMethod Used by project-specific commands consuming this extension.
     */
    public function getOrCreateFolder(ResourceStorage $storage, string $folderIdentifier): Folder
    {
        $currentFolder = $storage->getRootLevelFolder();
        foreach (array_filter(explode('/', trim($folderIdentifier, '/'))) as $folderName) {
            $currentFolder = $currentFolder->hasFolder($folderName)
                ? $storage->getFolderInFolder($folderName, $currentFolder)
                : $currentFolder->createFolder($folderName);
        }

        return $currentFolder;
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod Used by project-specific commands consuming this extension.
     */
    public function getMirroredTargetFolder(
        Folder $targetRootFolder,
        string $sourceRootIdentifier,
        string $sourceFileIdentifier
    ): Folder {
        return $this->getOrCreateSubfolder(
            $targetRootFolder,
            $this->getRelativeFolderIdentifier($sourceRootIdentifier, $sourceFileIdentifier)
        );
    }

    public function getOrCreateSubfolder(Folder $rootFolder, string $relativeFolderIdentifier): Folder
    {
        $currentFolder = $rootFolder;
        foreach (array_filter(explode('/', trim($relativeFolderIdentifier, '/'))) as $folderName) {
            $currentFolder = $currentFolder->hasFolder($folderName)
                ? $currentFolder->getSubfolder($folderName)
                : $currentFolder->createFolder($folderName);
        }

        return $currentFolder;
    }

    public function getRelativeFolderIdentifier(string $sourceRootIdentifier, string $sourceFileIdentifier): string
    {
        $sourceRootIdentifier = '/' . trim($sourceRootIdentifier, '/') . '/';
        if ($sourceRootIdentifier === '//') {
            $sourceRootIdentifier = '/';
        }

        $sourceFolderIdentifier = '/' . trim(dirname($sourceFileIdentifier), '/') . '/';
        if ($sourceFolderIdentifier === '//') {
            $sourceFolderIdentifier = '/';
        }

        if ($sourceRootIdentifier !== '/' && str_starts_with($sourceFolderIdentifier, $sourceRootIdentifier)) {
            return trim(substr($sourceFolderIdentifier, strlen($sourceRootIdentifier)), '/');
        }

        return trim($sourceFolderIdentifier, '/');
    }

    /**
     * @psalm-suppress PossiblyUnusedReturnValue Project-specific consumers need the moved file.
     */
    public function moveFile(File $file, Folder $targetFolder): FileInterface
    {
        return $file->moveTo(
            $targetFolder,
            null,
            class_exists(DuplicationBehavior::class) ? DuplicationBehavior::RENAME : 'rename'
        );
    }

    /**
     * @param list<string> $protectedFolderNames
     *
     * @psalm-suppress PossiblyUnusedMethod Used by project-specific commands consuming this extension.
     */
    public function deleteEmptyFolderChain(
        Folder $folder,
        array $protectedFolderNames = ['user_upload'],
        ?\Closure $isProtectedFolder = null
    ): void {
        while (!$this->isRootFolder($folder)) {
            if (in_array($folder->getName(), $protectedFolderNames, true)) {
                return;
            }
            if ($isProtectedFolder !== null && $isProtectedFolder($folder)) {
                return;
            }
            if ($folder->getFileCount() > 0 || $folder->getSubfolders() !== []) {
                return;
            }

            $parentFolder = $folder->getParentFolder();
            $folder->delete(false);
            $folder = $parentFolder;
        }
    }

    private function isRootFolder(Folder $folder): bool
    {
        return $folder->getIdentifier() === $folder->getStorage()->getRootLevelFolder()->getIdentifier();
    }
}
