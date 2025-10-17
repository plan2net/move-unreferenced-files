<?php

declare(strict_types=1);

namespace Plan2net\MoveUnreferencedFiles\Command;

use Doctrine\DBAL\Exception;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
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
    protected OutputInterface $output;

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

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->output = $output;
        $source = $input->getArgument('source');
        $target = $input->getArgument('target');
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
        $this->sourcePrefixLength = strlen($sourceFolder->getIdentifier()) - 1;
        $this->folderCache['/'] = $targetFolder;
        $this->targetFolderIdentifier = $targetFolder->getCombinedIdentifier();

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
