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
 *
 * @author Gabriel Felipe Soares <gabriel.felipe.soares@taotesting.com>
 */

declare(strict_types=1);

namespace oat\taoAdvancedSearch\model\SearchEngine\Driver\Elasticsearch;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;

class ElasticSearchClientFactory
{
    /** @var ElasticSearchConfig */
    private $config;

    public function __construct(ElasticSearchConfig $config)
    {
        $this->config = $config;
    }

    public function create(): Client
    {
        $clientBuilder = $this->createClientBuilder();

        if (!getenv(ElasticSearchConfig::ENV_OPTION_HOSTS) && $this->config->getElasticCloudId()) {
            return $clientBuilder
                ->setElasticCloudId($this->config->getElasticCloudId())
                ->setApiKey($this->config->getElasticCloudApiKey(), $this->config->getElasticCloudApiKeyId())
                ->build();
        }

        $clientBuilder->setHosts($this->config->getHosts());
        if ($this->config->getElasticCloudApiKey()) {
            $clientBuilder->setApiKey($this->config->getElasticCloudApiKey(), $this->config->getElasticCloudApiKeyId());
        } elseif ($this->config->getUsername() && $this->config->getPassword()) {
            $clientBuilder->setBasicAuthentication($this->config->getUsername(), $this->config->getPassword());
        }

        $caBundle = $this->config->getCABundle();
        if ($caBundle) {
            if (!is_readable($caBundle)) {
                throw new \RuntimeException(sprintf('Elasticsearch CA bundle "%s" is not readable', $caBundle));
            }
            $clientBuilder->setCABundle($caBundle);
        }

        return $clientBuilder->build();
    }

    protected function createClientBuilder(): ClientBuilder
    {
        return ClientBuilder::create();
    }
}
