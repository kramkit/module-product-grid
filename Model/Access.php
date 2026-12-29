<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;

class Access
{
    /**
     * @param AuthorizationInterface $acl
     * @param Session $auth
     * @param WorkerIdentity|null $worker
     * @param ScopeConfigInterface|null $config
     */
    public function __construct(
        private readonly AuthorizationInterface $acl,
        private readonly Session $auth,
        private readonly ?WorkerIdentity $worker = null,
        private readonly ?ScopeConfigInterface $config = null
    ) {
    }

    /**
     * Require a live administrator with both catalog and editor access.
     *
     * @return int
     */
    public function actor(): int
    {
        $id = $this->worker?->id() ?? (int)($this->auth->getUser()?->getId() ?? 0);
        if (!$id || !$this->canView()) {
            throw new LocalizedException(__('You cannot review product changes.'));
        }
        return $id;
    }

    /**
     * Resolve one ACL resource against the current web user or worker role.
     *
     * @param string $permission
     * @return bool
     */
    public function allows(string $permission): bool
    {
        $resource = str_contains($permission, '::') ? $permission : 'KramKit_ProductGrid::' . $permission;
        return $this->worker?->id() !== null
            ? $this->worker->allows($resource)
            : $this->acl->isAllowed($resource);
    }

    /**
     * Reject a missing feature grant before reading the associated data.
     *
     * @param string $permission
     * @return void
     */
    public function requireGrant(string $permission): void
    {
        if (!$this->canView() || !$this->allows($permission)) {
            throw new LocalizedException(__('Your role does not allow this operation.'));
        }
    }

    /**
     * Require the native product listing and editor permissions.
     *
     * @return bool
     */
    public function canView(): bool
    {
        return $this->allows('Magento_Catalog::products') && $this->allows('view');
    }

    /**
     * Combine the native mass-update privilege with editor access.
     *
     * @return bool
     */
    public function canApply(): bool
    {
        return $this->canView() && $this->allows('Magento_Catalog::update_attributes') && $this->allows('apply');
    }

    /**
     * Check whether base prices can be shown and changed.
     *
     * @return bool
     */
    public function canPrice(): bool
    {
        return $this->allows('price') && $this->inList('fields', 'price');
    }

    /**
     * Check whether an administrator may reverse committed changes.
     *
     * @return bool
     */
    public function canUndo(): bool
    {
        return $this->canApply() && $this->allows('undo');
    }

    /**
     * Apply the field allowlist on top of the feature grant.
     *
     * @param string $field
     * @return bool
     */
    public function canField(string $field): bool
    {
        $grant = match (true) {
            $field === 'name' => 'names',
            in_array($field, ['status', 'visibility'], true) => 'publication',
            $field === 'price', str_starts_with($field, 'special_'), str_starts_with($field, 'tier') => 'price',
            str_starts_with($field, 'source_') => 'inventory',
            $field === 'category_ids' => 'categories',
            $field === 'website_ids' => 'websites',
            default => 'attributes'
        };
        return $this->allows($grant) && $this->inList('fields', $field);
    }

    /**
     * Authorize defaults independently from individual store views.
     *
     * @param int $storeId
     * @return bool
     */
    public function canScope(int $storeId): bool
    {
        return $storeId >= 0 && $this->allows($storeId === 0 ? 'defaults' : 'stores')
            && $this->inList('stores', (string)$storeId);
    }

    /**
     * Website-scoped edits affect all recorded store views, including sibling views.
     *
     * @param array $row
     * @param string $code
     * @return bool
     */
    public function canCell(array $row, string $code): bool
    {
        if (!$this->canField($code) || !$this->canScope((int)($row['store_id'] ?? 0))) {
            return false;
        }
        foreach ($row['after_state'][$code]['store_ids'] ?? [] as $id) {
            if (!$this->canScope((int)$id)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Recheck each edited field and scope against current permissions.
     *
     * @param array $changes
     * @return void
     */
    public function validate(array $changes): void
    {
        $this->actor();
        foreach ($changes as $row) {
            if (!$this->canScope((int)($row['store_id'] ?? 0))) {
                throw new LocalizedException(__('You no longer have access to this scope.'));
            }
            foreach (array_keys($row['after']) as $code) {
                if (!$this->canCell($row, (string)$code)) {
                    throw new LocalizedException(__('You no longer have access to an edited field.'));
                }
            }
        }
    }

    /**
     * Reject malformed or duplicate role rules before evaluating the allowlist.
     *
     * @param string $key
     * @param string $value
     * @return bool
     */
    private function inList(string $key, string $value): bool
    {
        $rules = trim((string)$this->config?->getValue('kramkit_grid/policy/' . $key));
        if ($rules === '') {
            return true;
        }
        $role = $this->worker?->role() ?? (int)$this->auth->getUser()?->getAclRole();
        $seen = [];
        foreach (preg_split('/\R/', $rules) as $rule) {
            if (trim($rule) === '') {
                continue;
            }
            if (!preg_match('/^\s*(\d+)\s*=\s*(.*)$/D', $rule, $m)) {
                return false;
            }
            $id = (int)$m[1];
            if ($id < 1 || isset($seen[$id])) {
                return false;
            }
            $seen[$id] = array_map('trim', explode(',', $m[2]));
        }
        return $role > 0 && (!isset($seen[$role]) || in_array($value, $seen[$role], true));
    }
}
