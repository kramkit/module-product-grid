<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/** Claim short leases. The catalog write, receipt and progress share one outer database transaction. */
class Runner
{
    private const MAX_VERIFIED_REVIEWS = 8;

    /** @var array */
    private array $verified = [];

    /**
     * @param JobStore $store
     * @param Jobs $jobs
     * @param WorkerIdentity $identity
     * @param Access $access
     * @param Policy $policy
     * @param Catalog $catalog
     * @param Planner $planner
     * @param Price $price
     * @param Batches $batches
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly JobStore $store,
        private readonly Jobs $jobs,
        private readonly WorkerIdentity $identity,
        private readonly Access $access,
        private readonly Policy $policy,
        private readonly Catalog $catalog,
        private readonly Planner $planner,
        private readonly Price $price,
        private readonly Batches $batches,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Bound each cron invocation by elapsed time and chunk count.
     *
     * @return void
     */
    public function execute(): void
    {
        $until = time() + 45;
        for ($i = 0; $i < 200; $i++) {
            if (time() >= $until || !$this->tick()) {
                break;
            }
        }
    }

    /**
     * Claim and process a single preparation or catalog work item.
     *
     * @param int|null $only
     * @return bool
     */
    public function tick(?int $only = null): bool
    {
        $claim = $this->claim($only);
        if (!$claim) {
            return false;
        }
        [$id, $lease] = $claim;
        $chunk = null;
        try {
            $receipt = $this->store->transaction(function ($db) use ($id, $lease, &$chunk) {
                $job = $this->store->job($id, true);
                if ($job['lease'] !== $lease) {
                    return null;
                }
                if ($job['state'] === 'queued') {
                    $chunk = $db->fetchRow($db->select()->from($this->store->table('chunk'))
                        ->where('job_id = ?', $id)->where('state = ?', 'ready')
                        ->order('chunk_id')->limit(1)->forUpdate());
                    if (!$chunk) {
                        $this->finish($job, []);
                        return null;
                    }
                }
                return $this->identity->run((int)$job['admin_id'], function () use ($job, $chunk) {
                    $this->access->requireGrant('jobs');
                    if ($job['schedule_at']) {
                        $this->access->requireGrant('schedule');
                    }
                    if ($job['state'] === 'preparing') {
                        $this->prepare($job);
                        return null;
                    }
                    return $this->apply($job, $chunk);
                });
            });
        } catch (\Throwable $error) {
            $this->recordFailure($id, $lease, $chunk ?: null, $error);
            return true;
        }
        if ($receipt) {
            $this->batches->finish(...$receipt);
        }
        return true;
    }

    /**
     * Reserve an eligible job without taking over an unexpired lease.
     *
     * @param int|null $only
     * @return array|null
     */
    private function claim(?int $only): ?array
    {
        return $this->store->transaction(function ($db) use ($only) {
            $now = gmdate('Y-m-d H:i:s');
            $query = $db->select()->from($this->store->table('job'), 'job_id')
                ->where('(lease IS NULL OR expires_at <= ?)', $now)
                ->where(
                    "(state = 'preparing' OR (state = 'queued' AND (schedule_at IS NULL OR schedule_at <= ?)))",
                    $now
                )
                ->order(['updated_at', 'job_id'])->limit(1)->forUpdate();
            if ($only !== null) {
                $query->where('job_id = ?', $only);
            }
            $id = (int)$db->fetchOne($query);
            if (!$id) {
                return null;
            }
            $lease = bin2hex(random_bytes(32));
            $this->store->update($id, ['lease' => $lease, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 300)]);
            return [$id, $lease];
        });
    }

    /**
     * Freeze expected values and count unchanged products for the next selection slice.
     *
     * @param array $job
     * @return void
     */
    private function prepare(array $job): void
    {
        $id = (int)$job['job_id'];
        $recipe = json_decode($job['recipe'], true, 8, JSON_THROW_ON_ERROR);
        $this->jobs->checkRecipe($recipe);
        $db = $this->store->db();
        $ids = array_map('intval', $db->fetchCol($db->select()->from($this->store->table('target'), 'product_id')
            ->where('job_id = ?', $id)->where('product_id > ?', $job['last_id'])->order('product_id')
            ->limit(Selection::LIMIT)));
        if (!$ids) {
            throw new LocalizedException(__('The frozen selection is incomplete. Cancel and select products again.'));
        }
        $field = $recipe['field'];
        $rows = $this->catalog->snapshot($ids, false, $recipe['store'], [$field]);
        $edits = [];
        foreach ($ids as $key) {
            if (!isset($rows[$key]['values'][$field]) || isset($rows[$key]['blocked'][$field])) {
                throw new LocalizedException(__('Product #%1 cannot be edited in this scope.', $key));
            }
            $current = $rows[$key]['values'][$field];
            $value = $recipe['value'];
            $edits[$key][$field] = match ($recipe['mode']) {
                'set' => $value,
                'prefix' => $value . $current,
                'suffix' => $current . $value,
                default => $this->price->change($current, $recipe['mode'], $value)
            };
        }
        $changes = $this->planner->build($rows, $edits, ['allow_empty' => true, 'rounding' => $recipe['rounding']]);
        $requires = (bool)$job['requires_review'];
        if ($changes) {
            $this->catalog->validate($changes);
            $requires = $this->policy->approval($changes) || $requires;
            $this->store->append($id, $changes);
        }
        $prepared = (int)$job['prepared'] + count($ids);
        $skipped = (int)$job['skipped'] + count($ids) - count($changes);
        $update = ['last_id' => end($ids), 'prepared' => $prepared, 'skipped' => $skipped,
            'requires_review' => (int)$requires, 'lease' => null, 'expires_at' => null];
        if ($prepared === (int)$job['total']) {
            $update['state'] = $prepared === $skipped ? 'complete' : 'draft';
            $update['fingerprint'] = $this->store->fingerprint($id);
        }
        $this->store->update($id, $update);
    }

    /**
     * Revalidate both principals and commit a receipt for one approved chunk.
     *
     * @param array $job
     * @param array $chunk
     * @return array
     */
    private function apply(array $job, array $chunk): array
    {
        $this->verifyGroup($job, $chunk);
        $changes = $this->store->contents($chunk);
        $needsReview = $this->policy->approval($changes);
        $reviewer = (int)$job['reviewer_id'];
        $approved = $reviewer > 0 && (int)$job['admin_id'] !== $reviewer
            && $job['approved_hash'] === $job['fingerprint'];
        if ($needsReview || $job['requires_review'] || $job['reviewer_id']) {
            if (!$approved) {
                throw new LocalizedException(__('A second approval is required. Create a new review.'));
            }
            $this->identity->run($reviewer, function () use ($changes) {
                $this->access->requireGrant('approve');
                $this->access->requireGrant('jobs');
                $this->access->requireGrant('risk');
                if (!$this->access->canApply()) {
                    throw new LocalizedException(__('The reviewer no longer has permission to apply changes.'));
                }
                $this->access->validate($changes);
            });
        }
        $request = hash('sha256', $job['fingerprint'] . '/' . $chunk['chunk_id']);
        $batch = $this->batches->apply($request, $changes, $approved);
        $this->store->db()->update($this->store->table('chunk'), [
            'batch_id' => $batch, 'state' => 'complete', 'attempts' => (int)$chunk['attempts'] + 1
        ], ['chunk_id = ?' => $chunk['chunk_id']]);
        $this->finish($job, ['changed' => (int)$job['changed'] + count($changes)]);
        return [$batch, $changes];
    }

    /**
     * Check this group's digest against the exact reviewed revision and live job metadata.
     *
     * @param array $job
     * @param array $chunk
     * @return void
     */
    private function verifyGroup(array $job, array $chunk): void
    {
        $id = (int)$job['job_id'];
        $revision = [$job['fingerprint'], $this->store->reviewMetadata($job)];
        if (($this->verified[$id]['revision'] ?? null) !== $revision) {
            if (count($this->verified) >= self::MAX_VERIFIED_REVIEWS) {
                unset($this->verified[array_key_first($this->verified)]);
            }
            $this->verified[$id] = ['revision' => $revision, 'digests' => $this->store->verifyRevision($job)];
        }
        $expected = $this->verified[$id]['digests'][$chunk['chunk_id']] ?? '';
        if (!hash_equals($expected, $chunk['digest'])) {
            throw new LocalizedException(__('The saved review has changed. Cancel and start a new job.'));
        }
    }

    /**
     * Reconcile changed, skipped, conflicted and failed products.
     *
     * @param array $job
     * @param array $values
     * @return void
     */
    private function finish(array $job, array $values): void
    {
        $row = $values + $job;
        if ($row['changed'] + $row['skipped'] + $row['conflicted'] + $row['failed'] === (int)$row['total']) {
            $values['state'] = $row['conflicted'] || $row['failed'] ? 'attention' : 'complete';
        } elseif (!$values) {
            $values = ['state' => 'attention', 'message' => (string)__('Missing group. Check the job receipts.')];
        }
        $this->store->update((int)$job['job_id'], $values + ['lease' => null, 'expires_at' => null]);
    }

    /**
     * Record a rolled-back attempt only if this worker still holds the lease.
     *
     * @param int $id
     * @param string $lease
     * @param array|null $chunk
     * @param \Throwable $error
     * @return void
     */
    private function recordFailure(int $id, string $lease, ?array $chunk, \Throwable $error): void
    {
        $expected = $error instanceof LocalizedException;
        if (!$expected) {
            $this->logger->error('Product grid job failed.', ['job_id' => $id, 'exception' => $error]);
        }
        $message = $expected ? mb_substr($error->getMessage(), 0, 250)
            : (string)__('The operation failed. Inspect the application log before retrying.');
        $this->store->transaction(function ($db) use ($id, $lease, $chunk, $message, $expected) {
            $job = $this->store->job($id, true);
            if ($job['lease'] !== $lease) {
                return;
            }
            if (!$chunk) {
                $this->store->update($id, ['lease' => null, 'expires_at' => null,
                    'state' => 'paused', 'message' => $message]);
                return;
            }
            $field = $expected ? 'conflicted' : 'failed';
            $db->update($this->store->table('chunk'), [
                'state' => $field, 'message' => $message, 'attempts' => (int)$chunk['attempts'] + 1
            ], ['chunk_id = ?' => $chunk['chunk_id'], 'state = ?' => 'ready']);
            $this->finish($job, [$field => (int)$job[$field] + (int)$chunk['product_count']]);
        });
    }
}
