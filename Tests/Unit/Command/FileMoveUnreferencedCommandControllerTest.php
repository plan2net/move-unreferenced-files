<?php

declare(strict_types=1);

namespace Plan2net\MoveUnreferencedFiles\Tests\Unit\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plan2net\MoveUnreferencedFiles\Command\FileMoveUnreferencedCommandController;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;
use TYPO3\CMS\Core\Resource\Exception\ExistingTargetFileNameException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[CoversClass(FileMoveUnreferencedCommandController::class)]
class FileMoveUnreferencedCommandControllerTest extends TestCase
{
    private FileMoveUnreferencedCommandController $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new FileMoveUnreferencedCommandController();
        $this->setProperty('output', $this->createStub(OutputInterface::class));
    }

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        unset($GLOBALS['TYPO3_CONF_VARS']);
        parent::tearDown();
    }

    // -------------------------------------------------------
    // Helper methods
    // -------------------------------------------------------

    private function callMethod(string $methodName, array $args = []): mixed
    {
        $method = new \ReflectionMethod($this->subject, $methodName);

        return $method->invoke($this->subject, ...$args);
    }

    private function setProperty(string $name, mixed $value): void
    {
        $property = new \ReflectionProperty($this->subject, $name);
        $property->setValue($this->subject, $value);
    }

    private function getProperty(string $name): mixed
    {
        $property = new \ReflectionProperty($this->subject, $name);

        return $property->getValue($this->subject);
    }

    private function createFolderStub(
        string $identifier,
        string $name,
        int $storageUid = 1,
        string $combinedIdentifier = ''
    ): Folder {
        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn($storageUid);

        $folder = $this->createStub(Folder::class);
        $folder->method('getIdentifier')->willReturn($identifier);
        $folder->method('getName')->willReturn($name);
        $folder->method('getStorage')->willReturn($storage);
        $folder->method('getCombinedIdentifier')->willReturn(
            $combinedIdentifier !== '' ? $combinedIdentifier : $storageUid . ':' . $identifier
        );

        return $folder;
    }

    private function registerHasReferencesStubs(int $referenceCount): void
    {
        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('eq')->willReturn('1=1');
        $expressionBuilder->method('neq')->willReturn('1<>1');

        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $restrictions->method('removeAll')->willReturnSelf();
        $restrictions->method('add')->willReturnSelf();

        $result = $this->createStub(\Doctrine\DBAL\Result::class);
        $result->method('fetchOne')->willReturn($referenceCount);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'val'");
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        GeneralUtility::addInstance(ConnectionPool::class, $connectionPool);
        GeneralUtility::addInstance(DeletedRestriction::class, $this->createStub(DeletedRestriction::class));
    }

    /**
     * Set the standard properties needed for most process() tests.
     */
    private function initProcessProperties(Folder $rootTargetFolder): void
    {
        $this->setProperty('targetFolderIdentifier', '1:/target/');
        $this->setProperty('sourceRootIdentifier', '/source/');
        $this->setProperty('sourcePrefixLength', strlen('/source/') - 1);
        $this->setProperty('excludePaths', []);
        $this->setProperty('groupHomePathFolder', '');
        $this->setProperty('groupHomePathStorageUid', 0);
        $this->setProperty('userHomePathFolder', '');
        $this->setProperty('userHomePathStorageUid', 0);
        $this->setProperty('folderCache', ['/' => $rootTargetFolder]);
    }

    private function createRootTargetStub(): Folder
    {
        $folder = $this->createStub(Folder::class);
        $folder->method('hasFolder')->willReturn(false);
        $folder->method('createFolder')->willReturn($folder);

        return $folder;
    }

    /**
     * Replace the default output stub with a mock for tests that need to verify output.
     */
    private function mockOutput(): OutputInterface
    {
        $output = $this->createMock(OutputInterface::class);
        $this->setProperty('output', $output);

        return $output;
    }

    // -------------------------------------------------------
    // configure()
    // -------------------------------------------------------

    public function testConfigureSetsTwoRequiredArguments(): void
    {
        $definition = $this->subject->getDefinition();
        self::assertTrue($definition->hasArgument('source'));
        self::assertTrue($definition->hasArgument('target'));
        self::assertTrue($definition->getArgument('source')->isRequired());
        self::assertTrue($definition->getArgument('target')->isRequired());
        self::assertTrue($definition->hasOption('refindex-updated'));
    }

    // -------------------------------------------------------
    // ignoredFolders parsing
    // -------------------------------------------------------

    public function testParseIgnoredFoldersParsesFalNotation(): void
    {
        self::assertSame(
            [
                ['storageUid' => 1, 'path' => 'bilderpool'],
                ['storageUid' => 1, 'path' => 'form_definitions'],
                ['storageUid' => 2, 'path' => 'some-other-folder'],
            ],
            $this->callMethod('parseIgnoredFolders', ['1:bilderpool, 1:/form_definitions/, 2:some-other-folder'])
        );
    }

    public function testParseIgnoredFoldersDeduplicatesEntries(): void
    {
        self::assertSame(
            [
                ['storageUid' => 1, 'path' => 'bilderpool'],
            ],
            $this->callMethod('parseIgnoredFolders', ['1:bilderpool, 1:/bilderpool/'])
        );
    }

    public function testParseIgnoredFoldersRejectsFilesystemPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must use FAL notation');
        $this->callMethod('parseIgnoredFolders', ['public/fileadmin/bilderpool']);
    }

    public function testParseIgnoredFoldersRejectsStorageRoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('below the storage root');
        $this->callMethod('parseIgnoredFolders', ['1:/']);
    }

    public function testNormalizeFalIdentifierPathTrimsSlashesAndBackslashes(): void
    {
        self::assertSame('some/path', $this->callMethod('normalizeFalIdentifierPath', ['\\some\\path\\']));
    }

    // -------------------------------------------------------
    // isExcludedPath()
    // -------------------------------------------------------

    public function testIsExcludedPathReturnsFalseWhenNoPathsConfigured(): void
    {
        $this->setProperty('excludePaths', []);
        $this->setProperty('sourceRootIdentifier', '/fileadmin/');
        self::assertFalse($this->callMethod('isExcludedPath', [$this->createFolderStub('/fileadmin/some/', 'some')]));
    }

    public function testIsExcludedPathReturnsTrueForExactMatch(): void
    {
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'fileadmin/excluded'],
        ]);
        $this->setProperty('sourceRootIdentifier', '/fileadmin/');
        self::assertTrue($this->callMethod('isExcludedPath', [$this->createFolderStub('/fileadmin/excluded/', 'excluded')]));
    }

    public function testIsExcludedPathReturnsTrueForSubfolderMatch(): void
    {
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'fileadmin/excluded'],
        ]);
        $this->setProperty('sourceRootIdentifier', '/fileadmin/');
        self::assertTrue($this->callMethod('isExcludedPath', [$this->createFolderStub('/fileadmin/excluded/nested/', 'nested')]));
    }

    public function testIsExcludedPathReturnsFalseForNonMatch(): void
    {
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'fileadmin/excluded'],
        ]);
        $this->setProperty('sourceRootIdentifier', '/fileadmin/');
        self::assertFalse($this->callMethod('isExcludedPath', [$this->createFolderStub('/fileadmin/included/', 'included')]));
    }

    public function testIsExcludedPathReturnsFalseForDifferentStorage(): void
    {
        $this->setProperty('excludePaths', [
            ['storageUid' => 2, 'path' => 'fileadmin/excluded'],
        ]);
        $this->setProperty('sourceRootIdentifier', '/fileadmin/');
        self::assertFalse($this->callMethod('isExcludedPath', [$this->createFolderStub('/fileadmin/excluded/', 'excluded', 1)]));
    }

    public function testIsExcludedPathUsesStorageRootRelativeFalPath(): void
    {
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'bilderpool'],
        ]);
        $this->setProperty('sourceRootIdentifier', '/');
        self::assertTrue($this->callMethod('isExcludedPath', [$this->createFolderStub('/bilderpool/', 'bilderpool')]));
    }

    // -------------------------------------------------------
    // confirmReferenceIndexUpdated()
    // -------------------------------------------------------

    public function testConfirmReferenceIndexUpdatedReturnsTrueWhenOptionIsSet(): void
    {
        $input = $this->createStub(InputInterface::class);
        $input->method('hasOption')->willReturnMap([['refindex-updated', true]]);
        $input->method('getOption')->willReturnMap([['refindex-updated', true]]);

        self::assertTrue($this->callMethod('confirmReferenceIndexUpdated', [
            $input,
            $this->createStub(OutputInterface::class),
        ]));
    }

    public function testConfirmReferenceIndexUpdatedReturnsFalseForNonInteractiveInputWithoutOption(): void
    {
        $input = $this->createStub(InputInterface::class);
        $input->method('hasOption')->willReturnMap([['refindex-updated', false]]);
        $input->method('isInteractive')->willReturn(false);

        self::assertFalse($this->callMethod('confirmReferenceIndexUpdated', [
            $input,
            $this->createStub(OutputInterface::class),
        ]));
    }

    // -------------------------------------------------------
    // isProtectedBackendHomeFolder()
    // -------------------------------------------------------

    public function testIsProtectedBackendHomeFolderReturnsFalseWhenNotConfigured(): void
    {
        $this->setProperty('groupHomePathFolder', '');
        $this->setProperty('userHomePathFolder', '');
        self::assertFalse($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/groups/editors/', 'editors')]));
    }

    public function testIsProtectedBackendHomeFolderReturnsFalseForDifferentStorage(): void
    {
        $this->setProperty('groupHomePathFolder', '/groups/');
        $this->setProperty('groupHomePathStorageUid', 1);
        self::assertFalse($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/groups/editors/', 'editors', 2)]));
    }

    public function testIsProtectedBackendHomeFolderReturnsFalseWhenNotInConfiguredHomePath(): void
    {
        $this->setProperty('groupHomePathFolder', '/groups/');
        $this->setProperty('groupHomePathStorageUid', 1);
        self::assertFalse($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/other/editors/', 'editors', 1)]));
    }

    public function testIsProtectedBackendHomeFolderReturnsTrueForDirectGroupHomeSubfolder(): void
    {
        $this->setProperty('groupHomePathFolder', '/groups/');
        $this->setProperty('groupHomePathStorageUid', 1);
        self::assertTrue($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/groups/396/', '396', 1)]));
    }

    public function testIsProtectedBackendHomeFolderReturnsTrueForDirectUserHomeSubfolder(): void
    {
        $this->setProperty('userHomePathFolder', '/users/');
        $this->setProperty('userHomePathStorageUid', 1);
        self::assertTrue($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/users/editor/', 'editor', 1)]));
    }

    public function testIsProtectedBackendHomeFolderReturnsFalseForNestedFolder(): void
    {
        $this->setProperty('groupHomePathFolder', '/groups/');
        $this->setProperty('groupHomePathStorageUid', 1);
        self::assertFalse($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/groups/editors/subfolder/', 'subfolder', 1)]));
    }

    public function testIsProtectedBackendHomeFolderReturnsFalseForHomeRoot(): void
    {
        $this->setProperty('groupHomePathFolder', '/groups/');
        $this->setProperty('groupHomePathStorageUid', 1);
        self::assertFalse($this->callMethod('isProtectedBackendHomeFolder', [$this->createFolderStub('/groups/', 'groups', 1)]));
    }

    // -------------------------------------------------------
    // loadGroupHomePath()
    // -------------------------------------------------------

    public function testLoadGroupHomePathSetsPropertiesFromValidConfig(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['groupHomePath'] = '1:/groups/';
        $this->callMethod('loadGroupHomePath');
        self::assertSame(1, $this->getProperty('groupHomePathStorageUid'));
        self::assertSame('/groups/', $this->getProperty('groupHomePathFolder'));
    }

    public function testLoadGroupHomePathDoesNothingForEmptyConfig(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['groupHomePath'] = '';
        $this->callMethod('loadGroupHomePath');
        self::assertSame(0, $this->getProperty('groupHomePathStorageUid'));
        self::assertSame('', $this->getProperty('groupHomePathFolder'));
    }

    // -------------------------------------------------------
    // loadUserHomePath()
    // -------------------------------------------------------

    public function testLoadUserHomePathSetsPropertiesFromValidConfig(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['userHomePath'] = '2:/users/';
        $this->callMethod('loadUserHomePath');
        self::assertSame(2, $this->getProperty('userHomePathStorageUid'));
        self::assertSame('/users/', $this->getProperty('userHomePathFolder'));
    }

    public function testLoadUserHomePathDoesNothingForMalformedConfig(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['userHomePath'] = 'malformed-no-colon';
        $this->callMethod('loadUserHomePath');
        self::assertSame(0, $this->getProperty('userHomePathStorageUid'));
        self::assertSame('', $this->getProperty('userHomePathFolder'));
    }

    public function testLoadGroupHomePathDoesNothingForMalformedConfig(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['groupHomePath'] = 'malformed-no-colon';
        $this->callMethod('loadGroupHomePath');
        self::assertSame(0, $this->getProperty('groupHomePathStorageUid'));
        self::assertSame('', $this->getProperty('groupHomePathFolder'));
    }

    public function testLoadGroupHomePathDoesNothingWhenConfigMissing(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE'] = [];
        $this->callMethod('loadGroupHomePath');
        self::assertSame(0, $this->getProperty('groupHomePathStorageUid'));
        self::assertSame('', $this->getProperty('groupHomePathFolder'));
    }

    // -------------------------------------------------------
    // loadConfiguration()
    // -------------------------------------------------------

    public function testLoadConfigurationParsesIgnoredFolders(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')
            ->willReturn(['ignoredFolders' => '1:path1, 1:/path2/, 2:path3']);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $this->callMethod('loadConfiguration');
        self::assertSame(
            [
                ['storageUid' => 1, 'path' => 'path1'],
                ['storageUid' => 1, 'path' => 'path2'],
                ['storageUid' => 2, 'path' => 'path3'],
            ],
            $this->getProperty('excludePaths')
        );
    }

    public function testLoadConfigurationHandlesEmptyPaths(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['excludePaths' => '']);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $this->callMethod('loadConfiguration');
        self::assertSame([], $this->getProperty('excludePaths'));
    }

    public function testLoadConfigurationThrowsForInvalidIgnoredFolders(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['ignoredFolders' => 'public/fileadmin/bilderpool']);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $this->expectException(\InvalidArgumentException::class);
        $this->callMethod('loadConfiguration');
    }

    public function testLoadConfigurationHandlesException(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')
            ->willThrowException(new \RuntimeException('Not found'));
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $this->callMethod('loadConfiguration');
        self::assertSame([], $this->getProperty('excludePaths'));
    }

    public function testLoadConfigurationHandlesMissingExcludePathsKey(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $this->callMethod('loadConfiguration');
        self::assertSame([], $this->getProperty('excludePaths'));
    }

    // -------------------------------------------------------
    // excludeTargetFolder()
    // -------------------------------------------------------

    public function testExcludeTargetFolderAddsRelativeTargetPathWithinSource(): void
    {
        $this->setProperty('sourceRootIdentifier', '/source/');
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'existing'],
        ]);

        $targetFolder = $this->createFolderStub('/source/unreferenced/', 'unreferenced');

        $this->callMethod('excludeTargetFolder', [$targetFolder]);

        self::assertSame(
            [
                ['storageUid' => 1, 'path' => 'existing'],
                ['storageUid' => 1, 'path' => 'source/unreferenced'],
            ],
            $this->getProperty('excludePaths')
        );
    }

    public function testExcludeTargetFolderAddsTargetPathWhenSourceIsStorageRoot(): void
    {
        $this->setProperty('sourceRootIdentifier', '/');
        $this->setProperty('excludePaths', []);

        $targetFolder = $this->createFolderStub('/unreferencedFiles/', 'unreferencedFiles');

        $this->callMethod('excludeTargetFolder', [$targetFolder]);

        self::assertSame(
            [
                ['storageUid' => 1, 'path' => 'unreferencedFiles'],
            ],
            $this->getProperty('excludePaths')
        );
    }

    public function testExcludeTargetFolderDoesNothingOutsideSource(): void
    {
        $this->setProperty('sourceRootIdentifier', '/source/');
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'existing'],
        ]);

        $targetFolder = $this->createFolderStub('/target/', 'target');

        $this->callMethod('excludeTargetFolder', [$targetFolder]);

        self::assertSame(
            [
                ['storageUid' => 1, 'path' => 'existing'],
            ],
            $this->getProperty('excludePaths')
        );
    }

    // -------------------------------------------------------
    // hasReferences()
    // -------------------------------------------------------

    public function testHasReferencesReturnsTrueWhenReferencesExist(): void
    {
        $this->registerHasReferencesStubs(3);
        self::assertTrue($this->callMethod('hasReferences', [42]));
    }

    public function testHasReferencesReturnsFalseWhenNoReferencesExist(): void
    {
        $this->registerHasReferencesStubs(0);
        self::assertFalse($this->callMethod('hasReferences', [42]));
    }

    // -------------------------------------------------------
    // init()
    // -------------------------------------------------------

    public function testInitReturnsNullWhenSourceDoesNotExist(): void
    {
        $output = $this->mockOutput();

        $resourceFactory = $this->createStub(ResourceFactory::class);
        $resourceFactory->method('getFolderObjectFromCombinedIdentifier')
            ->willThrowException(new \RuntimeException('Not found'));
        GeneralUtility::setSingletonInstance(ResourceFactory::class, $resourceFactory);

        $output->expects(self::once())
            ->method('writeln')
            ->with(self::stringContains('source directory'));

        self::assertNull($this->callMethod('init', ['1:/missing/', '1:/target/']));
    }

    public function testInitReturnsNullWhenTargetDoesNotExist(): void
    {
        $output = $this->mockOutput();
        $sourceFolder = $this->createFolderStub('/source/', 'source', 1);

        $resourceFactory = $this->createStub(ResourceFactory::class);
        $resourceFactory->method('getFolderObjectFromCombinedIdentifier')
            ->willReturnCallback(static function (string $id) use ($sourceFolder) {
                if ($id === '1:/source/') {
                    return $sourceFolder;
                }
                throw new \RuntimeException('Not found');
            });
        GeneralUtility::setSingletonInstance(ResourceFactory::class, $resourceFactory);

        $output->expects(self::once())
            ->method('writeln')
            ->with(self::stringContains('target directory'));

        self::assertNull($this->callMethod('init', ['1:/source/', '1:/missing/']));
    }

    public function testInitReturnsNullWhenStoragesDiffer(): void
    {
        $output = $this->mockOutput();
        $sourceFolder = $this->createFolderStub('/source/', 'source', 1);
        $targetFolder = $this->createFolderStub('/target/', 'target', 2);

        $resourceFactory = $this->createStub(ResourceFactory::class);
        $resourceFactory->method('getFolderObjectFromCombinedIdentifier')
            ->willReturnCallback(static function (string $id) use ($sourceFolder, $targetFolder) {
                return match ($id) {
                    '1:/source/' => $sourceFolder,
                    '2:/target/' => $targetFolder,
                    default => throw new \RuntimeException('Unknown'),
                };
            });
        GeneralUtility::setSingletonInstance(ResourceFactory::class, $resourceFactory);

        $output->expects(self::once())
            ->method('writeln')
            ->with(self::stringContains('same storage'));

        self::assertNull($this->callMethod('init', ['1:/source/', '2:/target/']));
    }

    public function testInitReturnsFolderOnSuccess(): void
    {
        $sourceFolder = $this->createFolderStub('/source/', 'source', 1);
        $targetFolder = $this->createFolderStub('/target/', 'target', 1);

        $resourceFactory = $this->createStub(ResourceFactory::class);
        $resourceFactory->method('getFolderObjectFromCombinedIdentifier')
            ->willReturnCallback(static function (string $id) use ($sourceFolder, $targetFolder) {
                return match ($id) {
                    '1:/source/' => $sourceFolder,
                    '1:/target/' => $targetFolder,
                    default => throw new \RuntimeException('Unknown'),
                };
            });
        GeneralUtility::setSingletonInstance(ResourceFactory::class, $resourceFactory);

        $result = $this->callMethod('init', ['1:/source/', '1:/target/']);

        self::assertSame($sourceFolder, $result);
        self::assertSame('/source/', $this->getProperty('sourceRootIdentifier'));
        self::assertSame(7, $this->getProperty('sourcePrefixLength'));
        self::assertSame('1:/target/', $this->getProperty('targetFolderIdentifier'));
        self::assertSame($targetFolder, $this->getProperty('folderCache')['/']);
    }

    // -------------------------------------------------------
    // cleanupWebpFile()
    // -------------------------------------------------------

    public function testCleanupWebpDeletesExistingFile(): void
    {
        $output = $this->mockOutput();

        $webpFile = $this->createMock(File::class);
        $webpFile->expects(self::once())->method('delete');
        $webpFile->method('getIdentifier')->willReturn('/source/image.jpg.webp');

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getFile')->willReturn($webpFile);

        $folder = $this->createStub(Folder::class);
        $folder->method('getIdentifier')->willReturn('/source/');
        $folder->method('hasFile')->willReturn(true);
        $folder->method('getStorage')->willReturn($storage);

        $output->expects(self::once())
            ->method('writeln')
            ->with(self::stringContains('Cleaned up WebP file'));

        $this->callMethod('cleanupWebpFile', [$folder, 'image.jpg']);
    }

    public function testCleanupWebpDoesNothingWhenNotFound(): void
    {
        $output = $this->mockOutput();

        $folder = $this->createStub(Folder::class);
        $folder->method('getIdentifier')->willReturn('/source/');
        $folder->method('hasFile')->willReturn(false);

        $output->expects(self::never())->method('writeln');

        $this->callMethod('cleanupWebpFile', [$folder, 'image.jpg']);
    }

    public function testCleanupWebpHandlesError(): void
    {
        $output = $this->mockOutput();

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getFile')
            ->willThrowException(new \RuntimeException('Cannot delete'));

        $folder = $this->createStub(Folder::class);
        $folder->method('getIdentifier')->willReturn('/source/');
        $folder->method('hasFile')->willReturn(true);
        $folder->method('getStorage')->willReturn($storage);

        $output->expects(self::once())
            ->method('writeln')
            ->with(self::stringContains('Warning'));

        $this->callMethod('cleanupWebpFile', [$folder, 'photo.png']);
    }

    // -------------------------------------------------------
    // process()
    // -------------------------------------------------------

    public function testProcessSkipsTargetFolder(): void
    {
        $this->setProperty('targetFolderIdentifier', '1:/target/');
        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/target/');
        $folder->expects(self::never())->method('getFiles');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessSkipsTargetSubfolder(): void
    {
        $this->setProperty('targetFolderIdentifier', '1:/target/');
        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/target/sub/');
        $folder->expects(self::never())->method('getFiles');

        $this->callMethod('process', [$folder]);
    }

    public static function blacklistedDirectoryProvider(): \Generator
    {
        yield '_processed_' => ['_processed_'];
        yield '_temp_' => ['_temp_'];
        yield '_recycler_' => ['_recycler_'];
        yield '_thumbs' => ['_thumbs'];
    }

    #[DataProvider('blacklistedDirectoryProvider')]
    public function testProcessSkipsBlacklistedDirectory(string $directoryName): void
    {
        $this->setProperty('targetFolderIdentifier', '1:/target/');
        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/' . $directoryName . '/');
        $folder->method('getName')->willReturn($directoryName);
        $folder->expects(self::never())->method('getFiles');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessSkipsExcludedPath(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());
        $this->setProperty('excludePaths', [
            ['storageUid' => 1, 'path' => 'source/excluded'],
        ]);

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);

        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/excluded/');
        $folder->method('getName')->willReturn('excluded');
        $folder->method('getIdentifier')->willReturn('/source/excluded/');
        $folder->method('getStorage')->willReturn($storage);
        $folder->expects(self::never())->method('getFiles');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessMovesUnreferencedFile(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $sourceFile = $this->createMock(File::class);
        $sourceFile->method('getUid')->willReturn(42);
        $sourceFile->method('getName')->willReturn('image.jpg');
        $sourceFile->method('getIdentifier')->willReturn('/source/files/image.jpg');
        $sourceFile->expects(self::once())->method('moveTo')->willReturn($sourceFile);

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/files/');
        $folder->method('getName')->willReturn('files');
        $folder->method('getIdentifier')->willReturn('/source/files/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$sourceFile]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('hasFile')->willReturn(false);
        $folder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));

        $this->registerHasReferencesStubs(0);

        $this->callMethod('process', [$folder]);
    }

    public function testProcessSkipsReferencedFile(): void
    {
        $output = $this->mockOutput();
        $this->initProcessProperties($this->createRootTargetStub());

        $sourceFile = $this->createMock(File::class);
        $sourceFile->method('getUid')->willReturn(42);
        $sourceFile->method('getName')->willReturn('important.jpg');
        $sourceFile->method('getIdentifier')->willReturn('/source/files/important.jpg');
        $sourceFile->expects(self::never())->method('moveTo');

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/files/');
        $folder->method('getName')->willReturn('files');
        $folder->method('getIdentifier')->willReturn('/source/files/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$sourceFile]);
        $folder->method('getFileCount')->willReturn(1);

        $this->registerHasReferencesStubs(1);

        $output->expects(self::never())->method('writeln');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessSkipsBlacklistedFiles(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $htaccess = $this->createMock(File::class);
        $htaccess->method('getUid')->willReturn(10);
        $htaccess->method('getName')->willReturn('.htaccess');
        $htaccess->expects(self::never())->method('moveTo');

        $indexHtml = $this->createMock(File::class);
        $indexHtml->method('getUid')->willReturn(11);
        $indexHtml->method('getName')->willReturn('index.html');
        $indexHtml->expects(self::never())->method('moveTo');

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/dir/');
        $folder->method('getName')->willReturn('dir');
        $folder->method('getIdentifier')->willReturn('/source/dir/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$htaccess, $indexHtml]);
        $folder->method('getFileCount')->willReturn(2);

        $this->callMethod('process', [$folder]);
    }

    public function testProcessSkipsFileWithNoUid(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $file = $this->createMock(File::class);
        $file->method('getUid')->willReturn(0);
        $file->method('getName')->willReturn('orphan.jpg');
        $file->expects(self::never())->method('moveTo');

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/dir/');
        $folder->method('getName')->willReturn('dir');
        $folder->method('getIdentifier')->willReturn('/source/dir/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$file]);
        $folder->method('getFileCount')->willReturn(1);

        $this->callMethod('process', [$folder]);
    }

    public function testProcessDeletesEmptyFolder(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/empty/');
        $folder->method('getName')->willReturn('empty');
        $folder->method('getIdentifier')->willReturn('/source/empty/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));
        $folder->expects(self::once())->method('delete')->with(false);

        $this->callMethod('process', [$folder]);
    }

    public function testProcessDoesNotDeleteUserUploadFolder(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/user_upload/');
        $folder->method('getName')->willReturn('user_upload');
        $folder->method('getIdentifier')->willReturn('/source/user_upload/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->expects(self::never())->method('delete');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessDoesNotDeleteProtectedGroupHomeFolder(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());
        $this->setProperty('groupHomePathFolder', '/source/groups/');
        $this->setProperty('groupHomePathStorageUid', 1);

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);

        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/groups/editors/');
        $folder->method('getName')->willReturn('editors');
        $folder->method('getIdentifier')->willReturn('/source/groups/editors/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($storage);
        $folder->expects(self::never())->method('delete');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessDoesNotDeleteProtectedUserHomeFolder(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());
        $this->setProperty('userHomePathFolder', '/source/users/');
        $this->setProperty('userHomePathStorageUid', 1);

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);

        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/users/editor/');
        $folder->method('getName')->willReturn('editor');
        $folder->method('getIdentifier')->willReturn('/source/users/editor/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($storage);
        $folder->expects(self::never())->method('delete');

        $this->callMethod('process', [$folder]);
    }

    public function testProcessHandlesMoveError(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $sourceFile = $this->createStub(File::class);
        $sourceFile->method('getUid')->willReturn(42);
        $sourceFile->method('getName')->willReturn('duplicate.jpg');
        $sourceFile->method('getIdentifier')->willReturn('/source/files/duplicate.jpg');
        $sourceFile->method('moveTo')
            ->willThrowException(new ExistingTargetFileNameException('File exists', 1));

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/files/');
        $folder->method('getName')->willReturn('files');
        $folder->method('getIdentifier')->willReturn('/source/files/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$sourceFile]);
        $folder->method('getFileCount')->willReturn(1);

        $this->registerHasReferencesStubs(0);

        $messages = [];
        $output = $this->createStub(OutputInterface::class);
        $output->method('writeln')
            ->willReturnCallback(static function (string $message) use (&$messages) {
                $messages[] = $message;
            });
        $this->setProperty('output', $output);

        $this->callMethod('process', [$folder]);

        self::assertCount(2, $messages);
        self::assertStringContainsString('Moving unreferenced file', $messages[0]);
        self::assertStringContainsString('Error moving file', $messages[1]);
    }

    public function testProcessHandlesFolderDeletionError(): void
    {
        $output = $this->mockOutput();
        $this->initProcessProperties($this->createRootTargetStub());

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/locked/');
        $folder->method('getName')->willReturn('locked');
        $folder->method('getIdentifier')->willReturn('/source/locked/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));
        $folder->method('delete')
            ->willThrowException(new \RuntimeException('Permission denied'));

        $output->expects(self::once())
            ->method('writeln')
            ->with(self::stringContains('Warning: Could not delete'));

        $this->callMethod('process', [$folder]);
    }

    public function testProcessRecursesIntoSubfolders(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $subFolder = $this->createMock(Folder::class);
        $subFolder->method('getCombinedIdentifier')->willReturn('1:/source/sub/');
        $subFolder->method('getName')->willReturn('sub');
        $subFolder->method('getIdentifier')->willReturn('/source/sub/');
        $subFolder->method('getSubfolders')->willReturn([]);
        $subFolder->method('getFiles')->willReturn([]);
        $subFolder->method('getFileCount')->willReturn(0);
        $subFolder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));
        $subFolder->expects(self::once())->method('delete')->with(false);

        $parentFolder = $this->createStub(Folder::class);
        $parentFolder->method('getCombinedIdentifier')->willReturn('1:/source/parent/');
        $parentFolder->method('getName')->willReturn('parent');
        $parentFolder->method('getIdentifier')->willReturn('/source/parent/');
        $parentFolder->method('getSubfolders')->willReturn([$subFolder]);
        $parentFolder->method('getFiles')->willReturn([]);
        $parentFolder->method('getFileCount')->willReturn(0);
        $parentFolder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));

        $this->callMethod('process', [$parentFolder]);
    }

    public function testProcessDoesNotResolveTargetSubfolderWithoutFileToMove(): void
    {
        $rootTarget = $this->createMock(Folder::class);
        $rootTarget->expects(self::never())->method('hasFolder');
        $rootTarget->expects(self::never())->method('getSubfolder');
        $rootTarget->expects(self::never())->method('createFolder');
        $this->initProcessProperties($rootTarget);

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/files/');
        $folder->method('getName')->willReturn('files');
        $folder->method('getIdentifier')->willReturn('/source/files/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));

        $this->callMethod('process', [$folder]);
    }

    public function testProcessUsesExistingTargetSubfolderForUnreferencedFile(): void
    {
        $targetFolder = $this->createStub(Folder::class);

        $rootTarget = $this->createMock(Folder::class);
        $rootTarget->method('hasFolder')->with('files')->willReturn(true);
        $rootTarget->method('getSubfolder')->with('files')->willReturn($targetFolder);
        $rootTarget->expects(self::never())->method('createFolder');
        $this->initProcessProperties($rootTarget);

        $sourceFile = $this->createMock(File::class);
        $sourceFile->method('getUid')->willReturn(42);
        $sourceFile->method('getName')->willReturn('image.jpg');
        $sourceFile->method('getIdentifier')->willReturn('/source/files/image.jpg');
        $sourceFile->expects(self::once())->method('moveTo')->with($targetFolder)->willReturn($sourceFile);

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/files/');
        $folder->method('getName')->willReturn('files');
        $folder->method('getIdentifier')->willReturn('/source/files/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$sourceFile]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));

        $this->registerHasReferencesStubs(0);

        $this->callMethod('process', [$folder]);
    }

    public function testProcessCreatesMissingTargetSubfolderForUnreferencedFile(): void
    {
        $targetFolder = $this->createMock(Folder::class);

        $rootTarget = $this->createMock(Folder::class);
        $rootTarget->method('hasFolder')->with('newdir')->willReturn(false);
        $rootTarget->expects(self::once())->method('createFolder')->with('newdir')->willReturn($targetFolder);
        $this->initProcessProperties($rootTarget);

        $sourceFile = $this->createMock(File::class);
        $sourceFile->method('getUid')->willReturn(42);
        $sourceFile->method('getName')->willReturn('image.jpg');
        $sourceFile->method('getIdentifier')->willReturn('/source/newdir/image.jpg');
        $sourceFile->expects(self::once())->method('moveTo')->with($targetFolder)->willReturn($sourceFile);

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/newdir/');
        $folder->method('getName')->willReturn('newdir');
        $folder->method('getIdentifier')->willReturn('/source/newdir/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$sourceFile]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('getStorage')->willReturn($this->createStub(ResourceStorage::class));

        $this->registerHasReferencesStubs(0);

        $this->callMethod('process', [$folder]);
    }

    public function testProcessCleansUpWebpAfterMove(): void
    {
        $this->initProcessProperties($this->createRootTargetStub());

        $webpFile = $this->createMock(File::class);
        $webpFile->expects(self::once())->method('delete');
        $webpFile->method('getIdentifier')->willReturn('/source/files/photo.png.webp');

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);
        $storage->method('getFile')->willReturn($webpFile);

        $sourceFile = $this->createStub(File::class);
        $sourceFile->method('getUid')->willReturn(99);
        $sourceFile->method('getName')->willReturn('photo.png');
        $sourceFile->method('getIdentifier')->willReturn('/source/files/photo.png');
        $sourceFile->method('moveTo')->willReturn($sourceFile);

        $folder = $this->createStub(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn('1:/source/files/');
        $folder->method('getName')->willReturn('files');
        $folder->method('getIdentifier')->willReturn('/source/files/');
        $folder->method('getSubfolders')->willReturn([]);
        $folder->method('getFiles')->willReturn([$sourceFile]);
        $folder->method('getFileCount')->willReturn(0);
        $folder->method('hasFile')->willReturn(true);
        $folder->method('getStorage')->willReturn($storage);

        $this->registerHasReferencesStubs(0);

        $this->callMethod('process', [$folder]);
    }

    // -------------------------------------------------------
    // execute()
    // -------------------------------------------------------

    public function testExecuteReturnsSuccessOnValidInput(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $GLOBALS['TYPO3_CONF_VARS']['BE']['groupHomePath'] = '';

        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);

        $sourceFolder = $this->createStub(Folder::class);
        $sourceFolder->method('getIdentifier')->willReturn('/source/');
        $sourceFolder->method('getName')->willReturn('source');
        $sourceFolder->method('getCombinedIdentifier')->willReturn('1:/source/');
        $sourceFolder->method('getStorage')->willReturn($storage);
        $sourceFolder->method('getSubfolders')->willReturn([]);
        $sourceFolder->method('getFiles')->willReturn([]);
        $sourceFolder->method('getFileCount')->willReturn(0);

        $targetFolder = $this->createStub(Folder::class);
        $targetFolder->method('getIdentifier')->willReturn('/target/');
        $targetFolder->method('getName')->willReturn('target');
        $targetFolder->method('getCombinedIdentifier')->willReturn('1:/target/');
        $targetFolder->method('getStorage')->willReturn($storage);

        $resourceFactory = $this->createStub(ResourceFactory::class);
        $resourceFactory->method('getFolderObjectFromCombinedIdentifier')
            ->willReturnCallback(static function (string $id) use ($sourceFolder, $targetFolder) {
                return match ($id) {
                    '1:/source/' => $sourceFolder,
                    '1:/target/' => $targetFolder,
                    default => throw new \RuntimeException('Unknown'),
                };
            });
        GeneralUtility::setSingletonInstance(ResourceFactory::class, $resourceFactory);

        $input = $this->createStub(InputInterface::class);
        $input->method('getArgument')
            ->willReturnMap([
                ['source', '1:/source/'],
                ['target', '1:/target/'],
            ]);
        $input->method('hasOption')->willReturnMap([['refindex-updated', true]]);
        $input->method('getOption')->willReturnMap([['refindex-updated', true]]);

        $output = $this->createStub(OutputInterface::class);

        $result = $this->callMethod('execute', [$input, $output]);
        self::assertSame(Command::SUCCESS, $result);
    }

    public function testExecuteReturnsFailureWhenInitFails(): void
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);

        $GLOBALS['TYPO3_CONF_VARS']['BE']['groupHomePath'] = '';

        $resourceFactory = $this->createStub(ResourceFactory::class);
        $resourceFactory->method('getFolderObjectFromCombinedIdentifier')
            ->willThrowException(new \RuntimeException('Not found'));
        GeneralUtility::setSingletonInstance(ResourceFactory::class, $resourceFactory);

        $input = $this->createStub(InputInterface::class);
        $input->method('getArgument')
            ->willReturnMap([
                ['source', '1:/missing/'],
                ['target', '1:/target/'],
            ]);

        $output = $this->createStub(OutputInterface::class);

        $result = $this->callMethod('execute', [$input, $output]);
        self::assertSame(Command::FAILURE, $result);
    }
}
