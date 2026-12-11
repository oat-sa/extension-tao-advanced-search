<?php

/**
 * This program is free software: you can redistribute it and/or modify it under the terms of the GNU General
 * Public License as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\taoAdvancedSearch\migrations;

use Doctrine\DBAL\Schema\Schema;
use oat\generis\model\DependencyInjection\ServiceOptions;
use oat\tao\scripts\tools\migrations\AbstractMigration;
use oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch\ElasticSearchConfig;

// phpcs:ignore Squiz.Classes.ValidClassName
final class Version202612111621051488_taoAdvancedSearch extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove saved Elasticsearch Cloud settings when direct-host configuration is supplied';
    }

    public function up(Schema $schema): void
    {
        $requiredEnvironment = [
            ElasticSearchConfig::ENV_OPTION_HOSTS,
            ElasticSearchConfig::ENV_OPTION_INDEX_PREFIX,
            ElasticSearchConfig::ENV_OPTION_CA_BUNDLE,
            ElasticSearchConfig::ENV_OPTION_ELASTIC_CLOUD_API_KEY,
            ElasticSearchConfig::ENV_OPTION_ELASTIC_CLOUD_API_KEY_ID,
        ];

        foreach ($requiredEnvironment as $name) {
            $value = getenv($name);
            if ($value === false || trim($value) === '') {
                return;
            }
        }

        $serviceManager = $this->getServiceManager();
        $serviceOptions = $serviceManager->getContainer()->get(ServiceOptions::class);
        $savedOptions = $serviceOptions->getOption(ElasticSearchConfig::class, []);
        $updatedOptions = $savedOptions;

        unset(
            $updatedOptions[ElasticSearchConfig::OPTION_ELASTIC_CLOUD_ID],
            $updatedOptions[ElasticSearchConfig::OPTION_ELASTIC_CLOUD_API_KEY],
            $updatedOptions[ElasticSearchConfig::OPTION_ELASTIC_CLOUD_API_KEY_ID]
        );

        if ($updatedOptions !== $savedOptions) {
            $serviceOptions->setOption(ElasticSearchConfig::class, $updatedOptions);
            $serviceManager->register(ServiceOptions::SERVICE_ID, $serviceOptions);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
