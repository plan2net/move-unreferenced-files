<?php

declare(strict_types=1);

namespace Plan2net\MoveUnreferencedFiles\Command;

use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Resource\Exception\ExistingTargetFileNameException;
use TYPO3\CMS\Core\Resource\Exception\ExistingTargetFolderException;
use TYPO3\CMS\Core\Resource\Exception\IllegalFileExtensionException;
use TYPO3\CMS\Core\Resource\Exception\InsufficientFolderAccessPermissionsException;
use TYPO3\CMS\Core\Resource\Exception\InsufficientFolderWritePermissionsException;
use TYPO3\CMS\Core\Resource\Exception\InsufficientUserPermissionsException;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class FileMoveUnreferencedCommandController extends Command
{
    protected const EXTENSION_KEY = 'p2n_move-unreferenced-files';

    protected const BLACK_LIST_DIRECTORIES = [
        '_processed_',
        '_temp_',
        '_recycler_',
        '_thumbs',
    ];

    protected const BLACK_LIST_FILES = [
        '.htaccess',
        'index.html'
    ];

    protected const DIRECTORIES_NOT_TO_DELETE = [
        'user_upload'
    ];

    protected int $mode;
    protected int $sourcePrefixLength;
    /**
     * @var array<string, Folder>
     */
    protected array $folderCache = [];
    protected string $targetFolderIdentifier = '';
    protected string $sourceRootIdentifier = '';
    /**
     * @var string[]
     */
    protected array $excludePaths = [];
    protected string $groupHomePathFolder = '';
    protected int $groupHomePathStorageUid = 0;
    protected string $userHomePathFolder = '';
    protected int $userHomePathStorageUid = 0;
    protected OutputInterface $output;

    #[\Override]
    protected function configure(): void
    {
        $this->setDescription('Move unreferenced files')
            ->addArgument(
                'source',
                InputArgument::REQUIRED,
                'Source folder of the action'
            )
            ->addArgument(
                'target',
                InputArgument::REQUIRED,
                'Target folder of the action'
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->output = $output;
        $source = $input->getArgument('source');
        $target = $input->getArgument('target');

        $this->loadConfiguration();
        $this->loadGroupHomePath();
        $this->loadUserHomePath();

        $sourceFolder = $this->init($source, $target);
        if ($sourceFolder) {
            $this->process($sourceFolder);

            return Command::SUCCESS;
        }

        return Command::FAILURE;
    }

    protected function init(string $source, string $target): ?Folder
    {
        $resourceFactory = GeneralUtility::makeInstance(ResourceFactory::class);
        try {
            $sourceFolder = $resourceFactory->getFolderObjectFromCombinedIdentifier($source);
        } catch (\Throwable $e) {
            $this->output->writeln(sprintf('The source directory "%s" does not exist.', $source));

            return null;
        }
        try {
            $targetFolder = $resourceFactory->getFolderObjectFromCombinedIdentifier($target);
        } catch (\Throwable $e) {
            $this->output->writeln(sprintf('The target directory "%s" does not exist.', $target));

            return null;
        }

        if ($sourceFolder->getStorage()->getUid() !== $targetFolder->getStorage()->getUid()) {
            $this->output->writeln(sprintf(
                'Source (storage %d) and target (storage %d) must be in the same storage.',
                $sourceFolder->getStorage()->getUid(),
                $targetFolder->getStorage()->getUid()
            ));

            return null;
        }

        $this->sourcePrefixLength = strlen($sourceFolder->getIdentifier()) - 1;
        $this->sourceRootIdentifier = $sourceFolder->getIdentifier();
        $this->folderCache['/'] = $targetFolder;
        $this->targetFolderIdentifier = $targetFolder->getCombinedIdentifier();
        $this->excludeTargetFolder($targetFolder);

        return $sourceFolder;
    }

    /**
     * @throws ExistingTargetFolderException
     * @throws InsufficientFolderAccessPermissionsException
     * @throws InsufficientFolderWritePermissionsException
     * @throws Exception
     */
    protected function process(Folder $sourceFolder): void
    {
        // Skip processing if this folder is the target folder or any of its subdirectories
        if ($this->targetFolderIdentifier && str_starts_with(
            $sourceFolder->getCombinedIdentifier(),
            $this->targetFolderIdentifier
        )) {
            return;
        }

        if (in_array($sourceFolder->getName(), self::BLACK_LIST_DIRECTORIES, true)) {
            return;
        }

        if ($this->isExcludedPath($sourceFolder)) {
            return;
        }

        $subFolderName = substr($sourceFolder->getIdentifier(), $this->sourcePrefixLength);
        if (isset($this->folderCache[$subFolderName])) {
            $targetFolder = $this->folderCache[$subFolderName];
        } elseif ($this->folderCache['/']->hasFolder($subFolderName)) {
            $targetFolder = $this->folderCache['/']->getSubfolder(
                $subFolderName
            );
            $this->folderCache[$subFolderName] = $targetFolder;
        } else {
            $targetFolder = $this->folderCache['/']->createFolder($subFolderName);
            $this->folderCache[$subFolderName] = $targetFolder;
        }
        $subFolders = $sourceFolder->getSubfolders();
        foreach ($subFolders as $subFolder) {
            $this->process($subFolder);
        }
        $sourceFiles = $sourceFolder->getFiles();
        foreach ($sourceFiles as $sourceFile) {
            if (!$sourceFile->getUid() || in_array($sourceFile->getName(), self::BLACK_LIST_FILES, true)) {
                continue;
            }

            $hasReferences = $this->hasReferences($sourceFile->getUid());

            if (!$hasReferences) {
                $this->output->writeln(sprintf(
                    'Moving unreferenced file: %s (UID: %d)',
                    $sourceFile->getIdentifier(),
                    $sourceFile->getUid()
                ));

                $originalFileName = $sourceFile->getName();
                try {
                    $sourceFile->moveTo($targetFolder);
                    // Clean up corresponding .webp file after successful move
                    $this->cleanupWebpFile($sourceFolder, $originalFileName);
                } catch (ExistingTargetFileNameException|IllegalFileExtensionException|InsufficientUserPermissionsException $e) {
                    $this->output->writeln(sprintf(
                        'Error moving file %s: %s',
                        $sourceFile->getIdentifier(),
                        $e->getMessage()
                    ));
                }
            }
        }

        if (!$sourceFolder->getSubfolders()
            && !$sourceFolder->getFileCount()
            && !in_array($sourceFolder->getName(), self::DIRECTORIES_NOT_TO_DELETE, true)
            && !$this->isProtectedBackendHomeFolder($sourceFolder)
        ) {
            try {
                $sourceFolder->delete(false);
            } catch (\Throwable $e) {
                $this->output->writeln(sprintf(
                    'Warning: Could not delete source folder %s: %s',
                    $sourceFolder->getIdentifier(),
                    $e->getMessage()
                ));
            }
        }
    }

    /**
     * @throws Exception
     */
    protected function hasReferences(int $fileUid): bool
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getQueryBuilderForTable('sys_refindex');

        $queryBuilder
            ->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        $count = $queryBuilder
            ->count('*')
            ->from('sys_refindex')
            ->where(
                $queryBuilder->expr()->eq('ref_table', $queryBuilder->createNamedParameter('sys_file')),
                $queryBuilder->expr()->eq('ref_uid', $queryBuilder->createNamedParameter($fileUid, Connection::PARAM_INT)),
                $queryBuilder->expr()->neq('tablename', $queryBuilder->createNamedParameter('sys_file_metadata'))
            )
            ->executeQuery()
            ->fetchOne();

        return $count > 0;
    }

    protected function loadConfiguration(): void
    {
        try {
            $config = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get(self::EXTENSION_KEY);
            $ignoredFoldersString = (string)($config['ignoredFolders'] ?? '');
            $this->excludePaths = GeneralUtility::trimExplode(',', $ignoredFoldersString, true);
        } catch (\Throwable $e) {
            $this->excludePaths = [];
        }
    }

    protected function loadGroupHomePath(): void
    {
        $groupHomePath = $GLOBALS['TYPO3_CONF_VARS']['BE']['groupHomePath'] ?? '';
        if ($groupHomePath === '') {
            return;
        }

        $parts = GeneralUtility::trimExplode(':', $groupHomePath, true, 2);
        if (count($parts) !== 2) {
            return;
        }

        $this->groupHomePathStorageUid = (int)$parts[0];
        $this->groupHomePathFolder = '/' . trim($parts[1], '/') . '/';
    }

    protected function loadUserHomePath(): void
    {
        $userHomePath = $GLOBALS['TYPO3_CONF_VARS']['BE']['userHomePath'] ?? '';
        if ($userHomePath === '') {
            return;
        }

        $parts = GeneralUtility::trimExplode(':', $userHomePath, true, 2);
        if (count($parts) !== 2) {
            return;
        }

        $this->userHomePathStorageUid = (int)$parts[0];
        $this->userHomePathFolder = '/' . trim($parts[1], '/') . '/';
    }

    protected function excludeTargetFolder(Folder $targetFolder): void
    {
        if (!str_starts_with($targetFolder->getIdentifier(), $this->sourceRootIdentifier)) {
            return;
        }

        $relativeTargetPath = trim(substr($targetFolder->getIdentifier(), strlen($this->sourceRootIdentifier)), '/');
        if ($relativeTargetPath === '') {
            return;
        }

        $this->excludePaths[] = $relativeTargetPath;
        $this->excludePaths = array_values(array_unique($this->excludePaths));
    }

    protected function isExcludedPath(Folder $folder): bool
    {
        if ($this->excludePaths === []) {
            return false;
        }

        $folderIdentifier = $folder->getIdentifier();
        $relativePath = substr($folderIdentifier, strlen($this->sourceRootIdentifier));
        $relativePath = trim($relativePath, '/');

        foreach ($this->excludePaths as $excludePath) {
            $excludePath = $this->normalizeExcludePath($excludePath);
            if ($excludePath === '') {
                continue;
            }

            if ($relativePath === $excludePath || str_starts_with($relativePath, $excludePath . '/')) {
                return true;
            }
        }

        return false;
    }

    protected function normalizeExcludePath(string $excludePath): string
    {
        $excludePath = trim($excludePath, '/');
        if (str_starts_with($excludePath, 'public/')) {
            $excludePath = substr($excludePath, 7);
        }

        $sourceRootPath = trim($this->sourceRootIdentifier, '/');
        if ($sourceRootPath !== '' && ($excludePath === $sourceRootPath || str_starts_with($excludePath, $sourceRootPath . '/'))) {
            $excludePath = ltrim(substr($excludePath, strlen($sourceRootPath)), '/');
        }

        return $excludePath;
    }

    protected function isProtectedBackendHomeFolder(Folder $folder): bool
    {
        $folderIdentifier = '/' . trim($folder->getIdentifier(), '/') . '/';
        foreach ($this->getProtectedHomePaths() as $homePath) {
            if ($folder->getStorage()->getUid() !== $homePath['storageUid']) {
                continue;
            }

            if (!str_starts_with($folderIdentifier, $homePath['folder'])) {
                continue;
            }

            $relativePath = trim(substr($folderIdentifier, strlen($homePath['folder'])), '/');
            if ($relativePath !== '' && !str_contains($relativePath, '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{storageUid:int, folder:string}>
     */
    protected function getProtectedHomePaths(): array
    {
        $homePaths = [];
        if ($this->groupHomePathFolder !== '') {
            $homePaths[] = [
                'storageUid' => $this->groupHomePathStorageUid,
                'folder' => $this->groupHomePathFolder,
            ];
        }
        if ($this->userHomePathFolder !== '') {
            $homePaths[] = [
                'storageUid' => $this->userHomePathStorageUid,
                'folder' => $this->userHomePathFolder,
            ];
        }

        return $homePaths;
    }

    /**
     * Clean up corresponding .webp file when moving a file.
     */
    protected function cleanupWebpFile(Folder $sourceFolder, string $originalFileName): void
    {
        $webpFileName = $originalFileName . '.webp';
        $webpFileIdentifier = $sourceFolder->getIdentifier() . $webpFileName;

        try {
            // Check if webp file exists and get it via storage
            if ($sourceFolder->hasFile($webpFileName)) {
                $webpFile = $sourceFolder->getStorage()->getFile($webpFileIdentifier);
                $webpFile->delete();
                $this->output->writeln(sprintf(
                    'Cleaned up WebP file: %s',
                    $webpFile->getIdentifier()
                ));
            }
        } catch (\Throwable $e) {
            $this->output->writeln(sprintf(
                'Warning: Could not clean up WebP file %s: %s',
                $webpFileName,
                $e->getMessage()
            ));
        }
    }
}
