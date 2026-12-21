<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Validator;

use Magento\Framework\App\ResourceConnection;
use Symfony\Component\Console\Output\OutputInterface;
use Zend_Db_Expr;

class StoreHasNoProductRatingsValidator
{
    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    public function __construct(
        ResourceConnection $resourceConnection
    ) {
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * @param int $storeId
     * @param OutputInterface $output
     *
     * @return void
     */
    public function execute($storeId, OutputInterface $output)
    {
        $connection = $this->resourceConnection->getConnection();

        $select = $connection->select()
            ->from(
                ['main_table' => $this->resourceConnection->getTableName('rating')],
                ['rating_count' => new Zend_Db_Expr('COUNT(*)')]
            )
            ->join(
                ['rating_entity' => $this->resourceConnection->getTableName('rating_entity')],
                'main_table.entity_id = rating_entity.entity_id',
                []
            )
            ->join(
                ['rating_store' => $this->resourceConnection->getTableName('rating_store')],
                'main_table.rating_id = rating_store.rating_id',
                []
            )
            ->where('rating_store.store_id = :store_id')
            ->where('main_table.is_active = :is_active')
            ->where('rating_entity.entity_code = :rating_entity_code');

        if (
            (int) $connection->fetchOne(
                (string) $select,
                [
                    ':store_id' => (int) $storeId,
                    ':is_active' => 1,
                    ':rating_entity_code' => 'product',
                ]
            ) === 0
        ) {
            $output->writeln(
                '<comment>Selected store has no active product ratings; '
                . 'review rating option queries may be absent from samples.</comment>'
            );
        }
    }
}
