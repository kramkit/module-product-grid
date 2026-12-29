<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class JobStore
{
    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Use the same default connection as all catalog mutations.
     *
     * @return AdapterInterface
     */
    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Resolve the configured table prefix.
     *
     * @param string $suffix
     * @return string
     */
    public function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_product_grid_' . $suffix);
    }

    /**
     * Commit the result or unwind every nested transaction opened by the operation.
     *
     * @param callable $operation
     * @return mixed
     */
    public function transaction(callable $operation): mixed
    {
        $db = $this->db();
        $level = $db->getTransactionLevel();
        $db->beginTransaction();
        try {
            $result = $operation($db);
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            while ($db->getTransactionLevel() > $level) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Read a single job, optionally locking it until the transaction ends.
     *
     * @param int $id
     * @param bool $lock
     * @return array
     */
    public function job(int $id, bool $lock = false): array
    {
        $db = $this->db();
        $row = $db->fetchRow($db->select()->from($this->table('job'))->where('job_id = ?', $id)->forUpdate($lock));
        if (!$row) {
            throw new LocalizedException(__('This job is unavailable.'));
        }
        return $row;
    }

    /**
     * Record progress and touch the retention timestamp.
     *
     * @param int $id
     * @param array $values
     * @return void
     */
    public function update(int $id, array $values): void
    {
        $values['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->db()->update($this->table('job'), $values, ['job_id = ?' => $id]);
    }

    /**
     * Persist the initial owner and state and return the generated ID.
     *
     * @param array $data
     * @return int
     */
    public function create(array $data): int
    {
        $this->db()->insert($this->table('job'), $data);
        return (int)$this->db()->lastInsertId($this->table('job'));
    }

    /**
     * Store a bounded immutable receipt candidate.
     *
     * @param int $id
     * @param array $changes
     * @return void
     */
    public function append(int $id, array $changes): void
    {
        $payload = json_encode($changes, JSON_THROW_ON_ERROR);
        if (strlen($payload) > 8000000) {
            throw new LocalizedException(__('Reduce the number of fields or products per edit.'));
        }
        $this->db()->insert($this->table('chunk'), [
            'job_id' => $id,
            'product_count' => count($changes),
            'payload' => $payload,
            'digest' => hash('sha256', $payload),
            'state' => 'ready'
        ]);
    }

    /**
     * Check payload integrity before decoding the reviewed state.
     *
     * @param array $chunk
     * @return array
     */
    public function contents(array $chunk): array
    {
        if (!hash_equals($chunk['digest'], hash('sha256', $chunk['payload']))) {
            throw new LocalizedException(__('The saved review has changed. Cancel and start a new job.'));
        }
        $changes = json_decode($chunk['payload'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($changes) || count($changes) !== (int)$chunk['product_count']) {
            throw new LocalizedException(__('The saved review has changed. Cancel and start a new job.'));
        }
        return $changes;
    }

    /**
     * Bind ordered chunks, author, recipe, title and scheduled instant to one decision.
     *
     * @param int $id
     * @return string
     */
    public function fingerprint(int $id): string
    {
        return $this->hashReview($this->job($id), $this->digests($id));
    }

    /**
     * Load the group digests only after confirming they match the reviewed revision.
     *
     * @param array $job
     * @return array
     */
    public function verifyRevision(array $job): array
    {
        $digests = $this->digests((int)$job['job_id']);
        if (!hash_equals($job['fingerprint'], $this->hashReview($job, $digests))) {
            throw new LocalizedException(__('The saved review has changed. Cancel and start a new job.'));
        }
        return $digests;
    }

    /**
     * Return the job values bound to the approved group digests.
     *
     * @param array $job
     * @return array
     */
    public function reviewMetadata(array $job): array
    {
        return [(int)$job['job_id'], (int)$job['admin_id'], $job['title'], $job['schedule_at'], $job['recipe']];
    }

    /**
     * Read digest metadata without loading group payloads.
     *
     * @param int $id
     * @return array
     */
    private function digests(int $id): array
    {
        $db = $this->db();
        return $db->fetchPairs($db->select()->from($this->table('chunk'), ['chunk_id', 'digest'])
            ->where('job_id = ?', $id)->order('chunk_id'));
    }

    /**
     * Preserve the persisted fingerprint format when checking an existing revision.
     *
     * @param array $job
     * @param array $digests
     * @return string
     */
    private function hashReview(array $job, array $digests): string
    {
        return hash('sha256', json_encode([...$this->reviewMetadata($job), $digests], JSON_THROW_ON_ERROR));
    }
}
