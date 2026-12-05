<?php

declare(strict_types=1);

namespace Bizkit\VersioningBundle\Tests;

use Bizkit\VersioningBundle\BizkitVersioningBundle;
use Bizkit\VersioningBundle\Command\IncrementCommand;
use Bizkit\VersioningBundle\Reader\ReaderInterface;
use Bizkit\VersioningBundle\Reader\YamlFileReader;
use Bizkit\VersioningBundle\Strategy\IncrementingStrategy;
use Bizkit\VersioningBundle\Strategy\SemVerStrategy;
use Bizkit\VersioningBundle\Strategy\StrategyInterface;
use Bizkit\VersioningBundle\Tests\Fixtures\CustomStrategy;
use Bizkit\VersioningBundle\Tests\Fixtures\CustomVCSHandler;
use Bizkit\VersioningBundle\VCS\GitHandler;
use Bizkit\VersioningBundle\VCS\TaggingMode;
use Bizkit\VersioningBundle\VCS\VCSHandlerInterface;
use Bizkit\VersioningBundle\Writer\WriterInterface;
use Bizkit\VersioningBundle\Writer\YamlFileWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Exception\LoaderLoadException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpKernel\Kernel;

#[CoversClass(BizkitVersioningBundle::class)]
final class BizkitVersioningBundleTest extends TestCase
{
    public function testDefaultConfig(): void
    {
        $config = $this->processConfiguration(['bizkit_versioning' => []]);

        self::assertSame([
            'parameter_prefix' => 'application',
            'strategy' => 'incrementing',
            'filename' => 'version',
            'filepath' => '%kernel.project_dir%/config',
            'format' => 'yaml',
            'vcs' => [
                'handler' => 'git',
                'commit_message' => 'Update application version to %s',
                'tagging_mode' => TaggingMode::Ask,
                'tag_message' => 'Update application version to %s',
                'name' => null,
                'email' => null,
                'path_to_executable' => null,
            ],
        ], $config);
    }

    public function testConfigWhenVCSIsTrue(): void
    {
        $config = $this->processConfiguration(['bizkit_versioning' => [
            'vcs' => true,
        ]]);

        self::assertArrayHasKey('vcs', $config);
        self::assertSame([
            'handler' => 'git',
            'commit_message' => 'Update application version to %s',
            'tagging_mode' => TaggingMode::Ask,
            'tag_message' => 'Update application version to %s',
            'name' => null,
            'email' => null,
            'path_to_executable' => null,
        ], $config['vcs']);
    }

    public function testConfigWhenVCSIsFalse(): void
    {
        $config = $this->processConfiguration(['bizkit_versioning' => [
            'vcs' => false,
        ]]);

        self::assertArrayHasKey('vcs', $config);
        self::assertSame([
            'handler' => null,
            'commit_message' => 'Update application version to %s',
            'tagging_mode' => TaggingMode::Ask,
            'tag_message' => 'Update application version to %s',
            'name' => null,
            'email' => null,
            'path_to_executable' => null,
        ], $config['vcs']);
    }

    #[DataProvider('provideVCSTaggingModeAsStringCases')]
    public function testConfigWhenVCSTaggingModeIsString(string $taggingMode, TaggingMode $expectedTaggingMode): void
    {
        $config = $this->processConfiguration(['bizkit_versioning' => [
            'vcs' => [
                'tagging_mode' => $taggingMode,
            ],
        ]]);

        self::assertArrayHasKey('vcs', $config);
        self::assertSame([
            'tagging_mode' => $expectedTaggingMode,
            'handler' => 'git',
            'commit_message' => 'Update application version to %s',
            'tag_message' => 'Update application version to %s',
            'name' => null,
            'email' => null,
            'path_to_executable' => null,
        ], $config['vcs']);
    }

    public static function provideVCSTaggingModeAsStringCases(): iterable
    {
        yield ['always', TaggingMode::Always];
        yield ['ask', TaggingMode::Ask];
        yield ['never', TaggingMode::Never];
    }

    public function testConfigWhenVCSTaggingModeIsInvalidString(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid tagging mode provided: expected one of "always", "ask", "never", got "invalid_mode".');

        $this->processConfiguration(['bizkit_versioning' => [
            'vcs' => [
                'tagging_mode' => 'invalid_mode',
            ],
        ]]);
    }

    private function processConfiguration(array $configs): array
    {
        $extension = (new BizkitVersioningBundle())->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);

        $configuration = $extension->getConfiguration([], new ContainerBuilder());

        return (new Processor())->processConfiguration($configuration, $configs);
    }

    public function testDefaultServicesAreRegistered(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        self::assertTrue($container->has(YamlFileReader::class));
        self::assertTrue($container->getDefinition(YamlFileReader::class)->hasTag('bizkit_versioning.reader'));

        self::assertTrue($container->has(YamlFileWriter::class));
        self::assertTrue($container->getDefinition(YamlFileWriter::class)->hasTag('bizkit_versioning.writer'));

        self::assertTrue($container->has(IncrementingStrategy::class));
        self::assertTrue($container->getDefinition(IncrementingStrategy::class)->hasTag('bizkit_versioning.strategy'));

        self::assertTrue($container->has(SemVerStrategy::class));
        self::assertTrue($container->getDefinition(SemVerStrategy::class)->hasTag('bizkit_versioning.strategy'));

        self::assertTrue($container->has(GitHandler::class));
        self::assertTrue($container->getDefinition(GitHandler::class)->hasTag('bizkit_versioning.vcs_handler'));

        self::assertTrue($container->has(IncrementCommand::class));
        self::assertTrue($container->getDefinition(IncrementCommand::class)->hasTag('console.command'));
    }

    public function testPlaceholderValuesAreResolvedForFilepath(): void
    {
        $config = [
            'filepath' => '%placeholder.dir%',
        ];

        $container = self::getContainer();
        $container->setParameter('placeholder.dir', __DIR__);
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        self::assertTrue($container->hasParameter('.bizkit_versioning.file'));
        self::assertSame(__DIR__.'/version.yaml', $container->getParameter('.bizkit_versioning.file'));
    }

    public function testVersionFileIsAddedAsResourceIfExists(): void
    {
        $config = [
            'filepath' => __DIR__.'/Fixtures',
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $resources = array_map('strval', $container->getResources());
        self::assertContains(__DIR__.'/Fixtures/version.yaml', $resources);
    }

    public function testVersionFileIsAddedAsResourceIfDoesNotExist(): void
    {
        $config = [
            'filepath' => __DIR__.'/Fixtures',
            'filename' => 'foo',
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $resources = array_map('strval', $container->getResources());
        self::assertThat($resources, self::logicalOr(
            self::containsIdentical($file = __DIR__.'/Fixtures/foo.yaml'),
            self::containsIdentical('existence.'.$file),
        ));
    }

    public function testVersionParametersAreLoadedFromYamlVersionFile(): void
    {
        $config = [
            'filepath' => __DIR__.'/Fixtures',
            'format' => 'yaml',
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        self::assertTrue($container->hasParameter('app.version'));
        self::assertSame('1.2.3', $container->getParameter('app.version'));

        self::assertTrue($container->hasParameter('app.version_hash'));
        self::assertSame('b0e8daa258acbb6fc4c86f89e0c9183e', $container->getParameter('app.version_hash'));

        self::assertTrue($container->hasParameter('app.release_date'));
        self::assertSame('2020-05-22T11:58:13+02:00', $container->getParameter('app.release_date'));
    }

    public function testExceptionIsNotThrownWhenVersionFileDoesNotExist(): void
    {
        $config = [
            'filename' => 'foo',
            'filepath' => __DIR__.'/Fixtures',
            'format' => 'yaml',
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        self::assertFalse($container->hasParameter('app.version'));
        self::assertFalse($container->hasParameter('app.version_hash'));
        self::assertFalse($container->hasParameter('app.release_date'));
    }

    public function testExceptionIsThrownWhenInvalidVersionFileFormatIsProvided(): void
    {
        $mergedConfig = [
            'filename' => 'foo',
            'filepath' => __DIR__.'/Fixtures',
            'format' => 'invalid-format',
            'parameter_prefix' => 'application',
            'strategy' => 'incrementing',
            'vcs' => [
                'handler' => 'git',
                'commit_message' => null,
                'tag_message' => null,
                'name' => null,
                'email' => null,
                'path_to_executable' => null,
            ],
        ];

        $container = new ContainerBuilder();

        $instanceof = [];
        $configurator = new ContainerConfigurator($container, new PhpFileLoader($container, new FileLocator()), $instanceof, __FILE__, __FILE__);

        $this->expectException(LoaderLoadException::class);

        (new BizkitVersioningBundle())->loadExtension($mergedConfig, $configurator, $container);
    }

    public function testStrategiesAreAutomaticallyTagged(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $container->register(CustomStrategy::class)
            ->setAutoconfigured(true)
            ->setPublic(true) // we don't want the service to be removed when we compile the container
        ;

        $container->compile();

        self::assertTrue($container->has(CustomStrategy::class));
        self::assertTrue($container->getDefinition(CustomStrategy::class)->hasTag('bizkit_versioning.strategy'));
    }

    public function testVCSHandlersAreAutomaticallyTagged(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $container->register(CustomVCSHandler::class)
            ->setAutoconfigured(true)
            ->setPublic(true) // we don't want the service to be removed when we compile the container
        ;

        $container->compile();

        self::assertTrue($container->has(CustomVCSHandler::class));
        self::assertTrue($container->getDefinition(CustomVCSHandler::class)->hasTag('bizkit_versioning.vcs_handler'));
    }

    public function testReaderAliasIsRegistered(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);
        $bundle->process($container);

        self::assertTrue($container->hasAlias(ReaderInterface::class));
        self::assertSame(YamlFileReader::class, (string) $container->getAlias(ReaderInterface::class));
    }

    public function testExceptionIsThrownOnInvalidReaderFormat(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $container->removeDefinition(YamlFileReader::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown configuration value "yaml", there is no service with the tag "bizkit_versioning.reader" and attribute "format" with that value registered.');

        $bundle->process($container);
    }

    public function testWriterAliasIsRegistered(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);
        $bundle->process($container);

        self::assertTrue($container->hasAlias(WriterInterface::class));
        self::assertSame(YamlFileWriter::class, (string) $container->getAlias(WriterInterface::class));
    }

    public function testExceptionIsThrownOnInvalidWriterFormat(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $container->removeDefinition(YamlFileWriter::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown configuration value "yaml", there is no service with the tag "bizkit_versioning.writer" and attribute "format" with that value registered.');

        $bundle->process($container);
    }

    public function testStrategyAliasIsRegistered(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);
        $bundle->process($container);

        self::assertTrue($container->hasAlias(StrategyInterface::class));
        self::assertSame(IncrementingStrategy::class, (string) $container->getAlias(StrategyInterface::class));
    }

    public function testExceptionIsThrownOnInvalidStrategy(): void
    {
        $config = [
            'filepath' => __DIR__,
            'strategy' => 'foo',
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown configuration value "foo", there is no service with the tag "bizkit_versioning.strategy" and attribute "alias" with that value registered.');

        $bundle->process($container);
    }

    public function testVCSHandlerAliasIsRegisteredWhenConfigurationIsNotNull(): void
    {
        $config = [
            'filepath' => __DIR__,
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);
        $bundle->process($container);

        self::assertTrue($container->hasAlias(VCSHandlerInterface::class));
        self::assertSame(GitHandler::class, (string) $container->getAlias(VCSHandlerInterface::class));
    }

    public function testVCSHandlerAliasIsNotRegisteredWhenConfigurationIsNull(): void
    {
        $config = [
            'filepath' => __DIR__,
            'vcs' => [
                'handler' => null,
            ],
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);
        $bundle->process($container);

        self::assertFalse($container->hasAlias(VCSHandlerInterface::class));
    }

    public function testExceptionIsThrownOnInvalidVCSHandler(): void
    {
        $config = [
            'filepath' => __DIR__,
            'vcs' => [
                'handler' => 'foo',
            ],
        ];

        $container = self::getContainer($bundle = new BizkitVersioningBundle());
        $container->getExtension('bizkit_versioning')->load([$config], $container);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown configuration value "foo", there is no service with the tag "bizkit_versioning.vcs_handler" and attribute "alias" with that value registered.');

        $bundle->process($container);
    }

    #[DataProvider('serviceIds')]
    public function testServiceCanBeInstantiated(string $serviceId): void
    {
        $container = self::getContainer();
        $container->getExtension('bizkit_versioning')->load([], $container);

        $container->getDefinition($serviceId)->setPublic(true);
        $container->compile();

        self::assertInstanceOf($serviceId, $container->get($serviceId));
    }

    public static function serviceIds(): iterable
    {
        yield [GitHandler::class];
        yield [IncrementCommand::class];
    }

    private static function getContainer(?BizkitVersioningBundle $bundle = null): ContainerBuilder
    {
        $bundle ??= new BizkitVersioningBundle();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', __DIR__);
        $container->setParameter('kernel.build_dir', __DIR__);
        $container->setParameter('kernel.environment', 'test');

        $container->registerExtension($bundle->getContainerExtension());
        $bundle->build($container);

        // On Symfony 8.1+ the kernel registers the bundle as a compiler pass instead of build(),
        // but since these tests don't use a kernel, it must be done manually, {@see https://github.com/symfony/symfony/pull/62800}
        // @TODO Make unconditional when Symfony <8.1 support is dropped
        if (Kernel::VERSION_ID >= 80100) { // @phpstan-ignore greaterOrEqual.alwaysTrue
            $container->addCompilerPass($bundle, PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);
        }

        return $container;
    }
}
