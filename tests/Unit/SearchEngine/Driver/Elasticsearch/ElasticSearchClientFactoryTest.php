<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 *
 * Copyright (c) 2022 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\taoAdvancedSearch\tests\Unit\SearchEngine\Driver\Elasticsearch;

use DG\BypassFinals;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch\ElasticSearchClientFactory;
use oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch\ElasticSearchConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ElasticSearchClientFactoryTest extends TestCase
{
    private ClientBuilder $clientBuilder;
    private Client $client;
    private string|false $originalHosts;

    protected function setUp(): void
    {
        $this->originalHosts = getenv('ELASTICSEARCH_HOSTS');
        BypassFinals::enable();
        parent::setUp();
        putenv('ELASTICSEARCH_HOSTS');
        $this->client = $this->createStub(Client::class);
        $this->clientBuilder = $this->getMockBuilder(ClientBuilder::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'setElasticCloudId',
                'setApiKey',
                'setHosts',
                'setBasicAuthentication',
                'setCABundle',
                'build',
            ])
            ->getMock();
        $this->clientBuilder->method('build')->willReturn($this->client);
    }

    protected function tearDown(): void
    {
        $name = 'ELASTICSEARCH_HOSTS';
        putenv($this->originalHosts === false ? $name : $name . '=' . $this->originalHosts);

        parent::tearDown();
    }

    public function testCloudIdConfigurationIsUnchanged(): void
    {
        $this->clientBuilder->expects($this->once())
            ->method('setElasticCloudId')->with('cloud-id')->willReturnSelf();
        $this->clientBuilder->expects($this->once())
            ->method('setApiKey')->with('api-key', 'api-key-id')->willReturnSelf();
        $this->clientBuilder->expects($this->never())->method('setHosts');
        $this->clientBuilder->expects($this->never())->method('setCABundle');

        $factory = $this->createFactory([
            'cloud_id' => 'cloud-id',
            'api_key' => 'api-key',
            'api_key_id' => 'api-key-id',
            'ca_bundle' => '/missing/ca.crt',
        ]);

        $this->assertSame($this->client, $factory->create());
    }

    public function testDirectHostsSupportApiKeyAndVerifiedTls(): void
    {
        $this->clientBuilder->expects($this->never())->method('setElasticCloudId');
        $this->clientBuilder->expects($this->once())
            ->method('setHosts')->with(['https://elastic-ha-es-http.elastic.svc:9200'])->willReturnSelf();
        $this->clientBuilder->expects($this->once())
            ->method('setApiKey')->with('api-key', 'api-key-id')->willReturnSelf();
        $this->clientBuilder->expects($this->once())
            ->method('setCABundle')->with(__FILE__)->willReturnSelf();
        $this->clientBuilder->expects($this->never())->method('setBasicAuthentication');
        putenv('ELASTICSEARCH_HOSTS=https://elastic-ha-es-http.elastic.svc:9200');

        $factory = $this->createFactory([
            'hosts' => ['https://elastic-ha-es-http.elastic.svc:9200'],
            'cloud_id' => 'stale-cloud-id',
            'api_key' => 'api-key',
            'api_key_id' => 'api-key-id',
            'ca_bundle' => __FILE__,
        ]);

        $this->assertSame($this->client, $factory->create());
    }

    public function testDirectHostsRetainBasicAuthentication(): void
    {
        $this->clientBuilder->expects($this->once())
            ->method('setHosts')->with(['http://localhost:9200'])->willReturnSelf();
        $this->clientBuilder->expects($this->once())
            ->method('setBasicAuthentication')->with('user', 'pass')->willReturnSelf();
        $this->clientBuilder->expects($this->never())->method('setApiKey');

        $factory = $this->createFactory([
            'hosts' => ['http://localhost:9200'],
            'user' => 'user',
            'pass' => 'pass',
        ]);

        $this->assertSame($this->client, $factory->create());
    }

    public function testUnreadableCaDoesNotDisableTlsVerification(): void
    {
        $this->clientBuilder->expects($this->never())->method('setCABundle');
        $this->clientBuilder->expects($this->never())->method('build');

        $factory = $this->createFactory([
            'hosts' => ['https://elastic-ha-es-http.elastic.svc:9200'],
            'ca_bundle' => __DIR__ . '/missing-ca.pem',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not readable');
        $factory->create();
    }

    private function createFactory(array $overrides): ElasticSearchClientFactory
    {
        $values = array_merge([
            'hosts' => [],
            'cloud_id' => null,
            'username' => null,
            'password' => null,
            'api_key' => null,
            'api_key_id' => null,
            'ca_bundle' => null,
        ], $overrides);
        $config = $this->createMock(ElasticSearchConfig::class);
        $config->method('getElasticCloudId')->willReturn($values['cloud_id']);
        $config->method('getHosts')->willReturn($values['hosts']);
        $config->method('getElasticCloudApiKey')->willReturn($values['api_key']);
        $config->method('getElasticCloudApiKeyId')->willReturn($values['api_key_id']);
        $config->method('getCABundle')->willReturn($values['ca_bundle']);
        $config->method('getUsername')->willReturn($values['username'] ?? $values['user'] ?? null);
        $config->method('getPassword')->willReturn($values['password'] ?? $values['pass'] ?? null);

        $clientBuilder = $this->clientBuilder;
        return new class ($config, $clientBuilder) extends ElasticSearchClientFactory {
            private ClientBuilder $testClientBuilder;

            public function __construct(ElasticSearchConfig $config, ClientBuilder $clientBuilder)
            {
                parent::__construct($config);
                $this->testClientBuilder = $clientBuilder;
            }

            protected function createClientBuilder(): ClientBuilder
            {
                return $this->testClientBuilder;
            }
        };
    }
}
