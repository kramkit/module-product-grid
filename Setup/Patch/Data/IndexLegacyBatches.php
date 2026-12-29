<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class IndexLegacyBatches implements DataPatchInterface
{
    /**
     * @param ModuleDataSetupInterface $setup
     */
    public function __construct(private readonly ModuleDataSetupInterface $setup)
    {
    }

    /**
     * Index products in journals created before the search table existed.
     *
     * @return static
     */
    public function apply()
    {
        $db = $this->setup->getConnection();
        $last = 0;
        do {
            $rows = $db->fetchPairs($db->select()->from(
                $this->setup->getTable('kramkit_product_grid_batch'),
                ['batch_id', 'changes']
            )->where('batch_id > ?', $last)->order('batch_id')->limit(20));
            $lookup = [];
            foreach ($rows as $id => $json) {
                foreach (json_decode($json, true, 32, JSON_THROW_ON_ERROR) as $pid => $row) {
                    $lookup[] = ['batch_id' => $id, 'product_id' => $pid, 'sku' => $row['sku']];
                }
                $last = $id;
            }
            if ($lookup) {
                $db->insertOnDuplicate($this->setup->getTable('kramkit_product_grid_lookup'), $lookup, ['sku']);
            }
        } while ($rows);
        return $this;
    }

    /**
     * @inheritdoc
     *
     * @return array
     */
    public function getAliases(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     *
     * @return array
     */
    public static function getDependencies(): array
    {
        return [];
    }
}
