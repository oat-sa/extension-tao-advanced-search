# TAO _taoAdvancedSearch_ extension

![TAO Logo](https://github.com/oat-sa/taohub-developer-guide/raw/master/resources/tao-logo.png)

![GitHub](https://img.shields.io/github/license/oat-sa/extension-tao-advanced-search.svg)
![GitHub release](https://img.shields.io/github/release/oat-sa/extension-tao-advanced-search.svg)
![GitHub commit activity](https://img.shields.io/github/commit-activity/y/oat-sa/extension-tao-advanced-search.svg)

[![codecov](https://codecov.io/gh/oat-sa/extension-tao-advanced-search/branch/master/graph/badge.svg?token=uPVdj0JrEn)](https://codecov.io/gh/oat-sa/extension-tao-advanced-search)

> Extension required to advanced search integration with TAO platform `oat-sa/extension-tao-advanced-search`


## Requirements

- Elasticsearch 9.x installed.
- PHP 8.1 or newer.
- Have this extension installed in TAO.

## Installation instructions

### Activate advanced search 

#### Activate for using credentials from environment variables

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\Activate'
```

#### Activate without credentials needed 


```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\Activate' --host <host url> --port <host port> [--indexPrefix <optional>]
```

#### Activate with credentials needed 

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\Activate' --host <host url> --port <host port> --user <host user> --pass <host pass> [--indexPrefix <optional>]
```

#### Activate for ElasticCloud 

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\Activate' --elasticCloudId <cloud id> --elasticCloudApiKeyId <key id> --elasticCloudApiKey <key> [--indexPrefix <optional>]
```

### Create indexes

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\IndexCreator'
```

**ATTENTION**: In case the indexes already exist and the command above is returning error, 
you can delete the indexes by running the command bellow:

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\IndexDeleter'
```

### Create/Update aliases for indexes

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\AliasesUpdater'
```

## Indexation

### Warmup cache

This is necessary to optimize indexation:

```shell
./taoAdvancedSearch/scripts/tools/CacheWarmup.sh --help
```

### To populate ALL indexes, execute:

```shell script
./taoAdvancedSearch/scripts/tools/IndexPopulator.sh --help
```

### To populate only resources indexes (Items, tests, etc), execute:

```shell script
./taoAdvancedSearch/scripts/tools/IndexResources.sh --help
```

### To populate only resources from one class, execute:

```shell script
./taoAdvancedSearch/scripts/tools/IndexClassResources.sh --help
```

### To populate only class metadata indexes, execute:

```shell script
./taoAdvancedSearch/scripts/tools/IndexClassMetadata.sh --help
```

### To populate only delivery results, execute:

```shell script
./taoAdvancedSearch/scripts/tools/IndexDeliveryResults.sh --help
```

## Index Migration

For nested `attributes` indexing (replacing flat dynamic metadata fields), deployment steps, and runtime compatibility, see [Nested attributes migration](docs/MIGRATION_NESTED_ATTRIBUTES.md).

To avoid having to delete and recreate all the indices, it is possible to migrate index mapping by executing the following: 

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\IndexMigration' -i tests -q '{"properties": {"test_qti_structure": {"type": "object","enabled": false}}}'
```

And also by creating [migrations](./migrations/) that can perform the update.

```php
declare(strict_types=1);

namespace oat\taoAdvancedSearch\migrations;

use Doctrine\DBAL\Schema\Schema;
use oat\tao\scripts\tools\migrations\AbstractMigration;
use oat\taoAdvancedSearch\model\SearchEngine\Contract\IndexerInterface;
use oat\taoAdvancedSearch\scripts\tools\IndexMigration;

final class Version202307251344000000_taoAdvancedSearch extends AbstractMigration
{
    private const INDEX_UPDATE_BODY = '{"properties": {"test_qti_structure": {"type": "object","enabled": false}}}';

    public function getDescription(): string
    {
        return sprintf(
            'Migrate index "%s" with "%s"',
            IndexerInterface::TESTS_INDEX,
            self::INDEX_UPDATE_BODY
        );
    }

    public function up(Schema $schema): void
    {
        $this->runAction(
            new IndexMigration(),
            [
                '-i',
                IndexerInterface::TESTS_INDEX,
                '-q',
                self::INDEX_UPDATE_BODY,
            ]
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
```

## Garbage collection

To clean old documents in the indexes:

````shell
./taoAdvancedSearch/scripts/tools/GarbageCollector.sh --help
````

And to index missing records

```shell
php index.php 'oat\taoAdvancedSearch\scripts\tools\IndexMissingRecords' -h
```

## Statistics

To retrieve information about indexed vs expected data and others, execute:

```shell
php index.php '\oat\taoAdvancedSearch\scripts\tools\IndexSummary'
```

## Environment variables

| Variable                              | Description                                                                                | Example               |
|---------------------------------------|--------------------------------------------------------------------------------------------|-----------------------|
| FEATURE_FLAG_ADVANCED_SEARCH_DISABLED | In case you do not want to have AdvancedSearch enabled even if this extension is installed | true                  |
| ADVANCED_SEARCH_METADATA_BLACK_LIST   | To avoid indexing metadata that is used in the criteria filter                             | URI1,URI2,URI3        |
| ELASTICSEARCH_HOSTS                   | ElasticSearch hosts (use space as delimiter); explicit values override inherited Cloud ID    | http://localhost:9200 |
| ELASTICSEARCH_USERNAME                | ElasticSearch user                                                                         | user                  |
| ELASTICSEARCH_PASSWORD                | ElasticSearch password                                                                     | pass                  |
| ELASTICSEARCH_PREFIX                  | Prefix to be used in the index name                                                        | tao                   |
| ELASTICSEARCH_CLOUD_ID                | ElasticSearch cloud id                                                                     | cloud_id              |
| ELASTICSEARCH_API_KEY_ID              | ElasticSearch api key id                                                                   | api_key_id            |
| ELASTICSEARCH_API_KEY                 | ElasticSearch API key for Cloud ID or direct hosts                                         | api_key               |
| ELASTICSEARCH_CA_BUNDLE               | Path to a readable PEM CA bundle for direct hosts; TLS verification remains enabled        | /etc/elastic/ca.crt   |


## How to create custom indexers?

Here we need to specify 3 required classes and create them:

- **Normalizer**: Convert search result support format of AdvancedSearch.
- **Result Searcher**: Execute the search for a paginated index execution.
- **Result Filter Factory**: The filter used to segregate the index within many workers.

```php
<?php
namespace oat\taoAdvancedSearch\model\DeliveryResult\Service;

use oat\taoAdvancedSearch\model\DeliveryResult\Factory\DeliveryResultFilterFactory;
use oat\taoAdvancedSearch\model\DeliveryResult\Normalizer\DeliveryResultNormalizer;
use oat\taoAdvancedSearch\model\Index\Service\AbstractIndexMigrationTask;

class DeliveryResultMigrationTask extends AbstractIndexMigrationTask
{
    protected function getConfig(): array
    {
        return [
            self::OPTION_NORMALIZER => DeliveryResultNormalizer::class,
            self::OPTION_RESULT_SEARCHER => DeliveryResultSearcher::class,
            self::OPTION_RESULT_FILTER_FACTORY => DeliveryResultFilterFactory::class,
        ];
    }
}
``` 
