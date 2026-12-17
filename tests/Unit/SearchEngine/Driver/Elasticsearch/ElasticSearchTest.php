<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 *
 * Copyright (c) 2022 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\taoAdvancedSearch\tests\Unit\SearchEngine\Driver\Elasticsearch;

use DG\BypassFinals;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Endpoints\Indices;
use Elastic\Elasticsearch\Response\Elasticsearch as ResponseElasticsearch;
use Exception;
use oat\tao\model\search\index\IndexDocument;
use oat\tao\model\search\ResultSet;
use oat\tao\model\search\strategy\GenerisSearch;
use oat\tao\model\search\SyntaxException;
use oat\taoAdvancedSearch\model\SearchEngine\AggregationQuery;
use oat\taoAdvancedSearch\model\SearchEngine\AggregationResult;
use oat\taoAdvancedSearch\model\SearchEngine\Contract\IndexerInterface;
use oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch\ElasticSearch;
use oat\taoAdvancedSearch\model\SearchEngine\IndexingResult;
use oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch\QueryBuilder;
use oat\taoAdvancedSearch\model\SearchEngine\Normalizer\SearchResultNormalizer;
use oat\taoAdvancedSearch\model\SearchEngine\Query;
use oat\taoAdvancedSearch\model\SearchEngine\SearchResult;
use oat\taoAdvancedSearch\model\SearchEngine\Service\IndexConfigurationProvider;
use oat\taoAdvancedSearch\model\SearchEngine\Service\IndexPrefixer;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionObject;
use RuntimeException;

class ElasticSearchTest extends TestCase
{
    /** @var ElasticSearch */
    private $sut;

    /** @var Client|MockObject */
    private $client;

    /** @var GenerisSearch|MockObject */
    private $generisSearch;

    /** @var QueryBuilder|MockObject */
    private $queryBuilder;

    /** @var LoggerInterface|MockObject */
    private $logger;

    /** @var IndexerInterface|MockObject */
    private $indexer;

    /** @var SearchResultNormalizer|MockObject */
    private $searchResultNormalizer;

    /** @var IndexPrefixer|MockObject */
    private $prefixer;

    protected function setUp(): void
    {
        BypassFinals::enable();
        parent::setUp();
        $this->generisSearch = $this->createMock(GenerisSearch::class);
        $this->queryBuilder = $this->createMock(QueryBuilder::class);
        $this->client = $this->createMock(Client::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->indexer = $this->createMock(IndexerInterface::class);
        $this->prefixer = $this->createMock(IndexPrefixer::class);
        $this->searchResultNormalizer = $this->createMock(SearchResultNormalizer::class);

        $this->sut = new ElasticSearch(
            $this->client,
            $this->queryBuilder,
            $this->indexer,
            $this->prefixer,
            $this->logger,
            $this->searchResultNormalizer,
            new IndexConfigurationProvider()
        );

        $this->sut->setIndexFile(__DIR__ . '/../../../../sample/testIndexes.conf.php');

        $this->prefixer
            ->expects($this->any())
            ->method('prefix')
            ->willReturnArgument(0);

        $this->searchResultNormalizer
            ->expects($this->any())
            ->method('normalizeByByResultSet')
            ->willReturnArgument(0);

        $reflection = new ReflectionObject($this->sut);
        $clientProperty = $reflection->getProperty('client');
        $clientProperty->setAccessible(true);
        $clientProperty->setValue(
            $this->sut,
            $this->client
        );
    }

    public function testSearch(): void
    {
        $query = [
            'index' => 'indexName',
            'body' => json_encode(
                [
                    'query' => [
                        'query_string' => [
                            'default_operator' => 'AND',
                            'query' => 'a:"b"'
                        ]
                    ],
                    'size' => 777,
                    'from' => 7,
                    'sort' => [],
                ]
            )
        ];

        $responseMock = $this->createMock(ResponseElasticsearch::class);
        $responseMock->method('asArray')
            ->willReturn([]);
        $this->client
            ->method('search')
            ->with($query)
            ->willReturn($responseMock);

        $query = (new Query('indexName'))
            ->setOffset(7)
            ->setLimit(777)
            ->addCondition('a:"b"');

        $this->assertEquals(new SearchResult([], 0), $this->sut->search($query));
    }

    public function testIterateDocumentIdsReadsEveryPageAndClearsScroll(): void
    {
        $query = ['term' => ['item_uris' => 'item-uri']];
        $firstPage = $this->createMock(ResponseElasticsearch::class);
        $firstPage->method('asArray')->willReturn([
            '_scroll_id' => 'first',
            'hits' => ['hits' => [['_id' => 'test-a']]],
        ]);
        $nextPages = $this->createMock(ResponseElasticsearch::class);
        $nextPages->method('asArray')->willReturnOnConsecutiveCalls(
            ['_scroll_id' => 'second', 'hits' => ['hits' => [['_id' => 'test-b']]]],
            ['_scroll_id' => 'last', 'hits' => ['hits' => []]]
        );
        $this->client->expects($this->once())->method('search')->with([
            'index' => 'tests',
            'scroll' => '1m',
            'allow_partial_search_results' => false,
            'body' => ['query' => $query, '_source' => false, 'size' => 100, 'sort' => ['_doc']],
        ])->willReturn($firstPage);
        $this->client->expects($this->exactly(2))->method('scroll')->willReturn($nextPages);
        $this->client->expects($this->once())->method('clearScroll')->with([
            'body' => ['scroll_id' => ['last']],
        ]);

        self::assertSame(['test-a', 'test-b'], iterator_to_array($this->sut->iterateDocumentIds('tests', $query)));
    }

    /** @dataProvider incompleteScrollPages */
    public function testIterateDocumentIdsRejectsIncompleteScrollPages(array $page): void
    {
        $this->client->method('search')->willReturn($this->scrollResponse([
            '_scroll_id' => 'first',
            'hits' => ['hits' => [['_id' => 'test-a']]],
        ]));
        $this->client->expects($this->once())->method('scroll')
            ->willReturn($this->scrollResponse(['_scroll_id' => 'incomplete'] + $page));
        $this->client->expects($this->once())->method('clearScroll')->with([
            'body' => ['scroll_id' => ['incomplete']],
        ]);

        $ids = $this->sut->iterateDocumentIds('tests', []);
        self::assertSame('test-a', $ids->current());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Elasticsearch scroll returned an incomplete page for index "tests".');
        $ids->next();
    }

    public static function incompleteScrollPages(): array
    {
        return [
            'failed shard with hits' => [[
                '_shards' => ['failed' => 1],
                'hits' => ['hits' => [['_id' => 'partial-hit']]],
            ]],
            'timed-out empty page' => [[
                'timed_out' => true,
                'hits' => ['hits' => []],
            ]],
            'missing hits' => [[]],
            'null hits' => [['hits' => ['hits' => null]]],
            'non-array hits' => [['hits' => ['hits' => 'invalid']]],
        ];
    }

    public function testIterateDocumentIdsClearsLastKnownScrollIdWhenScrollThrows(): void
    {
        $failure = new RuntimeException('Scroll failed');
        $this->client->method('search')->willReturn($this->scrollResponse([
            '_scroll_id' => 'first',
            'hits' => ['hits' => [['_id' => 'test-a']]],
        ]));
        $this->client->expects($this->exactly(2))->method('scroll')->willReturnOnConsecutiveCalls(
            $this->scrollResponse(['_scroll_id' => 'second', 'hits' => ['hits' => [['_id' => 'test-b']]]]),
            $this->throwException($failure)
        );
        $this->client->expects($this->once())->method('clearScroll')->with([
            'body' => ['scroll_id' => ['second']],
        ]);

        $this->expectExceptionObject($failure);
        iterator_to_array($this->sut->iterateDocumentIds('tests', []));
    }

    public function testIterateDocumentIdsLogsCleanupFailureAfterCompletion(): void
    {
        $this->client->method('search')->willReturn($this->scrollResponse([
            '_scroll_id' => 'last',
            'hits' => ['hits' => []],
        ]));
        $this->client->expects($this->never())->method('scroll');
        $this->client->expects($this->once())->method('clearScroll')
            ->with(['body' => ['scroll_id' => ['last']]])
            ->willThrowException(new RuntimeException('Cleanup failed'));
        $this->logger->expects($this->once())->method('warning')
            ->with('Could not clear Elasticsearch scroll: Cleanup failed');

        self::assertSame([], iterator_to_array($this->sut->iterateDocumentIds('tests', [])));
    }

    public function testIterateDocumentIdsPreservesScrollFailureWhenCleanupAlsoThrows(): void
    {
        $failure = new RuntimeException('Scroll failed');
        $this->client->method('search')->willReturn($this->scrollResponse([
            '_scroll_id' => 'first',
            'hits' => ['hits' => [['_id' => 'test-a']]],
        ]));
        $this->client->expects($this->once())->method('scroll')->willThrowException($failure);
        $this->client->expects($this->once())->method('clearScroll')
            ->with(['body' => ['scroll_id' => ['first']]])
            ->willThrowException(new RuntimeException('Cleanup failed'));
        $this->logger->expects($this->once())->method('warning')
            ->with('Could not clear Elasticsearch scroll: Cleanup failed');

        $this->expectExceptionObject($failure);
        iterator_to_array($this->sut->iterateDocumentIds('tests', []));
    }

    public function testCountDocuments(): void
    {
        $this->client
            ->method('count')
            ->with(
                [
                    'index' => 'indexName',
                ]
            )
            ->willReturn(
                [
                    'count' => 777,
                ]
            );

        $this->assertEquals(777, $this->sut->countDocuments('indexName'));
    }

    public function testQueryCallElasticSearchCaseClassIsSupported(): void
    {
        $validType = 'http://www.tao.lu/Ontologies/TAOItem.rdf#Item';

        $this->generisSearch->expects($this->never())
            ->method('query');

        $this->mockDebugLogger();

        $documentUri = 'https://tao.docker.localhost/ontologies/tao.rdf#i5ef45f413088c8e7901a84708e84ec';

        $responseMock = $this->createMock(ResponseElasticsearch::class);
        $responseMock->method('asArray')
            ->willReturn([
                'hits' => [
                    'hits' => [
                        [
                            '_id' => $documentUri,
                            '_source' => [
                                'attr1' => 'attr1 Value',
                                'attr2' => 'attr2 Value',
                                'attr3' => 'attr3 Value',
                            ],
                        ]
                    ],
                    'total' => [
                        'value' => 1
                    ]
                ]
            ]);

        $this->client->expects($this->once())
            ->method('search')
            ->willReturn($responseMock);

        $resultSet = $this->sut->query('item', $validType);

        $this->assertInstanceOf(ResultSet::class, $resultSet);
        $this->assertCount(1, $resultSet->getArrayCopy());
        $this->assertCount(4, $resultSet->getArrayCopy()[0]);
    }

    public function testQueryCallElasticSearchGenericError(): void
    {
        $this->expectException(SyntaxException::class);
        $validType = 'http://www.tao.lu/Ontologies/TAOItem.rdf#Item';

        $this->generisSearch->expects($this->never())
            ->method('query');

        $this->mockDebugLogger();

        $this->logger->expects($this->once())
            ->method('error')
            ->with('Elasticsearch: An unknown error occurred during search "internal error"');

        $documentUri = 'https://tao.docker.localhost/ontologies/tao.rdf#i5ef45f413088c8e7901a84708e84ec';

        $this->client->expects($this->once())
            ->method('search')
            ->willThrowException(new Exception('internal error'));

        $resultSet = $this->sut->query('item', $validType);
    }

    public function testQueryCallElasticSearch400Error(): void
    {
        $this->expectException(SyntaxException::class);
        $validType = 'http://www.tao.lu/Ontologies/TAOItem.rdf#Item';

        $this->generisSearch->expects($this->never())
            ->method('query');

        $this->mockDebugLogger();

        $this->logger->expects($this->once())
            ->method('error')
            ->with('Elasticsearch: There is an error in your search query, system returned: ' .
                'Error {"error":{"reason": "Error"}}');

        $documentUri = 'https://tao.docker.localhost/ontologies/tao.rdf#i5ef45f413088c8e7901a84708e84ec';

        $this->client->expects($this->once())
            ->method('search')
            ->willThrowException(new Exception('{"error":{"reason": "Error"}}', 400));

        $resultSet = $this->sut->query('item', $validType);
    }

    public function testQueryAcceptsClassObjectAsType(): void
    {
        $typeUri = 'http://www.tao.lu/Ontologies/TAOItem.rdf#Item';
        $class = $this->createMock(\core_kernel_classes_Class::class);
        $class->expects($this->once())
            ->method('getUri')
            ->willReturn($typeUri);

        $queryParams = [
            'index' => 'items',
            'size' => 30,
            'from' => 0,
            'client' => ['ignore' => 404],
            'body' => '{}',
        ];

        $this->queryBuilder->expects($this->once())
            ->method('getSearchParams')
            ->with('adasd', $typeUri, 0, 30, 'id', 'DESC')
            ->willReturn($queryParams);

        $this->logger->expects($this->once())->method('debug');

        $responseMock = $this->createMock(ResponseElasticsearch::class);
        $responseMock->method('asArray')->willReturn([
            'hits' => [
                'hits' => [],
                'total' => ['value' => 0],
            ],
        ]);
        $this->client->expects($this->once())
            ->method('search')
            ->willReturn($responseMock);

        $resultSet = $this->sut->query('adasd', $class, 0, '30', 'id', 'DESC');
        $this->assertInstanceOf(ResultSet::class, $resultSet);
    }

    public function testAggregate()
    {
        $aggQuery = new AggregationQuery(
            new Query('indexName'),
            [
                'matching_uris' => [
                    'terms' => [
                        'field' => 'item_uris',
                        'include' => [
                            "used-item-uri-1",
                            "not-used-item-uri-1"
                        ]
                    ]
                ]
            ],
            [
                'item_uris' => [
                    "used-item-uri-1",
                    "not-used-item-uri-1"
                ]
            ]
        );
        $this->prefixer->expects($this->once())
            ->method('prefix')
            ->with('indexName')
            ->willReturn('indexName');

        $responseMock = $this->createMock(ResponseElasticsearch::class);

        $this->client->expects($this->once())
            ->method('search')
            ->willReturn($responseMock);

        $responseMock->expects($this->once())
            ->method('asArray')
            ->willReturn([
                'hits' => [
                    'total' => [
                        'value' => 1
                    ]
                ],
                'aggregations' => [
                    'matching_uris' => [
                        'buckets' => [
                            [
                                'key' => 'used-item-uri-1',
                                'doc_count' => 1
                            ]
                        ]
                    ]
                ]
            ]);

        $res = $this->sut->aggregate($aggQuery);
        $this->assertInstanceOf(AggregationResult::class, $res);
    }
    public function testCreateIndexesCallIndexCreationBasedOnIndexOption(): void
    {
        $indexMock = $this->createMock(Indices::class);
        $responseMock = $this->createMock(ResponseElasticsearch::class);
        $responseMock->method('asBool')->willReturn(false);
        $indexMock->expects($this->exactly(2))
            ->method('exists')
            ->willReturn($responseMock);
        $indexMock->expects($this->exactly(2))
            ->method('create')
            ->withConsecutive(
                [
                    [
                        'index' => 'items',
                        'body' => [
                            'mappings' => [
                                'properties' => [
                                    'class' => [
                                        'type' => 'text',
                                    ],
                                ]
                            ]
                        ]
                    ]
                ],
                [
                    [
                        'index' => 'tests',
                        'body' => [
                            'mappings' => [
                                'properties' => [
                                    'use' => [
                                        'type' => 'keyword',
                                    ],
                                ]
                            ]
                        ]
                    ]
                ]
            );

        $this->client->expects($this->any())
            ->method('indices')
            ->willReturn($indexMock);

        $this->sut->createIndexes();
    }


    public function testPingTrue(): void
    {
        $responseMock = $this->createMock(ResponseElasticsearch::class);
        $responseMock->method('asBool')->willReturn(true);
        $this->client
            ->expects($this->once())
            ->method('ping')
            ->willReturn($responseMock);

        $this->assertEquals(true, $this->sut->ping());
    }

    public function testPingFalse(): void
    {
        $responseMock = $this->createMock(ResponseElasticsearch::class);
        $responseMock->method('asBool')->willReturn(false);
        $this->client
            ->expects($this->once())
            ->method('ping')
            ->willReturn($responseMock);

        $this->assertEquals(false, $this->sut->ping());
    }

    public function testIndexRefreshesTouchedIndex(): void
    {
        $document = $this->createMock(IndexDocument::class);
        $indexMock = $this->createMock(Indices::class);
        $existsResponseMock = $this->createMock(ResponseElasticsearch::class);
        $existsResponseMock->method('asBool')->willReturn(true);

        $this->client->expects($this->any())
            ->method('indices')
            ->willReturn($indexMock);

        $indexMock->expects($this->once())
            ->method('exists')
            ->with(['index' => 'items'])
            ->willReturn($existsResponseMock);

        $this->indexer->expects($this->once())
            ->method('getIndexNameByDocument')
            ->with($document)
            ->willReturn('items');

        $this->indexer->expects($this->once())
            ->method('buildIndex')
            ->willReturn(new IndexingResult(1));

        $indexMock->expects($this->once())
            ->method('refresh')
            ->with(['index' => 'items']);

        $this->assertSame(1, $this->sut->index([$document]));
    }

    public function testIndexRefreshesEachTouchedIndexInBatch(): void
    {
        $firstDocument = $this->createMock(IndexDocument::class);
        $secondDocument = $this->createMock(IndexDocument::class);
        $indexMock = $this->createMock(Indices::class);
        $existsResponseMock = $this->createMock(ResponseElasticsearch::class);
        $existsResponseMock->method('asBool')->willReturn(true);

        $this->client->expects($this->any())
            ->method('indices')
            ->willReturn($indexMock);

        $indexMock->expects($this->exactly(2))
            ->method('exists')
            ->willReturn($existsResponseMock);

        $this->indexer->expects($this->exactly(2))
            ->method('getIndexNameByDocument')
            ->withConsecutive([$firstDocument], [$secondDocument])
            ->willReturnOnConsecutiveCalls('items', 'tests');

        $this->indexer->expects($this->once())
            ->method('buildIndex')
            ->willReturn(new IndexingResult(2));

        $indexMock->expects($this->exactly(2))
            ->method('refresh')
            ->withConsecutive(
                [['index' => 'items']],
                [['index' => 'tests']]
            );

        $this->assertSame(2, $this->sut->index([$firstDocument, $secondDocument]));
    }

    public function testIndexLogsRefreshFailureAndReturnsIndexedCount(): void
    {
        $document = $this->createMock(IndexDocument::class);
        $indexMock = $this->createMock(Indices::class);
        $existsResponseMock = $this->createMock(ResponseElasticsearch::class);
        $existsResponseMock->method('asBool')->willReturn(true);

        $this->client->expects($this->any())
            ->method('indices')
            ->willReturn($indexMock);

        $indexMock->expects($this->once())
            ->method('exists')
            ->with(['index' => 'items'])
            ->willReturn($existsResponseMock);

        $this->indexer->expects($this->once())
            ->method('getIndexNameByDocument')
            ->willReturn('items');

        $this->indexer->expects($this->once())
            ->method('buildIndex')
            ->willReturn(new IndexingResult(1));

        $indexMock->expects($this->once())
            ->method('refresh')
            ->with(['index' => 'items'])
            ->willThrowException(new Exception('refresh failed'));

        $this->logger->expects($this->once())
            ->method('warning')
            ->with('Error refreshing index "items": refresh failed');

        $this->assertSame(1, $this->sut->index([$document]));
    }

    public function testRemoveDelegatesToIndexerWithoutRefresh(): void
    {
        $this->client->expects($this->never())
            ->method('indices');

        $this->indexer->expects($this->once())
            ->method('deleteDocument')
            ->with('id')
            ->willReturn(true);

        $this->assertTrue($this->sut->remove('id'));
    }

    /** @dataProvider requiredRefreshResults */
    public function testIndexWithRequiredRefreshChecksShardFailures(int $failedShards): void
    {
        $document = $this->createStub(IndexDocument::class);
        $indices = $this->createMock(Indices::class);
        $exists = $this->createStub(ResponseElasticsearch::class);
        $exists->method('asBool')->willReturn(true);
        $indices->method('exists')->with(['index' => 'tests'])->willReturn($exists);
        $indices->expects($this->once())->method('refresh')->with(['index' => 'tests'])
            ->willReturn($this->scrollResponse(['_shards' => ['failed' => $failedShards]]));
        $this->client->method('indices')->willReturn($indices);
        $this->indexer->method('getIndexNameByDocument')->with($document)->willReturn('tests');
        $this->indexer->expects($this->once())->method('buildIndex')->willReturn(new IndexingResult(1));

        if ($failedShards > 0) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Elasticsearch refresh was incomplete for index "tests".');
        }

        $this->sut->indexWithRequiredRefresh($document);
    }

    public static function requiredRefreshResults(): array
    {
        return ['complete refresh' => [0], 'failed shard' => [1]];
    }

    /** @dataProvider batchIndexResults */
    public function testIndexBatchWithRequiredRefresh(int $indexed, int $failedShards, ?string $error): void
    {
        $documents = [$this->createStub(IndexDocument::class), $this->createStub(IndexDocument::class)];
        $indices = $this->createMock(Indices::class);
        $exists = $this->createStub(ResponseElasticsearch::class);
        $exists->method('asBool')->willReturn(true);
        $indices->expects($this->once())->method('exists')->with(['index' => 'tests'])->willReturn($exists);
        $indices->expects($this->once())->method('refresh')->with(['index' => 'tests'])
            ->willReturn($this->scrollResponse(['_shards' => ['failed' => $failedShards]]));
        $this->client->method('indices')->willReturn($indices);
        $this->indexer->method('getIndexNameByDocument')->willReturn('tests');
        $this->indexer->expects($this->once())->method('buildIndex')
            ->with($this->callback(static fn (\Iterator $batch): bool => iterator_to_array($batch) === $documents))
            ->willReturn(new IndexingResult($indexed));

        if ($error !== null) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($error);
        }

        $this->sut->indexBatchWithRequiredRefresh($documents);
    }

    public static function batchIndexResults(): array
    {
        return [
            'complete batch' => [2, 0, null],
            'incomplete write' => [1, 0, 'Indexed 1 of 2 documents'],
            'incomplete refresh' => [2, 1, 'Elasticsearch refresh was incomplete for index "tests".'],
        ];
    }

    private function scrollResponse(array $page): ResponseElasticsearch
    {
        $response = $this->createStub(ResponseElasticsearch::class);
        $response->method('asArray')->willReturn($page);

        return $response;
    }

    private function mockDebugLogger(): void
    {
        $query = [
            'index' => 'items',
            'size' => 10,
            'from' => 0,
            'client' =>
                [
                    'ignore' => 404,
                ],
            'body' => '{"query":{"query_string":{"default_operator":"AND","query":"(\\"item\\")"}},' .
                '"sort":{"updated_at.raw":{"order":"DESC"},"label.raw":{"order":"DESC"}}}',
        ];

        $this->queryBuilder->expects($this->once())
            ->method('getSearchParams')
            ->willReturn($query);

        $this->logger->expects($this->once())
            ->method('debug')
            ->with('Elasticsearch Query ' . json_encode($query));
    }
}
