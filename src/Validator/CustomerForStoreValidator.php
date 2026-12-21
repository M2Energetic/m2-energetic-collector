<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Validator;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share as CustomerConfigShare;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CustomerForStoreValidator
{
    private const CUSTOMER_ACCOUNT_SHARE_SCOPE_WEBSITE = '1';

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool
    ) {
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
    }

    /**
     * @param int $customerId
     * @param int $storeId
     * @param string $optionName
     * @param OutputInterface $output
     *
     * @return bool
     */
    public function execute(
        $customerId,
        $storeId,
        $optionName,
        OutputInterface $output
    ) {
        $store = $this->storeManager->getStore($storeId);
        $storeWebsiteId = (int) $store->getWebsiteId();

        $customer = $this->findCustomer($customerId);
        if (!$customer) {
            $output->writeln('<error>Customer ID does not exist: ' . $customerId . '</error>');
            return false;
        }

        $customerWebsiteId = (int) $customer['website_id'];
        $shareScope = (string) $this->scopeConfig->getValue(
            CustomerConfigShare::XML_PATH_CUSTOMER_ACCOUNT_SHARE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if (self::CUSTOMER_ACCOUNT_SHARE_SCOPE_WEBSITE === $shareScope
            && $customerWebsiteId !== $storeWebsiteId
        ) {
            $output->writeln(
                sprintf(
                    '<error>Customer ID %d belongs to website ID %d, but store ID %d belongs to website ID %d. '
                    . 'Use a customer from the same website, change %s, or omit --customer-id.</error>',
                    $customerId,
                    $customerWebsiteId,
                    $storeId,
                    $storeWebsiteId,
                    $optionName
                )
            );
            return false;
        }

        return true;
    }

    /**
     * @param int $customerId
     *
     * @return array|null
     */
    private function findCustomer($customerId)
    {
        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(CustomerInterface::class);

        $select = $connection->select()
            ->from(
                $metadata->getEntityTable(),
                [
                    'entity_id' => $metadata->getIdentifierField(),
                    CustomerInterface::WEBSITE_ID,
                ]
            )
            ->where($metadata->getIdentifierField() . ' = :customer_id');

        $row = $connection->fetchRow(
            (string) $select,
            [
                ':customer_id' => (int) $customerId,
            ]
        );

        return $row ?: null;
    }
}
