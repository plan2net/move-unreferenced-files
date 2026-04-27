<?php

declare(strict_types=1);

namespace Plan2net\MoveUnreferencedFiles\Command;

use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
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

final class FileMoveUnreferencedCommandController extends Command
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
     * @var array<int, array{storageUid: int, path: string}>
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
            )
            ->addOption(
                'refindex-updated',
                null,
                InputOption::VALUE_NONE,
                'Confirm that "vendor/bin/typo3 referenceindex:update" was run before this command'
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->output = $output;
        $source = $input->getArgument('source');
        $target = $input->getArgument('target');

        try {
            $this->loadConfiguration();
        } catch (\InvalidArgumentException $e) {
            $output->writeln('Invalid ignoredFolders configuration: ' . $e->getMessage());

            return Command::FAILURE;
        }

        $this->loadGroupHomePath();
        $this->loadUserHomePath();

        $sourceFolder = $this->init($source, $target);
        if ($sourceFolder) {
            if (!$this->confirmReferenceIndexUpdated($input, $output)) {
                $output->writeln('Aborted. Run "vendor/bin/typo3 referenceindex:update" first, then rerun this command.');

                return Command::FAILURE;
            }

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
                    $targetFolder = $this->getTargetFolder($subFolderName);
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

    protected function getTargetFolder(string $subFolderName): Folder
    {
        if (isset($this->folderCache[$subFolderName])) {
            return $this->folderCache[$subFolderName];
        }

        if ($this->folderCache['/']->hasFolder($subFolderName)) {
            $targetFolder = $this->folderCache['/']->getSubfolder(
                $subFolderName
            );
        } else {
            $targetFolder = $this->folderCache['/']->createFolder($subFolderName);
        }

        $this->folderCache[$subFolderName] = $targetFolder;

        return $targetFolder;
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

    protected function confirmReferenceIndexUpdated(InputInterface $input, OutputInterface $output): bool
    {
        if ($input->hasOption('refindex-updated') && (bool)$input->getOption('refindex-updated')) {
            return true;
        }

        if (!$input->isInteractive()) {
            return false;
        }

        $helper = $this->getHelper('question');
        if (!$helper instanceof QuestionHelper) {
            return false;
        }

        $question = new ConfirmationQuestion(
            'Did you run "vendor/bin/typo3 referenceindex:update" first? Type Y to proceed: ',
            false
        );

        return (bool)$helper->ask($input, $output, $question);
    }

    protected function loadConfiguration(): void
    {
        try {
            $config = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get(self::EXTENSION_KEY);
            $ignoredFoldersString = (string)($config['ignoredFolders'] ?? '');
            $this->excludePaths = $this->parseIgnoredFolders($ignoredFoldersString);
        } catch (\InvalidArgumentException $e) {
            throw $e;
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
        if (!$this->isIdentifierWithinSourceRoot($targetFolder->getIdentifier())) {
            return;
        }

        $targetPath = $this->normalizeFalIdentifierPath($targetFolder->getIdentifier());
        if ($targetPath === '') {
            return;
        }

        $this->excludePaths[] = [
            'storageUid' => $targetFolder->getStorage()->getUid(),
            'path' => $targetPath,
        ];
        $this->excludePaths = $this->uniqueExcludePaths($this->excludePaths);
    }

    protected function isExcludedPath(Folder $folder): bool
    {
        if ($this->excludePaths === []) {
            return false;
        }

        $folderStorageUid = $folder->getStorage()->getUid();
        $folderPath = $this->normalizeFalIdentifierPath($folder->getIdentifier());

        foreach ($this->excludePaths as $excludePath) {
            if ($folderStorageUid !== $excludePath['storageUid']) {
                continue;
            }

            if ($folderPath === $excludePath['path'] || str_starts_with($folderPath, $excludePath['path'] . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{storageUid: int, path: string}>
     */
    protected function parseIgnoredFolders(string $ignoredFoldersString): array
    {
        $ignoredFolders = [];
        foreach (GeneralUtility::trimExplode(',', $ignoredFoldersString, true) as $ignoredFolder) {
            $ignoredFolders[] = $this->parseIgnoredFolder($ignoredFolder);
        }

        return $this->uniqueExcludePaths($ignoredFolders);
    }

    /**
     * @return array{storageUid: int, path: string}
     */
    protected function parseIgnoredFolder(string $ignoredFolder): array
    {
        $ignoredFolder = trim(str_replace('\\', '/', $ignoredFolder));
        if (!preg_match('/^([1-9]\d*):(.*)$/', $ignoredFolder, $matches)) {
            throw new \InvalidArgumentException(sprintf(
                'Entry "%s" must use FAL notation, e.g. "1:bilderpool" or "1:/bilderpool/".',
                $ignoredFolder
            ));
        }

        $path = $this->normalizeFalIdentifierPath($matches[2]);
        if ($path === '') {
            throw new \InvalidArgumentException(sprintf(
                'Entry "%s" must point to a folder below the storage root.',
                $ignoredFolder
            ));
        }

        return [
            'storageUid' => (int)$matches[1],
            'path' => $path,
        ];
    }

    protected function normalizeFalIdentifierPath(string $path): string
    {
        return trim(str_replace('\\', '/', $path), '/');
    }

    protected function isIdentifierWithinSourceRoot(string $identifier): bool
    {
        $sourceRootIdentifier = '/' . trim($this->sourceRootIdentifier, '/') . '/';
        if ($sourceRootIdentifier === '//') {
            $sourceRootIdentifier = '/';
        }
        $identifier = '/' . trim($identifier, '/') . '/';

        return $sourceRootIdentifier === '/' || str_starts_with($identifier, $sourceRootIdentifier);
    }

    /**
     * @param array<int, array{storageUid: int, path: string}> $excludePaths
     *
     * @return array<int, array{storageUid: int, path: string}>
     */
    protected function uniqueExcludePaths(array $excludePaths): array
    {
        $uniquePaths = [];
        foreach ($excludePaths as $excludePath) {
            $uniquePaths[$excludePath['storageUid'] . ':' . $excludePath['path']] = $excludePath;
        }

        return array_values($uniquePaths);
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
