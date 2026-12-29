<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Plugin;

use KramKit\ProductGrid\Model\Access;
use Magento\Catalog\Ui\Component\Product\MassAction;

class ActionPermission
{
    /**
     * @param Access $access
     */
    public function __construct(private readonly Access $access)
    {
    }

    /**
     * Respect earlier restrictions and limit the extra action to authorized users.
     *
     * @param MassAction $subject
     * @param bool $result
     * @param string $actionType
     * @return bool
     */
    public function afterIsActionAllowed(MassAction $subject, bool $result, string $actionType): bool
    {
        if ($actionType === 'kramkit_bulk_job') {
            return $result && $this->access->canView() && $this->access->allows('jobs');
        }
        return $result && ($actionType !== 'kramkit_bulk_edit' || $this->access->canView());
    }
}
