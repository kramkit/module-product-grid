<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

/** All operator decisions compare the locked server revision to the version displayed to the operator. */
class Jobs
{
    public const MAX_PRODUCTS = 100000;
    private const REVIEW_PAGE_SIZE = 4;

    /**
     * @param JobStore $store
     * @param Access $access
     * @param Policy $policy
     * @param Fields $fields
     */
    public function __construct(
        private readonly JobStore $store,
        private readonly Access $access,
        private readonly Policy $policy,
        private readonly Fields $fields
    ) {
    }

    /**
     * Create or replace an interactive draft and invalidate any previous decision.
     *
     * @param array $changes
     * @param string $title
     * @param string $schedule
     * @param array $revision
     * @return int
     */
    public function save(array $changes, string $title, string $schedule, array $revision = []): int
    {
        $this->access->requireGrant('jobs');
        $values = $this->settings($title, $schedule) + [
            'admin_id' => $this->access->actor(),
            'state' => 'draft',
            'requires_review' => (int)$this->policy->approval($changes),
            'reviewer_id' => null,
            'approved_hash' => null,
            'fingerprint' => '',
            'prepared' => count($changes),
            'total' => count($changes)
        ];
        if (!$changes || count($changes) > Selection::LIMIT) {
            throw new LocalizedException(__('Select between 1 and 50 changed products.'));
        }
        return $this->store->transaction(function ($db) use ($values, $changes, $revision) {
            if ($revision) {
                $id = $revision['id'];
                $this->authorize($id, $revision['fingerprint'], 'revise');
                $db->delete($this->store->table('chunk'), ['job_id = ?' => $id]);
                $this->store->update($id, $values);
            } else {
                $id = $this->store->create($values);
            }
            $this->store->append($id, $changes);
            $this->store->update($id, ['fingerprint' => $this->store->fingerprint($id)]);
            return $id;
        });
    }

    /**
     * Freeze native grid membership server-side and reject overflow atomically.
     *
     * @param Select $selection
     * @param int $storeId
     * @param array $explicit
     * @return int
     */
    public function capture(Select $selection, int $storeId, array $explicit = []): int
    {
        $this->access->requireGrant('jobs');
        if (!$this->access->canScope($storeId)) {
            throw new LocalizedException(__('Choose an allowed catalog scope.'));
        }
        return $this->store->transaction(function ($db) use ($selection, $storeId, $explicit) {
            $id = $this->store->create([
                'title' => (string)__('Frozen product selection'),
                'admin_id' => $this->access->actor(),
                'state' => 'selection',
                'fingerprint' => bin2hex(random_bytes(32)),
                'recipe' => json_encode(['store' => $storeId], JSON_THROW_ON_ERROR)
            ]);
            $source = clone $selection;
            if ($explicit) {
                // Never accept a different set of the same size from a customized data provider.
                $source->where('e.entity_id IN (?)', $explicit);
            }
            $source->reset(Select::COLUMNS)->reset(Select::ORDER)->reset(Select::LIMIT_COUNT)
                ->reset(Select::LIMIT_OFFSET)->distinct(true)
                ->columns([new \Zend_Db_Expr((string)$id), 'e.entity_id'])->limit(self::MAX_PRODUCTS + 1);
            $target = $this->store->table('target');
            $db->query($db->insertFromSelect($source, $target, ['job_id', 'product_id']));
            $count = (int)$db->fetchOne($db->select()->from($target, 'COUNT(*)')->where('job_id = ?', $id));
            if (!$count || $count > self::MAX_PRODUCTS || ($explicit && count(array_unique($explicit)) !== $count)) {
                throw new LocalizedException(__('Select 1 to 100,000 matching products. No selection was saved.'));
            }
            $this->store->update($id, ['total' => $count]);
            return $id;
        });
    }

    /**
     * Return recipe columns available to the active role.
     *
     * @return array
     */
    public function fields(): array
    {
        $all = $this->fields->labels() + $this->fields->available();
        return array_filter($all, $this->access->canField(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Derive allowed transitions from ownership, role and state.
     *
     * @param array $job
     * @return array
     */
    public function actions(array $job): array
    {
        $this->access->requireGrant('jobs');
        if ($this->access->actor() !== (int)$job['admin_id']) {
            return $job['state'] === 'pending' && $this->access->allows('approve')
                && $this->access->canApply() && $this->access->allows('risk') ? ['approve'] : [];
        }
        $apply = $this->access->canApply();
        $revision = $job['recipe'] === null ? ['revise'] : [];
        return match ($job['state']) {
            'selection' => ['prepare', 'cancel'],
            'preparing', 'queued' => ['cancel'],
            'paused' => ['resume', 'cancel'],
            'draft' => array_merge(
                $revision,
                ($job['requires_review'] || !$apply ? [] : ['queue']),
                ['submit', 'cancel']
            ),
            'pending' => array_merge($revision, ['cancel']),
            'approved' => array_merge($revision, ($apply ? ['queue'] : []), ['cancel']),
            'attention' => ($apply && ($job['conflicted'] || $job['failed']) ? ['retry', 'cancel'] : ['cancel']),
            default => []
        };
    }

    /**
     * Process an authorized transition or return edit data for a new revision.
     *
     * @param int $id
     * @param string $version
     * @param string $operation
     * @param array $params
     * @return array|null
     */
    public function manage(int $id, string $version, string $operation, array $params = []): ?array
    {
        return $this->store->transaction(function ($db) use ($id, $version, $operation, $params) {
            $job = $this->authorize($id, $version, $operation);
            if ($operation === 'revise') {
                $chunk = $db->fetchRow($db->select()->from($this->store->table('chunk'))->where('job_id = ?', $id));
                $changes = $this->store->contents($chunk);
                $this->access->validate($changes);
                $initial = [];
                $codes = [];
                foreach ($changes as $productId => $change) {
                    $initial[$productId] = $change['after'];
                    $codes += $change['after'];
                }
                return [
                    'id' => $id, 'fingerprint' => $version, 'initial' => $initial, 'title' => $job['title'],
                    'schedule' => str_replace(' ', 'T', substr((string)$job['schedule_at'], 0, 16)),
                    'store' => (int)(reset($changes)['store_id'] ?? 0),
                    'extras' => array_keys(array_diff_key($codes, Fields::TYPES))
                ];
            }
            $values = match ($operation) {
                'prepare' => $this->recipe($job, $params),
                'resume' => ['state' => 'preparing'],
                'submit' => ['state' => 'pending'],
                'approve' => [
                    'state' => 'approved', 'approved_hash' => $version, 'reviewer_id' => $this->access->actor()
                ],
                'queue' => ['state' => 'queued'],
                'retry' => ['state' => 'queued', 'conflicted' => 0, 'failed' => 0],
                'cancel' => ['state' => 'cancelled']
            };
            if (in_array($operation, ['approve', 'submit', 'queue', 'retry'], true)) {
                if (!hash_equals($this->store->fingerprint($id), $version)) {
                    throw new LocalizedException(__('This job changed. Reopen it to review the latest version.'));
                }
                if ($job['schedule_at'] && $operation !== 'approve') {
                    $this->access->requireGrant('schedule');
                }
                if ($job['recipe'] !== null) {
                    $this->checkRecipe(json_decode($job['recipe'], true, 8, JSON_THROW_ON_ERROR));
                }
                $this->validateGroups($db, $id, $operation === 'retry');
            }
            if ($operation === 'resume') {
                if ($job['schedule_at']) {
                    $this->access->requireGrant('schedule');
                }
                $this->checkRecipe(json_decode($job['recipe'], true, 8, JSON_THROW_ON_ERROR));
            }
            if ($operation === 'retry') {
                $db->update(
                    $this->store->table('chunk'),
                    ['state' => 'ready', 'message' => null],
                    ['job_id = ?' => $id, 'state IN (?)' => ['failed', 'conflicted']]
                );
            }
            $this->store->update($id, $values + ['lease' => null, 'expires_at' => null, 'message' => null]);
            return null;
        });
    }

    /**
     * Check saved cells against the acting role, including every recorded store scope.
     *
     * @param AdapterInterface $db
     * @param int $id
     * @param bool $retry
     * @return void
     */
    private function validateGroups(AdapterInterface $db, int $id, bool $retry): void
    {
        $query = $db->select()->from($this->store->table('chunk'))->where('job_id = ?', $id)
            ->order('chunk_id')->limit(self::REVIEW_PAGE_SIZE);
        if ($retry) {
            $query->where('state IN (?)', ['failed', 'conflicted']);
        }
        $last = 0;
        do {
            $page = $db->fetchAll((clone $query)->where('chunk_id > ?', $last));
            foreach ($page as $chunk) {
                $this->access->validate($this->store->contents($chunk));
                $last = (int)$chunk['chunk_id'];
            }
        } while (count($page) === self::REVIEW_PAGE_SIZE);
        if (!$last) {
            throw new LocalizedException(__('This job has no groups available for this operation.'));
        }
    }

    /**
     * Check the captured scope and requested field against current rights.
     *
     * @param array $recipe
     * @return void
     */
    public function checkRecipe(array $recipe): void
    {
        if (!$this->access->canScope($recipe['store']) || !$this->access->canField($recipe['field'])) {
            throw new LocalizedException(__('This operation requires permission for the selected field and scope.'));
        }
    }

    /**
     * Lock the current revision and reject stale or unauthorized commands.
     *
     * @param int $id
     * @param string $version
     * @param string $operation
     * @return array
     */
    private function authorize(int $id, string $version, string $operation): array
    {
        $job = $this->store->job($id, true);
        if (!hash_equals($job['fingerprint'], $version) || !in_array($operation, $this->actions($job), true)) {
            throw new LocalizedException(
                __('This operation is unavailable. Refresh the job and check your permissions.')
            );
        }
        return $job;
    }

    /**
     * Accept one supported transformation on the frozen selection.
     *
     * @param array $job
     * @param array $input
     * @return array
     */
    private function recipe(array $job, array $input): array
    {
        $recipe = json_decode($job['recipe'], true, 8, JSON_THROW_ON_ERROR);
        foreach (['field', 'mode', 'value', 'rounding'] as $key) {
            if (!is_string($input[$key] ?? '') || strlen($input[$key] ?? '') > 65535) {
                throw new LocalizedException(__('Check your bulk operation.'));
            }
            $recipe[$key] = $input[$key] ?? '';
        }
        $this->checkRecipe($recipe);
        $modes = match ($recipe['field']) {
            'name' => ['prefix', 'suffix'],
            'price' => ['add', 'subtract', 'increase_percent', 'decrease_percent'],
            default => []
        };
        if (!isset($this->fields()[$recipe['field']]) || !in_array($recipe['mode'], [...$modes, 'set'], true)) {
            throw new LocalizedException(__('Choose a valid field and operation.'));
        }
        return $this->settings($input['title'] ?? '', $input['schedule'] ?? '') + [
            'recipe' => json_encode($recipe, JSON_THROW_ON_ERROR),
            'state' => 'preparing',
            'fingerprint' => bin2hex(random_bytes(32))
        ];
    }

    /**
     * Normalize the title and reject past or ambiguous UTC schedules.
     *
     * @param mixed $title
     * @param mixed $schedule
     * @return array
     */
    private function settings(mixed $title, mixed $schedule): array
    {
        if (!is_string($title) || !is_string($schedule) || mb_strlen($title) > 160) {
            throw new LocalizedException(__('Enter a title of up to 160 characters and a valid UTC schedule.'));
        }
        $time = str_replace('T', ' ', trim($schedule));
        if ($time !== '') {
            $this->access->requireGrant('schedule');
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $time, new \DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d H:i') !== $time || $date->getTimestamp() <= time()) {
                throw new LocalizedException(__('Choose a future UTC date and time.'));
            }
        }
        return [
            'title' => trim($title) ?: (string)__('Product changes'),
            'schedule_at' => $time ? $time . ':00' : null
        ];
    }
}
