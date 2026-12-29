<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Authorization\Policy\Acl;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\UserFactory;

/** Evaluate a queued operation against the author's live role, without opening an admin session. */
class WorkerIdentity
{
    /** @var int|null */
    private ?int $id = null;
    /** @var int|null */
    private ?int $role = null;

    /**
     * @param UserFactory $users
     * @param Builder $builder
     * @param Acl $policy
     */
    public function __construct(
        private readonly UserFactory $users,
        private readonly Builder $builder,
        private readonly Acl $policy
    ) {
    }

    /**
     * Return the active job principal, if any.
     *
     * @return int|null
     */
    public function id(): ?int
    {
        return $this->id;
    }

    /**
     * Return the active job role for configuration restrictions.
     *
     * @return int|null
     */
    public function role(): ?int
    {
        return $this->role;
    }

    /**
     * Check the resolved role instead of an interactive session.
     *
     * @param string $resource
     * @return bool
     */
    public function allows(string $resource): bool
    {
        return $this->role && $this->policy->isAllowed((string)$this->role, $resource);
    }

    /**
     * Load a live principal and restore the previous identity after nested checks.
     *
     * @param int $id
     * @param callable $operation
     * @return mixed
     */
    public function run(int $id, callable $operation): mixed
    {
        $user = $this->users->create()->load($id);
        $role = (int)$user->getAclRole();
        $lockExpires = $user->getLockExpires();
        $lockedUntil = $lockExpires ? strtotime($lockExpires . ' UTC') : 0;
        if ($id < 1 || (int)$user->getId() !== $id || (int)$user->getIsActive() !== 1 || $role < 1
            || $lockedUntil === false || $lockedUntil > time()) {
            throw new LocalizedException(__('An administrator is no longer authorized to run this job.'));
        }
        $previous = [$this->id, $this->role];
        $this->builder->resetRuntimeAcl();
        try {
            $this->id = $id;
            $this->role = $role;
            return $operation();
        } finally {
            [$this->id, $this->role] = $previous;
            $this->builder->resetRuntimeAcl();
        }
    }
}
