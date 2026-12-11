<?php

declare(strict_types=1);

namespace oat\taoAdvancedSearch\tests\Unit\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use oat\generis\model\DependencyInjection\ServiceOptions;
use oat\oatbox\service\ServiceManager;
use oat\taoAdvancedSearch\migrations\Version202612111621051488_taoAdvancedSearch;
use oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch\ElasticSearchConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

class DirectHostElasticsearchConfigMigrationTest extends TestCase
{
    private const DIRECT_HOST_ENVIRONMENT = [
        'ELASTICSEARCH_HOSTS' => 'https://elastic.example:9200',
        'ELASTICSEARCH_PREFIX' => 'tenant-construct-1',
        'ELASTICSEARCH_CA_BUNDLE' => '/etc/elastic/ca.crt',
        'ELASTICSEARCH_API_KEY' => 'local-key',
        'ELASTICSEARCH_API_KEY_ID' => 'local-key-id',
    ];

    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    private ServiceManager $originalServiceManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalServiceManager = ServiceManager::getServiceManager();
        foreach (self::DIRECT_HOST_ENVIRONMENT as $name => $value) {
            $this->originalEnvironment[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        ServiceManager::setServiceManager($this->originalServiceManager);

        parent::tearDown();
    }

    public function testRemovesOnlySavedCloudSettingsAndCanBeRunAgain(): void
    {
        $expectedOptions = [
            ElasticSearchConfig::class => [
                'index_prefix' => 'saved-prefix',
                'hosts' => ['https://saved.example:9200'],
            ],
            'unrelated-service' => ['enabled' => true],
        ];
        $savedOptions = $expectedOptions;
        $savedOptions[ElasticSearchConfig::class] += [
            'elastic_cloud_id' => 'cloud-id',
            'elastic_cloud_api_key' => 'cloud-key',
            'elastic_cloud_api_key_id' => 'cloud-key-id',
        ];
        $serviceOptions = new ServiceOptions($savedOptions);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(ServiceOptions::class)->willReturn($serviceOptions);

        $serviceManager = $this->createMock(ServiceManager::class);
        $serviceManager->method('getContainer')->willReturn($container);
        $serviceManager->expects($this->once())
            ->method('register')
            ->with(ServiceOptions::SERVICE_ID, $this->identicalTo($serviceOptions));
        ServiceManager::setServiceManager($serviceManager);

        $migration = $this->createMigration();
        $schema = new Schema();
        $migration->up($schema);
        $migration->up($schema);

        self::assertSame($expectedOptions, $serviceOptions->getOptions());
    }

    /**
     * @dataProvider incompleteEnvironmentProvider
     */
    public function testDoesNotUpdateSettingsWhenDirectHostEnvironmentIsIncomplete(string $name, ?string $value): void
    {
        putenv($value === null ? $name : $name . '=' . $value);

        $serviceManager = $this->createMock(ServiceManager::class);
        $serviceManager->expects($this->never())->method('getContainer');
        $serviceManager->expects($this->never())->method('register');
        ServiceManager::setServiceManager($serviceManager);

        $this->createMigration()->up(new Schema());
    }

    public static function incompleteEnvironmentProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::DIRECT_HOST_ENVIRONMENT) as $name) {
            $cases[$name . ' unset'] = [$name, null];
            $cases[$name . ' blank'] = [$name, ' '];
        }

        return $cases;
    }

    private function createMigration(): Version202612111621051488_taoAdvancedSearch
    {
        return new Version202612111621051488_taoAdvancedSearch(
            $this->createMock(Connection::class),
            new NullLogger()
        );
    }
}
