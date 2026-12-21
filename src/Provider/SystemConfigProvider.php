<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Provider;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class SystemConfigProvider
{
    use DeferredAssertTrait;

    /**
     * @var array|null
     */
    private $cache = null;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @return array
     */
    public function provide()
    {
        if (null === $this->cache) {
            $connectionsConfig = $this->energeticConfigProvider->getConfig(
                ConfigMetadataInterface::CONNECTIONS_CONFIG
            );
            $mysqlConnectionConfig = $connectionsConfig['mysql'];

            $this->cache = [
                'magento_metadata' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::MAGENTO_METADATA
                ),
                'table_prefix' => $mysqlConnectionConfig['table_prefix'],
                'mage_mode' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::MAGE_MODE
                ),
                'cache_types' => $this->energeticConfigProvider->getConfig(
                    ConfigMetadataInterface::CACHE_TYPES
                ),
            ];
        }

        return $this->cache;
    }
}
