<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/** Keep pending follow-up, active jobs and young reversals together with their originals. */
class Retention
{
    /**
     * @param JobStore $store
     * @param ScopeConfigInterface $config
     */
    public function __construct(private readonly JobStore $store, private readonly ScopeConfigInterface $config)
    {
    }

    /**
     * Expire terminal jobs and unlinked receipt pairs in bounded groups.
     *
     * @return void
     */
    public function execute(): void
    {
        $value = trim((string)$this->config->getValue('kramkit_grid/policy/retention'));
        if (!ctype_digit($value) || (int)$value < 1 || (int)$value > 3650) {
            return;
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - (int)$value * 86400);
        $this->store->transaction(function ($db) use ($cutoff) {
            $jobs = $this->store->table('job');
            $batches = $this->store->table('batch');
            $chunks = $this->store->table('chunk');
            $expired = $db->fetchCol($db->select()->from($jobs, 'job_id')->where('updated_at < ?', $cutoff)
                ->where('state IN (?)', ['complete', 'cancelled'])->order('job_id')->limit(5)->forUpdate());
            if ($expired) {
                $db->delete($jobs, ['job_id IN (?)' => $expired]);
            }
            $rows = $db->fetchAll($db->select()->from(['b' => $batches], ['batch_id'])
                ->joinLeft(['u' => $batches], 'u.undo_of = b.batch_id', ['undo' => 'batch_id'])
                ->joinLeft(['c' => $chunks], 'c.batch_id = b.batch_id', [])
                ->where('b.undo_of IS NULL AND c.chunk_id IS NULL')
                ->where('b.created_at < ?', $cutoff)
                ->where('(u.created_at IS NULL OR u.created_at < ?)', $cutoff)
                ->where("(b.follow_up IS NULL OR b.follow_up = 'scheduled')")
                ->where("(u.follow_up IS NULL OR u.follow_up = 'scheduled')")
                ->order('b.batch_id')->limit(500)->forUpdate());
            if ($rows) {
                $ids = array_filter(array_merge(array_column($rows, 'batch_id'), array_column($rows, 'undo')));
                $db->delete($batches, ['batch_id IN (?)' => $ids]);
            }
        });
    }
}
