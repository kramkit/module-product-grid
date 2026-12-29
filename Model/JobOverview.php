<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;

class JobOverview
{
    /**
     * @param JobStore $store
     * @param Jobs $jobs
     * @param Access $access
     * @param Policy $policy
     * @param Batches $batches
     * @param Workspace $workspace
     */
    public function __construct(
        private readonly JobStore $store,
        private readonly Jobs $jobs,
        private readonly Access $access,
        private readonly Policy $policy,
        private readonly Batches $batches,
        private readonly Workspace $workspace
    ) {
    }

    /**
     * Return one authorized list page or one masked chunk without raw recipe inputs.
     *
     * @param int $id
     * @param int $page
     * @param bool $issues
     * @return array
     */
    public function read(int $id, int $page, bool $issues = false): array
    {
        $this->access->requireGrant('jobs');
        $actor = $this->access->actor();
        $db = $this->store->db();
        $jobs = $chunks = $actions = $fields = [];
        $job = null;
        $reviewer = $this->access->allows('approve');
        if (!$id) {
            $list = $db->select()->from($this->store->table('job'), [
                'job_id', 'admin_id', 'title', 'state', 'updated_at', 'created_at', 'schedule_at',
                'total', 'prepared', 'changed', 'skipped', 'conflicted', 'failed', 'requires_review'
            ])->order('job_id DESC')->limit(21, ($page - 1) * 20);
            $list->where('admin_id = ?', $actor);
            if ($reviewer) {
                $list->orWhere('state IN (?)', ['pending', 'approved'])->orWhere('reviewer_id = ?', $actor);
            }
            $jobs = $db->fetchAll($list);
            $more = count($jobs) > 20;
            $jobs = array_slice($jobs, 0, 20);
        } else {
            $job = $this->store->job($id);
            if ((int)$job['admin_id'] !== $actor && !($reviewer && ((int)$job['reviewer_id'] === $actor
                || in_array($job['state'], ['pending', 'approved'], true)))
            ) {
                throw new LocalizedException(__('This job is unavailable.'));
            }
            $actions = $this->jobs->actions($job);
            if ($job['recipe'] !== null) {
                $recipe = json_decode($job['recipe'], true, 8, JSON_THROW_ON_ERROR);
                $job['scope_label'] = $this->workspace->stores()[$recipe['store']] ?? (string)__('Restricted');
                if (!$this->access->canScope($recipe['store'])
                    || (isset($recipe['field']) && !$this->access->canField($recipe['field']))
                ) {
                    $job['message'] = (string)__('The field or scope is restricted by your role.');
                    $actions = array_intersect($actions, ['cancel']);
                }
            }
            if ($job['state'] === 'selection') {
                $fields = $this->jobs->fields();
            }
            $query = $db->select()->from($this->store->table('chunk'))->where('job_id = ?', $id);
            if ($issues) {
                $query->where('state IN (?)', ['failed', 'conflicted']);
            }
            $chunks = $db->fetchAll($query->order('chunk_id')->limit(2, $page - 1));
            $more = count($chunks) > 1;
            $chunks = array_slice($chunks, 0, 1);
            if ($chunks) {
                $chunk = &$chunks[0];
                $changes = null;
                $chunk['cells'] = [];
                try {
                    $changes = $this->store->contents($chunk);
                    $chunk['cells'] = $this->batches->visible($changes);
                    $this->access->validate($changes);
                    $meta = $this->policy->metadata($changes);
                    $chunk['risks'] = array_column($meta, 'risks');
                    $chunk['scopes'] = array_column($meta, 'scope');
                    $chunk['manual'] = $this->policy->manual($changes);
                    $chunk['pricing'] = $this->access->canPrice()
                        ? array_merge([], ...array_values(array_column($changes, 'pricing'))) : [];
                } catch (LocalizedException | \JsonException) {
                    $actions = array_intersect($actions, ['cancel']);
                    $chunk['message'] = $changes === null
                        ? (string)__('The saved review is unavailable. Cancel and start a new job.')
                        : (string)__('Some cells are restricted by your role.');
                    $job['message'] = null;
                }
                unset($chunk['payload'], $chunk['digest']);
            }
            unset($chunk, $job['recipe']);
        }
        return compact('jobs', 'job', 'page', 'more', 'actions', 'chunks', 'fields') + [
            'issues' => $issues,
            'history' => $this->access->canView(),
            'can_schedule' => $this->access->allows('schedule')
        ];
    }
}
