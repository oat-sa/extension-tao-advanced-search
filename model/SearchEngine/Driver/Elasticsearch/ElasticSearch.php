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

namespace oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch;

use ArrayIterator;
use Elastic\Elasticsearch\Client;
use Exception;
use Iterator;
use oat\tao\model\search\index\IndexDocument;
use oat\tao\model\search\SearchInterface as TaoSearchInterface;
use oat\tao\model\search\SyntaxException;
use oat\tao\model\search\ResultSet;
use oat\taoAdvancedSearch\model\SearchEngine\AggregationQuery;
use oat\taoAdvancedSearch\model\SearchEngine\AggregationResult;
use oat\taoAdvancedSearch\model\SearchEngine\Contract\IndexerInterface;
use oat\taoAdvancedSearch\model\SearchEngine\Contract\SearchInterface;
use oat\taoAdvancedSearch\model\SearchEngine\IndexingResult;
use oat\taoAdvancedSearch\model\SearchEngine\Normalizer\SearchResultNormalizer;
use oat\taoAdvancedSearch\model\SearchEngine\Query;
use oat\taoAdvancedSearch\model\SearchEngine\SearchResult;
use oat\taoAdvancedSearch\model\SearchEngine\Service\IndexConfigurationProvider;
use oat\taoAdvancedSearch\model\SearchEngine\Service\IndexPrefixer;
use Psr\Log\LoggerInterface;
use RuntimeException;

class ElasticSearch implements SearchInterface, TaoSearchInterface
{
    /** @var Client */
    private $client;

    /** @var QueryBuilder */
    private $queryBuilder;

    /** @var IndexerInterface */
    private $indexer;

    /** @var IndexPrefixer */
    private $prefixer;

    /** @var LoggerInterface */
    private $logger;

    /** @var SearchResultNormalizer */
    private $searchResultNormalizer;

    /** @var IndexConfigurationProvider */
    private $indexConfigurationProvider;

    /** @var IndexingResult|null */
    private $lastIndexingResult;

    public function __construct(
        Client $client,
        QueryBuilder $queryBuilder,
        IndexerInterface $indexer,
        IndexPrefixer $prefixer,
        LoggerInterface $logger,
        SearchResultNormalizer $searchResultNormalizer,
        IndexConfigurationProvider $indexConfigurationProvider
    ) {
        $this->client = $client;
        $this->queryBuilder = $queryBuilder;
        $this->indexer = $indexer;
        $this->prefixer = $prefixer;
        $this->logger = $logger;
        $this->searchResultNormalizer = $searchResultNormalizer;
        $this->indexConfigurationProvider = $indexConfigurationProvider;
    }

    public function setIndexFile(string $indexFile): void
    {
        $this->indexConfigurationProvider->setIndexFile($indexFile);
    }

    public function countDocuments(string $index): int
    {
        $result = $this->client->count(
            [
                'index' => $this->prefixer->prefix($index),
            ]
        );

        return $result['count'] ?? 0;
    }

    public function search(Query $query): SearchResult
    {
        $query = [
            'index' => $this->prefixer->prefix($query->getIndex()),
            'body' => json_encode(
                [
                    'query' => [
                        'query_string' => [
                            'default_operator' => 'AND',
                            'query' => $query->getQueryString()
                        ]
                    ],
                    'size' => $query->getLimit(),
                    'from' => $query->getOffset(),
                    'sort' => [],
                ]
            )
        ];

        return $this->buildResultSet($this->client->search($query)->asArray());
    }

    public function aggregate(AggregationQuery $aggQuery): ResultSet
    {
        $query = [
            'index' => $this->prefixer->prefix($aggQuery->getQuery()->getIndex()),
            'body' => json_encode(
                [
                    'query' => [
                        'bool' => [
                            'must' => [
                                [
                                    'terms' => $aggQuery->getTerms()
                                ]
                            ]
                        ]
                    ],
                    'size' => 0,
                    'aggs' => $aggQuery->getAggregations()
                ]
            )
        ];

        return $this->buildAggregationSet($this->client->search($query)->asArray());
    }

    public function query($queryString, $type, $start = 0, $count = 10, $order = 'id', $dir = 'DESC'): ResultSet
    {
        try {
            $query = $this->queryBuilder->getSearchParams(
                (string) $queryString,
                $this->normalizeQueryType($type),
                (int) $start,
                (int) $count,
                (string) $order,
                (string) $dir
            );
            $this->logger->debug(sprintf('Elasticsearch Query %s', json_encode($query)));

            return $this->searchResultNormalizer->normalizeByByResultSet(
                $this->buildResultSet($this->client->search($query)->asArray())
            );
        } catch (Exception $exception) {
            switch ($exception->getCode()) {
                case 400:
                    $json = json_decode($exception->getMessage(), true);
                    $message = __(
                        'There is an error in your search query, system returned: %s',
                        $json['error']['reason'] ?? ''
                    );
                    $this->logger->error(sprintf('Elasticsearch: %s %s', $message, $exception->getMessage()));
                    throw new SyntaxException($queryString, $message);
                default:
                    $message = 'An unknown error occurred during search';
                    $this->logger->error(sprintf('Elasticsearch: %s "%s"', $message, $exception->getMessage()));
                    throw new SyntaxException($queryString, __($message));
            }
        }
    }

    public function index($documents = []): int
    {
        return $this->indexDocuments($documents);
    }

    public function indexWithRequiredRefresh(IndexDocument $document): void
    {
        if ($this->indexDocuments([$document], true) !== 1) {
            throw new RuntimeException(sprintf(
                'Could not index document "%s": %s',
                $document->getId(),
                $this->lastIndexingResult?->getErrorMessage() ?? 'no document was indexed'
            ));
        }
    }

    /** @param IndexDocument[] $documents */
    public function indexBatchWithRequiredRefresh(array $documents): void
    {
        $expected = count($documents);
        $indexed = $this->indexDocuments($documents, true);
        if ($indexed !== $expected) {
            throw new RuntimeException(sprintf(
                'Indexed %d of %d documents: %s',
                $indexed,
                $expected,
                $this->lastIndexingResult?->getErrorMessage() ?? 'incomplete batch'
            ));
        }
    }

    private function indexDocuments($documents, bool $requireRefresh = false): int
    {
        $this->lastIndexingResult = null;

        $iterator = $documents instanceof Iterator
            ? $documents
            : new ArrayIterator($documents);

        $validatedDocuments = [];
        $indexNames = [];
        $skippedError = null;

        foreach ($iterator as $document) {
            if (!$document instanceof IndexDocument) {
                $actualType = is_object($document) ? get_class($document) : gettype($document);
                throw new \InvalidArgumentException(
                    'Expected an instance of IndexDocument, got ' . $actualType
                );
            }

            $indexName = $this->indexer->getIndexNameByDocument($document);

            if (!isset($indexNames[$indexName]) && !$this->isExistingIndex($indexName)) {
                $this->createIndexes();

                if (!$this->isExistingIndex($indexName)) {
                    $skippedError = sprintf('Index "%s" does not exist after creation attempt', $indexName);
                    $this->logger->warning($skippedError . ', skipping document');
                    continue;
                }
            }

            $validatedDocuments[] = $document;
            $indexNames[$indexName] = true;
        }

        if (empty($validatedDocuments)) {
            $this->lastIndexingResult = new IndexingResult(0, $skippedError);
            return 0;
        }

        $this->lastIndexingResult = $this->indexer->buildIndex(new ArrayIterator($validatedDocuments));

        $this->refreshIndexes(array_keys($indexNames), $requireRefresh);

        return $this->lastIndexingResult->getTotalIndexed();
    }

    public function getLastIndexingResult(): ?IndexingResult
    {
        return $this->lastIndexingResult;
    }

    public function remove($resourceId): bool
    {
        return $this->indexer->deleteDocument((string)$resourceId);
    }

    public function supportCustomIndex(): bool
    {
        return true;
    }

    public function createIndexes(): void
    {
        $definitions = $this->getIndexes();
        foreach ($definitions as $def) {
            $prefixedIndexName = $this->prefixer->prefix($def['index']);

            if ($this->isExistingIndex($prefixedIndexName)) {
                continue;
            }
            $def['index'] = $prefixedIndexName;
            unset($def['defaultSortField']);
            $this->client
                 ->indices()
                 ->create($def);
        }
    }

    public function updateAliases(): void
    {
        $indexes = $this->getIndexes();

        $aliases = [];

        foreach ($indexes as $index) {
            $indexName = $this->prefixer->prefix($index['index']);
            $aliases[$indexName] = current(array_keys($index['body']['aliases']));
        }
        $this->client->indices()->updateAliases(
            [
                'body' => [
                    'actions' => array_map(
                        function ($index, $alias) {
                            return [
                                'add' => [
                                    'index' => $index,
                                    'alias' => $alias
                                ]
                            ];
                        },
                        array_keys($aliases),
                        $aliases
                    )
                ]
            ]
        );
    }

    public function flush(): array
    {
        $indexes = $this->prefixer->prefixAll(IndexerInterface::AVAILABLE_INDEXES);
        $indexList = implode(',', $indexes);

        $params = [
            'index'               => $indexList,
            'ignore_unavailable'  => true,
            'allow_no_indices'    => true,
        ];

        return $this->client->indices()
                            ->delete($params)
                            ->asArray();
    }

    public function ping(): bool
    {
        return $this->client->ping()->asBool();
    }

    private function refreshIndexes(array $indexNames, bool $requireRefresh): void
    {
        foreach ($indexNames as $indexName) {
            try {
                $response = $this->client->indices()->refresh(['index' => $indexName]);
                if ($requireRefresh && ($response->asArray()['_shards']['failed'] ?? null) !== 0) {
                    throw new RuntimeException(sprintf(
                        'Elasticsearch refresh was incomplete for index "%s".',
                        $indexName
                    ));
                }
            } catch (\Throwable $e) {
                if ($requireRefresh) {
                    throw $e;
                }

                $this->logger->warning(
                    sprintf('Error refreshing index "%s": %s', $indexName, $e->getMessage())
                );
            }
        }
    }

    private function isExistingIndex(string $indexName): bool
    {
        try {
            return $this->client->indices()->exists(['index' => $indexName])->asBool();
        } catch (Exception $e) {
            $this->logger->error(sprintf('Error checking index existence: %s', $e->getMessage()));
            return false;
        }
    }

    private function buildResultSet(array $elasticResult = []): SearchResult
    {
        $uris = [];
        $total = 0;

        if ($elasticResult && isset($elasticResult['hits'])) {
            foreach ($elasticResult['hits']['hits'] as $document) {
                $document['_source']['id'] = $document['_id'];
                $uris[] = $document['_source'];
            }

            $total = is_array($elasticResult['hits']['total'])
                ? $elasticResult['hits']['total']['value']
                : $elasticResult['hits']['total'];
        }

        return new SearchResult($uris, $total);
    }

    public function searchWithBody(string $index, array $body): SearchResult
    {
        try {
            $params = [
                'index' => $this->prefixer->prefix($index),
                'body' => $body,
            ];

            $mustCount = count($body['query']['bool']['must'] ?? []);
            $this->logger->debug(
                sprintf(
                    'Elasticsearch raw body search index=%s from=%s size=%s mustClauses=%d',
                    $params['index'],
                    $body['from'] ?? 0,
                    $body['size'] ?? 10,
                    $mustCount
                )
            );

            return $this->buildResultSet($this->client->search($params)->asArray());
        } catch (Exception $exception) {
            $this->logger->error(
                sprintf('Elasticsearch raw body search failed: %s', $exception->getMessage())
            );

            throw $exception;
        }
    }

    /** @return iterable<string> */
    public function iterateDocumentIds(string $index, array $query): iterable
    {
        $keepAlive = '1m';
        $scrollId = null;

        try {
            $page = $this->client->search([
                'index' => $this->prefixer->prefix($index),
                'scroll' => $keepAlive,
                'allow_partial_search_results' => false,
                'body' => [
                    'query' => $query,
                    '_source' => false,
                    'size' => 100,
                    'sort' => ['_doc'],
                ],
            ])->asArray();
            while (true) {
                $scrollId = $page['_scroll_id'] ?? $scrollId;
                $hits = $page['hits']['hits'] ?? null;
                if (!is_array($hits) || ($page['timed_out'] ?? false) || ($page['_shards']['failed'] ?? 0) > 0) {
                    throw new RuntimeException(sprintf(
                        'Elasticsearch scroll returned an incomplete page for index "%s".',
                        $index
                    ));
                }

                if ($hits === []) {
                    break;
                }

                foreach ($hits as $hit) {
                    yield $hit['_id'];
                }
                $page = $this->client->scroll(['scroll_id' => $scrollId, 'scroll' => $keepAlive])->asArray();
            }
        } finally {
            if ($scrollId !== null) {
                try {
                    $this->client->clearScroll(['body' => ['scroll_id' => [$scrollId]]]);
                } catch (Exception $exception) {
                    $this->logger->warning('Could not clear Elasticsearch scroll: ' . $exception->getMessage());
                }
            }
        }
    }

    private function buildAggregationSet(array $elasticResult): AggregationResult
    {
        $total = 0;
        $uris = [];

        if (is_array($elasticResult) && !empty($elasticResult) && $this->hasHitsDefined($elasticResult)) {
            $total = $elasticResult['hits']['total']['value'];
        }

        foreach ($elasticResult['aggregations']['matching_uris']['buckets'] as $bucket) {
            $uris[] = $bucket['key'];
        }

        return new AggregationResult($uris, $total);
    }

    public function __toPhpCode()
    {
        return __CLASS__;
    }

    private function getIndexes(): array
    {
        return $this->indexConfigurationProvider->getIndexes();
    }

    /**
     * SearchProxy / ListResourceLookup pass a Class; structure UIs pass a string.
     *
     * @param mixed $type
     */
    private function normalizeQueryType($type): string
    {
        if ($type instanceof \core_kernel_classes_Resource) {
            return $type->getUri();
        }

        return (string) $type;
    }

    private function hasHitsDefined(array $elasticResult): bool
    {
        return isset(
            $elasticResult['hits'],
            $elasticResult['hits']['total'],
            $elasticResult['hits']['total']['value']
        );
    }
}
